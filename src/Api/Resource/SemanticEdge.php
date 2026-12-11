<?php

declare(strict_types=1);

namespace App\Api\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GraphQl\QueryCollection;

#[ApiResource(
    operations: [],
    graphQlOperations: [new QueryCollection(name: 'collection_query', paginationEnabled: false, nested: true)],
)]
final readonly class SemanticEdge
{
    /** @param list<SemanticEvidence> $evidence */
    public function __construct(
        #[ApiProperty(identifier: true)]
        public string $key,
        public string $subject,
        public string $predicate,
        public string $object,
        public array $evidence,
    ) {
    }
}
