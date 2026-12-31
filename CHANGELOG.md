# Changelog

All notable changes to `laranail/captcha` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.3.0] - 2027-01-05


### Security

- ALTCHA: a solved challenge could be redeemed again by moving digits of the number onto the end
  of the salt. The salt must now end in `&`, as every issued salt does.
- Math: requests sent together could each guess at the same challenge. The challenge is now
  claimed with an atomic cache `add()` before the answer is read.
- reCAPTCHA v3 and Enterprise: when an action is expected, a token that echoes none is now
  rejected as an action mismatch. It passed before.
- `skip_when_unconfigured` let submissions through in production when the guard had refused the
  null provider, the published test keys or a misspelled provider name.
- Turnstile: the idempotency key was derived from the token, so Cloudflare answered a replayed
  token as a retry of the first verification and only the local replay guard refused it. The key
  is now random for each verification.
- reCAPTCHA Enterprise: the API key is sent in the `X-Goog-Api-Key` header, not in the request
  URL, where HTTP client events, breadcrumbs and proxy logs record it.
- `dd()` and `dump()` printed the provider secret held by `Credentials`: VarDumper lists real
  properties beside `__debugInfo()`. A caster now shows only the redacted view.
- **Breaking:** Turnstile: when an action is expected, a token with an empty action is now rejected.
  Give the widget `data-action`, or set `verification.require_turnstile_action` to `false`.
- Arkose: the `client` value becomes part of the verify host and was not validated, so a value
  holding `/`, `#` or `?` sent the private key to another host. Only a single DNS label is accepted.
- **Breaking:** `CaptchaSetting::toArray()` and `toJson()` no longer include `value`, which is the
  decrypted secret. Read `$setting->value`, or call `makeVisible('value')`.
- **Breaking:** `CaptchaSetting` is no longer fully unguarded: only `provider`, `environment`, `key`
  and `value` are mass assignable.

### Fixed

- Turnstile: a named instance (`name="login"`) now renders `data-action` and
  `data-response-field-name`, so its token carries the expected action and reaches the field the
  rule reads.

## [0.2.0] - 2026-12-30

### Fixed

- Production safety now fails closed: only explicitly listed `non_production_environments`
  (`local` and `testing` by default) are treated as safe, so custom live `APP_ENV` values such as
  `codecanyon`, `live` and `staging` are guarded like production. An unknown configured provider
  in production is validated and refused instead of being accepted as the fallback null provider,
  even when `providers.null.allow_in_production` is set. An unset provider (`CAPTCHA_PROVIDER=null`)
  is still the null provider.
- **Breaking:** an installation whose `APP_ENV` is anything but `local` or `testing` (for example
  `dev`, `development`, `demo` or `staging`) now refuses the null provider and the published test
  keys, and demo credential seeding refuses to run there. See [Upgrading](UPGRADING.md).

## [0.1.3] - 2026-12-22

### Added

- `SeedDemoCredentials` writes each mapped provider's published test keys into a host's own settings
  rows, using the same row map as `MappedSettings`. It leaves rows that already hold a value and
  refuses production.

### Fixed

- `GuardProductionSafety` now refuses the published test keys in production wherever they were read
  from. A demo seeder copies them into a database row, where the recorded source is no longer
  `TestKeys`, so the source alone could not catch them.

- The README sent vulnerability reports to `opensource@simtabi.com`, the community inbox. It now names
  `security@simtabi.com`, the dedicated disclosure address.

## [0.1.2] - 2026-12-15

### Added

- `credentials.database.guard_table`, default `true`. The credential store ends the lookup when
  `credentials.database.table` does not exist, which is right for the shipped model and wrong for a
  settings model whose rows live somewhere this package cannot name, or in a table that may be dropped
  later: the stored keys were then never read, and nothing was logged. With the option set to `false`
  the model answers for itself, and one that throws is read as "nothing stored". With the gate off,
  `row_absent_means => disabled` has no effect, because an empty store cannot be told from an
  unreachable one.

## [0.1.1] - 2026-12-14

### Added

- `MappedSettings` answers `ProvidesCaptchaState` as well, from an optional `enabledRow`, so the tick
  an application's admin screen already stores beside its keys can switch captcha on and off without a
  deploy, and an application no longer has to copy that row into config at boot. Only a value that is
  plainly a yes or a no is an answer (`true`, `1`, `'on'`, `'no'` and the like); anything else is no
  opinion and falls to `laranail.captcha.enabled`, so a value the class cannot read can never be the
  thing that disables protection. A blank string is deliberately no opinion rather than false. The row
  name takes the same `{environment}` placeholder as the credential rows.
- `MappedSettings`, a `ProvidesCaptchaSettings` implementation for settings rows whose names the
  package cannot derive. The existing recipe covers a key computed from the provider, environment and
  credential name; an application older than its captcha usually has rows under names that compute
  from nothing — `recaptcha_site_secret` has no derivable link to the provider `recaptcha-v3` and the
  key `secret`. Bind it with a row map and a reader closure and point
  `credentials.database.model` at it, so the per-application class becomes a map. Two providers may
  share one pair of rows, which reCAPTCHA's generations usually should; a row name containing
  `{environment}` has the resolved environment substituted in, and one without answers for every
  environment.

- Vendor attribution, resolved as one decision rather than two switches. `laranail.captcha.branding`
  carries `notice` (`auto` | `always` | `never`), `hide_badge` and `class`; `auto` renders the
  notice exactly when hiding the badge creates the obligation, so a default install renders nothing
  and a hidden badge is compliant with no second setting to remember. Google's terms permit hiding
  the badge only if the branding is visible in the user flow, so `hide_badge` with
  `notice => 'never'` renders the notice anyway, logs the override once per process, and makes
  `captcha:doctor` exit non-zero — it does not throw, because this resolves while a view renders.
  `hide_badge` is inert for a provider whose badge the package cannot target, rather than emitting a
  rule that matches no element.
- `<x-laranail-captcha::branding />`, for a layout that carries the notice in a footer rather than
  beside each field. Renders nothing when the captcha is off, when the provider has no badge, or
  when the badge is visible, so it is safe to leave in a layout across a provider change. Shares one
  partial with `<x-laranail-captcha::captcha />` so the two cannot drift.
- `laranail-captcha::widget.attribution`, the shipped notice — `This site is protected by
  reCAPTCHA.`, the wording Google's FAQ asks for, read 2026-12-14. A translation line rather than a
  constant because the requirement has moved before: the same answer once asked for a longer
  sentence naming Google's Privacy Policy and Terms of Service, and now names neither.
- `Provider::badgeSelector()` and `Provider::requiresAttribution()`, `ResolveAttribution`, and the
  `Attribution` value object.
- `captcha:doctor` reports the attribution arrangement, read from the same resolution the views use
  so the report cannot describe a page that does not exist.

- An optional `name` on the widget, so one page can carry more than one verifiable captcha:
  `<x-laranail-captcha::captcha name="login" />` writes `captcha_login` and mints its token for the
  action `login`, and the rule bound to `captcha_login` recovers that action from the field name.
  A widget with no `name` is unchanged and still writes the canonical `captcha`. Refused on the
  self-hosted providers, whose challenge fields are fixed (`InvalidCaptchaInstance`).
- `ProvidesCaptchaState`, an optional contract on the host's settings model, and the
  `laranail.captcha.enabled` config key — captcha can be switched off at runtime without a deploy.
  Off means the rule passes with no provider request and the widget renders nothing; `verify()`
  still verifies. Every unresolvable case resolves to the config default rather than to off.
- `laranail.captcha.verification.skip_when_unconfigured`, off by default: whether a submission is
  let through when no credentials are configured. It skips only `not-configured`, never a real
  verification failure.
- `CaptchaService::isEnabled()` and `CaptchaService::policy()`.

- The components under the package prefix: `<x-laranail-captcha::captcha />`,
  `<x-laranail-captcha::js />` and `<x-laranail-captcha::container />`.
- The `laranail.captcha` container alias for `CaptchaService`.
- The `laranail_captcha` string validation rule, implicit like the bare one, reporting the rule's own
  translated message on failure (`CaptchaServiceProvider::VALIDATION_RULE`).
- The canonical `laranail/captcha` view namespace, registered by package-tools over the same paths
  as `laranail-captcha`.
- A live-registry naming test (`tests/Feature/NamingConventionTest.php`) built on package-tools'
  `AssertsRegisteredNames`.

### Changed

- Releases are numbered from here. `v0.1.0` was moved three times before this release (`a89afe3`,
  `e12a8eb`, `0d00902`), so the same version string named different code at different times; a lock
  written against it keeps working because the old commits still exist, but nothing in the version
  told two installs apart. `0.1.1` is `0d00902` plus this entry and the documentation change, and
  further changes get new numbers instead of a moved tag.
- `LICENSE` is the plain MIT text with every copyright line, so GitHub and Packagist detect it as MIT; the attribution prose moved to `attribution.md`.
- **Test credentials are generated at run time.** The provider secrets the suite configured as
  literals are now `TestCredentials::secret('<purpose>')`, so no literal a secret scanner would
  report reaches the repository, and `tests/Arch/NoLiteralCredentialsTest.php` fails on any literal
  added later. The `laranail/package-tools` floor is now `^0.1.10`, and a second check keeps every
  purpose passed to `TestCredentials` a single plain word, since a secret scanner reads a compound
  purpose as the password itself.
- The components render through `laranail/captcha::components.*`. `laranail-captcha::` still
  resolves the same files.
- Docs, the README and the install command lead with the scoped tags and rule.
- Requires `laranail/package-tools ^0.1.3`.
- `laranail::captcha.install` now extends laranail/package-tools' `InstallCommand` and takes
  laranail/console's display API and run lifecycle from its `InteractsWithConsoleServices` and
  `InteractsWithConsoleWriter` traits instead of its `Command` base. Name, option, description,
  listing visibility, output and exit codes are unchanged and pinned by a new contract test. The
  command is bound in the container because the new base takes the `Package` in its constructor.

### Deprecated

- The bare `<x-captcha />`, `<x-captcha-js />` and `<x-captcha-container />` tags. They render the
  same components and raise one `E_USER_DEPRECATED` notice when a template using them compiles.
- The bare `captcha` validation rule. It validates as before, implicit included, with one
  `E_USER_DEPRECATED` notice per process.
- The bare `captcha` container alias. It resolves the same `CaptchaService`; it cannot raise a notice.

Each is removed no earlier than the next minor after 0.1.

## [0.1.0] - 2026-08-15

### Added

- Initial laranail release. Adopted from `rahul900day/laravel-captcha` 5.x and substantially
  rewritten: renamed to `laranail/captcha` under `Simtabi\Laranail\Captcha\`, rebuilt on
  `laranail/package-tools`, `laranail/console`, `laranail/enumerator` and `laranail/db-tools`.
- Nine captcha adapters behind one contract, one active at a time: Turnstile, hCaptcha, reCAPTCHA
  v2, v2 invisible, v3 and Enterprise, Friendly Captcha, Arkose Labs, and self-hosted ALTCHA.
- A bot-management axis — `BotManagementAdapter`, route middleware and a DataDome adapter — for the
  per-request edge tier that form-level captcha does not cover.
- Environment-scoped credentials: per-environment config blocks resolved from `app()->environment()`,
  falling back to each provider's published test keys outside production.
- A database-backed credential store that resolves before config and degrades to it when the table
  is missing or the database is unreachable, with secrets encrypted at rest.
- `VerificationResult`, replacing the boolean return, so score, action, hostname and challenge
  timestamp are available to the caller rather than discarded.
- Artisan commands `laranail::captcha.doctor`, `.keys`, `.install` and `.cache-clear`.
- Expiry recovery: vendor widgets reset on an expired, timed-out or errored token, and the
  self-hosted providers re-fetch a fresh challenge, so a form left open no longer submits a dead
  token with no way to recover but a page reload.
- Livewire, Volt, Inertia and SPA support: one MutationObserver initialises widgets however they
  arrive, and a `morph.updating` skip stops a re-render discarding a live — possibly already
  solved — vendor widget.
- Octane support: request-scoped state is cleared at both boundaries, so a credential rotated in
  the database is picked up by a warm worker instead of waiting for a restart.
- Opt-in outcome logging with score and duration, so a reCAPTCHA v3 threshold can be chosen from
  real traffic. Off by default — captcha failures are ordinary bot traffic at volume.
- Test helpers: `Captcha::fakeScore()`, `fakeSequence()`, `assertVerified()`, `assertFailed()`,
  `assertNothingVerified()` and `assertVerifiedCount()`, recording which token was verified rather
  than only that something was.
- A conformance suite cross-checking the ALTCHA adapter against `altcha-org/altcha` in both
  directions, and a live suite hitting the real provider endpoints with their published test keys.
- The emitted widget runtime is executed in tests, not merely asserted to contain the right
  strings: `node --check` plus a dependency-free DOM harness covering init, expiry reset and
  idempotence. Verified by breaking it three ways on purpose.
- A browser suite (`--group=browser`, Playwright/Chromium, its own CI job) covering what that
  harness structurally cannot: it stubs `MutationObserver.observe()` as an empty method and has no
  Livewire, so the re-initialisation path and the morph skip were executed by nothing. Twelve tests
  drive the real rendered HTML — observer init on inserted and nested nodes, flag clearing on
  removal, the morph skip applying to hosted providers but not self-hosted ones, execute-on-submit,
  and expiry. Detaching the observer, unregistering the Livewire hook, applying the skip to
  self-hosted providers and dangling `aria-describedby` were each tried: the Node harness reported
  all four green and this suite failed all four.
- An install job that builds the Composer dist with `git archive`, installs it into a real Laravel
  application, boots it, runs the doctor, renders `<x-captcha />` and publishes every advertised
  tag. Every other job runs against the working tree, where every file exists by definition — an
  `export-ignore` stripping `resources/` would ship a package broken for everyone while the whole
  suite stayed green. Verified by stripping `resources/` and by un-ignoring `tests/`; it catches
  both directions. It found the doctor defect above immediately.
- A staleness guard on those fixtures. They are rendered by Blade to disk, so they outlive the
  template — a standalone Playwright run passed against a previous render, which is how the four
  breaks above were first reported green. The suite now hashes the template into a manifest and
  refuses to run on a mismatch.
- `providers.*.reset_function`, so applications using Friendly Captcha or Arkose can wire expiry
  recovery. Neither exposes a global reset — theirs live on a widget handle and an enforcement
  instance the application holds — so the package offers the seam rather than guessing a name.
- `DocumentedClaimsTest`, asserting that every publish tag, Artisan command, provider key, config
  key and test group the repo names actually exists.

### Fixed

- `laranail::captcha.doctor` failed a default install. The hostname check fired for self-hosted
  providers, which have no vendor-returned hostname to compare, so the zero-config path the README
  promises exited non-zero from the command the docs tell you to run to verify the install — and
  advised setting a key that would not have changed the outcome. The check now applies only to
  hosted providers, where a public site key genuinely does let someone host your form. Its comment
  also claimed the finding was "not fatal" while returning `FAILURE`; the check is fatal, because
  enforcement that compares nothing is a setting promising a guarantee it does not provide.
  Missed because the test named "reports a healthy default install as having no problems" set
  `allowed_hostnames` before running — it encoded the workaround rather than the default. Found by
  the install job below, on its first run.
- ALTCHA challenges omitted the trailing `&` the reference implementation appends to every salt.
  Because the salt is hashed, every challenge and signature differed from the wider ecosystem's, so
  no ALTCHA-based server could verify anything this package issued. Found by a new conformance
  suite that cross-checks against `altcha-org/altcha` in both directions — the package's own round
  trip was self-consistent and entirely wrong, which nothing else could have caught.
- reCAPTCHA v3 and v2-invisible mint their token from `grecaptcha.execute()`, so `<x-captcha />`
  now wires that execution. Previously they rendered an empty container and the form submitted with
  no token — listed as supported, and not working.
- Turnstile verification sends an idempotency key, so the one retry it is allowed is recognised as
  the same attempt rather than a second redemption. The key was previously read from a context
  field nothing ever populated, leaving the retry unreachable.

Twenty-four hardening items carried from the audit of the original package. The ones that were
exploitable:

- The `captcha` rule is now implicit, so a request that omits the captcha response fails validation.
  Previously the rule was skipped entirely for a missing field and the request passed untouched.
- A captcha response that is not a non-empty string fails validation instead of raising a
  `TypeError`.
- Widget markup is no longer rendered through Blade string compilation. `Component::render()`
  returning a string is compiled as a Blade template, and the locale was interpolated into it
  unescaped — which allowed HTML injection into the script tag, Blade injection, and an unbounded
  compiled-view write.
- Response `hostname`, `action` and `challenge_ts` are verified, closing cross-origin and
  cross-form token replay.
- Verified tokens are single-use, guarded by the cache.
- The reCAPTCHA v3 score is enforced against a threshold rather than fetched and ignored.
- hCaptcha verification uses the documented `api.hcaptcha.com` host and binds the token to the site
  key.

See [`docs/security.md`](docs/security.md) for the full list.

[Unreleased]: https://github.com/laranail/captcha/compare/v0.3.0...HEAD
[0.3.0]: https://github.com/laranail/captcha/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/laranail/captcha/compare/v0.1.3...v0.2.0
