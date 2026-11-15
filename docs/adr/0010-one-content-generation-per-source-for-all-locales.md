# 0010. One content generation per Source for all locales

## Context

Cache keys carry the Source's content generation. With several languages, entries are per language (the fetch prefix is part of every key), so each language could have its own generation and the webhook could flush only the language that changed.

## Decision

Each Source keeps a single generation shared by all its locales. The webhook and `drupal:flush` bump it as before, and the webhook payload is still ignored. Keys differ by fetch prefix only.

## Considered options

A generation per locale: rejected. A change in one language can alter other languages' pages (the `translations` list, shared entities and relations), so flushing one language would leave stale pages in the others.

## Consequences

Any change flushes every language of that Source; the cost is a few more cache misses after a publish. The webhook contract does not change. Enabling localization needs no forced flush: old entries expire inside the stale window.
