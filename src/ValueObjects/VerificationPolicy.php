<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Captcha\ValueObjects;

use Simtabi\Laranail\Captcha\Support\CaptchaConfig;

/**
 * The checks applied to a response after the provider has answered.
 *
 * Read from config once and passed around as a value, so the layers that enforce it never touch
 * `config()` and can be tested by constructing a policy directly.
 */
final readonly class VerificationPolicy
{
    /**
     * @param list<string> $allowedHostnames
     */
    public function __construct(
        public bool $enforceHostname = true,
        public array $allowedHostnames = [],
        public bool $enforceAction = true,
        public int $maxAgeSeconds = 300,
        public bool $replayGuardEnabled = true,
        public int $replayTtlSeconds = 600,
        public float $allowScore = 0.5,
        public float $reviewScore = 0.3,
        /**
         * Let a submission through when captcha is not configured at all.
         *
         * Off by default, and that default is the safe one: an unconfigured captcha otherwise
         * accepts nothing, which is visible immediately, rather than accepting everything, which
         * is visible only when the spam arrives. Turn it on where the form must keep working
         * without credentials — a local environment, or an open-source application whose
         * operators may never set any.
         */
        public bool $skipWhenUnconfigured = false,
        /**
         * Treat a Turnstile token with no action as a mismatch when one is expected.
         *
         * Turn it off only where widgets are rendered without `data-action`, since anyone can mint
         * such a token with the public site key.
         */
        public bool $requireTurnstileAction = true,
    ) {}

    public static function fromConfig(CaptchaConfig $config): self
    {
        return new self(
            enforceHostname: $config->bool('verification.enforce_hostname', true),
            allowedHostnames: $config->strings('verification.allowed_hostnames'),
            enforceAction: $config->bool('verification.enforce_action', true),
            maxAgeSeconds: $config->int('verification.max_age', 300),
            replayGuardEnabled: $config->bool('verification.replay_guard.enabled', true),
            replayTtlSeconds: $config->int('verification.replay_guard.ttl', 600),
            allowScore: $config->float('verification.score.allow', 0.5),
            reviewScore: $config->float('verification.score.review', 0.3),
            skipWhenUnconfigured: $config->bool('verification.skip_when_unconfigured', false),
            requireTurnstileAction: $config->bool('verification.require_turnstile_action', true),
        );
    }

    /**
     * Hostnames a challenge may legitimately have been solved on.
     *
     * The context wins when it names any, so a route serving a second domain can widen the set
     * without loosening it globally.
     *
     * @return list<string>
     */
    public function hostnamesFor(VerificationContext $context): array
    {
        return array_values($context->allowedHostnames !== []
            ? $context->allowedHostnames
            : $this->allowedHostnames);
    }
}
