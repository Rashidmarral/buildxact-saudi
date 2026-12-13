<?php

namespace App\Support;

/**
 * Code 128 (subset B) as an inline SVG, so labels print crisp at any size
 * with no image library. Patterns are the standard 107-entry table (modules:
 * 1 = bar, 0 = space); values 0-105 are symbols, then the stop pattern.
 * Subset B covers every printable ASCII character, which is all an item
 * barcode or SKU contains.
 */
class Code128Svg
{
    private const PATTERNS = [
        '11011001100', '11001101100', '11001100110', '10010011000',
        '10010001100', '10001001100', '10011001000', '10011000100',
        '10001100100', '11001001000', '11001000100', '11000100100',
        '10110011100', '10011011100', '10011001110', '10111001100',
        '10011101100', '10011100110', '11001110010', '11001011100',
        '11001001110', '11011100100', '11001110100', '11101101110',
        '11101001100', '11100101100', '11100100110', '11101100100',
        '11100110100', '11100110010', '11011011000', '11011000110',
        '11000110110', '10100011000', '10001011000', '10001000110',
        '10110001000', '10001101000', '10001100010', '11010001000',
        '11000101000', '11000100010', '10110111000', '10110001110',
        '10001101110', '10111011000', '10111000110', '10001110110',
        '11101110110', '11010001110', '11000101110', '11011101000',
        '11011100010', '11011101110', '11101011000', '11101000110',
        '11100010110', '11101101000', '11101100010', '11100011010',
        '11101111010', '11001000010', '11110001010', '10100110000',
        '10100001100', '10010110000', '10010000110', '10000101100',
        '10000100110', '10110010000', '10110000100', '10011010000',
        '10011000010', '10000110100', '10000110010', '11000010010',
        '11001010000', '11110111010', '11000010100', '10001111010',
        '10100111100', '10010111100', '10010011110', '10111100100',
        '10011110100', '10011110010', '11110100100', '11110010100',
        '11110010010', '11011011110', '11011110110', '11110110110',
        '10101111000', '10100011110', '10001011110', '10111101000',
        '10111100010', '11110101000', '11110100010', '10111011110',
        '10111101110', '11101011110', '11110101110', '11010000100',
        '11010010000', '11010011100',
    ];

    private const STOP = '1100011101011';

    /** True when every character can be encoded (printable ASCII). */
    public static function canEncode(string $text): bool
    {
        return $text !== '' && preg_match('/^[\x20-\x7E]+$/', $text) === 1;
    }

    /** The bar/space modules for $text, as a string of 1s and 0s. */
    public static function modules(string $text): string
    {
        $values = [104]; // Start B
        foreach (str_split($text) as $ch) {
            $values[] = ord($ch) - 32;
        }
        $sum = $values[0];
        for ($i = 1; $i < count($values); $i++) {
            $sum += $values[$i] * $i;
        }
        $values[] = $sum % 103;

        return implode('', array_map(fn ($v) => self::PATTERNS[$v], $values)).self::STOP;
    }

    /**
     * Returns an <svg> sized to fill its container's width ($height in px);
     * 10 empty modules (the quiet zone) sit on each side so scanners lock on.
     */
    public static function svg(string $text, int $height = 40): string
    {
        $modules = self::modules($text);
        $quiet = 10;
        $width = strlen($modules) + 2 * $quiet;
        $bars = '';
        $i = 0;
        $len = strlen($modules);
        while ($i < $len) {
            if ($modules[$i] === '1') {
                $start = $i;
                while ($i < $len && $modules[$i] === '1') {
                    $i++;
                }
                $bars .= 'M'.($start + $quiet).' 0h'.($i - $start).'v'.$height.'h-'.($i - $start).'z';
            } else {
                $i++;
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$width.' '.$height.'" preserveAspectRatio="none" width="100%" height="'.$height.'" role="img" aria-label="'.e($text).'"><path d="'.$bars.'" fill="#000"/></svg>';
    }
}
