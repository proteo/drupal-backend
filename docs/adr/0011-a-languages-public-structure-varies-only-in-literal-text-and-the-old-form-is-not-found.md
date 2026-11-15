# 0011. A language's public structure varies only in literal text, and the old form is not found

## Context

Drupal's Pathauto patterns can translate an alias prefix (`/es/etiqueta/activismo-0` instead of `/es/tag/activismo-0`). The frontend served every language under the one `path_structure` of the type, so its public URL could not follow Drupal's.

## Decision

`path_structure` may be a map of language code to structure. Only literal text varies: every language has the same segment count and the same placeholder (wildcard or `{alias}`) at each position, so wildcard binding, `ItemPath` and the item controller behave the same in every language. A language missing from the map uses the default's structure. The public structure is independent of the Drupal `alias_prefix`; neither is derived from or checked against the other.

Once a language has its own structure, its old form (`/es/tag/...`) is a plain 404: the package registers no legacy routes and no redirects. Canonical and `hreflang` carry the translated URL. Collisions between types are checked per language.

## Considered options

A 301 from the old segment to the translated one: rejected, because it is a second route set per language and a policy the package would have to switch (every adoption would have to decide it). A free per-language structure, with different wildcard positions: rejected, because a bound entity would have to be located differently per language. Deriving the public segment from `alias_prefix`: rejected, since the two answer different questions (what Drupal stores, what the site shows).

## Consequences

A site that already had `/es/tag/...` indexed loses those URLs when it opts a type in, and must add its own redirects. Nothing changes for a type that keeps a string `path_structure`. Duplicate URLs from an alias that differs from the entity's canonical alias are still served (unchanged, out of scope).
