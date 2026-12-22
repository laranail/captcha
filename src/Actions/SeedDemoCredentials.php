<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Captcha\Actions;

use Closure;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\ValueObjects\Credentials;
use Simtabi\Laranail\Captcha\Credentials\TestKeyCredentialStore;
use Simtabi\Laranail\Captcha\Exceptions\UnsafeCaptchaConfiguration;

/**
 * Writes each mapped provider's published test keys into a host's own settings rows, so a fresh
 * install has working demo credentials per provider.
 *
 * The row map is the one {@see \Simtabi\Laranail\Captcha\Credentials\MappedSettings} takes, so a
 * host names its rows once and reads and seeds through the same map. Rows that already hold a value
 * are left alone, an operator's own keys included, which makes it safe to run on a live database.
 * Refused in production, because a database row carrying the published pair verifies every token;
 * {@see GuardProductionSafety} refuses to verify with one for the same reason, wherever it is stored.
 */
final readonly class SeedDemoCredentials
{
    public function __construct(private GuardProductionSafety $guard) {}

    /**
     * @param array<string, array<string, string>> $rows provider value => credential key => row name
     * @param Closure(string): mixed $reader reads one row, null when never written
     * @param Closure(string, string): void $writer writes one row: row name, value
     *
     * @return list<string> the rows written
     *
     * @throws UnsafeCaptchaConfiguration in a production environment
     */
    public function __invoke(array $rows, Closure $reader, Closure $writer, string $environment): array
    {
        if ($this->guard->isProduction($environment)) {
            throw UnsafeCaptchaConfiguration::demoCredentialsInProduction($environment);
        }

        $written = [];

        foreach ($rows as $value => $keys) {
            $provider = Provider::tryFrom($value);
            $credentials = $provider === null
                ? null
                : (new TestKeyCredentialStore(true, [$environment]))->get($provider, $environment);

            if (! $credentials instanceof Credentials) {
                continue;
            }

            $published = ['site_key' => $credentials->siteKey, 'secret' => $credentials->secret];

            foreach ($keys as $key => $row) {
                $demo = $published[$key] ?? null;

                if ($demo === null || $reader($row) !== null || in_array($row, $written, true)) {
                    continue;
                }

                $writer($row, $demo);
                $written[] = $row;
            }
        }

        return $written;
    }
}
