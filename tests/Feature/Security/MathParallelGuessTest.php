<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Simtabi\Laranail\Captcha\Enums\ErrorCode;
use Simtabi\Laranail\Captcha\Support\SystemClock;
use Simtabi\Laranail\Captcha\Adapters\Math\ProblemGenerator;
use Simtabi\Laranail\Captcha\Adapters\Math\MathCaptchaAdapter;
use Simtabi\Laranail\Captcha\ValueObjects\VerificationContext;

/**
 * One guess per challenge has to hold for requests that arrive together. `pull()` is a read
 * followed by a delete, so a second request landing between the two reads the same answer.
 */
it('gives a second in-flight request no guess at the same challenge', function (): void {
    $store = new class extends ArrayStore
    {
        public ?Closure $duringForget = null;

        public function forget($key): bool
        {
            $hook = $this->duringForget;
            $this->duringForget = null;
            $hook?->__invoke();

            return parent::forget($key);
        }
    };

    $adapter = new MathCaptchaAdapter(
        hmacKey: bin2hex(random_bytes(16)),
        cache: new Repository($store),
        clock: new SystemClock,
        problems: new ProblemGenerator(1),
    );

    $problem = $adapter->issue();
    $token = static fn (int $answer): string => base64_encode((string) json_encode([
        'id'        => $problem->id,
        'expires'   => $problem->expiresAt->getTimestamp(),
        'signature' => $problem->signature,
        'answer'    => $answer,
    ]));

    $second = null;
    $store->duringForget = function () use ($adapter, $token, &$second): void {
        $second = $adapter->verify($token(1), VerificationContext::none());
    };

    $adapter->verify($token(0), VerificationContext::none());

    expect($second)->not->toBeNull()
        ->and($second->failedBecause(ErrorCode::Replayed))->toBeTrue();
});
