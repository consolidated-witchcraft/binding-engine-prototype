<?php

declare(strict_types=1);

namespace App\Wiki\Application;

interface VocabularyProviderInterface
{
    public function snapshot(): VocabularySnapshot;
}
