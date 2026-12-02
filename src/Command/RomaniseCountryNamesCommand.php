<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Agent;
use App\Entity\Guardian;
use App\Entity\League;
use App\Entity\Location\CountryProfile;
use App\Entity\Location\Location;
use App\Entity\NpcClub;
use App\Entity\Player;
use App\Entity\Scout;
use App\Entity\Staff;
use App\Enum\Country;
use App\Repository\Location\CountryProfileRepository;
use App\Service\ClubNameNormalizer;
use App\Service\CountryContent\Romaniser;
use App\Service\LatinScript;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Rewrites a country's stored names in the Latin alphabet, in place.
 *
 * Countries created before the Latin-only rule (Courtney, 2026-12-02) — China and Egypt —
 * hold club-naming lists, name pools, towns, regions, clubs, stadiums, leagues and people in
 * Chinese characters or Arabic. This romanises every one of those values where it stands, so
 * ids, plots and history are untouched and only the spelling changes.
 *
 * Dry run by default: it prints every change and writes nothing. --apply writes. Afterwards
 * rebuild the country's world pack (app:worldpack:warm CN) so new claims get the new names.
 * Packs already claimed live on players' devices and keep the names they were given.
 */
#[AsCommand(
    name: 'app:country:romanise',
    description: 'Rewrite a country\'s stored names (lists, towns, clubs, leagues, people) in the Latin alphabet.',
)]
final class RomaniseCountryNamesCommand extends Command
{
    private const PROFILE_LISTS = ['prestigeSuffixes', 'genericSuffixes', 'stadiumFormats', 'firstNames', 'lastNames'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CountryProfileRepository $profiles,
        private readonly Romaniser $romaniser,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('countries', InputArgument::IS_ARRAY | InputArgument::REQUIRED, 'ISO alpha-2 codes, e.g. CN EG')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Write the changes (default is a dry run)')
            ->addOption('no-ai', null, InputOption::VALUE_NONE, 'Use ICU transliteration only (no API calls)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io    = new SymfonyStyle($input, $output);
        $apply = (bool) $input->getOption('apply');
        $useAi = !$input->getOption('no-ai');

        if ($useAi && !$this->romaniser->aiAvailable()) {
            $io->warning('The AI client is not configured; falling back to ICU transliteration only.');
        }

        $failed = false;

        foreach ((array) $input->getArgument('countries') as $raw) {
            $code    = strtoupper(trim((string) $raw));
            $country = Country::tryFrom($code);
            $profile = $this->profiles->findByCode($code);

            if ($country === null || $profile === null) {
                $io->error(sprintf('%s: no such country profile.', $code));
                $failed = true;

                continue;
            }

            $failed = !$this->romaniseCountry($io, $country, $profile, $apply, $useAi) || $failed;
        }

        if (!$apply) {
            $io->note('Dry run: nothing was written. Re-run with --apply.');
        } else {
            $io->note('Now rebuild each world pack: app:worldpack:warm <CODE>.');
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }

    private function romaniseCountry(SymfonyStyle $io, Country $country, CountryProfile $profile, bool $apply, bool $useAi): bool
    {
        $io->section(sprintf('%s (%s)', $profile->getName(), $country->value));

        $rows  = $this->collectRows($country);
        $lists = [];

        foreach (self::PROFILE_LISTS as $list) {
            $lists[$list] = array_values(array_filter(
                (array) ($profile->{'get' . ucfirst($list)}() ?? []),
                'is_string',
            ));
        }

        $values = array_column($rows, 'value');
        foreach ($lists as $items) {
            array_push($values, ...$items);
        }

        $values = array_values(array_unique(array_filter($values, static fn (string $v): bool => !LatinScript::isLatin($v))));

        if ($values === []) {
            $io->success('Nothing to romanise.');

            return true;
        }

        $io->text(sprintf('%d distinct non-Latin values; romanising%s…', \count($values), $useAi ? ' with the AI' : ' with ICU'));
        $map = $this->romaniser->romanise($profile->getName(), $values, $useAi);

        $missing = array_values(array_diff($values, array_keys($map)));
        $sources = array_count_values(array_column($map, 'source'));

        $io->table(['Original', 'Latin', 'By'], array_map(
            static fn (string $v): array => [$v, $map[$v]['latin'] ?? '— (left as is)', $map[$v]['source'] ?? ''],
            \array_slice($values, 0, 60),
        ));

        if (\count($values) > 60) {
            $io->text(sprintf('… and %d more.', \count($values) - 60));
        }

        $io->text(sprintf('AI: %d, ICU: %d, unresolved: %d.', $sources['ai'] ?? 0, $sources['icu'] ?? 0, \count($missing)));

        $latin = static fn (string $v): string => $map[$v]['latin'] ?? $v;

        // Profile lists, deduped after romanising: two different characters can share a spelling.
        $listChanges = [];
        foreach ($lists as $list => $items) {
            $new = [];
            $seen = [];

            foreach ($items as $item) {
                $value = $latin($item);
                $key   = mb_strtolower($value);

                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $new[]      = $value;
            }

            if ($new !== $items) {
                $listChanges[$list] = $new;
            }
        }

        // Row updates. Towns must stay unique per country once normalised.
        $updates   = [];
        $conflicts = [];
        $townsSeen = $this->existingLatinTowns($country);

        foreach ($rows as $row) {
            if (!isset($map[$row['value']])) {
                continue;
            }

            $new = $map[$row['value']]['latin'];

            if ($row['entity'] === Location::class && $row['field'] === 'town') {
                $norm = ClubNameNormalizer::normalize($new);

                if (isset($townsSeen[$norm])) {
                    $conflicts[] = sprintf('%s -> %s (already a town)', $row['value'], $new);

                    continue;
                }

                $townsSeen[$norm] = true;
                $row['extra']     = ['townNormalised' => $norm];
            }

            $row['new'] = $new;
            $updates[]  = $row;
        }

        $counts = [];
        foreach ($updates as $u) {
            $label          = (new \ReflectionClass($u['entity']))->getShortName() . '.' . $u['field'];
            $counts[$label] = ($counts[$label] ?? 0) + 1;
        }
        foreach ($listChanges as $list => $new) {
            $counts['CountryProfile.' . $list] = \count($new);
        }

        ksort($counts);
        $io->table(['Field', 'Values changed'], array_map(null, array_keys($counts), array_values($counts)));

        foreach ($conflicts as $c) {
            $io->warning('Skipped town: ' . $c);
        }

        if (!$apply) {
            return $missing === [];
        }

        $conn = $this->em->getConnection();
        $conn->beginTransaction();

        try {
            foreach ($updates as $u) {
                $meta = $this->em->getClassMetadata($u['entity']);
                $set  = [$meta->getColumnName($u['field']) => $u['new']];

                foreach ($u['extra'] ?? [] as $field => $value) {
                    $set[$meta->getColumnName($field)] = $value;
                }

                $conn->update($meta->getTableName(), $set, [$meta->getSingleIdentifierColumnName() => $u['id']]);
            }

            foreach ($listChanges as $list => $new) {
                $profile->{'set' . ucfirst($list)}($new);
            }

            $this->em->flush();
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            $io->error(sprintf('Rolled back: %s', $e->getMessage()));

            return false;
        }

        $io->success(sprintf('%d rows and %d lists romanised.', \count($updates), \count($listChanges)));

        if ($missing !== []) {
            $io->warning(sprintf('%d values could not be romanised and were left as they are.', \count($missing)));
        }

        return true;
    }

    /**
     * Every stored name for the country that is not plain ASCII; PHP decides which are non-Latin.
     *
     * @return list<array{entity: class-string, field: string, id: mixed, value: string}>
     */
    private function collectRows(Country $country): array
    {
        $byCountry     = ['code' => $country->value];
        $byNationality = ['code' => $country->nationality()];

        $sources = [
            [Location::class, ['town', 'region'], 'country', $byCountry],
            [NpcClub::class, ['name', 'stadiumName', 'region'], 'country', $byCountry],
            [League::class, ['name'], 'country', $byCountry],
            [Player::class, ['firstName', 'lastName'], 'nationality', $byNationality],
            [Staff::class, ['firstName', 'lastName'], 'nationality', $byNationality],
            [Scout::class, ['name'], 'nationality', $byNationality],
            [Agent::class, ['name'], 'nationality', $byNationality],
            // Guardians carry no nationality; their names came from the same pools.
            [Guardian::class, ['firstName', 'lastName'], null, []],
        ];

        $conn = $this->em->getConnection();
        $rows = [];

        foreach ($sources as [$entity, $fields, $scopeField, $params]) {
            $meta  = $this->em->getClassMetadata($entity);
            $table = $meta->getTableName();
            $id    = $meta->getSingleIdentifierColumnName();

            $scope = '';
            if ($scopeField !== null) {
                $scopeColumn = $meta->hasAssociation($scopeField)
                    ? $meta->getSingleAssociationJoinColumnName($scopeField)
                    : $meta->getColumnName($scopeField);
                $scope = sprintf(' AND %s = :code', $scopeColumn);
            }

            foreach ($fields as $field) {
                $column = $meta->getColumnName($field);
                $sql    = sprintf(
                    "SELECT %s AS id, %s AS value FROM %s WHERE %s ~ '[^\\x01-\\x7e]'%s",
                    $id,
                    $column,
                    $table,
                    $column,
                    $scope,
                );

                foreach ($conn->fetchAllAssociative($sql, $params) as $r) {
                    if (\is_string($r['value']) && !LatinScript::isLatin($r['value'])) {
                        $rows[] = ['entity' => $entity, 'field' => $field, 'id' => $r['id'], 'value' => $r['value']];
                    }
                }
            }
        }

        return $rows;
    }

    /** @return array<string, true> normalised names of the country's towns already in Latin. */
    private function existingLatinTowns(Country $country): array
    {
        $out = [];

        foreach ($this->em->getConnection()->fetchAllAssociative(
            'SELECT town, town_normalised FROM location WHERE country_code = :code',
            ['code' => $country->value],
        ) as $r) {
            if (LatinScript::isLatin((string) $r['town'])) {
                $out[(string) $r['town_normalised']] = true;
            }
        }

        return $out;
    }
}
