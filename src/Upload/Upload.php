<?php

namespace Proteo\DrupalBackend\Upload;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Proteo\DrupalBackend\Exceptions\Rejected;
use Proteo\DrupalBackend\Upload\Attributes\Destination;
use Proteo\DrupalBackend\Upload\Attributes\Resource;
use Proteo\DrupalBackend\Upload\Fields\Field;
use Proteo\DrupalBackend\Upload\Fields\File;
use Proteo\DrupalBackend\Upload\Fields\Files;
use Psr\Http\Message\StreamInterface;
use Ramsey\Uuid\Uuid;
use ReflectionClass;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * One endpoint that creates content in a Destination. Extend it, declare #[Destination] and #[Resource]
 * on the subclass, describe the fields in fields(), and call send() with the validated input.
 *
 * Files are stored first, one request each; the resource is created last, referencing them,
 * under a UUID generated here.
 */
abstract class Upload
{
    public function __construct(private readonly DestinationManager $destinations) {}

    /**
     * The fields this endpoint sends, keyed by input key.
     *
     * @return array<string, Field>
     */
    abstract protected function fields(): array;

    /**
     * The attributes to send. Start from the declared fields and adjust.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function attributes(array $input): array
    {
        return (new PayloadBuilder)->attributes($this->fields(), $input);
    }

    /**
     * The language to create the content in. Return null to leave it to Drupal's default.
     * It is sent only when the Destination lists it in its `languages`; anything else is omitted.
     *
     * @param  array<string, mixed>  $input
     */
    protected function langcode(array $input): ?string
    {
        return app()->getLocale();
    }

    /**
     * The relationships to send, besides the files, which are added once stored.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function relationships(array $input): array
    {
        return (new PayloadBuilder)->relationships($this->fields(), $input);
    }

    /**
     * @param  array<string, mixed>  $input  The validated input; files are UploadedFile, or a list of them for Files.
     */
    public function send(array $input): Created
    {
        try {
            return $this->create($input);
        } catch (Rejected $e) {
            throw $this->invalid($e);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function create(array $input): Created
    {
        $resource = $this->resource();
        $path = $resource->resolvedPath(static::class);
        $client = $this->destinations->client($this->destination(), static::class);
        $fields = $this->fields();
        $builder = new PayloadBuilder;

        $stored = [];
        foreach ($input as $key => $value) {
            $field = $fields[$key] ?? null;

            if (! ($field instanceof File || $field instanceof Files) || $value === null) {
                continue;
            }

            foreach ($field instanceof Files ? array_values((array) $value) : [$value] as $file) {
                $stored[$key][] = $client->uploadFile($path, $field->drupalField($key), ...$this->fileArguments($file, $key));
            }
        }

        $uuid = Uuid::uuid4()->toString();
        $document = $builder->document(
            $resource,
            $uuid,
            $this->withLangcode($this->attributes($input), $input),
            [...$this->relationships($input), ...$builder->fileRelationships($fields, $stored)],
        );

        $response = $client->createResource($path, $document);

        return new Created(
            uuid: (string) $response['data']['id'],
            url: $this->selfLink($response) ?? $client->resourceUrl($path, $uuid),
            document: $response,
        );
    }

    /**
     * Adds `langcode` when the hook's code is one the Destination accepts; a locale never makes send() fail.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function withLangcode(array $attributes, array $input): array
    {
        $code = $this->langcode($input);

        if ($code === null) {
            return $attributes;
        }

        $code = strtolower(str_replace('_', '-', trim($code)));

        return in_array($code, $this->destinations->languages($this->destination()), true)
            ? [...$attributes, 'langcode' => $code]
            : $attributes;
    }

    /**
     * Drupal's messages as the form's: under the input fields they are about, the rest under `upload`.
     */
    private function invalid(Rejected $rejected): ValidationException
    {
        $fields = $this->fields();
        $messages = [];

        foreach ($rejected->messages as $drupalField => $list) {
            $keys = array_keys(array_filter($fields, fn (Field $field, string $key): bool => $field->drupalField($key) === $drupalField, ARRAY_FILTER_USE_BOTH));

            // A key that is already an input key stays where it is.
            if ($keys === [] && isset($fields[$drupalField])) {
                $keys = [$drupalField];
            }

            foreach ($keys !== [] ? $keys : ['upload'] as $key) {
                $messages[$key] = [...($messages[$key] ?? []), ...$list];
            }
        }

        // Detail Drupal gives about no field of the form stays in the log in production.
        if (isset($messages['upload']) && app()->isProduction()) {
            $messages['upload'] = ['The submission could not be accepted.'];
        }

        Log::warning('A Drupal destination rejected an upload.', $rejected->context());

        return ValidationException::withMessages($messages);
    }

    private function destination(): string
    {
        return $this->attribute(Destination::class)->name;
    }

    private function resource(): Resource
    {
        return $this->attribute(Resource::class);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $attribute
     * @return T
     */
    private function attribute(string $attribute): object
    {
        $declared = (new ReflectionClass($this))->getAttributes($attribute);

        return ($declared[0] ?? throw new LogicException(sprintf('[%s] needs a #[%s] attribute.', static::class, class_basename($attribute))))->newInstance();
    }

    /**
     * @return array{string, StreamInterface}
     */
    private function fileArguments(mixed $file, string $key): array
    {
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            throw new InvalidArgumentException("Input [$key] must be a valid uploaded file.");
        }

        return [$file->getClientOriginalName(), Utils::streamFor(fopen($file->getRealPath(), 'r'))];
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function selfLink(array $response): ?string
    {
        $link = $response['data']['links']['self'] ?? $response['links']['self'] ?? null;
        $href = is_array($link) ? ($link['href'] ?? null) : $link;

        return is_string($href) && $href !== '' ? $href : null;
    }
}
