<?php

use App\Support\Phone;

it('stores every usual way of writing a mobile number in one form', function (string $typed) {
    expect(Phone::normalize($typed))->toBe('07801234567');
})->with([
    'local' => '07801234567',
    'without the zero' => '7801234567',
    'international' => '+9647801234567',
    'international with 00' => '009647801234567',
    'international, no sign' => '9647801234567',
    'international keeping the zero' => '+96407801234567',
    'arabic digits' => '٠٧٨٠١٢٣٤٥٦٧',
    'persian digits' => '۰۷۸۰۱۲۳۴۵۶۷',
    'separators' => ' (0780) 123-4567 ',
    'hidden direction marks' => "\u{202A}0780 123 4567\u{202C}",
]);

it('treats an empty phone as no phone', function (mixed $typed) {
    expect(Phone::normalize($typed))->toBeNull();
})->with([null, '', '   ', ' - ']);

it('leaves a wrong number for the validation rule to refuse', function (string $typed) {
    expect(Phone::normalize($typed))->not->toMatch(Phone::PATTERN);
})->with(['0780123456', '078012345678', '06801234567', 'abc', "07801234567\n9", '07801234567x']);

it('searches for an unfinished number as it is stored', function (string $typed, array $terms) {
    expect(Phone::searchTerms($typed))->toBe($terms);
})->with([
    'start of a number' => ['0780 12', ['078012']],
    'without the zero' => ['78012', ['78012']],
    'arabic digits' => ['٠٧٨٠', ['0780']],
    'a whole number' => ['+964 780 123 4567', ['07801234567']],
    'unfinished international' => ['+964 780 12', ['96478012', '078012']],
    'unfinished international keeping the zero' => ['+964 0780', ['9640780', '0780']],
    // 00964 قد تكون وسط الرقم أيضاً
    'unfinished international with 00' => ['0096478012', ['0096478012', '078012']],
    'the country code alone' => ['+964', ['964']],
    // آخر أربعة أرقام لا تصير «07» فيظهر الجميع
    'the same digits without a sign' => ['9647', ['9647']],
    'a name' => ['أحمد', []],
    'a name with digits' => ['أحمد 2', []],
    'nothing' => [' - ', []],
    'a lone sign' => ['+', []],
]);

it('does not touch a value that is not text', function () {
    expect(Phone::normalize(['07801234567']))->toBe(['07801234567']);
});
