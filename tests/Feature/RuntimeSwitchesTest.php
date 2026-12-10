<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Validator;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Support\CaptchaState;
use Simtabi\Laranail\Captcha\Services\CaptchaService;
use Simtabi\Laranail\Captcha\Contracts\CredentialStore;
use Simtabi\Laranail\Captcha\Rules\Captcha as CaptchaRule;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\Captcha\Contracts\ProvidesCaptchaState;

/**
 * The two runtime switches: whether captcha is on, and what happens when it is not configured.
 *
 * Both exist because the alternative is a deploy. Turning captcha off is a decision taken under
 * pressure — a provider outage, or a widget refusing real sign-ins — and an application that can
 * only answer that by shipping code answers it slowly.
 *
 * The direction of each failure is what these tests are really pinning. A switch that fails OFF
 * silently removes bot protection and reports success, so every unresolvable case here must come
 * out enabled: a store that throws, a model with no opinion, no model at all. And the
 * unconfigured policy defaults to refusing, because an unconfigured captcha that rejects
 * everything is noticed within minutes while one that accepts everything is noticed when the
 * spam arrives.
 */
/** A host settings model that answers the switch. */
final class FakeCaptchaStateSettings implements ProvidesCaptchaState
{
    public static ?bool $answer = null;

    public static bool $throws = false;

    public function captchaEnabled(string $environment): ?bool
    {
        if (self::$throws) {
            throw new RuntimeException('the settings table is not there');
        }

        return self::$answer;
    }
}

beforeEach(function (): void {
    FakeCaptchaStateSettings::$answer = null;
    FakeCaptchaStateSettings::$throws = false;

    config()->set('laranail.captcha.provider', Provider::ReCaptchaV3->value);
    config()->set('laranail.captcha.environments.default', [
        Provider::ReCaptchaV3->value => [
            'site_key' => 'site-key',
            'secret'   => TestCredentials::secret('captcha'),
        ],
    ]);

    // No fake here on purpose. `Http::fake(['*' => ...])` APPENDS a stub and the FIRST match
    // wins, so a default set here could not be overridden by a test that needs a rejection — it
    // would silently keep answering success. Each test installs exactly one fake.
    Http::preventStrayRequests();
});

/** A siteverify body that succeeds. */
function v3Accepts(): void
{
    Http::fake(['*' => Http::response([
        'success'      => true, 'score' => 0.9, 'action' => 'submit',
        'challenge_ts' => now()->toIso8601String(), 'hostname' => 'localhost',
    ])]);
}

/** A siteverify body the provider rejected. */
function v3Rejects(): void
{
    Http::fake(['*' => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);
}

/** Config is read when the service is built, so a changed setting needs the instances dropped. */
function rebuildCaptcha(): void
{
    app()->forgetScopedInstances();
    app()->forgetInstance(CaptchaService::class);
    app()->forgetInstance(CredentialStore::class);
    app()->forgetInstance(CaptchaState::class);
}

// ---------------------------------------------------------------------------
// C3 — the enable switch
// ---------------------------------------------------------------------------

it('is on when nothing says otherwise', function (): void {
    expect(app(CaptchaService::class)->isEnabled())->toBeTrue();
});

it('passes the rule and asks no provider when switched off in config', function (): void {
    v3Accepts();
    config()->set('laranail.captcha.enabled', false);
    rebuildCaptcha();

    $validator = Validator::make([], ['captcha' => [new CaptchaRule]]);

    expect($validator->fails())->toBeFalse();

    // The assertion that makes this mean something: off is not "fail quietly", it is "do not ask".
    Http::assertNothingSent();
});

it('still refuses a bad response while switched on', function (): void {
    // Control. Without this, the test above passes just as well against a rule that always passes.
    v3Rejects();

    $validator = Validator::make(['captcha' => 'a-token'], ['captcha' => [new CaptchaRule]]);

    expect($validator->fails())->toBeTrue();
});

it('renders no widget markup at all when switched off', function (): void {
    config()->set('laranail.captcha.enabled', false);
    rebuildCaptcha();

    expect(trim(Blade::render('<form><x-captcha /></form>')))->toBe('<form></form>');
});

it('lets a stored flag switch captcha off without a config change', function (): void {
    config()->set('laranail.captcha.credentials.database.model', FakeCaptchaStateSettings::class);
    FakeCaptchaStateSettings::$answer = false;
    rebuildCaptcha();

    expect(app(CaptchaService::class)->isEnabled())->toBeFalse();
});

it('leaves captcha on when the stored flag has no opinion', function (): void {
    config()->set('laranail.captcha.credentials.database.model', FakeCaptchaStateSettings::class);
    FakeCaptchaStateSettings::$answer = null;
    rebuildCaptcha();

    expect(app(CaptchaService::class)->isEnabled())->toBeTrue();
});

it('leaves captcha on when the settings store throws', function (): void {
    // The one that matters most. A settings table that is missing or a database that is down must
    // not be able to disable bot protection — the failure has to resolve to the config default.
    config()->set('laranail.captcha.credentials.database.model', FakeCaptchaStateSettings::class);
    FakeCaptchaStateSettings::$throws = true;
    rebuildCaptcha();

    expect(app(CaptchaService::class)->isEnabled())->toBeTrue();
});

it('lets a stored flag switch captcha on against a config default of off', function (): void {
    config()->set('laranail.captcha.enabled', false);
    config()->set('laranail.captcha.credentials.database.model', FakeCaptchaStateSettings::class);
    FakeCaptchaStateSettings::$answer = true;
    rebuildCaptcha();

    expect(app(CaptchaService::class)->isEnabled())->toBeTrue();
});

it('keeps verify() a real verification even when switched off', function (): void {
    // `verify()` is the low-level call. A method of that name returning success because of a
    // setting would be a trap for anything calling it directly, so the switch stays out of it.
    config()->set('laranail.captcha.enabled', false);
    rebuildCaptcha();

    expect(app(CaptchaService::class)->verify(null)->passes())->toBeFalse();
});

// ---------------------------------------------------------------------------
// C4 — the unconfigured policy
// ---------------------------------------------------------------------------

/** A credentialled provider with every credential removed. */
function unconfigure(): void
{
    config()->set('laranail.captcha.environments.default', []);
    config()->set('laranail.captcha.credentials.test_keys.enabled', false);
    rebuildCaptcha();
}

it('ships the unconfigured policy switched off', function (): void {
    // Read from the shipped file rather than through `config()`. A published copy of this config
    // in the test skeleton shadows the package's own `verification` block — Laravel merges a
    // package config with `array_merge(file, existing)`, which is shallow, so an existing
    // sub-array wins whole. Asserting through `config()` here would assert whatever copy happens
    // to be lying around instead of what the package ships.
    $shipped = require __DIR__ . '/../../config/captcha.php';

    expect($shipped['verification'])->toHaveKey('skip_when_unconfigured')
        ->and($shipped['verification']['skip_when_unconfigured'])->toBeFalse();
});

it('refuses a submission when captcha is not configured, by default', function (): void {
    unconfigure();

    // The default comes from the policy's own fallback, so this holds whatever config is loaded.
    expect(app(CaptchaService::class)->policy()->skipWhenUnconfigured)->toBeFalse()
        ->and(app(CaptchaService::class)->isConfigured())->toBeFalse()
        ->and(Validator::make(['captcha' => 'a-token'], ['captcha' => [new CaptchaRule]])->fails())
        ->toBeTrue();
});

it('lets a submission through when unconfigured and the application opted in', function (): void {
    config()->set('laranail.captcha.verification.skip_when_unconfigured', true);
    unconfigure();

    expect(app(CaptchaService::class)->policy()->skipWhenUnconfigured)->toBeTrue()
        ->and(app(CaptchaService::class)->isConfigured())->toBeFalse()
        ->and(Validator::make(['captcha' => 'a-token'], ['captcha' => [new CaptchaRule]])->fails())
        ->toBeFalse();
});

it('skips only the unconfigured case, never a real verification failure', function (): void {
    // The opt-in must not become a general "let everything through". Configured provider, a
    // response the provider rejected, flag on: still fails.
    v3Rejects();
    config()->set('laranail.captcha.verification.skip_when_unconfigured', true);
    rebuildCaptcha();

    expect(Validator::make(['captcha' => 'a-token'], ['captcha' => [new CaptchaRule]])->fails())
        ->toBeTrue();
});

it('still refuses a missing response when unconfigured and opted in', function (): void {
    // Opting into "unconfigured is fine" is not opting into "an absent field is fine": the rule
    // is implicit, and a form that posts nothing has not been protected.
    config()->set('laranail.captcha.verification.skip_when_unconfigured', true);
    unconfigure();

    expect(Validator::make([], ['captcha' => [new CaptchaRule]])->fails())->toBeTrue();
});
