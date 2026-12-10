<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Captcha\Support;

use Throwable;
use Psr\Log\LoggerInterface;
use Simtabi\Laranail\Captcha\Contracts\ProvidesCaptchaState;

/**
 * Whether captcha is switched on, resolved once per request.
 *
 * Bound `scoped` rather than `singleton`: the answer comes from a database row, and a long-running
 * worker holding the first request's reading for the life of the process would make the switch
 * take effect only after a restart — which is the one thing it exists to avoid.
 *
 * The default is ON. Every failure path here resolves to the config value rather than to false: a
 * store that throws, a table that is missing, a model with no opinion. A switch that fails off is
 * not a switch, it is an outage that silently removes bot protection.
 */
final class CaptchaState
{
    private ?bool $resolved = null;

    public function __construct(
        private readonly ?ProvidesCaptchaState $settings,
        private readonly bool $default,
        private readonly string $environment,
        private readonly LoggerInterface $logger,
    ) {}

    public function isEnabled(): bool
    {
        return $this->resolved ??= $this->resolve();
    }

    private function resolve(): bool
    {
        if (! $this->settings instanceof ProvidesCaptchaState) {
            return $this->default;
        }

        try {
            // A host-supplied model. Its implementation is not ours, so a throw is treated as "no
            // opinion" and logged, never as an answer.
            return $this->settings->captchaEnabled($this->environment) ?? $this->default;
        } catch (Throwable $exception) {
            $this->logger->warning(
                '[laranail/captcha] The settings model could not answer whether captcha is '
                . 'enabled, so the configured default is used: ' . $exception->getMessage(),
            );

            return $this->default;
        }
    }
}
