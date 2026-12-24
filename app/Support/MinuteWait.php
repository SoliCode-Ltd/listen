<?php

namespace App\Support;

use Illuminate\Support\Sleep;

/**
 * Time a voice made with nobody waiting on the page may spend on a speech key's limit
 * for the minute. A dialogue read turn by turn asks many times: past the limit it waits
 * for the next minute instead of failing with the turns already read thrown away.
 *
 * Bound in the container by whoever makes a voice that way (GenerateAudioJob); where none
 * is bound, a limit fails at once, as a member is waiting for the reply.
 */
final class MinuteWait
{
    /** Seconds one step waits before the key is asked again. */
    private const STEP = 15;

    private int $left;

    private int $waited = 0;

    /**
     * @param  int  $each  seconds one limit may be waited for
     * @param  int  $total  seconds all of them together
     */
    public function __construct(private readonly int $each, private int $total)
    {
        $this->left = $each;
    }

    /** Waits a step; false when this limit has been waited for long enough. */
    public static function step(): bool
    {
        return app()->bound(self::class) && app(self::class)->wait();
    }

    /** A request went through: the next limit is waited for in full again. */
    public static function passed(): void
    {
        if (app()->bound(self::class)) {
            $wait = app(self::class);
            $wait->left = $wait->each;
        }
    }

    /** Seconds waited so far: they are not time a request took. */
    public static function waited(): int
    {
        return app()->bound(self::class) ? app(self::class)->waited : 0;
    }

    private function wait(): bool
    {
        $seconds = min(self::STEP, $this->left, $this->total);
        if ($seconds <= 0) {
            return false;
        }
        $this->left -= $seconds;
        $this->total -= $seconds;
        $this->waited += $seconds;
        Sleep::for($seconds)->seconds();

        return true;
    }
}
