# 0002. Wildcard values are title slugs, matched against includes by title

## Context

A wildcard segment's value sits in the item's Drupal path, but it is only the slug of the bound entity's title, not its alias; the item's own document may already include that entity.

## Decision

Match an included resource of the bound type by the slug of its title, and use it when exactly one matches. On no match or ambiguity, fetch the bound entity by its alias (`/<alias_prefix>/<value>`) instead.

## Consequences

The shortcut saves a request in the common case. In theory it can pick the wrong entity when two entities of the same type have titles that slug identically; a Pathauto pattern that diverges from the title only costs the fetch. Accepted by the project owner.
