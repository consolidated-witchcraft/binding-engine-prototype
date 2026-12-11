<?php

declare(strict_types=1);

namespace App\Wiki\Application;

interface BindingSuggestionProviderInterface
{
    /** @return list<array<string, mixed>> */
    public function suggest(array $context): array;
}
