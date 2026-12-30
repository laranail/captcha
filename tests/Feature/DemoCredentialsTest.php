<?php

declare(strict_types=1);

use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Enums\CredentialSource;
use Simtabi\Laranail\Captcha\ValueObjects\Credentials;
use Simtabi\Laranail\Captcha\Actions\SeedDemoCredentials;
use Simtabi\Laranail\Captcha\Actions\GuardProductionSafety;
use Simtabi\Laranail\Captcha\Credentials\TestKeyCredentialStore;
use Simtabi\Laranail\Captcha\Exceptions\UnsafeCaptchaConfiguration;

/**
 * Demo credentials: the published test keys, seeded per provider, and never trusted in production.
 *
 * Seeding moves the published pair out of the test-key store and into a host's own rows, where its
 * recorded source stops saying so. The guard therefore recognises the pair by value, and the seeder
 * refuses production outright; both halves are asserted, because either alone leaves a way in.
 */
function demoRows(): array
{
    // @credential-literal-exempt: settings row names the seeder writes into, not credentials
    $rows = static fn (string $name): array => ['site_key' => "{$name}_site", 'secret' => "{$name}_value"];

    return [
        Provider::Turnstile->value   => $rows('turnstile'),
        Provider::ReCaptchaV2->value => $rows('recaptcha'),
        Provider::ReCaptchaV3->value => $rows('recaptcha'),
        Provider::Arkose->value      => $rows('arkose'),
    ];
}

function published(Provider $provider): array
{
    $credentials = (new TestKeyCredentialStore(true, ['local']))->get($provider, 'local');

    return ['site_key' => $credentials->siteKey, 'secret' => $credentials->secret];
}

function seedInto(array &$store, string $environment = 'local'): array
{
    return (new SeedDemoCredentials(new GuardProductionSafety))(
        demoRows(),
        static fn (string $row): mixed => $store[$row] ?? null,
        static function (string $row, string $value) use (&$store): void {
            $store[$row] = $value;
        },
        $environment,
    );
}

it('writes each provider\'s published pair into its mapped rows', function (): void {
    $store = [];

    $written = seedInto($store);

    expect($written)->toHaveCount(4)
        ->and($store['turnstile_site'])->toBe(published(Provider::Turnstile)['site_key'])
        ->and($store['recaptcha_value'])->toBe(published(Provider::ReCaptchaV2)['secret'])
        // Arkose publishes none, so its rows stay unwritten rather than holding a made-up value.
        ->and($store)->not->toHaveKey('arkose_site');
});

it('leaves a row an operator already filled', function (): void {
    $store = ['turnstile_site' => 'operators-own'];

    seedInto($store);

    expect($store['turnstile_site'])->toBe('operators-own');
});

it('is refused in production, and writes nothing', function (): void {
    $store = [];

    expect(fn (): array => seedInto($store, 'production'))->toThrow(UnsafeCaptchaConfiguration::class)
        ->and($store)->toBe([]);
});

it('is refused in custom live environments by default', function (): void {
    $store = [];

    expect(fn (): array => seedInto($store, 'codecanyon'))->toThrow(UnsafeCaptchaConfiguration::class)
        ->and($store)->toBe([]);
});

it('refuses to verify with the published pair in production, whichever source holds it', function (): void {
    $keys = published(Provider::Turnstile);
    $stored = new Credentials($keys['site_key'], $keys['secret'], CredentialSource::Database);

    expect(fn () => (new GuardProductionSafety)(Provider::Turnstile, $stored, 'production'))
        ->toThrow(UnsafeCaptchaConfiguration::class);

    // The negative control: the same source with a different pair passes, so the guard is judging
    // the keys and not the source.
    $own = new Credentials($keys['site_key'], $keys['secret'] . 'x', CredentialSource::Database);
    (new GuardProductionSafety)(Provider::Turnstile, $own, 'production');

    // And the same published pair is fine outside production.
    (new GuardProductionSafety)(Provider::Turnstile, $stored, 'local');

    expect(true)->toBeTrue();
});
