<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Captcha\Providers;

use Override;
use Psr\Log\LoggerInterface;
use Psr\Clock\ClockInterface;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Contracts\Config\Repository;
use Symfony\Component\VarDumper\Cloner\AbstractCloner;
use Simtabi\Laranail\Captcha\ValueObjects\Credentials;
use Illuminate\Contracts\Events\Dispatcher;
use Simtabi\Laranail\Package\Tools\Package;
use Illuminate\View\Compilers\BladeCompiler;
use Simtabi\Laranail\Captcha\AdapterFactory;
use Simtabi\Laranail\Captcha\Enums\Provider;
use Illuminate\Contracts\Foundation\Application;
use Simtabi\Laranail\Captcha\View\Components\Js;
use Simtabi\Laranail\Captcha\Support\CaptchaHttp;
use Simtabi\Laranail\Captcha\Support\SystemClock;
use Simtabi\Laranail\DbTools\Guard\DatabaseGuard;
use Illuminate\Http\Client\Factory as HttpFactory;
use Simtabi\Laranail\Captcha\Commands\KeysCommand;
use Simtabi\Laranail\Captcha\Events\CaptchaFailed;
use Simtabi\Laranail\Captcha\Support\CaptchaState;
use Simtabi\Laranail\Captcha\Contracts\ReplayGuard;
use Simtabi\Laranail\Captcha\Models\CaptchaSetting;
use Simtabi\Laranail\Captcha\Support\CaptchaConfig;
use Simtabi\Laranail\Captcha\Commands\DoctorCommand;
use Simtabi\Laranail\Captcha\Events\CaptchaVerified;
use Simtabi\Laranail\Captcha\Commands\InstallCommand;
use Simtabi\Laranail\Captcha\Services\CaptchaService;
use Simtabi\Laranail\Captcha\Contracts\ChallengeStore;
use Simtabi\Laranail\Captcha\Support\CacheReplayGuard;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Simtabi\Laranail\Captcha\Contracts\CredentialStore;
use Simtabi\Laranail\Captcha\View\Components\Container;
use Simtabi\Laranail\Captcha\Actions\ResolveAttribution;
use Simtabi\Laranail\Captcha\Actions\ResolveCredentials;
use Simtabi\Laranail\Captcha\Commands\CacheClearCommand;
use Simtabi\Laranail\Captcha\Support\DeprecationNotices;
use Simtabi\Laranail\Captcha\Listeners\LogCaptchaOutcome;
use Simtabi\Laranail\Captcha\Listeners\ResetCaptchaState;
use Simtabi\Laranail\Captcha\BotManagement\NullBotManager;
use Simtabi\Laranail\Captcha\Rules\Captcha as CaptchaRule;
use Simtabi\Laranail\Captcha\View\DeprecatedComponentTags;
use Illuminate\Validation\Validator as ValidationValidator;
use Simtabi\Laranail\Captcha\Actions\GuardProductionSafety;
use Simtabi\Laranail\Captcha\Contracts\BotManagementAdapter;
use Simtabi\Laranail\Captcha\Contracts\ProvidesCaptchaState;
use Simtabi\Laranail\Captcha\ValueObjects\VerificationPolicy;
use Simtabi\Laranail\Captcha\BotManagement\DataDomeBotManager;
use Simtabi\Laranail\Captcha\Credentials\ChainCredentialStore;
use Simtabi\Laranail\Captcha\Contracts\ProvidesCaptchaSettings;
use Simtabi\Laranail\Captcha\Credentials\CachedCredentialStore;
use Simtabi\Laranail\Captcha\Credentials\ConfigCredentialStore;
use Simtabi\Laranail\Captcha\Credentials\TestKeyCredentialStore;
use Simtabi\Laranail\Captcha\Credentials\DatabaseCredentialStore;
use Simtabi\Laranail\Captcha\Http\Controllers\ChallengeController;
use Simtabi\Laranail\Package\Tools\Providers\PackageServiceProvider;
use Simtabi\Laranail\Captcha\View\Components\Captcha as CaptchaComponent;

final class CaptchaServiceProvider extends PackageServiceProvider
{
    /** The vendor-scoped name of the string validation rule. */
    public const string VALIDATION_RULE = 'laranail_captcha';

    public function configurePackage(Package $package): void
    {
        $package
            ->name('laranail/captcha')
            ->setPublishTagId('captcha')
            ->hasConfigFile('captcha')
            ->hasViews('laranail-captcha')
            ->hasTranslations('laranail-captcha')
            // The components live under the package prefix -- `<x-laranail-captcha::captcha />`,
            // `<x-laranail-captcha::js />`, `<x-laranail-captcha::container />` -- because Blade's alias
            // map is flat and host-owned, and a bare `captcha` tag is one sibling package away from being
            // silently replaced.
            ->hasBladeComponentNamespace('Simtabi\\Laranail\\Captcha\\View\\Components', 'laranail-captcha')
            // @deprecated The bare tags every existing application's markup contains -- `<x-captcha />`,
            //             `<x-captcha-js />`, `<x-captcha-container />` -- keep rendering the same classes,
            //             and announce themselves once when a template using them compiles
            //             (DeprecatedComponentTags). Removed no earlier than the next minor after 0.1.
            ->hasBladeComponentAliases([
                'captcha'           => CaptchaComponent::class,
                'captcha-js'        => Js::class,
                'captcha-container' => Container::class,
            ])
            ->hasCommands([
                DoctorCommand::class,
                KeysCommand::class,
                InstallCommand::class,
                CacheClearCommand::class,
            ])
            ->discoversMigrations();
    }

    #[Override]
    public function packageRegistered(): void
    {
        // The install command's package-tools base takes the Package in its constructor, which the
        // container cannot autowire. Binding it here keeps the command registered by class name,
        // like the other three, so it is still only constructed when Artisan resolves it.
        $this->app->bind(InstallCommand::class, fn (): InstallCommand => new InstallCommand($this->package));

        $config = $this->app->make(Repository::class);

        // Resolved once, here, rather than on every lookup. It is also the value the production
        // guard is measured against, so it must be the same string throughout a request.
        $environment = (string) $this->app->environment();

        $this->app->singleton(ClockInterface::class, static fn (): ClockInterface => new SystemClock);

        $this->app->singleton(CaptchaHttp::class, static function (Application $app): CaptchaHttp {
            $settings = new CaptchaConfig($app->make(Repository::class));

            return new CaptchaHttp(
                http: $app->make(HttpFactory::class),
                timeout: $settings->int('verification.timeout', 5),
                connectTimeout: $settings->int('verification.connect_timeout', 2),
                verifyTls: $settings->bool('verification.verify_tls', true),
            );
        });

        $this->app->singleton(CacheReplayGuard::class, static function (Application $app): CacheReplayGuard {
            $config = new CaptchaConfig($app->make(Repository::class));

            return new CacheReplayGuard(
                cache: $app->make(CacheFactory::class)->store(
                    $config->stringOrNull('verification.replay_guard.store'),
                ),
                failOpen: $config->bool('verification.replay_guard.fail_open', false),
            );
        });

        $this->app->alias(CacheReplayGuard::class, ReplayGuard::class);
        $this->app->alias(CacheReplayGuard::class, ChallengeStore::class);

        $this->app->singleton(CredentialStore::class, static function (Application $app): CredentialStore {
            $config = new CaptchaConfig($app->make(Repository::class));
            $source = $config->string('credentials.source', 'chain');

            $stores = [];

            // First, so an operator changing a key in an admin UI beats the .env the application
            // booted with. Anything else makes the UI decorative.
            if ($source !== 'config' && $config->bool('credentials.database.enabled')) {
                $database = self::makeDatabaseStore($app, $config);

                if ($database instanceof CredentialStore) {
                    $stores[] = $database;
                }
            }

            if ($source !== 'database') {
                $stores[] = new ConfigCredentialStore($config->repository());
            }

            if ($source === 'chain') {
                $stores[] = new TestKeyCredentialStore(
                    enabled: $config->bool('credentials.test_keys.enabled', true),
                    allowedEnvironments: $config->strings('credentials.test_keys.environments')
                        ?: ['local', 'testing'],
                );
            }

            return new ChainCredentialStore($stores);
        });

        $this->app->singleton(
            ResolveCredentials::class,
            static fn (Application $app): ResolveCredentials => new ResolveCredentials(
                store: $app->make(CredentialStore::class),
                environment: (string) $app->environment(),
            ),
        );

        // Singleton because it memoises per provider, and the override it reports is meant to be
        // logged once per process rather than once per rendered widget.
        $this->app->singleton(
            ResolveAttribution::class,
            static fn (Application $app): ResolveAttribution => new ResolveAttribution(
                config: new CaptchaConfig($app->make(Repository::class)),
                logger: $app->make(LoggerInterface::class),
            ),
        );

        $this->app->singleton(GuardProductionSafety::class, static function (Application $app): GuardProductionSafety {
            $config = new CaptchaConfig($app->make(Repository::class));

            return new GuardProductionSafety(
                productionEnvironments: $config->strings('production_environments')
                    ?: ['production', 'prod'],
                allowNullInProduction: $config->bool('providers.null.allow_in_production'),
                nonProductionEnvironments: $config->strings('non_production_environments')
                    ?: ['local', 'testing'],
            );
        });

        $this->app->singleton(AdapterFactory::class, static fn (Application $app): AdapterFactory => new AdapterFactory(
            resolveCredentials: $app->make(ResolveCredentials::class),
            http: $app->make(CaptchaHttp::class),
            config: $app->make(Repository::class),
            settings: new CaptchaConfig($app->make(Repository::class)),
            challenges: $app->make(ChallengeStore::class),
            clock: $app->make(ClockInterface::class),
            cache: $app->make(CacheFactory::class),
        ));

        // Scoped, not singleton: the flag comes from a database row, and a queue worker or Octane
        // process holding the first request's reading would make the switch need a restart.
        $this->app->scoped(CaptchaState::class, static function (Application $app): CaptchaState {
            $config = $app->make(CaptchaConfig::class);

            return new CaptchaState(
                settings: self::makeStateSettings($app, $config),
                default: $config->bool('enabled', true),
                environment: (string) $app->environment(),
                logger: $app->make(LoggerInterface::class),
            );
        });

        $this->app->singleton(CaptchaService::class, static function (Application $app): CaptchaService {
            $config = new CaptchaConfig($app->make(Repository::class));
            // Null when unset: `CAPTCHA_PROVIDER=null` reaches config as PHP null, which must stay the
            // null provider rather than read as some default.
            $configuredProvider = $config->stringOrNull('provider');

            return new CaptchaService(
                factory: $app->make(AdapterFactory::class),
                provider: self::resolveProvider($configuredProvider),
                resolveCredentials: $app->make(ResolveCredentials::class),
                guard: $app->make(GuardProductionSafety::class),
                replayGuard: $app->make(ReplayGuard::class),
                clock: $app->make(ClockInterface::class),
                policy: VerificationPolicy::fromConfig($config),
                events: $app->make(Dispatcher::class),
                logger: $app->make(LoggerInterface::class),
                state: $app->make(CaptchaState::class),
                configuredProvider: $configuredProvider,
            );
        });

        // Container aliases share one flat, host-owned map, so the package's own name carries the vendor.
        $this->app->alias(CaptchaService::class, 'laranail.captcha');

        // @deprecated The bare `captcha` alias is removed no earlier than the next minor after 0.1; resolve
        //             `laranail.captcha`, CaptchaService::class or the facade. The container offers no hook on
        //             alias resolution, so it cannot announce itself; the deprecation is documented.
        $this->app->alias(CaptchaService::class, 'captcha');

        $this->app->singleton(
            CaptchaConfig::class,
            static fn (Application $app): CaptchaConfig => new CaptchaConfig($app->make(Repository::class)),
        );

        $this->app->singleton(BotManagementAdapter::class, static function (Application $app): BotManagementAdapter {
            $config = new CaptchaConfig($app->make(Repository::class));

            // The null adapter whenever the feature is off, so the middleware can be registered
            // unconditionally and simply pass requests through. A middleware that has to be added
            // and removed as configuration changes is one that eventually gets left out.
            if (! $config->bool('bot_management.enabled')) {
                return new NullBotManager;
            }

            return match ($config->string('bot_management.adapter')) {
                'datadome' => new DataDomeBotManager(
                    http: $app->make(HttpFactory::class),
                    serverKey: $config->string('bot_management.datadome.server_key'),
                    endpoint: $config->string(
                        'bot_management.datadome.endpoint',
                        'https://api.datadome.co/validate-request/',
                    ),
                    timeoutSeconds: $config->int('bot_management.datadome.timeout', 1),
                ),
                default => new NullBotManager,
            };
        });

        unset($config, $environment);
    }

    #[Override]
    public function packageBooted(): void
    {
        $this->registerValidationRule();
        $this->registerDeprecatedComponentTagNotice();
        $this->registerChallengeRoute();
        $this->registerOctaneReset();
        $this->registerLogging();
        $this->registerDumperCaster();
    }

    /**
     * The host model, when it opts into the runtime switch.
     *
     * Returns null when the configured model does not implement {@see ProvidesCaptchaState},
     * which is the ordinary case: the contract is optional, and a model implementing only
     * {@see ProvidesCaptchaSettings} is not a misconfiguration. Degrades rather than throws, for
     * the same reason {@see self::makeDatabaseStore()} does — this runs during registration.
     */
    private static function makeStateSettings(Application $app, CaptchaConfig $config): ?ProvidesCaptchaState
    {
        $class = $config->stringOrNull('credentials.database.model') ?? CaptchaSetting::class;

        if (! class_exists($class) || ! is_subclass_of($class, ProvidesCaptchaState::class)) {
            return null;
        }

        /** @var ProvidesCaptchaState $settings */
        $settings = $app->make($class);

        return $settings;
    }

    /**
     * Build the database store, or return null when it cannot be built.
     *
     * A misconfigured `model` — a class that does not exist, or one that does not implement the
     * contract — degrades to the config store rather than throwing. Throwing here happens during
     * registration, which means the application does not boot at all; for a settings-source
     * misconfiguration that is a wildly disproportionate failure, and the doctor command reports
     * the gap where someone will actually see it.
     */
    private static function makeDatabaseStore(Application $app, CaptchaConfig $config): ?CredentialStore
    {
        $class = $config->stringOrNull('credentials.database.model') ?? CaptchaSetting::class;

        if (! class_exists($class) || ! is_subclass_of($class, ProvidesCaptchaSettings::class)) {
            return null;
        }

        /** @var ProvidesCaptchaSettings $settings */
        $settings = $app->make($class);

        $store = new DatabaseCredentialStore(
            settings: $settings,
            // Resolved statically because db-tools documents this entry point as safe before its
            // own provider has registered — which is exactly the window a credential lookup can
            // land in during `migrate` or a console boot.
            database: DatabaseGuard::resolve(),
            table: $config->string('credentials.database.table', 'captcha_settings'),
            absentRowDisables: $config->string('credentials.database.row_absent_means') === 'disabled',
            connection: $config->stringOrNull('credentials.database.connection'),
            guardTable: $config->bool('credentials.database.guard_table', true),
        );

        if (! $config->bool('credentials.database.cache.enabled')) {
            return $store;
        }

        return new CachedCredentialStore(
            inner: $store,
            cache: $app->make(CacheFactory::class)->store(
                $config->stringOrNull('credentials.database.cache.store'),
            ),
            ttlSeconds: $config->int('credentials.database.cache.ttl', 300),
        );
    }

    private static function resolveProvider(?string $configured): Provider
    {
        // An unknown name falls back to the null provider rather than throwing at boot. Throwing
        // here takes the whole application down for a typo in a config file. `CaptchaService`
        // keeps the configured name as well, so in production `GuardProductionSafety` refuses the
        // invalid name itself — even when the null provider is explicitly allowed — and fails
        // closed with a logged error rather than a white screen. Outside production the fallback
        // keeps local development and tests forgiving.
        return ($configured !== null ? Provider::tryFrom($configured) : null) ?? Provider::NullProvider;
    }

    /**
     * Clear request-scoped state at both Octane boundaries.
     *
     * Listened to by event *name* rather than by importing the class: without Octane installed
     * those names are simply never dispatched, so there is no `class_exists` probe and no
     * dependency. Both boundaries, because a request that dies hard never reaches termination.
     */
    private function registerOctaneReset(): void
    {
        $events = $this->app->make(Dispatcher::class);

        foreach ([
            'Laravel\Octane\Events\RequestReceived',
            'Laravel\Octane\Events\RequestTerminated',
        ] as $event) {
            $events->listen($event, [ResetCaptchaState::class, 'handle']);
        }
    }

    /**
     * Outcome logging, off unless asked for.
     *
     * Captcha failures are ordinary bot traffic at volume; logging every one by default turns a
     * flood into a disk-space incident.
     */
    private function registerLogging(): void
    {
        $config = new CaptchaConfig($this->app->make(Repository::class));

        if (! $config->bool('logging.enabled')) {
            return;
        }

        $this->app->singleton(
            LogCaptchaOutcome::class,
            static fn (Application $app): LogCaptchaOutcome => new LogCaptchaOutcome(
                logger: $app->make(LoggerInterface::class),
                failureLevel: new CaptchaConfig($app->make(Repository::class))
                    ->string('logging.failure_level', 'debug'),
            ),
        );

        $events = $this->app->make(Dispatcher::class);
        $events->listen(CaptchaVerified::class, [LogCaptchaOutcome::class, 'verified']);
        $events->listen(CaptchaFailed::class, [LogCaptchaOutcome::class, 'failed']);
    }

    /**
     * Expose the challenge endpoint used by the self-hosted providers.
     *
     * Registered unconditionally, with the controller answering 404 when the active provider does
     * not mint challenges. Deciding at registration time would be marginally tighter, but it binds
     * the route table to whatever the config said at boot — so a provider switched at runtime, or
     * in a test, leaves the endpoint wrong in both directions. The externally visible behaviour is
     * identical either way, and this version cannot go stale.
     *
     * Rate-limited because minting is the expensive half: the endpoint is unauthenticated by
     * nature, an attacker can ask as fast as they can connect, and each request costs a random
     * read, a hash and a cache write.
     */
    private function registerChallengeRoute(): void
    {
        $config = new CaptchaConfig($this->app->make(Repository::class));

        $path = $config->stringOrNull('challenge.route');
        $throttle = $config->stringOrNull('challenge.rate_limit');

        Route::middleware(is_string($throttle) && $throttle !== '' ? ['throttle:' . $throttle] : [])
            ->get(
                is_string($path) && $path !== '' ? $path : '/captcha/challenge',
                ChallengeController::class,
            )
            ->name('laranail.captcha.challenge');
    }

    /** Keep provider secrets out of `dd()` and `dump()`, which ignore `__debugInfo()`'s omissions. */
    private function registerDumperCaster(): void
    {
        if (class_exists(AbstractCloner::class)) {
            AbstractCloner::$defaultCasters[Credentials::class] = [Credentials::class, 'castForDumper'];
        }
    }

    /**
     * Register the `laranail_captcha` string rule as **implicit**, and the bare `captcha` rule beside it.
     *
     * Deliberately not `$package->hasValidationRule()`. That helper registers through
     * `Validator::extend`, and a non-implicit rule is skipped entirely when the field is missing
     * from the request — which is the bypass this package exists to close: omitting the field is
     * exactly what an attacker does, and the old package let those submissions through.
     *
     * `extendImplicit` also gets the pairing with `required` right. Laravel stops validating an
     * attribute once an implicit rule on it has failed, so `['required', 'laranail_captcha']` on an
     * absent field reports one message rather than two.
     *
     * The rule map is flat and host-owned, so the package's name carries the vendor, spelled the way
     * `laranail/validation` spells its aliases (`laranail_iban`): an underscore survives Laravel's
     * studly/snake round trip, so the message key is the rule name as written. The scoped rule hands
     * over the rule's own translated message.
     */
    private function registerValidationRule(): void
    {
        Validator::extendImplicit(
            self::VALIDATION_RULE,

            // Run through Laravel's own validator so the ValidationRule contract, and the
            // rule's message resolution, are honoured natively rather than reimplemented.
            static function (string $attribute, mixed $value, array $parameters, ValidationValidator $validator): bool {
                $inner = validator([$attribute => $value], [$attribute => [new CaptchaRule]]);

                if ($inner->passes()) {
                    return true;
                }

                $message = $inner->errors()->first($attribute);

                if ($message !== '') {
                    $validator->setCustomMessages([$attribute . '.' . self::VALIDATION_RULE => $message]);
                }

                return false;
            },
        );

        // @deprecated The bare `captcha` rule is removed no earlier than the next minor after 0.1; use
        //             `laranail_captcha` or `new Captcha`. It validates exactly as before and raises one
        //             E_USER_DEPRECATED notice per process.
        Validator::extendImplicit(
            'captcha',
            static function (string $attribute, mixed $value): bool {
                DeprecationNotices::once(
                    'rule:captcha',
                    'laranail/captcha: the "captcha" validation rule is deprecated and will be removed no earlier than the next minor after 0.1; use "' . self::VALIDATION_RULE . '" or new Captcha.',
                );

                return validator([$attribute => $value], [$attribute => [new CaptchaRule]])->passes();
            },
        );
    }

    /**
     * Announce the bare component tags once, when a template that uses them compiles.
     *
     * Blade's alias map has no hook on resolution, but every template passes through the
     * precompilers before it is compiled, and a compiled template is cached -- so this costs one
     * pattern match per compile, not per render, and never alters the template.
     */
    private function registerDeprecatedComponentTagNotice(): void
    {
        $this->callAfterResolving('blade.compiler', static function (BladeCompiler $blade): void {
            $blade->precompiler(new DeprecatedComponentTags);
        });
    }
}
