<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Contracts\CredentialStore;
use Simtabi\Laranail\Captcha\Services\CaptchaService;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;

/**
 * The Arkose `client` value becomes part of the verify host, and the request carries the private
 * key. Anything but a single DNS label would let the value choose where the key is sent.
 */
function arkoseClient(string $client): void
{
    config()->set('laranail.captcha.provider', Provider::Arkose->value);
    config()->set('laranail.captcha.environments.default.arkose', [
        'site_key' => 'site-key',
        'secret'   => TestCredentials::secret('captcha'),
        'client'   => $client,
    ]);
    app()->forgetInstance(CredentialStore::class);
    Http::fake(['*' => Http::response(['session_details' => ['solved' => true]])]);
}

it('sends nothing for a client value that is not one DNS label', function (string $client): void {
    arkoseClient($client);

    expect(app(CaptchaService::class)->verify('a-token')->passes())->toBeFalse();

    Http::assertNothingSent();
})->with([
    'path'          => 'evil.example/',
    'fragment'      => 'evil.example#',
    'query'         => 'evil.example?',
    'userinfo'      => 'user@evil.example/',
    'dot'           => 'evil.example.',
    'port'          => 'evil:8080/',
    'newline'       => "acme\n",
    'leading dash'  => '-acme',
]);

it('verifies against the subdomain of a well formed client', function (): void {
    arkoseClient('acme-co');

    expect(app(CaptchaService::class)->verify('a-token')->passes())->toBeTrue();

    Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://acme-co-verify.arkoselabs.com/'));
});
