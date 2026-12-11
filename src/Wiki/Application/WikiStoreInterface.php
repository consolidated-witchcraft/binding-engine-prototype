<?php

declare(strict_types=1);

namespace App\Wiki\Application;

use App\Wiki\Domain\Article;
use App\Wiki\Domain\Review;
use App\Wiki\Domain\Revision;

interface WikiStoreInterface
{
    /** @return list<Article> */
    public function articles(): array;

    public function article(string $slug): ?Article;

    public function revision(int $id): ?Revision;

    /** @return list<Revision> */
    public function history(string $slug): array;

    /** @return list<Review> */
    public function reviews(): array;

    public function persist(Article|Revision|Review $record): void;

    public function flush(): void;

    public function write(callable $operation): mixed;
}
