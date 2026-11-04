<?php

namespace Proteo\DrupalBackend\Tests\Descriptor;

class ContentTypeIncludeTest extends DescriptorTestCase
{
    public function test_the_include_query_is_empty_without_includes_and_names_them_otherwise(): void
    {
        $descriptor = $this->descriptor($this->fixture('conference'));

        $this->assertSame([], $descriptor->contentType('resource')->includeQuery('item'));
        $this->assertSame([], $descriptor->contentType('talk')->includeQuery('unknown'));
        $this->assertSame(['include' => $descriptor->contentType('talk')->include('item')], $descriptor->contentType('talk')->includeQuery('item'));
        $this->assertNotSame('', $descriptor->contentType('talk')->include('item'));
    }
}
