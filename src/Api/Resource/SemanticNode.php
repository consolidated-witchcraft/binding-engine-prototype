<?php

declare(strict_types=1);

namespace App\Api\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GraphQl\Query;
use App\Api\GraphQL\SemanticNodeResolver;

#[ApiResource(
    operations: [],
    graphQlOperations: [
        new Query(
            resolver: SemanticNodeResolver::class,
            args: ['identifier' => ['type' => 'String!', 'description' => 'Published semantic identifier.']],
            name: 'item_query',
            read: false,
            description: 'Find one node in the published semantic graph.',
        ),
    ],
)]
final readonly class SemanticNode
{
    /**
     * @param list<SemanticEdge> $incoming
     * @param list<SemanticEdge> $outgoing
     */
    public function __construct(
        #[ApiProperty(identifier: true)]
        public string $identifier,
        public string $label,
        public string $kind,
        public ?string $articleUrl,
        public array $incoming,
        public array $outgoing,
    ) {
    }
}
