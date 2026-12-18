<?php

namespace App\Jobs\Intraday\Middleware;

use App\Services\Intraday\RenewableLock;
use Carbon\Carbon;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class RenewableWithoutOverlapping extends WithoutOverlapping
{
    /**
     * Acquire the overlap lock, attach a RenewableLock handle to the job if supported,
     * and release ownership in finally.
     *
     * @param  mixed  $job
     * @param  callable  $next
     * @return mixed
     */
    public function handle($job, $next)
    {
        $lockKey = $this->getLockKey($job);
        $lock = Container::getInstance()->make(Cache::class)->lock(
            $lockKey,
            $this->expiresAfter
        );

        if ($lock->get()) {
            $lease = new RenewableLock(
                $lock,
                $lockKey,
                (int) $this->expiresAfter,
                Carbon::now()->getTimestamp()
            );
            if (method_exists($job, 'setOverlapLease')) {
                $job->setOverlapLease($lease);
            }

            try {
                return $next($job);
            } finally {
                if (method_exists($job, 'setOverlapLease')) {
                    $job->setOverlapLease(null);
                }
                $lock->release();
            }
        } elseif (!is_null($this->releaseAfter)) {
            $job->release($this->releaseAfter);
        }

        return null;
    }
}
