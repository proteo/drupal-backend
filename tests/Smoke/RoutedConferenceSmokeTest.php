<?php

namespace Proteo\DrupalBackend\Tests\Smoke;

use Proteo\DrupalBackend\Testing\DescriptorSmokeTests;
use Proteo\DrupalBackend\Tests\TestCase;

/**
 * The conference fixture with its routes registered, so the page smoke tests run instead of skipping.
 */
class RoutedConferenceSmokeTest extends TestCase
{
    use DescriptorSmokeTests;

    protected function defineEnvironment($app): void
    {
        // The web middleware group encrypts cookies.
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('drupal', array_replace($app['config']->get('drupal'), $this->descriptorConfig()));
    }

    protected function descriptorConfig(): array
    {
        return require __DIR__.'/../Fixtures/conference.php';
    }
}
