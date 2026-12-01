# Upgrading from Blunder 1.3 to 2.0

Blunder 2.0 keeps PHP 8.2 or later, MaplePHP Http `^2.0` and Prompts `^1.2`. Existing explicit handlers still render detailed diagnostics. Review the changes if you install PHP callbacks, extend a handler, attach error listeners or parse the emitted response.

## Registration, buffers and process exit

- Use `$run->register()` to install the PHP callbacks. The existing `$run->load()` remains available. Registration is idempotent and uses one shutdown callback for the native PHP callback stack. Call `$run->unregister()` in reverse registration order, after restoring any callbacks your application installed later. Create a separate handler instance for each active `Run`.
- Registration leaves the application’s output buffers alone. A warning converted to a catchable `BlunderErrorException` also leaves them intact. If your application needs to replace buffered output, manage its buffer at the request boundary. An explicit `cleanOutputBuffers()` call still discards removable buffers up to the first non-removable one.
- Configure exit on the owning `Run` or the handler you call directly. `setExitCode(true)` requests exit status `1`. Any integer, including `0`, specifies an exit status. `false` and `null` disable the configured exit. An unconfigured run preserves PHP’s native fatal exit. Fallback after a renderer or listener failure outside native shutdown can still request exit status `1`.
- Shutdown uses the actual last PHP diagnostic and reports only an eligible fatal error. It respects the registered mask, PHP’s `error_reporting()`, exclusions and silencing. Native compile and core warnings are nonfatal. `E_USER_ERROR` and `E_RECOVERABLE_ERROR` belong to the fatal set. Configure PHP with `display_errors=Off` for public production responses because PHP can print a fatal diagnostic before a shutdown callback runs.

## Severity and handler decisions

Supply PHP error constants as integers to `setSeverityLevels()` and `excludeSeverityLevels()`. Use `strict()` to supply a bitmask, including `0` to disable all levels. Replacing the list clears recorded exclusions. Deleting `E_ALL` clears the supported set, and excluding a concrete level narrows an `E_ALL` selection. `has()` returns the original key, which can be `0`, so test for `!== false`. `getSeverityLevel(E_USER_ERROR)` now returns `'E_USER_ERROR'`. Build cross-version severity masks from constants supported by the running PHP version. PHP 8.4 and later exclude legacy `E_STRICT` from `E_ALL`. Configure the mask and exclusions before registration.

Severity redirects run for explicitly excluded levels after PHP’s suppression and Blunder’s path silencing checks. `redirectTo(null)` clears the callback and leaves excluded levels to PHP. A registered redirect receives severity, message, file, line and context. Its return value controls the outcome.

| Return | Result |
| --- | --- |
| `true` | Consume the diagnostic without rendering. |
| `false` | Delegate to PHP. |
| `null` or an implicit return | Apply Blunder’s normal policy for this diagnostic. |
| `HandlerInterface` | Select a handler for this diagnostic. The owning `Run` or directly called handler applies its own exit policy. |

Blunder 1.3 exited unconditionally after a redirect handler returned. Configure `setExitCode()` on the owner when termination is required. Built-in redirects use the owner’s exit policy. A custom raw handler that calls PHP’s `exit` directly still controls the process itself.

`Run::pushHandler()` runs entries newest first. Return `HandlerDecision::Stop` from a stack callback to handle the error without a body and use the owning run’s configured exit. `HandlerDecision::Continue`, `null`, `true` and `false` all proceed to the next entry. Push a `HandlerInterface` instance directly to select a terminal handler. If the stack falls through, dispatch uses the severity redirect when one was selected or the base handler otherwise.

Opt in to deprecation collection with `$run->severity()->collectDeprecations()` and read `$run->severity()->getDeprecations()`. Suppression, exclusions and explicit redirect decisions take precedence.

## Custom handlers and listeners

- Protected `$exitCode` and `$enabledTraceLines` are instance properties. Remove `static` from matching subclass declarations. Replace `self::$exitCode` and `static::$enabledTraceLines` with the corresponding `$this` property or public configuration method. Configure each `TextHandler`, subclass or redirect target independently.
- A custom `AbstractHandler` can keep its public `exceptionHandler(Throwable $exception): void` override for direct calls and legacy development dispatch. To use the base preparation and emission, inherit that method and implement `protected function formatException(ExceptionItem $exception): ?string`. Return `null` for event-only dispatch. A custom handler that owns the render stage can override `renderException(Throwable $exception): void`. Check existing subclass methods against the new protected formatter signatures, including `formatForStatus()` and `prepareResponse()`.
- `Run::render()` and `Run::capture()` support the built-in formatters. A custom raw handler or subclass can still emit through development dispatch. For application-managed output, use a built-in formatter with `capture()` and emit the returned PSR-7 response at your boundary. Production dispatch replaces unsupported raw handlers with generic plain text. Keep application logging in a `Run` listener.
- Calls to `$handler->event()` and `$run->event()` append listeners in registration order. A direct `$handler->exceptionHandler()` call invokes that handler’s listeners. For built-in `Run` dispatch, the selected handler’s listeners run before the `Run` listeners. Register shared logging on the `Run` so it also receives errors selected by an alternate handler. For legacy raw handlers, `Run` listeners receive the original item and context before the raw handler controls emission.
- Listeners receive the original `ExceptionItem`, the original `HttpMessagingInterface` or `null`, and a prepared `Psr\Http\Message\ResponseInterface` or `null`. The response is available before emission. Use `?ResponseInterface $prepared` for the third argument, or `?ResponseInterface $prepared = null` if the callback also supports Blunder 1.3.2, which passes two arguments. Read the new error body from the third argument or from a captured result.
- If you use `HtmlHelperTrait` in your own renderer, update overrides of `getTraceNavBlock()` to accept `FrameCollection|array` and an optional scrubber. `getSeverityBreadcrumb()` also accepts an optional scrubber. Use `data-trace-link` and the fragment targets for custom trace navigation scripts.

## HTTP responses and public error formats

Built-in handlers prepare an independent error body. Read `CapturedError::$response` or the event’s third argument for the error response. The source stream and its position are preserved. Repeated headers such as `Set-Cookie` are emitted individually. Replacement responses remove stale body and redirect headers, send `Cache-Control: no-store` and suppress the body for `HEAD`. The injected request and response can use any conforming PSR-7 implementation.

HTTP status now uses a valid `4xx` or `5xx` from the top-level exception’s `HttpStatusExceptionInterface::getHttpStatusCode()`, or an existing `4xx` or `5xx` on the injected response, then falls back to `500`. An ordinary exception code remains application metadata. Update clients that assume every diagnostic has HTTP status `500`.

| Format | Migration |
| --- | --- |
| Detailed JSON | The original fields remain. `status` is the PSR-3 severity label, `flag` is the PHP severity name, and `code` is the exception code. Read the HTTP status from the response. A bounded `previous` list can appear for chained exceptions. `trace` is `[]` with traces disabled. |
| JSON:API | Select it with `(new JsonHandler())->useJsonApi()` or negotiate `application/vnd.api+json` through `Run::auto()`. Read `errors[0].status` as a string HTTP status. Detailed mode adds `code`, `title`, `detail` and `meta`. `meta.trace` is absent when traces are disabled. |
| Detailed XML | Read `trace/frame` elements and their `file`, `line`, `class` and `function` children. Update queries that selected flat `trace/file` or `trace/line` siblings. Chained exceptions appear under `previous/exception`. |
| Production formats | `Run::auto()` defaults to generic reports. Production JSON exposes `status` and `message`, JSON:API exposes an error’s HTTP `status` and `title`, and XML exposes a `message`. Log detailed diagnostics from the original `ExceptionItem` through a listener. |

Use `Run::auto($http)` for automatic CLI or HTTP selection. Web auto mode negotiates HTML, JSON, JSON:API, XML or plain text and merges `Vary: Accept`. An incompatible `Accept` value yields an empty `406`. PHP may add its configured default `Content-Type` to that wire response. In development, pass `production: false` to `Run::auto()` or use an explicit formatter.

## CLI and trace consumers

`CliHandler::enableTraceLines(false)` now produces zero displayed frames. JSON, XML and text formatting also honor the setting. Configure traces on the instance that reports the error. In a custom formatter, check `$this->enabledTraceLines` before calling `getTrace($this->getMaxTraceLevel())` because `ExceptionItem::getTrace(0)` still requests the unlimited legacy trace. Use `getFrames()` for bounded inspection across the exception chain.

Normal CLI output remains on stdout. Opt in to stderr with `useStderr()`, and use `enableColor(false)` for plain output. Color output depends on the selected destination being a suitable terminal and honors `TERM` and `NO_COLOR`. Check scripts that parse ANSI sequences or depend on an exact diagnostic layout.
