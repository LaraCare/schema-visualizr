# Changelog

## Refactor — unreleased

- Replaced model invocation and regex extraction with static PHP syntax-tree analysis and ordered migration replay.
- Added typed table metadata, migration source locations, foreign keys, indexes, Eloquent associations and diagnostics.
- Replaced the old UI with a self-contained, responsive browser viewer at `/svr`. Retained diagram aliases. Local-only access is enforced at registration and request time.
- Added HTML, Mermaid ER and JSON exports, PNG download, strict diagnostics and overwrite protection.
- Added Composer discovery, configurable scan roots and exclusions, tests and fixtures.
- Targeted Laravel 12 and 13. Removed generated dependencies, legacy site bundles and external CDN scripts.
