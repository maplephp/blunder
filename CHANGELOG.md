# Changelog

## 2.0.0 · 2026-12-01

See the [upgrade guide](UPGRADE.md) for changes to custom handlers, listener arguments, severity redirects and response parsing.

### Added

- Automatic CLI and web handling with generic production reports, HTTP `Accept` negotiation, an empty `406` for incompatible types and `Vary: Accept`.
- Handler stacks, ordered events, pure rendering with `Run::render()`, response capture with `Run::capture()` and `CaptureHandler`, and inspection of the last handled item.
- An HTTP status contract for application exceptions, opt-in JSON:API error documents, bounded deprecation collection and path-based severity silencing.
- Bounded inspection of exception chains and source lines. Development reports can include redacted request context, application tables, local editor links, troubleshooting hints and optional CLI excerpts.

### Changed

- PHP callback registration is idempotent and reversible. Trace switches and exit codes belong to each handler. Fatal shutdown and renderer failure use bounded fallback output.
- Prepared PSR-7 error responses have their own body and preserve unrelated response metadata, including repeated cookies. Error reports prevent caching and omit the body for `HEAD`.
- JSON and XML include previous exceptions in development. XML groups fields under individual trace frames. CLI color follows the output destination. HTML escapes diagnostics and supports nonce-based Content Security Policy.

### Compatibility

- Blunder requires PHP 8.2 or later, MaplePHP Http `^2.0` and Prompts `^1.2` at runtime.
- Blunder’s test suite uses Unitary `^3.1`. Unitary 3.1 supports Blunder `^1.3 || ^2.0`.
