<?php

namespace Proteo\DrupalBackend\Tests\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Proteo\DrupalBackend\Tests\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class LocalizedCatchAllTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $config = require __DIR__.'/../Fixtures/conference.php';
        $config['localization'] = ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'];
        $config['content_types']['talk']['localization'] = true;
        // `topic` is the catch-all `{alias}` and is not localized; no Page has a home of its own.
        $config['content_types']['topic']['path_structure'] = '{alias}';
        $config['content_types']['topic']['alias_prefix'] = '';
        $config['content_types']['page']['routes'] = ['about' => '/about'];

        $app['config']->set('drupal', array_replace_recursive($app['config']->get('drupal'), $config));
    }

    public function test_a_non_default_language_is_never_the_alias_of_the_catch_all(): void
    {
        $this->assertSame('topic', Route::getRoutes()->match(Request::create('/something'))->getName());

        foreach (['/es', '/pt-br'] as $path) {
            try {
                Route::getRoutes()->match(Request::create($path));
                $this->fail("$path matched a route");
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_only_a_whole_segment_is_excluded(): void
    {
        $this->assertSame('topic', Route::getRoutes()->match(Request::create('/espanol'))->getName());
        $this->assertSame('topic', Route::getRoutes()->match(Request::create('/pt-brazil'))->getName());
    }
}
