# Changelog

All notable changes to `configdirector/openfeature-server-provider` are recorded here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package uses
[semantic versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed

- The provider now computes the IDs it reports to ConfigDirector for in-code default values with
  SHA-384 instead of SHA-256. ConfigDirector resolves IDs reported under either algorithm, so nothing
  changes in what you call or in the values served. The change is in `configdirector/server-sdk`,
  which this release will require.
- That server SDK release also names its local store folder after the SHA-384 digest of the server
  SDK key and does not read the folder an earlier version made, so on each host the first request
  after the upgrade waits for ConfigDirector's answer when it creates the provider, up to
  `connection.timeout`, as on a new host. Its CHANGELOG describes what happens to the former folder.
- That server SDK release also sends a telemetry report of at most 10,485,760 bytes, the most
  ConfigDirector accepts, so a report is no longer refused whole for its size. A report fills up with
  the tracked events first, then the evaluations, then the captured contexts, and what does not fit
  is dropped and counted in the report's dropped counts, with one warning per report that drops
  entries this way. A report under the limit is sent exactly as before.
- That server SDK release also no longer keeps or sends a captured context whose identifier or name
  has more than 256 characters or whose traits are more than 64 KB of JSON. The config is still
  evaluated with the context, and the report counts an invalid context submission with the reason,
  as ConfigDirector counted it on arrival until now.

### Fixed

- That server SDK release also reports a value in telemetry as its text only up to 500 UTF-16 code
  units, and by its value ID beyond that, as the other ConfigDirector SDKs do. An emoji, or any
  other character outside the Basic Multilingual Plane, counts as two code units, so a value that
  holds such characters can now be reported by its value ID where it was reported as its text
  before. ConfigDirector then shows the value the same way whichever SDK reported it. A value
  without such characters is reported as before.

## [0.1.0] - 2026-11-15

### Added

- `ConfigDirector\OpenFeature\ConfigDirectorProvider`, an OpenFeature provider backed by the
  ConfigDirector PHP server SDK, registered under the name `ConfigDirectorProvider`. Its
  constructor takes the named arguments of `ConfigDirector::createClient`, `serverSdkKey`,
  `metadata`, `connection`, `logger`, `logLevel`, `telemetry` and `hooks`, and throws
  `ConfigDirectorValidationException` for the same settings. It reads the values ConfigDirector
  serves when it is created, as the SDK's `initialize()` does, and throws
  `ConfigDirectorInitializationException` in offline mode when the values of `connection.file`
  cannot be loaded.
- Boolean, string, integer, float and object flags resolve through the SDK. A value served
  resolves with the reason `TARGETING_MATCH`, and a percentage rollout skipped for a context
  without a targeting key with `DEFAULT`, each with the name of the variation served as the
  variant, or the ID of the value. A config without a value resolves to the in-code default value
  with `DEFAULT`. A missing config, a value that cannot be read as the requested type, and a
  provider that has no values yet resolve to the in-code default value with the reason `ERROR`
  and the error codes `FLAG_NOT_FOUND`, `TYPE_MISMATCH` and `PROVIDER_NOT_READY`.
- The evaluation context becomes the ConfigDirector context: the targeting key, or failing that
  an `id` attribute, becomes its `id`, and the `kind`, `name`, `traits` and `anonymous`
  attributes the fields of those names. An `id` or a `name` that is a number, a boolean or a
  date is read as text, and dates, inside `traits` too, as ISO 8601 text. A context whose `kind`
  is not a string is ignored.
- The provider reports itself to ConfigDirector as `php-openfeature-server-provider` with its own
  version.
- Composer does not install the provider beside `myclabs/php-enum` 1.8.0, which the OpenFeature
  PHP SDK allows and which makes PHP report a deprecation when OpenFeature's error codes load.
- The OpenFeature PHP SDK has no provider events, tracking, initialization step or shutdown, so
  the provider emits no events, has no `track()`, does not fail when no values arrive in time and
  is not shut down; its client disposes of itself.
