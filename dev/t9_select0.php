<?php
// stream_select() timeouts inside a coroutine. Usage: t9_select0.php <sec> <usec>
[$r, $w] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
[$s, $us] = [(int) $argv[1], (int) $argv[2]];
Async\spawn(function () { Async\delay(3000); echo "watchdog: still blocked after 3s\n"; exit(1); });
$c = Async\spawn(function () use ($r, $s, $us) {
    $t = microtime(true); $rr = [$r]; $ww = $e = null;
    $n = stream_select($rr, $ww, $e, $s, $us);
    printf("in coroutine select(%d,%d) -> %s in %.3fs\n", $s, $us, var_export($n, true), microtime(true) - $t);
    exit(0);
});
Async\await($c);
