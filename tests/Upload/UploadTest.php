<?php

namespace Proteo\DrupalBackend\Tests\Upload;

use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Proteo\DrupalBackend\Descriptor\DescriptorFactory;
use Proteo\DrupalBackend\Exceptions\Unauthorised;
use Proteo\DrupalBackend\Tests\TestCase;
use Proteo\DrupalBackend\Upload\Attributes\Destination;
use Proteo\DrupalBackend\Upload\Attributes\Resource;
use Proteo\DrupalBackend\Upload\DestinationManager;
use Proteo\DrupalBackend\Upload\Fields\File;
use Proteo\DrupalBackend\Upload\Fields\Files;
use Proteo\DrupalBackend\Upload\Fields\Formatted;
use Proteo\DrupalBackend\Upload\Fields\Text;
use Proteo\DrupalBackend\Upload\Upload;

#[Destination('submissions')]
#[Resource(type: 'node--submission')]
class ExampleUpload extends Upload
{
    protected function fields(): array
    {
        return [
            'name' => new Text('title'),
            'bio' => new Formatted('basic_html', 'field_bio'),
            'photo' => new File('field_photo'),
            'docs' => new Files('field_docs'),
        ];
    }

    protected function attributes(array $input): array
    {
        return [...parent::attributes($input), 'field_source' => 'web'];
    }
}

class UnconfiguredUpload extends Upload
{
    protected function fields(): array
    {
        return [];
    }
}

class UploadTest extends TestCase
{
    private function upload(string $class = ExampleUpload::class): Upload
    {
        $config = require __DIR__.'/../Fixtures/article.php';
        $config['destinations']['submissions'] = ['source' => 'default', 'auth' => ['username' => 'u', 'password' => 'p']];

        return new $class(new DestinationManager((new DescriptorFactory)->make($config)));
    }

    /**
     * Echoes the POSTed resource id back, and numbers the stored files.
     */
    private function fakeDrupal(): void
    {
        $files = 0;

        Http::fake(function (Request $request) use (&$files) {
            if ($request->header('Content-Type') === ['application/octet-stream']) {
                return Http::response(['data' => ['id' => 'file-'.++$files]], 201);
            }

            $id = $request->data()['data']['id'];

            return Http::response(['data' => ['id' => $id, 'links' => ['self' => ['href' => "https://drupal.test/jsonapi/node/submission/$id"]]]], 201);
        });
    }

    public function test_files_are_stored_first_and_the_resource_created_last_with_a_client_uuid(): void
    {
        $this->fakeDrupal();

        $created = $this->upload()->send([
            'name' => 'Ada',
            'bio' => '<p>Hi</p>',
            'photo' => UploadedFile::fake()->image('me.jpg'),
            'docs' => [UploadedFile::fake()->create('a.pdf', 1), UploadedFile::fake()->create('b.pdf', 1)],
            '_token' => 'ignored',
        ]);

        $urls = [];
        Http::assertSent(function (Request $r) use (&$urls): bool {
            $urls[] = $r->url();

            return true;
        });
        $this->assertSame([
            'https://drupal.test/jsonapi/node/submission/field_photo',
            'https://drupal.test/jsonapi/node/submission/field_docs',
            'https://drupal.test/jsonapi/node/submission/field_docs',
            'https://drupal.test/jsonapi/node/submission',
        ], array_map(fn (string $url): string => preg_replace('#^https?://[^/]+#', 'https://drupal.test', $url), $urls));

        Http::assertSent(function (Request $r) use ($created): bool {
            $data = $r->data()['data'] ?? null;

            return $data !== null
                && $data['id'] === $created->uuid
                && $data['attributes'] === ['title' => 'Ada', 'field_bio' => ['value' => '<p>Hi</p>', 'format' => 'basic_html'], 'field_source' => 'web']
                && $data['relationships']['field_photo']['data'] === ['type' => 'file--file', 'id' => 'file-1']
                && array_column($data['relationships']['field_docs']['data'], 'id') === ['file-2', 'file-3'];
        });
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $created->uuid);
        $this->assertSame("https://drupal.test/jsonapi/node/submission/$created->uuid", $created->url);
    }

    public function test_the_stored_file_carries_its_name_and_bytes(): void
    {
        $this->fakeDrupal();

        $this->upload()->send(['photo' => UploadedFile::fake()->createWithContent('note.txt', 'HELLO')]);

        Http::assertSent(fn (Request $r): bool => $r->header('Content-Disposition') === ['file; filename="note.txt"'] && $r->body() === 'HELLO');
    }

    public function test_without_files_only_the_resource_is_posted(): void
    {
        $this->fakeDrupal();

        $this->upload()->send(['name' => 'Ada']);

        Http::assertSentCount(1);
    }

    public function test_the_url_falls_back_to_the_resource_path_without_a_link(): void
    {
        Http::fake(fn (Request $r) => Http::response(['data' => ['id' => $r->data()['data']['id']]], 201));

        $created = $this->upload()->send(['name' => 'Ada']);

        $this->assertStringEndsWith("/jsonapi/node/submission/$created->uuid", $created->url);
    }

    public function test_a_file_input_that_is_not_an_uploaded_file_is_refused_before_anything_is_created(): void
    {
        $this->fakeDrupal();

        try {
            $this->upload()->send(['name' => 'Ada', 'photo' => 'not-a-file']);
            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    public function test_a_class_without_its_attributes_says_so(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('needs a #[Resource] attribute');

        $this->upload(UnconfiguredUpload::class)->send([]);
    }

    public function test_drupals_rejection_reaches_the_form_under_the_input_fields(): void
    {
        Http::fake(['*' => Http::response(['errors' => [
            ['detail' => 'title: Too short.', 'source' => ['pointer' => '/data/attributes/title']],
            ['detail' => 'Something general.'],
        ]], 422)]);

        try {
            $this->upload()->send(['name' => 'A']);
            $this->fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame(['name' => ['Too short.'], 'upload' => ['Something general.']], $e->errors());
        }
    }

    public function test_unmapped_detail_stays_out_of_the_form_in_production(): void
    {
        $this->app['env'] = 'production';
        Log::spy();
        Http::fake(['*' => Http::response(['errors' => [['detail' => 'Internal rule X.']]], 422)]);

        try {
            $this->upload()->send(['name' => 'A']);
            $this->fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame(['upload' => ['The submission could not be accepted.']], $e->errors());
            Log::shouldHaveReceived('warning')->once();
        }
    }

    public function test_a_rejected_file_names_its_input_field_and_stops_the_upload(): void
    {
        Http::fake(['*' => Http::response(['errors' => [['detail' => 'Only pdf allowed.']]], 422)]);

        try {
            $this->upload()->send(['photo' => UploadedFile::fake()->image('me.jpg'), 'docs' => [UploadedFile::fake()->create('a.pdf', 1)]]);
            $this->fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame(['photo' => ['Only pdf allowed.']], $e->errors());
            Http::assertSentCount(1);
        }
    }

    public function test_other_failures_propagate_unchanged(): void
    {
        Http::fake(['*' => Http::response('', 401)]);

        $this->expectException(Unauthorised::class);

        $this->upload()->send(['name' => 'Ada']);
    }
}
