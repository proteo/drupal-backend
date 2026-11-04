# 0005. `BackendValidator` stays one module, apart from `DescriptorValidator`

## Context

`drupal:validate` is run by `BackendValidator`, a long class with one private method per concern (JSON:API root, content types, path, wildcards, shape, alias, native search, webhook). Beside it sit `DestinationChecks`, `ExtensionChecks` and the `BackendCheck` interface that other packages implement, and `DescriptorValidator` checks the descriptor offline. This looks like three validators with overlapping questions, and like a candidate for turning each private method into a `BackendCheck`, or for merging the two validators.

## Decision

Keep `BackendValidator` as one module with the single entry point `validate()`, and keep it apart from `DescriptorValidator`. The offline rules and the live checks take different inputs (a descriptor, versus a descriptor and a reachable backend), and the offline rules that depend on the bound search backend already reach the live report through `ExtensionChecks`, so `CheckResult` and `CheckStatus` are the shared vocabulary. `DescriptorValidator` is built once, by the container.

## Considered options

Splitting each concern of `BackendValidator` into a `BackendCheck`: rejected. The checks share the per-Source order (cheapest first, stop when the root fails), the sample items and the alias map that one pass collects, so each would need that state passed in, and the single interface that `drupal:validate` presents today would become a registration list. The built-in concerns have no second implementation to vary, so the seam would have one adapter each.

## Consequences

Adding a built-in check means adding a method to `BackendValidator` and calling it from `validate()`. Extensions keep using `BackendCheck`, which runs once per Source after the built-in ones.
