<?php

declare(strict_types=1);

namespace App\Wiki\Domain;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'wiki_article')]
class Article
{
    #[ORM\Column(nullable: true)]
    private ?int $publishedRevision = null;

    #[ORM\Column(nullable: true)]
    private ?int $latestRevision = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 100)]
        public readonly string $slug,
        #[ORM\Column(length: 200)]
        public readonly string $title,
    ) {
    }

    public function latestRevision(): ?int
    {
        return $this->latestRevision;
    }

    public function publishedRevision(): ?int
    {
        return $this->publishedRevision;
    }

    public function save(int $revision, bool $publish): void
    {
        $this->latestRevision = $revision;
        if ($publish) {
            $this->publishedRevision = $revision;
        }
    }
}
