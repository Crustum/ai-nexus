# Runtime qualification

These fixtures test AiNexus over real HTTP. They are separate from Pest because
its in-process response capture cannot prove incremental streaming.

## Repeat the check

1. Create a disposable CakePHP application. Install `crustum/cakephp-ai` and the
   AiNexus release or candidate archive being qualified, then load the plugin
   (`bin/cake plugin load Crustum/AiNexus`) and publish its configuration.
   Use SQLite, file sessions/cache, and `debug => true`. No provider
   credentials are needed.
2. Copy this directory's `app/Ai` into the application's `src` as `App\Ai`
   (keeping the `Agents` and `Tools` subnamespaces), point
   `AiNexus.discovery.paths` at it, and add the contents of `routes.php` to the
   application's routes. These are test-only fixtures; do not install them in a
   real application's deployed routes.
3. Serve the app using the runtime under test, bound to loopback. For Stimulus,
   start with one worker and a high request limit before recycling. Restart
   workers (or the server) after changing the package or fixtures. Wait until
   `/runtime-info` responds before testing.
4. Run from the AiNexus checkout with Python 3 (standard library only):

   ```bash
   mkdir -p build/runtime-results
   python3 tests/Runtime/check.py http://127.0.0.1:8000 runtime-name \
       --output build/runtime-results/runtime-name.json
   ```

   When the path under test intentionally buffers (a buffering proxy or an
   adapter without chunk streaming), add `--buffered`. This checks that both
   the observed delivery and dashboard capability flag report buffering; do not
   use it to excuse a streaming regression on another runtime.

5. Record the package versions, server versions/configuration, JSON results,
   and any limitations in the implementation or release PR. Stop the disposable
   servers when finished. Do not infer support for another engine or
   hosting/proxy configuration from a passing run.

The fixtures supply public SDK step responses through middleware, so the
middleware always answers and no provider request is ever made. The actual SDK
tool and approval loops execute. The local tool waits two seconds; the answer
sends one chunk, waits one second, then sends its final chunk. Unique markers
distinguish successive requests.

The check covers dashboard/discovery, one correctly correlated tool execution,
two model steps, citations, saved conversation replay, a partial failure followed
by a clean conversation, and approval/denial after reloading the paused turn.
It reads HTTP chunks directly and timestamps complete SSE events. Passing
streaming requires a tool-start event before one second, a tool-result gap over
1.5 seconds, and an answer-to-completion gap over 0.7 seconds. The JSON retains
all event timings; response headers arriving early are insufficient.

For Stimulus, confirm the before/after worker PID matches when running with a
single worker. This exercises multiple requests in one worker; it is not a
concurrent-load or memory-soak qualification.

## Qualified configurations

No configuration has been qualified with these fixtures yet. The target matrix,
once measured, is recorded here with package and server versions; until then no
runtime beyond the in-process test harness is claimed as supported.

| Server | PHP | Configuration | Result |
|---|---|---|---|
| PHP built-in server | 8.4 | `output_buffering=4096` | Not yet qualified |
| nginx + PHP-FPM | 8.4 | FastCGI buffering on; AiNexus sends `X-Accel-Buffering: no` | Not yet qualified |
| Stimulus + FrankenPHP | 8.4 | One worker, high request limit | Not yet qualified |
| Stimulus + Swoole | 8.4 | One worker, no task workers, high request limit | Not yet qualified |
| Stimulus + RoadRunner | 8.4 | One worker, high request limit | Not yet qualified |

These must be direct HTTP/1.1 checks without an additional CDN or compression
proxy. Open Swoole, Apache/mod_php, and arbitrary proxy configurations are not
covered by this matrix. Qualify the actual deployment before extending claims.

## Why worker results may differ

Stimulus workers handle requests on CLI, where PHP cannot push bytes mid-request
by flushing. Echoed output is buffered per request and the whole response would
arrive at once. AiNexus therefore answers worker requests through a generator
chunk producer (`ChatStreamResponse` in chunk mode), which each bridge streams
incrementally — Swoole through its response buffer callback, FrankenPHP by
echoing and flushing every chunk, RoadRunner as a generator body. A response
whose body callback only echoes stays buffered; claiming streaming for it would
be the exact lie the capability rule exists to prevent.
