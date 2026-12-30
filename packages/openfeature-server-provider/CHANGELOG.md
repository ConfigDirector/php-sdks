# Changelog

All notable changes to `configdirector/openfeature-server-provider` are recorded here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package uses
[semantic versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.3.0] - 2026-12-30

### Added

- Configs can now have prerequisites. A config with prerequisites runs its targeting rules only for
  a context that meets every one of them: each prerequisite names another config and the values it
  has to serve that context, or must not serve it. The provider checks them on the host, before any
  targeting rule. A context that fails a prerequisite resolves to the config's not-met value with
  the OpenFeature reason `DEFAULT`, as a skipped percentage rollout does, and with the not-met
  value's variant: its variation's name, or its value ID for an unnamed variation or a config
  without variations. A prerequisite is also not met when its config is not among the configs the
  provider was sent, or when checking it would evaluate a sixth config of a chain of prerequisites.
  Checking a prerequisite is not an evaluation of the config it names, and ConfigDirector counts no
  evaluation of it.

  ConfigDirector sends a config's prerequisites only to provider versions that evaluate them. An
  earlier version is sent the config with no targeting rules and the not-met value as its default
  targeting rule value, so it serves every context the not-met value: upgrading is what makes the
  config's targeting rules apply to the contexts that meet its prerequisites. The change is in
  `configdirector/server-sdk`, which this release will require.

### Changed

- The `configsUpdated` handlers of the `hooks` argument now also receive, in the event's `keys`, the
  configs that depend on a new, changed or removed config: every config that has it as a
  prerequisite, directly or through a chain. The same holds when a segment that the targeting rules
  of a prerequisite config use changes. The change is in `configdirector/server-sdk`, which this
  release will require.

## [0.2.0] - 2026-12-15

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
- That server SDK release also keeps retrying after ConfigDirector rejects a poll or a streaming
  connection, meaning it answers with a 4xx status other than 429 such as a 401 for a server SDK key
  it does not accept or a 404, where the host stopped asking ConfigDirector for one hour and the
  streaming process ended. The host now retries on a rejection schedule whose steps are 1, 2, 4, 8,
  16 and 32 minutes, then 60 minutes every time, counted by the rejections in a row, and it starts
  over at the first step once a poll is accepted or a streaming connection opens. Each wait is a
  random length between half its step and the whole step, and a poll waits at least the polling
  interval. Flags resolve with `PROVIDER_NOT_READY` until a retry is accepted, and a provider
  created after that serves the configs' values, so an application recovers without a restart once
  the cause is repaired.
- That server SDK release also reports the first rejection in a row as before, with an error logged
  when the provider is created, and the error now names the status and the next wait, for example
  'Connection failed with status: 401 (Unauthorized). The client will try again in 5 minutes.',
  where it said the error was unrecoverable and named one hour. Each later rejection in a row logs
  one warning naming the next wait.
- That server SDK release also pauses telemetry after a report that ConfigDirector rejects, meaning
  it answers with a 4xx status other than 413 and 429, for the wait of the same schedule counted by
  the rejected reports in a row, where it stopped telemetry for one hour. The telemetry the local
  store holds is discarded, nothing is collected or sent during the pause, and the count starts over
  once a report is accepted. Each rejected report logs one warning naming the pause, for example 'A
  telemetry report was rejected with status 401. Telemetry is paused for 45 seconds.'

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
