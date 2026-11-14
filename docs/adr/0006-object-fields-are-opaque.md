# 0006. `object` fields are opaque arrays with no declared shape

## Context

The `object` field type carries an associative array from a JSON:API attribute to an Entity. It would be natural to let the descriptor declare the keys it expects (`keys: [lat, lng]`) so the validator and the contract could describe and check them.

## Decision

An `object` field has no key schema. The mapper returns the array as Drupal sent it, or `null` when the value is not a non-empty array. It is not transformed (nested HTML stays a raw string), is not usable in `seo` slots, and the scaffolder writes no helper for it, because the project knows its keys and the package does not.

## Considered options

A declared shape (keys, nested types, per-key required): rejected for now. It is a descriptor language of its own, with nested paths and per-key normalisation, and nothing needs it yet.

## Consequences

Reading a key that Drupal did not send is the project's concern, in an Entity class or a Decorator. If a shape declaration is added later it extends the `object` type and does not change what existing fields return.
