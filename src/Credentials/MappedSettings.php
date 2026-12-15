<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Captcha\Credentials;

use Closure;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Contracts\ProvidesCaptchaState;
use Simtabi\Laranail\Captcha\Contracts\ProvidesCaptchaSettings;

/**
 * Credentials, and the on/off switch, from settings rows whose names the package cannot derive.
 *
 * {@see ProvidesCaptchaSettings} asks for one method, and an application whose settings keys follow
 * a captcha-shaped convention can write it in a line — `where('key', "captcha.{$environment}.
 * {$provider}.{$key}")`. That is the case `docs/recipes/use-your-own-settings-model.md` covers.
 *
 * This class is for the other case, which is the more common one in an application that existed
 * before the captcha did: the rows are already there, under names nobody would choose today, and no
 * convention connects `recaptcha_site_secret` to the provider `recaptcha-v3` and the key `secret`.
 * Those names cannot be derived. They can only be mapped, and the mapping is the whole of what such
 * an application needs to write — so writing it out as a class per application is boilerplate with
 * one variable in it.
 *
 * It also answers {@see ProvidesCaptchaState}, because the application that has a stored key almost
 * always has a stored "enabled" tick beside it, written by the same admin screen. Both are read
 * through one model since both are resolved from `credentials.database.model`, and answering the
 * switch here is what lets an application stop copying that row into config at boot — a copy taken
 * once per process, into a key the package may or may not read, which is how an earlier hand-written
 * version of this wiring wrote an unprefixed key and left the package on its default provider while
 * its own test agreed with it.
 *
 * Point `laranail.captcha.credentials.database.model` at this class and bind it with the map:
 *
 * ```php
 * $this->app->singleton(MappedSettings::class, fn () => new MappedSettings(
 *     rows: [
 *         Provider::ReCaptchaV3->value => ['site_key' => 'recaptcha_site_key', 'secret' => 'recaptcha_site_secret'],
 *         Provider::ReCaptchaV2->value => ['site_key' => 'recaptcha_site_key', 'secret' => 'recaptcha_site_secret'],
 *     ],
 *     reader: fn (string $row): mixed => Option::get($row),
 *     enabledRow: 'recaptcha_enabled',
 * ));
 * ```
 *
 * The container binding is how the arguments arrive: the service provider resolves the configured
 * model with `$app->make()` on a class string, so a class that needs constructor arguments has to
 * be bound before it can be named there. Nothing else about the wiring changes.
 *
 * **Set `credentials.database.table` to the table the rows actually live in.** The store gates every
 * credential read on that table existing, so leaving it at the shipped default while reading from
 * somewhere else means the guard answers "no table", the store returns null, and the chain falls
 * through to config — a working captcha served from `.env`, with the operator's stored keys never
 * consulted and nothing logged. {@see DatabaseCredentialStore} explains why the gate is there. The
 * switch is not gated that way, so a reader that can run before its table exists should answer null
 * itself rather than throw; one that throws is caught and logged on every request until it stops.
 */
final readonly class MappedSettings implements ProvidesCaptchaSettings, ProvidesCaptchaState
{
    /**
     * The placeholder expanded in a row name before it is read.
     *
     * Applications that keep one pair of keys omit it, and their row names are constants. One that
     * keys its rows per deployment writes `recaptcha_{environment}_secret` and gets the resolved
     * environment substituted in. Both read the same way, so the single-environment case — which is
     * most of them — carries no per-environment machinery it does not use.
     */
    public const string ENVIRONMENT_PLACEHOLDER = '{environment}';

    /**
     * @param array<string, array<string, string>> $rows provider value => credential key => row name.
     *                                                   Keys are the {@see Provider} values and the credential names {@see DatabaseCredentialStore}
     *                                                   asks for: `site_key`, `secret`, `project_id`, `client`. A provider or key absent from the
     *                                                   map returns null, which lets the chain fall through to config rather than reporting the
     *                                                   provider unconfigured — so a map covering only the providers an application actually
     *                                                   offers is correct, not incomplete.
     *
     *        Two providers may name the same row, and reCAPTCHA's generations usually should: an
     *        admin screen that has only ever written one pair does not gain a second one because an
     *        operator switched generation, and a map that omits the generation they switched to
     *        reads as "no keys stored".
     * @param Closure(string): mixed $reader reads one row by name. Return null or a non-string for a
     *                                       row that was never written. It may throw: {@see DatabaseCredentialStore} catches, because
     *                                       this runs on the login path and a raising lookup there fails every login.
     * @param string|null $enabledRow the row holding the on/off tick, or null to leave the decision
     *                                to config. Takes the same `{environment}` placeholder as the credential rows.
     */
    public function __construct(
        private array $rows,
        private Closure $reader,
        private ?string $enabledRow = null,
    ) {}

    /**
     * {@inheritDoc}
     *
     * Null and the empty string are both passed through as the reader gave them, and they mean
     * different things to the chain: null falls through to config, while an empty string is an
     * operator having blanked the key. `credentials.database.row_absent_means` governs which of
     * those disables the provider. A row that was never written reads as null in every store worth
     * using, and a blanked one reads as `''`, so neither needs special handling here.
     */
    public function captchaSetting(string $provider, string $key, string $environment): ?string
    {
        $row = $this->rows[$provider][$key] ?? null;

        if ($row === null) {
            return null;
        }

        $value = ($this->reader)(str_replace(self::ENVIRONMENT_PLACEHOLDER, $environment, $row));

        return is_string($value) ? $value : null;
    }

    /**
     * {@inheritDoc}
     *
     * Only a value that is plainly a yes or a no is an answer. Anything else — a row never written,
     * a blank field, `maybe`, a number other than 0 and 1, a list — is "no opinion", so the decision
     * falls to `laranail.captcha.enabled`. That direction is deliberate: the contract says a store
     * that cannot answer must never be the thing that disables protection, and a value this class
     * cannot read is a store that cannot answer. It is also why a blank string is not read as false
     * here although it is, for credentials, an answer: a credential left blank is an operator's
     * decision about that credential, whereas a switch left blank is a form that was saved without
     * the box being touched.
     */
    public function captchaEnabled(string $environment): ?bool
    {
        if ($this->enabledRow === null) {
            return null;
        }

        return $this->asFlag(($this->reader)(str_replace(self::ENVIRONMENT_PLACEHOLDER, $environment, $this->enabledRow)));
    }

    /**
     * A stored value as a yes, a no, or null for neither.
     *
     * Spelled out rather than delegated to `FILTER_VALIDATE_BOOLEAN`, which reads an empty string as
     * false and so would turn a never-touched checkbox into an operator switching captcha off.
     */
    private function asFlag(mixed $value): ?bool
    {
        return match (true) {
            is_bool($value) => $value,
            is_int($value)  => match ($value) {
                0       => false,
                1       => true,
                default => null,
            },
            is_string($value) => match (strtolower(trim($value))) {
                '1', 'true', 'on', 'yes'  => true,
                '0', 'false', 'off', 'no' => false,
                default                   => null,
            },
            default => null,
        };
    }
}
