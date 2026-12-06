<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Seeds for server-authoritative rounds.
 *
 * The seed determines the hidden outcome (bomb positions, secret code, word),
 * so it must be unguessable and must stay on the server until the round ends.
 * While a round is live the client only ever sees the commitment; revealing
 * the seed afterwards lets a player verify the outcome was fixed in advance.
 */
class RoundSeed
{
    public static function generate(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function commitment(string $seed): string
    {
        return hash('sha256', 'ahaz-round-commitment:' . $seed);
    }
}
