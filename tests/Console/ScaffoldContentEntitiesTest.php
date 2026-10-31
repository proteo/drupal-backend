<?php

namespace Proteo\DrupalBackend\Tests\Console;

use Illuminate\Filesystem\Filesystem;
use Proteo\DrupalBackend\Content\EntityClassResolver;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;

class ScaffoldContentEntitiesTest extends DescriptorTestCase
{
    private string $appPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->appPath = sys_get_temp_dir().'/drupal-scaffold-'.uniqid();
        (new Filesystem)->ensureDirectoryExists($this->appPath);
        $this->app->useAppPath($this->appPath);

        $config = $this->fixture('conference');
        $config['content_types']['talk']['fields']['is_featured'] = ['source' => 'featured', 'type' => 'boolean'];
        $config['content_types']['talk']['fields']['title'] = ['source' => 'title', 'type' => 'string'];
        $config['content_types']['talk']['fields']['summary'] = ['source' => 'summary', 'type' => 'excerpt'];
        // Same bundle as the node `talk`, to exercise the collision rule.
        $config['content_types']['talk_term'] = $config['content_types']['topic'];
        $config['content_types']['talk_term']['bundle'] = 'talk';

        $this->app->instance(Descriptor::class, $this->descriptor($config));
        $this->app->instance(EntityClassResolver::class, new EntityClassResolver('App\\Content'));
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->appPath);

        parent::tearDown();
    }

    public function test_it_creates_a_class_for_every_declared_type_and_reports_each_path(): void
    {
        $this->artisan('drupal:scaffold-content-entities')
            ->expectsOutputToContain('Created [talk]')
            ->expectsOutputToContain('Created [speaker]')
            ->assertSuccessful();

        $this->assertFileExists($this->appPath.'/Content/Talk.php');
        $this->assertFileExists($this->appPath.'/Content/Speaker.php');
        $this->assertFileExists($this->appPath.'/Content/Tracks.php');
    }

    public function test_it_never_overwrites_an_existing_class(): void
    {
        (new Filesystem)->ensureDirectoryExists($this->appPath.'/Content');
        file_put_contents($this->appPath.'/Content/Talk.php', 'mine');

        $this->artisan('drupal:scaffold-content-entities')
            ->expectsOutputToContain('Skipped [talk]')
            ->expectsOutputToContain('Created [speaker]')
            ->assertSuccessful();

        $this->assertSame('mine', file_get_contents($this->appPath.'/Content/Talk.php'));
    }

    public function test_an_existing_class_under_the_entity_type_namespace_also_counts(): void
    {
        (new Filesystem)->ensureDirectoryExists($this->appPath.'/Content/Node');
        file_put_contents($this->appPath.'/Content/Node/Speaker.php', 'mine');

        $this->artisan('drupal:scaffold-content-entities speaker')
            ->expectsOutputToContain('Skipped [speaker]')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($this->appPath.'/Content/Speaker.php');
    }

    public function test_only_the_named_types_are_scaffolded(): void
    {
        $this->artisan('drupal:scaffold-content-entities speaker topic')->assertSuccessful();

        $this->assertFileExists($this->appPath.'/Content/Speaker.php');
        $this->assertFileExists($this->appPath.'/Content/Topic.php');
        $this->assertFileDoesNotExist($this->appPath.'/Content/Talk.php');
    }

    public function test_an_unknown_type_fails_before_anything_is_written(): void
    {
        $this->artisan('drupal:scaffold-content-entities speaker nope')
            ->expectsOutputToContain('Unknown content type [nope]')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->appPath.'/Content/Speaker.php');
    }

    public function test_a_second_type_with_the_same_bundle_goes_under_its_entity_type(): void
    {
        $this->artisan('drupal:scaffold-content-entities talk talk_term')->assertSuccessful();

        $this->assertFileExists($this->appPath.'/Content/Talk.php');
        $this->assertFileExists($this->appPath.'/Content/TaxonomyTerm/Talk.php');
        $this->assertStringContainsString('namespace App\Content\TaxonomyTerm;', file_get_contents($this->appPath.'/Content/TaxonomyTerm/Talk.php'));
    }

    public function test_the_second_type_is_still_created_when_the_first_one_already_has_the_bare_class(): void
    {
        (new Filesystem)->ensureDirectoryExists($this->appPath.'/Content');
        file_put_contents($this->appPath.'/Content/Talk.php', 'mine');

        $this->artisan('drupal:scaffold-content-entities talk_term')->assertSuccessful();

        $this->assertFileExists($this->appPath.'/Content/TaxonomyTerm/Talk.php');
    }

    public function test_the_generated_source_has_live_and_commented_methods_and_is_valid_php(): void
    {
        $this->artisan('drupal:scaffold-content-entities talk')->assertSuccessful();

        $source = file_get_contents($this->appPath.'/Content/Talk.php');

        $this->assertStringContainsString('final readonly class Talk extends Entity', $source);
        $this->assertStringContainsString('public function title(): string', $source);
        $this->assertStringContainsString('public function plainSummary(int $limit = 200): string', $source);
        $this->assertStringContainsString("Carbon::parse(\$value)->format('F j, Y')", $source);
        $this->assertStringContainsString('public function date(): ?string', $source);
        // Relations and booleans are commented out.
        $this->assertStringContainsString('// public function isFeatured(): bool', $source);
        $this->assertStringContainsString('// public function speakers(): array', $source);
        $this->assertStringContainsString('//  * @return list<Speaker>', $source);
        $this->assertStringContainsString('// public function deck(): ?Slides', $source);
        $this->assertStringContainsString('// public function cover(): ?\Proteo\DrupalBackend\Content\Image', $source);
        $this->assertStringNotContainsString("\n    public function speakers", $source);

        $this->assertSame(0, $this->lint($this->appPath.'/Content/Talk.php'));
    }

    public function test_a_type_without_matching_fields_gets_an_empty_class(): void
    {
        $this->artisan('drupal:scaffold-content-entities resource')->assertSuccessful();

        $source = file_get_contents($this->appPath.'/Content/Resource.php');

        $this->assertStringNotContainsString('public function', $source);
        $this->assertSame(0, $this->lint($this->appPath.'/Content/Resource.php'));
    }

    public function test_a_bundle_that_cannot_be_a_class_name_is_skipped(): void
    {
        $config = $this->fixture('conference');
        $config['content_types']['list'] = $config['content_types']['topic'];
        $config['content_types']['list']['bundle'] = 'list';
        $this->app->instance(Descriptor::class, $this->descriptor($config));

        $this->artisan('drupal:scaffold-content-entities list')
            ->expectsOutputToContain('Skipped [list]')
            ->assertSuccessful();
    }

    private function lint(string $path): int
    {
        exec('php -l '.escapeshellarg($path).' 2>&1', $output, $code);

        return $code;
    }
}
