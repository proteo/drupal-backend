<?php

namespace Proteo\DrupalBackend\Tests\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Proteo\DrupalBackend\Tests\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class TranslatedPathStructureRoutesTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $config = require __DIR__.'/../Fixtures/conference.php';
        $config['localization'] = ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'];
        $config['content_types']['talk']['localization'] = true;
        $config['content_types']['talk']['path_structure'] = ['en' => 'talk/{alias}', 'es' => 'charla/{alias}'];

        $app['config']->set('drupal', array_replace_recursive($app['config']->get('drupal'), $config));
    }

    private function matched(string $path): ?string
    {
        try {
            return Route::getRoutes()->match(Request::create($path))->getName();
        } catch (NotFoundHttpException) {
            return null;
        }
    }

    public function test_a_language_routes_its_own_structure_under_the_same_route_name(): void
    {
        $this->assertSame('talk', $this->matched('/talk/hi'));
        $this->assertSame('es.talk', $this->matched('/es/charla/hola'));
    }

    public function test_the_old_form_of_a_translated_language_is_not_found(): void
    {
        $this->assertNull($this->matched('/es/talk/hola'));
    }

    public function test_a_language_missing_from_the_map_serves_the_default_structure(): void
    {
        $this->assertSame('pt-br.talk', $this->matched('/pt-br/talk/oi'));
        $this->assertNull($this->matched('/pt-br/charla/oi'));
    }

    public function test_the_default_language_has_no_translated_form(): void
    {
        $this->assertNull($this->matched('/charla/hi'));
    }
}
