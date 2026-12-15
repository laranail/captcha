<?php

declare(strict_types=1);

use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Enums\CredentialSource;
use Simtabi\Laranail\Captcha\Contracts\CredentialStore;
use Simtabi\Laranail\Captcha\Credentials\MappedSettings;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;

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
