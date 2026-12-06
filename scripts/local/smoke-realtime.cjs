// End-to-end check of realtime delivery through Laravel Reverb, using two real
// websocket clients: room updates, game updates, leaving, and invitations.
//
//   scripts/local/dev.sh            # in another terminal
//   node scripts/local/smoke-realtime.cjs
//
// Uses pusher-js from the frontend's node_modules and the Reverb key in .env.
const fs = require('fs'), path = require('path')
const root = path.resolve(__dirname, '../..')
const env = Object.fromEntries(fs.readFileSync(path.join(root, '.env'), 'utf8').split('\n').filter(l => /^[A-Z_]+=/.test(l)).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).trim()]))
process.argv[2] = process.argv[2] || path.resolve(root, '../rg_ahaz_fe')
process.argv[3] = process.argv[3] || env.REVERB_APP_KEY
const Pusher = require(process.argv[2] + '/node_modules/pusher-js')
const B = 'http://127.0.0.1:8000/api'
const call = async (method, path, token, body) => {
  const r = await fetch(B + path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(token ? { Authorization: 'Bearer ' + token } : {}) }, body: body ? JSON.stringify(body) : undefined })
  return [r.status, await r.json().catch(() => ({}))]
}
const login = async (phone) => {
  await call('POST', '/v1/auth/send-otp', null, { phone })
  const [, d] = await call('POST', '/v1/auth/verify-otp', null, { phone, otp: phone.slice(-6), device_name: 'ws-smoke', replace_existing_session: true })
  return [d.data.token, d.data.user]
}
const connect = (token) => new Pusher(process.argv[3], {
  wsHost: 'localhost', wsPort: 8080, forceTLS: false, cluster: 'mt1', enabledTransports: ['ws'], disableStats: true,
  channelAuthorization: { customHandler: async ({ socketId, channelName }, cb) => {
    const [s, d] = await call('POST', '/broadcasting/auth', token, { socket_id: socketId, channel_name: channelName })
    s === 200 ? cb(null, d) : cb(new Error('auth ' + s), null)
  } }
})
const waitFor = (channel, event, ms = 6000) => new Promise((res) => { const t = setTimeout(() => res(null), ms); channel.bind(event, (d) => { clearTimeout(t); res(d) }) })
const subscribed = (ch) => new Promise((res) => { ch.bind('pusher:subscription_succeeded', () => res(true)); ch.bind('pusher:subscription_error', (e) => res(false)); setTimeout(() => res(false), 6000) })
;(async () => {
  let ok = true
  const check = (label, cond, extra) => { console.log((cond ? 'PASS ' : 'FAIL ') + label + (cond ? '' : ' -> ' + JSON.stringify(extra))); ok = ok && cond }
  const [a, ua] = await login('0911000003'); const [b, ub] = await login('0911000004')
  const games = (await call('GET', '/v1/games'))[1].data
  const crazy = games.find(g => g.slug === 'crazy')
  const [, created] = await call('POST', '/v1/multiplayer/rooms', a, { game_id: crazy.id, room_name: 'WS smoke', max_players: 3, game_duration: 'normal', is_private: false })
  if (!created.data) { console.log('create failed:', JSON.stringify(created).slice(0,400)); process.exit(1) }
  const code = created.data.room.room_code

  const pa = connect(a), pb = connect(b)
  const roomA = pa.subscribe('private-room.' + code)
  check('host subscribes to room channel', await subscribed(roomA))
  const outsider = pb.subscribe('private-room.' + code)
  check('non-member is refused the room channel', !(await subscribed(outsider)))
  pb.unsubscribe('private-room.' + code)

  let got = waitFor(roomA, 'room.changed')
  await call('POST', `/v1/multiplayer/rooms/${code}/join`, b, {})
  let ev = await got
  check('host receives join in realtime', ev && ev.type === 'join' && ev.user_id === ub.id, ev)

  const userB = pb.subscribe('private-user.' + ub.id)
  check('player subscribes to own user channel', await subscribed(userB))

  got = waitFor(roomA, 'room.changed')
  await call('POST', `/v1/multiplayer/rooms/${code}/ready`, b)
  ev = await got
  check('host receives ready in realtime', ev && ev.type === 'ready', ev)

  await call('POST', `/v1/multiplayer/rooms/${code}/ready`, a)
  await call('POST', `/v1/multiplayer/rooms/${code}/start`, a)
  const gameB = pb.subscribe('private-crazy.room.' + code)
  check('player subscribes to game channel', await subscribed(gameB))
  const [, started] = await call('POST', `/v1/multiplayer/crazy/rooms/${code}/start`, a)
  const st = started.data.game_state
  const mine = st.players.find(p => p.user_id === ua.id)
  const turnIsA = st.players[st.current_player].user_id === ua.id
  got = waitFor(gameB, 'game.updated')
  if (turnIsA) await call('POST', `/v1/multiplayer/crazy/rooms/${code}/play-card`, a, { cards: [{ id: mine.hand[0].id }] })
  else await call('POST', `/v1/multiplayer/crazy/rooms/${code}/draw-card`, b)
  ev = await got
  check('game action reaches the other player in realtime', !!ev, ev)

  got = waitFor(gameB, 'game.updated')
  await call('POST', `/v1/multiplayer/rooms/${code}/leave`, a)
  ev = await got
  check('leaving mid-game is announced', ev && ev.action_type === 'player_left', ev)
  const [, status] = await call('GET', `/v1/multiplayer/crazy/rooms/${code}/status`, b)
  check('remaining player wins', status.data.room_status === 'completed')

  // replay invitation arrives on the user's own channel
  const hostToken = a
  got = waitFor(userB, 'invitation.received')
  const [rs, rd] = await call('POST', `/v1/multiplayer/rooms/${code}/replay`, hostToken)
  ev = await got
  check('replay invitation delivered in realtime', rs === 200 && ev && ev.invitation && ev.invitation.is_replay === true, [rs, rd, ev])

  pa.disconnect(); pb.disconnect()
  console.log(ok ? 'ALL PASS' : 'SOME FAILED'); process.exit(ok ? 0 : 1)
})().catch(e => { console.error(e); process.exit(1) })
