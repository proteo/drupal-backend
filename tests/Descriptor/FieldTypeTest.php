<?php

namespace Proteo\DrupalBackend\Tests\Descriptor;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Proteo\DrupalBackend\Descriptor\FieldType;

/**
 * Everything that differs by field type lives on the enum, so a new case is caught here when one of its rules is missing.
 */
class FieldTypeTest extends TestCase
{
    /**
     * @return array<string, array{0: FieldType}>
     */
    public static function types(): array
    {
        return array_combine(array_map(fn (FieldType $type): string => $type->value, FieldType::cases()), array_map(fn (FieldType $type): array => [$type], FieldType::cases()));
    }

    #[DataProvider('types')]
    public function test_a_sample_reads_back_and_is_described(FieldType $type): void
    {
        $read = $type->read($type->sample('Title 1', 1), null, fn (string $html): string => $html);

        $this->assertNotNull($read);
        $this->assertNotSame('', $read);
        $this->assertNotSame('', $type->describe());
    }

    public function test_only_html_goes_through_the_link_rewrite(): void
    {
        $rewrite = fn (string $html): string => 'rewritten';

        $this->assertSame('rewritten', FieldType::Html->read('<p>x</p>', null, $rewrite));
        $this->assertSame('', FieldType::Html->read(null, null, $rewrite));
        $this->assertSame('<p>x</p>', FieldType::String->read('<p>x</p>', null, $rewrite));
    }

    public function test_an_object_field_has_no_text_for_seo(): void
    {
        $this->assertSame([FieldType::Object], array_values(array_filter(FieldType::cases(), fn (FieldType $type): bool => ! $type->hasText())));
    }
}
