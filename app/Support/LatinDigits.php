<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Reads a number typed on an Arabic keyboard: the Arabic-Indic digits
 * (٠–٩, U+0660–U+0669) and the Eastern Arabic-Indic ones (۰–۹, U+06F0–U+06F9)
 * become 0–9, and the Arabic decimal separator ٫ (U+066B) becomes a dot.
 * Everything else is kept as typed, so a wrong value is still refused by
 * the validation that follows.
 */
final class LatinDigits
{
    /**
     * @var array<string, string>
     */
    private const array Map = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٫' => '.',
    ];

    public static function of(string $text): string
    {
        return strtr($text, self::Map);
    }
}
