<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Enums\ErrorCode;
use Simtabi\Laranail\Captcha\Services\CaptchaService;
use Simtabi\Laranail\Captcha\Contracts\CredentialStore;
use Simtabi\Laranail\Captcha\Actions\ResolveCredentials;
use Simtabi\Laranail\Captcha\Actions\GuardProductionSafety;

/**
 * The two ways a production deployment can end up accepting every submission.
 *
 * Both look completely healthy from the outside: the application boots, the config validates,
 * verification returns success, nothing is logged. The only symptom is that the captcha stopped
 * working, and nobody notices until the spam arrives.
 */
function inEnvironment(string $environment = 'production'): void
{
    app()->detectEnvironment(fn (): string => $environment);

    app()->forgetInstance(CredentialStore::class);
    app()->forgetInstance(ResolveCredentials::class);
    app()->forgetInstance(GuardProductionSafety::class);
    app()->forgetInstance(CaptchaService::class);
}

it('refuses the null provider in production', function (): void {
    config()->set('laranail.captcha.provider', 'null');
    inEnvironment();

    $result = app(CaptchaService::class)->verify('any-token');

    // Fails closed. A misconfiguration blocking submissions is recoverable; one accepting them
    // silently is not.
    expect($result->passes())->toBeFalse()
        ->and($result->failedBecause(ErrorCode::NotConfigured))->toBeTrue();
});

it('refuses the null provider in custom live environments by default', function (string $environment): void {
    config()->set('laranail.captcha.provider', 'null');
    inEnvironment($environment);

    // APP_ENV is a deployment name, and some products ship it as a feature flag — Worksuite
    // reports `codecanyon` on live installations. Production safety fails closed, so anything not
    // explicitly listed as non-production is treated as live.
    $result = app(CaptchaService::class)->verify('any-token');

    expect($result->passes())->toBeFalse()
        ->and($result->failedBecause(ErrorCode::NotConfigured))->toBeTrue();
})->with(['production', 'prod', 'codecanyon', 'live', 'staging']);

it('allows the null provider in explicitly non-production environments', function (string $environment): void {
    config()->set('laranail.captcha.provider', 'null');
    inEnvironment($environment);

    expect(app(CaptchaService::class)->verify('any-token')->passes())->toBeTrue();
})->with(['local', 'testing']);

it('allows the null provider in an environment explicitly opted out of production', function (): void {
    config()->set('laranail.captcha.provider', 'null');
    config()->set('laranail.captcha.non_production_environments', ['local', 'testing', 'staging']);
    inEnvironment('staging');

    expect(app(CaptchaService::class)->verify('any-token')->passes())->toBeTrue();
});

it('keeps an explicitly listed production environment refused even if also listed as safe', function (): void {
    config()->set('laranail.captcha.provider', 'null');
    config()->set('laranail.captcha.production_environments', ['production', 'prod', 'live']);
    config()->set('laranail.captcha.non_production_environments', ['local', 'testing', 'live']);
    inEnvironment('live');

    expect(app(CaptchaService::class)->verify('any-token')->passes())->toBeFalse();
});

it('allows the null provider in production only when written down', function (): void {
    config()->set('laranail.captcha.provider', 'null');
    config()->set('laranail.captcha.providers.null.allow_in_production', true);
    inEnvironment();

    // The escape hatch exists because there are legitimate uses — a staging environment sharing
    // the production APP_ENV. The point is that it cannot happen by accident.
    expect(app(CaptchaService::class)->verify('any-token')->passes())->toBeTrue();
});

it('refuses the published test keys in production', function (): void {
    config()->set('laranail.captcha.provider', 'turnstile');
    config()->set('laranail.captcha.environments.default', []);
    config()->set('laranail.captcha.credentials.test_keys.enabled', true);
    config()->set('laranail.captcha.credentials.test_keys.environments', ['local', 'testing', 'production']);
    inEnvironment();

    Http::fake(fn () => Http::response(['success' => true], 200));

    // Even with an operator having listed production as a test-key environment, which is the
    // mistake this guard exists for. The store would happily serve keys that verify anything.
    expect(app(CaptchaService::class)->verify('any-token')->passes())->toBeFalse();

    Http::assertNothingSent();
});

it('refuses the published test keys in custom live environments', function (string $environment): void {
    config()->set('laranail.captcha.provider', 'turnstile');
    config()->set('laranail.captcha.environments.default', []);
    config()->set('laranail.captcha.credentials.test_keys.enabled', true);
    config()->set('laranail.captcha.credentials.test_keys.environments', ['local', 'testing', $environment]);
    inEnvironment($environment);

    Http::fake(fn () => Http::response(['success' => true], 200));

    expect(app(CaptchaService::class)->verify('any-token')->passes())->toBeFalse()
        ->and(app(CaptchaService::class)->verify('any-token')->failedBecause(ErrorCode::NotConfigured))->toBeTrue();

    Http::assertNothingSent();
})->with(['codecanyon', 'live', 'staging']);

it('logs why it refused, without putting it on the page', function (): void {
    Log::spy();

    config()->set('laranail.captcha.provider', 'null');
    inEnvironment();

    app(CaptchaService::class)->verify('any-token');

    // The message names the fix, which makes it useful in a log and wrong to render to a
    // visitor. Letting the exception reach the handler would do both.
    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message): bool => str_contains($message, 'null')
            && str_contains($message, 'allow_in_production'));
});

it('refuses an unknown provider in production rather than accepting the null fallback', function (string $environment): void {
    Log::spy();

    config()->set('laranail.captcha.provider', 'not-a-provider');
    // Even a deployment that permits the null provider must not accept a typo as that choice.
    config()->set('laranail.captcha.providers.null.allow_in_production', true);
    inEnvironment($environment);

    $result = app(CaptchaService::class)->verify('any-token');

    expect($result->passes())->toBeFalse()
        ->and($result->failedBecause(ErrorCode::NotConfigured))->toBeTrue();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message): bool => str_contains($message, 'not-a-provider')
            && str_contains($message, 'not a known provider'));
})->with(['production', 'codecanyon']);

it('falls back to the null provider for an unknown provider outside production', function (string $environment): void {
    config()->set('laranail.captcha.provider', 'not-a-provider');
    inEnvironment($environment);

    $service = app(CaptchaService::class);

    expect($service->provider())->toBe(Provider::NullProvider)
        ->and($service->verify('any-token')->passes())->toBeTrue();
})->with(['local', 'testing']);

it('reads an unset provider as the null provider, not as a default one', function (): void {
    // `CAPTCHA_PROVIDER=null` in a .env file reaches config as PHP null.
    config()->set('laranail.captcha.provider');
    inEnvironment('testing');

    expect(app(CaptchaService::class)->provider())->toBe(Provider::NullProvider);
});

it('still allows an unset provider in production when the null provider is written down', function (): void {
    config()->set('laranail.captcha.provider');
    config()->set('laranail.captcha.providers.null.allow_in_production', true);
    inEnvironment();

    expect(app(CaptchaService::class)->verify('any-token')->passes())->toBeTrue();
});

it('treats every environment not explicitly listed as non-production as production', function (): void {
    $guard = new GuardProductionSafety;

    expect($guard->isProduction('production'))->toBeTrue()
        ->and($guard->isProduction('prod'))->toBeTrue()
        ->and($guard->isProduction('codecanyon'))->toBeTrue()
        ->and($guard->isProduction('live'))->toBeTrue()
        ->and($guard->isProduction('staging'))->toBeTrue()
        ->and($guard->isProduction('unknown-deployment'))->toBeTrue()
        ->and($guard->isProduction('local'))->toBeFalse()
        ->and($guard->isProduction('testing'))->toBeFalse();
});
