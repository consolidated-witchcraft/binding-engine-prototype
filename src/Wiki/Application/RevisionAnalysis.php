<?php

declare(strict_types=1);

namespace App\Wiki\Application;

use ConsolidatedWitchcraft\BindingEngine\Projection\Interfaces\ProjectionInterface;

final readonly class RevisionAnalysis
{
    /**
     * @param list<string> $errors
     * @param list<ProjectionInterface> $projections
     * @param list<array{start: int, end: int, label: string}> $bindings
     */
    public function __construct(
        public array $errors,
        public array $projections = [],
        public array $bindings = [],
    ) {
    }
}
