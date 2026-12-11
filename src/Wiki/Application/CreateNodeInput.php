<?php

declare(strict_types=1);

namespace App\Wiki\Application;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateNodeInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex('/^[^()\r\n]+$/u', message: 'Use a single-line title without parentheses.')]
        public string $title,
        #[Assert\Regex('/^[a-z](?:[a-z0-9]|-(?=[a-z0-9])){2,63}$/D', message: 'Use 3–64 lowercase letters, digits or single hyphens, starting with a letter.')]
        public string $slug,
        #[Assert\NotBlank]
        public string $type,
    ) {
    }
}
