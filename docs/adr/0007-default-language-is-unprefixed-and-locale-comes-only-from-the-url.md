# 0007. The default language is unprefixed and the locale comes only from the URL

## Context

A site that adds languages has URLs already in the wild and in search indexes. Laravel offers several ways to pick a locale: a URL prefix, the `Accept-Language` header, a cookie or session value. Drupal itself, with URL-prefix negotiation, serves the default language without a prefix.

## Decision

The frontend mirrors Drupal: `/es/...` and `/pt-br/...` for the other languages, the default language unprefixed, and `/en/...` (the default under a prefix) is a 404. The active locale is read only from the URL prefix. There is no `Accept-Language` redirect, no cookie and no session value; switching language is a manual link to the other language's URL.

## Considered options

Prefixing every language, as Laravel's own localization guide does: rejected, because it moves every existing URL. Detecting the language from the browser or a cookie: rejected, because one URL would then serve different content to different visitors, which breaks caching, sharing and `hreflang`.

## Consequences

Existing URLs keep working and a site with no `localization` key behaves exactly as before. Every language version has one stable URL, so response caches need no `Vary`. A visitor is never redirected to a language they did not choose. Adding detection later would be a new, opt-in layer, not a change to this rule. A frontend alias equal to a non-default language code cannot be served unprefixed.
