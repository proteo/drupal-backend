<?php

namespace Proteo\DrupalBackend\Tests\Console;

use Illuminate\Filesystem\Filesystem;
use Proteo\DrupalBackend\Content\EntityClassResolver;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;
use Proteo\DrupalBackend\Upload\Attributes\Destination;
use Proteo\DrupalBackend\Upload\Attributes\Resource;
use Proteo\DrupalBackend\Upload\DestinationManager;
use Proteo\DrupalBackend\Upload\Upload;
use ReflectionClass;

class ScaffoldDestinationTest extends DescriptorTestCase
{
    private string $appPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->appPath = sys_get_temp_dir().'/drupal-scaffold-destination-'.uniqid();
        (new Filesystem)->ensureDirectoryExists($this->appPath);
        $this->app->useAppPath($this->appPath);
        $this->app->instance(EntityClassResolver::class, new EntityClassResolver('App\\Content'));

        $this->declare(['submissions' => ['source' => 'default', 'auth' => ['username' => null, 'password' => null]], 'newsletter-signups' => ['base_url' => 'https://n.test', 'auth' => ['username' => 'u', 'password' => 'p']]]);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->appPath);

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $destinations
     */
    private function declare(array $destinations): void
    {
        $config = $this->fixture('article');
        $config['destinations'] = $destinations;

        $this->app->instance(Descriptor::class, $this->descriptor($config));
    }

    public function test_it_creates_one_upload_class_per_destination_in_app_uploads_without_needing_credentials(): void
    {
        $this->artisan('drupal:scaffold-destination')
            ->expectsOutputToContain('Created [submissions]')
            ->expectsOutputToContain('Created [newsletter-signups]')
            ->assertSuccessful();

        $source = file_get_contents($this->appPath.'/Uploads/SubmissionsUpload.php');
        $this->assertFileExists($this->appPath.'/Uploads/NewsletterSignupsUpload.php');
        $this->assertStringContainsString('namespace App\\Uploads;', $source);
        $this->assertStringContainsString("#[Destination('submissions')]", $source);
        $this->assertStringContainsString("#[Resource(type: 'TODO', path: null)]", $source);
        $this->assertStringContainsString('final class SubmissionsUpload extends Upload', $source);
    }

    public function test_the_generated_class_is_valid_and_refuses_to_send_until_the_resource_type_is_set(): void
    {
        $this->artisan('drupal:scaffold-destination', ['destination' => ['submissions']])->assertSuccessful();

        require $this->appPath.'/Uploads/SubmissionsUpload.php';
        $class = 'App\\Uploads\\SubmissionsUpload';
        $reflection = new ReflectionClass($class);

        $this->assertTrue($reflection->isSubclassOf(Upload::class));
        $this->assertSame('submissions', $reflection->getAttributes(Destination::class)[0]->newInstance()->name);
        $this->assertSame('TODO', $reflection->getAttributes(Resource::class)[0]->newInstance()->type);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('without a resource type');

        (new $class($this->app->make(DestinationManager::class)))->send([]);
    }

    public function test_only_the_named_destinations_are_scaffolded(): void
    {
        $this->artisan('drupal:scaffold-destination', ['destination' => ['newsletter-signups']])->assertSuccessful();

        $this->assertFileExists($this->appPath.'/Uploads/NewsletterSignupsUpload.php');
        $this->assertFileDoesNotExist($this->appPath.'/Uploads/SubmissionsUpload.php');
    }

    public function test_name_creates_a_second_endpoint_on_one_destination(): void
    {
        $this->artisan('drupal:scaffold-destination', ['destination' => ['submissions'], '--name' => 'ContactUpload'])->assertSuccessful();

        $this->assertStringContainsString("#[Destination('submissions')]", file_get_contents($this->appPath.'/Uploads/ContactUpload.php'));
    }

    public function test_name_needs_exactly_one_destination_and_a_valid_class_name(): void
    {
        $this->artisan('drupal:scaffold-destination', ['--name' => 'ContactUpload'])->expectsOutputToContain('exactly one destination')->assertFailed();
        $this->artisan('drupal:scaffold-destination', ['destination' => ['submissions'], '--name' => 'bad name'])->expectsOutputToContain('cannot be a class name')->assertFailed();
        $this->assertFileDoesNotExist($this->appPath.'/Uploads');
    }

    public function test_it_never_overwrites_an_existing_class_and_carries_on(): void
    {
        (new Filesystem)->ensureDirectoryExists($this->appPath.'/Uploads');
        file_put_contents($this->appPath.'/Uploads/SubmissionsUpload.php', 'mine');

        $this->artisan('drupal:scaffold-destination')
            ->expectsOutputToContain('Skipped [submissions]')
            ->expectsOutputToContain('Created [newsletter-signups]')
            ->assertSuccessful();

        $this->assertSame('mine', file_get_contents($this->appPath.'/Uploads/SubmissionsUpload.php'));
    }

    public function test_an_unknown_destination_lists_the_declared_ones_and_scaffolds_nothing(): void
    {
        $this->artisan('drupal:scaffold-destination', ['destination' => ['submissions', 'nope']])
            ->expectsOutputToContain('Unknown destination [nope]. Declared destinations: submissions, newsletter-signups.')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->appPath.'/Uploads');
    }

    public function test_without_destinations_it_points_at_the_config(): void
    {
        $this->declare([]);

        $this->artisan('drupal:scaffold-destination')->expectsOutputToContain('No destinations are declared')->assertFailed();
    }
}
