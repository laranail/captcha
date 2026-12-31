<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
use Simtabi\Laranail\Captcha\Services\CaptchaService;
use Simtabi\Laranail\Captcha\Contracts\CredentialStore;
use Simtabi\Laranail\Captcha\Rules\Captcha as CaptchaRule;
use Simtabi\Laranail\Captcha\Actions\ResolveCredentials;
use Simtabi\Laranail\Captcha\Actions\GuardProductionSafety;

/**
 * `skip_when_unconfigured` is for an application with no credentials. A configuration the
 * production guard refuses is a different thing, and letting it through would accept everything,
 * which is what the guard exists to prevent.
 */
it('does not skip a configuration the production guard refuses', function (string $provider): void {
    config()->set('laranail.captcha.provider', $provider);
    config()->set('laranail.captcha.verification.skip_when_unconfigured', true);
    app()->detectEnvironment(fn (): string => 'production');

    foreach ([CredentialStore::class, ResolveCredentials::class, GuardProductionSafety::class, CaptchaService::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    $validator = Validator::make(['captcha' => 'any-token'], ['captcha' => [new CaptchaRule]]);

    expect($validator->fails())->toBeTrue();
})->with([
    'null provider'            => 'null',
    'misspelled provider name' => 'turnstlie',
]);
