<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Enums\ErrorCode;
use Simtabi\Laranail\Captcha\Services\CaptchaService;
use Simtabi\Laranail\Captcha\Contracts\CredentialStore;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\Captcha\ValueObjects\VerificationContext;

/**
 * A widget rendered without `data-action` yields a token whose action is empty, and anyone can
 * render one with the public site key. Such a token must not satisfy a rule that names an action.
 */
beforeEach(function (): void {
    config()->set('laranail.captcha.provider', Provider::Turnstile->value);
    config()->set('laranail.captcha.environments.default.turnstile', [
        'site_key' => 'site-key',
        'secret'   => TestCredentials::secret('captcha'),
    ]);
    app()->forgetInstance(CredentialStore::class);
});

it('refuses a token with no action when one is expected', function (array $body): void {
    Http::fake(['*' => Http::response($body)]);

    $result = app(CaptchaService::class)->verify('a-token', new VerificationContext(action: 'login'));

    expect($result->passes())->toBeFalse()
        ->and($result->failedBecause(ErrorCode::ActionMismatch))->toBeTrue();
})->with([
    'empty'  => [['success' => true, 'action' => '']],
    'absent' => [['success' => true]],
]);

it('accepts a token with no action when none is expected', function (): void {
    Http::fake(['*' => Http::response(['success' => true, 'action' => ''])]);

    expect(app(CaptchaService::class)->verify('a-token')->passes())->toBeTrue();
});

it('accepts a token with no action when the application opts out', function (): void {
    config()->set('laranail.captcha.verification.require_turnstile_action', false);
    Http::fake(['*' => Http::response(['success' => true, 'action' => ''])]);

    expect(app(CaptchaService::class)->verify('a-token', new VerificationContext(action: 'login'))->passes())->toBeTrue();
});
