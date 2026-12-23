<?php

namespace MusicBrainz\HttpAdapters;

/**
 * Counts the seconds that the adapters asked to wait
 */
class FakeSleep
{
    public static int $seconds = 0;
}

/**
 * Replaces sleep() for the adapters, which call it without a leading backslash, so the tests do not wait
 */
function sleep(int $seconds): int
{
    FakeSleep::$seconds += $seconds;

    return 0;
}
