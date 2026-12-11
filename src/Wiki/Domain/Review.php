<?php

declare(strict_types=1);

namespace App\Wiki\Domain;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'wiki_review')]
#[ORM\Index(columns: ['subject', 'field', 'id'])]
class Review
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * @param list<string> $values
     * @param list<array<string, mixed>> $evidence
     */
    public function __construct(
        #[ORM\Column(length: 100)]
        public readonly string $subject,
        #[ORM\Column(length: 50)]
        public readonly string $field,
        #[ORM\Column(length: 30)]
        public readonly string $decision,
        #[ORM\Column(length: 100, nullable: true)]
        public readonly ?string $selected,
        #[ORM\Column(type: 'json')]
        public readonly array $values,
        #[ORM\Column(type: 'json')]
        public readonly array $evidence,
        #[ORM\Column(type: 'text')]
        public readonly string $note,
        #[ORM\Column(length: 180)]
        public readonly string $actor,
        #[ORM\Column(type: 'datetime_immutable')]
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }

    public function id(): int
    {
        return $this->id ?? throw new \LogicException('Review has not been persisted.');
    }
}
