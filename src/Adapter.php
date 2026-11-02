<?php

declare(strict_types=1);

namespace FiberInterop\TrueAsync;

use Async\AsyncCancellation;
use Async\Coroutine;
use Async\Future;
use Async\FutureState;
use Async\OperationCanceledException;
use fiber\RejectedException;
use fiber\Timeout;

/**
 * fiber-interop/api on TrueAsync coroutines (ext true_async).
 *
 * Every task is an Async\Coroutine whose body never throws: it returns [ok, value], so a failure nobody awaits
 * does not trigger TrueAsync's graceful shutdown. The api's run() collects such failures itself. Only a failing
 * service() task is rethrown, which TrueAsync reports as a fatal error (its unhandled-error mechanism).
 *
 * A Fiber is its own coroutine in TrueAsync, so a wait inside a foreign Fiber suspends only that Fiber's
 * coroutine while its resumer blocks: the in-place rule holds without running a loop by hand.
 * TrueAsync has no switch hook, so the Scope polyfill's superglobals are re-activated after every wait.
 */
final class Adapter implements \fiber\Adapter
{
    /** Keys the api's frames and the Scope polyfill on the current coroutine (a Fiber's coroutine inside a Fiber). */
    public static function installExecutionKey(): void
    {
        try {
            \Async\current_coroutine();
        } catch (\Async\AsyncException) {
            \Async\suspend(); // starts the scheduler; {main} becomes a coroutine
        }
        $key = static fn(): ?object => \Async\current_coroutine();
        if (\function_exists('fiber_interop\scope\set_execution_key_provider')) {
            \fiber_interop\scope\set_execution_key_provider($key);
        }
        \fiber\Registry::$executionKey = $key;
    }

    private static function activate(): void
    {
        if (\function_exists('fiber_interop\scope\activate')) {
            \fiber_interop\scope\activate();
        }
    }

    public function go(\Closure $f): object
    {
        $scope = \Scope::getCurrent();
        return $this->spawn(static fn() => $scope->run($f), false);
    }

    public function service(\Closure $f): object
    {
        return $this->spawn($f, true);
    }

    private function spawn(\Closure $f, bool $service): Coroutine
    {
        return \Async\spawn(static function () use ($f, $service): array {
            self::activate();
            try {
                return [true, $f()];
            } catch (\Throwable $e) {
                if ($service) {
                    throw $e;
                }
                return [false, $e];
            }
        });
    }

    /**
     * Coroutine::cancel() takes an Async\AsyncCancellation, so the reason travels as its previous exception; the
     * waits below unwrap it (reason()) and throw the reason itself.
     */
    public function cancel(object $task, \fiber\CancelledException $reason): void
    {
        if ($task instanceof Coroutine) {
            $task->cancel(new AsyncCancellation('Cancelled by fiber\\cancel()', 0, $reason));
        }
    }

    /** The fiber\ reason inside a cancel() wake-up, or $e itself. */
    private static function reason(\Throwable $e): \Throwable
    {
        return $e instanceof AsyncCancellation && $e->getPrevious() instanceof \fiber\CancelledException ? $e->getPrevious() : $e;
    }

    public function canAwait(object $o): bool
    {
        return $o instanceof Coroutine || \method_exists($o, 'then');
    }

    public function await(object $o, float $timeout): mixed
    {
        if (!$o instanceof Coroutine) {
            $state = new FutureState();
            $done = false;
            $o->then(
                static function ($v) use (&$done, $state): void {
                    $done || $state->complete([true, $v]);
                    $done = true;
                },
                static function ($r) use (&$done, $state): void {
                    $done || $state->complete([false, $r instanceof \Throwable ? $r : new RejectedException($r)]);
                    $done = true;
                },
            );
            $o = new Future($state);
        }
        try {
            [$ok, $value] = $this->wait(static fn($cancel) => \Async\await($o, $cancel), $timeout);
        } finally {
            $done = true; // a thenable's result after a timeout is ignored
        }
        if (!$ok) {
            throw $value;
        }
        return $value;
    }

    public function sleep(float $seconds): void
    {
        try {
            \Async\delay(\max(0, (int) \round($seconds * 1000)));
        } catch (AsyncCancellation $e) {
            throw self::reason($e);
        } finally {
            self::activate();
        }
    }

    public function readable(mixed $resource, float $timeout): void
    {
        $this->select([$resource], null, $timeout);
    }

    public function writable(mixed $resource, float $timeout): void
    {
        $this->select(null, [$resource], $timeout);
    }

    /**
     * stream_select() is cooperative under TrueAsync, but a pending select is not woken when another coroutine
     * fclose()s the stream locally. So it waits in slices of POLL_SLICE seconds and returns normally once the
     * resource is closed (the caller's next operation on it fails).
     */
    private const POLL_SLICE = 0.02;

    private function select(?array $r, ?array $w, float $timeout): void
    {
        $resource = ($r ?? $w)[0];
        $deadline = $timeout === \PHP_FLOAT_MAX ? \PHP_FLOAT_MAX : \microtime(true) + $timeout;
        try {
            while (\is_resource($resource)) {
                // Whole milliseconds: inside a coroutine, a timeout of 1..999 microseconds never expires (TrueAsync 0.10).
                $ms = (int) \ceil(\min(self::POLL_SLICE, \max(0.0, $deadline - \microtime(true))) * 1000);
                [$rr, $ww, $e] = [$r, $w, null];
                if (@\stream_select($rr, $ww, $e, 0, $ms * 1000) !== 0) {
                    return; // ready, or an error the caller's next operation reports
                }
                if (\microtime(true) >= $deadline) {
                    throw new Timeout(\sprintf('Timed out after %.3fs', $timeout));
                }
            }
        } catch (AsyncCancellation $e) {
            throw self::reason($e);
        } finally {
            self::activate();
        }
    }

    /** Runs $wait with a cancellation token for $timeout; a TrueAsync timeout becomes fiber\Timeout. */
    private function wait(\Closure $wait, float $timeout): mixed
    {
        try {
            return $wait($timeout === \PHP_FLOAT_MAX ? null : \Async\timeout(\max(1, (int) \ceil($timeout * 1000))));
        } catch (OperationCanceledException $e) {
            if ($e->getPrevious() instanceof \Async\TimeoutException) {
                throw new Timeout(\sprintf('Timed out after %.3fs', $timeout));
            }
            throw self::reason($e);
        } catch (AsyncCancellation $e) {
            throw self::reason($e);
        } finally {
            self::activate();
        }
    }
}
