<?php

namespace Proteo\DrupalBackend\Search;

use Illuminate\Support\HtmlString;
use Normalizer;

/**
 * Marks search terms in plain text and returns safe markup.
 *
 * Matching rule (shared with the suggestions script): substring,
 * case- and accent-insensitive, longer and overlapping matches merged.
 */
final class Highlighter
{
    public const int MIN_TERM_LENGTH = 2;

    /**
     * @param  string  $text  Plain text, never markup.
     * @param  list<string>  $terms  Words and phrases from the TermSanitiser.
     */
    public function highlight(string $text, array $terms): HtmlString
    {
        $segments = [];
        $offset = 0;

        foreach ($this->matches($text, $terms) as [$start, $end]) {
            $segments[] = e(substr($text, $offset, $start - $offset));
            $segments[] = '<mark>'.e(substr($text, $start, $end - $start)).'</mark>';
            $offset = $end;
        }

        // Every segment is escaped on its own; nothing is substituted into escaped output.
        $segments[] = e(substr($text, $offset));

        return new HtmlString(implode('', $segments));
    }

    /**
     * @param  list<string>  $terms
     * @return list<array{int, int}> Merged, ordered byte ranges.
     */
    private function matches(string $text, array $terms): array
    {
        $ranges = [];

        foreach (array_unique($terms) as $term) {
            if (mb_strlen($term) < self::MIN_TERM_LENGTH) {
                continue;
            }

            // Invalid UTF-8: show the text unmarked rather than fail.
            if (! mb_check_encoding($text, 'UTF-8')) {
                return [];
            }

            $folded ??= $this->fold($text);
            $needle = $this->fold($term)['text'];

            for ($at = 0; $needle !== '' && ($at = strpos($folded['text'], $needle, $at)) !== false; $at++) {
                $start = $folded['starts'][$at] ?? null;
                $end = $folded['ends'][$at + strlen($needle)] ?? null;

                if ($start !== null && $end !== null) {
                    $ranges[] = [$start, $end];
                }
            }
        }

        usort($ranges, fn (array $a, array $b): int => [$a[0], $b[1]] <=> [$b[0], $a[1]]);

        $merged = [];

        foreach ($ranges as [$start, $end]) {
            $last = array_key_last($merged);

            if ($last !== null && $start < $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);

                continue;
            }

            $merged[] = [$start, $end];
        }

        return $merged;
    }

    /**
     * Lowercased, decomposed text without its combining marks, with each folded byte position tied to the byte
     * range of the character it came from, so a match in the folded text marks the original.
     *
     * @return array{text: string, starts: array<int, int>, ends: array<int, int>}
     */
    private function fold(string $text): array
    {
        $folded = '';
        $starts = [];
        $ends = [];
        $offset = 0;

        foreach (mb_str_split($text) as $char) {
            $length = strlen($char);
            $plain = preg_replace('/\p{Mn}/u', '', Normalizer::normalize(mb_strtolower($char), Normalizer::FORM_D) ?: $char) ?? $char;

            if ($plain !== '') {
                $starts[strlen($folded)] = $offset;
                $folded .= $plain;
                $ends[strlen($folded)] = $offset + $length;
            } elseif ($ends !== []) {
                // A bare combining mark extends the match that ends before it.
                $ends[array_key_last($ends)] = $offset + $length;
            }

            $offset += $length;
        }

        return ['text' => $folded, 'starts' => $starts, 'ends' => $ends];
    }
}
