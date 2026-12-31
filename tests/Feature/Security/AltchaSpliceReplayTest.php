<?php

declare(strict_types=1);

use Simtabi\Laranail\Captcha\Enums\ErrorCode;
use Simtabi\Laranail\Captcha\Services\CaptchaService;

/**
 * The challenge hash covers `salt . number`, so moving a leading digit of the number onto the end
 * of the salt leaves the hash and signature intact while changing the salt the replay store is
 * keyed on. One solved puzzle must be redeemable once, however it is cut.
 */
beforeEach(function (): void {
    config()->set('laranail.captcha.provider', 'altcha');
    config()->set('laranail.captcha.providers.altcha.max_number', 500);
});

it('refuses a solved challenge re-cut between the salt and the number', function (): void {
    $captcha = app(CaptchaService::class);

    // A number with at least two digits, so there is a digit to move.
    do {
        $challenge = $captcha->issueChallenge()->toArray();

        for ($number = 0; hash('sha256', $challenge['salt'] . $number) !== $challenge['challenge']; $number++) {
        }
    } while ($number < 10 || ((string) $number)[1] === '0');

    $encode = static fn (string $salt, int $number): string => base64_encode((string) json_encode([
        'algorithm' => $challenge['algorithm'],
        'challenge' => $challenge['challenge'],
        'salt'      => $salt,
        'number'    => $number,
        'signature' => $challenge['signature'],
    ]));

    expect($captcha->verify($encode($challenge['salt'], $number))->passes())->toBeTrue();

    $spliced = $encode($challenge['salt'] . ((string) $number)[0], (int) substr((string) $number, 1));
    $result = $captcha->verify($spliced);

    expect($result->passes())->toBeFalse()
        ->and($result->failedBecause(ErrorCode::InvalidResponse))->toBeTrue();
});
