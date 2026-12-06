<?php

namespace App\Services\Games\Replay;

use RuntimeException;

/** The log a round was submitted with could not have come from real play. */
class ReplayRejected extends RuntimeException
{
}
