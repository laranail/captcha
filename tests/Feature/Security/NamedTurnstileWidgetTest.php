<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Contracts\CredentialStore;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;

/**
 * The rule bound to `captcha_login` reads that field and expects the action `login`, so the
 * Turnstile widget has to be told both.
 */
it('gives a named Turnstile widget its action and its field name', function (): void {
    config()->set('laranail.captcha.provider', Provider::Turnstile->value);
    config()->set('laranail.captcha.environments.default.turnstile', [
        'site_key' => 'site-key',
        'secret'   => TestCredentials::secret('captcha'),
    ]);
    app()->forgetInstance(CredentialStore::class);

    expect(Blade::render('<form><x-captcha name="login" /></form>'))
        ->toContain('data-action="login"')
        ->toContain('data-response-field-name="captcha_login"');

    expect(Blade::render('<form><x-captcha /></form>'))
        ->not->toContain('data-action=')
        ->not->toContain('data-response-field-name=');
});
