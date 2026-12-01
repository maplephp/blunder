# Changelog

## Unreleased · 2.0.0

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

### Release order

- Published Blunder `v1.3.2` and Unitary `v3.0.0` provide the stable baseline. Unitary `v3.0.0` requires Blunder `^1.3`. Composer identifies the Blunder 2.0 development candidate as `dev-develop` with the `2.x-dev` alias.
- Publish a compatible Unitary 3.x release first with `maplephp/blunder` constrained to `^1.3 || ^2.0`. Blunder CI currently tests Unitary revision `9dfb006` as `3.x-dev`. The runner requires Emitron `^1.2.4`, Container `^2.1` and Http `^2.1`. Blunder’s runtime requirements remain PHP 8.2 or later, Http `^2.0` and Prompts `^1.2`. Once Composer can resolve a compatible stable release, remove the temporary path repository and rerun Blunder’s suite with the published dependency.
- Publish Blunder 2.0 after verifying the stable dependency. Then verify clean Composer installations with both supported Blunder majors for Unitary and Core. Core’s compatible develop constraint is `^1.3 || ^2.0`. Publish the compatible Core release after verifying its application entry points.
