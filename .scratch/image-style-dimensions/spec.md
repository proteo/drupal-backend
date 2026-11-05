# Image style dimensions

Status: ready-for-agent

## Goal

When the Drupal backend runs the custom module that exposes derivative dimensions, `Image` carries them. Without the module, behaviour is unchanged. No validator, contract, scaffolder or config changes: the developer decides how to use the dimensions.

## Background

- With the module, each `file--file` `attributes.image_style_uri` entry is an object `{width, height, url}` instead of a URL string.
- `ContentMapper::image()` filters `image_style_uri` with `is_string($url)`, so with the module every style is silently dropped. Fixing this is part of the work.
- Cache stores raw payloads, not `Image` objects: no cache migration concern.

## Design

1. `Image` gains `array $styleDimensions = []` (`array<string, array{width: int, height: int}>`), last constructor parameter. `styles` stays `array<string, string>`; `urlFor()` and `hasStyle()` are unchanged.
2. `Image::dimensionsFor(?string $size = null): ?array{width: int, height: int}` mirrors `urlFor()`:
   - style offered (`hasStyle`) and in `styleDimensions` -> those dimensions;
   - style offered but without dimensions -> `null` (never the original's size);
   - no size, or style not offered (urlFor falls back to the original) -> original `width`/`height` when both are non-null, else `null`.
3. `ContentMapper::image()` reads each `image_style_uri` entry tolerantly:
   - non-empty string -> URL, no dimensions;
   - array with non-empty string `url` -> URL; dimensions recorded only when `width` and `height` are both positive integers (int, or numeric string cast to int);
   - invalid/missing dimensions drop the dimensions for that style only; the URL is kept;
   - anything else dropped. Mixed shapes in one response are fine. Nothing throws or logs.
4. `FakesDrupal::imageRelationship()`: `styles` values may be a URL string or `['url' =>, 'width' =>, 'height' =>]`, emitted as given (already passes through; confirm and document).
5. Docs: update `Image` docblock (dimensions of derivatives available only with the module); `CHANGELOG.md` entry; short README note; add an **Image** term to `CONTEXT.md` (distinct from File).

## Out of scope

Validator, `ContractGenerator`, `EntityClassScaffolder`, new config, ADR.

## Tests

- `tests/Content/ImageTest.php`: `dimensionsFor` for style with dimensions, offered style without, unknown style / null size falling back to original, original unknown -> null.
- `tests/Content/ContentMapperTest.php`: string-only styles (legacy) unchanged; object styles yield URLs and dimensions; mixed shapes; partial/invalid/zero dimensions keep URL only; object without url dropped.
- `tests/Testing/FakesDrupalTest.php`: fake accepts both style shapes and the mapped Image reflects them.
