<?php
use function Async\{spawn, await, delay, current_coroutine, suspend};
// Fiber at top-level before anything
$f0 = new Fiber(function() { echo " f0 started, getCurrent is self: ", var_export(Fiber::getCurrent() !== null, true), "\n"; $v = Fiber::suspend('s0'); echo " f0 resumed with $v\n"; return 'r0'; });
echo "top: start -> ", $f0->start(), "\n"; $f0->resume('x'); echo "top: f0 return ", $f0->getReturn(), "\n";

$fiber = null;
$a = spawn(function() use (&$fiber) {
    $fiber = new Fiber(function() {
        $co = null; try { $co = current_coroutine()->getId(); } catch (Throwable $e) { $co = 'throws: '.$e->getMessage(); }
        echo " in fiber: current_coroutine=", $co, " Fiber::getCurrent ", Fiber::getCurrent() ? 'obj' : 'NULL', "\n";
        $v = Fiber::suspend('first');
        echo " fiber resumed with '$v', now current_coroutine=", current_coroutine()->getId(), "\n";
        delay(50); // async op inside a fiber
        echo " fiber after delay inside fiber, coroutine=", current_coroutine()->getId(), "\n";
        $v = Fiber::suspend('second');
        return "done:$v";
    });
    echo "coro A id=", current_coroutine()->getId(), " starting fiber -> ", $fiber->start(), "\n";
});
await($a);
$b = spawn(function() use (&$fiber) {
    echo "coro B id=", current_coroutine()->getId(), " resuming A's fiber\n";
    try { $r = $fiber->resume('fromB'); echo "coro B: resume returned ", var_export($r, true), "\n"; } catch (Throwable $e) { echo "coro B resume threw ", get_class($e), ": ", $e->getMessage(), "\n"; }
    try { $fiber->resume('again'); echo "fiber terminated: ", var_export($fiber->isTerminated(), true), " ret=", $fiber->getReturn(), "\n"; } catch (Throwable $e) { echo "coro B 2nd resume threw ", get_class($e), ": ", $e->getMessage(), "\n"; }
});
await($b);
// Fiber started in coroutine, coroutine suspended (delay) while fiber is suspended
echo "--- interleave: two coroutines each driving own fiber with delay inside\n";
$t = microtime(true);
$mk = fn($n) => spawn(function() use ($n) { $f = new Fiber(function() use ($n) { delay(200); Fiber::suspend($n); return "$n-end"; }); $s = $f->start(); $f->resume(); return [$s, $f->getReturn()]; });
var_dump(\Async\await_all_or_fail([$mk('x'), $mk('y')]));
printf("elapsed %.3f\n", microtime(true)-$t);
