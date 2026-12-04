<?php

declare(strict_types=1);

namespace Shop2Topup\Internal;

/**
 * Case- and accent-insensitive matching for catalog->find(), without needing ext-intl or ext-mbstring.
 *
 * @internal
 */
final class Text
{
    /** Latin letters with marks → their base letter (lower case). Used with or without ext-intl. */
    private const FOLD = [
        'À' => 'a', 'Á' => 'a', 'Â' => 'a', 'Ã' => 'a', 'Ä' => 'a', 'Å' => 'a', 'Ā' => 'a', 'Ă' => 'a', 'Ą' => 'a',
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ā' => 'a', 'ă' => 'a', 'ą' => 'a',
        'Æ' => 'ae', 'æ' => 'ae',
        'Ç' => 'c', 'Ć' => 'c', 'Ĉ' => 'c', 'Ċ' => 'c', 'Č' => 'c', 'ç' => 'c', 'ć' => 'c', 'ĉ' => 'c', 'ċ' => 'c', 'č' => 'c',
        'Ď' => 'd', 'Đ' => 'd', 'ď' => 'd', 'đ' => 'd', 'Ð' => 'd', 'ð' => 'd',
        'È' => 'e', 'É' => 'e', 'Ê' => 'e', 'Ë' => 'e', 'Ē' => 'e', 'Ĕ' => 'e', 'Ė' => 'e', 'Ę' => 'e', 'Ě' => 'e',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e', 'ĕ' => 'e', 'ė' => 'e', 'ę' => 'e', 'ě' => 'e',
        'Ĝ' => 'g', 'Ğ' => 'g', 'Ġ' => 'g', 'Ģ' => 'g', 'ĝ' => 'g', 'ğ' => 'g', 'ġ' => 'g', 'ģ' => 'g',
        'Ĥ' => 'h', 'Ħ' => 'h', 'ĥ' => 'h', 'ħ' => 'h',
        'Ì' => 'i', 'Í' => 'i', 'Î' => 'i', 'Ï' => 'i', 'Ĩ' => 'i', 'Ī' => 'i', 'Ĭ' => 'i', 'Į' => 'i', 'İ' => 'i',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ĩ' => 'i', 'ī' => 'i', 'ĭ' => 'i', 'į' => 'i', 'ı' => 'i',
        'Ĵ' => 'j', 'ĵ' => 'j', 'Ķ' => 'k', 'ķ' => 'k',
        'Ĺ' => 'l', 'Ļ' => 'l', 'Ľ' => 'l', 'Ŀ' => 'l', 'Ł' => 'l', 'ĺ' => 'l', 'ļ' => 'l', 'ľ' => 'l', 'ŀ' => 'l', 'ł' => 'l',
        'Ñ' => 'n', 'Ń' => 'n', 'Ņ' => 'n', 'Ň' => 'n', 'ñ' => 'n', 'ń' => 'n', 'ņ' => 'n', 'ň' => 'n',
        'Ò' => 'o', 'Ó' => 'o', 'Ô' => 'o', 'Õ' => 'o', 'Ö' => 'o', 'Ø' => 'o', 'Ō' => 'o', 'Ŏ' => 'o', 'Ő' => 'o',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'ō' => 'o', 'ŏ' => 'o', 'ő' => 'o',
        'Œ' => 'oe', 'œ' => 'oe',
        'Ŕ' => 'r', 'Ŗ' => 'r', 'Ř' => 'r', 'ŕ' => 'r', 'ŗ' => 'r', 'ř' => 'r',
        'Ś' => 's', 'Ŝ' => 's', 'Ş' => 's', 'Š' => 's', 'Ș' => 's', 'ś' => 's', 'ŝ' => 's', 'ş' => 's', 'š' => 's', 'ș' => 's', 'ß' => 'ss',
        'Ţ' => 't', 'Ť' => 't', 'Ŧ' => 't', 'Ț' => 't', 'ţ' => 't', 'ť' => 't', 'ŧ' => 't', 'ț' => 't',
        'Ù' => 'u', 'Ú' => 'u', 'Û' => 'u', 'Ü' => 'u', 'Ũ' => 'u', 'Ū' => 'u', 'Ŭ' => 'u', 'Ů' => 'u', 'Ű' => 'u', 'Ų' => 'u',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ũ' => 'u', 'ū' => 'u', 'ŭ' => 'u', 'ů' => 'u', 'ű' => 'u', 'ų' => 'u',
        'Ŵ' => 'w', 'ŵ' => 'w',
        'Ý' => 'y', 'Ÿ' => 'y', 'Ŷ' => 'y', 'ý' => 'y', 'ÿ' => 'y', 'ŷ' => 'y',
        'Ź' => 'z', 'Ż' => 'z', 'Ž' => 'z', 'ź' => 'z', 'ż' => 'z', 'ž' => 'z',
        'Þ' => 'th', 'þ' => 'th',
    ];

    private function __construct()
    {
    }

    /**
     * Lower case, marks removed, runs of white space collapsed, trimmed.
     *
     * @param bool $useExtensions false forces the built-in table only (tests the path a host without intl/mbstring takes)
     */
    public static function fold(string $text, bool $useExtensions = true): string
    {
        $s = strtr($text, self::FOLD);
        if ($useExtensions && class_exists(\Normalizer::class)) {
            $d = \Normalizer::normalize($s, \Normalizer::FORM_D);
            if (is_string($d)) {
                $stripped = preg_replace('/\p{Mn}+/u', '', $d);
                if (is_string($stripped)) {
                    $s = $stripped;
                }
            }
        }
        if ($useExtensions && function_exists('mb_strtolower')) {
            $s = mb_strtolower($s, 'UTF-8');
        } else {
            $s = strtolower($s);
        }
        $collapsed = preg_replace('/\s+/u', ' ', $s);
        if (!is_string($collapsed)) {
            $collapsed = (string) preg_replace('/\s+/', ' ', $s);
        }
        return trim($collapsed);
    }
}
