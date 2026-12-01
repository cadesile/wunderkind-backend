<?php

declare(strict_types=1);

namespace App\Service\PersonalAssistant;

use App\Entity\User;

/**
 * Who the PA is talking to: the account holder's own name and gender (set via
 * POST /api/owner-avatar), cleaned up so they are safe to put in the AI prompt (2026-12-01).
 *
 * THE NAME IS FREE TEXT THE PLAYER TYPED, so it is the one thing in the prompt the server did not
 * author or shape-check. Hence the strict clean-up here:
 *   - only letters (any script, accents included), spaces, hyphens and apostrophes survive;
 *     everything else (digits, brackets, braces, quotes, punctuation, control characters)
 *     becomes a space;
 *   - whitespace is collapsed and the whole name is cut to MAX_NAME_CHARS;
 *   - only the FIRST and LAST words are kept, so a sentence typed as a name cannot reach the
 *     model as a sentence.
 * Gender is passed only when it is one of GENDERS. Nothing here comes from the request body.
 */
final readonly class PaAdviceOwner
{
    public const MAX_NAME_CHARS = 40;

    /** The values POST /api/owner-avatar accepts (OwnerAvatarRequest). */
    public const GENDERS = ['male', 'female'];

    private function __construct(
        public ?string $firstName,
        public ?string $lastName,
        public ?string $gender,
    ) {}

    public static function fromUser(User $user): self
    {
        return self::from($user->getName(), $user->getGender());
    }

    public static function from(?string $name, ?string $gender): self
    {
        $words = self::words($name ?? '');
        $count = \count($words);

        return new self(
            firstName: $count >= 1 ? $words[0] : null,
            lastName: $count >= 2 ? $words[$count - 1] : null,
            gender: \in_array($gender, self::GENDERS, true) ? $gender : null,
        );
    }

    /** True when there is nothing to tell the model about the owner. */
    public function isEmpty(): bool
    {
        return $this->firstName === null && $this->gender === null;
    }

    /** @return list<string> the usable words of the name, in order */
    private static function words(string $name): array
    {
        // Invalid UTF-8 makes preg_replace return null: treat that as no name.
        $clean = preg_replace("/[\u{2018}\u{2019}\u{02BC}]/u", "'", $name);
        $clean = preg_replace("/[^\\p{L}\\p{M} '\\-]+/u", ' ', $clean ?? '');
        $clean = trim((string) preg_replace('/\s+/u', ' ', $clean ?? ''));
        $clean = trim(mb_substr($clean, 0, self::MAX_NAME_CHARS));
        if ($clean === '') {
            return [];
        }

        $words = [];
        foreach (explode(' ', $clean) as $word) {
            // "-" or "'" on their own, or hanging off either end, are not part of a name.
            $word = trim($word, "'-");
            if ($word !== '' && preg_match('/\p{L}/u', $word) === 1) {
                $words[] = $word;
            }
        }

        return $words;
    }
}
