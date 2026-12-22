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
 * ships `codecanyon` on live installations. An environment name that is in neither the allow-list
 * nor the deny-list would sail past a naive check, so the deny-list is consulted first and the
 * caller may pass an explicit environment that overrides the container's — the same shape
 * `licence-override-vendor-presets` arrived at for the same reason.
 */
final readonly class GuardProductionSafety
{
    /**
     * @param list<string> $productionEnvironments
     */
    public function __construct(
        private array $productionEnvironments = ['production', 'prod'],
        private bool $allowNullInProduction = false,
    ) {}

    /**
     * @throws UnsafeCaptchaConfiguration
     */
    public function __invoke(Provider $provider, Credentials $credentials, string $environment): void
    {
        if (! $this->isProduction($environment)) {
            return;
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
        return in_array(strtolower($environment), $this->productionEnvironments, true);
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
