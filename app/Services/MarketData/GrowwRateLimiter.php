<?php

namespace App\Services\MarketData;

class GrowwRateLimiter
{
    protected int $maxPerSecond;
    protected int $maxPerMinute;
    /** @var float[] */
    protected array $requestTimestamps = [];

    public function __construct(int $maxPerSecond = 10, int $maxPerMinute = 300)
    {
        $this->maxPerSecond = $maxPerSecond;
        $this->maxPerMinute = $maxPerMinute;
    }

    /**
     * Blocks execution if needed to comply with Groww rate limits.
     */
    public function throttle(): void
    {
        $now = microtime(true);

        // Prune timestamps older than 60 seconds
        $this->requestTimestamps = array_filter(
            $this->requestTimestamps,
            fn (float $ts) => ($now - $ts) < 60.0
        );

        // Check 1-second limit (at most 10 in the last 1.0 second)
        $lastSecond = array_filter(
            $this->requestTimestamps,
            fn (float $ts) => ($now - $ts) < 1.0
        );

        if (count($lastSecond) >= $this->maxPerSecond) {
            $oldestInLastSecond = reset($lastSecond);
            $sleepMicros = (int) ceil(((1.0 - ($now - $oldestInLastSecond)) * 1000000) + 10000);
            if ($sleepMicros > 0) {
                usleep($sleepMicros);
            }
            $now = microtime(true);
        }

        // Check 60-second limit (at most 300 in the last 60.0 seconds)
        if (count($this->requestTimestamps) >= $this->maxPerMinute) {
            $oldestInLastMinute = reset($this->requestTimestamps);
            $sleepMicros = (int) ceil(((60.0 - ($now - $oldestInLastMinute)) * 1000000) + 10000);
            if ($sleepMicros > 0) {
                usleep($sleepMicros);
            }
            $now = microtime(true);
        }

        $this->requestTimestamps[] = $now;
    }

    public function reset(): void
    {
        $this->requestTimestamps = [];
    }
}
