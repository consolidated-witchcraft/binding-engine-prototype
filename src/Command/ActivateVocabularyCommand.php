<?php

declare(strict_types=1);

namespace App\Command;

use App\Wiki\Infrastructure\VocabularyProvider;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'wiki:vocabulary:activate', description: 'Validate and activate an immutable vocabulary revision.')]
final readonly class ActivateVocabularyCommand
{
    public function __construct(private VocabularyProvider $vocabularies)
    {
    }

    public function __invoke(
        #[Argument('Path to the vocabulary JSON file.')] string $source,
        OutputInterface $output,
    ): int {
        $snapshot = $this->vocabularies->activate($source);
        $output->writeln(sprintf(
            'Active vocabulary: %s %s (%s)',
            $snapshot->vocabulary->getIdentifier(),
            $snapshot->vocabulary->getVersion(),
            $snapshot->revision,
        ));

        return Command::SUCCESS;
    }
}
