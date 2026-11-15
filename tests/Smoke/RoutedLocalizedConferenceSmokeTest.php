<?php

namespace Proteo\DrupalBackend\Tests\Smoke;

use Proteo\DrupalBackend\Testing\DescriptorSmokeTests;
use Proteo\DrupalBackend\Tests\TestCase;

/**
 * The conference fixture served in three languages, so the localized smoke tests run instead of skipping.
 */
class RoutedLocalizedConferenceSmokeTest extends TestCase
{
    use DescriptorSmokeTests;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('drupal', array_replace($app['config']->get('drupal'), $this->descriptorConfig()));
    }

    protected function descriptorConfig(): array
    {
        $config = require __DIR__.'/../Fixtures/conference.php';

        $config['localization'] = ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'];
        $config['content_types']['talk']['localization'] = true;
        $config['content_types']['speaker']['localization'] = true;
        // `pt-br` inherits the default, so both a translated and an inherited language are exercised.
        $config['content_types']['talk']['path_structure'] = ['en' => 'talk/{alias}', 'es' => 'charla/{alias}'];

        return $config;
    }
}
