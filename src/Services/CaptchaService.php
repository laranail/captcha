<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Captcha\Services;

use RuntimeException;
use Psr\Log\LoggerInterface;
use Psr\Clock\ClockInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Simtabi\Laranail\Captcha\AdapterFactory;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Enums\ErrorCode;
use Simtabi\Laranail\Captcha\Testing\CaptchaFake;
use Simtabi\Laranail\Captcha\ValueObjects\Widget;
use Simtabi\Laranail\Captcha\Support\CaptchaState;
use Simtabi\Laranail\Captcha\Actions\VerifyCaptcha;
use Simtabi\Laranail\Captcha\Contracts\ReplayGuard;
use Simtabi\Laranail\Captcha\Contracts\CaptchaAdapter;
use Simtabi\Laranail\Captcha\Actions\ResolveCredentials;
use Simtabi\Laranail\Captcha\Contracts\ChallengePayload;
use Simtabi\Laranail\Captcha\Contracts\IssuesChallenges;
use Simtabi\Laranail\Captcha\Testing\VerificationAttempt;
use Simtabi\Laranail\Captcha\Actions\GuardProductionSafety;
use Simtabi\Laranail\Captcha\ValueObjects\VerificationPolicy;
use Simtabi\Laranail\Captcha\ValueObjects\VerificationResult;
use Simtabi\Laranail\Captcha\ValueObjects\VerificationContext;
use Simtabi\Laranail\Captcha\Exceptions\UnsafeCaptchaConfiguration;

/**
 * The package's public surface, and what the `Captcha` facade proxies to.
 *
 * Orchestration only: it decides *which* adapter is active, refuses configurations that would
 * accept everything, and hands the work to the actions. The checks themselves live in
 * {@see VerifyCaptcha}, so they apply identically whether verification is reached through the
 * validation rule, the facade, or a queued job.
 */
final class CaptchaService
{
    private ?CaptchaAdapter $adapter = null;

    public function __construct(
        private readonly AdapterFactory $factory,
        private readonly Provider $provider,
        private readonly ResolveCredentials $resolveCredentials,
        private readonly GuardProductionSafety $guard,
        private readonly ReplayGuard $replayGuard,
        private readonly ClockInterface $clock,
        private readonly VerificationPolicy $policy,
        private readonly Dispatcher $events,
        private readonly LoggerInterface $logger,
        /**
         * Null where a host constructed the service itself, which predates this parameter. Absent
         * state means enabled, so an older construction site keeps today's behaviour exactly.
         */
        private readonly ?CaptchaState $state = null,
        /**
         * The provider name as configured, before an unknown value was mapped to the null
         * provider. Lets the production guard refuse the typo itself rather than accepting the
         * fallback as a deliberate null-provider choice.
         */
        private readonly ?string $configuredProvider = null,
    ) {}

    /**
     * Whether captcha is switched on, from the stored flag or config.
     *
     * Consulted by the validation rule and the widget, so an operator can turn captcha off
     * without a deploy. `verify()` deliberately does NOT consult it: it is the low-level call,
     * and a method named `verify` that returns success because of a setting is a trap for
     * anything calling it directly.
     */
    public function isEnabled(): bool
    {
        return $this->state?->isEnabled() ?? true;
    }

    /** The post-answer checks, so the rule can read the unconfigured policy. */
    public function policy(): VerificationPolicy
    {
        return $this->policy;
    }

    public function verify(?string $token, ?VerificationContext $context = null): VerificationResult
    {
        try {
            $this->assertSafe();
        } catch (UnsafeCaptchaConfiguration $exception) {
            // Fails closed, and loudly in the log rather than on the page. Letting this reach the
            // handler would turn a misconfiguration into a 500 on the login form, and the message
            // names the credentials involved — not something to render to a visitor.
            $this->logger->error('[laranail/captcha] ' . $exception->getMessage());

            return VerificationResult::failed(ErrorCode::NotConfigured);
        }

        $verify = new VerifyCaptcha(
            adapter: $this->adapter(),
            replayGuard: $this->replayGuard,
            clock: $this->clock,
            policy: $this->policy,
            events: $this->events,
        );

        return $verify($token, $context);
    }

    public function widget(?string $instanceId = null): Widget
    {
        return $this->adapter()->widget($instanceId ?? Widget::generateId());
    }

    /**
     * Mint a challenge, for the self-hosted providers that issue their own.
     *
     * Returns null for everything else, which is what the challenge endpoint answers 404 on — so
     * an application using Turnstile has no live public route for a code path it never uses.
     */
    public function issueChallenge(): ?ChallengePayload
    {
        $adapter = $this->adapter();

        return $adapter instanceof IssuesChallenges ? $adapter->issue() : null;
    }

    public function adapter(): CaptchaAdapter
    {
        return $this->adapter ??= $this->factory->make($this->provider);
    }

    public function provider(): Provider
    {
        return $this->adapter?->provider() ?? $this->provider;
    }

    public function isConfigured(): bool
    {
        return $this->adapter()->isConfigured();
    }

    /**
     * Swap in the null adapter for the rest of the test.
     *
     * Kept from the package this replaces, where it was the one piece of the public API that made
     * host-application tests bearable. Guarded the same way as everything else: the production
     * check runs on the swapped adapter too, so `fake()` left in a deployed code path fails closed
     * rather than silently disabling protection.
     */
    public function fake(bool $verifies = true): self
    {
        $this->adapter = new CaptchaFake($verifies);

        return $this;
    }

    /** Verify successfully, but with a score — for exercising the review band. */
    public function fakeScore(float $score): self
    {
        $this->adapter = new CaptchaFake(score: $score);

        return $this;
    }

    /**
     * Answer a scripted sequence, one result per call.
     *
     * For a flow that verifies more than once — a retry after a failure, or a two-step form.
     *
     * @param list<VerificationResult> $results
     */
    public function fakeSequence(array $results): self
    {
        $this->adapter = (new CaptchaFake)->queue($results);

        return $this;
    }

    /**
     * Assertions delegate to the installed fake.
     *
     * They live here so `fake()` can keep returning the service — its signature is `self` and the
     * facade advertises that, so handing back the double instead would be a silent breaking change
     * for anyone chaining off it. The assertions themselves are implemented in `src/Testing`,
     * because that is the only place PHPUnit's `Assert` belongs: it is a dev-only dependency, and
     * importing it into a production service would make the package unusable without it.
     *
     * @param null|callable(VerificationAttempt): bool $matching
     */
    public function assertVerified(?callable $matching = null): self
    {
        $this->installedFake()->assertVerified($matching);

        return $this;
    }

    /**
     * @param null|callable(VerificationAttempt): bool $matching
     */
    public function assertFailed(?callable $matching = null): self
    {
        $this->installedFake()->assertFailed($matching);

        return $this;
    }

    public function assertNothingVerified(): self
    {
        $this->installedFake()->assertNothingVerified();

        return $this;
    }

    public function assertVerifiedCount(int $expected): self
    {
        $this->installedFake()->assertVerifiedCount($expected);

        return $this;
    }

    /** Undo a {@see self::fake()}, restoring the configured adapter. */
    public function forgetAdapter(): void
    {
        $this->adapter = null;
    }

    /** The installed fake, or a clear failure naming what was forgotten. */
    private function installedFake(): CaptchaFake
    {
        $adapter = $this->adapter;

        if (! $adapter instanceof CaptchaFake) {
            throw new RuntimeException(
                'Call Captcha::fake() before asserting against captcha verifications.',
            );
        }

        return $adapter;
    }

    /**
     * @throws UnsafeCaptchaConfiguration
     */
    private function assertSafe(): void
    {
        ($this->guard)(
            $this->provider(),
            ($this->resolveCredentials)($this->provider()),
            $this->resolveCredentials->environment(),
            $this->configuredProvider,
        );
    }
}
