<?php

namespace App\Multiplayer;

use RuntimeException;

/** A move the rules do not allow. The message is shown to the player. */
class GameRuleException extends RuntimeException
{
}
