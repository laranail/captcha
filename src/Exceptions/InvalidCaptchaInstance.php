<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Captcha\Exceptions;

use InvalidArgumentException;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Support\ResponseField;

/**
 * A widget was given an instance `name` that cannot be used.
 *
 * Raised at render time rather than degraded, because both cases produce a form that looks
 * correct and is not protected. An instance name that is silently dropped means two widgets on
 * one page both write the canonical field, the second value wins, and only one of them is ever
 * verified — the exact collision per-instance naming exists to prevent.
 *
 * Thrown rather than returned because the caller is a Blade template: there is nowhere for a
 * result object to go, and a view that renders an unprotected field is worse than a view that
 * fails.
 */
final class InvalidCaptchaInstance extends InvalidArgumentException
{
    public static function malformed(string $instance): self
    {
        return new self(sprintf(
            'Captcha instance name [%s] is not usable. Use lowercase letters, digits and '
            . 'underscores, starting with a letter — it becomes part of the form field name '
            . '[%s_<name>].',
            $instance,
            ResponseField::CANONICAL,
        ));
    }

    public static function reserved(string $instance): self
    {
        return new self(sprintf(
            'Captcha instance name [%s] is reserved, because [%s_%s] is already the field name a '
            . 'server-rendered challenge posts. Choose another name.',
            $instance,
            ResponseField::CANONICAL,
            $instance,
        ));
    }

    /**
     * A named instance on a provider that renders its challenge server-side.
     *
     * The self-hosted providers post two ordinary inputs, `captcha_challenge` and
     * `captcha_answer`, which are recombined into one token. Giving those a per-instance suffix
     * as well would make `captcha_a_answer` ambiguous — instance `a` answering, or instance
     * `a_answer` holding a token — so the combination is refused instead of guessed at.
     */
    public static function selfHostedProvider(string $instance, Provider $provider): self
    {
        return new self(sprintf(
            'Captcha instance name [%s] cannot be used with the [%s] provider, which renders its '
            . 'challenge server-side and posts fixed [%s] and [%s] fields. Per-instance naming is '
            . 'supported on the token-based providers; use one widget per page for [%s], or omit '
            . 'the name.',
            $instance,
            $provider->value,
            ResponseField::CHALLENGE,
            ResponseField::ANSWER,
            $provider->value,
        ));
    }
}
