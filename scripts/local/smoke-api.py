"""End-to-end check of the local backend over real HTTP and MySQL.

Runs two test players through a Code Breaker room and a Crazy room with a bet,
then checks score validation and the leaderboards.

  scripts/local/dev.sh --fresh     # in another terminal
  python3 scripts/local/smoke-api.py

Local only: it signs in with the phone-suffix code and reads the local database.
"""
import json, time, urllib.request, urllib.error, subprocess, sys
B='http://127.0.0.1:8000/api'
def call(method, path, token=None, body=None):
    req=urllib.request.Request(B+path, method=method, data=json.dumps(body).encode() if body is not None else None)
    req.add_header('Accept','application/json'); req.add_header('Content-Type','application/json')
    if token: req.add_header('Authorization','Bearer '+token)
    try:
        with urllib.request.urlopen(req, timeout=30) as r: return r.status, json.loads(r.read() or b'{}')
    except urllib.error.HTTPError as e:
        raw=e.read()
        try: return e.code, json.loads(raw)
        except Exception: return e.code, {'raw': raw[:300].decode(errors='replace')}
def login(phone):
    subprocess.run(['mysql','ahaz_local','-e',"delete from otps where phone like '+2519110000%'"])  # skip the resend cooldown
    s,d=call('POST','/v1/auth/send-otp',body={'phone':phone})
    s,d=call('POST','/v1/auth/verify-otp',body={'phone':phone,'otp':phone[-6:],'device_name':'smoke','replace_existing_session':True})
    assert s==200 and d['success'], (s,d)
    return d['data']['token'], d['data']['user']
ok=True
def check(label, cond, extra=''):
    global ok
    print(('PASS ' if cond else 'FAIL ')+label+((' -> '+str(extra)[:300]) if not cond else ''))
    ok = ok and cond
def sql(q):
    return subprocess.run(['mysql','ahaz_local','-N','-e',q],capture_output=True,text=True).stdout.strip()

a,ua=login('0911000001'); b,ub=login('0911000002')
games={g['slug']:g for g in call('GET','/v1/games')[1]['data']}
M='/v1/multiplayer'

def play(slug):
    s,d=call('POST',M+'/rooms',a,{'game_id':games[slug]['id'],'room_name':f'Smoke {slug}','max_players':2,'game_duration':'rush','is_private':False})
    check(f'[{slug}] create room', s==200 and d.get('success'), d)
    code=d['data']['room']['room_code']
    s,d=call('POST',f'{M}/rooms/{code}/join',b,{}); check(f'[{slug}] join', s==200, d)
    s,d=call('POST',f'{M}/rooms/{code}/propose-bet',a,{'bet_amount':10}); check(f'[{slug}] propose bet', s==200, d)
    s,d=call('POST',f'{M}/rooms/{code}/respond-bet',b,{'response':'accept'}); check(f'[{slug}] accept bet', s==200 and d['data'].get('final_status')=='accepted', d)
    s,d=call('POST',f'{M}/rooms/{code}/start',a); check(f'[{slug}] start refused before ready', s==400, d)
    for t in (a,b):
        s,d=call('POST',f'{M}/rooms/{code}/ready',t); check(f'[{slug}] ready', s==200, d)
    s,d=call('POST',f'{M}/rooms/{code}/start',a); check(f'[{slug}] host start', s==200, d)
    s,d=call('GET',f'{M}/rooms/{code}',b); check(f'[{slug}] room hides game state', s==200 and (d['data'].get('game_state') or {}).keys()<= {'bet_proposal'}, d['data'].get('game_state'))
    return code

# ---------- Code Breaker ----------
code=play('codebreaker')
for t in (a,b):
    s,d=call('POST',f'{M}/codebreaker/rooms/{code}/start',t); check('[cb] game start', s==200 and d['data'].get('started_at'), d)
secret=json.loads(sql(f"select game_state from multiplayer_rooms where room_code='{code}'"))['secret_code']
wrong='0123' if secret!='0123' else '4567'
s,d=call('POST',f'{M}/codebreaker/rooms/{code}/guess',b,{'guess':wrong}); check('[cb] wrong guess accepted', s==200 and d['data']['attempt']==1, d)
s,d=call('POST',f'{M}/codebreaker/rooms/{code}/start',b); check('[cb] restart keeps attempts', s==200 and d['data']['your_progress']['attempts']==1, d)
s,d=call('POST',f'{M}/rooms/{code}/finish',b,{'final_score':999999}); check('[cb] client score refused', s==400, d)
s,d=call('POST',f'{M}/codebreaker/rooms/{code}/guess',a,{'guess':secret}); check('[cb] solve', s==200 and d['data']['is_correct'], d)
s,d=call('POST',f'{M}/rooms/{code}/leave',b); check('[cb] other player leaves -> forfeit', s==200, d)
s,d=call('GET',f'{M}/codebreaker/rooms/{code}/status',a); check('[cb] completed with winner', s==200 and d['data']['room_status']=='completed' and d['data']['winner']['user_id']==ua['id'], d)
check('[cb] pot reported', d['data'].get('total_pot')==20, d['data'].get('total_pot'))
s,d=call('GET',f'{M}/history',a); check('[cb] history win', s==200 and d['stats']['total_wins']>=1 and d['data'][0]['betting_info']['user_was_winner'], d.get('stats'))
row=sql("select group_concat(concat(name,':',tokens_balance,':',earned_tokens_balance,':',locked_bet_tokens) order by id) from users where phone in ('+251911000001','+251911000002')")
print('     balances after codebreaker:', row)

# ---------- Crazy ----------
code=play('crazy')
s,d=call('POST',f'{M}/crazy/rooms/{code}/start',a); check('[crazy] game start', s==200, d)
st=d['data']['game_state']
check('[crazy] deck hidden + deadline set', all(c=={'hidden':True} for c in st['deck']) and st.get('turn_deadline'), st.get('turn_deadline'))
state=json.loads(sql(f"select game_state from multiplayer_rooms where room_code='{code}'"))
cur=state['players'][state['current_player']]
tok = a if cur['user_id']==ua['id'] else b
other = b if tok is a else a
forged=[{'id':c['id'],'number':'K','suit':'hearts'} for c in cur['hand']]
s,d=call('POST',f'{M}/crazy/rooms/{code}/play-card',tok,{'cards':forged}); check('[crazy] forged full-hand dump refused', s==400, d)
s,d=call('POST',f'{M}/crazy/rooms/{code}/play-card',other,{'cards':[{'id':'x'}]}); check('[crazy] out-of-turn refused', s==400, d)
s,d=call('POST',f'{M}/crazy/rooms/{code}/play-card',tok,{'cards':[{'id':cur['hand'][0]['id']}]}); check('[crazy] legal first card', s==200, d)
s,d=call('GET',f'{M}/crazy/rooms/{code}/status',other); check('[crazy] status for opponent', s==200 and d['data']['game_state']['discard_pile'], d)
s,d=call('POST',f'{M}/rooms/{code}/leave',other); check('[crazy] opponent leaves', s==200, d)
s,d=call('GET',f'{M}/crazy/rooms/{code}/status',tok); check('[crazy] remaining player wins', s==200 and d['data']['room_status']=='completed', d['data'].get('room_status'))
row=sql("select group_concat(concat(name,':',tokens_balance,':',earned_tokens_balance,':',locked_bet_tokens) order by id) from users where phone in ('+251911000001','+251911000002')")
print('     balances after crazy:', row)
check('no tokens left locked', all(x.split(':')[3] in ('0.00','0') for x in row.split(',')), row)

# ---------- single player + leaderboard ----------
s,d=call('POST','/v1/games/number-merge-2048/start',a); check('[2048] start', s==200, d); rid=d['data']['round_id']
s,d=call('POST','/v1/games/number-merge-2048/submit',a,{'round_id':rid,'score':999999999,'completion_time':10}); check('[2048] absurd score refused', s==422, d)
s,d=call('POST','/v1/games/number-merge-2048/start',a); rid=d['data']['round_id']
time.sleep(6)
s,d=call('POST','/v1/games/number-merge-2048/submit',a,{'round_id':rid,'score':900,'completion_time':6}); check('[2048] plausible score accepted', s==200 and d['data']['score']==900, d)
s,d=call('GET','/v1/leaderboards/games/number-merge-2048/rank',a); check('[lb] rank', s==200 and d['data']['rank']==1 and d['data']['total_players']==1, d)
s,d=call('GET','/v1/leaderboards/games/number-merge-2048'); check('[lb] board', s==200 and d['data']['leaderboard'][0]['best_score']==900, d)
s,d=call('GET',f"/v1/stats/share/{ua['id']}"); check('[lb] share page', s==200, d)
s,d=call('GET','/v1/leaderboards'); check('[lb] all games', s==200, d)
s,d=call('POST','/broadcasting/auth',a,{'socket_id':'1.1','channel_name':f"private-user.{ua['id']}"}); check('[ws] channel auth own user', s==200 and 'auth' in d, d)
s,d=call('POST','/broadcasting/auth',a,{'socket_id':'1.1','channel_name':f"private-user.{ub['id']}"}); check('[ws] channel auth other user refused', s==403, d)
s,d=call('POST','/debug/ping-websocket'); check('debug routes gone', s==404, d)
print('ALL PASS' if ok else 'SOME FAILED'); sys.exit(0 if ok else 1)
