<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Captcha\Actions;

use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Enums\CredentialSource;
use Simtabi\Laranail\Captcha\ValueObjects\Credentials;
use Simtabi\Laranail\Captcha\Credentials\TestKeyCredentialStore;
use Simtabi\Laranail\Captcha\Exceptions\UnsafeCaptchaConfiguration;

/**
 * Refuse a configuration that would verify everything in production.
 *
 * Two ways in: the null adapter, and the published test keys. Both look completely healthy —
 * valid config, successful verification, no error — while accepting every submission.
 *
 * The interesting part is what counts as production. Asking `app()->environment()` is not enough,
 * because `APP_ENV` is a deployment name and some products treat it as a feature flag: Worksuite
 * ships `codecanyon` on live installations. So production is a fail-closed default: only an
 * environment explicitly listed as non-production (local and testing by default) is safe, while
 * every other name — known or unknown, including `codecanyon`, `live` and `staging` — counts as
 * production. The explicit production list is consulted first, so it can still deny an environment
 * an operator has mistakenly added to the safe list. The caller may pass an explicit environment
 * that overrides the container's — the same shape `licence-override-vendor-presets` arrived at for
 * the same reason.
 */
final readonly class GuardProductionSafety
{
    /** @var list<string> */
    private array $productionEnvironments;

    /** @var list<string> */
    private array $nonProductionEnvironments;

    /**
     * @param list<string> $productionEnvironments
     * @param list<string> $nonProductionEnvironments
     */
    public function __construct(
        array $productionEnvironments = ['production', 'prod'],
        private bool $allowNullInProduction = false,
        array $nonProductionEnvironments = ['local', 'testing'],
    ) {
        $this->productionEnvironments = self::normalise($productionEnvironments);
        $this->nonProductionEnvironments = self::normalise($nonProductionEnvironments);
    }

    /**
     * @throws UnsafeCaptchaConfiguration
     */
    public function __invoke(
        Provider $provider,
        Credentials $credentials,
        string $environment,
        ?string $configuredProvider = null,
    ): void {
        if (! $this->isProduction($environment)) {
            return;
        }

        // An unknown provider name falls back to the null provider so a typo does not take the
        // application down at boot. In production that fallback must not become a way to run the
        // null adapter just because `allow_in_production` is set: validate the configured name
        // itself, not only what it degraded to.
        if ($configuredProvider !== null && Provider::tryFrom($configuredProvider) === null) {
            throw UnsafeCaptchaConfiguration::invalidProviderInProduction($configuredProvider);
        }

        if ($provider === Provider::NullProvider && ! $this->allowNullInProduction) {
            throw UnsafeCaptchaConfiguration::nullProviderInProduction();
        }

        // The published pair is worthless wherever it was read from. A demo seeder copies it into a
        // database row, where its source is no longer TestKeys, so the source alone cannot be trusted.
        if (
            $credentials->source === CredentialSource::TestKeys
            || $this->isPublishedPair($provider, $credentials, $environment)
        ) {
            throw UnsafeCaptchaConfiguration::testKeysInProduction($provider);
        }
    }

    public function isProduction(string $environment): bool
    {
        $environment = strtolower(trim($environment));

        // The explicit production list wins, then the safe list is the only way out. Anything
        // unlisted — a custom deployment name or a typo — fails closed as production.
        if (in_array($environment, $this->productionEnvironments, true)) {
            return true;
        }

        return ! in_array($environment, $this->nonProductionEnvironments, true);
    }

    /**
     * @param list<string> $environments
     *
     * @return list<string>
     */
    private static function normalise(array $environments): array
    {
        return array_values(array_unique(array_map(
            static fn (string $environment): string => strtolower(trim($environment)),
            $environments,
        )));
    }

    /**
     * Whether the keys are the vendor's published pair, whatever source supplied them.
     *
     * Asks the test-key store itself, with the environment forced into its allow-list, so there is
     * one list of published keys and it lives in that store.
     */
    private function isPublishedPair(Provider $provider, Credentials $credentials, string $environment): bool
    {
        $published = (new TestKeyCredentialStore(true, [$environment]))->get($provider, $environment);

        return $published instanceof Credentials
            && $published->siteKey === $credentials->siteKey
            && $published->secret === $credentials->secret;
    }
}
