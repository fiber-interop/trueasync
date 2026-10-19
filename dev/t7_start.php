<?php
try { Async\current_coroutine(); } catch (Throwable $e) { echo "pre: throws\n"; }
Async\suspend();
try { echo "after top-level suspend(): id=", Async\current_coroutine()->getId(), "\n"; } catch (Throwable $e) { echo "after suspend: still throws\n"; }
$w = new WeakMap; $m = Async\current_coroutine(); $w[$m] = 1; Async\delay(5); echo "main WeakMap hit after delay: ", isset($w[Async\current_coroutine()]) ? 'yes' : 'no', "\n";
