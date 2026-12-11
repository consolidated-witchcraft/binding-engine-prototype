<?php

declare(strict_types=1);

namespace App\Wiki\Infrastructure;

use App\Wiki\Application\WikiStoreInterface;
use App\Wiki\Domain\Article;
use App\Wiki\Domain\Review;
use App\Wiki\Domain\Revision;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineWikiStore implements WikiStoreInterface
{
    public function __construct(private EntityManagerInterface $entities)
    {
    }

    public function articles(): array
    {
        return $this->entities->getRepository(Article::class)->findBy([], ['title' => 'ASC']);
    }

    public function article(string $slug): ?Article
    {
        return $this->entities->find(Article::class, $slug);
    }

    public function revision(int $id): ?Revision
    {
        return $this->entities->find(Revision::class, $id);
    }

    public function history(string $slug): array
    {
        return $this->entities->getRepository(Revision::class)->findBy(['article' => $slug], ['id' => 'DESC']);
    }

    public function reviews(): array
    {
        return $this->entities->getRepository(Review::class)->findBy([], ['id' => 'DESC']);
    }

    public function persist(Article|Revision|Review $record): void
    {
        $this->entities->persist($record);
    }

    public function flush(): void
    {
        $this->entities->flush();
    }

    public function write(callable $operation): mixed
    {
        return $this->entities->wrapInTransaction(function () use ($operation): mixed {
            $anchor = $this->entities->find(Article::class, 'murray-first-edition', LockMode::PESSIMISTIC_WRITE);
            if ($anchor !== null) {
                // The only reviewed edition serializes publishing and reviewing in the prototype.
                $this->entities->refresh($anchor, LockMode::PESSIMISTIC_WRITE);
            }

            return $operation();
        });
    }
}
