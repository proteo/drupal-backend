# 0008. A language is one code that serves as langcode, URL prefix, hreflang and html lang

## Context

The same language appears under several spellings: Drupal's langcode, the URL prefix, the `hreflang` attribute, `<html lang>` and Laravel's locale. They often differ in real projects (`pt-br` vs `pt_BR`, a prefix chosen separately from the langcode).

## Decision

The descriptor declares each language as one lowercase code (`en`, `es`, `pt-br`, format `^[a-z]{2,3}(-[a-z0-9]+)*$`), and that code is all five at once. There is no map from code to prefix, to langcode or to `hreflang`.

## Considered options

A per-language record (`code`, `prefix`, `drupal`, `hreflang`): rejected for now. It multiplies the places a mismatch can hide, and Drupal's own prefix and langcode are configurable to match.

## Consequences

Drupal must use the same code as its language id and its URL prefix; `drupal:contract` lists this and `drupal:validate` probes it. A site whose Drupal uses different values has to change the Drupal side. Adding a map later extends the language declaration without changing the meaning of a plain code.
