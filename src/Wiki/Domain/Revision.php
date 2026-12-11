<?php

declare(strict_types=1);

namespace App\Wiki\Domain;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'wiki_revision')]
#[ORM\Index(columns: ['article_slug', 'id'])]
class Revision
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(name: 'article_slug', length: 100)]
        public readonly string $article,
        #[ORM\Column(type: 'text')]
        public readonly string $markdown,
        #[ORM\Column(length: 180)]
        public readonly string $actor,
        #[ORM\Column(type: 'datetime_immutable')]
        public readonly \DateTimeImmutable $createdAt,
        #[ORM\Column]
        public readonly bool $published,
    ) {
    }

    public function id(): int
    {
        return $this->id ?? throw new \LogicException('Revision has not been persisted.');
    }
}
