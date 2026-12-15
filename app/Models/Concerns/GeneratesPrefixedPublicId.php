<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use RuntimeException;

/**
 * Builds short public IDs of the form "{numeric prefix}{random suffix}" (e.g. 42K9M2).
 *
 * The suffix always starts with a letter so the numeric prefix is unambiguous
 * (industry 1 + "2ABCD" can no longer equal industry 12 + "ABCD"), and candidates are
 * retried against the globally unique column so a collision never reaches the database.
 */
trait GeneratesPrefixedPublicId
{
    private const PUBLIC_ID_LETTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    private const PUBLIC_ID_CHARACTERS = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    protected static function generatePrefixedPublicId(int $prefixId, string $column, int $maxLength): string
    {
        $prefix = (string) $prefixId;
        $baseLength = max(3, 6 - strlen($prefix));
        $maxAttempts = 20;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            // After half the attempts the scope is crowded: add a character when the column allows it.
            $length = $baseLength;
            if ($attempt >= $maxAttempts / 2 && strlen($prefix) + $baseLength + 1 <= $maxLength) {
                $length++;
            }

            $candidate = $prefix.self::randomPublicIdSuffix($length);

            $exists = static::query()
                ->withoutGlobalScopes()
                ->where($column, $candidate)
                ->exists();

            if (! $exists) {
                return $candidate;
            }
        }

        throw new RuntimeException("Unable to generate a unique {$column}.");
    }

    private static function randomPublicIdSuffix(int $length): string
    {
        $suffix = self::PUBLIC_ID_LETTERS[random_int(0, strlen(self::PUBLIC_ID_LETTERS) - 1)];

        for ($i = 1; $i < $length; $i++) {
            $suffix .= self::PUBLIC_ID_CHARACTERS[random_int(0, strlen(self::PUBLIC_ID_CHARACTERS) - 1)];
        }

        return $suffix;
    }
}
