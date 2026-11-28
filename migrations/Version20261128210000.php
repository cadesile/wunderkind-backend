<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Currencies (Courtney, 2026-11-28): an editable table of display currencies with fixed game
 * rates against GBP. Money stays GBP pence everywhere; these rows only tell the app how to
 * SHOW it. Rates are starting values, rounded, and meant to be edited in admin.
 *
 * Also fills country_profile.currency_code where it is still NULL, for the countries whose
 * currency is unambiguous. Rows enrichment already filled are left alone.
 */
final class Version20261128210000 extends AbstractMigration
{
    /** code, name, symbol, position, perGbp, decimals, groupSep, sort */
    private const SEED = [
        ['GBP', 'Pound sterling',     '£',    'prefix', '1',       2, ',', 0],
        ['EUR', 'Euro',               '€',    'prefix', '1.15',    2, ',', 1],
        ['USD', 'US dollar',          '$',    'prefix', '1.32',    2, ',', 2],
        ['ALL', 'Albanian lek',       'L',    'suffix', '110',     0, ',', 10],
        ['AMD', 'Armenian dram',      '֏',    'suffix', '510',     0, ',', 10],
        ['ARS', 'Argentine peso',     'AR$',  'prefix', '1900',    0, ',', 10],
        ['AZN', 'Azerbaijani manat',  '₼',    'prefix', '2.25',    2, ',', 10],
        ['BAM', 'Convertible mark',   'KM',   'suffix', '2.25',    2, ',', 10],
        ['BRL', 'Brazilian real',     'R$',   'prefix', '7.10',    2, ',', 10],
        ['BYN', 'Belarusian ruble',   'Br',   'suffix', '4.30',    2, ',', 10],
        ['CAD', 'Canadian dollar',    'C$',   'prefix', '1.85',    2, ',', 10],
        ['CHF', 'Swiss franc',        'CHF',  'suffix', '1.06',    2, ',', 10],
        ['CNY', 'Chinese yuan',       '¥',    'prefix', '9.50',    2, ',', 10],
        ['COP', 'Colombian peso',     'COL$', 'prefix', '5200',    0, ',', 10],
        ['CZK', 'Czech koruna',       'Kč',   'suffix', '28',      0, ',', 10],
        ['DKK', 'Danish krone',       'kr',   'suffix', '8.60',    2, ',', 10],
        ['EGP', 'Egyptian pound',     'E£',   'prefix', '64',      0, ',', 10],
        ['GEL', 'Georgian lari',      '₾',    'suffix', '3.60',    2, ',', 10],
        ['GHS', 'Ghanaian cedi',      'GH₵',  'prefix', '16',      2, ',', 10],
        ['HUF', 'Hungarian forint',   'Ft',   'suffix', '440',     0, ',', 10],
        ['ILS', 'Israeli shekel',     '₪',    'prefix', '4.40',    2, ',', 10],
        ['INR', 'Indian rupee',       '₹',    'prefix', '117',     0, ',', 10],
        ['ISK', 'Icelandic króna',    'kr',   'suffix', '165',     0, ',', 10],
        ['JPY', 'Japanese yen',       '¥',    'prefix', '200',     0, ',', 10],
        ['KRW', 'South Korean won',   '₩',    'prefix', '1900',    0, ',', 10],
        ['KZT', 'Kazakhstani tenge',  '₸',    'suffix', '680',     0, ',', 10],
        ['MDL', 'Moldovan leu',       'L',    'suffix', '22.50',   2, ',', 10],
        ['MKD', 'Macedonian denar',   'den',  'suffix', '71',      0, ',', 10],
        ['MXN', 'Mexican peso',       'MX$',  'prefix', '24.50',   2, ',', 10],
        ['NGN', 'Nigerian naira',     '₦',    'prefix', '1950',    0, ',', 10],
        ['NOK', 'Norwegian krone',    'kr',   'suffix', '13.40',   2, ',', 10],
        ['PLN', 'Polish złoty',       'zł',   'suffix', '4.85',    2, ',', 10],
        ['RON', 'Romanian leu',       'lei',  'suffix', '5.85',    2, ',', 10],
        ['RSD', 'Serbian dinar',      'RSD',  'suffix', '135',     0, ',', 10],
        ['SAR', 'Saudi riyal',        'SR',   'prefix', '4.95',    2, ',', 10],
        ['SEK', 'Swedish krona',      'kr',   'suffix', '12.60',   2, ',', 10],
        ['TND', 'Tunisian dinar',     'DT',   'suffix', '3.90',    2, ',', 10],
        ['TRY', 'Turkish lira',       '₺',    'prefix', '56',      2, ',', 10],
        ['UAH', 'Ukrainian hryvnia',  '₴',    'prefix', '55',      2, ',', 10],
        ['XOF', 'West African CFA franc', 'CFA', 'suffix', '755',  0, ',', 10],
    ];

    /** country_profile.code => currency, applied only where currency_code IS NULL. */
    private const COUNTRY_CURRENCY = [
        'GBP' => ['EN', 'SC', 'WA', 'NI', 'GI'],
        'EUR' => ['IT', 'DE', 'ES', 'NL', 'FR', 'PT', 'IE', 'BE', 'AT', 'CY', 'EE', 'FI', 'GR', 'HR',
                  'LV', 'LT', 'LU', 'MT', 'SK', 'SI', 'AD', 'SM', 'ME', 'XK', 'BG'],
        'USD' => ['US'],
        'ALL' => ['AL'], 'AMD' => ['AM'], 'ARS' => ['AR'], 'AZN' => ['AZ'], 'BAM' => ['BA'],
        'BRL' => ['BR'], 'BYN' => ['BY'], 'CAD' => ['CA'], 'CHF' => ['CH', 'LI'], 'CNY' => ['CN'],
        'COP' => ['CO'], 'CZK' => ['CZ'], 'DKK' => ['DK', 'FO'], 'EGP' => ['EG'], 'GEL' => ['GE'],
        'GHS' => ['GH'], 'HUF' => ['HU'], 'ILS' => ['IL'], 'INR' => ['IN'], 'ISK' => ['IS'],
        'JPY' => ['JP'], 'KRW' => ['KR'], 'KZT' => ['KZ'], 'MDL' => ['MD'], 'MKD' => ['MK'],
        'MXN' => ['MX'], 'NGN' => ['NG'], 'NOK' => ['NO'], 'PLN' => ['PL'], 'RON' => ['RO'],
        'RSD' => ['RS'], 'SAR' => ['SA'], 'SEK' => ['SE'], 'TND' => ['TN'], 'TRY' => ['TR'],
        'UAH' => ['UA'], 'XOF' => ['CI', 'SN'],
    ];

    public function getDescription(): string
    {
        return 'currency table (display currencies, fixed rates vs GBP) + fill NULL country_profile.currency_code';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE currency (
                id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL,
                code VARCHAR(3) NOT NULL,
                name VARCHAR(60) NOT NULL,
                symbol VARCHAR(8) NOT NULL,
                symbol_position VARCHAR(6) NOT NULL,
                per_gbp NUMERIC(18, 6) NOT NULL,
                decimal_separator VARCHAR(1) NOT NULL,
                group_separator VARCHAR(2) NOT NULL,
                decimals SMALLINT NOT NULL,
                thousand_suffix VARCHAR(8) NOT NULL,
                million_suffix VARCHAR(8) NOT NULL,
                is_enabled BOOLEAN NOT NULL,
                sort_order INT NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY(id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX UNIQ_6956883F77153098 ON currency (code)');

        foreach (self::SEED as [$code, $name, $symbol, $position, $perGbp, $decimals, $group, $sort]) {
            $this->addSql(
                "INSERT INTO currency (code, name, symbol, symbol_position, per_gbp, decimal_separator, group_separator, decimals, thousand_suffix, million_suffix, is_enabled, sort_order, created_at, updated_at)
                 VALUES (:code, :name, :symbol, :position, :rate, '.', :grp, :decimals, 'k', 'm', true, :sort, NOW(), NOW())",
                ['code' => $code, 'name' => $name, 'symbol' => $symbol, 'position' => $position, 'rate' => $perGbp, 'grp' => $group, 'decimals' => $decimals, 'sort' => $sort],
            );
        }

        foreach (self::COUNTRY_CURRENCY as $currency => $countries) {
            foreach ($countries as $country) {
                $this->addSql(
                    'UPDATE country_profile SET currency_code = :currency WHERE code = :country AND currency_code IS NULL',
                    ['currency' => $currency, 'country' => $country],
                );
            }
        }
    }

    public function down(Schema $schema): void
    {
        // currency_code values filled by up() are left in place: they are valid ISO codes
        // either way, and the column predates this migration.
        $this->addSql('DROP TABLE currency');
    }
}
