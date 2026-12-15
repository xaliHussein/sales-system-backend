<?php

use App\Models\CustomerPaymentHistories;
use App\Models\PaymentDate;
use App\Models\Sales;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\Support\Shop;

// ملف كشف الحساب: ترويساته واسمه، وما يُطبع فيه. الأرقام نفسها تختبرها CustomerStatementTest.

beforeEach(function () {
    $this->user = Shop::signIn();
    $this->customer = Shop::customer(['phone' => '07801234567', 'city' => 'الديوانية']);

    $this->at = fn (string $baghdad) => $this->travelTo(Carbon::parse($baghdad, 'Asia/Baghdad')->utc());

    $this->sell = fn (int $type, float $total, string $number) => Sales::create([
        'user_id' => $this->user->id,
        'debtor_user_id' => $this->customer->id,
        'invoice_number' => $number,
        'total' => $total,
        'sale_type' => $type,
        'sale_type_delivery' => $type === Sales::DELIVERY ? Sales::IN_DELIVERY : null,
    ]);

    // آجل 80,000.50 دُفع منها 20,000 (بعد منتصف ليل بغداد وقبله في UTC)، ثم نقد 35,000، ثم توصيل 18,000 لم يصل
    $this->fill = function () {
        ($this->at)('2026-03-02 00:30:00');
        $credit = ($this->sell)(Sales::CREDIT, 80000.5, 'CREDIT1');
        $account = PaymentDate::create(['debtor_user_id' => $this->customer->id, 'sale_id' => $credit->id, 'amount_paid' => 20000, 'remaining_amount' => 60000.5]);
        CustomerPaymentHistories::create(['debtor_user_id' => $this->customer->id, 'payment_date_id' => $account->id, 'amount_paid' => 20000]);
        $this->customer->update(['remaining_amount' => 60000.5]);

        ($this->at)('2026-03-04 12:00:00');
        ($this->sell)(Sales::CASH, 35000, 'CASH1');
        ($this->at)('2026-03-05 12:00:00');
        ($this->sell)(Sales::DELIVERY, 18000, 'DELIVERY1');
        ($this->at)('2026-03-11 00:15:00');
    };

    $this->export = fn (array $params = []) => $this->getJson('/api/export_customer_statement?'.http_build_query($params + ['id' => $this->customer->id]));

    // ما وصل إلى صفحة الكشف قبل أن تصير ملفاً
    View::composer('pdf.customer-statement', fn ($view) => $this->sheet = $view->getData());
    $this->html = fn () => view('pdf.customer-statement', $this->sheet)->render();
    $this->titles = fn () => array_column($this->sheet['columns'], 'title');
    $this->cells = fn () => array_column($this->sheet['rows'], 'cells');

    // كم مرة رُسمت كلمة لاتينية في صفحات الملف. النص فيها UTF-16 مضغوط
    $this->timesPrinted = function (string $word, string $pdf): int {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);
        $pages = implode(array_map(fn (string $stream) => (string) @gzuncompress($stream), $streams[1]));

        return substr_count($pages, mb_convert_encoding($word, 'UTF-16BE'));
    };
});

it('sends a pdf that nobody may cache', function () {
    ($this->fill)();

    $response = ($this->export)()->assertOk()->assertHeader('Content-Type', 'application/pdf');

    expect($response->getContent())->toStartWith('%PDF-')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

it('names the file after the customer', function (string $name, string $file) {
    $this->customer->update(['name' => $name]);
    ($this->at)('2026-03-11 00:15:00');

    $header = ($this->export)(['tab' => 'receipts'])->assertOk()->headers->get('Content-Disposition');

    expect($header)->toBe("inline; filename=statement-receipts-2026-03-11.pdf; filename*=utf-8''".rawurlencode($file));
})->with([
    'a plain name' => ['أحمد علي', 'كشف حساب أحمد علي قبض 2026-03-11.pdf'],
    'what Windows refuses' => ['A/B\\C: "النور" <1|2>*?', 'كشف حساب A-B-C- -النور- -1-2--- قبض 2026-03-11.pdf'],
    'a header of its own' => ["أحمد\r\nSet-Cookie: x=1; 50%", 'كشف حساب أحمد--Set-Cookie- x=1; 50% قبض 2026-03-11.pdf'],
]);

it('prints every move from the oldest with Baghdad dates', function () {
    ($this->fill)();
    ($this->export)()->assertOk();

    expect(($this->titles)())->toBe(['التاريخ', 'البيان', 'رقم الفاتورة', 'مدين', 'دائن', 'الرصيد', 'الملاحظات'])
        ->and(($this->cells)())->toBe([
            ['2026-03-02', 'فاتورة آجل', 'CREDIT1', '80,000.50', '—', '80,000.50', ''],
            ['2026-03-02', 'دفعة', 'CREDIT1', '—', '20,000', '60,000.50', ''],
            ['2026-03-04', 'فاتورة نقد', 'CASH1', '35,000', '35,000', '60,000.50', 'مدفوعة نقداً عند البيع'],
            ['2026-03-05', 'فاتورة توصيل', 'DELIVERY1', '—', '—', '60,000.50', 'القيمة 18,000 د.ع. قيد التوصيل — خارج الرصيد حتى التسليم'],
        ])
        ->and(array_column($this->sheet['columns'], 'total'))->toBe(['115,000.50', '55,000', '60,000.50'])
        ->and($this->sheet['printedAt'])->toBe('2026-03-11 12:15 ص')
        ->and(($this->html)())
        ->toContain('علاء حداد فرع الديوانية', 'أحمد علي', '07801234567', 'الديوانية', 'كل الفترات', 'مستحق لنا', 'فواتير قيد التوصيل: 1 بقيمة 18,000 د.ع')
        ->not->toContain('رصيد أول المدة');
});

it('starts a period with the balance before it', function () {
    ($this->fill)();
    ($this->export)(['date_from' => '2026-03-03', 'date_to' => '2026-03-04'])->assertOk();

    expect(($this->cells)())->toBe([['2026-03-04', 'فاتورة نقد', 'CASH1', '35,000', '35,000', '60,000.50', 'مدفوعة نقداً عند البيع']])
        ->and(array_column($this->sheet['columns'], 'opening'))->toBe(['—', '—', '60,000.50'])
        ->and(array_column($this->sheet['columns'], 'total'))->toBe(['35,000', '35,000', '60,000.50'])
        ->and(($this->html)())->toContain('رصيد أول المدة', '2026-03-03', '2026-03-04', 'ملخص الحساب — كل الفترات');
});

it('gives every tab its own columns', function (string $tab, array $titles, array $cells) {
    ($this->fill)();
    ($this->export)(['tab' => $tab])->assertOk();

    expect(($this->titles)())->toBe($titles)->and(($this->cells)())->toBe($cells);
})->with([
    'sales' => ['sales', ['التاريخ', 'البيان', 'رقم الفاتورة', 'حالة الدفع', 'المبلغ', 'الملاحظات'], [
        ['2026-03-02', 'فاتورة آجل', 'CREDIT1', 'مدفوعة جزئياً', '80,000.50', ''],
        ['2026-03-04', 'فاتورة نقد', 'CASH1', 'مدفوعة', '35,000', 'مدفوعة نقداً عند البيع'],
        ['2026-03-05', 'فاتورة توصيل', 'DELIVERY1', 'قيد التوصيل', '18,000', 'قيد التوصيل — خارج الرصيد حتى التسليم'],
    ]],
    'receipts' => ['receipts', ['التاريخ', 'البيان', 'رقم الفاتورة', 'المبلغ المقبوض', 'الملاحظات'], [
        ['2026-03-02', 'دفعة', 'CREDIT1', '20,000', ''],
        ['2026-03-04', 'قبض فاتورة نقد', 'CASH1', '35,000', 'مدفوعة نقداً عند البيع'],
    ]],
    'returns' => ['returns', ['التاريخ', 'نوع الفاتورة', 'رقم الفاتورة', 'قيمة المرتجع', 'المُعاد نقداً', 'الملاحظات'], []],
]);

it('leaves the balance column out and prints why', function (array $params, string $note) {
    ($this->fill)();
    $this->customer->update(['remaining_amount' => 70000]);
    ($this->export)($params)->assertOk();

    expect(($this->titles)())->not->toContain('الرصيد')
        ->and(($this->html)())->toContain($note, 'فرق غير مطابق');
})->with([
    'a payment status' => [['payment_status' => 'paid'], 'عمود الرصيد لا يظهر مع فلتر حالة الدفع'],
    'a difference' => [[], 'والفرق 9,999.50 د.ع.'],
]);

it('says so when there is nothing to print', function () {
    ($this->export)()->assertOk();

    expect(($this->html)())->toContain('لا توجد حركات في هذه الفترة.', 'لا يوجد دين')->not->toContain('الإجمالي');
});

it('prints what was typed and never runs it', function () {
    $this->customer->update(['name' => '<b>&"\' {PAGENO}', 'city' => '<script>alert(1)</script>']);
    $pdf = ($this->export)()->assertOk()->getContent();

    expect(($this->html)())
        ->toContain('&lt;b&gt;&amp;&quot;&#039; {', '&lt;script&gt;alert(1)&lt;/script&gt;')
        ->not->toContain('<script', '<b>&');

    // يستبدل mPDF كلمة {PAGENO} برقم الصفحة، ويجب أن يبقى الاسم كما كُتب في أعلى الصفحة وأسفلها
    expect(($this->timesPrinted)('PAGENO', $pdf))->toBe(2);
});

it('never opens a file or a link written in a name', function () {
    config(['store.name' => 'STORE']);
    $file = tempnam(sys_get_temp_dir(), 'pdf').'.css';
    File::put($file, '.store { display: none }');
    $this->customer->update(['name' => '@import url('.str_replace('\\', '/', $file).');']);

    try {
        $pdf = ($this->export)()->assertOk()->getContent();
    } finally {
        File::delete([$file, substr($file, 0, -4)]);
    }

    expect(($this->timesPrinted)('STORE', $pdf))->toBe(1)->and(($this->timesPrinted)('import', $pdf))->toBe(2);
});

it('leaves out the characters that would hang the file', function () {
    // بايتات المحرف الأول هي العلامة الداخلية التي يبحث عنها mPDF
    $this->customer->update(['name' => "أحمد\u{3B92C}\u{FB92C}\u{10FFFF}\u{E000}\u{7} علي"]);
    ($this->export)()->assertOk();

    expect(($this->html)())->toContain('<b>أحمد علي</b>');
});

it('prints a long statement on several pages', function () {
    $now = now();
    DB::table('sales')->insert(array_map(fn (int $i) => [
        'id' => (string) Str::uuid(), 'user_id' => $this->user->id, 'debtor_user_id' => $this->customer->id,
        'invoice_number' => "INVOICE{$i}", 'total' => 1000, 'sale_type' => Sales::CASH, 'created_at' => $now, 'updated_at' => $now,
    ], range(1, 160)));

    $pdf = ($this->export)()->assertOk()->getContent();

    preg_match('/\/Type \/Pages.*?\/Count (\d+)/s', $pdf, $pages);
    expect((int) $pages[1])->toBeGreaterThan(3)
        // كل حركة مرة واحدة رغم تقسيم الجدول
        ->and(($this->timesPrinted)('INVOICE', $pdf))->toBe(160);
});

it('refuses more moves than one file can carry', function () {
    $now = now();
    foreach (array_chunk(range(1, 3001), 500) as $numbers) {
        DB::table('sales')->insert(array_map(fn (int $i) => [
            'id' => (string) Str::uuid(), 'user_id' => $this->user->id, 'debtor_user_id' => $this->customer->id,
            'invoice_number' => "N{$i}", 'total' => 1000, 'sale_type' => Sales::CASH, 'created_at' => $now, 'updated_at' => $now,
        ], $numbers));
    }

    ($this->export)()->assertStatus(400)->assertJson(['code' => 400, 'message' => 'عدد الحركات أكبر من 3,000 حركة في ملف واحد. حدّد فترة أقصر ثم أعد المحاولة.']);
});

it('answers its errors as json', function () {
    ($this->export)(['id' => (string) Str::uuid()])->assertNotFound()->assertJsonPath('message', 'العميل غير موجود');
    ($this->export)(['tab' => ['all']])->assertStatus(400)->assertJsonPath('errors.tab.0', 'نوع الحركات غير صالح');
    ($this->export)(['date_from' => '2026-03-02', 'date_to' => '2026-03-01'])->assertStatus(400)->assertJsonPath('errors.date_to.0', 'تاريخ النهاية يسبق تاريخ البداية');

    $this->app['auth']->forgetGuards();
    ($this->export)()->assertUnauthorized();
});

it('makes its temporary folder when it is missing', function () {
    $storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.Str::random(20);
    $this->app->useStoragePath($storage);

    try {
        ($this->export)()->assertOk();
        expect("{$storage}/app/mpdf")->toBeDirectory();
    } finally {
        File::deleteDirectory($storage);
    }
});
