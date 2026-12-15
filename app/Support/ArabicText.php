<?php

namespace App\Support;

/**
 * مطابقة الأسماء العربية كما يكتبها الناس: «أحمد» و«احمد»، «فاطمة» و«فاطمه»، «مصطفى» و«مصطفي».
 * ترتيب قاعدة البيانات يعدّها مختلفة، فتُطوى الحروف في الطرفين قبل المقارنة.
 */
final class ArabicText
{
    private const LETTERS = [
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا',
        'ة' => 'ه', 'ى' => 'ي', 'ی' => 'ي', 'ئ' => 'ي', 'ؤ' => 'و',
        'ک' => 'ك', 'گ' => 'ك', 'چ' => 'ج', 'پ' => 'ب', 'ڤ' => 'ف',
    ];

    /** التطويل والتشكيل. */
    private const MARKS = [
        "\u{0640}", "\u{064B}", "\u{064C}", "\u{064D}", "\u{064E}",
        "\u{064F}", "\u{0650}", "\u{0651}", "\u{0652}",
    ];

    /** «عبد الحسين» و«عبدالحسين»، و«أبو علي» و«ابوعلي» اسم واحد. تُطبَّق بعد طيّ الحروف. */
    private const JOINED = ['عبد ' => 'عبد', 'ابو ' => 'ابو'];

    private const DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    public static function latinDigits(string $text): string
    {
        return strtr($text, self::DIGITS);
    }

    /**
     * «2026-03-11 12:15 ص»: ص وم بدل AM وPM، كما تعرض الواجهة الأوقات.
     * يوضع في عنصر له dir="rtl" (أو خلية اتجاهها من اليمين لا يسبق التاريخ فيها نص عربي)، فيُقرأ التاريخ ثم الساعة ثم ص أو م.
     * بعد نص عربي في السطر نفسه بلا عزل يُقلب التاريخ (15-12-2026)، ومع dir="ltr" تصير ص أو م أول ما يُقرأ.
     */
    public static function dateTime(\DateTimeInterface $time): string
    {
        return $time->format('Y-m-d h:i').' '.((int) $time->format('G') < 12 ? 'ص' : 'م');
    }

    /** مسافات مفردة وبلا محارف خفية (علامات الاتجاه والتحكم)، كما يُحفظ الاسم. */
    public static function clean(string $text): string
    {
        $text = preg_replace('/(?![\t-\r])[\p{Cc}\p{Cf}]/u', '', $text) ?? $text;

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    public static function fold(string $text): string
    {
        $text = str_replace(self::MARKS, '', self::clean($text));

        return mb_strtolower(strtr(strtr($text, self::LETTERS), self::JOINED));
    }

    /**
     * نفس طيّ fold() على عمود في قاعدة البيانات.
     * $column اسم ثابت من الكود، ولا يُمرَّر إليه نص من المستخدم أبداً.
     */
    public static function foldSql(string $column): string
    {
        $sql = $column;
        foreach (self::MARKS as $mark) {
            $sql = "REPLACE({$sql}, '{$mark}', '')";
        }
        foreach ([...self::LETTERS, ...self::JOINED] as $from => $to) {
            $sql = "REPLACE({$sql}, '{$from}', '{$to}')";
        }

        return "LOWER({$sql})";
    }

    /** قيمة بحث «يحتوي» آمنة مع LIKE ? ESCAPE '!' */
    public static function likeContains(string $term): string
    {
        return '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }
}
