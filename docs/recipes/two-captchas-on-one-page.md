# Put two captchas on one page

A sign-in form and a newsletter box on the same page each need their own captcha. Give each widget
a `name`, and bind the rule to the matching field.

```blade
<form method="post" action="/login">
    <x-laranail-captcha::captcha name="login" />
</form>

<form method="post" action="/newsletter">
    <x-laranail-captcha::captcha name="newsletter" />
</form>
```

```php
// LoginRequest
public function rules(): array
{
    return ['captcha_login' => ['laranail_captcha']];
}

// NewsletterRequest
public function rules(): array
{
    return ['captcha_newsletter' => ['laranail_captcha']];
}
```

That is the whole change. The name does three things at once:

- the widget writes `captcha_login` instead of the canonical `captcha`;
- it mints its token for the action `login`;
- the rule bound to `captcha_login` expects that same action, and reads only that field.

So a token minted for the newsletter box cannot satisfy the login form's rule, which is the part
that matters — two widgets both writing `captcha` leave the second value overwriting the first, and
only one form is ever really verified.

## You write the name once

The action is derived from the field name, so there is nothing to keep in step. Pass an action
explicitly only when it has to differ from the instance name:

```php
use Simtabi\Laranail\Captcha\Rules\Captcha;

return ['captcha_login' => [Captcha::for('sign-in')]];
```

An explicit action wins over the instance name. If you do that, set `data-action="sign-in"` on the
widget too, or the token is minted for one action and checked against another.

## Leaving the name off changes nothing

Without a `name`, a widget writes `captcha` and the rule binds to `captcha`, exactly as before.
Per-instance naming is opt-in: one fixed field name is what lets a form bind once and keep working
when you change provider, so it stays the default.

## Names, and the one combination that is refused

A name is lowercase letters, digits and underscores, starting with a letter — it becomes part of an
HTML field name. `challenge` and `answer` are reserved, because `captcha_challenge` and
`captcha_answer` are already the fields a server-rendered challenge posts.

The self-hosted providers (`math`, and `altcha` in its self-hosted mode) render their challenge
server-side and post those two fixed fields. Naming an instance there is **refused** with
`InvalidCaptchaInstance` rather than guessed at, because `captcha_a_answer` would be ambiguous —
instance `a` answering, or instance `a_answer` holding a token. Use one widget per page for those
providers, or switch the page to a token-based provider.

Named instances work with Turnstile, reCAPTCHA v3 and reCAPTCHA v2 invisible. The reCAPTCHA v2
checkbox, hCaptcha, Friendly Captcha and Arkose widgets write their own field, which a named rule
does not read, so it reports the response as missing.

---

[← Docs index](../../README.md#documentation)
