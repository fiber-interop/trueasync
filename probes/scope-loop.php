<?php
// Runtime-specific: the same scenario with TrueAsync's own primitives (Async\spawn + Async\delay), no fiber\ API
// except run() to start the loop. TrueAsync has no userland coroutine-switch or spawn hook, so a natively spawned
// coroutine does not inherit its creator's Scope and nothing re-activates superglobals after a native delay():
// this is EXPECTED to fail. Prints what it observed and exits 1 on any mismatch.
require __DIR__ . '/_boot.php';

$bad = [];
$root = $_GET;
\fiber\run(function () use (&$bad) {
    $tasks = [];
    foreach (['a', 'b'] as $name) {
        (new Scope())->run(function () use ($name, &$tasks, &$bad) {
            $scope = Scope::getCurrent();
            $tasks[] = Async\spawn(function () use ($name, $scope, &$bad) {
                Scope::getCurrent() === $scope || $bad[] = "$name: spawned coroutine is not in its creator's Scope";
                $_GET = ['req' => $name];
                for ($i = 0; $i < 2; $i++) {
                    Async\delay(10);
                    if (($_GET['req'] ?? null) !== $name) {
                        $bad[] = "$name after native delay $i saw " . json_encode($_GET);
                    }
                }
            });
        });
    }
    Async\await_all_or_fail($tasks);
});
$_GET === $root || $bad[] = 'after run() $_GET is ' . json_encode($_GET);
echo $bad ? implode("\n", $bad) . "\n" : "ok\n";
exit($bad ? 1 : 0);
