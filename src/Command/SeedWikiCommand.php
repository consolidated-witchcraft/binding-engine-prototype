<?php

declare(strict_types=1);

namespace App\Command;

use App\Wiki\Application\WikiService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'wiki:seed', description: 'Install the Austen articles and editorial exercise.')]
final class SeedWikiCommand extends Command
{
    public function __construct(private readonly WikiService $wiki)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->wiki->seed();
        $output->writeln('Jane Austen Wiki fixtures are ready.');

        return Command::SUCCESS;
    }
}
