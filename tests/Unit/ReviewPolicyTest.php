<?php

declare(strict_types=1);

use App\Wiki\Domain\Review;
use App\Wiki\Domain\ReviewPolicy;

it('keeps an accepted decision for the same candidate values', function (): void {
    $review = new Review(
        'murray-first-edition', 'issued_year', 'accept', 'year-1817', ['year-1817', 'year-1818'], [],
        'Issue and title page differ.', 'editor', new DateTimeImmutable(),
    );

    expect(ReviewPolicy::requiresReview($review, ['year-1817', 'year-1818']))->toBeFalse();
    expect(ReviewPolicy::requiresReview($review, ['year-1817']))->toBeTrue();
});

it('preserves a reopened decision when previous evidence returns', function (): void {
    $review = new Review(
        'murray-first-edition', 'issued_year', 'reopened', null, ['year-1817'], [],
        'Candidate values changed.', 'editor', new DateTimeImmutable(),
    );

    expect(ReviewPolicy::requiresReview($review, ['year-1817', 'year-1818']))->toBeFalse();
});
