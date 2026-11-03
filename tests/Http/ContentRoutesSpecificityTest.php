<?php

namespace Proteo\DrupalBackend\Tests\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Proteo\DrupalBackend\Tests\TestCase;

/**
 * `post` is declared first with `{topic}/{alias}`, which would also match `series/dune`.
 */
class ContentRoutesSpecificityTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('drupal', array_replace($app['config']->get('drupal'), require __DIR__.'/../Fixtures/blog.php'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function paths(): array
    {
        return [
            'literal first segment' => ['/series/dune', 'series'],
            'wildcard first segment' => ['/php/dune', 'post'],
            'literals around wildcards' => ['/guide/php/dune-saga/part-1', 'guide'],
            'second wildcard shape' => ['/reports/acme/q1', 'report'],
        ];
    }

    #[DataProvider('paths')]
    public function test_the_route_with_more_literals_wins(string $path, string $name): void
    {
        $this->assertSame($name, Route::getRoutes()->match(Request::create($path))->getName());
    }

    public function test_the_route_uri_is_the_path_structure_as_written(): void
    {
        $this->assertSame('{topic}/{alias}', Route::getRoutes()->getByName('post')->uri());
        $this->assertSame('guide/{topic}/{series}/{alias}', Route::getRoutes()->getByName('guide')->uri());
    }
}
