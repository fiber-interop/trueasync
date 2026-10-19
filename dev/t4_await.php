<?php
use function Async\{spawn, await, delay, timeout, await_any_or_fail, await_first_success, await_all, await_all_or_fail, current_context};
function t($l, $fn) { $s = microtime(true); try { $r = $fn(); echo "$l => ", json_encode($r); } catch (Throwable $e) { echo "$l threw ", get_class($e), "(", $e->getMessage(), ")", $e->getPrevious() ? " prev=" . get_class($e->getPrevious()) : ''; } printf("  [%.3fs]\n", microtime(true) - $s); }
class MyErr extends RuntimeException {}
t('exception propagation', fn() => await(spawn(function() { delay(10); throw new MyErr('boom'); })));
$c = spawn(function() { throw new MyErr('line'); }); try { await($c); } catch (MyErr $e) { echo "  same line? thrown at line ", $e->getLine(), "; getException same obj: ", var_export($c->getException() === $e, true), "\n"; }
t('await with timeout(100) on 500ms task', fn() => await(spawn(function() { delay(500); return 'late'; }), timeout(100)));
$slow = spawn(function() { try { delay(500); return 'late'; } catch (Throwable $e) { echo "  slow coroutine saw ", get_class($e), "\n"; throw $e; } });
t('timeout does not cancel awaited coroutine? ', fn() => await($slow, timeout(50)));
delay(10); echo "  slow after timeout: completed=", var_export($slow->isCompleted(), true), " cancelled=", var_export($slow->isCancelled(), true), "\n";
$slow->cancel();
t('await cancelled coroutine', fn() => await($slow));
$v = spawn(function() { try { delay(1000); } catch (\Async\AsyncCancellation $e) { echo "  victim caught ", get_class($e), "\n"; throw $e; } });
spawn(function() use ($v) { delay(50); $v->cancel(new \Async\AsyncCancellation('stop')); });
t('await victim cancelled by other', fn() => await($v));
// cancellation via a Future
$st = new \Async\FutureState; $fut = new \Async\Future($st);
spawn(function() use ($st) { delay(80); $st->complete(true); });
t('await cancelled by Future token', fn() => await(spawn(fn() => delay(1000)), $fut));
t('await_any_or_fail', fn() => await_any_or_fail([spawn(function() { delay(200); return 'slow'; }), 'k' => spawn(function() { delay(50); return 'fast'; })]));
t('await_any_or_fail with failing first', fn() => await_any_or_fail([spawn(function() { delay(200); return 'slow'; }), spawn(function() { delay(50); throw new MyErr('fastfail'); })]));
t('await_first_success', fn() => await_first_success([spawn(function() { delay(200); return 'slow'; }), spawn(function() { delay(50); throw new MyErr('fastfail'); })]));
t('await_all_or_fail keys', fn() => await_all_or_fail(['x' => spawn(function() { delay(100); return 1; }), 'y' => spawn(fn() => 2)]));
t('await_all_or_fail with failure', fn() => await_all_or_fail(['x' => spawn(function() { delay(100); return 1; }), 'y' => spawn(fn() => throw new MyErr('yfail'))]));
t('await_all (non-failing) with failure', fn() => array_map(fn($a) => array_map(fn($v) => is_object($v) ? get_class($v) : $v, $a), await_all(['x' => spawn(fn() => 1), 'y' => spawn(fn() => throw new MyErr('yfail'))])));
t('await non-coroutine Future', fn() => await(\Async\Future::completed(42)));
t('await twice same coroutine', function() { $c = spawn(fn() => 7); return [await($c), await($c)]; });
t('unawaited failing coroutine', function() { spawn(fn() => throw new MyErr('orphan')); delay(20); return 'still running'; });
echo "end\n";
