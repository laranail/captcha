<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Captcha\View\Components;

use Illuminate\View\Component;
use Illuminate\Contracts\View\View;
use Simtabi\Laranail\Captcha\Services\CaptchaService;
use Simtabi\Laranail\Captcha\Actions\ResolveAttribution;

/**
 * `<x-laranail-captcha::branding />` — the provider's attribution notice, placed by hand.
 *
 * `<x-laranail-captcha::captcha />` already renders this inline, which is right for a form and
 * wrong for a site that hides the badge globally and carries one line in its footer. Google's
 * requirement is that the branding is "visibly in the user flow", not that it sits beside the
 * field, so where it goes is the page's decision and this tag is how the page makes it.
 *
 * Renders nothing at all when the captcha is switched off, when the provider has no badge, or when
 * the badge is left visible — the badge carries the branding by itself, and a page that shows both
 * is saying the same thing twice. That means it is safe to leave in a layout permanently: it
 * appears exactly when the configuration creates the obligation, and switching provider needs no
 * edit here.
 */
final class Branding extends Component
{
    public function __construct(
        public ?string $nonce = null,
        /**
         * Replacement wording, for a page that must say it differently.
         *
         * The default comes from this package's own translations, so the ordinary way to change
         * the wording is to publish them — which keeps one string for the whole application
         * instead of one per template. This exists for the page that genuinely differs, and the
         * provider's own terms decide whether a given wording satisfies them.
         */
        public ?string $text = null,
    ) {}

    public function render(): View|string
    {
        $captcha = app(CaptchaService::class);

        // Nothing is being protected, so nothing is owed. Returning a literal empty string is the
        // same shape the captcha component uses when disabled.
        if (! $captcha->isEnabled()) {
            return '';
        }

        $attribution = app(ResolveAttribution::class)($captcha->provider());

        if ($attribution->isEmpty()) {
            return '';
        }

        return view('laranail/captcha::components.branding', [
            'attribution' => $attribution,
            // Not `text`: a component's public properties are merged over its view data, so a view
            // variable sharing a property's name is silently replaced by the property — which for
            // an unset `text` attribute means an empty notice element on every page that hides the
            // badge. Caught by `it places the same notice on its own through the branding tag`.
            'noticeText' => $this->text ?? (string) __('laranail-captcha::widget.attribution'),
            'nonce'      => $this->nonce,
        ]);
    }
}
