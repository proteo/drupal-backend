# Context

Vocabulary of `proteo/drupal-backend`, a Laravel package for consuming a Drupal JSON:API backend. A consuming project describes its content in a descriptor file and defines its own terms in its own `CONTEXT.md`; nothing here is specific to one site.

## Content and cache

- **Tab**: one result group of the advanced search, one per searchable content type. Each shows its own count and is paginated separately.
- **Searchable**: whether a content type has a search tab and suggestions.
- **Boolean filter**: selects items whose boolean field is true, alone or combined by `any` / `all`.
- **Search backend**: the class bound to `SearchBackend` that plans how each tab is answered; the default answers from native collections, and an extension may wrap it.
- **Capabilities**: what a search backend declares it can do (exact counts, index-only booleans, fulltext).
- **Exact count**: a tab count that is the true number of matches; otherwise it is a floor shown as `N+`.
- **Related request** / **Criterion**: what to relate to an entity (source, criteria in priority order, types, limit, order) / one relation the source and a candidate can share.
- **Condition**: a rule a type's entities must satisfy to appear in lists, search and suggestions; it does not hide the item page.
- **Decorator** / **Extra**: a per-type class computing extra values for a batch of entities / a value it adds, read with `extra()`; distinct from a Field.
- **Image**: an image behind a media entity: original url, alt text, caption, the original's size, and its derivative URLs by style name. Derivative sizes are known only when the backend reports them; `dimensionsFor()` answers for the file `urlFor()` would serve. Distinct from a File.
- **File**: a downloadable file behind a media or file entity (url, name, mime, size); distinct from an Image.
- **Native collection**: a regular JSON:API collection for one content type, at `collection_path` under `jsonapi_path` (`{entity_type}/{bundle}` unless JSON:API Extras moved it). It matches partial words with `CONTAINS` but has no relevance and no total.
- **Alias**: the `{alias}` slot of a path structure, the last part of an item path. It is the identity of a content item; other URL segments are not compared with the item's relations.
- **Item path**: the full Drupal path of an item: the alias prefix, then the wildcard values, then the alias; or its system path when it has no alias. It is stored in the item's path attribute and is what Drupal resolves.
- **System path**: Drupal's internal path for an entity (`/node/84`, `/taxonomy/term/5`). It stands in for the alias of an item that has none, when its content type opts in.
- **Path capability**: what an entity type can do with paths, decided by the entity type name alone: only `node` and `taxonomy_term` have a path alias, an internal id (`nid` / `tid`), a system path and can be bound by a wildcard segment. Every other entity type has none of these, and nothing extends the list.
- **Content generation**: one counter included in every cache key; bumping it invalidates all cached content of that Source; each Source has its own.
- **Fresh / stale window**: 5 min / 24 h by default (`drupal.cache.fresh` and `drupal.cache.stale`, shipped in the package's `config/drupal.php`). Inside the stale window a failed refresh keeps serving the stale copy.

## Content model descriptor

The vocabulary a project uses to describe its Drupal content to the frontend system.

- **Source**: one Drupal backend connection. Every content type belongs to exactly one Source; one is the default.
- **Destination**: a Drupal backend written to, with the credentials to do it (HTTP Basic). Declared under `destinations` in the descriptor; may reuse a Source's address. Writes are never cached or retried (except a file's temporary upload).
- **Upload**: a code-defined endpoint class (`Upload`) with a Destination, a resource type and its fields. `send()` stores files first, then creates the resource under a client-chosen UUID; no rollback, no delete.
- **Rejected**: the failure kind for Drupal refusing submitted data (422); its field messages reach the form as a `ValidationException`.
- **Unauthorised**: the failure kind for the upload user being refused (401, or 403 on a write); a configuration problem, never shown in detail to visitors.
- **Content type**: one Drupal (entity type, bundle) pair, such as `node/talk` or `taxonomy_term/tracks`. Has a resource type (derived as `entity-type--bundle`), and a native collection. A vocabulary is a `taxonomy_term` bundle, so each vocabulary is its own content type and a project may declare any number of them.
- **Role**: how the system treats a content type, derived from its entity type. **Primary**: an entity of type `node` served in its own right with an item page and a listing; searchable unless configured otherwise (Talk, Workshop). **Facet**: an entity of any non-node type, subordinate to nodes, with no count and no tie to one Primary (Topic, Track, Slides). **Page**: a static item page with no listing (About). **Reference**: fetched only through a Field of another content type, possibly on another Source, optional and failing soft to nothing (Review).
- **Field**: a frontend-named property sourced from a Drupal field path. Views and components only ever see frontend names. Its type is `string`, `html`, `date`, `excerpt`, `integer`, `boolean` or `object`; an `object` field is an opaque array passed through as Drupal sent it, with no declared keys.
- **Relation**: a single or many link from one content type to another, loaded through an include path. Media chains end in an **Image field**.
- **Filter** / **Sort**: frontend capabilities of a content type, declared against paths of the native collection (equals, year range, boolean).
- **Entity**: the immutable object a view receives for one content item. Fields are read by their frontend names (an unknown name is an error, never empty); every Entity also has an id, a type, a path, a URL and any Extra a Decorator added. A project may supply its own subclass per content type to add presentation helpers.
- **Entity class**: the project's own subclass of Entity for one content type, holding presentation helpers over its fields. Found by name, never named in the descriptor. Distinct from a Decorator, which adds values Drupal does not store and is named in the descriptor; one type may have both.
- **Entity class resolution**: how a content type gets its Entity class, from its entity type and bundle alone, by name. The project's `Content` namespace is searched for the entity type's namespace first (`Paragraph\Page`), then for the bundle's class directly (`Page`); with neither, the base Entity is used. Nothing in the descriptor names the class.
- **Path structure**: how this site serves a content type: `/`-separated segments ending in `{alias}`. Literal segments belong to the public URL only; wildcard segments are also part of the item path. Defaults to `{key}/{alias}`. On a localized type it may be a per-language map that differs in literal text only (the old form of a translated language is not found); independent of the Alias prefix.
- **Wildcard segment**: a `{name}` segment of a path structure other than `{alias}`; `name` is the key of another content type, and its value is the *slug* of that content's title/alias.
- **Bound entity**: the entity a wildcard value resolves to, readable on the item's Entity and in its view under the wildcard name. Exists only on the item page.
- **Alias prefix**: what is prepended to the wildcard values and alias to form an item path; may be empty, and never carried by a system path. Independent of the path structure.
- **Site languages**: the languages the frontend serves, with one **default language** that has no URL prefix. Declared by the root `localization` block; a language is one lowercase code (`en`, `pt-br`) that is at once its Drupal langcode, URL prefix, `hreflang` and `<html lang>` value.
- **Source languages**: the languages one Source's Drupal serves, with that Drupal's own default language. It inherits the site's unless declared, and may be monolingual.
- **Localized type**: a content type flagged `localization` whose Source is localized and whose site localization is enabled; the only types that get prefixed URLs. Others stay unprefixed and single-language.
- **Fetch prefix**: the language prefix used when asking a Source for content: empty for that Source's own default language, the code otherwise.
- **Served language**: the language an entity was actually returned in, which Drupal reports as `langcode`. It need not be the requested locale or the entity's original language: Drupal serves another available translation when the requested one is missing.
- **Foreign entity**: an entity whose served language differs from the active locale. Lists never contain one; a relation can, and its URL is built from its served language.
- **Destination languages**: the languages a Destination's Drupal accepts for writes, from its `localization` block (inherited from its Source when it names one). An Upload sends its `langcode` only when it is one of them; otherwise Drupal's default language applies.
- **Alternate**: one language version of an item, with its language and URL. It is what the language switcher, `hreflang` and the canonical choice are built from; only translations that exist are alternates.
- **Localized route**: a frontend route that exists once per language of a localized type, the default language unprefixed and the others under their code.
- **Active locale**: the language of the current request, taken from the URL prefix and held in `app()->getLocale()`, clamped to the site languages. For content the package reads it only in `ContentLocale`; an Upload's default `langcode()` is the one other reader.
- **Per-language value**: a descriptor value that may differ by language (`alias_prefix`, `path_structure`, a Page route): one value, or on a localized type a map of language to value naming the site default; a language the map leaves out gets the default's.
- **Localized fetch**: fetching a type's content in one locale: its fetch prefix, its language's alias prefix, the strict list filter, and the locale recorded so foreign entities are flagged. Callers never pass a language.

## Failure vocabulary

- **Not found** (404): Drupal 404 or 403, unresolved alias, wrong-bundle alias.
- **Unavailable** (503, `Retry-After: 30`): connection errors, timeouts, 5xx after retries, 429.
- **Bad response** (502): invalid payload or missing required fields.

In production, messages shown to visitors are always generic; upstream detail goes to logs only. Outside production, Laravel renders the exception itself (debug page or its own error page) and the message carries the upstream detail; not found is rendered as Laravel's 404.

Descriptor values are declared raw and normalised where they are used (`DescriptorFactory`): trimming, casting and defaults never belong in the project's `config/drupal.php`.
