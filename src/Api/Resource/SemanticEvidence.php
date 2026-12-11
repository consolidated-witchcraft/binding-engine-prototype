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
final readonly class SemanticEvidence
{
    public function __construct(
        #[ApiProperty(identifier: true)]
        public string $key,
        public string $article,
        public string $title,
        public int $revision,
        public int $start,
        public int $end,
        public string $url,
    ) {
    }
}
