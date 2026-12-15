<?php

namespace App\Support;

/**
 * هاتف العميل: يُقبل كما يُكتب عادةً (أرقام عربية، فواصل، ‎+964) ويُحفظ بصيغة واحدة 07XXXXXXXXX.
 */
final class Phone
{
    public const PATTERN = '/^07\d{9}$/D';

    public const MESSAGE = 'رقم الهاتف يجب أن يتكون من 11 رقماً ويبدأ بـ 07';

    /**
     * يعيد null للحقل الفارغ. الرقم غير الصالح يعود منظّفاً كما هو لترفضه قاعدة التحقق.
     */
    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value) && ! is_int($value)) {
            return $value;
        }

        $digits = ArabicText::latinDigits(ArabicText::clean((string) $value));
        $digits = preg_replace('/[\s\-().\/]+/u', '', $digits) ?? $digits;

        if ($digits === '') {
            return null;
        }
        if (preg_match('/^(?:(?:\+|00)?9640?|0?)(7\d{9})$/D', $digits, $match)) {
            return '0'.$match[1];
        }

        return $digits;
    }

    /**
     * ما يُبحث عنه في الهواتف المحفوظة، ولو لم يكتمل الرقم: «+964 780 12» بداية رقم محفوظ 078012….
     * ويُبحث عن الأرقام كما كُتبت أيضاً، فـ «00964» قد تكون وسط الرقم.
     *
     * @return list<string>
     */
    public static function searchTerms(string $text): array
    {
        $number = (string) self::normalize($text);
        $local = preg_replace('/^(?:\+|00)9640?(?=7)/', '0', $number);

        return array_values(array_unique(array_filter([ltrim($number, '+'), $local], ctype_digit(...))));
    }
}
