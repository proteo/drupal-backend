<?php

namespace Proteo\DrupalBackend\Tests;

use Illuminate\Support\ServiceProvider;
use Proteo\DrupalBackend\Descriptor\DescriptorFactory;
use Proteo\DrupalBackend\Descriptor\DescriptorSchema;
use Proteo\DrupalBackend\Descriptor\DescriptorValidator;
use Proteo\DrupalBackend\Descriptor\InvalidDescriptor;
use Proteo\DrupalBackend\DrupalBackendServiceProvider;

class ServiceProviderConfigTest extends TestCase
{
    public function test_an_app_without_its_own_drupal_config_gets_working_defaults(): void
    {
        $this->assertSame(3, config('drupal.connect_timeout'));
        $this->assertSame(10, config('drupal.timeout'));
        $this->assertSame(2, config('drupal.retries'));
        $this->assertSame(200, config('drupal.retry_delay_ms'));
        $this->assertTrue(config('drupal.cache.enabled'));
        $this->assertSame(300, config('drupal.cache.fresh'));
        $this->assertSame(86400, config('drupal.cache.stale'));
        $this->assertSame(60, config('drupal.cache.negative'));
        $this->assertNull(config('drupal.cache.store'));
    }

    public function test_the_drupal_config_is_publishable(): void
    {
        $paths = ServiceProvider::pathsToPublish(DrupalBackendServiceProvider::class, 'drupal-backend-config');

        $this->assertContains(config_path('drupal.php'), $paths);
    }

    public function test_only_the_drupal_config_is_published(): void
    {
        $paths = ServiceProvider::pathsToPublish(DrupalBackendServiceProvider::class, 'drupal-backend-config');

        $this->assertSame([config_path('drupal.php')], array_values($paths));
    }

    public function test_the_example_content_is_published_but_never_merged(): void
    {
        $this->assertNull(config('drupal.content_types'));
        $this->assertNull(config('drupal.sources'));
        $this->assertNull(config('drupal.schema_version'));
    }

    public function test_the_published_example_is_a_valid_descriptor_with_known_keys(): void
    {
        $example = require __DIR__.'/../config/drupal.php';
        // The one value a project has to provide, normally from DRUPAL_BASE_URL.
        $example['sources']['default']['base_url'] = 'https://drupal.test';

        $this->assertSame([], DescriptorSchema::unknownKeys($example));

        $descriptor = (new DescriptorFactory)->make($example);

        $this->assertSame(['book', 'author', 'category'], array_keys($descriptor->contentTypes));
        $this->assertSame([], (new DescriptorValidator)->problems($descriptor));
    }

    public function test_the_old_descriptor_config_stops_boot_with_a_pointer_to_the_new_file(): void
    {
        config(['drupal-backend' => ['content_types' => []]]);

        $this->expectException(InvalidDescriptor::class);
        $this->expectExceptionMessage('config/drupal.php');

        (new DrupalBackendServiceProvider($this->app))->register();
    }
}
