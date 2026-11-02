<?php

namespace Proteo\DrupalBackend\Tests\Upload;

use Carbon\CarbonInterval;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Proteo\DrupalBackend\Client\DrupalClient;
use Proteo\DrupalBackend\Descriptor\DestinationAuth;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;
use Proteo\DrupalBackend\Exceptions\DrupalException;
use Proteo\DrupalBackend\Exceptions\DrupalUnavailable;
use Proteo\DrupalBackend\Exceptions\Rejected;
use Proteo\DrupalBackend\Exceptions\Unauthorised;
use Proteo\DrupalBackend\Tests\TestCase;
use Proteo\DrupalBackend\Upload\DestinationClient;

class DestinationLifecycleTest extends TestCase
{
    private const UUID = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
    }

    private function client(): DestinationClient
    {
        $auth = new DestinationAuth(username: 'uploader', password: 's3cret');

        return new DestinationClient('submissions', 'https://drupal.test', '/jsonapi', $auth, new DrupalClient('https://drupal.test', '/jsonapi', retries: 0, auth: $auth));
    }

    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        return ['data' => ['type' => 'node--submission', 'id' => self::UUID, 'attributes' => ['title' => 'Hi']]];
    }

    /**
     * @param  array<int, mixed>  $post  What the resource POST answers.
     * @param  mixed  $get  What the read-back answers.
     */
    private function fakeNode(mixed $post, mixed $get = null): void
    {
        Http::fake(fn (Request $r) => $r->method() === 'POST' ? $post : ($get ?? Http::response('', 500)));
    }

    private function create(): array
    {
        return $this->client()->createResource('node/submission', $this->document());
    }

    private function methods(): array
    {
        return Http::recorded()->map(fn (array $pair): string => $pair[0]->method())->all();
    }

    public function test_a_file_is_retried_on_transient_failures_with_a_capped_retry_after(): void
    {
        Http::fake(['*' => Http::sequence()->push('', 503, ['Retry-After' => '120'])->push('', 500)->push(['data' => ['id' => 'file-1']], 201)]);

        $uuid = $this->client()->uploadFile('node/submission', 'field_photo', 'a.jpg', 'x');

        $this->assertSame('file-1', $uuid);
        Http::assertSentCount(3);
        Sleep::assertSleptTimes(2);
        Sleep::assertSlept(fn (CarbonInterval $d): bool => (int) $d->totalMilliseconds === 5000, 1);
        Sleep::assertSlept(fn (CarbonInterval $d): bool => (int) $d->totalMilliseconds === DestinationClient::RETRY_DELAY_MS, 1);
    }

    public function test_a_file_retried_after_a_connection_error_gives_up_after_three_attempts(): void
    {
        $attempts = 0;
        Http::fake(['*' => function () use (&$attempts): never {
            $attempts++;

            throw new ConnectionException('timed out');
        }]);

        try {
            $this->client()->uploadFile('node/submission', 'field_photo', 'a.jpg', 'x');
            $this->fail('Expected DrupalUnavailable.');
        } catch (DrupalUnavailable $e) {
            $this->assertSame(3, $e->context()['attempts']);
            $this->assertSame(3, $attempts);
        }
    }

    public function test_a_string_body_is_sent_whole_on_every_attempt(): void
    {
        $bodies = [];
        $answers = [Http::response('', 500), Http::response(['data' => ['id' => 'file-1']], 201)];
        Http::fake(function (Request $r) use (&$bodies, &$answers) {
            $bodies[] = $r->body();

            return array_shift($answers);
        });

        $this->client()->uploadFile('node/submission', 'field_photo', 'a.jpg', 'BYTES');

        $this->assertSame(['BYTES', 'BYTES'], $bodies);
    }

    public function test_a_stream_body_is_sent_whole_on_every_attempt(): void
    {
        $bodies = [];
        $answers = [Http::response('', 500), Http::response(['data' => ['id' => 'file-1']], 201)];
        Http::fake(function (Request $r) use (&$bodies, &$answers) {
            $bodies[] = $r->body();

            return array_shift($answers);
        });

        $this->client()->uploadFile('node/submission', 'field_photo', 'a.jpg', Utils::streamFor('BYTES'));

        $this->assertSame(['BYTES', 'BYTES'], $bodies);
    }

    public function test_a_file_is_never_retried_on_a_client_error(): void
    {
        Http::fake(['*' => Http::response(['errors' => [['status' => '422', 'detail' => 'Only jpg allowed.']]], 422)]);

        try {
            $this->client()->uploadFile('node/submission', 'field_photo', 'a.exe', 'x');
            $this->fail('Expected Rejected.');
        } catch (Rejected $e) {
            // A 422 that names no field is about the field the file went to.
            $this->assertSame(['field_photo' => ['Only jpg allowed.']], $e->messages);
            Http::assertSentCount(1);
        }
    }

    /**
     * @return array<string, array{int, class-string<DrupalException>}>
     */
    public static function unreconciledFailures(): array
    {
        return [
            '401' => [401, Unauthorised::class],
            '403' => [403, Unauthorised::class],
            '422' => [422, Rejected::class],
            '405 read-only mode' => [405, DrupalUnavailable::class],
            '429' => [429, DrupalUnavailable::class],
            '400' => [400, DrupalBadResponse::class],
        ];
    }

    /**
     * @param  class-string<DrupalException>  $exception
     */
    #[DataProvider('unreconciledFailures')]
    public function test_a_refused_resource_post_is_neither_retried_nor_read_back(int $status, string $exception): void
    {
        $this->fakeNode(Http::response(['errors' => [['detail' => 'No.']]], $status));

        $this->expectException($exception);

        try {
            $this->create();
        } finally {
            $this->assertSame(['POST'], $this->methods());
        }
    }

    public function test_the_validation_messages_are_keyed_by_field_without_drupals_prefix(): void
    {
        $this->fakeNode(Http::response(['errors' => [
            ['detail' => 'title: This value should not be null.', 'source' => ['pointer' => '/data/attributes/title']],
            ['detail' => 'field_bio.value: Too long.', 'source' => ['pointer' => '/data/attributes/field_bio/value']],
            ['detail' => 'Something general.'],
        ]], 422));

        try {
            $this->create();
            $this->fail('Expected Rejected.');
        } catch (Rejected $e) {
            $this->assertSame([
                'title' => ['This value should not be null.'],
                'field_bio' => ['field_bio.value: Too long.'],
                '' => ['Something general.'],
            ], $e->messages);
        }
    }

    public function test_a_resource_post_that_may_have_succeeded_is_read_back_and_returned(): void
    {
        $this->fakeNode(Http::response('', 503), Http::response($this->document()));

        $this->assertSame($this->document(), $this->create());
        $this->assertSame(['POST', 'GET'], $this->methods());
    }

    public function test_a_connection_error_or_taken_uuid_is_read_back_too(): void
    {
        $this->fakeNode(fn () => throw new ConnectionException('timed out'), Http::response($this->document()));
        $this->assertSame($this->document(), $this->create());

        $this->fakeNode(Http::response('', 409), Http::response($this->document()));
        $this->assertSame($this->document(), $this->create());
    }

    public function test_nothing_found_on_read_back_means_nothing_was_created(): void
    {
        $this->fakeNode(Http::response('', 500), Http::response('', 404));

        try {
            $this->create();
            $this->fail('Expected DrupalUnavailable.');
        } catch (DrupalUnavailable $e) {
            $this->assertSame(self::UUID, $e->context()['uuid']);
            $this->assertSame('not created', $e->context()['reason']);
        }
    }

    public function test_a_forbidden_read_back_leaves_the_outcome_unknown_and_unauthorised(): void
    {
        $this->fakeNode(Http::response('', 500), Http::response('', 403));

        $this->expectException(Unauthorised::class);

        $this->create();
    }

    public function test_a_failed_read_back_is_unavailable_with_the_uuid_logged(): void
    {
        $this->fakeNode(Http::response('', 500), Http::response('', 500));

        try {
            $this->create();
            $this->fail('Expected DrupalUnavailable.');
        } catch (DrupalUnavailable $e) {
            $this->assertSame(self::UUID, $e->context()['uuid']);
            $this->assertSame('outcome unknown', $e->context()['reason']);
        }
    }

    public function test_a_resource_post_is_sent_once_even_when_it_keeps_failing(): void
    {
        $this->fakeNode(Http::response('', 503), Http::response('', 404));

        try {
            $this->create();
        } catch (DrupalUnavailable) {
            $this->assertSame(['POST', 'GET'], $this->methods());
            Sleep::assertNeverSlept();
        }
    }

    public function test_failure_context_has_drupals_errors_but_no_credentials_or_text(): void
    {
        $this->fakeNode(Http::response(['errors' => [['detail' => 'Bad title']]], 422));

        try {
            $this->client()->createResource('node/submission', ['data' => ['id' => self::UUID, 'attributes' => ['title' => 'SECRET TEXT']]]);
            $this->fail('Expected Rejected.');
        } catch (Rejected $e) {
            $logged = json_encode($e->context());

            $this->assertSame('Bad title', $e->context()['errors'][0]['detail']);
            $this->assertSame('submissions', $e->context()['destination']);
            $this->assertStringNotContainsString('s3cret', $logged);
            $this->assertStringNotContainsString('SECRET TEXT', $logged);
        }
    }
}
