<?php

namespace Proteo\DrupalBackend\Livewire\Forms;

use Closure;
use Livewire\Attributes\Url;
use Livewire\Form;
use Proteo\DrupalBackend\Search\SearchSorts;
use Proteo\DrupalBackend\Search\TermSanitiser;

class SearchForm extends Form
{
    #[Url(as: 'q', history: false)]
    public string $term = '';

    #[Url(as: 'sort', history: false)]
    public string $sort = SearchSorts::RELEVANCE;

    /**
     * Follows `search.term.min`, so the message and the rule cannot disagree.
     */
    public static function tooShortMessage(): string
    {
        return trans_choice('drupal::search.min_length', $n = app(TermSanitiser::class)->minLength(), ['count' => $n]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    protected function rules(): array
    {
        return [
            'term' => [
                'string',
                // Empty terms skip this rule: they mean "no search yet", not an error.
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! app(TermSanitiser::class)->sanitise((string) $value)->isUsable()) {
                        $fail(self::tooShortMessage());
                    }
                },
            ],
        ];
    }
}
