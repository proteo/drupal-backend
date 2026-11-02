<?php

namespace Proteo\DrupalBackend\Tests\Testing;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\AssertionFailedError;
use Proteo\DrupalBackend\Exceptions\DrupalUnavailable;
use Proteo\DrupalBackend\Exceptions\Unauthorised;
use Proteo\DrupalBackend\Testing\FakesDrupalUploads;
use Proteo\DrupalBackend\Testing\Uploads\SentUpload;
use Proteo\DrupalBackend\Tests\TestCase;
use Proteo\DrupalBackend\Upload\Attributes\Destination;
use Proteo\DrupalBackend\Upload\Attributes\Resource;
use Proteo\DrupalBackend\Upload\Created;
use Proteo\DrupalBackend\Upload\Fields\File;
use Proteo\DrupalBackend\Upload\Fields\Files;
use Proteo\DrupalBackend\Upload\Fields\Formatted;
use Proteo\DrupalBackend\Upload\Fields\Text;
use Proteo\DrupalBackend\Upload\Upload;

#[Destination('submissions')]
#[Resource(type: 'node--submission')]
class FakedUpload extends Upload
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
}

class FakesDrupalUploadsTest extends TestCase
{
    use FakesDrupalUploads;

    protected function defineEnvironment($app): void
    {
        $config = require __DIR__.'/../Fixtures/article.php';
        $config['destinations']['submissions'] = ['source' => 'default', 'auth' => ['username' => 'u', 'password' => 'p']];
        $app['config']->set('drupal', $config);
    }

    private function send(): Created
    {
        return $this->app->make(FakedUpload::class)->send([
            'name' => 'Ada',
            'bio' => '<p>Hi</p>',
            'photo' => UploadedFile::fake()->image('me.jpg'),
            'docs' => [UploadedFile::fake()->create('a.pdf', 3), UploadedFile::fake()->create('b.pdf', 3)],
            'ignored' => 'x',
        ]);
    }

    public function test_the_real_upload_runs_and_is_recorded_without_http(): void
    {
        Http::fake();
        $uploads = $this->fakeUploads();

        $created = $this->send();

        Http::assertNothingSent();
        $uploads->assertSentCount(FakedUpload::class, 1);
        $uploads->assertFileUploaded(FakedUpload::class, 'field_photo', 'me.jpg');
        $uploads->assertFileUploaded(FakedUpload::class, 'field_docs', 'b.pdf');
        $uploads->assertSent(FakedUpload::class, fn (SentUpload $sent): bool => $sent->destination === 'submissions'
            && $sent->type === 'node--submission'
            && $sent->attributes['title'] === 'Ada'
            && $sent->attributes['field_bio'] === ['value' => '<p>Hi</p>', 'format' => 'basic_html']
            && $sent->relationships['field_photo']['data']['id'] === 'file-uuid-1'
            && $sent->relationships['field_docs']['data'][1]['id'] === 'file-uuid-3'
            && $sent->files[2]['mime'] === 'application/pdf');
        $this->assertSame($uploads->sent()[0]->relationships['field_photo']['data']['id'], 'file-uuid-1');
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $created->uuid);
        $this->assertStringEndsWith("/node/submission/$created->uuid", $created->url);
    }

    public function test_assertions_fail_when_nothing_matches(): void
    {
        $uploads = $this->fakeUploads();
        $uploads->assertNothingSent();
        $uploads->assertNotSent(FakedUpload::class);

        $this->expectException(AssertionFailedError::class);
        $uploads->assertSent(FakedUpload::class);
    }

    public function test_rejects_becomes_a_validation_error_keyed_by_input_field_and_records_nothing(): void
    {
        $uploads = $this->fakeUploads()->rejects(['name' => 'Too short', 'other' => ['Bad']]);

        try {
            $this->send();
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame(['name' => ['Too short'], 'upload' => ['Bad']], $e->errors());
        }

        $uploads->assertNothingSent();
    }

    public function test_the_other_failures_throw_the_package_exceptions(): void
    {
        $this->fakeUploads()->unauthorised();
        $this->assertThrows(fn () => $this->send(), Unauthorised::class);

        $this->fakeUploads()->unavailable();
        $this->assertThrows(fn () => $this->send(), DrupalUnavailable::class);
    }

    public function test_a_file_failure_keeps_the_resource_from_being_recorded(): void
    {
        $uploads = $this->fakeUploads()->failsOnFile('field_docs');

        $this->assertThrows(fn () => $this->send(), ValidationException::class);
        $uploads->assertNothingSent();
    }

    public function test_a_failure_scoped_to_another_class_does_not_fire(): void
    {
        $uploads = $this->fakeUploads()->unauthorised('Some\\Other\\Upload');

        $this->send();

        $uploads->assertSentCount(FakedUpload::class, 1);
    }

    public function test_returns_overrides_the_created_resource_once(): void
    {
        $uploads = $this->fakeUploads()->returns(new Created('fixed-uuid', 'https://drupal.test/jsonapi/node/submission/fixed-uuid'));

        $this->assertSame('fixed-uuid', $this->send()->uuid);
        $this->assertNotSame('fixed-uuid', $this->send()->uuid);
        $uploads->assertSentCount(FakedUpload::class, 2);
    }
}
