<?php
use function Async\{spawn, await, delay, suspend, current_coroutine, current_context, coroutine_context, await_any_of, await_all_or_fail, get_coroutines};
$f = new Fiber(function() { try { echo "fiber before scheduler: coro id=", current_coroutine()->getId(), "\n"; } catch (Throwable $e) { echo "fiber before scheduler: current_coroutine throws\n"; } Fiber::suspend(); });
$f->start();
$c = spawn(fn() => 1);
try { echo "after spawn, before await: id=", current_coroutine()->getId(), "\n"; } catch (Throwable $e) { echo "after spawn, before await: throws\n"; }
echo "spawned isStarted before yield: ", var_export($c->isStarted(), true), "\n";
suspend();
echo "after suspend(): isCompleted=", var_export($c->isCompleted(), true), " main id=", current_coroutine()->getId(), "\n";
$main = current_coroutine(); delay(1); echo "main identity stable: ", var_export($main === current_coroutine(), true), "\n";
// await_any_of keyed
echo "await_any_of(1) keyed: ", json_encode(await_any_of(1, ['a' => spawn(function() { delay(100); return 'A'; }), 'b' => spawn(function() { delay(10); return 'B'; })])), "\n";
// await_all_or_fail cancels others?
$x = spawn(function() { delay(100); return 1; });
try { await_all_or_fail(['x' => $x, 'y' => spawn(fn() => throw new Exception('y'))]); } catch (Exception $e) {}
delay(1); echo "after all_or_fail failure, x cancelled=", var_export($x->isCancelled(), true), " completed=", var_export($x->isCompleted(), true), "\n";
// fiber inside coroutine: context + coroutine_context
await(spawn(function() {
  coroutine_context()->set('cc', 'parentcoro'); current_context()->set('sc', 'scope');
  $parent = current_coroutine();
  $fb = new Fiber(function() use ($parent) {
     $me = current_coroutine();
     echo "fiber coro: same as parent=", var_export($me === $parent, true), " current_context sc=", var_export(current_context()->find('sc'), true), " coroutine_context cc=", var_export(coroutine_context()->find('cc'), true), "\n";
     Fiber::suspend($me);
     echo "fiber coro identity stable across resume: ", var_export($me === current_coroutine(), true), "\n";
  });
  $fc = $fb->start(); echo "fiber coro in get_coroutines: ", var_export(in_array($fc, get_coroutines(), true), true), "\n";
  $fb->resume();
}));
// cancellation of a coroutine blocked in stream_select
[$r, $w] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
$s = spawn(function() use ($r) { $rd = [$r]; $wr = $ex = null; try { return stream_select($rd, $wr, $ex, null); } catch (Throwable $e) { return 'select threw ' . get_class($e); } });
delay(20); $s->cancel(); try { echo "cancel in select: ", await($s), "\n"; } catch (Throwable $e) { echo "cancel in select: await threw ", get_class($e), "\n"; }
// Scope
$scope = new \Async\Scope();
$t = microtime(true);
$scope->spawn(function() { delay(100); echo "scope child done\n"; });
$scope->spawn(function() { delay(50); spawn(function() { delay(150); echo "grandchild (same scope) done\n"; }); });
$scope->awaitCompletion(\Async\timeout(1000));
printf("scope awaitCompletion %.3f\n", microtime(true)-$t);
// script end with pending coroutine
spawn(function() { delay(100); echo "pending coroutine finished after script end\n"; });
echo "end of script\n";
