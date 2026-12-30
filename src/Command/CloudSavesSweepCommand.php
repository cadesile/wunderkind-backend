<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\CloudSave\CloudSaveService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Daily, from docker/cloud-saves-sweep.sh. Only ever touches this environment's own files. */
#[AsCommand(name: 'app:cloud-saves:sweep', description: 'Delete stored cloud save files that no save points to')]
class CloudSavesSweepCommand extends Command
{
    public function __construct(private readonly CloudSaveService $cloudSaves)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(\sprintf('Deleted %d cloud save file(s).', $this->cloudSaves->sweep()));

        return Command::SUCCESS;
    }
}
