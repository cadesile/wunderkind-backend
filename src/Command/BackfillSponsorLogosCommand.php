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

        // 2026-12-02: the initials rule stopped splitting words at apostrophes ("Mick's Plastering"
        // was MSP, now MP). Re-letter stored logos still carrying the old rule's initials; anything
        // else was typed in the admin and is left alone. Idempotent, so it can stay in deploys.
        $fixed = 0;
        $qb = $this->em->createQueryBuilder()->select('s')->from(Sponsor::class, 's')->where('s.logo IS NOT NULL');
        foreach ($qb->getQuery()->toIterable() as $sponsor) {
            /** @var Sponsor $sponsor */
            $logo = $sponsor->getLogo();
            $old  = self::legacyInitials($sponsor->getCompany());
            $new  = SponsorLogoFactory::initialsFrom($sponsor->getCompany());
            $changed = $logo;
            if ($logo !== null && $old !== $new && ($logo['initials'] ?? null) === $old) {
                $changed['initials'] = $new;
            }
            // 2026-12-02: generate() no longer rolls a plain logo (solid fill, no accent). A stored
            // plain logo whose mark and colour are still the generated ones was never edited, so
            // it takes the accent the generator now gives it.
            if ($logo !== null && ($logo['fill'] ?? null) === 'solid' && ($logo['accent'] ?? null) === 'none') {
                $gen = SponsorLogoFactory::generate($sponsor->getId()->toRfc4122(), $sponsor->getCompany());
                if ($gen['fill'] === 'solid' && $gen['mark'] === ($logo['mark'] ?? null) && $gen['colour'] === ($logo['colour'] ?? null)) {
                    $changed['accent'] = $gen['accent'];
                }
            }
            if ($logo !== null && $changed !== $logo) {
                $sponsor->setLogo($changed);
                if (++$fixed % self::BATCH_SIZE === 0) {
                    $this->em->flush();
                    $this->em->clear();
                }
            }
        }
        $this->em->flush();
        $this->em->clear();
        if ($fixed > 0) {
            $io->success(sprintf('%d sponsor logo(s) updated (apostrophe initials, plain logos given an accent).', $fixed));
        }

        return Command::SUCCESS;
    }

    /** SponsorLogoFactory::initialsFrom() before 2026-12-02, which split words at apostrophes. */
    private static function legacyInitials(string $company): string
    {
        $words = preg_split('/[^A-Z0-9]+/', strtoupper($company), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_values(array_filter($words, static fn (string $w): bool => !in_array($w, SponsorLogoFactory::STOP_WORDS, true)));

        return substr(implode('', array_map(static fn (string $w): string => $w[0], array_slice($words, 0, 3))), 0, 3);
    }
}
