<?php

declare(strict_types=1);

namespace IvoWmg\Borica\Support;

/**
 * Cyrillic and accented letters to plain Latin, then anything left that is not ASCII is dropped.
 *
 * The 3DS directory server rejects non-Latin characters in the cardholder and
 * address fields of M_INFO, and answers RC -19 without naming the field. A
 * Bulgarian shop hits this on its first real customer.
 *
 * Transliterating is not enough on its own: characters like № and — survive
 * most tables and fail just as hard, so the pass ends by stripping whatever
 * is still outside ASCII.
 */
final class Latin
{
    /** @var array<string, string> */
    private const MAP = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e',
        'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l',
        'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's',
        'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'ts', 'ч' => 'ch',
        'ш' => 'sh', 'щ' => 'sht', 'ъ' => 'a', 'ь' => 'y', 'ю' => 'yu', 'я' => 'ya',
        'А' => 'A', 'Б' => 'B', 'В' => 'V', 'Г' => 'G', 'Д' => 'D', 'Е' => 'E',
        'Ж' => 'Zh', 'З' => 'Z', 'И' => 'I', 'Й' => 'Y', 'К' => 'K', 'Л' => 'L',
        'М' => 'M', 'Н' => 'N', 'О' => 'O', 'П' => 'P', 'Р' => 'R', 'С' => 'S',
        'Т' => 'T', 'У' => 'U', 'Ф' => 'F', 'Х' => 'H', 'Ц' => 'Ts', 'Ч' => 'Ch',
        'Ш' => 'Sh', 'Щ' => 'Sht', 'Ъ' => 'A', 'Ь' => 'Y', 'Ю' => 'Yu', 'Я' => 'Ya',
    ];

    /**
     * Cyrillic letters Bulgarian does not have, and Latin ones with marks.
     * Dropping them turned "José Müller" into "Jos Mller".
     *
     * @var array<string, string>
     */
    private const FOREIGN = [
        'ы' => 'y', 'э' => 'e', 'ё' => 'yo', 'і' => 'i', 'ї' => 'yi', 'є' => 'ye', 'ґ' => 'g', 'ў' => 'u',
        'Ы' => 'Y', 'Э' => 'E', 'Ё' => 'Yo', 'І' => 'I', 'Ї' => 'Yi', 'Є' => 'Ye', 'Ґ' => 'G', 'Ў' => 'U',
        'ђ' => 'dj', 'ј' => 'j', 'љ' => 'lj', 'њ' => 'nj', 'ћ' => 'c', 'џ' => 'dz', 'ѓ' => 'gj', 'ќ' => 'kj', 'ѕ' => 'dz',
        'Ђ' => 'Dj', 'Ј' => 'J', 'Љ' => 'Lj', 'Њ' => 'Nj', 'Ћ' => 'C', 'Џ' => 'Dz', 'Ѓ' => 'Gj', 'Ќ' => 'Kj', 'Ѕ' => 'Dz',
        'à' => 'a', 'À' => 'A', 'á' => 'a', 'Á' => 'A', 'â' => 'a', 'Â' => 'A',
        'ã' => 'a', 'Ã' => 'A', 'ä' => 'a', 'Ä' => 'A', 'å' => 'a', 'Å' => 'A',
        'ā' => 'a', 'Ā' => 'A', 'ă' => 'a', 'Ă' => 'A', 'ą' => 'a', 'Ą' => 'A',
        'ç' => 'c', 'Ç' => 'C', 'ć' => 'c', 'Ć' => 'C', 'ĉ' => 'c', 'Ĉ' => 'C',
        'ċ' => 'c', 'Ċ' => 'C', 'č' => 'c', 'Č' => 'C',
        'ď' => 'd', 'Ď' => 'D', 'đ' => 'd', 'Đ' => 'D', 'ð' => 'd', 'Ð' => 'D',
        'è' => 'e', 'È' => 'E', 'é' => 'e', 'É' => 'E', 'ê' => 'e', 'Ê' => 'E',
        'ë' => 'e', 'Ë' => 'E', 'ē' => 'e', 'Ē' => 'E', 'ĕ' => 'e', 'Ĕ' => 'E',
        'ė' => 'e', 'Ė' => 'E', 'ę' => 'e', 'Ę' => 'E', 'ě' => 'e', 'Ě' => 'E',
        'ĝ' => 'g', 'Ĝ' => 'G', 'ğ' => 'g', 'Ğ' => 'G', 'ġ' => 'g', 'Ġ' => 'G',
        'ģ' => 'g', 'Ģ' => 'G',
        'ĥ' => 'h', 'Ĥ' => 'H', 'ħ' => 'h', 'Ħ' => 'H',
        'ì' => 'i', 'Ì' => 'I', 'í' => 'i', 'Í' => 'I', 'î' => 'i', 'Î' => 'I',
        'ï' => 'i', 'Ï' => 'I', 'ĩ' => 'i', 'Ĩ' => 'I', 'ī' => 'i', 'Ī' => 'I',
        'ĭ' => 'i', 'Ĭ' => 'I', 'į' => 'i', 'Į' => 'I', 'ı' => 'i', 'İ' => 'I',
        'ĵ' => 'j', 'Ĵ' => 'J',
        'ķ' => 'k', 'Ķ' => 'K',
        'ĺ' => 'l', 'Ĺ' => 'L', 'ļ' => 'l', 'Ļ' => 'L', 'ľ' => 'l', 'Ľ' => 'L',
        'ŀ' => 'l', 'Ŀ' => 'L', 'ł' => 'l', 'Ł' => 'L',
        'ñ' => 'n', 'Ñ' => 'N', 'ń' => 'n', 'Ń' => 'N', 'ņ' => 'n', 'Ņ' => 'N',
        'ň' => 'n', 'Ň' => 'N', 'ŋ' => 'n', 'Ŋ' => 'N',
        'ò' => 'o', 'Ò' => 'O', 'ó' => 'o', 'Ó' => 'O', 'ô' => 'o', 'Ô' => 'O',
        'õ' => 'o', 'Õ' => 'O', 'ö' => 'o', 'Ö' => 'O', 'ø' => 'o', 'Ø' => 'O',
        'ō' => 'o', 'Ō' => 'O', 'ŏ' => 'o', 'Ŏ' => 'O', 'ő' => 'o', 'Ő' => 'O',
        'ŕ' => 'r', 'Ŕ' => 'R', 'ŗ' => 'r', 'Ŗ' => 'R', 'ř' => 'r', 'Ř' => 'R',
        'ś' => 's', 'Ś' => 'S', 'ŝ' => 's', 'Ŝ' => 'S', 'ş' => 's', 'Ş' => 'S',
        'š' => 's', 'Š' => 'S', 'ș' => 's', 'Ș' => 'S',
        'ţ' => 't', 'Ţ' => 'T', 'ť' => 't', 'Ť' => 'T', 'ŧ' => 't', 'Ŧ' => 'T',
        'ț' => 't', 'Ț' => 'T',
        'ù' => 'u', 'Ù' => 'U', 'ú' => 'u', 'Ú' => 'U', 'û' => 'u', 'Û' => 'U',
        'ü' => 'u', 'Ü' => 'U', 'ũ' => 'u', 'Ũ' => 'U', 'ū' => 'u', 'Ū' => 'U',
        'ŭ' => 'u', 'Ŭ' => 'U', 'ů' => 'u', 'Ů' => 'U', 'ű' => 'u', 'Ű' => 'U',
        'ų' => 'u', 'Ų' => 'U', 'ư' => 'u', 'Ư' => 'U',
        'ŵ' => 'w', 'Ŵ' => 'W',
        'ý' => 'y', 'Ý' => 'Y', 'ÿ' => 'y', 'Ÿ' => 'Y', 'ŷ' => 'y', 'Ŷ' => 'Y',
        'ź' => 'z', 'Ź' => 'Z', 'ż' => 'z', 'Ż' => 'Z', 'ž' => 'z', 'Ž' => 'Z',
        'ß' => 'ss', 'æ' => 'ae', 'Æ' => 'AE', 'œ' => 'oe', 'Œ' => 'OE', 'þ' => 'th', 'Þ' => 'Th',
    ];

    /**
     * Punctuation that survives the letter table and would otherwise be
     * dropped silently. № in particular appears in almost every Bulgarian
     * street address, and losing it turns "Vitosha No 5" into "Vitosha 5".
     *
     * @var array<string, string>
     */
    private const SYMBOLS = [
        '№' => 'No ', '—' => '-', '–' => '-', '−' => '-',
        '„' => '"', '“' => '"', '”' => '"', '«' => '"', '»' => '"',
        '’' => "'", '‘' => "'", '…' => '...', "\u{00A0}" => ' ',
    ];

    /**
     * @param  int|null  $maxLength  Truncate after conversion — the byte count
     *                               only settles once the Cyrillic is gone.
     */
    public static function convert(?string $value, ?int $maxLength = null): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $value = strtr($value, self::SYMBOLS + self::MAP + self::FOREIGN);

        // Accents typed as separate marks go too: the letter under them stays.
        // So does whatever the tables missed — other alphabets, emoji.
        $value = preg_replace('/[^\x20-\x7E]/', '', $value) ?? '';
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');

        if ($maxLength !== null && $value !== '') {
            $value = substr($value, 0, $maxLength);
        }

        return $value;
    }
}
