<?php

namespace Proteo\DrupalBackend\Testing;

use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Testing\Uploads\FakeDestinationManager;
use Proteo\DrupalBackend\Upload\DestinationManager;

/**
 * Swaps the Destination clients for a recorder, so a test asserts on what an Upload would have sent.
 * Nothing goes over HTTP; the real Upload and payload builder still run.
 *
 * ```php
 * $uploads = $this->fakeUploads();
 * $this->post(route('submit'), $data);
 * $uploads->assertSent(SubmissionUpload::class, fn (SentUpload $sent) => $sent->attributes['title'] === 'Ada');
 * ```
 */
trait FakesDrupalUploads
{
    protected function fakeUploads(): UploadsFake
    {
        $manager = new FakeDestinationManager(app(Descriptor::class));
        $this->app->instance(DestinationManager::class, $manager);

        return new UploadsFake($manager->fake);
    }
}
