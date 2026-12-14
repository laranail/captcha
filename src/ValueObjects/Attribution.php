<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Captcha\ValueObjects;

use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Actions\ResolveAttribution;

/**
 * What a page owes the provider whose widget it renders, resolved for one provider.
 *
 * The vendors that charge nothing charge attribution instead, and the obligation is conditional:
 * reCAPTCHA's badge carries the branding by itself, so hiding the badge is what moves the duty onto
 * the page. Two independent switches — "hide the badge" and "show a notice" — can be set to satisfy
 * neither, which is the combination an operator reaches for when the badge is in the way of a
 * design. So they are resolved together, here, and never read apart.
 *
 * Built only by {@see ResolveAttribution}. Nothing in this object decides anything; it is the
 * answer, so a view can be handed one value instead of three config lookups and a rule.
 */
final readonly class Attribution
{
    public function __construct(
        public Provider $provider,
        /** Whether the page must render the notice itself. */
        public bool $showNotice,
        /** Whether to emit the rule that hides the vendor badge. */
        public bool $hideBadge,
        /** The selector that rule targets; null whenever {@see $hideBadge} is false. */
        public ?string $badgeSelector,
        public string $noticeClass,
        /**
         * Whether the notice is being shown over an explicit instruction not to.
         *
         * `branding.notice => 'never'` together with a hidden badge asks this package to break the
         * provider's terms on the operator's behalf. It renders the notice anyway and records this,
         * so the override is reported by `captcha:doctor` and in the log rather than being either
         * obeyed silently or thrown in a visitor's face.
         */
        public bool $forced = false,
    ) {}

    /** Nothing to render and nothing to hide: the common case for most providers. */
    public static function none(Provider $provider, string $noticeClass = ''): self
    {
        return new self(
            provider: $provider,
            showNotice: false,
            hideBadge: false,
            badgeSelector: null,
            noticeClass: $noticeClass,
        );
    }

    /** Whether this resolution asks the view to emit anything at all. */
    public function isEmpty(): bool
    {
        return ! $this->showNotice && ! $this->hideBadge;
    }

    /**
     * The CSS that hides the badge, or null when nothing should be hidden.
     *
     * Built here rather than in the view so that the view has no branch and no string building:
     * the selector is this package's own constant, and the only value interpolated into a
     * `<style>` element should come from a place that can be read in one sitting.
     */
    public function badgeCss(): ?string
    {
        if (! $this->hideBadge || $this->badgeSelector === null) {
            return null;
        }

        return $this->badgeSelector . ' { visibility: hidden; }';
    }
}
