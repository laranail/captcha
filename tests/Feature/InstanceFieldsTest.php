<?php

declare(strict_types=1);

use Illuminate\View\ViewException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Validator;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Enums\ErrorCode;
use Simtabi\Laranail\Captcha\Support\ResponseField;
use Simtabi\Laranail\Captcha\Contracts\CredentialStore;
use Simtabi\Laranail\Captcha\Rules\Captcha as CaptchaRule;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\Captcha\Exceptions\InvalidCaptchaInstance;

/**
 * Per-instance field names, so one page can carry more than one verifiable captcha.
 *
 * The package fixes one field name on purpose: it is what lets a form bind once and keep working
 * when the provider changes. The cost is that two widgets on a page both write it, the second
 * value wins, and only one of them is ever verified — which looks protected and is not. Naming an
 * instance is the opt-in escape from that, and these tests hold both halves: that a named
 * instance is independently verifiable, and that an UNNAMED one is untouched, because every
 * existing form in every consuming application is unnamed.
 *
 * The action tests are the ones that matter most. A named widget mints its token for the action
 * `name`, and the rule bound to `captcha_name` expects that same action. Those are two different
 * files deriving one value, and if they ever disagree the result is not a visible bug — it is
 * every named instance failing verification with a mismatch nobody can see from the markup.
 */
beforeEach(function (): void {
    config()->set('laranail.captcha.provider', Provider::ReCaptchaV3->value);
    config()->set('laranail.captcha.environments.default', [
        Provider::ReCaptchaV3->value => [
            'site_key' => 'site-key',
            'secret'   => TestCredentials::secret('captcha'),
        ],
    ]);
    app()->forgetInstance(CredentialStore::class);
});

/** A siteverify body that succeeds, echoing the action it was asked about. */
function v3Response(string $action, float $score = 0.9): void
{
    Http::fake(['*' => Http::response([
        'success'      => true,
        'score'        => $score,
        'action'       => $action,
        'challenge_ts' => now()->toIso8601String(),
        'hostname'     => 'localhost',
    ])]);
}

/**
 * The names of the hidden token inputs a render produced.
 *
 * Matched against the inputs rather than the whole page on purpose: the runtime script contains
 * the literal `input[name="captcha_challenge"]`, so a substring search over the render reports a
 * field that is not there and a negative assertion over it can never fail.
 *
 * @return list<string>
 */
function tokenFields(string $rendered): array
{
    preg_match_all('/<input type="hidden" name="([a-z_]+)"/', $rendered, $m);

    return $m[1];
}

it('leaves an unnamed widget writing the canonical field', function (): void {
    expect(tokenFields(Blade::render('<form><x-captcha /></form>')))->toBe(['captcha']);
});

it('writes a per-instance field for a named widget', function (): void {
    // Exactly one field, and it is the instance's. The canonical name must not also be written,
    // or the two collide again and naming bought nothing.
    expect(tokenFields(Blade::render('<form><x-captcha name="login" /></form>')))
        ->toBe(['captcha_login']);
});

it('gives two named widgets on one page two distinct fields', function (): void {
    expect(tokenFields(Blade::render('<form><x-captcha name="login" /><x-captcha name="newsletter" /></form>')))
        ->toBe(['captcha_login', 'captcha_newsletter']);
});

it('verifies a named instance from its own field', function (): void {
    v3Response('login');

    $validator = Validator::make(
        ['captcha_login' => 'a-token'],
        ['captcha_login' => [new CaptchaRule]],
    );

    expect($validator->fails())->toBeFalse();
});

it('never lets one instance token satisfy another instance rule', function (): void {
    v3Response('login');

    // `captcha_newsletter` is absent; only the other instance's field carries a token. The rule
    // must not reach across to it, which is the whole point of naming them.
    $validator = Validator::make(
        ['captcha_login' => 'a-token'],
        ['captcha_newsletter' => [new CaptchaRule]],
    );

    expect($validator->fails())->toBeTrue();
});

/**
 * The widget and the rule derive one action, and these two tests pin them together.
 *
 * They are two tests rather than one on purpose. `Http::fake(['*' => ...])` APPENDS a stub and the
 * first match wins, so calling it twice in one test leaves the first response answering both
 * verifications — an earlier single-test version of this therefore observed one action twice and
 * passed with the action check removed entirely. A fresh test is a fresh fake.
 *
 * The mismatch case also asserts the SPECIFIC error, because `fails()` alone is satisfied by a
 * replayed token or a missing field just as well as by the thing being tested.
 */
it('derives the action the widget minted the token for', function (): void {
    // The widget's side: the action travels in the runtime config as the instance name.
    expect(Blade::render('<form><x-captcha name="login" /></form>'))
        ->toContain('&quot;action&quot;:&quot;login&quot;');

    // The rule's side: a response echoing that action passes.
    v3Response('login');

    $validator = Validator::make(['captcha_login' => 'token-one'], ['captcha_login' => [new CaptchaRule]]);

    expect($validator->fails())->toBeFalse();
});

it('refuses a token minted for a different instance action', function (): void {
    v3Response('newsletter');

    $validator = Validator::make(['captcha_login' => 'token-two'], ['captcha_login' => [new CaptchaRule]]);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('captcha_login'))
        ->toBe(__(ErrorCode::ActionMismatch->translationKey()));
});

it('lets an explicit action win over the instance name', function (): void {
    v3Response('custom');

    $validator = Validator::make(
        ['captcha_login' => 'token-three'],
        ['captcha_login' => [CaptchaRule::for('custom')]],
    );

    expect($validator->fails())->toBeFalse();
});

it('refuses a malformed instance name', function (string $name): void {
    ResponseField::assertInstance($name);
})->with(['Login', 'log-in', '1login', 'log in', ''])
    ->throws(InvalidCaptchaInstance::class);

it('refuses an instance name that collides with the fixed challenge fields', function (string $name): void {
    ResponseField::assertInstance($name);
})->with(['challenge', 'answer'])
    ->throws(InvalidCaptchaInstance::class);

it('accepts the names it should', function (string $name): void {
    ResponseField::assertInstance($name);

    expect(ResponseField::isInstance($name))->toBeTrue();
})->with(['login', 'newsletter', 'step_two', 'a1']);

/**
 * Rendering fails rather than quietly dropping the name.
 *
 * Blade wraps anything thrown inside `render()` in a `ViewException`, so that is what a consumer
 * actually sees; ours is the previous. Asserted through the wrapper rather than around it,
 * because a test that only knows the inner type would pass even if the component stopped
 * throwing and something else in the view failed instead.
 */
it('fails the render for an unusable instance name', function (): void {
    expect(fn () => Blade::render('<form><x-captcha name="Login" /></form>'))
        ->toThrow(ViewException::class);

    try {
        Blade::render('<form><x-captcha name="Login" /></form>');
    } catch (ViewException $e) {
        expect($e->getPrevious())->toBeInstanceOf(InvalidCaptchaInstance::class);
    }
});

it('refuses a named instance on a provider that renders its challenge server-side', function (): void {
    config()->set('laranail.captcha.provider', Provider::Math->value);
    app()->forgetInstance(CredentialStore::class);

    try {
        Blade::render('<form><x-captcha name="login" /></form>');
        $this->fail('A named instance on a self-hosted provider must not render.');
    } catch (ViewException $e) {
        expect($e->getPrevious())->toBeInstanceOf(InvalidCaptchaInstance::class)
            ->and($e->getMessage())->toContain('server-side');
    }
});

it('maps field names to instances and back', function (): void {
    expect(ResponseField::forInstance(null))->toBe('captcha')
        ->and(ResponseField::forInstance('login'))->toBe('captcha_login')
        ->and(ResponseField::instanceFromField('captcha'))->toBeNull()
        ->and(ResponseField::instanceFromField('captcha_login'))->toBe('login')
        // The fixed challenge fields are not instances, or `captcha_answer` would read as the
        // instance `answer` and steal a server-rendered challenge's input.
        ->and(ResponseField::instanceFromField('captcha_challenge'))->toBeNull()
        ->and(ResponseField::instanceFromField('captcha_answer'))->toBeNull()
        // Control: a name that is not an instance field at all.
        ->and(ResponseField::instanceFromField('email'))->toBeNull();
});

it('asks only an instance own field when one is named', function (): void {
    expect(ResponseField::candidates(Provider::ReCaptchaV3, 'login'))->toBe(['captcha_login'])
        // Control: unnamed still accepts the vendor's own field, for an unmigrated form.
        ->and(ResponseField::candidates(Provider::ReCaptchaV3))
        ->toContain('captcha', Provider::ReCaptchaV3->vendorResponseField());
});
