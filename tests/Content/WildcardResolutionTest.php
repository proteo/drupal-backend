<?php

namespace Proteo\DrupalBackend\Tests\Content;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Proteo\DrupalBackend\Cache\DrupalManager;
use Proteo\DrupalBackend\Content\ContentFetcher;
use Proteo\DrupalBackend\Content\ContentMapper;
use Proteo\DrupalBackend\Content\EntityFactory;
use Proteo\DrupalBackend\Content\Extras;
use Proteo\DrupalBackend\Content\UnboundWildcard;
use Proteo\DrupalBackend\Exceptions\DrupalNotFound;
use Proteo\DrupalBackend\Exceptions\DrupalUnavailable;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;

class WildcardResolutionTest extends DescriptorTestCase
{
    private const string POST = 'e34b1bd7-3e4a-4fd4-95e3-1eb97741f0ce';

    private const string TOPIC = '0c9a6f0e-6f0c-4a52-9d2a-3a8fa4a1a001';

    protected function setUp(): void
    {
        parent::setUp();

        config(['drupal.cache.enabled' => false, 'drupal.timeout' => 5, 'drupal.connect_timeout' => 2, 'drupal.retries' => 0, 'drupal.retry_delay_ms' => 0]);
    }

    private function fetcher(): ContentFetcher
    {
        $descriptor = $this->descriptor($this->fixture('blog'));

        return new ContentFetcher(
            new DrupalManager($descriptor),
            $descriptor,
            new ContentMapper($descriptor, new EntityFactory($descriptor), 'https://app.test'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function translated(string $resource, string $uuid, string $name, string $bundle): array
    {
        return [
            'jsonapi' => ['individual' => "https://blog.test/jsonapi/$name/$bundle/$uuid", 'resourceName' => "$name--$bundle"],
            'entity' => ['bundle' => $bundle],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $included
     * @return array<string, mixed>
     */
    private function postDocument(array $included = []): array
    {
        return ['data' => ['type' => 'node--post', 'id' => self::POST, 'attributes' => ['title' => 'A post', 'path' => '/current-conjuncture/a-post']], 'included' => $included];
    }

    /**
     * @return array<string, mixed>
     */
    private function topic(string $name): array
    {
        return ['type' => 'taxonomy_term--topic', 'id' => self::TOPIC, 'attributes' => ['name' => $name, 'path' => '/topics/'.Str::slug($name)]];
    }

    /**
     * @return list<string>
     */
    private function requested(): array
    {
        return Http::recorded()->map(fn (array $pair): string => (string) parse_url($pair[0]->url(), PHP_URL_PATH).'?'.parse_url($pair[0]->url(), PHP_URL_QUERY))->all();
    }

    private function fakeMain(array $included = [], array $more = []): void
    {
        Http::fake($more + [
            '*translate-path?path=/*/a-post*' => Http::response($this->translated('post', self::POST, 'node', 'post')),
            '*/node/post/*' => Http::response($this->postDocument($included)),
        ]);
    }

    public function test_a_wildcard_value_is_part_of_the_drupal_path(): void
    {
        $this->fakeMain([$this->topic('Current Conjuncture')]);

        $this->fetcher()->item('post', 'a-post', ['topic' => 'current-conjuncture']);

        $this->assertStringContainsString('path=/current-conjuncture/a-post', $this->requested()[0]);
    }

    public function test_an_included_resource_is_matched_by_title_slug_without_a_request(): void
    {
        $other = $this->topic('Other');
        $other['id'] = 'other-id';
        $this->fakeMain([$this->topic('Current Conjuncture'), $other]);

        $post = $this->fetcher()->item('post', 'a-post', ['topic' => 'current-conjuncture']);

        $this->assertSame('Current Conjuncture', $post->bound('topic')->name);
        $this->assertCount(2, $this->requested());
    }

    public function test_the_title_is_html_decoded_before_slugging(): void
    {
        $this->fakeMain([$this->topic('Arts &amp; Letters')]);

        $post = $this->fetcher()->item('post', 'a-post', ['topic' => 'arts-letters']);

        $this->assertSame('Arts &amp; Letters', $post->bound('topic')->name);
        $this->assertCount(2, $this->requested());
    }

    public function test_a_miss_is_fetched_by_the_bound_types_alias(): void
    {
        $this->fakeMain([], [
            '*/router/translate-path?path=/topics/current-conjuncture*' => Http::response($this->translated('topic', self::TOPIC, 'taxonomy_term', 'topic')),
            '*/taxonomy_term/topic/*' => Http::response(['data' => $this->topic('Current Conjuncture')]),
        ]);

        $post = $this->fetcher()->item('post', 'a-post', ['topic' => 'current-conjuncture']);

        $this->assertSame('Current Conjuncture', $post->bound('topic')->name);
        $this->assertContains('/router/translate-path?path=/topics/current-conjuncture', $this->requested());
    }

    public function test_an_ambiguous_slug_falls_back_to_the_fetch(): void
    {
        $other = $this->topic('Current  Conjuncture');
        $other['id'] = 'another-id';
        $this->fakeMain([$this->topic('Current Conjuncture'), $other], [
            '*/router/translate-path?path=/topics/current-conjuncture*' => Http::response($this->translated('topic', self::TOPIC, 'taxonomy_term', 'topic')),
            '*/taxonomy_term/topic/*' => Http::response(['data' => $this->topic('Fetched')]),
        ]);

        $post = $this->fetcher()->item('post', 'a-post', ['topic' => 'current-conjuncture']);

        $this->assertSame('Fetched', $post->bound('topic')->name);
    }

    public function test_a_resource_of_another_bundle_is_not_found(): void
    {
        $this->fakeMain([], [
            '*/router/translate-path?path=/topics/current-conjuncture*' => Http::response($this->translated('x', self::TOPIC, 'node', 'series')),
        ]);

        $this->expectException(DrupalNotFound::class);

        $this->fetcher()->item('post', 'a-post', ['topic' => 'current-conjuncture']);
    }

    public function test_an_unresolved_alias_is_not_found(): void
    {
        $this->fakeMain([], ['*/router/translate-path?path=/topics/nope*' => Http::response('', 404)]);

        $this->expectException(DrupalNotFound::class);

        $this->fetcher()->item('post', 'a-post', ['topic' => 'nope']);
    }

    public function test_a_bad_response_for_a_bound_resource_is_not_found(): void
    {
        $this->fakeMain([], [
            '*/router/translate-path?path=/topics/current-conjuncture*' => Http::response($this->translated('topic', self::TOPIC, 'taxonomy_term', 'topic')),
            '*/taxonomy_term/topic/*' => Http::response(['data' => ['type' => 'taxonomy_term--topic', 'id' => self::TOPIC, 'attributes' => ['path' => '/topics/x']]]),
        ]);

        $this->expectException(DrupalNotFound::class);

        $this->fetcher()->item('post', 'a-post', ['topic' => 'current-conjuncture']);
    }

    public function test_an_unavailable_backend_stays_unavailable(): void
    {
        $this->fakeMain([], ['*/router/translate-path?path=/topics/current-conjuncture*' => Http::response('', 503)]);

        $this->expectException(DrupalUnavailable::class);

        $this->fetcher()->item('post', 'a-post', ['topic' => 'current-conjuncture']);
    }

    public function test_a_missing_wildcard_value_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->fetcher()->item('post', 'a-post');
    }

    public function test_a_bound_target_on_another_source_is_fetched_from_it(): void
    {
        Http::fake([
            'blog.test/*router*' => Http::response($this->translated('report', self::POST, 'node', 'report')),
            'blog.test/*' => Http::response(['data' => ['type' => 'node--report', 'id' => self::POST, 'attributes' => ['title' => 'Q1', 'path' => '/reports/acme/q1']]]),
            'archive.test/*router*' => Http::response($this->translated('partner', self::TOPIC, 'taxonomy_term', 'partner')),
            'archive.test/*' => Http::response(['data' => ['type' => 'taxonomy_term--partner', 'id' => self::TOPIC, 'attributes' => ['name' => 'Acme', 'path' => '/partners/acme']]]),
        ]);

        $report = $this->fetcher()->item('report', 'q1', ['partner' => 'acme']);

        $this->assertSame('Acme', $report->bound('partner')->name);
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://archive.test/') && str_contains($request->url(), 'path=/partners/acme'));
    }

    public function test_bound_entities_are_plain_and_unbound_reads_throw(): void
    {
        $this->fakeMain([$this->topic('Current Conjuncture')]);
        $post = $this->fetcher()->item('post', 'a-post', ['topic' => 'current-conjuncture']);

        $this->assertFalse($post->bound('topic')->has('topic'));

        $unbound = (new EntityFactory($this->descriptor($this->fixture('blog'))))->make('post', 'x', '/php/x', ['title' => 'X']);

        $this->assertFalse($unbound->has('topic'));
        $this->assertFalse(isset($unbound->topic));
        $this->expectException(UnboundWildcard::class);

        $unbound->bound('topic');
    }

    public function test_bound_refuses_a_name_that_is_not_a_wildcard(): void
    {
        $this->fakeMain([$this->topic('Current Conjuncture')]);
        $post = $this->fetcher()->item('post', 'a-post', ['topic' => 'current-conjuncture']);

        $this->expectException(UnboundWildcard::class);

        $post->bound('title');
    }

    public function test_a_wildcard_may_share_its_name_with_a_relation_which_keeps_the_name(): void
    {
        $config = $this->fixture('blog');
        $config['content_types']['post']['relations']['topic'] = ['to' => 'topic', 'via' => 'field_topic', 'many' => true];
        $descriptor = $this->descriptor($config);
        $topic = (new EntityFactory($descriptor))->make('topic', 't1', '/topics/other', ['name' => 'Other']);
        $bound = (new EntityFactory($descriptor))->make('topic', 't2', '/topics/bound', ['name' => 'Bound']);
        $extras = new Extras;
        $post = (new EntityFactory($descriptor))->make('post', 'p', '/php/p', ['title' => 'P', 'topic' => [$topic]], $extras);
        $extras->bind('post', 'p', ['topic' => $bound]);

        $this->assertSame([$topic], $post->topic);
        $this->assertSame($bound, $post->bound('topic'));
    }
}
