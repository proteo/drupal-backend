<?php

namespace Proteo\DrupalBackend\Tests\Upload;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Proteo\DrupalBackend\Client\DrupalClient;
use Proteo\DrupalBackend\Descriptor\DestinationAuth;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;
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

    public function test_a_2xx_without_an_id_is_a_bad_response(): void
    {
        Http::fake(['*' => Http::response(['data' => []], 201)]);

        $this->expectException(DrupalBadResponse::class);

        $this->client()->uploadFile('node/submission', 'field_photo', 'a.jpg', 'x');
    }
}
