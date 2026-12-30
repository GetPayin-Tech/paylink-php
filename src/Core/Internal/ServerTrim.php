<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Internal;

/**
 * Text normalization GetPayIn applies before it checks a signature, so the
 * value you sign is the value it verifies.
 *
 * GetPayIn strips from both ends of every text value it receives (except
 * `return_state`) all Unicode white space, NUL, and the invisible characters that
 * text pasted from a web page or a chat can carry: no-break space, soft hyphen,
 * zero-width space and joiners, left-to-right and right-to-left marks, the Arabic
 * letter mark, the ideographic space, the byte order mark and the rest of the set
 * Laravel's `Str::trim` removes. PHP's `trim()` misses most of them, and a value
 * that is signed untrimmed then fails verification.
 */
final class ServerTrim
{
    /**
     * The code point ranges GetPayIn strips, as inclusive `[low, high]` pairs.
     *
     * @var array<int, array{0: int, 1: int}>
     */
    private const RANGES = [
        [0x0000, 0x0000],
        [0x0009, 0x000D],
        [0x0020, 0x0020],
        [0x0085, 0x0085],
        [0x00A0, 0x00A0],
        [0x00AD, 0x00AD],
        [0x034F, 0x034F],
        [0x061C, 0x061C],
        [0x115F, 0x1160],
        [0x1680, 0x1680],
        [0x17B4, 0x17B5],
        [0x180E, 0x180E],
        [0x2000, 0x200F],
        [0x2028, 0x2029],
        [0x202F, 0x202F],
        [0x205F, 0x2065],
        [0x206A, 0x206F],
        [0x2800, 0x2800],
        [0x3000, 0x3000],
        [0x3164, 0x3164],
        [0xFEFF, 0xFEFF],
        [0xFFA0, 0xFFA0],
        [0x1D159, 0x1D159],
        [0x1D173, 0x1D17A],
        [0xE0020, 0xE0020],
    ];

    /**
     * Trim a text value exactly as GetPayIn does. Characters are read as
     * whole code points, so a character outside the Basic Multilingual Plane is
     * never cut in half. A value that is not valid UTF-8 is returned unchanged:
     * it cannot be sent as JSON anyway.
     */
    public static function trim(string $value): string
    {
        $characters = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);

        if ($characters === false) {
            return $value;
        }

        $start = 0;
        $end = count($characters);

        while ($start < $end && self::isTrimmed($characters[$start])) {
            $start++;
        }

        while ($end > $start && self::isTrimmed($characters[$end - 1])) {
            $end--;
        }

        return implode('', array_slice($characters, $start, $end - $start));
    }

    /**
     * Upper-case ASCII letters only. A
     * locale-aware upper-casing would also change letters such as `ß` or `ı`,
     * which GetPayIn leaves alone.
     */
    public static function asciiUpperCase(string $value): string
    {
        return strtoupper($value);
    }

    private static function isTrimmed(string $character): bool
    {
        $codePoint = self::codePoint($character);

        foreach (self::RANGES as [$low, $high]) {
            if ($codePoint >= $low && $codePoint <= $high) {
                return true;
            }
        }

        return false;
    }

    /** The code point of one UTF-8 encoded character. */
    private static function codePoint(string $character): int
    {
        $bytes = array_values(unpack('C*', $character) ?: [0]);
        $first = $bytes[0];

        return match (count($bytes)) {
            1 => $first,
            2 => (($first & 0x1F) << 6) | ($bytes[1] & 0x3F),
            3 => (($first & 0x0F) << 12) | (($bytes[1] & 0x3F) << 6) | ($bytes[2] & 0x3F),
            default => (($first & 0x07) << 18) | (($bytes[1] & 0x3F) << 12) | (($bytes[2] & 0x3F) << 6) | ($bytes[3] & 0x3F),
        };
    }
}
