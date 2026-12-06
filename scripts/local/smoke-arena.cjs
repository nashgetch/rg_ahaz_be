// End-to-end check of the shared-framework games (Quiz Duel, Mind Duel)
// over real HTTP and websockets.
//
//   scripts/local/dev.sh            # in another terminal
//   node scripts/local/smoke-arena.cjs
const fs = require('fs'), path = require('path')
const root = path.resolve(__dirname, '../..')
const env = Object.fromEntries(fs.readFileSync(path.join(root, '.env'), 'utf8').split('\n').filter(l => /^[A-Z_]+=/.test(l)).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).trim()]))
const Pusher = require(path.resolve(root, '../rg_ahaz_fe/node_modules/pusher-js'))
const B = 'http://127.0.0.1:8000/api', M = '/v1/multiplayer'
const call = async (method, p, token, body) => {
  for (;;) {
    const r = await fetch(B + p, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(token ? { Authorization: 'Bearer ' + token } : {}) }, body: body ? JSON.stringify(body) : undefined })
    // This script plays far faster than a person and trips the API's rate
    // limit; wait for it to clear instead of failing.
    if (r.status === 429) { await new Promise(res => setTimeout(res, (Number(r.headers.get('retry-after')) || 5) * 1000 + 500)); continue }
    return [r.status, await r.json().catch(() => ({}))]
  }
}
const login = async (phone) => {
  await call('POST', '/v1/auth/send-otp', null, { phone })
  const [, d] = await call('POST', '/v1/auth/verify-otp', null, { phone, otp: phone.slice(-6), device_name: 'arena-smoke', replace_existing_session: true })
  return [d.data.token, d.data.user]
}
const sleep = (ms) => new Promise(r => setTimeout(r, ms))
let ok = true
const check = (label, cond, extra) => { console.log((cond ? 'PASS ' : 'FAIL ') + label + (cond ? '' : ' -> ' + JSON.stringify(extra).slice(0, 300))); ok = ok && cond }

;(async () => {
  const [a, ua] = await login('0911000001'); const [b, ub] = await login('0911000002')
  const games = (await call('GET', '/v1/games'))[1].data
  const open = async (slug) => {
    const game = games.find(g => g.slug === slug)
    const [s, d] = await call('POST', `${M}/rooms`, a, { game_id: game.id, room_name: 'Arena smoke', max_players: 8, game_duration: 'normal', is_private: false })
    if (!d.data) throw new Error('create failed: ' + JSON.stringify(d))
    const code = d.data.room.room_code
    await call('POST', `${M}/rooms/${code}/join`, b, {})
    await call('POST', `${M}/rooms/${code}/ready`, a); await call('POST', `${M}/rooms/${code}/ready`, b)
    const [ss] = await call('POST', `${M}/rooms/${code}/start`, a)
    check(`[${slug}] room started`, ss === 200)
    return code
  }

  // ---- realtime: the other player is told when something changes
  let code = await open('mind-duel')
  const pusher = new Pusher(env.REVERB_APP_KEY, { wsHost: 'localhost', wsPort: 8080, forceTLS: false, cluster: 'mt1', enabledTransports: ['ws'], disableStats: true,
    channelAuthorization: { customHandler: async ({ socketId, channelName }, cb) => { const [s, d] = await call('POST', '/broadcasting/auth', b, { socket_id: socketId, channel_name: channelName }); s === 200 ? cb(null, d) : cb(new Error('auth ' + s), null) } } })
  const channel = pusher.subscribe('private-game.room.' + code)
  await new Promise(r => { channel.bind('pusher:subscription_succeeded', r); setTimeout(r, 4000) })
  let events = 0; channel.bind('game.updated', () => events++)

  let [s, d] = await call('POST', `${M}/play/rooms/${code}/start`, a)
  check('[mind-duel] start', s === 200 && d.data.state.phase === 'question', d)
  let rounds = 0
  while (rounds++ < 12) {
    await call('POST', `${M}/play/rooms/${code}/action`, a, { type: 'answer', data: { choice: 'rock' } })
    ;[s, d] = await call('POST', `${M}/play/rooms/${code}/action`, b, { type: 'answer', data: { choice: 'scissors' } })
    if (d.data?.room_status === 'completed') break
    await sleep(3300)
    ;[s, d] = await call('GET', `${M}/play/rooms/${code}/state`, a)
    if (d.data.room_status === 'completed') break
  }
  check('[mind-duel] finished, first to three', d.data.room_status === 'completed' && d.data.result.winner_user_id === ua.id && d.data.result.final_scores[0].score === 3, d.data.result)
  check('[mind-duel] opponent was notified in realtime', events >= 3, events)
  pusher.disconnect()

  // ---- quiz duel: two rounds played, then one player leaves
  code = await open('quiz-duel')
  ;[s, d] = await call('POST', `${M}/play/rooms/${code}/start`, a)
  check('[quiz-duel] start shows a question and no answer', s === 200 && d.data.state.prompt.options.length === 4 && !JSON.stringify(d.data).includes('_secret') && d.data.state.reveal === null, d)
  await call('POST', `${M}/play/rooms/${code}/action`, a, { type: 'answer', data: { choice: 0 } })
  ;[s, d] = await call('POST', `${M}/play/rooms/${code}/action`, b, { type: 'answer', data: { choice: 1 } })
  check('[quiz-duel] round reveals once both answered', d.data.state.phase === 'reveal' && Number.isInteger(d.data.state.reveal.correct), d.data.state)
  await sleep(4400)
  ;[s, d] = await call('GET', `${M}/play/rooms/${code}/state`, b)
  check('[quiz-duel] next round starts by itself', d.data.state.round === 2 && d.data.state.phase === 'question', d.data.state)
  await call('POST', `${M}/rooms/${code}/leave`, b)
  ;[s, d] = await call('GET', `${M}/play/rooms/${code}/state`, a)
  check('[quiz-duel] leaver forfeits, other player wins the prize', d.data.room_status === 'completed' && d.data.result.winner_user_id === ua.id && d.data.result.prize === 15, d.data.result)
  ;[s, d] = await call('POST', `${M}/rooms/${code}/propose-bet`, a, { bet_amount: 10 })
  check('[quiz-duel] no bets on this game', s === 400)

  // ---- board games: play whole games by always taking the first legal move
  for (const slug of ['gebeta', 'dama']) {
    code = await open(slug)
    ;[s, d] = await call('POST', `${M}/play/rooms/${code}/start`, a)
    check(`[${slug}] start, first player to move`, s === 200 && d.data.state.phase === 'playing' && d.data.state.legal_moves.length > 0, d)
    ;[s, d] = await call('POST', `${M}/play/rooms/${code}/action`, b, { type: 'move', data: slug === 'gebeta' ? { pit: 0 } : { from: [2, 1], to: [3, 0] } })
    check(`[${slug}] moving out of turn is refused`, s === 422)

    let moves = 0
    ;[s, d] = await call('GET', `${M}/play/rooms/${code}/state`, a)
    while (d.data.room_status !== 'completed' && moves++ < 600) {
      const turnToken = d.data.state.players[d.data.state.turn].user_id === ua.id ? a : b
      const [, view] = await call('GET', `${M}/play/rooms/${code}/state`, turnToken)
      const legal = view.data.state.legal_moves
      ;[s, d] = await call('POST', `${M}/play/rooms/${code}/action`, turnToken, { type: 'move', data: legal[Math.floor(Math.random() * legal.length)] })
      if (s !== 200) { check(`[${slug}] a legal move was refused`, false, d); break }
    }
    check(`[${slug}] played to the end in ${moves} moves`, d.data.room_status === 'completed' && d.data.result.final_scores.length === 2, d.data.result)
  }

  // ---- Play now: two players are paired, then play a whole game of Ludo
  const ludo = games.find(g => g.slug === 'ludo')
  ;[s, d] = await call('POST', `${M}/quick-match`, a, { game_id: ludo.id })
  check('[play now] first player waits for an opponent', s === 200 && d.data.matched === false, d)
  code = d.data.room_code
  ;[s, d] = await call('POST', `${M}/quick-match`, a, { game_id: ludo.id })
  check('[play now] asking twice does not open a second room', s === 409 && d.data.room_code === code, d)
  ;[s, d] = await call('POST', `${M}/quick-match`, b, { game_id: ludo.id })
  check('[play now] second player is matched into the same room', s === 200 && d.data.matched === true && d.data.room_code === code, d)

  ;[s, d] = await call('POST', `${M}/play/rooms/${code}/start`, a)
  check('[ludo] game starts by itself, four tokens each in base', s === 200 && d.data.state.players.every(p => p.tokens.join() === '-1,-1,-1,-1'), d)
  let steps = 0
  while (d.data.room_status !== 'completed' && steps++ < 6000) {
    const turnToken = d.data.state.players[d.data.state.turn].user_id === ua.id ? a : b
    const [, view] = await call('GET', `${M}/play/rooms/${code}/state`, turnToken)
    if (view.data.room_status === 'completed') { d = view; break }
    const st = view.data.state
    ;[s, d] = st.can_roll
      ? await call('POST', `${M}/play/rooms/${code}/action`, turnToken, { type: 'roll', data: {} })
      : await call('POST', `${M}/play/rooms/${code}/action`, turnToken, { type: 'move', data: { token: st.legal_moves[0] } })
    // While this script waits out the rate limit the turn clock keeps running
    // and the server may play the turn itself. That is correct: just look again.
    if (s === 422 && d.data) { d = { data: d.data }; continue }
    if (s !== 200) { check('[ludo] a step failed', false, d); break }
  }
  check(`[ludo] played to the end in ${steps} steps, winner has four tokens home`, d.data.room_status === 'completed' && d.data.result.final_scores[0].score === 4, d.data.result)

  ;[s, d] = await call('POST', `${M}/quick-match`, a, { game_id: ludo.id })
  const waitingCode = d.data.room_code
  ;[s, d] = await call('POST', `${M}/rooms/${waitingCode}/leave`, a)
  check('[play now] cancelling the search leaves the room', s === 200, d)

  console.log(ok ? 'ALL PASS' : 'SOME FAILED'); process.exit(ok ? 0 : 1)
})().catch(e => { console.error(e); process.exit(1) })
