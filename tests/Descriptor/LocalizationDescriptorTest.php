<?php

namespace Proteo\DrupalBackend\Tests\Descriptor;

use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use Proteo\DrupalBackend\Descriptor\InvalidDescriptor;
use Proteo\DrupalBackend\Descriptor\PerLanguage;

class LocalizationDescriptorTest extends DescriptorTestCase
{
    /**
     * The article fixture with a localized site and a localized `article` type, then the overrides (dot paths).
     *
     * @param  array<string, mixed>  $set
     * @return array<string, mixed>
     */
    private function config(array $set = []): array
    {
        $config = $this->fixture('article');
        $config['localization'] = ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'];
        $config['content_types']['article']['localization'] = true;
        $config['content_types']['page'] = [
            'role' => 'page', 'entity_type' => 'node', 'bundle' => 'page', 'path_structure' => '{alias}', 'alias_prefix' => '',
            'fields' => ['path' => ['source' => 'path'], 'title' => ['source' => 'title']],
            'routes' => ['about' => '/about'],
        ];

        foreach ($set as $path => $value) {
            Arr::set($config, $path, $value);
        }

        return $config;
    }

    private function assertProblem(string $needle, array $config): void
    {
        $problems = $this->problems($config);

        $this->assertNotEmpty(array_filter($problems, fn (string $p): bool => str_contains($p, $needle)), "No problem mentions [$needle]. Got:\n".implode("\n", $problems));
    }

    /**
     * Factory errors raise at load; the needle is written `at: reason` like a validator problem.
     *
     * @param  array<string, mixed>  $config
     */
    private function assertLoadError(string $needle, array $config): void
    {
        try {
            $this->descriptor($config);
            $this->fail("No load error mentions [$needle].");
        } catch (InvalidDescriptor $e) {
            $this->assertStringContainsString(str_replace(': ', ']: ', "[$needle"), $e->getMessage());
        }
    }

    // Factory

    public function test_without_a_localization_key_nothing_is_localized(): void
    {
        $descriptor = $this->descriptor($this->fixture('article'));

        $this->assertFalse($descriptor->localization->enabled);
        $this->assertFalse($descriptor->localization->declared);
        $this->assertFalse($descriptor->source('default')->localization->enabled);
        $this->assertFalse($descriptor->contentType('article')->localized);
        $this->assertSame([], $descriptor->languagesFor($descriptor->contentType('article')));
        $this->assertSame([], $this->problems($this->fixture('article')));
    }

    public function test_the_site_block_is_normalised_and_prefixes_the_non_default_languages(): void
    {
        $descriptor = $this->descriptor($this->config(['localization.languages' => [' EN ', 'Es', 'PT-br'], 'localization.default_language' => ' En ']));
        $site = $descriptor->localization;

        $this->assertTrue($site->enabled);
        $this->assertSame(['en', 'es', 'pt-br'], $site->languages);
        $this->assertSame('en', $site->defaultLanguage);
        $this->assertTrue($site->isDefault('en'));
        $this->assertFalse($site->isDefault('es'));
        $this->assertSame('', $site->prefixFor('en'));
        $this->assertSame('pt-br', $site->prefixFor('pt-br'));
        $this->assertSame([], $this->problems($this->config(['localization.languages' => [' EN ', 'Es', 'PT-br'], 'localization.default_language' => ' En '])));
    }

    public function test_a_source_inherits_the_site_languages(): void
    {
        $source = $this->descriptor($this->config())->source('default')->localization;

        $this->assertTrue($source->enabled);
        $this->assertSame(['en', 'es', 'pt-br'], $source->languages);
        $this->assertSame('en', $source->defaultLanguage);
    }

    public function test_a_source_with_its_own_default_derives_its_fetch_prefix(): void
    {
        $config = $this->config(['sources.default.localization' => ['languages' => ['en', 'pt-br'], 'default_language' => 'PT-BR']]);
        $source = $this->descriptor($config)->source('default')->localization;

        $this->assertSame(['en', 'pt-br'], $source->languages);
        $this->assertSame('', $source->prefixFor('pt-br'));
        $this->assertSame('en', $source->prefixFor('en'));
        $this->assertSame([], $this->problems($config));
    }

    public function test_a_monolingual_source_is_not_localized(): void
    {
        $config = $this->config(['sources.default.localization' => false, 'content_types.article.localization' => false]);
        $source = $this->descriptor($config)->source('default')->localization;

        $this->assertFalse($source->enabled);
        $this->assertSame('', $source->prefixFor('es'));
        $this->assertSame([], $this->problems($config));
    }

    public function test_the_effective_flag_needs_the_flag_the_site_and_the_source(): void
    {
        $descriptor = $this->descriptor($this->config());
        $this->assertTrue($descriptor->contentType('article')->localized);
        $this->assertSame(['en', 'es', 'pt-br'], $descriptor->languagesFor($descriptor->contentType('article')));

        $this->assertFalse($this->descriptor($this->config(['content_types.article.localization' => false]))->contentType('article')->localized);
        $this->assertFalse($this->descriptor($this->config(['sources.default.localization' => false]))->contentType('article')->localized);
        $this->assertFalse($this->descriptor($this->config(['localization.enabled' => false]))->contentType('article')->localized);
    }

    public function test_a_type_is_localized_in_its_own_sources_languages(): void
    {
        $descriptor = $this->descriptor($this->config(['sources.default.localization' => ['languages' => ['en', 'es']]]));

        $this->assertSame(['en', 'es'], $descriptor->languagesFor($descriptor->contentType('article')));
    }

    public function test_a_destination_inherits_its_sources_languages_unless_it_declares_or_opts_out(): void
    {
        $base = $this->config(['sources.default.localization' => ['languages' => ['en', 'es']]]);
        $entry = ['source' => 'default', 'auth' => ['username' => 'u', 'password' => 'p']];

        $inherits = $this->descriptor([...$base, 'destinations' => ['up' => $entry]])->destination('up');
        $this->assertSame(['en', 'es'], $inherits->languages);
        $this->assertFalse($inherits->declaresLanguages);

        $declares = $this->descriptor([...$base, 'destinations' => ['up' => [...$entry, 'localization' => ['languages' => [' ES ']]]]])->destination('up');
        $this->assertSame(['es'], $declares->languages);
        $this->assertTrue($declares->declaresLanguages);

        $this->assertSame([], $this->descriptor([...$base, 'destinations' => ['up' => [...$entry, 'localization' => false]]])->destination('up')->languages);
    }

    public function test_a_destination_without_a_source_has_languages_only_when_it_declares_them(): void
    {
        $entry = ['base_url' => 'https://up.test', 'auth' => ['username' => 'u', 'password' => 'p']];

        $this->assertSame([], $this->descriptor([...$this->config(), 'destinations' => ['up' => $entry]])->destination('up')->languages);
        $this->assertSame(['en', 'es'], $this->descriptor([...$this->config(), 'destinations' => ['up' => [...$entry, 'localization' => ['languages' => ['en', 'es']]]]])->destination('up')->languages);
    }

    public function test_a_disabled_site_makes_sources_and_destinations_inert(): void
    {
        $config = $this->config(['localization.enabled' => false, 'sources.default.localization' => ['languages' => ['xx-nonsense']]]);
        $config['destinations']['up'] = ['source' => 'default', 'auth' => ['username' => 'u', 'password' => 'p'], 'localization' => ['languages' => ['zz']]];
        $descriptor = $this->descriptor($config);

        $this->assertFalse($descriptor->source('default')->localization->enabled);
        $this->assertSame([], $descriptor->destination('up')->languages);
        $this->assertSame([], $this->problems($config));
    }

    public function test_a_page_route_is_a_string_or_a_map_per_language(): void
    {
        $config = $this->config(['content_types.page.localization' => true, 'content_types.page.routes' => ['about' => ['EN' => '/about', 'es' => '/acerca-de'], 'contact' => '/contact']]);
        $page = $this->descriptor($config)->contentType('page');

        $this->assertSame(['about' => '/about', 'contact' => '/contact'], array_map(fn (PerLanguage $url): string => $url->default, $page->routes));
        $this->assertSame(['en' => '/about', 'es' => '/acerca-de'], $page->routes['about']->map);
        $this->assertSame('/acerca-de', $page->routes['about']->for('es'));
        $this->assertFalse($page->routes['contact']->isMap());
        $this->assertSame([], $this->problems($config));
    }

    public function test_shape_errors_raise_at_load(): void
    {
        foreach ([
            ['localization.languages', 'en'],
            ['localization.languages', [['en']]],
            ['localization.default_language', ['en']],
            ['sources.default.localization', true],
            ['content_types.page.routes', ['about' => []]],
        ] as [$path, $value]) {
            try {
                $this->descriptor($this->config([$path => $value]));
                $this->fail("[$path] did not raise.");
            } catch (InvalidDescriptor) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // Validator: site block

    #[DataProvider('badCodes')]
    public function test_a_language_code_must_be_lowercase_letters_and_digits(string $code): void
    {
        $this->assertProblem("localization.languages: [$code] is not a language code", $this->config(['localization.languages' => ['en', 'es', $code]]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badCodes(): array
    {
        return ['one letter' => ['e'], 'underscore' => ['en_us'], 'four letters' => ['engl'], 'trailing dash' => ['en-'], 'space inside' => ['e s']];
    }

    public function test_valid_codes_pass(): void
    {
        $this->assertSame([], $this->problems($this->config(['localization.languages' => ['en', 'es', 'pt-br', 'zh-hant-tw', 'fil']])));
    }

    public function test_a_language_cannot_be_listed_twice(): void
    {
        $this->assertProblem('localization.languages: [es] is listed twice', $this->config(['localization.languages' => ['en', 'es', 'ES']]));
    }

    public function test_an_enabled_site_needs_two_languages(): void
    {
        $this->assertProblem('at least two languages', $this->config(['localization.languages' => ['en'], 'content_types.article.localization' => false]));
    }

    public function test_an_enabled_site_needs_an_explicit_default_among_its_languages(): void
    {
        $missing = $this->config();
        unset($missing['localization']['default_language']);

        $this->assertProblem('localization.default_language: required', $missing);
        $this->assertProblem('localization.default_language: [fr] is not one of the languages', $this->config(['localization.default_language' => 'fr']));
    }

    // Validator: Sources

    public function test_a_source_cannot_have_languages_outside_the_site(): void
    {
        $this->assertProblem('sources.default.localization.languages: [fr] is not a site language', $this->config(['sources.default.localization.languages' => ['en', 'fr']]));
    }

    public function test_a_sources_default_must_be_one_of_its_languages(): void
    {
        $this->assertProblem('sources.default.localization.default_language: [pt-br] must be one of', $this->config(['sources.default.localization' => ['languages' => ['en', 'es'], 'default_language' => 'pt-br']]));
    }

    public function test_a_source_must_include_the_site_default(): void
    {
        $this->assertProblem('must include the site default language [en]', $this->config(['sources.default.localization' => ['languages' => ['es', 'pt-br'], 'default_language' => 'es']]));
    }

    public function test_a_source_reports_its_own_bad_codes_and_duplicates(): void
    {
        $this->assertProblem('sources.default.localization.languages: [es] is listed twice', $this->config(['sources.default.localization.languages' => ['en', 'es', 'es']]));
        $this->assertProblem('sources.default.localization.languages: [e_] is not', $this->config(['sources.default.localization.languages' => ['en', 'es', 'E_']]));
    }

    // Validator: content types

    public function test_a_type_flag_without_a_site_block_fails(): void
    {
        $config = $this->fixture('article');
        $config['content_types']['article']['localization'] = true;

        $this->assertProblem('content_types.article.localization: the type is localized but the site is not', $config);
    }

    public function test_a_type_flag_is_ignored_when_the_site_is_explicitly_disabled(): void
    {
        $this->assertSame([], $this->problems($this->config(['localization.enabled' => false])));
    }

    public function test_a_type_flag_on_a_monolingual_source_fails(): void
    {
        $this->assertProblem('Source [default] is monolingual', $this->config(['sources.default.localization' => false]));
    }

    // Validator: Destinations

    public function test_destination_languages_must_be_site_languages(): void
    {
        $config = $this->config(['destinations.up' => ['base_url' => 'https://up.test', 'auth' => ['username' => 'u', 'password' => 'p'], 'localization' => ['languages' => ['en', 'fr']]]]);

        $this->assertProblem('destinations.up.localization.languages: [fr] is not a site language', $config);
    }

    public function test_destination_languages_must_be_its_sources_languages(): void
    {
        $config = $this->config([
            'sources.default.localization.languages' => ['en', 'es'],
            'destinations.up' => ['source' => 'default', 'auth' => ['username' => 'u', 'password' => 'p'], 'localization' => ['languages' => ['en', 'pt-br']]],
        ]);

        $this->assertProblem('destinations.up.localization.languages: [pt-br] is not a language of Source [default]', $config);
    }

    public function test_valid_destination_languages_pass(): void
    {
        $config = $this->config([
            'sources.default.localization.languages' => ['en', 'es'],
            'destinations.up' => ['source' => 'default', 'auth' => ['username' => 'u', 'password' => 'p'], 'localization' => ['languages' => ['es']]],
        ]);

        $this->assertSame([], $this->problems($config));
    }

    public function test_destination_languages_report_bad_codes_and_duplicates(): void
    {
        $entry = ['base_url' => 'https://up.test', 'auth' => ['username' => 'u', 'password' => 'p']];

        $this->assertProblem('destinations.up.localization.languages: [es] is listed twice', $this->config(['destinations.up' => [...$entry, 'localization' => ['languages' => ['es', 'es']]]]));
        $this->assertProblem('destinations.up.localization.languages: [e] is not a language code', $this->config(['destinations.up' => [...$entry, 'localization' => ['languages' => ['e']]]]));
    }

    // Validator: Page routes

    public function test_a_page_route_map_is_valid_on_a_localized_type(): void
    {
        $this->assertSame([], $this->problems($this->config(['content_types.page.localization' => true, 'content_types.page.routes.about' => ['en' => '/about', 'es' => '/acerca-de']])));
    }

    public function test_a_page_route_map_needs_a_localized_type(): void
    {
        $this->assertProblem('content_types.page.routes.about: a map of languages needs a localized content type', $this->config(['content_types.page.routes.about' => ['en' => '/about', 'es' => '/acerca-de']]));
    }

    public function test_a_page_route_map_must_include_the_site_default(): void
    {
        $this->assertProblem("content_types.page.routes.about: the map must include the site's default language [en]", $this->config(['content_types.page.localization' => true, 'content_types.page.routes.about' => ['es' => '/acerca-de']]));
    }

    public function test_a_page_route_map_must_stay_within_the_sources_languages(): void
    {
        $config = $this->config([
            'sources.default.localization.languages' => ['en', 'es'],
            'content_types.page.localization' => true,
            'content_types.page.routes.about' => ['en' => '/about', 'pt-br' => '/sobre'],
        ]);

        $this->assertProblem('content_types.page.routes.about.pt-br: [pt-br] is not a language this content type is served in', $config);
    }

    public function test_every_url_of_a_page_route_map_starts_with_a_slash(): void
    {
        $this->assertProblem('content_types.page.routes.about: the URL must start with a slash', $this->config(['content_types.page.localization' => true, 'content_types.page.routes.about' => ['en' => '/about', 'es' => 'acerca-de']]));
    }

    // Path structure map

    public function test_a_path_structure_string_has_no_language_entries(): void
    {
        $type = $this->descriptor($this->config())->contentTypes['article'];

        $this->assertFalse($type->pathStructure->isMap());
        $this->assertSame($type->pathStructure->default, $type->pathStructure->for('es'));
    }

    public function test_a_path_structure_map_gives_each_language_its_structure_and_inherits_the_default(): void
    {
        $type = $this->descriptor($this->config(['content_types.article.path_structure' => ['en' => 'articles/{alias}', 'es' => 'articulos/{alias}']]))->contentTypes['article'];

        $this->assertSame('articles/{alias}', $type->pathStructure->default->routeUri());
        $this->assertSame('articulos/{alias}', $type->pathStructure->for('es')->routeUri());
        $this->assertSame('articles/{alias}', $type->pathStructure->for('pt-br')->routeUri());
        $this->assertSame('articles/{alias}', $type->pathStructure->default->routeUri());
        $this->assertSame([], $this->problems($this->config(['content_types.article.path_structure' => ['en' => 'articles/{alias}', 'es' => 'articulos/{alias}']])));
    }

    public function test_a_path_structure_entry_equal_to_the_default_is_allowed(): void
    {
        $this->assertSame([], $this->problems($this->config(['content_types.article.path_structure' => ['en' => 'articles/{alias}', 'es' => 'articles/{alias}']])));
    }

    public function test_a_path_structure_map_needs_a_localized_type(): void
    {
        $this->assertProblem('content_types.page.path_structure: a map of languages needs a localized content type', $this->config(['content_types.page.path_structure' => ['en' => '{alias}', 'es' => '{alias}']]));
    }

    public function test_a_path_structure_map_must_include_the_site_default(): void
    {
        $this->assertProblem("content_types.article.path_structure: the map must include the site's default language [en]", $this->config(['content_types.article.path_structure' => ['es' => 'articulos/{alias}']]));
    }

    public function test_a_path_structure_map_must_stay_within_the_sources_languages(): void
    {
        $config = $this->config([
            'sources.default.localization.languages' => ['en', 'es'],
            'content_types.article.path_structure' => ['en' => 'articles/{alias}', 'pt-br' => 'artigos/{alias}'],
        ]);

        $this->assertProblem('content_types.article.path_structure.pt-br: [pt-br] is not a language this content type is served in', $config);
    }

    public function test_every_entry_of_a_path_structure_map_is_parsed(): void
    {
        $this->assertLoadError('content_types.article.path_structure.es: [articulos/{alias}/x] must contain', $this->config(['content_types.article.path_structure' => ['en' => 'articles/{alias}', 'es' => 'articulos/{alias}/x']]));
    }

    public function test_a_path_structure_entry_must_keep_the_default_shape(): void
    {
        $this->assertProblem('content_types.article.path_structure.es: [articulos/extra/{alias}] must have the same segment count', $this->config(['content_types.article.path_structure' => ['en' => 'articles/{alias}', 'es' => 'articulos/extra/{alias}']]));
        $this->assertProblem('content_types.article.path_structure.es:', $this->config(['content_types.article.path_structure' => ['en' => 'articles/{alias}', 'es' => '{topic}/{alias}']]));
    }

    public function test_a_path_structure_entry_cannot_start_with_a_non_default_language(): void
    {
        $this->assertProblem('content_types.article.path_structure.pt-br: starts with [es]', $this->config(['content_types.article.path_structure' => ['en' => 'articles/{alias}', 'pt-br' => 'es/{alias}']]));
    }

    public function test_structures_collide_within_a_language_group_only(): void
    {
        $config = $this->config([
            'content_types.article.path_structure' => ['en' => 'articles/{alias}', 'es' => 'notas/{alias}'],
            'content_types.page.localization' => true,
            'content_types.page.role' => 'primary',
            'content_types.page.routes' => [],
            'content_types.page.path_structure' => ['en' => 'pages/{alias}', 'es' => 'notas/{alias}'],
        ]);

        $this->assertProblem('content_types.page.path_structure.es: [notas/{alias}] matches the same URLs as [article]', $config);
        $this->assertSame([], array_filter($this->problems($config), fn (string $p): bool => str_contains($p, '.path_structure: [')));
    }

    // Validator: route-segment collisions

    public function test_a_path_structure_cannot_start_with_a_non_default_language(): void
    {
        $this->assertProblem('content_types.article.path_structure: starts with [es]', $this->config(['content_types.article.path_structure' => 'es/{alias}']));
    }

    public function test_an_alias_prefix_cannot_start_with_a_non_default_language(): void
    {
        $this->assertProblem('content_types.article.alias_prefix: starts with [pt-br]', $this->config(['content_types.article.alias_prefix' => 'pt-br/articles']));
    }

    public function test_a_listing_path_cannot_start_with_a_non_default_language(): void
    {
        $this->assertProblem('content_types.article.listing.path: starts with [es]', $this->config(['content_types.article.listing.path' => '/es']));
    }

    public function test_a_page_route_cannot_start_with_a_non_default_language(): void
    {
        $this->assertProblem('content_types.page.routes.about: starts with [es]', $this->config(['content_types.page.routes.about' => '/es/about']));
        $this->assertProblem('content_types.page.routes.about: starts with [es]', $this->config(['content_types.page.localization' => true, 'content_types.page.routes.about' => ['en' => '/about', 'es' => '/es']]));
    }

    public function test_the_default_language_code_is_not_a_collision(): void
    {
        $this->assertSame([], $this->problems($this->config(['content_types.article.listing.path' => '/en'])));
    }

    public function test_a_literal_that_only_contains_a_code_is_not_a_collision(): void
    {
        $this->assertSame([], $this->problems($this->config(['content_types.article.listing.path' => '/essays', 'content_types.article.path_structure' => 'esp/{alias}'])));
    }

    public function test_without_a_localized_type_no_code_is_reserved(): void
    {
        $this->assertSame([], $this->problems($this->config(['content_types.article.localization' => false, 'content_types.article.listing.path' => '/es'])));
    }

    // Single reader (ADR 0003)

    public function test_only_the_factory_reads_the_localization_config(): void
    {
        $readers = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__.'/../../src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && preg_match('/config\(\s*[\'"]drupal\.localization/', (string) file_get_contents($file->getPathname())) === 1) {
                $readers[] = $file->getFilename();
            }
        }

        $this->assertSame([], $readers);
    }
}
