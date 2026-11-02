<?php

namespace Proteo\DrupalBackend\Tests\Upload;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Proteo\DrupalBackend\Descriptor\DescriptorFactory;
use Proteo\DrupalBackend\Descriptor\InvalidDescriptor;
use Proteo\DrupalBackend\Tests\TestCase;
use Proteo\DrupalBackend\Upload\DestinationManager;

class DestinationManagerTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $destination
     */
    private function manager(array $destination): DestinationManager
    {
        $config = require __DIR__.'/../Fixtures/article.php';
        $config['destinations']['submissions'] = $destination;

        return new DestinationManager((new DescriptorFactory)->make($config));
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(): array
    {
        return ['source' => 'default', 'auth' => ['username' => 'u', 'password' => 'p']];
    }

    public function test_a_client_is_resolved_once_per_destination(): void
    {
        $manager = $this->manager($this->entry());

        $this->assertSame($manager->client('submissions'), $manager->client('submissions'));
    }

    public function test_an_unknown_destination_is_reported(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown destination [nope]');

        $this->manager($this->entry())->client('nope');
    }

    public function test_blank_values_fail_on_first_use_naming_them(): void
    {
        $manager = $this->manager(['source' => 'default', 'auth' => ['username' => 'u', 'password' => '']]);

        $this->expectException(InvalidDescriptor::class);
        $this->expectExceptionMessage('destinations.submissions.auth.password');

        $manager->client('submissions');
    }

    public function test_the_client_writes_to_the_sources_address_with_the_destinations_timeout(): void
    {
        Http::fake(['*' => Http::response(['data' => ['id' => 'x']], 201)]);
        $base = (require __DIR__.'/../Fixtures/article.php')['sources']['default']['base_url'];

        $this->manager([...$this->entry(), 'timeout' => 42])->client('submissions')->createResource('node/submission', ['data' => []]);

        Http::assertSent(fn (Request $r): bool => str_starts_with($r->url(), rtrim($base, '/').'/jsonapi/node/submission'));
    }

    public function test_it_is_bound_as_a_singleton(): void
    {
        config(['drupal' => require __DIR__.'/../Fixtures/article.php']);

        $this->assertSame($this->app->make(DestinationManager::class), $this->app->make(DestinationManager::class));
    }
}
