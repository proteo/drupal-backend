<?php

namespace Proteo\DrupalBackend\Validation;

use Proteo\DrupalBackend\Content\EntityClassResolver;
use Proteo\DrupalBackend\Content\Related\RelatedStrategy;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Descriptor\DescriptorValidator;
use Proteo\DrupalBackend\Search\SearchBackend;
use Traversable;

/**
 * What is bound at the seams other packages extend, so a CI log shows which extension is active, and the
 * descriptor rules that depend on the bound search backend, which the boot check cannot ask.
 */
final class ExtensionChecks
{
    /**
     * @param  iterable<BackendCheck>  $checks  Services tagged `drupal-backend.checks`.
     * @param  iterable<object>  $contributors  Services tagged `drupal-backend.contract`.
     */
    public function __construct(
        private readonly Descriptor $descriptor,
        private readonly SearchBackend $search,
        private readonly RelatedStrategy $related,
        private readonly EntityClassResolver $classes,
        private readonly DescriptorValidator $validator,
        private readonly iterable $checks = [],
        private readonly iterable $contributors = [],
    ) {}

    /**
     * @return list<CheckResult>
     */
    public function run(): array
    {
        $capabilities = $this->search->capabilities();
        $flag = fn (bool $value): string => $value ? 'yes' : 'no';

        $problems = array_map(
            fn (string $problem): CheckResult => new CheckResult(CheckStatus::Fail, 'extensions', 'Descriptor', 'fits the bound search backend', $problem, 'Declare the native path, or install a search backend that answers it.'),
            $this->validator->problems($this->descriptor, $capabilities),
        );

        $entities = array_map(
            fn (ContentType $type): CheckResult => new CheckResult(CheckStatus::Pass, $type->key, 'Entity class', 'found by name from entity type and bundle', $this->classes->for($type)),
            array_values($this->descriptor->contentTypes),
        );

        return [
            ...$problems,
            ...$entities,
            new CheckResult(CheckStatus::Pass, 'extensions', 'Search backend', 'a bound SearchBackend', $this->search::class),
            new CheckResult(CheckStatus::Pass, 'extensions', 'Related strategy', 'a bound RelatedStrategy', $this->related::class),
            new CheckResult(CheckStatus::Pass, 'extensions', 'Capabilities', 'what the backend declares', sprintf('exact counts %s, index-only booleans %s, fulltext %s', $flag($capabilities->exactCounts), $flag($capabilities->indexOnlyBooleans), $flag($capabilities->fulltext))),
            new CheckResult(CheckStatus::Pass, 'extensions', 'Tagged checks', 'drupal-backend.checks', (string) $this->count($this->checks)),
            new CheckResult(CheckStatus::Pass, 'extensions', 'Contract contributors', 'drupal-backend.contract', (string) $this->count($this->contributors)),
        ];
    }

    /**
     * @param  iterable<mixed>  $items
     */
    private function count(iterable $items): int
    {
        return iterator_count($items instanceof Traversable ? $items : new \ArrayIterator($items));
    }
}
