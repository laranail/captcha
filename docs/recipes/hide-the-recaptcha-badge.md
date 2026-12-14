# Hide the reCAPTCHA badge

The floating badge is attribution, and Google permits hiding it only if the page carries the
branding somewhere in the user flow. Two lines, and the package keeps the pair honest.

## Site-wide, in a layout

```php
// config/captcha.php
'branding' => [
    'notice'     => 'auto',
    'hide_badge' => true,
],
```

That is the whole change. Every `<x-laranail-captcha::captcha />` now emits the hide rule once per
page and the notice beside each field.

If you would rather carry one line in a footer than one per form, place the tag yourself:

```blade
<footer>
    <x-laranail-captcha::branding />
</footer>
```

It is safe to leave there permanently. It renders nothing when the captcha is switched off, nothing
when the provider has no badge, and nothing when the badge is visible — so switching from reCAPTCHA
to Turnstile needs no edit in the layout.

## Changing the wording

```bash
php artisan vendor:publish --tag=laranail::captcha-translations
```

Then edit `lang/vendor/laranail-captcha/en/widget.php`:

```php
'attribution' => 'This site is protected by reCAPTCHA.',
```

One string for the whole application. For a single page that genuinely differs, pass it:

```blade
<x-laranail-captcha::branding text="{{ __('legal.recaptcha_notice') }}" />
```

Whether a given wording satisfies the provider is between you and the provider. The shipped default
is the sentence Google's [FAQ](https://developers.google.com/recaptcha/docs/faq) asks for, read
2026-12-14.

## Styling it

The notice is a bare `<p>` carrying one class and no styles:

```css
.laranail-captcha-branding { font-size: .8rem; color: #64748b; }
```

Rename the class with `branding.class` if your design system wants its own.

## What you cannot do

```php
'branding' => [
    'notice'     => 'never',
    'hide_badge' => true,   // ← the notice renders anyway
],
```

This asks the package to hide the attribution altogether, which is the one thing the terms
permitting the hide do not allow. It renders the notice regardless, logs the override at error
level once per process, and `captcha:doctor` reports it and exits non-zero:

```
Attribution  notice forced on (badge hidden, notice switched off)
```

It does not throw. This resolves while a view renders, so an exception would take out the form the
captcha is protecting — trading a terms breach for an outage. If you want no notice, show the badge.

## Hiding a different provider's badge

`hide_badge` is inert for every provider but the four reCAPTCHA ones, because no other vendor
documents a selector for its badge. The package will not invent one: a rule matching no element
leaves you believing the badge is hidden, and therefore that the notice is required, when neither is
true. Write the rule in your own stylesheet and set `notice => 'always'` if that vendor's terms ask
for a notice.

---

[← Docs index](../../README.md#documentation)
