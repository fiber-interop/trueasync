<?php
use function Async\{spawn, await, delay, current_coroutine, current_context, coroutine_context, root_context};
$x = spawn(fn() => 1); await($x);
try { $m = current_coroutine(); echo "top-level after await: ", get_class($m), " id=", $m->getId(), "\n"; } catch (Throwable $e) { echo "top-level after await threw: ", $e->getMessage(), "\n"; }
echo "top-level Fiber::getCurrent after await: "; var_dump(Fiber::getCurrent() === null ? null : get_class(Fiber::getCurrent()));
$wm = new WeakMap;
$c = spawn(function() use ($wm) {
    $me = current_coroutine();
    echo "in coro: id=", $me->getId(), " same obj twice: ", var_export($me === current_coroutine(), true), "\n";
    $f = Fiber::getCurrent();
    echo "in coro Fiber::getCurrent: ", $f === null ? 'NULL' : get_class($f) . ' #' . spl_object_id($f), "\n";
    if ($f) echo "  same Fiber obj after delay: ", var_export((delay(10) ?? true) && $f === Fiber::getCurrent(), true), "\n";
    $wm[$me] = 'tagged';
    return $me;
});
$ret = await($c);
echo "handle === current_coroutine() inside: ", var_export($ret === $c, true), "; WeakMap: ", $wm[$c] ?? 'missing', "\n";
// Context
current_context()->set('k', 'parent');
$k = new stdClass;
current_context()->set($k, 'objkey');
await(spawn(function() use ($k) {
    echo "child current_context find k: ", var_export(current_context()->find('k'), true), " getLocal: ", var_export(current_context()->findLocal('k'), true), " objkey: ", var_export(current_context()->find($k), true), "\n";
    echo "child coroutine_context find k: ", var_export(coroutine_context()->find('k'), true), "\n";
    coroutine_context()->set('c', 'child-coro');
    current_context()->set('k2', 'set-in-child');
    await(spawn(fn() => print("grandchild coroutine_context find c: " . var_export(coroutine_context()->find('c'), true) . "\n")));
}));
echo "parent sees k2: ", var_export(current_context()->find('k2'), true), "\n";
echo "root ctx === current ctx at top: ", var_export(root_context() === current_context(), true), "\n";
