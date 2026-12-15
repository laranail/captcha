<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Simtabi\Laranail\Captcha\Models\CaptchaSetting;
use Simtabi\Laranail\Captcha\Enums\CredentialSource;
use Simtabi\Laranail\Captcha\Contracts\CredentialStore;
use Simtabi\Laranail\Captcha\Credentials\MappedSettings;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;

/**
 * The resolution order the package promises: database, then config, then test keys.
 *
 * The database half has to hold under conditions a credential lookup is guaranteed to meet — a
 * fresh clone before `migrate`, a CI container with no database — without throwing and without
 * writing to the log on every request.
 */
beforeEach(function (): void {
    config()->set('laranail.captcha.credentials.database.enabled', true);
    config()->set('laranail.captcha.environments.default.turnstile', [
        'site_key' => 'config-site-key',
        'secret'   => TestCredentials::secret('config'),
    ]);

    app()->forgetInstance(CredentialStore::class);
});

function setting(string $environment, string $key, string $value): void
{
    CaptchaSetting::query()->create([
        'provider'    => 'turnstile',
        'environment' => $environment,
        'key'         => $key,
        'value'       => $value,
    ]);
}

it('prefers a database row over the configured key', function (): void {
    // Written through the model so the encrypted cast round-trips exactly as it will in an
    // application. A raw builder insert would bypass the cast and prove nothing about the read.
    setting('testing', 'site_key', 'db-site-key');
    setting('testing', 'secret', TestCredentials::secret('database'));

    $credentials = app(CredentialStore::class)->get(Provider::Turnstile, 'testing');

    // The secret assertion below proves the row won only while the two secrets differ.
    expect(TestCredentials::secret('database'))->not->toBe(TestCredentials::secret('config'));

    // An operator changing a key in an admin UI has to beat the .env the application booted with,
    // or the admin UI is decorative.
    expect($credentials?->siteKey)->toBe('db-site-key')
        ->and($credentials?->secret)->toBe(TestCredentials::secret('database'))
        ->and($credentials?->source)->toBe(CredentialSource::Database);
});

it('falls through to config when the database has no row', function (): void {
    $credentials = app(CredentialStore::class)->get(Provider::Turnstile, 'testing');

    expect($credentials?->siteKey)->toBe('config-site-key')
        ->and($credentials?->source)->toBe(CredentialSource::Config);
});

it('scopes rows to the environment they were written for', function (): void {
    setting('production', 'site_key', 'prod-site-key');
    setting('production', 'secret', TestCredentials::secret('production'));

    // A production row must not answer for a staging lookup. This is the whole reason the
    // environment column is not nullable.
    expect(app(CredentialStore::class)->get(Provider::Turnstile, 'testing')?->source)
        ->toBe(CredentialSource::Config)
        ->and(app(CredentialStore::class)->get(Provider::Turnstile, 'production')?->siteKey)
        ->toBe('prod-site-key');
});

it('falls through to config when the table does not exist', function (): void {
    Schema::drop('captcha_settings');

    // The fresh-clone case: composer install, no migrate yet. A bare query here throws and takes
    // the login page with it; the db-tools guard answers "no" and the chain moves on.
    $credentials = app(CredentialStore::class)->get(Provider::Turnstile, 'testing');

    expect($credentials?->siteKey)->toBe('config-site-key')
        ->and($credentials?->source)->toBe(CredentialSource::Config);
});

it('treats an absent row as deliberate when told to', function (): void {
    config()->set('laranail.captcha.credentials.database.row_absent_means', 'disabled');
    app()->forgetInstance(CredentialStore::class);

    // An operator who deletes a row to turn a provider off should not find it still working,
    // quietly served by a secret still sitting in .env.
    $credentials = app(CredentialStore::class)->get(Provider::Turnstile, 'testing');

    expect($credentials?->isComplete())->toBeFalse()
        ->and($credentials?->source)->toBe(CredentialSource::None);
});

it('survives a value written under a different application key', function (): void {
    CaptchaSetting::query()->insert([
        ['provider' => 'turnstile', 'environment' => 'testing', 'key' => 'site_key', 'value' => 'not-valid-ciphertext'],
        ['provider' => 'turnstile', 'environment' => 'testing', 'key' => 'secret', 'value' => 'not-valid-ciphertext'],
    ]);

    // An APP_KEY rotation must not turn every login into a 500 — the fix for it is a migration
    // that cannot be run through an application which will not boot.
    $credentials = app(CredentialStore::class)->get(Provider::Turnstile, 'testing');

    expect($credentials?->source)->toBe(CredentialSource::Config);
});

it('serves the published test keys only where they are allowed', function (): void {
    config()->set('laranail.captcha.credentials.test_keys.enabled', true);
    config()->set('laranail.captcha.environments.default.turnstile', []);
    app()->forgetInstance(CredentialStore::class);

    expect(app(CredentialStore::class)->get(Provider::Turnstile, 'testing')?->source)
        ->toBe(CredentialSource::TestKeys)
        ->and(app(CredentialStore::class)->get(Provider::Turnstile, 'production'))
        ->toBeNull();
});

/**
 * The table gate, and the option that turns it off.
 *
 * A model that keeps its rows in a settings store, not in a table this package can name, still has
 * to be told a table, because the store asks whether it exists before every read. Naming one that
 * is later dropped moves every credential read to config with nothing logged. `guard_table` is the
 * way out: the model answers for itself.
 */
// The values these rows answer with are generated; only the row names are fixed, and the marker has
// to sit on the line directly above the literal.
// @credential-literal-exempt: a settings row name, not a credential
const GATE_SECRET_ROW = 'gate_pair_secret';

const GATE_SITE_KEY_ROW = 'gate_pair_site_key';

const GATE_MISSING_TABLE = 'a_table_that_was_dropped';

/**
 * @param array<string, mixed> $store
 */
function wireGateModel(array $store, ?Closure $reader = null, string $table = GATE_MISSING_TABLE): void
{
    app()->singleton(MappedSettings::class, fn (): MappedSettings => new MappedSettings(
        rows: [Provider::Turnstile->value => ['site_key' => GATE_SITE_KEY_ROW, 'secret' => GATE_SECRET_ROW]],
        reader: $reader ?? fn (string $row): mixed => $store[$row] ?? null,
    ));

    config()->set('laranail.captcha.credentials.database.model', MappedSettings::class);
    config()->set('laranail.captcha.credentials.database.table', $table);

    app()->forgetInstance(CredentialStore::class);
}

it('ignores a settings model whose named table does not exist, by default', function (): void {
    wireGateModel([GATE_SITE_KEY_ROW => 'gate-site-key', GATE_SECRET_ROW => TestCredentials::secret('gate')]);

    // This is the hazard the option exists for, so it is pinned: the model has the keys, the table
    // setting names nothing, and the chain quietly answers from config.
    $credentials = app(CredentialStore::class)->get(Provider::Turnstile, 'testing');

    expect($credentials?->siteKey)->toBe('config-site-key')
        ->and($credentials?->source)->toBe(CredentialSource::Config);
});

it('asks the settings model alone when the table gate is off', function (): void {
    wireGateModel([GATE_SITE_KEY_ROW => 'gate-site-key', GATE_SECRET_ROW => TestCredentials::secret('gate')]);
    config()->set('laranail.captcha.credentials.database.guard_table', false);
    app()->forgetInstance(CredentialStore::class);

    $credentials = app(CredentialStore::class)->get(Provider::Turnstile, 'testing');

    expect($credentials?->siteKey)->toBe('gate-site-key')
        ->and($credentials?->secret)->toBe(TestCredentials::secret('gate'))
        ->and($credentials?->source)->toBe(CredentialSource::Database);
});

it('falls through to config when the model throws with the table gate off', function (): void {
    wireGateModel([], reader: function (string $row): mixed {
        throw new RuntimeException('the settings store is unreachable');
    });
    config()->set('laranail.captcha.credentials.database.guard_table', false);
    app()->forgetInstance(CredentialStore::class);

    // The gate used to absorb a missing table; with it off, a failing model must not take the login
    // page down in its place.
    $credentials = app(CredentialStore::class)->get(Provider::Turnstile, 'testing');

    expect($credentials?->source)->toBe(CredentialSource::Config);
});

it('never lets an absent row disable captcha when the table gate is off', function (): void {
    // The table exists here, so the only thing keeping `disabled` from applying is the gate itself.
    wireGateModel([], table: 'captcha_settings');
    config()->set('laranail.captcha.credentials.database.guard_table', false);
    config()->set('laranail.captcha.credentials.database.row_absent_means', 'disabled');
    app()->forgetInstance(CredentialStore::class);

    // With no table to ask about, an empty store looks the same as an unreachable one, and guessing
    // that it was deliberate would switch protection off on a database blip.
    $credentials = app(CredentialStore::class)->get(Provider::Turnstile, 'testing');

    expect($credentials?->isComplete())->toBeTrue()
        ->and($credentials?->source)->toBe(CredentialSource::Config);
});

it('ships the table gate switched on', function (): void {
    // Read from the shipped file, not from config(): a config file already published into a host
    // application, or into Testbench's skeleton, replaces the whole `credentials` block when the
    // package merges its own, so the live value can lag the file.
    $shipped = (string) file_get_contents(__DIR__ . '/../../config/captcha.php');

    expect($shipped)->toContain("'guard_table' => true");
});
