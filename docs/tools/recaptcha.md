# reCAPTCHA

Four providers share one page because they share one endpoint and differ only in how the token is
minted and what comes back.

| Key | Widget | Returns |
|---|---|---|
| `recaptcha-v2` | checkbox | pass/fail |
| `recaptcha-v2-invisible` | none — executed on submit | pass/fail |
| `recaptcha-v3` | none — executed on submit | score |
| `recaptcha-enterprise` | none — executed on submit | score, richer signals |

v2, v2-invisible and v3 verify at `https://www.google.com/recaptcha/api/siteverify`. Enterprise
uses the Assessment API instead: `POST recaptchaenterprise.googleapis.com/v1/projects/{id}/assessments`,
reading `tokenProperties.valid` and `riskAnalysis.score`.

## v3 and v2-invisible have nothing to click

Their token only exists once `grecaptcha.execute()` has run. `<x-laranail-captcha::captcha />` wires that: it
intercepts the enclosing form's submit once, mints the token and replays the submit. Place
`<x-laranail-captcha::container />` by hand instead and the form submits with no token at all — a failure
that looks like the captcha simply not working, with nothing in any log.

## The score is enforced, not reported

`success: true` is returned for a visitor scored 0.1. Discarding the score — which the package this
replaced did — reduces v3 to checking that a token is well-formed. See
[Configuration](../configuration.md) for the bands, and
[Ask for a second factor](../recipes/step-up-on-a-middling-score.md) for the middle one.

## Credentials

`site_key` and `secret` for v2 and v3. Enterprise takes an API key as the `secret` plus a
`project_id`; both are checked before a request, because a missing project id yields a URL with an
empty path segment and a 404 that reads like an outage.

An action name (`providers.recaptcha.action`) is required by v3 and Enterprise. The provider's echo
is compared only when the rule or context names an action, e.g. `Captcha::for('login')`; a token
that then carries no action is rejected.

## Hiding the badge moves the branding onto your page

reCAPTCHA's floating badge is attribution, and Google's terms treat it as the thing being paid:
*"You are allowed to hide the badge as long as you include the reCAPTCHA branding visibly in the
user flow"* — with the text `This site is protected by reCAPTCHA.` and the selector
`.grecaptcha-badge`
([FAQ](https://developers.google.com/recaptcha/docs/faq), read 2026-12-14).

That makes two settings one decision, so the package resolves them together:

```php
'branding' => [
    'notice'     => 'auto',   // auto | always | never
    'hide_badge' => false,
    'class'      => 'laranail-captcha-branding',
],
```

`auto` shows the notice exactly when hiding the badge creates the obligation. Leave the badge
alone and nothing is rendered — the badge carries the branding itself, and a page showing both says
the same sentence twice. Set `hide_badge` and the notice and the CSS rule arrive together; there is
no second setting to remember and no way to end up with the rule and not the notice.

`never` is honoured everywhere except the one arrangement that would breach those terms. With the
badge hidden, the notice renders anyway, the override is logged at error level once per process,
and `captcha:doctor` reports it and exits non-zero. It does not throw: this runs while a view
renders, so an exception would trade a terms breach for a blank page on the form the captcha is
protecting.

`hide_badge` does nothing for a provider whose badge this package cannot target — which is every
provider but these four. A rule matching no element would be worse than no rule, because the
operator would believe the badge was hidden and the notice therefore required.

### The wording is a translation line, not a constant

Publish the translations to change it:

```bash
php artisan vendor:publish --tag=laranail::captcha-translations
```

The requirement has moved before. The same FAQ answer once asked for a longer sentence naming
Google's Privacy Policy and Terms of Service; as read on 2026-12-14 it names neither. A package
that hard-codes the current wording ships last year's compliance to everyone who upgrades, which is
why `laranail-captcha::widget.attribution` is the only place the sentence exists. If your vendor
requires a notice whichever way the badge is set, use `notice => 'always'` — this package has
measured Google's rule and will not guess at the others.

## The test keys verify anything

Google's published test keys return `success: true` for any string — the `live` suite demonstrates
it with the literal `not-a-real-token`. That is why they are refused in production.

---

[← Docs index](../../README.md#documentation)
