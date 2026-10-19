<?php
use function Async\{spawn, await, await_all, delay, current_coroutine};
echo "top-level Fiber::getCurrent: "; var_dump(Fiber::getCurrent());
try { $c = current_coroutine(); echo "top-level current_coroutine: ", get_class($c), " id=", $c->getId(), "\n"; } catch (Throwable $e) { echo "top-level current_coroutine threw ", get_class($e), ": ", $e->getMessage(), "\n"; }
$t = microtime(true);
$a = spawn(function() { delay(200); return 'a'; });
$b = spawn(function() { delay(200); return 'b'; });
var_dump(await_all([$a, $b]));
printf("elapsed %.3f\n", microtime(true) - $t);
$t = microtime(true);
$r = await_all([spawn(fn() => usleep(200000)), spawn(fn() => usleep(200000))]);
printf("usleep x2 elapsed %.3f\n", microtime(true) - $t);
$t = microtime(true);
await_all([spawn(fn() => sleep(1)), spawn(fn() => sleep(1))]);
printf("sleep(1) x2 elapsed %.3f\n", microtime(true) - $t);
