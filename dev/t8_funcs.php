<?php
$f = get_extension_funcs('true_async');
sort($f); echo implode(' ', $f), "\n";
$api = ['setup','register','adapter','go','await','await_all','await_any','run','service','sleep','readable','writable'];
foreach ($api as $n) if (function_exists("async\\$n")) echo "COLLIDE async\\$n\n";
echo "classes: ", implode(' ', array_filter(get_declared_classes(), fn($c)=>stripos($c,'async\\')===0)), "\n";
echo "ifaces: ", implode(' ', array_filter(get_declared_interfaces(), fn($c)=>stripos($c,'async\\')===0)), "\n";
