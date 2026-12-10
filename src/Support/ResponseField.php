<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Captcha\Support;

use Illuminate\Http\Request;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Exceptions\InvalidCaptchaInstance;

/**
 * Finds the captcha token on a request, whichever field the widget wrote it to.
 *
 * Every vendor names its field differently, and the package this replaces exposed that directly:
 * forms bound to `cf-turnstile-response` and validation rules keyed off it, so switching from
 * Turnstile to hCaptcha meant editing every form and every rule in the application. The provider
 * being swappable in config is worth very little if swapping it is a rewrite.
 *
 * So there is one canonical field name. The widget writes it, forms bind to it, and the vendor's
 * own name is still accepted — both because a hand-written form may use it and because an
 * application migrating from the old package should not have to change its markup on day one.
 */
final class ResponseField
{
    /** The field name this package's own widgets write, and the one forms should bind to. */
    public const string CANONICAL = 'captcha';

    /**
     * The two fields a plain HTML self-hosted challenge posts.
     *
     * The math provider needs no JavaScript at all — the question is rendered server-side and the
     * visitor types an answer — which means it arrives as two ordinary form inputs rather than one
     * token a script assembled. They are recombined here so everything downstream still sees a
     * single opaque response, and the rest of the package does not have to know which providers
     * need a browser.
     */
    public const string CHALLENGE = 'captcha_challenge';

    public const string ANSWER = 'captcha_answer';

    /**
     * Instance names that cannot be used, because `captcha_<name>` is already taken.
     *
     * Derived from the two constants above rather than written out, so adding a third fixed field
     * cannot leave this list behind.
     *
     * @var list<string>
     */
    private const array RESERVED_INSTANCES = ['challenge', 'answer'];

    /**
     * The field name a widget writes: the canonical one when unnamed, `captcha_<name>` otherwise.
     *
     * Per-instance naming is opt-in for exactly the reason the canonical name exists. One fixed
     * name is what lets a form bind once and keep working when the provider changes; two widgets
     * on one page both writing it is what makes only one of them verifiable. Naming them is the
     * escape hatch for the second case and must not disturb the first, so an unnamed widget still
     * writes `captcha` and nothing about an existing form changes.
     */
    public static function forInstance(?string $instance): string
    {
        if ($instance === null) {
            return self::CANONICAL;
        }

        self::assertInstance($instance);

        return self::CANONICAL . '_' . $instance;
    }

    /**
     * The instance a field name belongs to, or null when it is not an instance field.
     *
     * Used by the validation rule to recover the instance from the attribute it was attached to,
     * so `'captcha_login' => [new Captcha]` needs no second place to repeat the name.
     */
    public static function instanceFromField(string $field): ?string
    {
        $prefix = self::CANONICAL . '_';

        if (! str_starts_with($field, $prefix)) {
            return null;
        }

        $instance = substr($field, strlen($prefix));

        return self::isInstance($instance) ? $instance : null;
    }

    /** Whether a name may be used as an instance name. */
    public static function isInstance(string $instance): bool
    {
        return preg_match('/^[a-z][a-z0-9_]*$/', $instance) === 1
            && ! in_array($instance, self::RESERVED_INSTANCES, true);
    }

    /**
     * @throws InvalidCaptchaInstance
     */
    public static function assertInstance(string $instance): void
    {
        if (in_array($instance, self::RESERVED_INSTANCES, true)) {
            throw InvalidCaptchaInstance::reserved($instance);
        }

        if (preg_match('/^[a-z][a-z0-9_]*$/', $instance) !== 1) {
            throw InvalidCaptchaInstance::malformed($instance);
        }
    }

    /**
     * Pull the token out of a request.
     *
     * Returns null rather than an empty string when nothing usable is present, so the caller can
     * distinguish "absent" from "present but blank" — a distinction the implicit validation rule
     * depends on to report the right failure.
     */
    public static function fromRequest(Request $request, Provider $provider, ?string $instance = null): ?string
    {
        // A named instance reads only its own field. Falling back to the canonical name or the
        // vendor's would let one widget's token satisfy another widget's rule, which is the
        // collision per-instance naming exists to remove rather than relocate.
        foreach (self::candidates($provider, $instance) as $field) {
            $value = $request->input($field);

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return $instance === null ? self::assembleChallengeAnswer($request) : null;
    }

    /**
     * Every field name a token might arrive under, for the current provider.
     *
     * @return list<string>
     */
    public static function candidates(Provider $provider, ?string $instance = null): array
    {
        if ($instance !== null) {
            return [self::forInstance($instance)];
        }

        return array_values(array_unique([self::CANONICAL, $provider->vendorResponseField()]));
    }

    /**
     * Fold a server-rendered challenge and its typed answer into one token.
     *
     * Deliberately tolerant about the answer — it is whatever the visitor typed, including blank —
     * and strict about the challenge, which this application signed. A blank answer still produces
     * a token so that verification consumes the challenge: dropping it here would hand a client
     * unlimited attempts against the same question by simply submitting nothing first.
     */
    private static function assembleChallengeAnswer(Request $request): ?string
    {
        $challenge = $request->input(self::CHALLENGE);

        if (! is_string($challenge) || $challenge === '') {
            return null;
        }

        $decoded = base64_decode($challenge, true);

        if ($decoded === false) {
            return null;
        }

        $payload = json_decode($decoded, true);

        if (! is_array($payload)) {
            return null;
        }

        $answer = $request->input(self::ANSWER);

        $payload['answer'] = is_string($answer) || is_int($answer) ? (string) $answer : '';

        return base64_encode((string) json_encode($payload));
    }
}
