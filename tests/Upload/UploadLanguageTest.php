<?php

namespace Proteo\DrupalBackend\Tests\Upload;

use PHPUnit\Framework\AssertionFailedError;
use Proteo\DrupalBackend\Testing\FakesDrupalUploads;
use Proteo\DrupalBackend\Tests\TestCase;
use Proteo\DrupalBackend\Upload\Attributes\Destination;
use Proteo\DrupalBackend\Upload\Attributes\Resource;
use Proteo\DrupalBackend\Upload\Fields\Text;
use Proteo\DrupalBackend\Upload\Upload;

#[Destination('submissions')]
#[Resource(type: 'node--submission')]
class LocaleUpload extends Upload
{
    protected function fields(): array
    {
        return ['name' => new Text('title')];
    }
}

#[Destination('submissions')]
#[Resource(type: 'node--submission')]
class SuppressedLanguageUpload extends LocaleUpload
{
    protected function langcode(array $input): ?string
    {
        return null;
    }
}

#[Destination('submissions')]
#[Resource(type: 'node--submission')]
class OverriddenLanguageUpload extends LocaleUpload
{
    protected function langcode(array $input): ?string
    {
        return $input['lang'] ?? null;
    }
}

class UploadLanguageTest extends TestCase
{
    use FakesDrupalUploads;

    protected function defineEnvironment($app): void
    {
        $config = require __DIR__.'/../Fixtures/article.php';
        $config['localization'] = ['enabled' => true, 'languages' => ['en', 'es', 'fr'], 'default_language' => 'en'];
        $config['destinations']['submissions'] = [
            'source' => 'default',
            'auth' => ['username' => 'u', 'password' => 'p'],
            'localization' => ['languages' => ['en', 'es']],
        ];
        $app['config']->set('drupal', $config);
    }

    public function test_a_listed_locale_is_sent_as_langcode(): void
    {
        $uploads = $this->fakeUploads();
        app()->setLocale('es');

        $this->app->make(LocaleUpload::class)->send(['name' => 'Ada']);

        $uploads->assertSentInLanguage(LocaleUpload::class, 'es');
        $uploads->assertSent(LocaleUpload::class, fn ($sent): bool => $sent->attributes['langcode'] === 'es' && $sent->attributes['title'] === 'Ada');
    }

    public function test_an_unlisted_locale_is_omitted_and_send_still_succeeds(): void
    {
        $uploads = $this->fakeUploads();
        app()->setLocale('fr');

        $this->app->make(LocaleUpload::class)->send(['name' => 'Ada']);

        $uploads->assertSentInLanguage(LocaleUpload::class, null);
        $uploads->assertSent(LocaleUpload::class, fn ($sent): bool => ! array_key_exists('langcode', $sent->attributes));
    }

    public function test_a_hook_returning_null_omits_it(): void
    {
        $uploads = $this->fakeUploads();
        app()->setLocale('es');

        $this->app->make(SuppressedLanguageUpload::class)->send(['name' => 'Ada']);

        $uploads->assertSentInLanguage(SuppressedLanguageUpload::class, null);
    }

    public function test_a_hook_can_choose_a_listed_code_and_an_unlisted_one_is_omitted(): void
    {
        $uploads = $this->fakeUploads();

        $this->app->make(OverriddenLanguageUpload::class)->send(['name' => 'Ada', 'lang' => 'en']);
        $this->app->make(OverriddenLanguageUpload::class)->send(['name' => 'Ada', 'lang' => 'de']);

        $this->assertSame(['en', null], array_map(fn ($sent): ?string => $sent->langcode, $uploads->sent()));
    }

    public function test_the_assertion_fails_on_a_different_language(): void
    {
        $uploads = $this->fakeUploads();
        app()->setLocale('es');
        $this->app->make(LocaleUpload::class)->send(['name' => 'Ada']);

        $this->expectException(AssertionFailedError::class);
        $uploads->assertSentInLanguage(LocaleUpload::class, 'en');
    }
}
