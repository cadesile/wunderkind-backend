<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Sponsor;
use App\Service\SponsorLogoFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Stores a generated logo on every sponsor that has none (rows created before the `logo` column).
 *
 * Writes exactly what the API already sends for such a row (Sponsor::getLogoConfig() generates
 * the same logo from the id), so running it changes nothing a device sees: it only turns the
 * derived logo into a stored value the admin can edit. Safe to run more than once.
 *
 * `--force` regenerates every sponsor's logo from its id, discarding admin edits.
 */
#[AsCommand(name: 'app:sponsors:backfill-logos', description: 'Store a generated sponsor16 logo on sponsors that lack one')]
final class BackfillSponsorLogosCommand extends Command
{
    private const BATCH_SIZE = 200;

    public function __construct(private readonly EntityManagerInterface $em)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Regenerate every logo from the sponsor id, overwriting admin edits.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io    = new SymfonyStyle($input, $output);
        $force = (bool) $input->getOption('force');

        $qb = $this->em->createQueryBuilder()->select('s')->from(Sponsor::class, 's');
        if (!$force) {
            $qb->where('s.logo IS NULL');
        }

        $n = 0;
        foreach ($qb->getQuery()->toIterable() as $sponsor) {
            /** @var Sponsor $sponsor */
            $sponsor->setLogo(SponsorLogoFactory::generate($sponsor->getId()->toRfc4122(), $sponsor->getCompany()));
            if (++$n % self::BATCH_SIZE === 0) {
                $this->em->flush();
                $this->em->clear();
            }
        }
        $this->em->flush();
        $this->em->clear();

        $io->success(sprintf('%d sponsor logo(s) %s.', $n, $force ? 'regenerated' : 'backfilled'));

        return Command::SUCCESS;
    }
}
