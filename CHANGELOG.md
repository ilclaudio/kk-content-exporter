# Changelog

Notable changes, following [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and
[Semantic Versioning](https://semver.org/). Versions before 1.0.3 were development and review builds.

## [1.0.3] - 2026-12-12
### Changed
- Updated development dependencies and test environments.
### Fixed
- Improved mapping reliability, international URLs, field discovery, admin feedback and cleanup.
- Plain mapping texts are kept as typed, and lookups and conditions match texts that contain HTML entities.
- Preserve false boolean metadata and output types when switching mapping rules.
### Security
- Strengthened configuration validation, sanitization, output protection and REST request handling.

## [1.0.2] - 2026-12-03
### Security
- Improved handling of refused mappings, mapping text and damaged settings.

## [1.0.1] - 2026-11-28
### Fixed
- Improved mapping editor recovery and page-size saving.
### Removed
- Bundled translations; language packs come from translate.wordpress.org.
### Security
- Improved handling of refused mapping drafts.

## [1.0.0] - 2026-11-27
### Added
- Feed reader developer guide.
### Changed
- Improved translations, development checks and dependency maintenance.
### Removed
- Development notice on the Plugins screen.
### Fixed
- Corrected field typing and pagination edge cases.
### Security
- Added preview warnings for author names that reveal a login.

## [0.0.4] - 2026-11-25
### Added
- Paginated feed endpoints, authentication, date filters and Polylang support.
- Image, taxonomy and language sources; built-in guide and diagnostics.
### Changed
- Redesigned the mapping editor and optimized feed queries.
### Fixed
- Corrected slug protection, preview behavior and authentication responses.

## [0.0.3] - 2026-11-19
### Added
- Post meta discovery and manual key selection.
### Changed
- Added browser test tooling and isolated Docker environments.

## [0.0.2] - 2026-11-15
### Changed
- Expanded CI checks and WordPress compatibility testing.
### Fixed
- Improved recovery of unfinished mappings and sensitive-field confirmations.

## [0.0.1] - 2026-11-15
### Added
- Feed configuration, five mapping rules, live preview, settings and core field sources.
- Access capability, optional uninstall cleanup, translations and development tooling.
### Security
- Blocked WordPress HTTP API requests during content rendering.
