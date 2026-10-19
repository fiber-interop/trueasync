<?php
use function Async\{spawn, await, delay, await_all_or_fail, current_coroutine};
function ticker(&$ticks) { return spawn(function() use (&$ticks) { for ($i = 0; $i < 10; $i++) { delay(20); $ticks++; } }); }
foreach (['blocking', 'nonblocking'] as $mode) {
  [$r, $w] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
  if ($mode === 'nonblocking') { stream_set_blocking($r, false); stream_set_blocking($w, false); }
  $ticks = 0; $t0 = microtime(true);
  $tk = ticker($ticks);
  $sel = spawn(function() use ($r, &$ticks, $t0) { $rd = [$r]; $wr = $ex = null; $n = stream_select($rd, $wr, $ex, 2); return sprintf("select n=%d at %.3f ticks-at-wake=%d", $n, microtime(true)-$t0, $ticks); });
  spawn(function() use ($w) { delay(100); fwrite($w, "hello"); });
  echo "$mode stream_select: ", await($sel), "\n";
  fread($r, 100);
  $ticks = 0; $t0 = microtime(true);
  $rdr = spawn(function() use ($r, &$ticks, $t0) { $d = fread($r, 100); return sprintf("fread '%s' at %.3f ticks=%d", $d, microtime(true)-$t0, $ticks); });
  spawn(function() use ($w) { delay(100); fwrite($w, "world"); });
  echo "$mode fread: ", await($rdr), "\n";
  await($tk);
}
// stream_select zero timeout poll + writable
[$r, $w] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
$rd = null; $wr = [$w]; $ex = null; echo "writable select n=", stream_select($rd, $wr, $ex, 0), "\n";
// two coroutines waiting on same stream
[$r, $w] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
$f = fn($id) => spawn(function() use ($r, $id) { $rd = [$r]; $wr = $ex = null; $n = stream_select($rd, $wr, $ex, 1); return "$id:n=$n"; });
$a = $f('A'); $b = $f('B'); spawn(function() use ($w) { delay(50); fwrite($w, "x"); });
$s = microtime(true); echo "two waiters same stream: ", json_encode(await_all_or_fail([$a, $b])), sprintf(" %.3f\n", microtime(true)-$s);
// TCP server/client cooperative accept + read
$srv = stream_socket_server('tcp://127.0.0.1:0', $en, $es); $addr = stream_socket_get_name($srv, false);
$s = microtime(true);
$acc = spawn(function() use ($srv) { $c = stream_socket_accept($srv, 2); return fgets($c); });
$cli = spawn(function() use ($addr) { delay(100); $c = stream_socket_client("tcp://$addr"); fwrite($c, "line\n"); delay(50); });
$ticks = 0; $tk = ticker($ticks);
printf("tcp accept+fgets: %s at %.3f ticks=%d\n", trim(await($acc)), microtime(true)-$s, $ticks);
// file_get_contents over http? skip. proc_open pipe:
$p = proc_open(['sh', '-c', 'sleep 0.2; echo hi'], [1 => ['pipe', 'w']], $pipes);
$s = microtime(true); $ticks = 0; $tk = ticker($ticks);
$o = await(spawn(fn() => stream_get_contents($pipes[1])));
printf("proc pipe read '%s' at %.3f ticks=%d\n", trim($o), microtime(true)-$s, $ticks);
