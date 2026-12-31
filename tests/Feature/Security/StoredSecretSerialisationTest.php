<?php

declare(strict_types=1);

use Simtabi\Laranail\Captcha\Models\CaptchaSetting;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;

/**
 * The `encrypted` cast decrypts on the way out, so a serialised model (an API response, a log
 * context, a queued payload) carried the provider secret in the clear.
 */
it('leaves the value out of arrays and JSON but still reads it', function (): void {
    $secret = TestCredentials::secret('stored');

    CaptchaSetting::query()->create([
        'provider' => 'turnstile', 'environment' => 'testing', 'key' => 'secret', 'value' => $secret,
    ]);

    $row = CaptchaSetting::query()->firstOrFail();

    expect($row->toArray())->not->toHaveKey('value')
        ->and($row->toJson())->not->toContain($secret)
        ->and($row->value)->toBe($secret)
        ->and($row->captchaSetting('turnstile', 'secret', 'testing'))->toBe($secret);
});

it('does not mass assign columns it does not own', function (): void {
    expect((new CaptchaSetting)->isFillable('id'))->toBeFalse()
        ->and((new CaptchaSetting)->getGuarded())->not->toBe([]);
});
