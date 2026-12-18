<?php

namespace App\Services\Search;

/**
 * Normalizes airport/city names to plain ASCII for news queries and token matching.
 *
 * Handles the Turkish dotted/dotless I (İstanbul) stored in the airports table,
 * plus common European diacritics, so "İstanbul Airport" yields the news phrase
 * "Istanbul Airport" and tokenized distinctive words match article text.
 */
class AirportNameNormalizer
{
    /**
     * @var array<string, string>
     */
    private const Replacements = [
        'İ' => 'I',
        'ı' => 'i',
        'ğ' => 'g',
        'Ğ' => 'G',
        'ş' => 's',
        'Ş' => 'S',
        'ç' => 'c',
        'Ç' => 'C',
        'ö' => 'o',
        'Ö' => 'O',
        'ü' => 'u',
        'Ü' => 'U',
        'â' => 'a',
        'Â' => 'A',
        'ê' => 'e',
        'Ê' => 'E',
        'î' => 'i',
        'Î' => 'I',
        'ô' => 'o',
        'Ô' => 'O',
        'û' => 'u',
        'Û' => 'U',
        'ã' => 'a',
        'Ã' => 'A',
        'õ' => 'o',
        'Õ' => 'O',
        'à' => 'a',
        'á' => 'a',
        'Á' => 'A',
        'é' => 'e',
        'É' => 'E',
        'í' => 'i',
        'ó' => 'o',
        'ú' => 'u',
        'ñ' => 'n',
        'Ñ' => 'N',
        'ä' => 'a',
        'Ä' => 'A',
        'ë' => 'e',
        'ï' => 'i',
        'ÿ' => 'y',
        'ß' => 'ss',
        'ø' => 'o',
        'Ø' => 'O',
        'å' => 'a',
        'Å' => 'A',
        'æ' => 'ae',
        'Æ' => 'Ae',
        'œ' => 'oe',
        'Œ' => 'Oe',
        'đ' => 'd',
        'Đ' => 'D',
        'ł' => 'l',
        'Ł' => 'L',
        'ŋ' => 'n',
        'ŧ' => 't',
        'ħ' => 'h',
    ];

    public static function normalize(string $name): string
    {
        $normalized = strtr($name, self::Replacements);

        if (function_exists('iconv') && preg_match('/[^\x20-\x7E]/', $normalized)) {
            $converted = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $normalized);

            if ($converted !== false) {
                $normalized = $converted;
            }
        }

        return trim($normalized);
    }
}
