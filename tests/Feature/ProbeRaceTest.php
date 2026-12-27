<?php

use Carbon\Carbon;
use Harris21\Fuse\CircuitBreaker;
use Harris21\Fuse\Enums\CircuitState;
use Harris21\Fuse\HeldJob;
use Harris21\Fuse\Middleware\CircuitBreakerMiddleware;
use Harris21\Fuse\Strategies\OldestJobProbe;
use Harris21\Fuse\Strategies\SingleProbe;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    Cache::flush();
    Carbon::setTestNow('2026-01-01 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('does not let a job probe a circuit that reopened after it saw half-open', function (string $strategy) {
    $breaker = new CircuitBreaker('test-service');
    $breaker->forceOpen();
    Carbon::setTestNow(now()->addSeconds($breaker->timeout()));
    expect($breaker->isOpen())->toBeFalse();

    $breaker->forceOpen();

    $allowed = $strategy === 'single'
        ? (new SingleProbe)->allowsAttempt($breaker)
        : (new OldestJobProbe)->allowsAttemptFor($breaker, new HeldJob('job-1', 1, 'App\\Jobs\\SyncOrder'));

    expect($allowed)->toBeFalse()
        ->and(Cache::lock($breaker->key('probe'), 1)->get())->toBeTrue();
})->with(['single', 'oldest']);

it('keeps a circuit open when a failed probe reopened it after its timeout was read', function () {
    $breaker = new CircuitBreaker('test-service');
    $breaker->forceOpen();
    Carbon::setTestNow(now()->addSeconds($breaker->timeout() + 1));

    $reopened = false;
    Event::listen(CacheHit::class, function (CacheHit $event) use ($breaker, &$reopened) {
        if (! $reopened && $event->key === $breaker->key('opened_at')) {
            $reopened = true;
            Cache::put($breaker->key('opened_at'), now()->getTimestamp());
        }
    });

    expect($breaker->isOpen())->toBeTrue()
        ->and($breaker->getState())->toBe(CircuitState::Open);
});

it('holds a job when a failed probe reopens the circuit while it is admitted', function () {
    $breaker = new CircuitBreaker('test-service');
    $breaker->forceOpen();
    Carbon::setTestNow(now()->addSeconds($breaker->timeout()));
    expect($breaker->isOpen())->toBeFalse();

    $reopened = false;
    Event::listen(CacheHit::class, function (CacheHit $event) use ($breaker, &$reopened) {
        if (! $reopened && $event->key === $breaker->key('state') && $event->value === CircuitState::HalfOpen->value) {
            $reopened = true;
            Cache::put($breaker->key('state'), CircuitState::Open->value);
        }
    });

    $job = new class
    {
        public bool $handled = false;

        public ?int $releasedAfter = null;

        public function release(int $delay): void
        {
            $this->releasedAfter = $delay;
        }
    };

    (new CircuitBreakerMiddleware('test-service'))->handle($job, function ($job) {
        $job->handled = true;
    });

    expect($reopened)->toBeTrue()
        ->and($job->handled)->toBeFalse()
        ->and($job->releasedAfter)->toBe($breaker->releaseDelay())
        ->and($breaker->getState())->toBe(CircuitState::Open);
});
