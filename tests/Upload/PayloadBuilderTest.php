<?php

namespace Proteo\DrupalBackend\Tests\Upload;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use Proteo\DrupalBackend\Upload\Attributes\Resource;
use Proteo\DrupalBackend\Upload\Fields\File;
use Proteo\DrupalBackend\Upload\Fields\Files;
use Proteo\DrupalBackend\Upload\Fields\Formatted;
use Proteo\DrupalBackend\Upload\Fields\Reference;
use Proteo\DrupalBackend\Upload\Fields\Text;
use Proteo\DrupalBackend\Upload\PayloadBuilder;

class PayloadBuilderTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function fields(): array
    {
        return [
            'name' => new Text('title'),
            'email' => new Text,
            'bio' => new Formatted('basic_html', 'field_bio'),
            'book' => new Reference('node--book', 'field_book'),
            'tags' => new Reference('taxonomy_term--tags', 'field_tags', many: true),
            'photo' => new File('field_photo'),
            'docs' => new Files('field_docs'),
        ];
    }

    public function test_attributes_map_input_keys_to_drupal_fields_and_format_text(): void
    {
        $attributes = (new PayloadBuilder)->attributes($this->fields(), [
            'name' => 'Ada', 'email' => 'a@b.test', 'bio' => '<p>Hi</p>', '_token' => 'x', 'book' => 'uuid',
        ]);

        $this->assertSame([
            'title' => 'Ada',
            'email' => 'a@b.test',
            'field_bio' => ['value' => '<p>Hi</p>', 'format' => 'basic_html'],
        ], $attributes);
    }

    public function test_missing_and_null_values_are_left_to_drupal_but_empty_strings_are_sent(): void
    {
        $attributes = (new PayloadBuilder)->attributes($this->fields(), ['name' => null, 'email' => '']);

        $this->assertSame(['email' => ''], $attributes);
    }

    public function test_references_become_single_or_list_relationships(): void
    {
        $relationships = (new PayloadBuilder)->relationships($this->fields(), ['book' => 'b-1', 'tags' => ['t-1', 't-2']]);

        $this->assertSame([
            'field_book' => ['data' => ['type' => 'node--book', 'id' => 'b-1']],
            'field_tags' => ['data' => [['type' => 'taxonomy_term--tags', 'id' => 't-1'], ['type' => 'taxonomy_term--tags', 'id' => 't-2']]],
        ], $relationships);
    }

    public function test_a_reference_that_is_not_a_uuid_string_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new PayloadBuilder)->relationships($this->fields(), ['book' => ['nope']]);
    }

    public function test_stored_files_become_file_relationships(): void
    {
        $relationships = (new PayloadBuilder)->fileRelationships($this->fields(), ['photo' => ['f-1'], 'docs' => ['f-2', 'f-3'], 'name' => ['ignored']]);

        $this->assertSame([
            'field_photo' => ['data' => ['type' => 'file--file', 'id' => 'f-1']],
            'field_docs' => ['data' => [['type' => 'file--file', 'id' => 'f-2'], ['type' => 'file--file', 'id' => 'f-3']]],
        ], $relationships);
    }

    public function test_the_document_carries_the_client_uuid_and_omits_empty_parts(): void
    {
        $builder = new PayloadBuilder;

        $this->assertSame(
            ['data' => ['type' => 'node--submission', 'id' => 'u-1', 'attributes' => ['title' => 'x']]],
            $builder->document(new Resource('node--submission'), 'u-1', ['title' => 'x'], []),
        );
    }

    public function test_resource_paths_are_derived_or_explicit_and_the_placeholder_is_refused(): void
    {
        $this->assertSame('node/submission', (new Resource('node--submission'))->resolvedPath('X'));
        $this->assertSame('submission', (new Resource('submission', '/submission/'))->resolvedPath('X'));

        foreach ([new Resource('TODO'), new Resource('submission')] as $resource) {
            try {
                $resource->resolvedPath('X');
                $this->fail('Expected LogicException.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
