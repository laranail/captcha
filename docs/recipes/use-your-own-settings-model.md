# Use your own settings model

Most applications that want database-backed credentials already have a settings table. Point the
package at it instead of adopting a second one.

Implement one method on the model you already have:

```php
use Simtabi\Laranail\Captcha\Contracts\ProvidesCaptchaSettings;

class Setting extends Model implements ProvidesCaptchaSettings
{
    public function captchaSetting(string $provider, string $key, string $environment): ?string
    {
        return static::query()
            ->where('key', "captcha.{$environment}.{$provider}.{$key}")
            ->value('value');
    }
}
```

```php
'credentials' => [
    'database' => [
        'enabled' => true,
        'model' => \App\Models\Setting::class,
    ],
],
```

Return `null` when there is no row — that is what lets the chain fall through to config. An empty
string is an answer, not an absence, and `row_absent_means` decides what an absence means.

Your method must not throw. It is called on the login path, so an exception there fails every
login; the package guards against it anyway, but a store that raises is a store that silently stops
being consulted.

## When the row names cannot be derived

The method above works because the key can be *computed* from the provider, the environment and the
credential name. In an application that existed before its captcha did, it usually cannot: the rows
are already there under names nobody would choose today, and nothing connects `recaptcha_site_secret`
to the provider `recaptcha-v3` and the key `secret`. Those names can only be mapped.

`MappedSettings` is that mapping, so the per-application class is a map rather than a class:

```php
use Simtabi\Laranail\Captcha\Credentials\MappedSettings;
use Simtabi\Laranail\Captcha\Enums\Provider;

$this->app->singleton(MappedSettings::class, fn (): MappedSettings => new MappedSettings(
    rows: [
        // @credential-literal-exempt: settings row names, not credentials
        Provider::ReCaptchaV3->value => ['site_key' => 'recaptcha_site_key', 'secret' => 'recaptcha_site_secret'],
        // @credential-literal-exempt: settings row names, not credentials
        Provider::ReCaptchaV2->value => ['site_key' => 'recaptcha_site_key', 'secret' => 'recaptcha_site_secret'],
    ],
    reader: fn (string $row): mixed => Setting::get($row),
    enabledRow: 'recaptcha_enabled',
));
```

```php
'credentials' => [
    'database' => [
        'enabled' => true,
        'model'   => \Simtabi\Laranail\Captcha\Credentials\MappedSettings::class,
        'table'   => 'settings',
    ],
],
```

The container binding is how the arguments arrive — the package resolves the configured model with
`$app->make()` on a class string, so a class taking constructor arguments has to be bound before it
can be named there.

Three things are easy to get wrong, and each fails by quietly serving the wrong source rather than
by erroring:

- **Set `table` to the table the rows actually live in.** Every read is gated on that table
  existing. Left at the default while reading from somewhere else, the guard answers "no table", the
  store returns null, and the chain falls through to config — a working captcha served from `.env`,
  with the operator's stored keys never consulted and nothing logged. If the rows do not live in one
  table you can name, or the table may be dropped later, set `credentials.database.guard_table` to
  `false` instead: the gate is skipped and the model answers for itself.
- **Map every generation you offer.** An admin screen that has only ever written one pair of keys
  does not grow a second one because an operator switched from v2 to v3, so point both at the same
  rows. A map missing the generation they switched to reads as "no keys stored".
- **Name rows per environment only if they are.** A row name containing `{environment}` has the
  resolved environment substituted in; without it the same row answers for every environment, which
  is what an application holding one pair of keys wants.

### The on/off switch from the same rows

`MappedSettings` also answers `ProvidesCaptchaState`, so the tick an admin screen stores beside the
keys can turn captcha on and off without a deploy. Pass `enabledRow` and nothing else changes:
`credentials.database.model` already names the class, and the package offers it to the switch as well
as to the credential store.

- **A value that is plainly a yes or a no is an answer.** `true`, `1`, `'1'`, `'true'`, `'on'`,
  `'yes'` are on; `false`, `0`, `'0'`, `'false'`, `'off'`, `'no'` are off, in any case and with
  padding.
- **Anything else is no opinion**, and the decision falls to `laranail.captcha.enabled`: a row never
  written, a blank field, `'maybe'`, a number other than 0 and 1, a list. That direction is
  deliberate. A store that cannot answer must never be the thing that disables protection, so a
  value the class cannot read as a yes or a no is treated as no answer rather than as "off". A blank
  string is no opinion here although it is an answer for a credential: a credential left blank is an
  operator's decision about that credential, whereas a switch left blank is a form saved without the
  box being touched.
- **The default is yours to choose.** An application whose admin screen starts with captcha off sets
  `laranail.captcha.enabled` to `false`, so a row never written reads as off and the operator's tick
  switches it on. The shipped default is on.
- **A reader that can run before its table exists should answer null itself.** The switch is not gated
  on the table the way the credential store is, so a reader that throws is caught and logged on every
  request until the table is there.

See [Credentials](../credentials.md).

---

[← Docs index](../../README.md#documentation)
