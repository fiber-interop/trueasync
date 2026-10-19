<?php

declare(strict_types=1);

namespace FiberInterop\TrueAsync\Tests;

use PHPUnit\Framework\TestCase;

use function fiber\{go, await, await_all, run, sleep};

final class AdapterTest extends TestCase
{
    public function testGoAndAwait(): void
    {
        $this->assertSame(3, run(fn() => await(go(fn() => 3))));
    }

    public function testAwaitTwiceReturnsSameValue(): void
    {
        $this->assertSame([7, 7], run(function () {
            $t = go(fn() => 7);
            return [await($t), await($t)];
        }));
    }

    public function testAwaitRethrowsTaskException(): void
    {
        $this->expectException(\RuntimeException::class);
        run(fn() => await(go(function () { throw new \RuntimeException('boom'); })));
    }

    public function testSleepsOverlap(): void
    {
        $t = microtime(true);
        run(fn() => await_all([go(fn() => sleep(0.2)), go(fn() => sleep(0.2))]));
        $d = microtime(true) - $t;
        $this->assertGreaterThan(0.19, $d);
        $this->assertLessThan(0.35, $d);
    }

    public function testTimeoutLeavesTaskRunning(): void
    {
        $this->assertSame('late', run(function () {
            $t = go(function () { sleep(0.05); return 'late'; });
            try { await($t, 0.01); $this->fail('no timeout'); } catch (\fiber\Timeout) {}
            return await($t);
        }));
    }

    public function testScopeStackIsPerCoroutine(): void
    {
        $a = new \Scope();
        $b = new \Scope();
        $res = run(function () use ($a, $b) {
            $ta = $a->run(fn() => go(function () use ($a) { sleep(0.02); return \Scope::getCurrent() === $a; }));
            $tb = $b->run(fn() => go(function () use ($b) { sleep(0.01); return \Scope::getCurrent() === $b; }));
            return [await($ta), await($tb)];
        });
        $this->assertSame([true, true], $res);
    }
}
