<?php

namespace App\Support;

use App\Rules\FullName;

/**
 * A patient's name, normalised so the same person typed two ways compares
 * equal: «إسراء محمد عبد الله» and «اسراء محمد عبدالله» give one key.
 *
 *  - أ إ آ ٱ → ا, ة → ه, ى → ي; tashkeel and tatweel dropped;
 *  - «عبد ال…» and «عبد …» joined into one word;
 *  - spaces collapsed, Latin lower-cased.
 *
 * Null for a name of fewer than three parts: «منى أحمد» matches too many
 * people to say anything (FullName::MIN_PARTS).
 *
 * Cut to the column's length (`patients.name_key`, 191): a name may run to
 * 255 characters, and no two people differ only past the 191st.
 */
final class NameKey
{
    public const MAX_LENGTH = 191;

    public static function for(?string $name): ?string
    {
        $name = self::normalise($name);

        if ($name === null) {
            return null;
        }

        if (count(explode(' ', $name)) < FullName::MIN_PARTS) {
            return null;
        }

        return rtrim(mb_substr($name, 0, self::MAX_LENGTH));
    }

    /**
     * Whether two names are the same once normalised, however short. For
     * telling apart the few people on one phone, where «منى أحمد» is plenty;
     * across the clinic use for(), which needs three parts.
     */
    public static function same(?string $a, ?string $b): bool
    {
        $a = self::normalise($a);

        return $a !== null && $a === self::normalise($b);
    }

    private static function normalise(?string $name): ?string
    {
        $name = trim((string) $name);

        if ($name === '') {
            return null;
        }

        $name = mb_strtolower($name);
        // Tashkeel, superscript alef and tatweel.
        $name = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $name);
        $name = strtr($name, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);
        $name = preg_replace('/\s+/u', ' ', $name);
        // «عبد الله» and «عبد الرحمن» are one name each.
        $name = preg_replace('/(^|\s)عبد\s+(?=\S)/u', '$1عبد', $name);

        return trim($name);
    }
}
