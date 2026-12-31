<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Captcha\View\Components;

use Illuminate\View\Component;
use Illuminate\Contracts\View\View;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Support\Locale;
use Simtabi\Laranail\Captcha\Support\ResponseField;
use Simtabi\Laranail\Captcha\Services\CaptchaService;
use Simtabi\Laranail\Captcha\Adapters\Math\MathProblem;
use Simtabi\Laranail\Captcha\Actions\ResolveAttribution;
use Simtabi\Laranail\Captcha\Exceptions\InvalidCaptchaInstance;

/**
 * `<x-laranail-captcha::captcha />` (deprecated alias `<x-captcha />`) — the whole thing, in one tag.
 *
 * Drop it inside a form, add `'captcha' => 'laranail_captcha'` to the validation rules, and you are done —
 * whichever of the eleven providers is configured, with or without JavaScript, with or without an
 * account anywhere. Switching provider later is a config line and nothing else; this markup does
 * not change.
 *
 * `<x-laranail-captcha::js />` and `<x-laranail-captcha::container />` remain for layouts that
 * need the script in `<head>` and the widget further down. This exists because most forms do not,
 * and asking someone to place two tags correctly is the difference between a package that gets used
 * and one that gets copied from Stack Overflow.
 */
final class Captcha extends Component
{
    public function __construct(
        public ?string $theme = null,
        public ?string $size = null,
        public ?string $lang = null,
        public ?string $nonce = null,
        public ?string $label = null,
        /**
         * Names this instance, so the page can carry more than one verifiable captcha.
         *
         * Omit it and nothing changes: the widget writes the canonical `captcha` field, which is
         * what every existing form binds to. Give it `name="login"` and this widget writes
         * `captcha_login` and mints its token for the action `login`, so a second widget on the
         * same page is verified independently instead of overwriting the first.
         *
         * Bind the rule to the matching attribute — `'captcha_login' => [new Captcha]` — and the
         * action is recovered from that name, so it is written once.
         */
        public ?string $name = null,
    ) {}

    public function render(): View|string
    {
        $captcha = app(CaptchaService::class);

        // Switched off: no markup, no vendor script, no hidden field. An empty string is compiled
        // as a template, which is safe here because it is a literal and carries no value of
        // anyone's — the warning at the top of the view is about returning dynamic strings.
        if (! $captcha->isEnabled()) {
            return '';
        }

        $widget = $captcha->widget();

        if ($this->name !== null) {
            ResponseField::assertInstance($this->name);

            // Refused rather than guessed at: a self-hosted challenge posts two fixed inputs, and
            // suffixing those as well makes `captcha_a_answer` ambiguous. See the exception.
            if ($captcha->provider()->isSelfHosted()) {
                throw InvalidCaptchaInstance::selfHostedProvider($this->name, $captcha->provider());
            }
        }

        // Server-rendered providers hand the visitor a question directly, with no script and no
        // round trip. Everything else gets the vendor's widget and its script tag.
        $challenge = $captcha->provider()->isSelfHosted() ? $captcha->issueChallenge() : null;

        $attributes = $widget->attributes();

        $attribution = app(ResolveAttribution::class)($captcha->provider());

        // Turnstile mints the token and writes the field itself, so a named instance has to tell it
        // both; the runtime config only reaches the providers that are executed from script.
        if ($this->name !== null && $captcha->provider() === Provider::Turnstile) {
            $attributes['data-action'] = $this->name;
            $attributes['data-response-field-name'] = ResponseField::forInstance($this->name);
        }

        if ($this->theme !== null) {
            $attributes['data-theme'] = $this->theme;
        }

        if ($this->size !== null) {
            $attributes['data-size'] = $this->size;
        }

        return view('laranail/captcha::components.captcha', [
            'widget'           => $widget,
            'widgetAttributes' => $attributes,
            'scriptUrl'        => $widget->scriptUrl,
            // reCAPTCHA v3 and v2-invisible have nothing to click: the token only exists once
            // `grecaptcha.execute()` has run. A container alone renders an empty div and the form
            // submits with no captcha at all — which is why this is wired here rather than left
            // as an instruction in the docs.
            'executesOnSubmit' => $captcha->provider()->requiresExplicitExecution(),
            'siteKey'          => $attributes['data-sitekey'] ?? null,
            'fieldName'        => ResponseField::forInstance($this->name),
            // A named instance's action IS its name, and it wins over the configured default.
            // Rules\Captcha derives the same value from the attribute it is bound to, and
            // `ActionAgreesWithWidgetTest` pins the two together: if they ever disagree, every
            // named instance fails action verification, which is a silent lockout rather than a
            // visible bug.
            'action' => $this->name ?? $attributes['data-action'] ?? 'submit',
            // Per-instance configuration travels as data attributes and the runtime is emitted
            // once per page, rather than a copy of the script per widget. Two widgets on a page
            // would otherwise install two MutationObservers and two morph hooks, and each would
            // process the other's container.
            'runtime' => [
                'provider'     => $captcha->provider()->value,
                'reset'        => $this->resetFunction($captcha->provider()),
                'skipMorph'    => $captcha->provider()->hasLiveVendorState(),
                'selfHosted'   => $captcha->provider()->isSelfHosted(),
                'challengeUrl' => $widget->attributes()['data-challenge-url']
                    ?? $widget->attributes()['challengeurl']
                    ?? null,
            ],
            'lang'           => Locale::sanitise($this->lang),
            'nonce'          => $this->nonce,
            'problem'        => $challenge instanceof MathProblem ? $challenge : null,
            'challengeToken' => $challenge instanceof MathProblem
                ? base64_encode((string) json_encode([
                    'id'        => $challenge->id,
                    'expires'   => $challenge->expiresAt->getTimestamp(),
                    'signature' => $challenge->signature,
                ]))
                : null,
            'label' => $this->label,
            // The vendor's attribution, rendered inline so that one tag still carries the whole
            // obligation. Empty for ten of the eleven providers and for a page that leaves the
            // badge visible, so this adds no markup until hiding the badge creates the duty.
            // `<x-laranail-captcha::branding />` places the same markup elsewhere for a layout
            // that would rather carry one line in its footer.
            'attribution'     => $attribution,
            'attributionText' => (string) __('laranail-captcha::widget.attribution'),
        ]);
    }

    /**
     * The global function that resets this provider's widget.
     *
     * Configuration wins over the built-in, because two providers cannot be expressed as a global
     * at all. Friendly Captcha's reset lives on a `WidgetHandle` returned by `sdk.createWidget()`,
     * and Arkose's on the enforcement instance handed to the application's own `setupEnforcement`
     * callback — in both cases the handle exists only inside code this package does not write.
     *
     * So the application exposes its own function and names it here. That is a seam rather than a
     * guess: inventing `frcaptcha.reset` would resolve to nothing and produce a callback that
     * silently does not reset, which is worse than no reset at all because it looks handled.
     */
    private function resetFunction(Provider $provider): ?string
    {
        $configured = config('laranail.captcha.providers.' . $provider->optionsKey() . '.reset_function');

        return is_string($configured) && $configured !== '' ? $configured : $provider->resetFunction();
    }
}
