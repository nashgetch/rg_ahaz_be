<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Phone numbers kept for testing, in any environment including production:
 * they sign in with the last six digits of the number as the login code (no
 * SMS is sent) and play without a subscription.
 *
 * Set TEST_PHONE_NUMBERS to a comma-separated list. Empty, the default, turns
 * this off. Anyone who knows a listed number can sign in as it, so list only
 * numbers set aside for testing, never a real player's.
 */
final class TestPhones
{
    /** @var array<string, true>|null */
    private static ?array $numbers = null;

    public static function has(?string $phone): bool
    {
        if ($phone === null || $phone === '') {
            return false;
        }

        return isset(self::numbers()[EthiopianPhone::normalize($phone)]);
    }

    /** The code a test number signs in with: its last six digits. */
    public static function code(string $phone): string
    {
        return substr(preg_replace('/\D/', '', EthiopianPhone::normalize($phone)) ?? '', -6);
    }

    /** @return array<string, true> */
    private static function numbers(): array
    {
        if (self::$numbers !== null) {
            return self::$numbers;
        }

        $numbers = [];
        foreach (explode(',', (string) config('services.test_phones.numbers', '')) as $raw) {
            $phone = EthiopianPhone::normalize(trim($raw));
            if (trim($raw) !== '' && EthiopianPhone::isValid($phone)) {
                $numbers[$phone] = true;
            }
        }

        return self::$numbers = $numbers;
    }

    /** Forget the cached list (tests change the config between cases). */
    public static function flush(): void
    {
        self::$numbers = null;
    }
}
