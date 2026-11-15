<?php

namespace Proteo\DrupalBackend\Testing;

use PHPUnit\Framework\Assert;
use Proteo\DrupalBackend\Exceptions\DrupalUnavailable;
use Proteo\DrupalBackend\Exceptions\Rejected;
use Proteo\DrupalBackend\Exceptions\Unauthorised;
use Proteo\DrupalBackend\Testing\Uploads\FakeDestinationClient;
use Proteo\DrupalBackend\Testing\Uploads\SentUpload;
use Proteo\DrupalBackend\Upload\Created;

/**
 * What a test holds after `fakeUploads()`: assertions on the recorded uploads and the failures to simulate.
 * Success is the default; a failure set here fires before anything is recorded.
 */
final class UploadsFake
{
    /** @internal */
    public function __construct(private readonly FakeDestinationClient $client) {}

    /**
     * @param  class-string  $upload
     * @param  ?callable(SentUpload): bool  $matching
     */
    public function assertSent(string $upload, ?callable $matching = null): void
    {
        Assert::assertNotEmpty(
            array_filter($this->sent($upload), $matching ?? fn (): bool => true),
            "The expected [$upload] was not sent".($matching === null ? '.' : ' with a matching payload.'),
        );
    }

    /**
     * @param  class-string  $upload
     */
    public function assertNotSent(string $upload): void
    {
        Assert::assertSame([], $this->sent($upload), "Unexpected [$upload] was sent.");
    }

    public function assertNothingSent(): void
    {
        Assert::assertSame([], $this->client->sent(), 'Uploads were sent unexpectedly.');
    }

    /**
     * @param  class-string  $upload
     */
    public function assertSentCount(string $upload, int $count): void
    {
        Assert::assertCount($count, $this->sent($upload), "Expected [$upload] to be sent $count time(s).");
    }

    /**
     * @param  class-string  $upload
     * @param  ?string  $langcode  The language sent; null asserts that none was.
     */
    public function assertSentInLanguage(string $upload, ?string $langcode): void
    {
        Assert::assertNotEmpty(
            array_filter($this->sent($upload), fn (SentUpload $sent): bool => $sent->langcode === $langcode),
            $langcode === null ? "[$upload] was not sent without a language." : "[$upload] was not sent in [$langcode].",
        );
    }

    /**
     * @param  class-string  $upload
     * @param  string  $field  The Drupal field the file went to.
     */
    public function assertFileUploaded(string $upload, string $field, string $filename): void
    {
        $uploaded = array_merge([], ...array_map(fn (SentUpload $sent): array => $sent->files, $this->sent($upload)));

        Assert::assertNotEmpty(
            array_filter($uploaded, fn (array $file): bool => $file['field'] === $field && $file['filename'] === $filename),
            "[$upload] did not upload [$filename] to [$field].",
        );
    }

    /**
     * @param  ?class-string  $upload  Every upload when null.
     * @return list<SentUpload>
     */
    public function sent(?string $upload = null): array
    {
        return array_values(array_filter($this->client->sent(), fn (SentUpload $sent): bool => $upload === null || $sent->upload === $upload));
    }

    /**
     * Drupal refuses the data (422).
     *
     * @param  array<string, string|list<string>>  $errorsByField  Messages by input field; `upload` for those about no field.
     * @param  ?class-string  $upload  Only this class fails.
     */
    public function rejects(array $errorsByField, ?string $upload = null): static
    {
        $messages = array_map(fn (string|array $list): array => array_values((array) $list), $errorsByField);

        $this->client->failWith(fn () => throw new Rejected($messages, ['fake' => true]), $upload);

        return $this;
    }

    /**
     * @param  ?class-string  $upload
     */
    public function unauthorised(?string $upload = null): static
    {
        $this->client->failWith(fn () => throw new Unauthorised(['fake' => true]), $upload);

        return $this;
    }

    /**
     * @param  ?class-string  $upload
     */
    public function unavailable(?string $upload = null): static
    {
        $this->client->failWith(fn () => throw new DrupalUnavailable(['fake' => true]), $upload);

        return $this;
    }

    /**
     * Drupal refuses one file, so the resource is never created.
     *
     * @param  string  $field  The Drupal field of the file.
     * @param  ?class-string  $upload
     */
    public function failsOnFile(string $field, ?string $upload = null): static
    {
        $this->client->failOnFile($field, $upload, [$field => ['The file is not valid.']]);

        return $this;
    }

    /**
     * The next send answers with this instead of a generated Created.
     */
    public function returns(Created $created): static
    {
        $this->client->returns($created);

        return $this;
    }
}
