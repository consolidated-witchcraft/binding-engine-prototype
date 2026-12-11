<?php

declare(strict_types=1);

namespace App\Wiki\Domain;

final class ReviewPolicy
{
    /** @param list<string> $values */
    public static function requiresReview(Review $review, array $values): bool
    {
        return $review->decision !== 'reopened' && $review->values !== $values;
    }

}
