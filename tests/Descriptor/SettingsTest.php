<?php

namespace Proteo\DrupalBackend\Tests\Descriptor;

use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use Proteo\DrupalBackend\Descriptor\CacheConfig;
use Proteo\DrupalBackend\Descriptor\HttpConfig;
use Proteo\DrupalBackend\Descriptor\InvalidDescriptor;
use Proteo\DrupalBackend\Descriptor\RelatedConfig;

/**
 * Settings are declared raw (straight from env()): the package casts, defaults and checks them.
 */
class SettingsTest extends DescriptorTestCase
{
    /**
     * @return array<string, mixed>
     */
    private function with(string $path, mixed $value): array
    {
        $config = $this->fixture('conference');
        Arr::set($config, $path, $value);

        return $config;
    }

    public function test_strings_from_env_are_cast_and_blank_or_missing_values_take_the_default(): void
    {
        $http = HttpConfig::from(['timeout' => '25', 'connect_timeout' => ' 4 ', 'retries' => '', 'retry_delay_ms' => null]);

        $this->assertEquals(new HttpConfig(timeout: 25, connectTimeout: 4), $http);
        $this->assertEquals(new HttpConfig, HttpConfig::from([]));
    }

    public function test_a_value_of_the_wrong_shape_is_rejected_naming_the_key(): void
    {
        $this->expectException(InvalidDescriptor::class);
        $this->expectExceptionMessage('[drupal.timeout]: an integer is required');

        HttpConfig::from(['timeout' => 'fast']);
    }

    public function test_the_cache_flag_and_store_are_normalised(): void
    {
        $this->assertFalse(CacheConfig::from(['enabled' => 'false'])->enabled);
        $this->assertTrue(CacheConfig::from(['enabled' => '1'])->enabled);
        $this->assertTrue(CacheConfig::from([])->enabled);
        $this->assertNull(CacheConfig::from(['store' => '  '])->store);
        $this->assertSame('redis', CacheConfig::from(['store' => ' redis '])->store);
        $this->assertSame(300, CacheConfig::from([])->fresh);
        $this->assertSame(12, RelatedConfig::from([])->maxRequests);
    }

    public function test_a_flag_that_is_not_a_boolean_is_rejected(): void
    {
        $this->expectExceptionMessage('[drupal.cache.enabled]: a boolean is required');

        CacheConfig::from(['enabled' => 'maybe']);
    }

    public function test_a_source_override_is_cast_and_unknown_source_keys_are_not_kept(): void
    {
        $config = $this->with('sources.reviews', ['base_url' => 'https://r.test', 'timeout' => '4', 'retries' => null, 'tmeout' => 1]);

        $this->assertSame(['timeout' => '4'], $this->descriptor($config)->source('reviews')->overrides);
    }

    public function test_a_non_numeric_source_override_is_rejected(): void
    {
        $this->expectExceptionMessage('[sources.reviews.timeout]: an integer is required');

        $this->descriptor($this->with('sources.reviews', ['base_url' => 'https://r.test', 'timeout' => 'slow']));
    }

    public function test_a_missing_base_url_names_the_env_variable_to_set(): void
    {
        $this->expectExceptionMessage("[sources.default.base_url]: a string is required: the URL of the Drupal site, e.g. env('DRUPAL_BASE_URL')");

        $this->descriptor($this->with('sources.default.base_url', null));
    }

    /**
     * @return array<string, array{string, mixed, string}>
     */
    public static function outOfRange(): array
    {
        return [
            'timeout' => ['timeout', 0, 'drupal.timeout: [0] must be at least 1 second.'],
            'connect timeout' => ['connect_timeout', 0, 'drupal.connect_timeout: [0] must be at least 1 second.'],
            'retries' => ['retries', -1, 'drupal.retries: [-1] cannot be negative.'],
            'retry delay' => ['retry_delay_ms', -5, 'drupal.retry_delay_ms: [-5] cannot be negative.'],
            'fresh' => ['cache.fresh', -1, 'drupal.cache.fresh: [-1] cannot be negative.'],
            'stale' => ['cache.stale', -1, 'drupal.cache.stale: [-1] cannot be negative.'],
            'negative' => ['cache.negative', -1, 'drupal.cache.negative: [-1] cannot be negative.'],
            'unknown store' => ['cache.store', 'nope', 'drupal.cache.store: [nope] is not a store in config/cache.php.'],
            'related' => ['related.max_requests', 0, 'drupal.related.max_requests: [0] must be at least 1.'],
            'webhook tolerance' => ['cache_flush_webhook.tolerance', 0, 'cache_flush_webhook.tolerance: [0] must be at least 1 second.'],
            'rate limit' => ['limits.content', 0, 'limits.content: [0] must be at least 1 request per minute.'],
            'alias pattern' => ['routes.alias_pattern', '[a-z', 'routes.alias_pattern: [[a-z] is not a valid regular expression.'],
            'search cache' => ['search.cache', -1, 'search.cache: [-1] must be at least 0.'],
            'search page size' => ['search.per_page', 0, 'search.per_page: [0] must be at least 1.'],
            'term bounds' => ['search.term', ['min' => 9, 'max' => 3], 'search.term: min [9] cannot be more than max [3].'],
            'type page size' => ['content_types.talk.listing.per_page', 0, 'content_types.talk.listing.per_page: [0] must be at least 1.'],
            'source tolerance' => ['sources.default.cache_flush_webhook.tolerance', 0, 'sources.default.cache_flush_webhook.tolerance: [0] must be at least 1 second.'],
            'source timeout' => ['sources.default.timeout', 0, 'sources.default.timeout: [0] must be at least 1 second.'],
            'base url scheme' => ['sources.default.base_url', 'cms.test', 'sources.default.base_url: [cms.test] must start with http:// or https:// and name a host.'],
        ];
    }

    #[DataProvider('outOfRange')]
    public function test_a_value_out_of_range_is_a_descriptor_problem(string $path, mixed $value, string $problem): void
    {
        $config = $this->with($path, $value);
        $config['search']['enabled'] = true;

        $this->assertContains($problem, $this->problems($config));
    }

    public function test_the_fixtures_have_no_range_problems(): void
    {
        $this->assertSame([], $this->problems($this->fixture('conference')));
        $this->assertSame([], $this->problems($this->fixture('article')));
    }
}
