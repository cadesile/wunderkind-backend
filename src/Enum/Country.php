<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * The single source of truth for country codes and everything derived from them.
 *
 * Before this enum the same list lived in four places, each carrying a
 * different slice of the data and drifting independently:
 *   - ClubInitializationService::COUNTRY_TO_NATIONALITY  (code → demonym, 19 entries)
 *   - WarmPoolCommand::SUPPORTED_COUNTRIES               (code → demonym, byte-identical copy)
 *   - ClubController::LOCALE_BY_COUNTRY                  (code → locale, 9 entries)
 *   - DashboardController worldpack screen                (code → English name, 9 entries)
 *
 * Two distinct notions are deliberately kept apart here, because conflating
 * them is the bug this enum exists to prevent:
 *
 *   - {@see isGenerationCapable()} — this country's code-side content is held to
 *     the content tests. A property of the code. (The admin generate pickers no
 *     longer read it: they list every country_profile row.)
 *   - A LIVE `CountryProfile` — the country is offered to players right now. An
 *     operator decision, recorded on the country itself, and a subset of the
 *     above. Read it through
 *     {@see \App\Repository\Location\CountryProfileRepository::liveCountryCodes()}.
 *     (This was `StarterConfig::$enabledCountries`, a hand-ticked list beside the
 *     country rather than on it. It could disagree with the readiness it was
 *     meant to describe, so it is gone.)
 *
 * A country can be generation-capable without being playable; the landing page
 * must advertise the live countries, never this list.
 */
enum Country: string
{
    case EN = 'EN';
    case IT = 'IT';
    case DE = 'DE';
    case ES = 'ES';
    case BR = 'BR';
    case AR = 'AR';
    case NL = 'NL';
    case FR = 'FR';
    case PT = 'PT';
    case NG = 'NG';
    case GH = 'GH';
    case JP = 'JP';
    case KR = 'KR';
    case SE = 'SE';
    case DK = 'DK';
    case IE = 'IE';
    case CI = 'CI';
    case SN = 'SN';
    case CN = 'CN';
    case US = 'US';
    case CA = 'CA';
    case PL = 'PL';
    // Scotland and Wales have no ISO 3166-1 alpha-2 code of their own (both sit under GB),
    // and every `country` column in this schema is VARCHAR(2), so a three-letter football code
    // (SCO/WAL) would need a migration across seven tables. These follow the pseudo-code
    // precedent this enum already set with EN for England, which is likewise not ISO. SC
    // collides with ISO's code for Seychelles — if Seychelles is ever added it needs a
    // different code here, rather than this one being reassigned.
    case SC = 'SC';
    case WA = 'WA';
    case BE = 'BE';
    case MX = 'MX';
    case TR = 'TR';
    case IN = 'IN';
    case SA = 'SA';
    case CO = 'CO';
    case EG = 'EG';
    case TN = 'TN';
    // Added 2026-12-05 for the weekend launch (Courtney): Chile, South Africa, Australia.
    case CL = 'CL';
    case ZA = 'ZA';
    case AU = 'AU';

    // ── Remaining UEFA members, added 2026-10-25 ─────────────────────────
    // NATIONALITY options only, unlike the eleven above: none is listed in
    // isGenerationCapable() (which defaults to false) and none has a LIVE country
    // profile, so no pyramid is generated for them and no one can found a club
    // there. Keeping those two notions apart is what the class docblock is about.
    // Russia is deliberately absent.
    //
    // NI is Northern Ireland and collides with ISO's code for Nicaragua; XK is
    // Kosovo (ISO user-assigned). Both follow the pseudo-code precedent EN set.
    // The app never derives a flag from a code — see countryCodeToFlag — because
    // deriving from SC or NI renders Seychelles and Nicaragua respectively.
    case AL = 'AL';
    case AD = 'AD';
    case AM = 'AM';
    case AT = 'AT';
    case AZ = 'AZ';
    case BY = 'BY';
    case BA = 'BA';
    case BG = 'BG';
    case HR = 'HR';
    case CY = 'CY';
    case CZ = 'CZ';
    case EE = 'EE';
    case FO = 'FO';
    case FI = 'FI';
    case GE = 'GE';
    case GI = 'GI';
    case GR = 'GR';
    case HU = 'HU';
    case IS = 'IS';
    case IL = 'IL';
    case KZ = 'KZ';
    case XK = 'XK';
    case LV = 'LV';
    case LI = 'LI';
    case LT = 'LT';
    case LU = 'LU';
    case MT = 'MT';
    case MD = 'MD';
    case ME = 'ME';
    case MK = 'MK';
    case NI = 'NI';
    case NO = 'NO';
    case RO = 'RO';
    case SM = 'SM';
    case RS = 'RS';
    case SK = 'SK';
    case SI = 'SI';
    case CH = 'CH';
    case UA = 'UA';

    /** Display name, e.g. for the landing page and admin dropdowns. */
    public function label(): string
    {
        return match ($this) {
            self::EN => 'England',
            self::IT => 'Italy',
            self::DE => 'Germany',
            self::ES => 'Spain',
            self::BR => 'Brazil',
            self::AR => 'Argentina',
            self::NL => 'Netherlands',
            self::FR => 'France',
            self::PT => 'Portugal',
            self::NG => 'Nigeria',
            self::GH => 'Ghana',
            self::JP => 'Japan',
            self::KR => 'South Korea',
            self::SE => 'Sweden',
            self::DK => 'Denmark',
            self::IE => 'Ireland',
            self::CI => 'Ivory Coast',
            self::SN => 'Senegal',
            self::CN => 'China',
            self::PL => 'Poland',
            self::SC => 'Scotland',
            self::WA => 'Wales',
            self::BE => 'Belgium',
            self::MX => 'Mexico',
            self::TR => 'Turkey',
            self::CL => 'Chile',
            self::ZA => 'South Africa',
            self::AU => 'Australia',
            self::IN => 'India',
            self::SA => 'Saudi Arabia',
            self::CO => 'Colombia',
            self::EG => 'Egypt',
            self::TN => 'Tunisia',
            self::US => 'USA',
            self::CA => 'Canada',
            self::AL => 'Albania',
            self::AD => 'Andorra',
            self::AM => 'Armenia',
            self::AT => 'Austria',
            self::AZ => 'Azerbaijan',
            self::BY => 'Belarus',
            self::BA => 'Bosnia and Herzegovina',
            self::BG => 'Bulgaria',
            self::HR => 'Croatia',
            self::CY => 'Cyprus',
            self::CZ => 'Czechia',
            self::EE => 'Estonia',
            self::FO => 'Faroe Islands',
            self::FI => 'Finland',
            self::GE => 'Georgia',
            self::GI => 'Gibraltar',
            self::GR => 'Greece',
            self::HU => 'Hungary',
            self::IS => 'Iceland',
            self::IL => 'Israel',
            self::KZ => 'Kazakhstan',
            self::XK => 'Kosovo',
            self::LV => 'Latvia',
            self::LI => 'Liechtenstein',
            self::LT => 'Lithuania',
            self::LU => 'Luxembourg',
            self::MT => 'Malta',
            self::MD => 'Moldova',
            self::ME => 'Montenegro',
            self::MK => 'North Macedonia',
            self::NI => 'Northern Ireland',
            self::NO => 'Norway',
            self::RO => 'Romania',
            self::SM => 'San Marino',
            self::RS => 'Serbia',
            self::SK => 'Slovakia',
            self::SI => 'Slovenia',
            self::CH => 'Switzerland',
            self::UA => 'Ukraine',
        };
    }

    /**
     * The nationality string used throughout the player pool.
     *
     * These values are matched verbatim against generated player nationalities
     * and against `WorldRegion`'s demonym table — changing one of them silently
     * breaks pool warming and skin-tone weighting, so treat them as data, not copy.
     */
    public function nationality(): string
    {
        return match ($this) {
            self::EN => 'English',
            self::IT => 'Italian',
            self::DE => 'German',
            self::ES => 'Spanish',
            self::BR => 'Brazilian',
            self::AR => 'Argentine',
            self::NL => 'Dutch',
            self::FR => 'French',
            self::PT => 'Portuguese',
            self::NG => 'Nigerian',
            self::GH => 'Ghanaian',
            self::JP => 'Japanese',
            self::KR => 'South Korean',
            self::SE => 'Swedish',
            self::DK => 'Danish',
            self::IE => 'Irish',
            self::CI => 'Ivorian',
            self::SN => 'Senegalese',
            self::CN => 'Chinese',
            self::PL => 'Polish',
            self::SC => 'Scottish',
            self::WA => 'Welsh',
            self::BE => 'Belgian',
            self::MX => 'Mexican',
            self::TR => 'Turkish',
            self::CL => 'Chilean',
            self::ZA => 'South African',
            self::AU => 'Australian',
            self::IN => 'Indian',
            self::SA => 'Saudi',
            self::CO => 'Colombian',
            self::EG => 'Egyptian',
            self::TN => 'Tunisian',
            self::US => 'American',
            self::CA => 'Canadian',
            self::AL => 'Albanian',
            self::AD => 'Andorran',
            self::AM => 'Armenian',
            self::AT => 'Austrian',
            self::AZ => 'Azerbaijani',
            self::BY => 'Belarusian',
            self::BA => 'Bosnian',
            self::BG => 'Bulgarian',
            self::HR => 'Croatian',
            self::CY => 'Cypriot',
            self::CZ => 'Czech',
            self::EE => 'Estonian',
            self::FO => 'Faroese',
            self::FI => 'Finnish',
            self::GE => 'Georgian',
            self::GI => 'Gibraltarian',
            self::GR => 'Greek',
            self::HU => 'Hungarian',
            self::IS => 'Icelandic',
            self::IL => 'Israeli',
            self::KZ => 'Kazakh',
            self::XK => 'Kosovar',
            self::LV => 'Latvian',
            self::LI => 'Liechtensteiner',
            self::LT => 'Lithuanian',
            self::LU => 'Luxembourgish',
            self::MT => 'Maltese',
            self::MD => 'Moldovan',
            self::ME => 'Montenegrin',
            self::MK => 'Macedonian',
            self::NI => 'Northern Irish',
            self::NO => 'Norwegian',
            self::RO => 'Romanian',
            self::SM => 'Sammarinese',
            self::RS => 'Serbian',
            self::SK => 'Slovak',
            self::SI => 'Slovenian',
            self::CH => 'Swiss',
            self::UA => 'Ukrainian',
        };
    }

    /**
     * ICU locale used to collate generated club names, so accented characters
     * sort next to their unaccented neighbours rather than after all ASCII
     * (which is what PHP's byte-wise sort() does).
     */
    public function locale(): string
    {
        return match ($this) {
            self::ES => 'es_ES',
            self::EN => 'en_GB',
            self::DE => 'de_DE',
            self::IT => 'it_IT',
            self::FR => 'fr_FR',
            self::BR => 'pt_BR',
            self::AR => 'es_AR',
            self::NL => 'nl_NL',
            self::PT => 'pt_PT',
            self::NG, self::GH, self::IE => 'en_GB',
            self::JP => 'ja_JP',
            self::KR => 'ko_KR',
            self::SE => 'sv_SE',
            self::DK => 'da_DK',
            self::CI, self::SN => 'fr_FR',
            self::CN => 'zh_CN',
            self::PL => 'pl_PL',
            self::SC => 'en_GB',
            self::WA => 'cy_GB',
            self::BE => 'nl_BE',
            self::MX => 'es_MX',
            self::TR => 'tr_TR',
            self::CL => 'es_CL',
            self::ZA => 'en_ZA',
            self::AU => 'en_AU',
            self::IN => 'en_IN',
            self::SA => 'ar_SA',
            self::CO => 'es_CO',
            self::EG => 'ar_EG',
            self::TN => 'ar_TN',
            self::US => 'en_US',
            self::CA => 'en_CA',
            self::AL => 'sq_AL',
            self::AD => 'ca_AD',
            self::AM => 'hy_AM',
            self::AT => 'de_AT',
            self::AZ => 'az_AZ',
            self::BY => 'be_BY',
            self::BA => 'bs_BA',
            self::BG => 'bg_BG',
            self::HR => 'hr_HR',
            self::CY => 'el_CY',
            self::CZ => 'cs_CZ',
            self::EE => 'et_EE',
            self::FO => 'fo_FO',
            self::FI => 'fi_FI',
            self::GE => 'ka_GE',
            self::GI => 'en_GB',
            self::GR => 'el_GR',
            self::HU => 'hu_HU',
            self::IS => 'is_IS',
            self::IL => 'he_IL',
            self::KZ => 'kk_KZ',
            self::XK => 'sq_XK',
            self::LV => 'lv_LV',
            self::LI => 'de_LI',
            self::LT => 'lt_LT',
            self::LU => 'fr_LU',
            self::MT => 'mt_MT',
            self::MD => 'ro_MD',
            self::ME => 'sr_ME',
            self::MK => 'mk_MK',
            self::NI => 'en_GB',
            self::NO => 'nb_NO',
            self::RO => 'ro_RO',
            self::SM => 'it_SM',
            self::RS => 'sr_RS',
            self::SK => 'sk_SK',
            self::SI => 'sl_SI',
            self::CH => 'de_CH',
            self::UA => 'uk_UA',
        };
    }

    /**
     * The real ISO 3166-1 alpha-2 code for this country, or null where none exists.
     *
     * WHY THIS IS NOT JUST $value. Five of this enum's codes are FOOTBALL codes, not ISO ones,
     * and two of those actively collide with real ISO codes belonging to other countries:
     *
     *   EN  England          -> GB    (England has no ISO code of its own)
     *   SC  Scotland         -> GB    (ISO SC is Seychelles)
     *   WA  Wales            -> GB    (no ISO code)
     *   NI  Northern Ireland -> GB    (ISO NI is Nicaragua)
     *   XK  Kosovo           -> null  (user-assigned; there is genuinely no ISO code, and
     *                                  substituting RS would assert Serbian sovereignty)
     *
     * So a client that needs a real country code — to look up a flag in an ISO-keyed set, to
     * call a third-party geo or currency API, or to match a prototype that uses GB — cannot
     * derive one from `value` and must read this instead. Everything else returns its own code,
     * because for the other 67 cases the two are the same.
     *
     * DELIBERATELY NOT A DATABASE COLUMN. country_profile.iso_alpha3 exists and is empty, and a
     * second denormalised copy of a mapping that is pure, total and known at compile time would
     * only create something to drift. This is the single source.
     *
     * THE FLAG ASSETS DO NOT USE THIS. public/assets/flags/ is keyed on `value` (en.svg, sc.svg)
     * precisely so each of the five renders its own flag rather than the Union Jack — see that
     * directory's README. Do not "simplify" the flag lookup onto this method.
     */
    public function isoAlpha2(): ?string
    {
        return match ($this) {
            self::EN, self::SC, self::WA, self::NI => 'GB',
            self::XK                               => null,
            default                                => $this->value,
        };
    }

    /**
     * Whether this enum's own code is a real ISO 3166-1 alpha-2 code.
     *
     * Exposed so an API payload can say so explicitly rather than leaving a client to compare
     * two fields and guess which to trust.
     */
    public function isIsoCode(): bool
    {
        return $this->isoAlpha2() === $this->value;
    }

    /**
     * Whether this country has the code-side content (name pools, naming registry) the content
     * tests hold it to.
     *
     * NOT THE ADMIN PICKER LIST any more. The Generate, worldpack and locations screens list every
     * country_profile row (CountryProfileRepository::nameMap()), so a country created in the
     * database can be generated without a deploy. Generation itself never checked this flag.
     */
    public function isGenerationCapable(): bool
    {
        return match ($this) {
            self::ES, self::EN, self::DE, self::IT, self::FR,
            self::BR, self::AR, self::NL, self::PT,
            self::US, self::CA, self::JP, self::NG, self::PL,
            self::SC, self::WA, self::BE, self::MX, self::TR,
            self::KR, self::IN, self::SA, self::CO, self::EG, self::TN => true,
            default => false,
        };
    }

    /** @return list<self> */
    public static function generationCapable(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $c): bool => $c->isGenerationCapable()));
    }

    /** @return array<string, string> code => label, for admin dropdowns. */
    public static function generationCapableLabels(): array
    {
        $out = [];
        foreach (self::generationCapable() as $country) {
            $out[$country->value] = $country->label();
        }

        return $out;
    }

    /**
     * `code => label` for an arbitrary list of codes, unknown ones dropped.
     *
     * FOR LISTS THAT ARE AN OPERATOR DECISION rather than a property of the code —
     * `liveCountryCodes()` above all, which is a database answer the enum knows nothing about.
     * `generationCapableLabels()` cannot serve those: generation-capability is compiled in,
     * LIVE is chosen, and this enum's own docblock is explicit that they are different axes.
     *
     * UNKNOWN CODES ARE DROPPED, NOT RENDERED. A `country_profile` row can outlive its enum
     * case — a retired code, a typo made directly in SQL — and a dropdown is the wrong place
     * to discover that. The same `tryFrom()` filter `StarterConfigController` and
     * `WorldOverviewService` already apply, kept here so a fourth caller does not write a
     * fourth copy of it.
     *
     * ORDER IS THE CALLER'S. The input order is preserved, so a repository's `ORDER BY` is
     * what the operator sees rather than enum declaration order.
     *
     * @param  iterable<mixed>        $codes
     * @return array<string, string>  code => label
     */
    public static function labelsFor(iterable $codes): array
    {
        $out = [];

        foreach ($codes as $code) {
            $country = is_string($code) ? self::tryFrom(strtoupper(trim($code))) : null;

            if ($country !== null) {
                $out[$country->value] = $country->label();
            }
        }

        return $out;
    }

    /** @return array<string, string> code => nationality, for the whole set. */
    public static function nationalityMap(): array
    {
        $out = [];
        foreach (self::cases() as $country) {
            $out[$country->value] = $country->nationality();
        }

        return $out;
    }

    /** @return array<string, string> code => label, for the whole set (admin display lookups). */
    public static function labelMap(): array
    {
        $out = [];
        foreach (self::cases() as $country) {
            $out[$country->value] = $country->label();
        }

        return $out;
    }

    /**
     * Reverse of {@see nationality()}, case/whitespace-insensitive to tolerate
     * admin-entered data. Used by NameGeneratorService/WorldRegion so they key
     * off this enum instead of hand-duplicating the demonym list themselves.
     */
    public static function fromNationality(string $nationality): ?self
    {
        $needle = strtolower(trim($nationality));
        foreach (self::cases() as $country) {
            if (strtolower($country->nationality()) === $needle) {
                return $country;
            }
        }

        return null;
    }
}
