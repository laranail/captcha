<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Captcha\Commands;

use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Support\CaptchaConfig;
use Simtabi\Laranail\Captcha\Enums\CredentialSource;
use Simtabi\Laranail\Console\Tools\Commands\Command;
use Simtabi\Laranail\Captcha\Services\CaptchaService;
use Simtabi\Laranail\Captcha\Actions\ResolveAttribution;
use Simtabi\Laranail\Captcha\Actions\ResolveCredentials;
use Simtabi\Laranail\Captcha\Actions\GuardProductionSafety;
use Simtabi\Laranail\Console\Tools\Commands\Concerns\SupportsNamespacedNames;

/**
 * Answers the question you actually have during an incident.
 *
 * Not "is a key set" — the config file always looks fine — but "which of the three sources is
 * serving this key right now, and is anything about that arrangement going to quietly accept every
 * submission". Those are the failures that leave an application looking completely healthy.
 */
final class DoctorCommand extends Command
{
    use SupportsNamespacedNames;

    protected $name = 'laranail::captcha.doctor';

    protected $description = 'Report the active captcha provider, where its credentials come from, and anything unsafe.';

    public function handle(
        CaptchaService $captcha,
        ResolveCredentials $resolveCredentials,
        GuardProductionSafety $guard,
        CaptchaConfig $config,
        ResolveAttribution $resolveAttribution,
    ): int {
        $provider = $captcha->provider();
        $environment = $resolveCredentials->environment();
        $credentials = $resolveCredentials($provider);

        $this->services->display()->header('laranail/captcha');

        $this->services->display()->keyValue([
            'Provider'          => $provider->label() . ' (' . $provider->value . ')',
            'Environment'       => $environment,
            'Configured'        => $captcha->isConfigured() ? 'yes' : 'no',
            'Credential source' => $credentials->source->label(),
            'Site key'          => $this->redact($credentials->siteKey),
            'Secret'            => $credentials->secret === '' ? '(none)' : '(set, redacted)',
            'Attribution'       => $this->attribution($resolveAttribution, $provider),
        ]);

        $problems = $this->problems($provider, $credentials->source, $environment, $guard, $config, $captcha, $resolveAttribution);

        foreach ($problems as $problem) {
            $this->services->display()->error($problem);
        }

        if ($problems !== []) {
            return self::FAILURE;
        }

        $this->services->display()->success('No problems found.');

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function problems(
        Provider $provider,
        CredentialSource $source,
        string $environment,
        GuardProductionSafety $guard,
        CaptchaConfig $config,
        CaptchaService $captcha,
        ResolveAttribution $resolveAttribution,
    ): array {
        $problems = [];

        if (! $captcha->isConfigured()) {
            $problems[] = "The [{$provider->value}] provider has no usable credentials in [{$environment}].";
        }

        $configuredProvider = $config->stringOrNull('provider');

        if (
            $guard->isProduction($environment)
            && $configuredProvider !== null
            && Provider::tryFrom($configuredProvider) === null
        ) {
            $problems[] = "The configured provider [{$configuredProvider}] is not a known provider; "
                . 'production refuses to fall back to the null provider. Set laranail.captcha.provider '
                . 'to one of: ' . implode(', ', array_map(
                    static fn (Provider $case): string => $case->value,
                    Provider::cases(),
                )) . '.';
        }

        // The headline check, and the one nobody thinks to make: an application running on keys
        // that verify every token looks perfectly configured from every other angle.
        if ($guard->isProduction($environment) && ! $source->isProductionSafe()) {
            $problems[] = "Production is resolving credentials from [{$source->value}], which accepts every submission.";
        }

        // Enforcement that compares nothing is a setting claiming a guarantee it does not provide,
        // so this fails rather than warns: a token minted on someone else's copy of your form
        // verifies here, and the config file says otherwise.
        //
        // Self-hosted providers are exempt because there is nothing to compare. A math or ALTCHA
        // challenge is solved against this application; no vendor returns a hostname for it. Firing
        // here made `doctor` exit non-zero on a default install — the zero-config path the README
        // promises — and advised setting a key that would not have changed the outcome.
        if (! $provider->isSelfHosted()
            && $config->bool('verification.enforce_hostname', true)
            && $config->strings('verification.allowed_hostnames') === []) {
            $problems[] = 'Hostname enforcement is on but no hostnames are listed, so nothing is compared. '
                . 'Set laranail.captcha.verification.allowed_hostnames.';
        }

        // Hiding the badge and suppressing the notice asks this package to breach the terms that
        // permit hiding the badge at all. It renders the notice regardless, so the page is
        // compliant and the setting is a lie -- which is worth a non-zero exit, because the only
        // other place it surfaces is a log line written once per process.
        if ($resolveAttribution->overridesAttribution($provider)) {
            $problems[] = 'laranail.captcha.branding.hide_badge is on while branding.notice is off, which '
                . 'would hide the vendor attribution entirely. The notice is being rendered anyway; '
                . 'set branding.notice to auto or show the badge.';
        }

        if ($provider->isScoreBased() && $config->float('verification.score.allow', 0.5) <= 0.0) {
            $problems[] = 'A score threshold of zero accepts every score, which disables the only check '
                . 'a score-based provider offers.';
        }

        return $problems;
    }

    /**
     * One line describing what the page owes the provider, and whether it is paying it.
     *
     * Read from the same resolution the views use rather than re-derived from config, so this
     * cannot report an arrangement the rendered page does not have.
     */
    private function attribution(ResolveAttribution $resolveAttribution, Provider $provider): string
    {
        $attribution = $resolveAttribution($provider);

        if ($attribution->forced) {
            return 'notice forced on (badge hidden, notice switched off)';
        }

        if ($attribution->isEmpty()) {
            return $provider->requiresAttribution() ? 'badge visible, no notice needed' : 'none required';
        }

        return ($attribution->hideBadge ? 'badge hidden' : 'badge visible')
            . ', ' . ($attribution->showNotice ? 'notice rendered' : 'no notice');
    }

    private function redact(string $value): string
    {
        if ($value === '') {
            return '(none)';
        }

        // The site key is public by design, but printing it in full invites pasting terminal
        // output into an issue, and the same output carries the environment and source.
        return mb_substr($value, 0, 6) . str_repeat('*', max(0, mb_strlen($value) - 6));
    }
}
