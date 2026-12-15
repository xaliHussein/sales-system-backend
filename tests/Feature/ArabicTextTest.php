<?php

use App\Support\ArabicText;
use Illuminate\Support\Facades\DB;

dataset('spellings', [
    ['أحمد', 'احمد'],
    ['إبراهيم', 'ابراهيم'],
    ['فاطمة', 'فاطمه'],
    ['مصطفى', 'مصطفي'],
    ['مُحَمَّد', 'محمد'],
    ['محمـــد', 'محمد'],
    ['رؤى', 'روي'],
    ['گاطع', 'كاطع'],
    ['Ali', 'ali'],
    ['عبد الحسين', 'عبدالحسين'],
    ['عبد الله كاظم', 'عبدالله كاظم'],
    ['أبو علي', 'ابوعلي'],
]);

it('folds the spellings of one name to the same text', function (string $one, string $two) {
    expect(ArabicText::fold($one))->toBe(ArabicText::fold($two));
})->with('spellings');

it('folds a column exactly as it folds the typed text', function (string $one) {
    $folded = DB::selectOne('select '.ArabicText::foldSql('t.name').' as folded from (select ? as name) t', [$one])->folded;

    expect($folded)->toBe(ArabicText::fold($one));
})->with('spellings');

it('never lets a typed wildcard match everything', function () {
    $match = fn (string $name, string $term) => (bool) DB::selectOne(
        "select ? like ? escape '!' as hit",
        [$name, ArabicText::likeContains($term)]
    )->hit;

    expect($match('احمد', '%'))->toBeFalse()
        ->and($match('احمد', '_'))->toBeFalse()
        ->and($match('خصم 50%', '50%'))->toBeTrue()
        ->and($match('a!b', '!'))->toBeTrue()
        ->and($match('احمد علي', 'مد ع'))->toBeTrue();
});

it('cleans hidden characters and repeated spaces from a saved name', function (string $typed, string $clean) {
    expect(ArabicText::clean($typed))->toBe($clean);
})->with([
    'direction marks' => ["  علي \u{200F}  حسن\t", 'علي حسن'],
    'a line break' => ["علي\r\nحسن", 'علي حسن'],
    'inside a word' => ["ع\u{AD}ل\u{61C}ي\u{FEFF}", 'علي'],
    'nothing to see' => ["\u{1}\u{85}\u{2060} \u{E0041}", ''],
]);
