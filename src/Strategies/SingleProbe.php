<?php

namespace Harris21\Fuse\Strategies;

use Harris21\Fuse\CircuitBreaker;
use Harris21\Fuse\Contracts\RecoveryStrategy;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SingleProbe implements RecoveryStrategy
{
    /**
     * Takes the probe lock, and allows the attempt only while the circuit is
     * still half-open. A failed probe reopens the circuit before it frees the
     * lock, so a job that checked the state earlier and takes the lock
     * afterwards gives it back instead of calling a service that is down.
     */
    public function allowsAttempt(CircuitBreaker $breaker): bool
    {
        $lock = Cache::lock($breaker->key('probe'), $breaker->probeLockTtl());

        if (! $lock->get()) {
            return false;
        }

        try {
            $halfOpen = $breaker->isHalfOpen();
        } catch (Throwable $e) {
            $lock->release();

            throw $e;
        }

        if (! $halfOpen) {
            $lock->release();
        }

        return $halfOpen;
    }

    public function recordSuccess(CircuitBreaker $breaker): bool
    {
        Cache::lock($breaker->key('probe'))->forceRelease();

        return true;
    }

    public function recordFailure(CircuitBreaker $breaker): void
    {
        Cache::lock($breaker->key('probe'))->forceRelease();
    }
}
