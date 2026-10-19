<?php

declare(strict_types=1);

if (\extension_loaded('true_async')) {
    \fiber\register(static fn() => new \FiberInterop\TrueAsync\Adapter(), 'fiber-interop/trueasync');
    // The execution key must be the same object for {main} from the very first Frame::push() / Scope::run(),
    // which happen before the adapter is constructed, so it is installed here and not in the constructor.
    \FiberInterop\TrueAsync\Adapter::installExecutionKey();
}
