<?php

declare(strict_types=1);

namespace App\Wiki\Application;

final class SuggestionContext
{
    private const int MAX_NODES = 24;
    private const int MAX_PREDICATES = 12;
    private const array PREDICATE_CUES = [
        'born_in' => ['born', 'birth', 'birthplace'],
        'written_by' => ['wrote', 'written', 'author', 'authored', 'composed'],
        'published_in' => ['published', 'appeared', 'issued', 'edition', 'volume'],
        'issued_year' => ['issued', 'published', 'publication', 'edition', 'printed', 'dated', 'title page'],
        'title_page_year' => ['issued', 'published', 'publication', 'edition', 'printed', 'dated', 'title page'],
    ];

    /** @return array{article:string,vocabulary:array,nodes:list<array>,segments:array} */
    public static function forArticle(string $article, array $segments, array $nodes, array $vocabulary): array
    {
        $excerpt = implode(' ', array_column($segments, 'text'));
        $text = ' ' . self::normalise($excerpt) . ' ';
        $ranked = [];
        foreach ($nodes as $node) {
            if ($node['draft']) {
                continue;
            }

            $title = self::normalise($node['title']);
            $slug = self::normalise($node['slug']);
            $exact = self::contains($text, $title) || self::contains($text, $slug);
            $name = explode(' ', $title);
            $shortName = count($name) > 2 ? implode(' ', array_slice($name, -2)) : '';
            $score = $exact ? 3 : ($node['slug'] === $article ? 2 : (self::contains($text, $shortName) ? 1 : 0));
            if ($score > 0) {
                $ranked[] = ['score' => $score, 'node' => $node];
            }
        }
        usort($ranked, static fn (array $left, array $right): int => $right['score'] <=> $left['score']);
        $nodes = array_column(array_slice($ranked, 0, self::MAX_NODES), 'node');
        $types = [];
        foreach (array_unique(array_column($nodes, 'type')) as $type) {
            $definition = $vocabulary['types'][$type];
            $types[$type] = ['label' => $definition['label'], 'shapes' => ['shorthand'], 'attributes' => []];
        }

        $relation = $vocabulary['types']['relationship'] ?? null;
        $predicates = [];
        $hasYear = preg_match('/\b[0-9]{4}\b/', $excerpt) === 1;
        foreach ($relation['attributes']['type']['values'] ?? [] as $predicate) {
            if (in_array($predicate, ['issued_year', 'title_page_year'], true) && !$hasYear) {
                continue;
            }

            foreach ([self::normalise($predicate), ...(self::PREDICATE_CUES[$predicate] ?? [])] as $cue) {
                if (self::contains($text, $cue)) {
                    $predicates[] = $predicate;
                    break;
                }
            }
        }

        if ($nodes !== [] && $predicates !== []
            && in_array('attribute_list', $relation['shapes'], true)) {
            $supported = array_fill_keys(['type', 'subject', 'object'], true);
            $attributes = array_intersect_key($relation['attributes'], $supported);
            $otherRequired = array_filter(
                array_diff_key($relation['attributes'], $supported),
                static fn (array $attribute): bool => $attribute['required'],
            );
            if (count($attributes) === 3 && $otherRequired === []) {
                $attributes['type']['values'] = array_slice($predicates, 0, self::MAX_PREDICATES);
                $types['relationship'] = ['label' => $relation['label'], 'shapes' => ['attribute_list'], 'attributes' => $attributes];
            }
        }

        return [
            'article' => $article,
            'vocabulary' => [...$vocabulary, 'types' => $types],
            'nodes' => $nodes,
            'segments' => array_map(
                static fn (array $segment): array => ['id' => $segment['id'], 'text' => $segment['text']],
                $segments,
            ),
        ];
    }

    private static function normalise(string $value): string
    {
        return trim((string) preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower($value, 'UTF-8')));
    }

    private static function contains(string $text, string $term): bool
    {
        return $term !== '' && str_contains($text, ' ' . $term . ' ');
    }
}
