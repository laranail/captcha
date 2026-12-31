# Configuration

Every block in `config/laranail/captcha.php`, and what changing it does.

Publish with `php artisan laranail::captcha.install`. An unpublished install uses these defaults,
which are complete.

`env()` is called in this file and nowhere else in the package — anywhere else it returns null once
`config:cache` has run, and an arch test enforces that.

## `provider`

Which of the eleven is active, as a `Provider` enum value. Defaults to `math`: self-hosted, no
account, no keys. See [Providers](providers.md).

An unknown name falls back to the `null` provider rather than throwing at boot — a typo should not
take the whole application down. Outside production the fallback keeps local development and tests
forgiving. In production the configured name itself is validated and refused, even when
`null.allow_in_production` is set, so the mistake surfaces as blocked submissions and a logged
error rather than a silent accept-everything adapter.

## `enabled`

The master switch. `true` by default.

When it is off the validation rule passes without contacting a provider and the widget renders
nothing, so a form keeps working with no captcha rather than rejecting everyone. `Captcha::verify()`
deliberately ignores it and stays a real verification — a method of that name returning success
because of a setting would be a trap for anything calling it directly.

A settings model implementing `ProvidesCaptchaState` overrides this at runtime, per environment:

```php
use Simtabi\Laranail\Captcha\Contracts\ProvidesCaptchaState;

final class Setting extends Model implements ProvidesCaptchaState
{
    public function captchaEnabled(string $environment): ?bool
    {
        return $this->query()->where('key', "captcha_enabled.{$environment}")->value('value');
    }
}
```

Point `credentials.database.model` at it — the same key the credential store uses, so one model can
implement both contracts. Returning `null` means "no opinion" and falls through to the config value;
only `false` switches captcha off.

Every unresolvable case resolves to the config value, never to off: a store that throws, a table
that is not there, a model that does not implement the contract. A switch that fails off would
silently remove bot protection and report success.

## `credentials` and `environments`

Covered in full in [Credentials](credentials.md).

## `verification`

The checks applied after a provider answers. Each closes a way a genuine, vendor-approved token can
still be the wrong token for this request.

| Key | Default | What it does |
|---|---|---|
| `timeout` / `connect_timeout` | 5 / 2 | A hung provider must not pin a worker. There is no retry: these tokens are single-use, so retrying gets `timeout-or-duplicate`. |
| `verify_tls` | true | Leave it. |
| `enforce_hostname` | true | Rejects a token solved on a host you do not serve. **Does nothing until `allowed_hostnames` is set** — the doctor command reports that. |
| `allowed_hostnames` | `[]` | The hosts your widget legitimately runs on. |
| `enforce_action` | true | Rejects a token minted for a different form, when the caller names an action. |
| `require_turnstile_action` | true | Also rejects a Turnstile token with no action when one is expected. |
| `max_age` | 300 | Seconds a solved challenge stays usable. |
| `replay_guard.enabled` | true | Makes a verified token single-use within this application. |
| `replay_guard.fail_open` | false | Whether a cache outage lets submissions through. False rejects real visitors while the cache is down; true reopens the replay window. Neither is free. |
| `score.allow` / `score.review` | 0.5 / 0.3 | Above `allow` proceeds; below `review` blocks; between them the result carries `Outcome::Review` so you can ask for a second factor. |
| `skip_when_unconfigured` | false | Whether a submission is let through when no credentials are configured at all. See below. |

### `skip_when_unconfigured`

Off by default, and that default is the safe one.

With no credentials configured, verification fails with `not-configured` and the form rejects every
submission. That is noticed within minutes. The alternative — accepting everything — is noticed when
the spam arrives, so it has to be asked for:

```php
'verification' => [
    'skip_when_unconfigured' => true,
],
```

It never skips a configuration production refuses (the null provider, the published test keys, a
misspelled provider name).

It skips **only** that one error. A configured provider that rejects a response still fails, and a
form that posts no captcha field at all still fails, because the rule is implicit. Turn it on where
the form must keep working without credentials: a local environment, or an application whose
operators may never set any.

## `production_environments` and `non_production_environments`

Production safety fails closed. Only the deployment names in `non_production_environments` —
`local` and `testing` by default — are treated as safe. Every other name, including custom live
deployment names such as `codecanyon`, `live` and `staging`, counts as production.

`production_environments` defaults to `production` and `prod` and is checked first, so a name
listed there always counts as production even if it is also added to the non-production list. Add
an environment to `non_production_environments` only when it genuinely needs test keys or the null
provider:

```php
'non_production_environments' => ['local', 'testing', 'staging'],
```

A list rather than trusting `app()->environment()` alone: `APP_ENV` is a deployment name and some
products ship it as a feature flag — Worksuite reports `codecanyon` on live installations — so a
naive check would let a live site sail past.

## `logging`

Off by default. Records every outcome with its score and duration, so a v3 threshold can be chosen
from your own traffic rather than from an example number.

```php
'logging' => ['enabled' => true, 'failure_level' => 'debug'],
```

Captcha failures are ordinary bot traffic at volume, which is why this is opt-in — a line per
rejection turns a flood into a disk-space incident. Misconfiguration and provider outages are always
logged at `error` regardless of `failure_level`: those are an operator's problem, not a visitor's.

The token never appears in a log line. It is a live credential until it is spent, and a log
aggregator is a far softer target than the session it protects.

## `challenge`

The endpoint the self-hosted providers mint from. Rate-limited (`60,1` by default) because it is
unauthenticated by nature and minting is the expensive half. It answers 404 when the active
provider does not issue challenges.

## `providers`

Per-provider options, layered over `widget`. The ones that matter:

- `recaptcha.action` — the action v3 and Enterprise tokens are minted with. The echo is compared
  only when the rule or context names an action, e.g. `Captcha::for('login')`.
- `friendly-captcha.endpoint` — `eu` (default) or `global`.
- `altcha.max_number` — proof-of-work difficulty. Higher is slower on low-end phones.
- `math.difficulty` — 1 (two terms), 2 (three terms with precedence), 3 (parenthesised).
- `null.allow_in_production` — the only way the accept-everything provider runs in production, so
  the decision is in writing rather than an accident.

Leave `hmac_key` null on the self-hosted providers and a key is derived from `APP_KEY` — never
`APP_KEY` itself, so rotating one does not silently change the meaning of the other.

## `widget`

`theme`, `size`, `language` and `nonce`, applied to whichever provider is active. Set `nonce` and
pass one to `<x-laranail-captcha::captcha :nonce="$nonce" />` to keep a strict CSP without `unsafe-inline`.

## `branding`

What the page owes the provider whose widget it renders. Two keys that are really one decision:
reCAPTCHA's badge is the attribution, so hiding it is what moves the duty onto the page.

| Key | Default | Effect |
|---|---|---|
| `notice` | `auto` | `auto` renders the notice only when the badge is hidden; `always` renders it regardless; `never` suppresses it, except where that would breach the provider's terms |
| `hide_badge` | `false` | Emits `.grecaptcha-badge { visibility: hidden; }`. Inert for a provider whose badge the package cannot target |
| `class` | `laranail-captcha-branding` | The class on the notice element. Unstyled, so it inherits your design system rather than fighting it |

`hide_badge` with `notice => 'never'` is the one combination that is refused: the notice renders
anyway, the override is logged, and `captcha:doctor` exits non-zero. See
[reCAPTCHA](tools/recaptcha.md#hiding-the-badge-moves-the-branding-onto-your-page) for the terms
this enforces, and [Hide the reCAPTCHA badge](recipes/hide-the-recaptcha-badge.md) for the recipe.

## `bot_management`

Off by default and a different axis — see [Security model](security.md#the-one-exception) for why
it fails open where everything else fails closed.

```php
'bot_management' => ['enabled' => true, 'adapter' => 'datadome', 'datadome' => ['server_key' => env('DATADOME_SERVER_KEY')]],
```

Then add `ProtectAgainstBots` to a route group. It is safe to register globally even when disabled:
the null adapter is bound in that case, and a middleware you add and remove as config changes is
one that eventually gets left out.

---

[← Docs index](../README.md#documentation)
