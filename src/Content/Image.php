<?php

namespace Proteo\DrupalBackend\Content;

/**
 * An image as the templates need it. `width` and `height` describe the original.
 * Core Drupal does not expose the dimensions of a derivative; a backend running
 * the dimensions module does, and they are then available through dimensionsFor().
 */
final readonly class Image
{
    /**
     * @param  array<string, string>  $styles  Derivative URLs keyed by image style name.
     * @param  array<string, array{width: int, height: int}>  $styleDimensions  Derivative dimensions keyed by image style name; only known when the backend exposes them.
     */
    public function __construct(
        public ?string $src,
        public ?string $alt = null,
        public ?int $width = null,
        public ?int $height = null,
        public ?string $caption = null,
        public array $styles = [],
        public array $styleDimensions = [],
    ) {}

    public function hasStyle(?string $size): bool
    {
        return $size !== null && $size !== '' && ($this->styles[$size] ?? '') !== '';
    }

    /**
     * The URL of the requested style, or the original when no size is given
     * or Drupal does not offer that style.
     */
    public function urlFor(?string $size = null): ?string
    {
        return $this->hasStyle($size) ? $this->styles[$size] : $this->src;
    }

    /**
     * The dimensions of the file urlFor() returns for the same size.
     *
     * @return array{width: int, height: int}|null
     */
    public function dimensionsFor(?string $size = null): ?array
    {
        if ($this->hasStyle($size)) {
            return $this->styleDimensions[$size] ?? null;
        }

        return $this->width !== null && $this->height !== null
            ? ['width' => $this->width, 'height' => $this->height]
            : null;
    }
}
