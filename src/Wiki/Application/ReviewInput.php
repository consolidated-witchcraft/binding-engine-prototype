<?php

declare(strict_types=1);

namespace App\Wiki\Application;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ReviewInput
{
    public function __construct(
        #[Assert\Choice(['issued_year', 'title_page_year'])]
        public string $field,
        #[Assert\Regex('/^[a-f0-9]{64}$/D')]
        public string $fingerprint,
        #[Assert\Choice(['accept', 'defer'])]
        public string $decision,
        #[Assert\Length(max: 100)]
        public string $selected,
        #[Assert\NotBlank]
        #[Assert\Length(max: 1000)]
        public string $note,
    ) {
    }
}
