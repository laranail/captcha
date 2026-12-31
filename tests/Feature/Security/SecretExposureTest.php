<?php

declare(strict_types=1);

use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;
use Simtabi\Laranail\Captcha\Enums\CredentialSource;
use Simtabi\Laranail\Captcha\ValueObjects\Credentials;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;

it('keeps the secret out of dd() and dump()', function (): void {
    $secret = TestCredentials::secret('captcha');
    $credentials = new Credentials('site-key', $secret, CredentialSource::Config, ['client' => $secret]);

    $dumped = (new CliDumper)->dump((new VarCloner)->cloneVar(['nested' => $credentials]), true);

    expect($dumped)->toContain('site-key', '[redacted]')
        ->and($dumped)->not->toContain($secret);
});
