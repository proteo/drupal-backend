<?php

namespace Proteo\DrupalBackend\Tests\Validation;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Tests\Descriptor\DescriptorTestCase;
use Proteo\DrupalBackend\Validation\BackendValidator;
use Proteo\DrupalBackend\Validation\CheckResult;
use Proteo\DrupalBackend\Validation\CheckStatus;
use Proteo\DrupalBackend\Validation\DestinationChecks;

class DestinationChecksTest extends DescriptorTestCase
{
    private function descriptorWith(array $destination): Descriptor
    {
        $config = $this->fixture('article');
        $config['destinations']['submissions'] = $destination;

        return $this->descriptor($config);
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(): array
    {
        return ['source' => 'default', 'auth' => ['username' => 'uploader', 'password' => 's3cret']];
    }

    /**
     * @return list<CheckResult>
     */
    private function check(?Descriptor $descriptor = null): array
    {
        $descriptor ??= $this->descriptorWith($this->entry());

        return (new DestinationChecks($descriptor))->run($descriptor->destination('submissions'));
    }

    /**
     * @param  list<CheckResult>  $results
     * @return array<string, string>
     */
    private function statuses(array $results): array
    {
        $statuses = [];
        foreach ($results as $result) {
            $statuses[$result->check] = $result->status->value;
        }

        return $statuses;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function root(array $body, int $status = 200, string $type = 'application/vnd.api+json'): void
    {
        Http::fake(['*' => Http::response(json_encode($body), $status, ['Content-Type' => $type])]);
    }

    public function test_accepted_credentials_pass_and_a_standing_warning_says_writes_are_unverified(): void
    {
        $this->root(['links' => [], 'meta' => ['links' => ['me' => ['href' => 'https://drupal.test/jsonapi/user/user/1']]]]);

        $results = $this->check();

        $this->assertSame(['JSON:API root' => 'pass', 'Credentials' => 'pass', 'Write access' => 'warn'], $this->statuses($results));
        $this->assertSame('destination:submissions', $results[0]->scope);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r): bool => $r->header('Authorization') === ['Basic '.base64_encode('uploader:s3cret')]);
    }

    public function test_credentials_drupal_treats_as_anonymous_fail(): void
    {
        $this->root(['links' => [], 'meta' => ['links' => []]]);

        $results = $this->check();

        $this->assertSame(['JSON:API root' => 'pass', 'Credentials' => 'fail'], $this->statuses($results));
        $this->assertStringContainsString('flood control', (string) $results[1]->hint);
    }

    public function test_a_wrong_path_or_a_non_json_api_answer_fails_before_credentials_are_judged(): void
    {
        $this->root([], 404);
        $this->assertSame(['JSON:API root' => 'fail'], $this->statuses($this->check()));

        Http::fake(['*' => Http::response('<html>', 200, ['Content-Type' => 'text/html'])]);
        $this->assertSame(['JSON:API root' => 'fail'], $this->statuses($this->check()));
    }

    public function test_a_connection_failure_is_one_failed_attempt_without_retries(): void
    {
        $attempts = 0;
        Http::fake(['*' => function () use (&$attempts): never {
            $attempts++;

            throw new ConnectionException('refused');
        }]);

        $this->assertSame(['JSON:API root' => 'fail'], $this->statuses($this->check()));
        $this->assertSame(1, $attempts);
    }

    public function test_blank_values_make_no_request_and_fail_once(): void
    {
        Http::fake();

        $results = $this->check($this->descriptorWith(['source' => 'default', 'auth' => ['username' => 'u', 'password' => '']]));

        $this->assertCount(1, $results);
        $this->assertSame(CheckStatus::Fail, $results[0]->status);
        $this->assertSame('descriptor incomplete: auth.password is blank', $results[0]->found);
        Http::assertNothingSent();
    }

    public function test_a_plain_run_checks_destinations_after_sources_and_naming_a_source_skips_them(): void
    {
        $descriptor = $this->descriptorWith($this->entry());
        $this->app->instance(Descriptor::class, $descriptor);
        $this->root(['links' => [], 'meta' => ['links' => ['me' => ['href' => 'x']]]]);

        $scopes = fn (?string $only): array => array_values(array_unique(array_map(
            fn (CheckResult $r): string => $r->scope,
            $this->app->make(BackendValidator::class)->validate($only),
        )));

        $this->assertContains('destination:submissions', $scopes(null));
        $this->assertNotContains('destination:submissions', $scopes('default'));
    }

    /**
     * The article fixture served in en (default), es and pt-br, with a Destination declaring languages.
     *
     * @param  array<string, mixed>  $destination
     */
    private function localizedWith(array $destination): Descriptor
    {
        $config = array_replace_recursive($this->fixture('article'), [
            'localization' => ['enabled' => true, 'languages' => ['en', 'es', 'pt-br'], 'default_language' => 'en'],
        ]);
        $config['destinations']['submissions'] = $destination;

        return $this->descriptor($config);
    }

    /**
     * An authenticated JSON:API root that answers the given status per language prefix (default 200).
     *
     * @param  array<string, int>  $statuses
     */
    private function rootsByPrefix(array $statuses = []): void
    {
        Http::fake(function (Request $request) use ($statuses) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $prefix = preg_match('#^/([a-z-]+)/jsonapi$#', $path, $match) ? $match[1] : '';

            return Http::response(json_encode(['links' => [], 'meta' => ['links' => ['me' => ['href' => 'x']]]]), $statuses[$prefix] ?? 200, ['Content-Type' => 'application/vnd.api+json']);
        });
    }

    public function test_a_destination_without_languages_is_unchanged(): void
    {
        $this->root(['links' => [], 'meta' => ['links' => ['me' => ['href' => 'x']]]]);

        $results = $this->check($this->localizedWith($this->entry() + ['localization' => false]));

        $this->assertSame(['JSON:API root' => 'pass', 'Credentials' => 'pass', 'Write access' => 'warn'], $this->statuses($results));
        $this->assertSame('create permission and read-write mode', $results[2]->expected);
        Http::assertSentCount(1);
    }

    public function test_every_declared_language_must_be_enabled_through_its_sources_prefix(): void
    {
        $this->rootsByPrefix();

        $results = $this->check($this->localizedWith($this->entry()));

        $this->assertSame(
            ['JSON:API root' => 'pass', 'Credentials' => 'pass', 'Language en' => 'pass', 'Language es' => 'pass', 'Language pt-br' => 'pass', 'Write access' => 'warn'],
            $this->statuses($results),
        );
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://cms.test/pt-br/jsonapi' && $request->header('Authorization') === ['Basic '.base64_encode('uploader:s3cret')]);
        // The default language has no prefix, so it costs no request: the root and the two prefixed ones.
        Http::assertSentCount(3);
    }

    public function test_a_declared_language_that_drupal_does_not_enable_fails(): void
    {
        $this->rootsByPrefix(['es' => 404]);

        $results = $this->check($this->localizedWith($this->entry()));
        $statuses = $this->statuses($results);

        $this->assertSame('fail', $statuses['Language es']);
        $this->assertSame('pass', $statuses['Language pt-br']);
        $failed = array_values(array_filter($results, fn (CheckResult $r): bool => $r->status === CheckStatus::Fail))[0];
        $this->assertStringContainsString('HTTP 404', $failed->found);
        $this->assertStringContainsString('destinations.submissions.localization.languages', (string) $failed->hint);
    }

    public function test_a_language_subset_is_checked_alone(): void
    {
        $this->rootsByPrefix(['es' => 404]);

        $statuses = $this->statuses($this->check($this->localizedWith($this->entry() + ['localization' => ['languages' => ['en', 'pt-br']]])));

        $this->assertArrayNotHasKey('Language es', $statuses);
        $this->assertSame('pass', $statuses['Language pt-br']);
    }

    public function test_languages_without_a_source_that_declares_them_are_only_warned_about(): void
    {
        $this->rootsByPrefix();

        $results = $this->check($this->localizedWith(['base_url' => 'https://drupal.test', 'auth' => ['username' => 'u', 'password' => 'p'], 'localization' => ['languages' => ['en', 'es']]]));
        $statuses = $this->statuses($results);

        $this->assertSame('warn', $statuses['Languages']);
        $this->assertArrayNotHasKey('Language es', $statuses);
        Http::assertSentCount(1);
    }

    public function test_the_standing_write_warning_mentions_langcode_only_for_a_destination_with_languages(): void
    {
        $this->rootsByPrefix();

        $results = $this->check($this->localizedWith($this->entry()));
        $write = array_values(array_filter($results, fn (CheckResult $r): bool => $r->check === 'Write access'))[0];

        $this->assertSame(CheckStatus::Warn, $write->status);
        $this->assertStringContainsString('`langcode`', $write->expected);
        $this->assertSame('not verified', $write->found);
    }

    public function test_a_language_whose_connection_fails_is_a_failure(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/es/')) {
                throw new ConnectionException('refused');
            }

            return Http::response(json_encode(['links' => [], 'meta' => ['links' => ['me' => ['href' => 'x']]]]), 200, ['Content-Type' => 'application/vnd.api+json']);
        });

        $this->assertSame('fail', $this->statuses($this->check($this->localizedWith($this->entry())))['Language es']);
    }
}
