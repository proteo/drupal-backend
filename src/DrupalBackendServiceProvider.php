<?php

namespace Proteo\DrupalBackend;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Contracts\Translation\Loader;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Proteo\DrupalBackend\Cache\CachedDrupal;
use Proteo\DrupalBackend\Cache\DrupalManager;
use Proteo\DrupalBackend\Client\DrupalClient;
use Proteo\DrupalBackend\Console\DrupalContract;
use Proteo\DrupalBackend\Console\FlushDrupalCache;
use Proteo\DrupalBackend\Console\ScaffoldContentEntities;
use Proteo\DrupalBackend\Console\ScaffoldDestination;
use Proteo\DrupalBackend\Console\ValidateDrupalBackend;
use Proteo\DrupalBackend\Content\ContentMapper;
use Proteo\DrupalBackend\Content\EntityClassResolver;
use Proteo\DrupalBackend\Content\EntityClassScaffolder;
use Proteo\DrupalBackend\Content\EntityFactory;
use Proteo\DrupalBackend\Content\Related\NativeRelatedStrategy;
use Proteo\DrupalBackend\Content\Related\RelatedStrategy;
use Proteo\DrupalBackend\Contract\ContractGenerator;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Descriptor\DescriptorFactory;
use Proteo\DrupalBackend\Descriptor\DescriptorLoader;
use Proteo\DrupalBackend\Descriptor\DescriptorSchema;
use Proteo\DrupalBackend\Descriptor\DescriptorValidator;
use Proteo\DrupalBackend\Descriptor\InvalidDescriptor;
use Proteo\DrupalBackend\Http\ContentRoutes;
use Proteo\DrupalBackend\Http\InfrastructureRoutes;
use Proteo\DrupalBackend\Http\LocalizedRoutes;
use Proteo\DrupalBackend\Http\PageAlternates;
use Proteo\DrupalBackend\Search\NativeQueries;
use Proteo\DrupalBackend\Search\NativeSearchBackend;
use Proteo\DrupalBackend\Search\SearchBackend;
use Proteo\DrupalBackend\Search\TermSanitiser;
use Proteo\DrupalBackend\Support\EnglishLastResortLoader;
use Proteo\DrupalBackend\Upload\DestinationManager;
use Proteo\DrupalBackend\Validation\BackendValidator;
use Proteo\DrupalBackend\Validation\ExtensionChecks;
use Psr\Log\LoggerInterface;

class DrupalBackendServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend('translation.loader', fn (Loader $loader): Loader => new EnglishLastResortLoader($loader, __DIR__.'/../resources/lang/en'));

        // config/drupal-backend.php is gone: its content now lives in config/drupal.php.
        if ($this->app['config']->has('drupal-backend')) {
            throw InvalidDescriptor::legacyConfig();
        }

        require_once __DIR__.'/helpers.php';

        $this->mergeInfrastructureDefaults();

        $this->app->singleton(DescriptorValidator::class, fn ($app) => new DescriptorValidator($app->make(EntityClassResolver::class)));

        $this->app->singleton(DescriptorLoader::class, fn ($app) => new DescriptorLoader(
            new DescriptorFactory,
            $app->make(DescriptorValidator::class),
            $app->make(LoggerInterface::class),
            $app->isProduction(),
        ));

        $this->app->singleton(Descriptor::class, fn ($app) => $app->make(DescriptorLoader::class)->load($app['config']->get('drupal')));

        $this->app->scoped(PageAlternates::class);
        $this->app->singleton(DrupalManager::class);
        $this->app->singleton(DestinationManager::class);

        // Code that wants no particular Source gets the default one.
        $this->app->singleton(CachedDrupal::class, fn ($app) => $app->make(DrupalManager::class)->source());
        $this->app->singleton(DrupalClient::class, fn ($app) => $app->make(DrupalManager::class)->client(
            $app->make(Descriptor::class)->source($app->make(Descriptor::class)->defaultSource),
        ));

        $this->app->bind(RelatedStrategy::class, NativeRelatedStrategy::class);

        $this->app->bind(ExtensionChecks::class, fn ($app) => new ExtensionChecks(
            $app->make(Descriptor::class),
            $app->make(SearchBackend::class),
            $app->make(RelatedStrategy::class),
            $app->make(EntityClassResolver::class),
            $app->make(DescriptorValidator::class),
            $app->tagged('drupal-backend.checks'),
            $app->tagged('drupal-backend.contract'),
        ));
        $this->app->bind(BackendValidator::class, fn ($app) => new BackendValidator(
            $app->make(Descriptor::class),
            $app->make(DrupalManager::class),
            $app->make(ContentMapper::class),
            $app->make(ExtensionChecks::class),
            $app->tagged('drupal-backend.checks'),
            (array) $app['config']->get('drupal'),
        ));
        $this->app->bind(ContractGenerator::class, fn ($app) => new ContractGenerator($app->make(Descriptor::class), $app->tagged('drupal-backend.contract')));

        $this->app->singleton(NativeQueries::class, fn ($app) => new NativeQueries($app->make(Descriptor::class)->search));
        $this->app->bind(SearchBackend::class, NativeSearchBackend::class);

        $this->app->singleton(TermSanitiser::class, fn ($app) => new TermSanitiser($app->make(Descriptor::class)->search));

        // Where a project keeps its Entity subclasses: App\Content, found by entity type and bundle.
        $this->app->singleton(EntityClassResolver::class, fn ($app) => new EntityClassResolver(rtrim($app->getNamespace(), '\\').'\\Content'));
        $this->app->singleton(EntityFactory::class);
        $this->app->singleton(EntityClassScaffolder::class);
        $this->app->singleton(ContentMapper::class, fn ($app) => new ContentMapper(
            $app->make(Descriptor::class),
            $app->make(EntityFactory::class),
            rtrim((string) $app['config']->get('app.url'), '/'),
        ));
    }

    public function boot(): void
    {
        // Projects override a view by placing it in resources/views/vendor/drupal.
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'drupal');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'drupal');

        Livewire::addNamespace(
            'drupal',
            classNamespace: 'Proteo\\DrupalBackend\\Livewire',
            classPath: __DIR__.'/Livewire',
            classViewPath: __DIR__.'/../resources/views/livewire',
        );

        Blade::componentNamespace('Proteo\\DrupalBackend\\View\\Components', 'drupal');

        $this->publishes([__DIR__.'/../config/drupal.php' => config_path('drupal.php')], 'drupal-backend-config');
        $this->publishes([__DIR__.'/../resources/lang' => $this->app->langPath('vendor/drupal')], 'drupal-backend-lang');

        if ($this->app->runningInConsole()) {
            $this->commands([FlushDrupalCache::class, DrupalContract::class, ValidateDrupalBackend::class, ScaffoldContentEntities::class, ScaffoldDestination::class]);
        }

        // Fail at boot, not on the first request, when the descriptor is broken.
        if ($this->hasContentTypes()) {
            $this->app->make(Descriptor::class);
        }

        // Projects that turn `routes.auto` off call this where they want the routes.
        Route::macro('drupalContent', function (string ...$contentTypes): void {
            app(ContentRoutes::class)->register($contentTypes === [] ? null : array_values($contentTypes));
        });

        // Site routes, registered once per site language: the default unprefixed, the others under `/{locale}`.
        Route::macro('drupalLocalized', function (\Closure $routes): void {
            app(LocalizedRoutes::class)->register($routes);
        });

        $this->defineRateLimiters();
        $this->registerRoutes();
    }

    /**
     * Only the settings for talking to Drupal are merged: the sources and content types in the
     * published file are an example, and must not run in a project that never published it.
     */
    private function mergeInfrastructureDefaults(): void
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        $defaults = Arr::only(require __DIR__.'/../config/drupal.php', DescriptorSchema::INFRASTRUCTURE_KEYS);
        $config = $this->app['config'];

        $config->set('drupal', array_replace_recursive($defaults, (array) $config->get('drupal', [])));
    }

    private function hasContentTypes(): bool
    {
        return (array) $this->app['config']->get('drupal.content_types', []) !== [];
    }

    private function registerRoutes(): void
    {
        if ($this->app->routesAreCached() || ! $this->hasContentTypes()) {
            return;
        }

        $descriptor = $this->app->make(Descriptor::class);

        $this->app->make(InfrastructureRoutes::class)->register();

        if ($descriptor->routes->auto) {
            $this->app->make(ContentRoutes::class)->register();
        }
    }

    /**
     * A project redefines one with its own `RateLimiter::for()`, which boots later.
     */
    private function defineRateLimiters(): void
    {
        if (! $this->hasContentTypes()) {
            return;
        }

        $limits = $this->app->make(Descriptor::class)->limits;

        RateLimiter::for('content', fn (Request $request) => Limit::perMinute($limits->content)->by($request->ip()));
        RateLimiter::for('search-suggest', fn (Request $request) => Limit::perMinute($limits->searchSuggest)->by($request->ip()));
        RateLimiter::for('cache-flush-webhook', fn (Request $request) => Limit::perMinute($limits->cacheFlushWebhook)->by($request->ip()));
    }
}
