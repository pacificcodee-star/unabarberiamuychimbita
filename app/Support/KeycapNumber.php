<?php

namespace App\Support;

final class KeycapNumber
{
    private const DIGITS = [
        '0' => '0️⃣',
        '1' => '1️⃣',
        '2' => '2️⃣',
        '3' => '3️⃣',
        '4' => '4️⃣',
        '5' => '5️⃣',
        '6' => '6️⃣',
        '7' => '7️⃣',
        '8' => '8️⃣',
        '9' => '9️⃣',
    ];

    /** 1 → 1️⃣, 10 → 🔟, 98 → 9️⃣8️⃣. */
    public static function format(int|string $value): string
    {
        $digits = (string) $value;

        if (preg_match('/\A[0-9]+\z/', $digits) !== 1) {
            return $digits;
        }

        if ($digits === '10') {
            return '🔟';
        }

        return implode('', array_map(fn (string $digit) => self::DIGITS[$digit], str_split($digits)));
    }

    /** Acepta dígitos normales ("1", "98") y emojis de número ("1️⃣", "9️⃣8️⃣", "🔟"). */
    public static function parse(string $text): ?int
    {
        $text = trim($text);

        if ($text === '') {
            return null;
        }

        if (preg_match('/\A(\d{1,3})\z/', $text, $match) === 1) {
            return (int) $match[1];
        }

        $compact = (string) preg_replace('/[\s\x{FE0F}\x{FE0E}]+/u', '', $text);

        if ($compact === '') {
            return null;
        }

        $compact = str_replace('🔟', '10', $compact);
        $compact = (string) preg_replace('/\x{20E3}/u', '', $compact);

        return preg_match('/\A\d{1,3}\z/', $compact) === 1 ? (int) $compact : null;
    }
}
