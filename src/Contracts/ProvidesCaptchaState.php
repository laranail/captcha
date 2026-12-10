<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Captcha\Contracts;

/**
 * Implemented by the host application's own settings model, to turn captcha on and off at runtime.
 *
 * A separate contract from {@see ProvidesCaptchaSettings} rather than a second method on it, so
 * adding this capability cannot break an application that already implements that one. The same
 * model usually implements both — it is pointed at by the same
 * `laranail.captcha.credentials.database.model` key — and implementing this one is optional.
 *
 * The switch exists because turning captcha off is an operational decision taken under pressure:
 * a provider outage, or a widget blocking real sign-ins. Without a stored flag the only way to
 * make it stop is a deploy, which is the worst possible moment to need one.
 */
interface ProvidesCaptchaState
{
    /**
     * Whether captcha is on, or null to leave the decision to config.
     *
     * Null and false mean different things, and the difference is the whole point. Null is "this
     * store has no opinion", which falls through to `laranail.captcha.enabled`; false is an
     * operator having switched it off. A store that cannot answer — no row yet, a table that does
     * not exist, a database that is down — returns null, so an outage in the settings store can
     * never be the thing that disables protection.
     *
     * @param string $environment the resolved deployment environment
     */
    public function captchaEnabled(string $environment): ?bool;
}
