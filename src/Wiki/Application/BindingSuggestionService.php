<?php

declare(strict_types=1);

namespace App\Wiki\Application;

final readonly class BindingSuggestionService
{
    public const int MAX_BYTES = 12000;
    private const int MAX_SUGGESTIONS = 12;

    public function __construct(private BindingSuggestionProviderInterface $provider, private BindingPipeline $pipeline)
    {
    }

    /** @return list<array{start:int, end:int, quote:string, binding:string}> */
    public function suggest(string $markdown, string $slug, array $nodes): array
    {
        if (strlen($markdown) > self::MAX_BYTES || !mb_check_encoding($markdown, 'UTF-8')) {
            throw new BindingSuggestionException('Generate bindings supports up to 12,000 UTF-8 bytes at a time.');
        }
        $analysis = $this->pipeline->analyse($markdown, $slug, 'ai-input');
        if ($analysis->errors !== []) {
            throw new BindingSuggestionException('Fix the existing binding diagnostics before generating suggestions.');
        }
        $segments = $this->segments($markdown, $analysis->bindings);
        if ($segments === []) {
            return [];
        }

        $vocabulary = $this->pipeline->editorVocabulary();
        $context = SuggestionContext::forArticle($slug, $segments, $nodes, $vocabulary);
        if ($context['nodes'] === []) {
            return [];
        }
        $nodes = array_column($context['nodes'], null, 'slug');
        $offeredPredicates = $context['vocabulary']['types']['relationship']['attributes']['type']['values'] ?? [];
        $proposals = $this->provider->suggest($context);

        $suggestions = [];
        foreach (array_slice($proposals, 0, self::MAX_SUGGESTIONS) as $proposal) {
            if (!is_array($proposal) || !is_int($proposal['segment'] ?? null)) {
                continue;
            }
            $segment = $segments[$proposal['segment']] ?? null;
            $quote = $proposal['quote'] ?? null;
            if ($segment === null || !is_string($quote) || strlen($quote) > 180 || trim($quote) !== $quote
                || $quote === '' || preg_match('/[\\[\\]()@<>\\r\\n]/u', $quote) !== 0) {
                continue;
            }

            $pattern = '/(?<![\\pL\\pN])' . preg_quote($quote, '/') . '(?![\\pL\\pN])/u';
            if (preg_match_all($pattern, $segment['text'], $matches, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            $start = $segment['start'] + $matches[0][0][1];
            $end = $start + strlen($quote);
            foreach ($suggestions as $existing) {
                if ($existing['start'] < $end && $start < $existing['end']) {
                    continue 2;
                }
            }

            if (($proposal['kind'] ?? '') === 'relationship'
                && !in_array($proposal['predicate'] ?? null, $offeredPredicates, true)) {
                continue;
            }
            $binding = $this->binding($proposal, $quote, $nodes, $vocabulary);
            if ($binding === null || $this->pipeline->analyse($binding, $slug, 'ai-binding')->projections === []) {
                continue;
            }
            $suggestions[] = ['start' => $start, 'end' => $end, 'quote' => $quote, 'binding' => $binding];
        }
        usort($suggestions, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        return $suggestions;
    }

    /** @param list<array{binding:string,quote:string}> $suggestions */
    public function revalidate(string $slug, array $suggestions): void
    {
        foreach ($suggestions as $suggestion) {
            if ($this->pipeline->analyse($suggestion['binding'], $slug, 'ai-revalidation')->projections === []) {
                throw new BindingSuggestionException(sprintf(
                    'The active vocabulary no longer allows the suggestion for “%s”. Deselect it or generate new suggestions.',
                    $suggestion['quote'],
                ));
            }
        }
    }

    public function apply(string $markdown, array $suggestions): string
    {
        foreach (array_reverse($suggestions) as $suggestion) {
            $length = $suggestion['end'] - $suggestion['start'];
            if (substr($markdown, $suggestion['start'], $length) !== $suggestion['quote']) {
                throw new BindingSuggestionException('The text changed. Generate a new set of suggestions.');
            }
            $markdown = substr_replace($markdown, $suggestion['binding'], $suggestion['start'], $length);
        }

        return $markdown;
    }

    private function binding(array $proposal, string $quote, array $nodes, array $vocabulary): ?string
    {
        if (($proposal['kind'] ?? '') === 'mention' && is_string($proposal['node'] ?? null)) {
            $node = $nodes[$proposal['node']] ?? null;

            return $node === null ? null : sprintf('@%s[%s](%s)', $node['type'], $node['slug'], $quote);
        }
        if (($proposal['kind'] ?? '') !== 'relationship') {
            return null;
        }

        $subject = $proposal['subject'] ?? null;
        $predicate = $proposal['predicate'] ?? null;
        $object = $proposal['object'] ?? null;
        $allowed = $vocabulary['types']['relationship']['attributes']['type']['values'] ?? [];
        if (!is_string($subject) || !isset($nodes[$subject]) || !is_string($predicate)
            || !in_array($predicate, $allowed, true) || !is_string($object)) {
            return null;
        }
        if (in_array($predicate, ['issued_year', 'title_page_year'], true)) {
            if (!preg_match('/^year-([0-9]{4})$/D', $object, $year) || !str_contains($quote, $year[1])) {
                return null;
            }
        } elseif (!isset($nodes[$object])) {
            return null;
        }

        return sprintf('@relationship[type: %s, subject: %s, object: %s](%s)', $predicate, $subject, $object, $quote);
    }

    /**
     * Suggest only within plain text chunks. Binding spans and Markdown lines
     * with inline syntax are omitted so a proposal cannot rewrite their structure.
     *
     * @return list<array{id:int,start:int,text:string}>
     */
    private function segments(string $markdown, array $bindings): array
    {
        $segments = [];
        $offset = 0;
        $fence = null;
        $comment = false;
        $frontMatter = str_starts_with($markdown, "---\n");
        foreach (explode("\n", $markdown) as $line) {
            $start = $offset;
            $offset += strlen($line) + 1;
            if ($frontMatter) {
                $frontMatter = $start === 0 || trim($line) !== '---';
                continue;
            }
            if ($comment || str_contains($line, '<!--')) {
                $comment = !str_contains($line, '-->');
                continue;
            }
            if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $marker)) {
                if ($fence === null) {
                    $fence = $marker[1];
                } elseif ($marker[1][0] === $fence[0] && strlen($marker[1]) >= strlen($fence)) {
                    $fence = null;
                }
                continue;
            }
            if ($fence !== null || str_starts_with($line, '    ') || str_starts_with($line, "\t")) {
                continue;
            }

            $chunks = [];
            $cursor = $start;
            $end = $start + strlen($line);
            foreach ($bindings as $binding) {
                if ($binding['end'] <= $start || $binding['start'] >= $end) {
                    continue;
                }
                if ($binding['start'] > $cursor) {
                    $chunks[] = [$cursor, substr($markdown, $cursor, $binding['start'] - $cursor)];
                }
                $cursor = max($cursor, $binding['end']);
            }
            if ($cursor < $end) {
                $chunks[] = [$cursor, substr($markdown, $cursor, $end - $cursor)];
            }
            foreach ($chunks as [$chunkStart, $text]) {
                if (trim($text) === '' || strpbrk($text, '[]<>`\\*_~@') !== false || preg_match('~https?://~i', $text)) {
                    continue;
                }
                $segments[] = ['id' => count($segments), 'start' => $chunkStart, 'text' => $text];
            }
        }

        return $segments;
    }
}
