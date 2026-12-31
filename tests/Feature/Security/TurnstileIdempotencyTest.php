<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Simtabi\Laranail\Captcha\Services\CaptchaService;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;

/**
 * Cloudflare answers a repeated `idempotency_key` with the first answer again. A key derived from
 * the token therefore turns every replay into a "retry", leaving only the local replay guard.
 */
beforeEach(function (): void {
    config()->set('laranail.captcha.provider', 'turnstile');
    config()->set('laranail.captcha.environments.default.turnstile', [
        'site_key' => 'site-key',
        'secret'   => TestCredentials::secret('captcha'),
    ]);
    config()->set('laranail.captcha.verification.replay_guard.enabled', false);
});

it('does not present a second verification of a token as a retry of the first', function (): void {
    $keys = [];
    Http::fake(function ($request) use (&$keys) {
        $keys[] = $request->data()['idempotency_key'];

        return Http::response(['success' => true]);
    });

    app(CaptchaService::class)->verify('the-same-token');
    app(CaptchaService::class)->verify('the-same-token');

    expect($keys)->toHaveCount(2)
        ->and($keys[0])->not->toBe($keys[1])
        ->and($keys[0])->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/');
});

it('keeps one key across the retry within a verification', function (): void {
    $keys = [];
    Http::fake(function ($request) use (&$keys) {
        $keys[] = $request->data()['idempotency_key'];

        return count($keys) === 1 ? Http::response([], 500) : Http::response(['success' => true]);
    });

    expect(app(CaptchaService::class)->verify('a-token')->passes())->toBeTrue()
        ->and($keys)->toHaveCount(2)
        ->and($keys[0])->toBe($keys[1]);
});
