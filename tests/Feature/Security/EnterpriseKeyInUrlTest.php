<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Simtabi\Laranail\Captcha\Services\CaptchaService;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;

/** A URL reaches HTTP client events, debug toolbars and error breadcrumbs; a header mostly does not. */
it('keeps the Enterprise API key out of the request URL', function (): void {
    $secret = TestCredentials::secret('captcha');
    config()->set('laranail.captcha.provider', 'recaptcha-enterprise');
    config()->set('laranail.captcha.environments.default.recaptcha-enterprise', [
        'site_key'   => 'site-key',
        'secret'     => $secret,
        'project_id' => 'project',
    ]);
    Http::fake(['*' => Http::response(['tokenProperties' => ['valid' => true]])]);

    app(CaptchaService::class)->verify('a-token');

    Http::assertSent(static fn ($request): bool => ! str_contains($request->url(), $secret)
        && $request->header('X-Goog-Api-Key') === [$secret]);
});
