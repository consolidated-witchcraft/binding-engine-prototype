<?php

declare(strict_types=1);

use App\Wiki\Application\BindingPipeline;
use App\Wiki\Application\BindingSuggestionProviderInterface;
use App\Wiki\Application\BindingSuggestionService;
use App\Wiki\Infrastructure\OpenAiBindingSuggestionProvider;
use App\Wiki\Infrastructure\VocabularyProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

it('adds checked bindings around exact wiki text while preserving Markdown markup', function (): void {
    $provider = new class implements BindingSuggestionProviderInterface {
        public array $context = [];

        public function suggest(array $context): array
        {
            $this->context = $context;

            return [
                ['segment' => 0, 'quote' => 'Jane Austen', 'kind' => 'mention', 'node' => 'jane-austen'],
                ['segment' => 0, 'quote' => 'issued in 1817', 'kind' => 'relationship',
                    'subject' => 'murray-first-edition', 'predicate' => 'issued_year', 'object' => 'year-1817'],
                ['segment' => 0, 'quote' => 'issued in 1817', 'kind' => 'relationship',
                    'subject' => 'murray-first-edition', 'predicate' => 'title_page_year', 'object' => 'year-1818'],
                ['segment' => 0, 'quote' => 'café', 'kind' => 'mention', 'node' => 'draft-node'],
                ['segment' => 1, 'quote' => 'Jane Austen', 'kind' => 'mention', 'node' => 'jane-austen'],
            ];
        }
    };
    $root = dirname(__DIR__, 2);
    $vocabularies = new VocabularyProvider(new ArrayAdapter(), $root . '/config/vocabulary.active.json');
    $service = new BindingSuggestionService($provider, new BindingPipeline($root, $vocabularies));
    $markdown = "At the café, Jane Austen described the John Murray first edition as issued in 1817.\n\n"
        . "[Jane Austen](/wiki/jane-austen)\n\n```\nJane Austen\n```\n";
    $nodes = [
        ['slug' => 'jane-austen', 'title' => 'Jane Austen', 'type' => 'person', 'draft' => false],
        ['slug' => 'murray-first-edition', 'title' => 'John Murray first edition', 'type' => 'edition', 'draft' => false],
        ['slug' => 'steventon', 'title' => 'Steventon', 'type' => 'place', 'draft' => false],
        ['slug' => 'draft-node', 'title' => 'Private Draft', 'type' => 'place', 'draft' => true],
    ];
    $suggestions = $service->suggest($markdown, 'source-first-edition', $nodes);
    expect($suggestions)->toHaveCount(2);
    expect(array_column($provider->context['nodes'], 'slug'))->toBe(['jane-austen', 'murray-first-edition']);
    expect($provider->context['vocabulary']['identifier'])->toBe('austen-wiki');
    expect($provider->context['vocabulary']['revision'])->toBe($vocabularies->snapshot()->revision);
    expect(array_keys($provider->context['vocabulary']['types']))->toEqualCanonicalizing(['person', 'edition', 'relationship']);
    expect($provider->context['vocabulary']['types']['relationship']['attributes']['type']['values'])
        ->toContain('issued_year', 'title_page_year')->not->toContain('born_in', 'written_by');
    expect($provider->context['segments'])->toHaveCount(1);
    expect($service->apply($markdown, $suggestions))->toBe(
        "At the café, @person[jane-austen](Jane Austen) described the John Murray first edition as "
        . "@relationship[type: issued_year, subject: murray-first-edition, object: year-1817](issued in 1817).\n\n"
        . "[Jane Austen](/wiki/jane-austen)\n\n```\nJane Austen\n```\n",
    );
});

it('makes one bounded Responses API request with a structured output schema', function (): void {
    $client = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
        expect($method)->toBe('POST');
        expect($url)->toBe('https://api.openai.com/v1/responses');
        $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
        expect($body['max_output_tokens'])->toBe(1200);
        expect($body['store'])->toBeFalse();
        expect($body['text']['format']['strict'])->toBeTrue();
        expect($options['max_redirects'])->toBe(0);

        return new MockResponse(json_encode([
            'status' => 'completed',
            'output' => [['content' => [['type' => 'output_text', 'text' => '{"suggestions":[]}']]]],
        ], JSON_THROW_ON_ERROR), ['response_headers' => ['content-type: application/json']]);
    });
    $provider = new OpenAiBindingSuggestionProvider($client, 'unit-test-placeholder', 'gpt-5.4-mini');
    expect($provider->suggest(['segments' => []]))->toBe([]);
    expect($client->getRequestsCount())->toBe(1);
});
