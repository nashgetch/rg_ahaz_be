<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\MultiplayerRoom;
use App\Models\User;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/** Hangman Race: same word for all, letters hidden from rivals, first to finish wins once. */
class HangmanRaceTest extends TestCase
{
    use BuildsGameSchema;

    private const API = '/api/v1/multiplayer';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();
    }

    public function test_the_first_to_complete_the_word_wins_and_rivals_never_see_letters(): void
    {
        [$room, $alice, $bob, $carol] = $this->startedRoom(3);
        $base = self::API . "/play/rooms/{$room->room_code}";
        $this->as($alice)->postJson("{$base}/start")->assertOk()->assertJsonPath('data.state.phase', 'playing');

        $this->setWord($room, 'apple');
        $guess = fn (User $user, string $letter) => $this->as($user)->postJson("{$base}/action", ['type' => 'guess', 'data' => ['letter' => $letter]]);

        // A right letter shows everywhere it appears; a wrong one is a miss; repeats and junk are refused.
        $guess($alice, 'p')->assertOk()->assertJsonPath('data.state.players.0.pattern', [null, 'p', 'p', null, null])->assertJsonPath('data.state.players.0.found', 2);
        $guess($alice, 'z')->assertOk()->assertJsonPath('data.state.players.0.misses', 1);
        $guess($alice, 'p')->assertStatus(422);
        $guess($alice, '7')->assertStatus(422);

        // Bob sees how far Alice is, but not her letters, and not the word.
        $peek = $this->as($bob)->getJson("{$base}/state")->assertOk();
        $peek->assertJsonPath('data.state.players.0.found', 2)->assertJsonPath('data.state.players.0.misses', 1);
        $this->assertArrayNotHasKey('letters', $peek->json('data.state.players.0'));
        $this->assertArrayNotHasKey('pattern', $peek->json('data.state.players.0'));
        $this->assertStringNotContainsString('apple', $peek->getContent());

        // Bob finishes first; the others get the last stretch.
        foreach (['a', 'p', 'l'] as $letter) {
            $guess($bob, $letter)->assertOk();
        }
        $this->travel(5)->seconds();
        $done = $guess($bob, 'e')->assertOk();
        $done->assertJsonPath('data.state.first', $bob->id)->assertJsonPath('data.state.phase', 'playing');

        // Carol runs out of misses.
        foreach (['b', 'c', 'd', 'f', 'g', 'h'] as $letter) {
            $last = $guess($carol, $letter);
        }
        $last->assertOk()->assertJsonPath('data.state.players.2.done', true);

        $this->travel(31)->seconds();
        $final = $this->as($alice)->getJson("{$base}/state")->assertOk();
        $final->assertJsonPath('data.room_status', 'completed')
            ->assertJsonPath('data.state.word', 'apple')
            ->assertJsonPath('data.result.winner_user_id', $bob->id);
        $this->assertSame([$bob->id, $alice->id, $carol->id], array_column($final->json('data.result.final_scores'), 'user_id'));
        $this->assertSame(15, $bob->fresh()->earned_tokens_balance);
        $this->assertSame(0, $alice->fresh()->earned_tokens_balance);
    }

    public function test_nobody_finishing_means_no_winner_and_leaving_hands_over_the_win(): void
    {
        [$room, $alice, $bob] = $this->startedRoom(2);
        $base = self::API . "/play/rooms/{$room->room_code}";
        $this->as($alice)->postJson("{$base}/start")->assertOk();

        $this->travel(181)->seconds();
        $this->as($alice)->getJson("{$base}/state")->assertOk()->assertJsonPath('data.room_status', 'completed');
        $this->assertNull($room->fresh()->winner_user_id);

        [$second, $carol, $dave] = $this->startedRoom(2, ['carol', 'dave']);
        $this->as($carol)->postJson(self::API . "/play/rooms/{$second->room_code}/start")->assertOk();
        $this->as($dave)->postJson(self::API . "/rooms/{$second->room_code}/leave")->assertOk();
        $this->assertSame($carol->id, (int) $second->fresh()->winner_user_id);
    }

    private function setWord(MultiplayerRoom $room, string $word): void
    {
        $room->refresh();
        $state = $room->game_state;
        $state['_secret']['word'] = $word;
        $state['length'] = strlen($word);
        $room->update(['game_state' => $state]);
    }

    private function startedRoom(int $players, array $names = ['alice', 'bob', 'carol', 'dave']): array
    {
        $users = array_map(fn ($name) => $this->user($name), array_slice($names, 0, $players));
        $room = MultiplayerRoom::create([
            'host_user_id' => $users[0]->id, 'game_id' => Game::where('slug', 'hangman-race')->firstOrFail()->id,
            'room_name' => 'Race', 'max_players' => 8, 'current_players' => 0, 'status' => 'waiting',
        ]);
        foreach ($users as $seat => $user) {
            $room->addParticipant($user, $seat === 0);
        }
        foreach ($users as $user) {
            $this->as($user)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();
        }
        $this->as($users[0])->postJson(self::API . "/rooms/{$room->room_code}/start")->assertOk();

        return [$room->fresh(), ...$users];
    }
}
