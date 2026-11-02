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
}
