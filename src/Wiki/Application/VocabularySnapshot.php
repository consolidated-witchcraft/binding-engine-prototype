<?php

declare(strict_types=1);

namespace App\Wiki\Application;

use ConsolidatedWitchcraft\BindingEngine\Vocabulary\Vocabulary;

final readonly class VocabularySnapshot
{
    public function __construct(
        public string $revision,
        public Vocabulary $vocabulary,
        public array $editorMetadata,
    ) {
    }
}
