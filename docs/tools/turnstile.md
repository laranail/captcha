# Turnstile

Cloudflare's captcha. Free at any volume, invisible for most visitors, and the best default when a
third-party dependency is acceptable.

| | |
|---|---|
| Key | `turnstile` |
| Verify endpoint | `https://challenges.cloudflare.com/turnstile/v0/siteverify` |
| Script | `https://challenges.cloudflare.com/turnstile/v0/api.js` |
| Credentials | `site_key`, `secret` |
| Token lifetime | 300 seconds |

## Widget attributes

`data-theme`, `data-size`, `data-action`, and `data-language` — the last of which the package this
replaced documented and never emitted, so the locale setting did nothing for its default provider.

When a rule or a verification names an action, the token must carry it: give the widget the same
`data-action` (`<x-laranail-captcha::captcha data-action="login" />`, or
`providers.turnstile.action`). An empty action is rejected unless
`verification.require_turnstile_action` is `false`. Cloudflare's test keys may answer with no action,
so set it `false` locally if a rule that names one fails with them.

Every one is passed through verbatim from config, with no allowlist, so a value Cloudflare adds
works here the day they ship it without a release from us.

| Setting | Values | |
|---|---|---|
| `size` | `normal` · `compact` · `flexible` | `flexible` fills the parent container's width |
| `theme` | `auto` · `light` · `dark` | |

**For a full-width widget set `size` to `flexible`** — via `CAPTCHA_SIZE=flexible`, the
`captcha.widget.size` config key, or per-widget with `<x-laranail-captcha::container size="flexible" />`.
Turnstile sizes itself to the container, so the container also needs a width; it is not a fixed
`100%` on the widget itself.

## The one retry in the package

Turnstile is the only adapter that retries a failed verification, because it is the only one where
a retry is safe: an `idempotency_key` tells Cloudflare a repeat is the same attempt rather than a
second redemption. The key is random for each verification, so only the retry of that verification
shares it. Verifying the same token again is a new attempt, which Cloudflare refuses with
`timeout-or-duplicate`.

Every other adapter sends a token that is single-use with no way to say "this is the same attempt",
where a retry converts a recovered network blip into a rejected visitor.

## Error codes

`timeout-or-duplicate` maps to `ExpiredOrDuplicate`; `invalid-input-secret` and
`missing-input-secret` to `InvalidSecret`. The mapping is checked against the live API by the
`live` test group, using Cloudflare's always-fail and already-spent test secrets.

---

[← Docs index](../../README.md#documentation)
