# Changelog

All notable changes to this project are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [0.2.0] - 2026-12-25

Experimental release.

### Added

- Provider-neutral telemetry: spans work with any WP AI Client provider plugin.
- CI runs the functional tests once per provider and across a WordPress version matrix.
- Opt-in diagnostics for the functional tests.
- README: experimental notice and a Langfuse setup section.

### Changed

- **Requires WordPress 7.0+** (WP AI Client in core; traces need 7.0.9 or later). The user-facing WP AI Client patch is no longer needed.
- **Log prompts & responses** now gates all message content: system instructions and input/output messages as well as tool call arguments and results.
- Composer package renamed from `wordpress/wp-ai-telemetry` to `shadyvb/wp-ai-telemetry`.
- Plugin description no longer claims cost tracking.

### Security

- Update the bundled `guzzlehttp/guzzle` to 7.19.1 and `guzzlehttp/psr7` to 2.13.8. The versions in 0.1.0 (7.10.0 and 2.9.0) had 20 known advisories, some rated high; upgrade from 0.1.0.

## [0.1.0] - 2026-03-23

- Initial release.

[0.2.0]: https://github.com/shadyvb/wp-ai-telemetry/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/shadyvb/wp-ai-telemetry/releases/tag/v0.1.0
