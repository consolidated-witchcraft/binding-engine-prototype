<?php

declare(strict_types=1);

namespace App\Api\GraphQL;

use App\Api\Resource\SemanticEdge;
use App\Api\Resource\SemanticEvidence;
use App\Api\Resource\SemanticNode;
use App\Wiki\Application\WikiService;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class SemanticNodeResolver
{
    public function __construct(private WikiService $wiki, private UrlGeneratorInterface $urls)
    {
    }

    public function __invoke(?object $item, array $context): ?SemanticNode
    {
        $identifier = $context['args']['identifier'] ?? null;
        if (!is_string($identifier) || strlen($identifier) > 100 || trim($identifier) === '') {
            return null;
        }

        $node = $this->wiki->semanticNode($identifier);
        if ($node === null) {
            return null;
        }

        return new SemanticNode(
            identifier: $node['identifier'],
            label: $node['label'],
            kind: $node['kind'],
            articleUrl: $node['articleSlug'] === null ? null : $this->urls->generate('wiki_article', ['slug' => $node['articleSlug']]),
            incoming: array_map($this->edge(...), $node['incoming']),
            outgoing: array_map($this->edge(...), $node['outgoing']),
        );
    }

    private function edge(array $edge): SemanticEdge
    {
        return new SemanticEdge(
            key: $edge['key'],
            subject: $edge['subject'],
            predicate: $edge['predicate'],
            object: $edge['object'],
            evidence: array_map(fn (array $source): SemanticEvidence => new SemanticEvidence(
                key: $source['key'],
                article: $source['article'],
                title: $source['title'],
                revision: $source['revision'],
                start: $source['start'],
                end: $source['end'],
                url: $this->urls->generate('wiki_source', [
                    'slug' => $source['article'],
                    'id' => $source['revision'],
                    'start' => $source['start'],
                    'end' => $source['end'],
                ]),
            ), $edge['evidence']),
        );
    }
}
