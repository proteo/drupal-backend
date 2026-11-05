<?php

namespace Proteo\DrupalBackend\Tests\Content;

use Proteo\DrupalBackend\Content\Image;
use Proteo\DrupalBackend\Tests\TestCase;

class ImageTest extends TestCase
{
    public function test_url_for_returns_the_style_when_offered(): void
    {
        $image = new Image('https://d.test/o.jpg', styles: ['medium' => 'https://d.test/m.jpg']);

        $this->assertSame('https://d.test/m.jpg', $image->urlFor('medium'));
        $this->assertTrue($image->hasStyle('medium'));
    }

    public function test_url_for_falls_back_to_the_original(): void
    {
        $image = new Image('https://d.test/o.jpg', styles: ['medium' => 'https://d.test/m.jpg', 'blank' => '']);

        $this->assertSame('https://d.test/o.jpg', $image->urlFor());
        $this->assertSame('https://d.test/o.jpg', $image->urlFor('large'));
        $this->assertSame('https://d.test/o.jpg', $image->urlFor('blank'));
        $this->assertFalse($image->hasStyle(null));
        $this->assertFalse($image->hasStyle(''));
    }

    public function test_dimensions_for_match_the_file_url_for_returns(): void
    {
        $image = new Image(
            'https://d.test/o.jpg',
            width: 886,
            height: 1280,
            styles: ['medium' => 'https://d.test/m.jpg', 'plain' => 'https://d.test/p.jpg'],
            styleDimensions: ['medium' => ['width' => 332, 'height' => 480]],
        );

        $this->assertSame(['width' => 332, 'height' => 480], $image->dimensionsFor('medium'));
        // An offered style whose size is unknown must not borrow the original's.
        $this->assertNull($image->dimensionsFor('plain'));
        // No size, or a style Drupal does not offer: urlFor() serves the original.
        $this->assertSame(['width' => 886, 'height' => 1280], $image->dimensionsFor());
        $this->assertSame(['width' => 886, 'height' => 1280], $image->dimensionsFor('large'));
    }

    public function test_dimensions_for_are_null_when_the_original_size_is_unknown(): void
    {
        $this->assertNull((new Image('https://d.test/o.jpg'))->dimensionsFor());
        $this->assertNull((new Image('https://d.test/o.jpg', width: 10))->dimensionsFor());
    }
}
