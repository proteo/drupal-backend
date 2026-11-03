<?php

namespace Proteo\DrupalBackend\Tests\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Proteo\DrupalBackend\Tests\TestCase;

/**
 * The first content type has the catch-all `path_structure`, so its `{alias}` route
 * would catch every path registered after it.
 */
class ContentRoutesOrderTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('drupal', array_replace($app['config']->get('drupal'), require __DIR__.'/../Fixtures/conference.php'));
        $app['config']->set('drupal.content_types.talk.path_structure', '{alias}');
        $app['config']->set('drupal.content_types.page.routes', ['about' => '/about']);
        // Aliases may span segments, so `{alias}` could also match `speaker/ada`.
        $app['config']->set('drupal.routes.alias_pattern', '[a-z0-9\/-]{1,128}');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function paths(): array
    {
        return [
            'a page' => ['/about', 'page.about'],
            'a listing' => ['/topics', 'topic.index'],
            'a prefixed item' => ['/speaker/ada', 'speaker'],
            'anything else' => ['/revolution-now', 'talk'],
        ];
    }

    #[DataProvider('paths')]
    public function test_fixed_and_prefixed_paths_win_over_a_catch_all_declared_before_them(string $path, string $name): void
    {
        $this->assertSame($name, Route::getRoutes()->match(Request::create($path))->getName());
    }
}
