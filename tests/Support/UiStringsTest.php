<?php

namespace Proteo\DrupalBackend\Tests\Support;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;
use Proteo\DrupalBackend\Exceptions\DrupalNotFound;
use Proteo\DrupalBackend\Exceptions\DrupalUnavailable;
use Proteo\DrupalBackend\Exceptions\Rejected;
use Proteo\DrupalBackend\Exceptions\Unauthorised;
use Proteo\DrupalBackend\Livewire\Forms\SearchForm;
use Proteo\DrupalBackend\Search\TermSanitiser;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class UiStringsTest extends DescriptorTestCase
{
    private const array LANGUAGES = ['es', 'pt-br'];

    private function withMinimum(int $min): void
    {
        $config = $this->fixture('conference');
        $config['search']['term']['min'] = $min;
        $descriptor = $this->descriptor($config);

        $this->app->instance(Descriptor::class, $descriptor);
        $this->app->instance(TermSanitiser::class, new TermSanitiser($descriptor->search));
    }

    /**
     * @return array<string, string>
     */
    private function lang(string $locale, string $group): array
    {
        return require __DIR__."/../../resources/lang/$locale/$group.php";
    }

    /**
     * @return array<string, array{string}>
     */
    public static function languageGroups(): array
    {
        return ['search' => ['search'], 'errors' => ['errors']];
    }

    #[DataProvider('languageGroups')]
    public function test_every_language_has_the_keys_and_placeholders_of_english(string $group): void
    {
        $en = $this->lang('en', $group);

        foreach (self::LANGUAGES as $locale) {
            $strings = $this->lang($locale, $group);

            $this->assertSame(array_keys($en), array_keys($strings), "[$locale] $group keys differ from en.");

            foreach ($en as $key => $english) {
                $this->assertSame($this->placeholders($english), $this->placeholders($strings[$key]), "[$locale] $group.$key placeholders differ.");
                $this->assertSame(str_contains($english, '|'), str_contains($strings[$key], '|'), "[$locale] $group.$key plural forms differ.");
            }
        }
    }

    public function test_every_drupal_key_used_exists_in_english(): void
    {
        $en = ['search' => $this->lang('en', 'search'), 'errors' => $this->lang('en', 'errors')];
        $code = '';

        foreach (['src', 'resources/views'] as $dir) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__."/../../$dir", FilesystemIterator::SKIP_DOTS)) as $file) {
                $code .= file_get_contents($file->getPathname())."\n";
            }
        }

        preg_match_all('/drupal::(search|errors)\.([a-z_]+)/', $code, $matches, PREG_SET_ORDER);

        $this->assertNotEmpty($matches);
        foreach ($matches as [$whole, $group, $key]) {
            $this->assertArrayHasKey($key, $en[$group], "$whole is used but missing in en.");
        }
    }

    public function test_english_output_is_unchanged(): void
    {
        $this->withMinimum(3);

        $this->assertSame('Not found.', (new DrupalNotFound)->getMessage());
        $this->assertSame('The content service is temporarily unavailable.', (new DrupalUnavailable)->getMessage());
        $this->assertSame('The content service returned an invalid response.', (new DrupalBadResponse)->getMessage());
        $this->assertSame('The submission could not be accepted.', (new Rejected([]))->getMessage());
        $this->assertSame('The submission could not be sent.', (new Unauthorised)->getMessage());
        $this->assertMatchesRegularExpression('/^Enter at least \d+ letters or numbers\.$/', SearchForm::tooShortMessage());
    }

    public function test_the_current_locale_translates_messages_at_construction(): void
    {
        $this->withMinimum(3);
        app()->setLocale('es');

        $this->assertSame('No encontrado.', (new DrupalNotFound)->getMessage());
        $this->assertMatchesRegularExpression('/^Introduce al menos \d+ letras o números\.$/', SearchForm::tooShortMessage());

        app()->setLocale('pt-br');
        $this->assertSame('Não encontrado.', (new DrupalNotFound)->getMessage());
    }

    public function test_an_unshipped_locale_reads_the_package_english_without_changing_the_fallback(): void
    {
        $fallback = config('app.fallback_locale');
        app()->setLocale('de');

        $this->assertSame('No results.', __('drupal::search.no_results'));
        $this->assertSame($fallback, config('app.fallback_locale'));
    }

    public function test_a_published_key_overrides_only_that_key(): void
    {
        $path = $this->app->langPath('vendor/drupal/es');
        @mkdir($path, 0777, true);
        file_put_contents("$path/search.php", "<?php return ['no_results' => 'Nada.'];");

        try {
            app()->setLocale('es');

            $this->assertSame('Nada.', __('drupal::search.no_results'));
            $this->assertSame('Anterior', __('drupal::search.previous'));
        } finally {
            unlink("$path/search.php");
            @rmdir($path);
        }
    }

    public function test_labels_pass_through_unchanged_when_untranslated(): void
    {
        app()->setLocale('es');

        $this->assertSame('Topics', __('Topics'));
    }

    /**
     * @return list<string>
     */
    private function placeholders(string $string): array
    {
        preg_match_all('/:[a-z]+/', $string, $matches);
        sort($matches[0]);

        return $matches[0];
    }
}
