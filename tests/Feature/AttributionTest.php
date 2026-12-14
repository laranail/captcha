<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Blade;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Commands\DoctorCommand;
use Simtabi\Laranail\Captcha\Services\CaptchaService;
use Simtabi\Laranail\Captcha\Contracts\CredentialStore;
use Simtabi\Laranail\Captcha\Actions\ResolveAttribution;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;

/**
 * The exact text Google's FAQ asks for, read 2026-12-14. Pinned here rather than written into the
 * assertions so that a change to the shipped wording is one failure naming this constant, not
 * eleven failures naming a string.
 */
const FAQ_NOTICE = 'This site is protected by reCAPTCHA.';

/** The selector the same page names. */
const FAQ_SELECTOR = '.grecaptcha-badge';

function useAttributionProvider(string $provider, array $branding = []): void
{
    config()->set('laranail.captcha.provider', $provider);
    config()->set("laranail.captcha.environments.default.{$provider}", [
        'site_key' => 'site-key-abc',
        'secret'   => TestCredentials::secret('captcha'),
    ]);

    foreach ($branding as $key => $value) {
        config()->set("laranail.captcha.branding.{$key}", $value);
    }

    app()->forgetInstance(CaptchaService::class);
    app()->forgetInstance(CredentialStore::class);
    // Memoises per provider, so a config change made after a render would otherwise be invisible.
    app()->forgetInstance(ResolveAttribution::class);
}

it('renders no attribution while the badge is left visible', function (): void {
    useAttributionProvider('recaptcha-v3');

    $rendered = Blade::render('<form><x-captcha /></form>');

    // The badge carries the branding itself, so a page that shows it owes nothing. Rendering the
    // notice regardless would put the same sentence on screen twice on every default install.
    expect($rendered)->not->toContain(FAQ_NOTICE)
        ->not->toContain('visibility: hidden');
});

it('renders the notice and the hide rule together once the badge is hidden', function (string $provider): void {
    useAttributionProvider($provider, ['hide_badge' => true]);

    $rendered = Blade::render('<form><x-captcha /></form>');

    // Both halves, or neither is any use: the rule without the notice breaks Google's terms, and
    // the notice without the rule says something the badge already said.
    expect($rendered)->toContain(FAQ_NOTICE)
        ->toContain(FAQ_SELECTOR . ' { visibility: hidden; }');
})->with(['recaptcha-v2', 'recaptcha-v2-invisible', 'recaptcha-v3', 'recaptcha-enterprise']);

it('hides nothing for a provider whose badge it cannot target', function (string $provider): void {
    useAttributionProvider($provider, ['hide_badge' => true]);

    $rendered = Blade::render('<form><x-captcha /></form>');

    // A rule matching no element is worse than no rule: the operator believes the badge is hidden,
    // so they believe the notice is required, and the package would be agreeing with them.
    expect($rendered)->not->toContain('visibility: hidden')
        ->not->toContain(FAQ_NOTICE);
})->with(['turnstile', 'hcaptcha', 'math', 'altcha']);

it('renders the notice anyway when the badge is hidden and the notice switched off', function (): void {
    Log::spy();

    useAttributionProvider('recaptcha-v3', ['hide_badge' => true, 'notice' => 'never']);

    $rendered = Blade::render('<form><x-captcha /></form>');

    // This combination asks the package to breach the terms that permit hiding the badge at all.
    // It degrades toward compliance rather than obeying, and says so where an operator will see it.
    expect($rendered)->toContain(FAQ_NOTICE)
        ->and(app(ResolveAttribution::class)(Provider::ReCaptchaV3)->forced)->toBeTrue();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message): bool => str_contains($message, 'hide_badge'))
        ->atLeast()->once();
});

it('does not throw when the configuration is unsafe', function (): void {
    useAttributionProvider('recaptcha-v3', ['hide_badge' => true, 'notice' => 'never']);

    // Throwing here would trade a terms breach for a blank page on the form the captcha protects.
    // The rendered output is the assertion: a thrown exception fails this test by escaping it.
    expect(Blade::render('<form><x-captcha /></form>'))->toContain('name="captcha"');
});

it('shows the notice on request even with the badge visible', function (): void {
    useAttributionProvider('recaptcha-v2', ['notice' => 'always']);

    // The escape hatch for a provider whose own terms require a notice regardless. This package
    // has measured only Google's rule and will not guess at the others, so `always` is how an
    // operator states one it has read.
    expect(Blade::render('<form><x-captcha /></form>'))->toContain(FAQ_NOTICE)
        ->not->toContain('visibility: hidden');
});

it('emits one hide rule however many widgets a page carries', function (): void {
    useAttributionProvider('recaptcha-v2', ['hide_badge' => true]);

    $rendered = Blade::render('<form><x-captcha /><x-captcha /></form>');

    // A style element per widget is not wrong, it is just noise that grows with the page. The
    // notice is per widget on purpose: it sits with the field it explains.
    expect(substr_count($rendered, 'visibility: hidden'))->toBe(1)
        ->and(substr_count($rendered, FAQ_NOTICE))->toBe(2);
});

it('renders nothing at all while the captcha is switched off', function (): void {
    useAttributionProvider('recaptcha-v3', ['hide_badge' => true]);
    config()->set('laranail.captcha.enabled', false);
    app()->forgetInstance(CaptchaService::class);

    // Nothing is being protected, so nothing is owed — and a notice claiming reCAPTCHA protection
    // on an unprotected form is a false statement to the visitor as well as a pointless one.
    expect(Blade::render('<form><x-captcha /><x-laranail-captcha::branding /></form>'))
        ->not->toContain(FAQ_NOTICE)
        ->not->toContain('visibility: hidden');
});

it('places the same notice on its own through the branding tag', function (): void {
    useAttributionProvider('recaptcha-v3', ['hide_badge' => true]);

    $standalone = Blade::render('<x-laranail-captcha::branding />');

    // One obligation, one piece of markup: a layout carrying the line in its footer and a form
    // carrying it beside the field must not drift into two different sentences.
    expect($standalone)->toContain(FAQ_NOTICE)
        ->toContain(FAQ_SELECTOR . ' { visibility: hidden; }');
});

it('renders nothing through the branding tag when nothing is owed', function (): void {
    useAttributionProvider('turnstile', ['hide_badge' => true]);

    // Safe to leave in a layout permanently, which is the only way a layout-level tag is useful.
    expect(trim(Blade::render('<x-laranail-captcha::branding />')))->toBe('');
});

it('takes replacement wording from the tag', function (): void {
    useAttributionProvider('recaptcha-v3', ['hide_badge' => true]);

    $rendered = Blade::render('<x-laranail-captcha::branding text="Protected by reCAPTCHA." />');

    expect($rendered)->toContain('Protected by reCAPTCHA.')
        ->not->toContain(FAQ_NOTICE);
});

it('escapes replacement wording', function (): void {
    useAttributionProvider('recaptcha-v3', ['hide_badge' => true]);

    $rendered = Blade::render('<x-laranail-captcha::branding :text="$text" />', [
        'text' => '<script>alert(1)</script>',
    ]);

    expect($rendered)->not->toContain('<script>alert(1)</script>')
        ->toContain('&lt;script&gt;');
});

it('ships the wording the provider asks for', function (): void {
    // A documented claim, pinned. The package's own docs quote this sentence as Google's
    // requirement; if the shipped translation drifts from the quote, one of the two is wrong and
    // this is where that is cheapest to notice.
    expect((string) __('laranail-captcha::widget.attribution'))->toBe(FAQ_NOTICE);
});

it('knows which providers carry a badge it can target', function (): void {
    $withBadge = array_values(array_filter(
        Provider::cases(),
        static fn (Provider $provider): bool => $provider->badgeSelector() !== null,
    ));

    // Asserted as a set with a count, not one case at a time: a `match` arm quietly dropped during
    // a rebase leaves every individual assertion passing and the set one short.
    expect($withBadge)->toHaveCount(4)
        ->and(array_map(static fn (Provider $p): string => $p->value, $withBadge))
        ->toBe(['recaptcha-v2', 'recaptcha-v2-invisible', 'recaptcha-v3', 'recaptcha-enterprise'])
        ->and(array_unique(array_map(
            static fn (Provider $p): ?string => $p->badgeSelector(),
            $withBadge,
        )))->toBe([FAQ_SELECTOR]);
});

it('ties the attribution duty to having a badge', function (): void {
    foreach (Provider::cases() as $provider) {
        expect($provider->requiresAttribution())->toBe($provider->badgeSelector() !== null);
    }

    expect(Provider::cases())->toHaveCount(11);
});

it('reports the overridden attribution and exits non-zero', function (): void {
    useAttributionProvider('recaptcha-v3', ['hide_badge' => true, 'notice' => 'never']);
    config()->set('laranail.captcha.verification.allowed_hostnames', ['localhost']);

    $this->artisan(DoctorCommand::class)
        ->expectsOutputToContain('hide_badge')
        ->assertExitCode(1);
});

it('reports a sound attribution arrangement without complaint', function (): void {
    useAttributionProvider('recaptcha-v3', ['hide_badge' => true]);
    config()->set('laranail.captcha.verification.allowed_hostnames', ['localhost']);

    $this->artisan(DoctorCommand::class)
        ->expectsOutputToContain('badge hidden, notice rendered')
        ->assertExitCode(0);
});
