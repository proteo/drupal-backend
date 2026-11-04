# 0003. Runtime settings are read once, when the descriptor loads

## Context

The request, cache and related settings used to be parsed twice: once by the descriptor factory, and again from `config('drupal.*')` by whichever class needed them, on every call. The validator could therefore see a different config than the code it was validating, and tests changed behaviour by mutating global config.

## Decision

`DescriptorFactory` is the only reader. Classes receive the typed settings (`CacheConfig`, `HttpConfig`, `RelatedConfig`) from the descriptor or by injection.

## Consequences

Changing `config('drupal.cache.*')`, `drupal.timeout` and the like after the descriptor has loaded has no effect; tests build a descriptor that carries the settings (`DescriptorTestCase::descriptor()` defaults to no cache and no retries). A request cannot toggle caching or timeouts on the fly. Two readers of the raw array remain on purpose, because they inspect the file as declared: the unknown-key check of `drupal:validate` and `DescriptorSmokeTests`.
