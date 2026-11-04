# 0004. `drupal:validate` checks an item more strictly than the mapper reads it

## Context

`BackendValidator::shape()` checks that every declared field and relationship is present on a sample item, which looks like a second copy of what `ContentMapper` already does. The mapper is lenient on purpose: an absent optional field maps to null and an absent relationship to nothing, so one incomplete item cannot break a page.

## Decision

Keep the two apart. The validator fails when a declared `source` or `via` is missing from the sample, because a mapper that tolerates it is exactly what hides a mistyped source or an attribute Drupal does not expose. They share what is the same question, the item path (`ItemPath`) and the native query shapes (`NativeQueries::probes()`).

## Considered options

Having the validator reuse the mapper's diagnostics: rejected, since mapping succeeds for the broken configurations validation exists to flag.

## Consequences

A new kind of field or relationship needs its presence check added in the validator as well as its mapping in the mapper; nothing enforces this.
