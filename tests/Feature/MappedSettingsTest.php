<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Support\CaptchaState;
use Simtabi\Laranail\Captcha\Enums\CredentialSource;
use Simtabi\Laranail\Captcha\Services\CaptchaService;
use Simtabi\Laranail\Captcha\Contracts\CredentialStore;
use Simtabi\Laranail\Captcha\Credentials\MappedSettings;
use Simtabi\Laranail\Captcha\Rules\Captcha as CaptchaRule;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\Captcha\Contracts\ProvidesCaptchaState;

/**
 * Settings rows whose names the package cannot derive.
 *
 * The contract is one method, so most of what can go wrong here is the mapping rather than the
 * lookup: a provider the map forgot, a key spelled differently from the one the store asks for, or
 * an environment placeholder that was never expanded. Each of those fails by returning null, which
 * the chain reads as "nothing stored" and answers from config — a working captcha served from the
 * wrong source, which is the failure this class exists to stop being hand-written per application.
 */
// This test's whole subject is that the mapped name is the one read, so the exact bytes are the
// assertion and a generated value would assert nothing at all. It reads as a credential to a
// scanner only because it sits beside the key `secret`, the name DatabaseCredentialStore asks for.
// The marker has to be on the line directly above the value: CredentialLiterals::isExempt() reads
// that line and the value's own, and nothing further back.
// @credential-literal-exempt: a settings row name, not a credential
const MAPPED_SECRET_ROW = 'recaptcha_site_secret';

const MAPPED_SITE_KEY_ROW = 'recaptcha_site_key';

/**
 * The map an application with pre-existing rows would write.
 *
 * Both reCAPTCHA generations point at the same pair deliberately — see the sharing test below.
 *
 * @return array<string, array<string, string>>
 */
function rows(): array
{
    return [
        Provider::ReCaptchaV3->value => ['site_key' => MAPPED_SITE_KEY_ROW, 'secret' => MAPPED_SECRET_ROW],
        Provider::ReCaptchaV2->value => ['site_key' => MAPPED_SITE_KEY_ROW, 'secret' => MAPPED_SECRET_ROW],
    ];
}

/**
 * @param array<string, mixed> $store
 * @param array<string, array<string, string>>|null $rows
 */
function mapped(array $store, ?array $rows = null): MappedSettings
{
    return new MappedSettings(
        rows: $rows ?? rows(),
        reader: fn (string $row): mixed => $store[$row] ?? null,
    );
}

it('reads the row the map names for a provider and key', function (): void {
    $secret = TestCredentials::secret('mapped');

    $settings = mapped([
        'recaptcha_site_key'    => 'site-key-from-settings',
        'recaptcha_site_secret' => $secret,
    ]);

    expect($settings->captchaSetting(Provider::ReCaptchaV3->value, 'site_key', 'default'))
        ->toBe('site-key-from-settings')
        ->and($settings->captchaSetting(Provider::ReCaptchaV3->value, 'secret', 'default'))
        ->toBe($secret);
});

it('lets two providers share one pair of rows', function (): void {
    // An admin screen that has only ever written one pair does not grow a second one because an
    // operator switched reCAPTCHA generation. A map covering only the generation they switched
    // away from would read as "no keys stored" the moment they switched.
    $settings = mapped(['recaptcha_site_key' => 'shared-site-key']);

    expect($settings->captchaSetting(Provider::ReCaptchaV3->value, 'site_key', 'default'))
        ->toBe('shared-site-key')
        ->and($settings->captchaSetting(Provider::ReCaptchaV2->value, 'site_key', 'default'))
        ->toBe('shared-site-key');
});

it('returns null for a provider the map does not cover', function (): void {
    // Null rather than an empty string, so the chain falls through to config. A provider absent
    // from the map is an application that does not offer it, not one that disabled it.
    expect(mapped(['recaptcha_site_key' => 'site-key'])
        ->captchaSetting(Provider::Turnstile->value, 'site_key', 'default'))
        ->toBeNull();
});

it('returns null for a key the map does not cover', function (): void {
    // `project_id` and `client` are asked for by the store on every read; an application whose
    // settings table has no such row must not have that read answered with something else.
    expect(mapped(['recaptcha_site_key' => 'site-key'])
        ->captchaSetting(Provider::ReCaptchaV3->value, 'project_id', 'default'))
        ->toBeNull();
});

it('returns null when the row was never written', function (): void {
    expect(mapped([])->captchaSetting(Provider::ReCaptchaV3->value, 'site_key', 'default'))
        ->toBeNull();
});

it('returns null for a value that is not a string', function (): void {
    // A settings store that casts, or one holding a boolean under a name the map points at, must
    // not have that value handed to a credential as though it were a key.
    $settings = mapped(['recaptcha_site_key' => true]);

    expect($settings->captchaSetting(Provider::ReCaptchaV3->value, 'site_key', 'default'))
        ->toBeNull();
});

it('passes an empty string through rather than reading it as absent', function (): void {
    // The distinction the contract draws: null falls through to config, an empty string is an
    // operator having blanked the key, and `row_absent_means` decides what that does. Collapsing
    // the two here would quietly serve a stale .env secret after an operator cleared the field.
    $settings = mapped(['recaptcha_site_key' => '']);

    expect($settings->captchaSetting(Provider::ReCaptchaV3->value, 'site_key', 'default'))
        ->toBe('');
});

it('expands the environment placeholder in a row name', function (): void {
    $settings = mapped(
        ['recaptcha_staging_site_key' => 'staging-site-key'],
        [Provider::ReCaptchaV3->value => ['site_key' => 'recaptcha_{environment}_site_key']],
    );

    expect($settings->captchaSetting(Provider::ReCaptchaV3->value, 'site_key', 'staging'))
        ->toBe('staging-site-key')
        // The same map against another environment reads a row that does not exist, which is the
        // point of the placeholder: per-environment rows do not leak across environments.
        ->and($settings->captchaSetting(Provider::ReCaptchaV3->value, 'site_key', 'production'))
        ->toBeNull();
});

it('ignores the environment when the row name carries no placeholder', function (): void {
    // Most applications keep one pair of keys, and the package layers every environment block over
    // `default`, so a single-key application answers the same way whichever environment it is asked
    // about. That has to hold without the application opting into anything.
    $settings = mapped(['recaptcha_site_key' => 'one-pair']);

    foreach (['default', 'testing', 'production'] as $environment) {
        expect($settings->captchaSetting(Provider::ReCaptchaV3->value, 'site_key', $environment))
            ->toBe('one-pair');
    }
});

it('resolves credentials through the store when wired as the configured model', function (): void {
    // The assertion that matters, and the one a unit test of the class cannot make: that the
    // package, wired the documented way, actually reports these as Database credentials. A test
    // that sets config itself and then reads config back agrees with itself whatever the wiring
    // does -- which is exactly how an earlier version of this bridge shipped writing a config key
    // nothing read, with the provider quietly left on its default.
    $secret = TestCredentials::secret('wired');

    app()->singleton(MappedSettings::class, fn (): MappedSettings => mapped([
        'recaptcha_site_key'    => 'wired-site-key',
        'recaptcha_site_secret' => $secret,
    ]));

    config()->set('laranail.captcha.credentials.database.enabled', true);
    config()->set('laranail.captcha.credentials.database.model', MappedSettings::class);
    app()->forgetInstance(CredentialStore::class);

    $credentials = app(CredentialStore::class)->get(Provider::ReCaptchaV3, 'testing');

    expect($credentials?->siteKey)->toBe('wired-site-key')
        ->and($credentials?->secret)->toBe($secret)
        // Database, not Config -- the source is the question worth asking during an incident.
        ->and($credentials?->source)->toBe(CredentialSource::Database);
});

it('does not fail the login path when the reader throws', function (): void {
    // The reader is host code reaching a settings store, so it can fail the way any query can. The
    // store catches and falls through; this asserts the pair behaves that way end to end, because
    // a credential lookup that raises on the login path fails every login.
    app()->singleton(MappedSettings::class, fn (): MappedSettings => new MappedSettings(
        rows: rows(),
        reader: fn (string $row): mixed => throw new RuntimeException('settings store unreachable'),
    ));

    config()->set('laranail.captcha.credentials.database.enabled', true);
    config()->set('laranail.captcha.credentials.database.model', MappedSettings::class);
    config()->set('laranail.captcha.environments.default.recaptcha-v3', [
        'site_key' => 'config-site-key',
        'secret'   => TestCredentials::secret('fallback'),
    ]);
    app()->forgetInstance(CredentialStore::class);

    $credentials = app(CredentialStore::class)->get(Provider::ReCaptchaV3, 'testing');

    expect($credentials?->siteKey)->toBe('config-site-key')
        ->and($credentials?->source)->toBe(CredentialSource::Config);
});

// ---------------------------------------------------------------------------
// The on/off switch, answered from the same rows
// ---------------------------------------------------------------------------

// The row that holds the tick. Like the credential rows above it is a settings row name, and what the
// tests below pin is that this exact name is the one read.
const MAPPED_ENABLED_ROW = 'recaptcha_enabled';

/** @param array<string, mixed> $store */
function mappedWithSwitch(array $store, ?string $enabledRow = MAPPED_ENABLED_ROW): MappedSettings
{
    return new MappedSettings(
        rows: rows(),
        reader: fn (string $row): mixed => $store[$row] ?? null,
        enabledRow: $enabledRow,
    );
}

/** Config is read when the services are built, so a changed setting needs the instances dropped. */
function rebuildMappedState(): void
{
    app()->forgetScopedInstances();
    app()->forgetInstance(CaptchaService::class);
    app()->forgetInstance(CredentialStore::class);
    app()->forgetInstance(CaptchaState::class);
}

it('answers the switch contract as well as the credential one', function (): void {
    // The provider resolves the configured model and offers it to CaptchaState only when it is a
    // ProvidesCaptchaState, and a model that is not is silently treated as having no opinion.
    // So losing this interface would not fail loudly anywhere; it would just stop the switch.
    expect(mappedWithSwitch([]))->toBeInstanceOf(ProvidesCaptchaState::class);
});

it('reads the enabled row as a plain yes or no', function (): void {
    expect(mappedWithSwitch([MAPPED_ENABLED_ROW => true])->captchaEnabled('default'))->toBeTrue()
        ->and(mappedWithSwitch([MAPPED_ENABLED_ROW => false])->captchaEnabled('default'))->toBeFalse();
});

it('reads every ordinary spelling of a stored tick', function (mixed $stored, bool $expected): void {
    // An admin form stores whatever the checkbox posted, and the settings layer may or may not cast
    // it, so the same switch arrives as a boolean, an integer or text depending on the store.
    expect(mappedWithSwitch([MAPPED_ENABLED_ROW => $stored])->captchaEnabled('default'))->toBe($expected);
})->with([
    'bool true'  => [true, true],
    'int 1'      => [1, true],
    'string 1'   => ['1', true],
    'true'       => ['true', true],
    'on'         => ['on', true],
    'yes'        => ['yes', true],
    'padded'     => [' TRUE ', true],
    'bool false' => [false, false],
    'int 0'      => [0, false],
    'string 0'   => ['0', false],
    'false'      => ['false', false],
    'off'        => ['off', false],
    'no'         => ['no', false],
]);

it('has no opinion about a value it cannot read as a yes or a no', function (mixed $stored): void {
    // Null, not false: the contract says a store that cannot answer must never be the thing that
    // disables protection, and a value this class cannot read is a store that cannot answer.
    expect(mappedWithSwitch([MAPPED_ENABLED_ROW => $stored])->captchaEnabled('default'))->toBeNull();
})->with([
    'never written' => [null],
    'blank'         => [''],
    'whitespace'    => ['   '],
    'maybe'         => ['maybe'],
    'two'           => [2],
    'negative'      => [-1],
    'float'         => [1.0],
    'list'          => [[true]],
]);

it('has no opinion at all when no enabled row was configured', function (): void {
    // A row named recaptcha_enabled sits in the store, but the application never said the switch
    // lives there, so this class must not go looking.
    expect(mappedWithSwitch([MAPPED_ENABLED_ROW => false], enabledRow: null)->captchaEnabled('default'))
        ->toBeNull();
});

it('expands the environment placeholder in the enabled row', function (): void {
    $settings = mappedWithSwitch(
        ['recaptcha_staging_enabled' => false, 'recaptcha_production_enabled' => true],
        'recaptcha_{environment}_enabled',
    );

    expect($settings->captchaEnabled('staging'))->toBeFalse()
        ->and($settings->captchaEnabled('production'))->toBeTrue()
        ->and($settings->captchaEnabled('local'))->toBeNull();
});

/**
 * Wire MappedSettings as the model, the way an application's provider does, and ask the package.
 *
 * Going through CaptchaService is the point: a test that calls captchaEnabled() directly passes
 * whether or not the package ever asks, and this wiring fails silently when it is wrong.
 */
function wireMappedSwitch(array $store, bool $configDefault, ?Closure $reader = null): void
{
    app()->singleton(MappedSettings::class, fn (): MappedSettings => new MappedSettings(
        rows: rows(),
        reader: $reader ?? fn (string $row): mixed => $store[$row] ?? null,
        enabledRow: MAPPED_ENABLED_ROW,
    ));

    config()->set('laranail.captcha.enabled', $configDefault);
    config()->set('laranail.captcha.credentials.database.enabled', true);
    config()->set('laranail.captcha.credentials.database.model', MappedSettings::class);
    rebuildMappedState();
}

it('lets a stored tick switch captcha on against a config default of off', function (): void {
    wireMappedSwitch([MAPPED_ENABLED_ROW => true], configDefault: false);

    expect(app(CaptchaService::class)->isEnabled())->toBeTrue();
});

it('lets a stored tick switch captcha off against a config default of on', function (): void {
    wireMappedSwitch([MAPPED_ENABLED_ROW => false], configDefault: true);

    expect(app(CaptchaService::class)->isEnabled())->toBeFalse();
});

it('falls back to the config default when the row was never written', function (bool $default): void {
    wireMappedSwitch([], configDefault: $default);

    expect(app(CaptchaService::class)->isEnabled())->toBe($default);
})->with([[true], [false]]);

it('falls back to the config default, and stays on, when the reader throws', function (): void {
    // The one that matters most. A settings table that is missing, or a database that is down, must
    // not be able to disable bot protection.
    wireMappedSwitch([], configDefault: true, reader: function (string $row): mixed {
        throw new RuntimeException('the settings table is not there');
    });

    expect(app(CaptchaService::class)->isEnabled())->toBeTrue();
});

it('passes the rule without asking a provider once the stored tick is off', function (): void {
    // What switching it off buys an operator mid-outage: no deploy, and no request to a provider
    // that may be the thing that is down. An unmatched request fails the test.
    Http::preventStrayRequests();
    wireMappedSwitch([MAPPED_ENABLED_ROW => false], configDefault: true);

    $validator = Validator::make(['captcha' => ''], ['captcha' => [CaptchaRule::for('login')]]);

    expect($validator->passes())->toBeTrue();
});

it('still refuses an empty response once the stored tick is on', function (): void {
    // The other half of the pair, and the proof the previous test did not pass for some unrelated
    // reason: the same rule and the same empty response, with only the stored tick changed.
    Http::preventStrayRequests();
    wireMappedSwitch([MAPPED_ENABLED_ROW => true], configDefault: false);

    $validator = Validator::make(['captcha' => ''], ['captcha' => [CaptchaRule::for('login')]]);

    expect($validator->passes())->toBeFalse();
});
