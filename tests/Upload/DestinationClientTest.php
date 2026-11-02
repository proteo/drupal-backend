<?php

namespace Proteo\DrupalBackend\Tests\Upload;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Proteo\DrupalBackend\Client\DrupalClient;
use Proteo\DrupalBackend\Descriptor\DestinationAuth;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;
use Proteo\DrupalBackend\Exceptions\DrupalNotFound;
use Proteo\DrupalBackend\Exceptions\DrupalUnavailable;
use Proteo\DrupalBackend\Tests\TestCase;
use Proteo\DrupalBackend\Upload\DestinationClient;

class DestinationClientTest extends TestCase
{
    private function client(): DestinationClient
    {
        $auth = new DestinationAuth(username: 'uploader', password: 's3cret');

        return new DestinationClient(
            'submissions',
            'https://drupal.test',
            '/jsonapi',
            $auth,
            new DrupalClient('https://drupal.test', '/jsonapi', retries: 0, auth: $auth),
        );
    }

    private function expectedAuthorization(): string
    {
        return 'Basic '.base64_encode('uploader:s3cret');
    }

    public function test_a_file_is_posted_as_an_octet_stream_and_its_uuid_returned(): void
    {
        Http::fake(['*' => Http::response(['data' => ['id' => 'file-uuid']], 201)]);

        $uuid = $this->client()->uploadFile('node/submission', 'field_photo', 'my "photo".jpg', 'BYTES');

        $this->assertSame('file-uuid', $uuid);
        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST'
            && $r->url() === 'https://drupal.test/jsonapi/node/submission/field_photo'
            && $r->header('Content-Type') === ['application/octet-stream']
            && $r->header('Content-Disposition') === ['file; filename="my _photo_.jpg"']
            && $r->header('Accept') === ['application/vnd.api+json']
            && $r->header('Authorization') === [$this->expectedAuthorization()]
            && $r->body() === 'BYTES');
    }

    public function test_a_resource_is_posted_as_json_api(): void
    {
        $document = ['data' => ['type' => 'node--submission', 'id' => 'node-uuid', 'attributes' => ['title' => 'Hi']]];
        Http::fake(['*' => Http::response($document, 201)]);

        $created = $this->client()->createResource('node/submission', $document);

        $this->assertSame($document, $created);
        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://drupal.test/jsonapi/node/submission'
            && $r->header('Content-Type') === ['application/vnd.api+json']
            && $r->header('Authorization') === [$this->expectedAuthorization()]
            && json_decode($r->body(), true) === $document);
    }

    public function test_reads_carry_the_credentials_too(): void
    {
        Http::fake(['*' => Http::response(['data' => ['id' => 'node-uuid']])]);

        $this->client()->item('node/submission', 'node-uuid');

        Http::assertSent(fn (Request $r): bool => $r->method() === 'GET' && $r->header('Authorization') === [$this->expectedAuthorization()]);
    }

    public function test_a_post_is_never_retried(): void
    {
        Http::fake(['*' => Http::response('', 503)]);

        try {
            $this->client()->createResource('node/submission', ['data' => []]);
            $this->fail('Expected DrupalUnavailable.');
        } catch (DrupalUnavailable) {
            Http::assertSentCount(1);
        }
    }

    public function test_a_2xx_without_an_id_is_a_bad_response(): void
    {
        Http::fake(['*' => Http::response(['data' => []], 201)]);

        $this->expectException(DrupalBadResponse::class);

        $this->client()->uploadFile('node/submission', 'field_photo', 'a.jpg', 'x');
    }

    public function test_failure_context_has_the_drupal_errors_but_no_credentials(): void
    {
        Http::fake(['*' => Http::response(['errors' => [['status' => '422', 'detail' => 'Bad title']]], 422)]);

        try {
            $this->client()->createResource('node/submission', ['data' => ['attributes' => ['title' => 'SECRET TEXT']]]);
            $this->fail('Expected DrupalBadResponse.');
        } catch (DrupalBadResponse $e) {
            $this->assertSame('Bad title', $e->context()['errors'][0]['detail']);
            $this->assertSame('submissions', $e->context()['destination']);
            $this->assertStringNotContainsString('s3cret', json_encode($e->context()));
            $this->assertStringNotContainsString('SECRET TEXT', json_encode($e->context()));
        }
    }

    public function test_read_only_mode_and_connection_errors_are_unavailable(): void
    {
        Http::fake(['*' => Http::response('', 405)]);

        try {
            $this->client()->createResource('node/submission', ['data' => []]);
            $this->fail('Expected DrupalUnavailable.');
        } catch (DrupalUnavailable $e) {
            $this->assertSame(405, $e->context()['status']);
        }

        Http::fake(['*' => fn () => throw new ConnectionException('timed out')]);
        $this->expectException(DrupalUnavailable::class);

        $this->client()->createResource('node/submission', ['data' => []]);
    }

    public function test_a_reconciling_read_of_a_missing_resource_is_not_found(): void
    {
        Http::fake(['*' => Http::response('', 404)]);

        $this->expectException(DrupalNotFound::class);

        $this->client()->item('node/submission', 'node-uuid');
    }
}
