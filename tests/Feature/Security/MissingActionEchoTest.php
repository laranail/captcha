<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Enums\ErrorCode;
use Simtabi\Laranail\Captcha\Services\CaptchaService;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\Captcha\ValueObjects\VerificationContext;

/**
 * reCAPTCHA v3 and Enterprise tokens are minted by `grecaptcha.execute()`, which the visitor can
 * call without an action. A token carrying none must not satisfy a rule that names one.
 */
it('refuses a score token that echoes no action when one is expected', function (Provider $provider, array $body): void {
    config()->set('laranail.captcha.provider', $provider->value);
    config()->set('laranail.captcha.environments.default.' . $provider->value, [
        'site_key'   => 'site-key',
        'secret'     => TestCredentials::secret('captcha'),
        'project_id' => 'project',
    ]);
    Http::fake(['*' => Http::response($body)]);

    $result = app(CaptchaService::class)->verify('a-token', new VerificationContext(action: 'login'));

    expect($result->passes())->toBeFalse()
        ->and($result->failedBecause(ErrorCode::ActionMismatch))->toBeTrue();
})->with([
    'v3'         => [Provider::ReCaptchaV3, ['success' => true, 'score' => 0.9]],
    'enterprise' => [Provider::ReCaptchaEnterprise, ['tokenProperties' => ['valid' => true], 'riskAnalysis' => ['score' => 0.9]]],
]);
