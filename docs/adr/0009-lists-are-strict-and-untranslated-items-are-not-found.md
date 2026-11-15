# 0009. Lists are strict and untranslated item pages are not found

## Context

Drupal serves another available translation when the requested one is missing, with a 200 and a `langcode` that names what was served. Following that would show content in the wrong language under a URL that promises another.

## Decision

Lists and search ask for `filter[langcode]=<locale>`, so entities without that translation are hidden. An item page is a 404 when its alias does not resolve in the requested language, and also when the served `langcode` differs from the locale. A relation may be served in another language: it is kept, marked foreign, and its URL is built from the language it was served in. The switcher and `hreflang` list only translations that exist. There is no policy switch to fall back instead.

## Considered options

Showing the fallback translation, as Drupal does: rejected, because the language of a URL would no longer be certain and search engines would index duplicates. A per-type switch between strict and fallback: rejected, because it doubles the cases every slice has to test.

## Consequences

Untranslated content is invisible in a language until it is translated. A relation can still link a visitor to another language's page. Listing counts and paging are exact per language. If a fallback mode is ever wanted it is a new decision, not a flag on this one.
