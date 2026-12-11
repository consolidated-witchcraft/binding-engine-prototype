<?php

declare(strict_types=1);

namespace App\Wiki\Application;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class EditInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 50000)]
        public string $markdown,
        #[Assert\Positive]
        public int $expectedRevision,
        #[Assert\Choice(['draft', 'publish', 'preview'])]
        public string $action,
    ) {
    }
}
