<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Captcha\Actions;

use Psr\Log\LoggerInterface;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Support\CaptchaConfig;
use Simtabi\Laranail\Captcha\ValueObjects\Attribution;

/**
 * Decide what the page owes the provider, and refuse to owe it nothing.
 *
 * Hiding a vendor badge is a design decision an operator is entitled to make; hiding it *and*
 * suppressing the notice is a breach of the provider's terms that nothing in a test suite or a
 * staging environment will ever surface — the page renders, the captcha verifies, and the only
 * symptom arrives as a message from the vendor. So this resolves the pair rather than reading two
 * switches, and the notice wins.
 *
 * The notice winning, rather than an exception, is deliberate. This runs while a view renders, so
 * throwing turns a configuration mistake into a blank page on the form the captcha is protecting —
 * trading a terms breach for an outage. Degrading toward compliance and reporting loudly is the
 * same shape {@see GuardProductionSafety} is handled with: the unsafe arrangement is refused, and
 * the operator reads about it in the log and in `captcha:doctor`, not the visitor.
 */
final class ResolveAttribution
{
    /** @var array<string, Attribution> */
    private array $resolved = [];

    public function __construct(
        private readonly CaptchaConfig $config,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(Provider $provider): Attribution
    {
        // Memoised per provider because a page renders one widget per form and may render several,
        // and because the override below is reported once per process rather than once per widget —
        // a form in a loop would otherwise write a log line per row.
        return $this->resolved[$provider->value] ??= $this->resolve($provider);
    }

    /**
     * Whether the current configuration overrides the attribution duty for a provider.
     *
     * Exists for `captcha:doctor`, which reports the arrangement rather than rendering it. Reading
     * the resolution is what makes the report and the page agree: a doctor that re-derived the rule
     * from config would be a second implementation, free to drift from the one that runs.
     */
    public function overridesAttribution(Provider $provider): bool
    {
        return $this($provider)->forced;
    }

    private function resolve(Provider $provider): Attribution
    {
        $noticeClass = $this->config->string('branding.class', 'laranail-captcha-branding');
        $selector = $provider->badgeSelector();

        // Asking to hide a badge this package cannot target is not an error — it is what the
        // setting means for ten of the eleven providers — so it resolves to "nothing to hide"
        // rather than to a rule matching no element.
        $hideBadge = $this->config->bool('branding.hide_badge') && $selector !== null;

        $mode = $this->config->string('branding.notice', 'auto');
        $required = $provider->requiresAttribution() && $hideBadge;

        $showNotice = match ($mode) {
            'always' => true,
            'never'  => false,
            // The badge carries the branding on its own, so the duty begins where the badge ends.
            default => $required,
        };

        if ($required && ! $showNotice) {
            $this->logger->error(sprintf(
                'laranail/captcha: laranail.captcha.branding.hide_badge is on for [%s] while '
                . 'branding.notice is [%s], which hides the vendor attribution altogether and '
                . 'breaks the provider terms that permit hiding the badge. The notice is being '
                . 'rendered anyway. Set branding.notice to auto, or show the badge.',
                $provider->value,
                $mode,
            ));

            return new Attribution(
                provider: $provider,
                showNotice: true,
                hideBadge: true,
                badgeSelector: $selector,
                noticeClass: $noticeClass,
                forced: true,
            );
        }

        if (! $showNotice && ! $hideBadge) {
            return Attribution::none($provider, $noticeClass);
        }

        return new Attribution(
            provider: $provider,
            showNotice: $showNotice,
            hideBadge: $hideBadge,
            badgeSelector: $hideBadge ? $selector : null,
            noticeClass: $noticeClass,
        );
    }
}
