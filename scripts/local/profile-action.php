<?php
// Local only. Times Word Race API calls through the full HTTP stack (middleware
// included) and lists where the time goes: queries, cache and broadcasting.
use App\Models\{Game, MultiplayerRoom, User};
use Illuminate\Support\Facades\{DB, Event};

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[$a, $b] = [User::where('phone', 'like', '%911000004')->first(), User::where('phone', 'like', '%911000003')->first()];
foreach ([$a, $b] as $u) { $u->update(['tokens_balance' => 300]); MultiplayerRoom::whereHas('participants', fn ($q) => $q->where('user_id', $u->id))->whereIn('status', ['waiting', 'in_progress'])->each(fn ($r) => $r->update(['status' => 'cancelled'])); }
$tokenA = $a->createToken('profile')->plainTextToken; $tokenB = $b->createToken('profile')->plainTextToken;

$call = function (string $method, string $uri, string $token, array $body = []) use ($kernel) {
    $queries = []; $broadcast = 0.0;
    DB::listen(function ($q) use (&$queries) { $queries[] = [$q->time, substr($q->sql, 0, 90)]; });
    app('auth')->forgetGuards(); // one process plays both players
    $start = microtime(true);
    $request = Illuminate\Http\Request::create($uri, $method, [], [], [], ['HTTP_AUTHORIZATION' => "Bearer {$token}", 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'], $body ? json_encode($body) : null);
    $response = $kernel->handle($request);
    $ms = (microtime(true) - $start) * 1000;
    $kernel->terminate($request, $response);
    app('db')->getEventDispatcher()->forget(Illuminate\Database\Events\QueryExecuted::class);
    return [$response->getStatusCode(), $ms, $queries, json_decode($response->getContent(), true)];
};

$game = Game::where('slug', 'word-race')->first();
[$s, $ms, $q, $j] = $call('POST', '/api/v1/multiplayer/quick-match', $tokenA, ['game_id' => $game->id]);
$code = $j['data']['room_code'] ?? null;
echo "quick-match {$s} {$code}\n";
[$s, , , $j] = $call('POST', "/api/v1/multiplayer/rooms/{$code}/join", $tokenB); echo "join {$s} ".json_encode($j['data'] ?? $j['message'] ?? null)."\n";
[$s, $ms, $q] = $call('POST', "/api/v1/multiplayer/play/rooms/{$code}/start", $tokenA); printf("start %d %.1f ms %d queries\n", $s, $ms, count($q));

foreach ([['POST', 'action', ['type' => 'guess', 'data' => ['word' => 'house']]], ['GET', 'state', []], ['POST', 'action', ['type' => 'guess', 'data' => ['word' => 'plant']]], ['POST', 'action', ['type' => 'guess', 'data' => ['word' => 'zzzzz']]]] as [$m, $what, $body]) {
    [$s, $ms, $q, $j] = $call($m, "/api/v1/multiplayer/play/rooms/{$code}/{$what}", $tokenA, $body);
    printf("%s %-6s %d  %6.1f ms  %d queries (%.1f ms in SQL)\n", $m, $what, $s, $ms, count($q), array_sum(array_column($q, 0)));
    foreach ($q as [$t, $sql]) printf("      %5.1f  %s\n", $t, $sql);
}
$call('POST', "/api/v1/multiplayer/rooms/{$code}/leave", $tokenB);
$a->tokens()->where('name', 'profile')->delete(); $b->tokens()->where('name', 'profile')->delete();
