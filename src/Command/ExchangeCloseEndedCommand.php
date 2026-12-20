<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Exchange\ExchangeService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Closes Transfer Exchange auctions whose clock has run out (Courtney, 2026-12-20): the top bid
 * wins, no bids means unsold, and the owners involved get a push. Runs every minute from
 * docker/exchange-close.sh; reads also close lazily, so this is the backstop that makes pushes
 * arrive on time. "Nothing due" is the normal outcome and returns SUCCESS.
 */
#[AsCommand(name: 'app:exchange:close-ended', description: 'Close Transfer Exchange auctions whose time is up')]
class ExchangeCloseEndedCommand extends Command
{
    public function __construct(private readonly ExchangeService $service)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $closed = $this->service->closeEnded(null, 500);
        if ($closed > 0) {
            $output->writeln(sprintf('Closed %d Exchange auction(s).', $closed));
        }
        return Command::SUCCESS;
    }
}
