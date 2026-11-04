# TrueAsync: runtime and API mapping (phase 1)

Date: 2026-10-19. These are the findings to use when writing a fiber-interop adapter for TrueAsync.

## Runtime

There was no need to build from source. The true-async org publishes multi-arch Docker images
(see https://github.com/true-async/releases).

- Image: `trueasync/php-true-async:latest`, digest `sha256:fa8c08ff7d98cb64bf80ec5b67f6a1667c33544a7f14695864027187e664b492`,
  image id `sha256:2101a226…`, built 2026-10-13. This is release **v0.11.0** of true-async/releases.
- `php -v`: `PHP 8.6.0-dev (cli) (ZTS TrueAsync ABI v0.26.0)`. The extension is `true_async` 0.10.0 with the
  "LibUv Reactor". It is configured with `--enable-zts --enable-async`. The image also includes xdebug,
  redis, clickhouse and true_async_server.
- PHP binary: `/usr/local/bin/php` inside the image.
- Runner: `~/dev/fiber-interop/trueasync/ta script.php`. It runs the image with `--network host`, mounts `$PWD`
  at `/w`, and passes `-d xdebug.mode=off`. Set `TA_TAG=0.11.0-php8.6` to pin the version.
- Building from source: run `curl -fsSL https://raw.githubusercontent.com/true-async/releases/master/installer/build-linux.sh | NO_INTERACTIVE=true bash`
  (the default prefix is `~/.php-trueasync`). It reads repo and branch names from a config file and builds the
  `true-async/php-src` fork plus `true-async/php-async`.
- This image is the full TrueAsync product with an `Async\*` userland API. The newer "thin Async Core ABI" RFC
  (async_scheduler_abi, `true-async/php-async-core-rfc`, `true-async/true-async` reference scheduler) was not
  built or tested here.

Test scripts are in `~/dev/fiber-interop/trueasync/t*.php`.

## Model in one paragraph

All code runs inside coroutines (`Async\Coroutine`, a final class). The top-level script becomes the "main"
coroutine lazily. Until the first async action (`spawn`, `suspend()`, or even `new Fiber()->start()`),
`Async\current_coroutine()` **throws** `Async\AsyncException("The current coroutine is not defined")`. After
that it returns a stable main Coroutine object. No entry call is needed: `await` and `delay` work at top level,
and the script end waits for pending coroutines to finish. Blocking PHP I/O is transparently cooperative:
`sleep`, `usleep`, `stream_select`, `fread`, `fgets`, `stream_socket_accept`, proc pipes and so on.

## API mapping

| fiber-interop | TrueAsync | Observed |
|---|---|---|
| `go(fn)` / spawn | `Async\spawn(callable, ...$args): Coroutine` | Lazy: the coroutine is queued, `isStarted()` is false until the spawner yields. **An uncaught exception in a coroutine that nobody awaits triggers a graceful shutdown.** Every other coroutine (including main, mid-`delay`) gets `AsyncCancellation("Graceful shutdown")`, and the script ends with "Fatal error: Uncaught". There is also `Async\Scope::spawn()`, plus `spawn_with(ScopeProvider, ...)`. |
| `await(task)` | `Async\await(Completable $a, ?Completable $cancellation = null)` | Returns the result and rethrows the **same exception object** (`$c->getException() === $e`, same line). It can be awaited many times. It also works on `Async\Future`. |
| await with timeout | `await($c, Async\timeout($ms))` | Throws `Async\OperationCanceledException` with `getPrevious()` set to `Async\TimeoutException`. **It does not cancel the awaited coroutine**, which keeps running. |
| await with cancel token | `await($c, $future)` where `$future = new Async\Future($state = new Async\FutureState)` | Completing the state with `$state->complete(x)` aborts the await with `OperationCanceledException`. Any `Completable` works as a token. |
| cancel a task | `$coroutine->cancel(?AsyncCancellation)` | Throws `AsyncCancellation` inside the target at its suspension point; it was observed inside `delay` and inside `stream_select`. Awaiters get that `AsyncCancellation`, or the custom one if passed. `AsyncCancellation` is **not** an `Exception` subclass. |
| `await_all(list)` | `Async\await_all_or_fail(iterable, ?cancel, bool $preserveKeyOrder=true)` | Returns a keyed array of results. On the first failure it throws that exception immediately. **The other coroutines are NOT cancelled.** |
| (settled variant) | `Async\await_all(iterable, ?cancel, preserveKeyOrder, fillNull)` | Returns `[results, errors]`, each keyed by input key. |
| `await_any(list)` | `Async\await_any_or_fail(iterable, ?cancel)` | Returns **the value only, not the key**. If the first coroutine to settle failed, it throws. |
| await_any with key | `Async\await_any_of(1, iterable)` | Returns `[[key => value], [key => error]]`. |
| first success | `Async\await_first_success(iterable)` | Returns `[value, errors]`. |
| `sleep(sec)` | `Async\delay(int $ms)` | Integer milliseconds only. Plain `sleep()` and `usleep()` are also cooperative: two `usleep(200000)` calls took 0.200 s in total. |
| `readable($stream)` | no dedicated API; use `stream_select([$s], null, null, null)` | Cooperative. Blocking and non-blocking streams both work, other coroutines keep ticking, two coroutines can select on the same stream and both wake, and cancellation interrupts it. `fread` on a blocking socket is also cooperative. On a non-blocking stream it returns `''` immediately, as expected. |
| `writable($stream)` | `stream_select(null, [$s], null, timeout)` | Works, though only the immediate case was tested. |
| yield / tick | `Async\suspend()` | Lets queued coroutines run. |
| current task | `Async\current_coroutine(): Coroutine` | Returns the same object every time inside a coroutine (`===` the spawn handle) and works as a WeakMap key. At top level it throws until the scheduler has started (see above). `getId()` returns an int. |
| context | `Async\current_context()` (scope context), `Async\coroutine_context()` (per coroutine), `root_context()` | `current_context()` belongs to the **Scope**, not the coroutine: a value a child sets is visible to the parent, because both use the same scope. `coroutine_context()` is **not inherited** by child coroutines or by Fibers. `Context::find($key)` takes a string or an object key, and there are `get`, `set`, `has` and `*Local` variants. |
| `service` / `setup` | none; `Async\Scope` (`new Scope`, `Scope::inherit()`, `->spawn`, `->awaitCompletion(timeout)`, `->cancel`, `->dispose*`, `->setExceptionHandler`) | `awaitCompletion` also waits for grandchildren spawned with plain `spawn()` inside scope children, which inherit the scope. |
| run(fn) | none needed | Top-level code is already the main coroutine. |

Other functions available: `iterate()`, `Channel`, `TaskGroup`, `TaskSet`, `Pool`, `signal()`, `spawn_thread()`, `get_coroutines()`, and `graceful_shutdown()`.
Note that `Async\Scope` lives in the `Async` namespace, so it does not collide with the global `\Scope` polyfill.

## Fiber findings (these decide how the adapter identifies tasks)

- `Fiber::getCurrent()` is **NULL** inside a plain coroutine, including main. It is non-null only inside an explicit `new Fiber`.
- A `new Fiber()` is backed by **its own coroutine**. Inside the fiber, `current_coroutine()` is a different
  Coroutine (for example, fiber=8 when the parent was 7). That coroutine is listed in `get_coroutines()`, and its identity is
  stable across suspend and resume. It inherits the scope context (`current_context()`), but not the parent's
  `coroutine_context()`.
- Fiber semantics are preserved:
  - `start()` and `resume()` block the caller until the fiber suspends or ends.
  - A fiber started in coroutine A can be resumed from coroutine B. It keeps its own coroutine id, and B receives the value it suspends with.
  - `delay()` inside a fiber suspends only the fiber's coroutine; the resumer waits.
  - Two coroutines that each drive a fiber which delays 200 ms finished in 0.201 s in total.
  - A Fiber started at top level before any spawn also works, and it starts the scheduler.
- What this means for the adapter:
  - Identify the current task by `Async\current_coroutine()`, not by `Fiber::getCurrent()`.
  - Wrap the call in a try/catch for the pre-scheduler case. Calling `Async\suspend()` once at setup is a cheap way to bootstrap the main coroutine.
  - Code that runs inside a library's own Fiber (for example a Revolt or AMPHP adapter running inside TrueAsync)
    is a separate task identity. Per-task state keyed on the coroutine does not flow into such fibers automatically.
  - The fiber-interop `\Scope` polyfill must store per-task state in its own WeakMap keyed by Coroutine, and
    copy it at `spawn` time, because neither TrueAsync context does "inherit-on-spawn, private-per-task".

## Surprises

1. An unawaited failing coroutine kills the whole program through a graceful shutdown. A fiber-interop `go()`
   that is fire-and-forget must catch the exception itself, or run in a `Scope` with `setExceptionHandler`.
2. `await_all_or_fail` and `await_any_or_fail` do not cancel the losers, and the timeout on `await` does not
   cancel the target.
3. `await_any_or_fail` loses the key; use `await_any_of(1, …)` to get it.
4. `delay()` takes integer milliseconds, so fractional seconds must be converted with `(int) round($s * 1000)`.
5. Coroutines are lazy. A spawned coroutine has not started until the spawner yields.
6. The current-context store is shared per Scope, so it is not per-task.

## Adapter and conformance

Date: 2026-10-19. Adapter: `~/dev/fiber-interop/trueasync` (package `fiber-interop/trueasync`, `src/Adapter.php`,
`src/register.php`, `probes/`). Local only: no repo, no push, no Packagist.

### Name collision (blocker for loading fiber-interop/api under TrueAsync)

PHP namespaces are case-insensitive, so TrueAsync's `Async\` is the api's `async\`. Colliding names:

- Functions: **`async\await`** and **`async\await_all`** (TrueAsync: `Async\await(Completable, ?Completable)`,
  `Async\await_all(iterable, ?Completable, bool, bool)`). The api's `function_exists('async\go')` guard does not
  help, because `go` does not exist in TrueAsync, so loading the autoloader dies at once with
  `Fatal error: Cannot redeclare function async\await() in api/src/functions.php on line 88`.
  The other api names (go, await_any, run, service, sleep, readable, writable, setup, register, adapter) are free.
  `Async\await_any_of*`, `await_all_or_fail` and the rest do not collide.
- Classes: **`async\Timeout`** (TrueAsync: a final, non-instantiable `Completable`) and **`async\TimeoutException`**
  (TrueAsync: a class extending `Exception`; in the api it is an interface). Even with the functions renamed,
  the autoloader would never load the api's versions, so `new async\Timeout(...)` fails and
  `catch (async\TimeoutException)` catches TrueAsync's class, not the api's timeout.
- `async\Adapter`, `Deferred`, `Frame`, `Registry`, `RejectedException`, `CancelledException`, `TaskEntry`,
  `NotConfiguredException` and `NotInRunException` are free.

Workaround, for this experiment only: `trueasync/build-patched/make.sh` copies the api, including its examples, bin and
.expected files, and the adapter with the lowercase namespace `async\` renamed to `fai\` using a case-sensitive
sed, so TrueAsync's `Async\` is untouched. It then runs `composer install` (on the host) against the path
repositories api-fai, adapter-fai and ../../scope with copies, not symlinks, so that the Docker mount sees them. The
adapter source itself is written against the real `async\` names. Run the suite with
`cd build-patched && ../tac php vendor/fiber-interop/api/bin/fiber-interop-conformance bootstrap.php`.
`tac` is `ta` with `XDEBUG_MODE=off` in the environment, so the runner's child php processes inherit it.

### Adapter design

- `go`/`service`: `Async\spawn()`. The body catches every Throwable and returns `[ok, value]`, so a failure
  nobody awaits never triggers TrueAsync's graceful shutdown; the api's `run()` collects those failures itself.
  Only a failing `service()` rethrows. TrueAsync then reports it as `Fatal error: Uncaught ...` with exit 255,
  which is the "unhandled-error mechanism".
- `await`: `Async\await($coroutine, Async\timeout(ms))`. `OperationCanceledException` whose previous exception is
  `Async\TimeoutException` becomes `async\Timeout`. Thenables are bridged through `FutureState`/`Future`.
- `sleep`: `Async\delay(round(s*1000))`. `readable`/`writable`: a one-stream `stream_select` in 20 ms slices
  (see below).
- Execution key: `Async\current_coroutine()` for both `Registry::$executionKey` and the Scope polyfill's
  `set_execution_key_provider`. It is installed in `register.php` after one `Async\suspend()`, so that `{main}` has the same key
  from the first `Frame::push()` on. Scope membership flows to a child because `go()` captures `Scope::getCurrent()`
  and runs the task inside `$scope->run()`. Superglobals are re-activated after every wait, since TrueAsync has no
  userland switch hook.
- No `run()` or loop handling at all: top-level code is already a coroutine, and a wait inside a foreign Fiber
  suspends only that Fiber's own coroutine while the resumer blocks, so the in-place rule holds for free.

### Results: 22/22 examples pass (twice in a row), probes 2/3 as expected

| Example | Result |
|---|---|
| 01–21 | ok |
| 22-readiness-on-close | ok after an adapter fix; it failed on the first run (see below) |

Scope probes (run with `../tac php adapter-fai/probes/<p>.php`): `scope-api` ok, `scope-raw-fiber` ok, and
`scope-loop` FAILS as expected (runtime-specific, native `Async\spawn` + `Async\delay`). A natively
spawned coroutine is not in its creator's Scope, and `$_GET` leaks across coroutines after a native `delay()`.
This is a TrueAsync semantic difference: there is no spawn or switch hook, which is the same class of limitation as Swoole.

Iterations and the TrueAsync behaviour they uncovered:

1. 22 failed in part (c): a coroutine blocked in `stream_select()` on a stream is **not woken when another
   coroutine `fclose()`s that stream**; it sat until its 2 s timeout. This is a TrueAsync semantic difference. The adapter now
   polls in 20 ms slices and returns once `is_resource()` is false, like the Swoole adapter does.
2. The slicing then hung example 11: **inside a coroutine, `stream_select()` with a timeout of 1–999 µs never
   expires** (the case "5 5" in `t10_select_twice.php`). The same call at top level, before any spawn, returns at once,
   and `(0,0)` as well as whole-millisecond values work. This looks like a TrueAsync bug: sub-millisecond
   timeouts are probably truncated to 0 ms and treated as "no timeout". The adapter rounds the slice up to whole milliseconds.

Side observation (`t9_select0.php`, `t10_select_twice.php`): `exit()` called in a coroutine, or even at top level, does
not end the process while other coroutines are pending. A watchdog coroutine kept running and its later `exit(1)`
set the exit code.

### Worth raising with TrueAsync's author

1. Its `Async\` namespace collides with fiber-interop's `async\` (`await`, `await_all`, `Timeout`, `TimeoutException`), so
   the two cannot be loaded together. One side has to rename, and this is a question for the RFC discussion.
2. Sub-millisecond `stream_select()` timeouts inside a coroutine block forever.
3. A local `fclose()` does not wake other coroutines waiting on the stream in `stream_select()`.
4. There is no spawn or switch hook for userland context propagation. A userland `Scope` cannot follow `Async\spawn()` or a native resume,
   and `coroutine_context()` is not inherited. Only spawns made through the adapter carry the Scope.
5. Lesser points: `exit()` does not terminate pending coroutines; an unawaited failure shuts the whole script down,
   so adapters must box results; and a timeout on `await` or `await_*_or_fail` never cancels the target, which
   matches fiber-interop's contract.

### 2026-10-19 (later): real api v0.3.0, no patched copy needed

The api renamed `async\` to `fiber\`, which removes the collision. The adapter source now uses `fiber\` and requires
`fiber-interop/api: ^0.3` (branch alias 0.3.x-dev). `trueasync/build-real/` installs the stock api v0.3.0 from Packagist
plus the adapter as a path copy (`composer install --ignore-platform-reqs` on the host). Result:
`cd build-real && ../tac php vendor/fiber-interop/api/bin/fiber-interop-conformance bootstrap.php` -> 22/22 pass,
the stock api autoloads next to TrueAsync's `Async\` with no redeclare error. `build-patched/` is obsolete.
