<?php
// Two consecutive timed-out stream_select() calls on the same stream inside a coroutine. Usage: <usec1> <usec2>
[$r, $w] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
Async\spawn(function () { Async\delay(3000); echo "watchdog: still blocked after 3s\n"; exit(1); });
$c = Async\spawn(function () use ($r, $argv) {
    foreach ([(int) $argv[1], (int) $argv[2]] as $i => $us) {
        $t = microtime(true); $rr = [$r]; $ww = $e = null;
        $n = stream_select($rr, $ww, $e, 0, $us);
        printf("select #%d (0,%d) -> %s in %.3fs\n", $i + 1, $us, var_export($n, true), microtime(true) - $t);
    }
});
Async\await($c);
echo "ok\n";
exit(0);
