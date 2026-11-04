<?php

namespace Proteo\DrupalBackend\Tests\Upload;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Descriptor\DescriptorFactory;
use Proteo\DrupalBackend\Testing\FakesDrupalUploads;
use Proteo\DrupalBackend\Tests\TestCase;
use Proteo\DrupalBackend\Upload\Attributes\Destination;
use Proteo\DrupalBackend\Upload\Attributes\Resource;
use Proteo\DrupalBackend\Upload\DestinationClient;
use Proteo\DrupalBackend\Upload\DestinationManager;
use Proteo\DrupalBackend\Upload\DestinationWriter;
use Proteo\DrupalBackend\Upload\Fields\Text;
use Proteo\DrupalBackend\Upload\Upload;

#[Destination('submissions')]
#[Resource(type: 'node--submission')]
class WriterUpload extends Upload
{
    protected function fields(): array
    {
        return ['name' => new Text('title')];
    }
}

/**
 * The HTTP client and the recorder are two adapters of one seam: an Upload cannot tell them apart.
 */
class DestinationWriterTest extends TestCase
{
    use FakesDrupalUploads;

    private function descriptor(): Descriptor
    {
        $config = require __DIR__.'/../Fixtures/article.php';
        $config['destinations']['submissions'] = ['source' => 'default', 'auth' => ['username' => 'u', 'password' => 'p']];

        return (new DescriptorFactory)->make($config);
    }

    public function test_both_adapters_are_destination_writers(): void
    {
        $this->assertContains(DestinationWriter::class, class_implements(DestinationClient::class));
        $this->assertInstanceOf(DestinationWriter::class, (new DestinationManager($this->descriptor()))->client('submissions'));

        $this->app->instance(Descriptor::class, $this->descriptor());
        $this->fakeUploads();
        $this->assertInstanceOf(DestinationWriter::class, $this->app->make(DestinationManager::class)->client('submissions'));
    }

    public function test_an_upload_gets_the_same_created_shape_from_either_adapter(): void
    {
        $descriptor = $this->descriptor();
        $this->app->instance(Descriptor::class, $descriptor);

        Http::fake(fn (Request $request) => Http::response(['data' => ['id' => $request->data()['data']['id']]], 201));
        $real = (new WriterUpload(new DestinationManager($descriptor)))->send(['name' => 'Ada']);

        $this->fakeUploads();
        $recorded = $this->app->make(WriterUpload::class)->send(['name' => 'Ada']);

        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $real->uuid);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $recorded->uuid);
        $this->assertSame(
            preg_replace('/[0-9a-f-]{36}$/', '{uuid}', $real->url),
            preg_replace('/[0-9a-f-]{36}$/', '{uuid}', $recorded->url),
        );
    }
}
