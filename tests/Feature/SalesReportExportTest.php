<?php

use App\Models\Sales;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\Support\Shop;

// ملفا تقرير المبيعات: ترويساتهما واسماهما وما فيهما. الأرقام نفسها تختبرها SalesReportTest.

beforeEach(function () {
    $this->user = Shop::signIn();
    $this->user->update(['name' => 'كاشير الصباح']);
    $this->shoes = Shop::item($this->user, 100, 25000);
    $this->customer = Shop::customer(['name' => 'علي حسن', 'phone' => '07901112233']);

    $this->at = fn (string $baghdad) => $this->travelTo(Carbon::parse($baghdad, 'Asia/Baghdad')->utc());
    // آخر يوم في الفترة، لا يوم تشغيل الاختبار
    ($this->at)('2026-12-15 18:00:00');

    // نقد 50,000 بلا اسم، ثم آجل 75,000 لعلي دُفع منها 5,000، ثم توصيل 25,000 باسم أحمد لم يصل
    $this->fill = function () {
        ($this->at)('2026-12-10 10:01:00');
        $this->postJson('/api/add_sales', ['sale_type' => 0, 'variants' => [Shop::variant($this->shoes, 2, 25000)]])->assertOk();
        ($this->at)('2026-12-10 10:02:00');
        $this->postJson('/api/add_sales', [
            'sale_type' => 1, 'customer_type' => 'existing', 'debtor_id' => $this->customer->id, 'payment_amount' => 5000,
            'variants' => [Shop::variant($this->shoes, 3, 25000)],
        ])->assertOk();
        ($this->at)('2026-12-10 10:03:00');
        $this->postJson('/api/add_sales', [
            'sale_type' => 2, 'name' => 'أحمد', 'city' => 'الديوانية', 'variants' => [Shop::variant($this->shoes, 1, 25000)],
        ])->assertOk();
        ($this->at)('2026-12-15 18:00:00');
    };

    // فواتير كثيرة بلا أسطر، للحدود والتقسيم
    $this->bulk = function (int $count, array $columns = [], ?User $user = null) {
        $now = now();
        foreach (array_chunk(range(1, $count), 500) as $numbers) {
            DB::table('sales')->insert(array_map(fn (int $i) => $columns + [
                'id' => (string) Str::uuid(), 'user_id' => ($user ?? $this->user)->id, 'invoice_number' => "INVOICE{$i}",
                'total' => 1000, 'sale_type' => Sales::CASH, 'created_at' => $now, 'updated_at' => $now,
            ], $numbers));
        }
    };

    $this->export = fn (string $format, array $params = []) => $this->get('/api/export_sales_report?'.http_build_query($params + [
        'date_from' => '2026-12-01', 'date_to' => '2026-12-15', 'format' => $format,
    ]), ['Accept' => 'application/json']);

    // ما وصل إلى صفحة التقرير قبل أن تصير ملفاً
    View::composer('pdf.sales-report', fn ($view) => $this->sheet = $view->getData());
    $this->html = fn () => view('pdf.sales-report', $this->sheet)->render();

    // النصوص المرسومة في صفحات الملف، كل مقطع كما يُرى من اليسار إلى اليمين. النص UTF-16 مضغوط، والعربي فيه
    // بأشكال حروفه الموصولة ومقلوب الترتيب.
    $this->printed = function (string $pdf): string {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);
        $pages = implode(array_map(fn (string $stream) => (string) @gzuncompress($stream), $streams[1]));
        preg_match_all('/\[((?:\((?:[^\\\\)]|\\\\.)*\)|[^\]\(])*)\]\s*TJ|\(((?:[^\\\\)]|\\\\.)*)\)\s*Tj/s', $pages, $operators, PREG_SET_ORDER);

        return implode("\n", array_map(function (array $operator) {
            preg_match_all('/\(((?:[^\\\\)]|\\\\.)*)\)/s', $operator[0], $strings);
            $bytes = preg_replace_callback('/\\\\(.)/s', fn ($m) => ['r' => "\r", 'n' => "\n", 't' => "\t"][$m[1]] ?? $m[1], implode($strings[1]));

            return mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
        }, $operators));
    };
    $this->timesPrinted = fn (string $text, string $pdf) => substr_count(($this->printed)($pdf), $text);
    // نص عربي كما يُرسم: الحروف من اليسار إلى اليمين
    $this->visual = fn (string $text) => implode(array_reverse(mb_str_split($text)));

    // ملف Excel مفكوكاً: [اسم الملف داخله => محتواه]
    $this->unzip = function (string $content): array {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        File::put($path, $content);
        $zip = new ZipArchive;
        expect($zip->open($path))->toBeTrue();
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
        File::delete($path);

        return $files;
    };
    // صفوف ورقة: [رقم الصف => [العمود => [نوع الخلية، قيمتها، رقم تنسيقها]]]
    $this->rows = function (string $xml): array {
        $rows = [];
        foreach (simplexml_load_string($xml)->sheetData->row as $row) {
            foreach ($row->c as $cell) {
                $rows[(int) $row['r']][preg_replace('/\d+/', '', (string) $cell['r'])] = [
                    (string) $cell['t'],
                    (string) $cell['t'] === 'inlineStr' ? (string) $cell->is->t : (isset($cell->v) ? (string) $cell->v : null),
                    (int) $cell['s'],
                ];
            }
        }

        return $rows;
    };
    // قيمة كل خلية فقط، صفاً صفاً
    $this->values = fn (string $xml) => array_map(fn (array $row) => array_map(fn (array $cell) => $cell[1], $row), ($this->rows)($xml));
    // تنسيقات الخلايا في styles.xml بأرقامها
    $this->styles = function (string $xml): array {
        $styles = simplexml_load_string($xml);
        $formats = [];
        foreach ($styles->numFmts->numFmt as $format) {
            $formats[(int) $format['numFmtId']] = (string) $format['formatCode'];
        }
        $result = [];
        foreach ($styles->cellXfs->xf as $xf) {
            $font = $styles->fonts->font[(int) $xf['fontId']];
            $result[] = [
                'format' => $formats[(int) $xf['numFmtId']] ?? (int) $xf['numFmtId'],
                'bold' => isset($font->b),
                'fill' => (string) ($styles->fills->fill[(int) $xf['fillId']]->patternFill->fgColor['rgb'] ?? ''),
                'quoted' => (string) $xf['quotePrefix'] === '1',
            ];
        }

        return $result;
    };
});

it('sends a pdf named after the period that nobody may cache', function () {
    ($this->fill)();

    $response = ($this->export)('pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');

    expect($response->getContent())->toStartWith('%PDF-')
        ->and($response->headers->get('Content-Disposition'))
        ->toBe("attachment; filename=sales-report-2026-12-01-2026-12-15.pdf; filename*=utf-8''".rawurlencode('تقرير المبيعات 2026-12-01 إلى 2026-12-15.pdf'))
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

it('sends an excel file named the same way', function () {
    $response = ($this->export)('xlsx')->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

    expect($response->getContent())->toStartWith("PK\x03\x04")
        ->and($response->headers->get('Content-Disposition'))
        ->toBe("attachment; filename=sales-report-2026-12-01-2026-12-15.xlsx; filename*=utf-8''".rawurlencode('تقرير المبيعات 2026-12-01 إلى 2026-12-15.xlsx'))
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

it('prints the title, the period and the figures of the screen', function () {
    ($this->fill)();
    $pdf = ($this->export)('pdf')->assertOk()->getContent();

    expect(array_map(fn (array $figure) => [$figure[0], $figure[1]], $this->sheet['figures']))->toBe([
        ['عدد الفواتير', '3'],
        ['القطع المباعة', '6'],
        ['الإجمالي قبل المرتجعات', '150,000'],
        ['المرتجعات', '0'],
        ['صافي المبيعات', '150,000'],
        ['المقبوض', '55,000'],
        ['المتبقي ديناً', '70,000'],
        ['متوسط الفاتورة', '50,000'],
    ])->and($this->sheet['notes'])->toBe([
        'قيد التوصيل: فاتورة واحدة بقيمة 25,000 د.ع، وهي في الصافي ولم يُقبض ثمنها بعد.',
        'لهم اسم: فاتورتان بصافي 100,000 د.ع — بدون اسم: فاتورة واحدة بصافي 50,000 د.ع',
    ]);

    // «تقرير المبيعات» كما يرسمه الخط: كل حرف بشكله الموصول (FExx)، والألف والتاء المنفردتان بحرفيهما الأصليين
    $title = "\u{FE97}\u{FED8}\u{FEAE}\u{FEF3}\u{FEAE} \u{0627}\u{FEDF}\u{FEE4}\u{FE92}\u{FEF4}\u{FECC}\u{FE8E}\u{062A}";
    $text = ($this->printed)($pdf);

    expect(explode("\n", $text))->toContain(($this->visual)($title))
        // العنوان، ثم أسفل كل صفحة من الصفحتين
        ->and(substr_count($text, ($this->visual)($title)))->toBe(3)
        ->and($text)->toContain('2026-12-01', '2026-12-15', '150,000', '55,000', '70,000', '07901112233')
        // التاريخ داخل النص العربي لا ينقلب
        ->not->toContain('15-12-2026');
    preg_match('/\/Type \/Pages.*?\/Count (\d+)/s', $pdf, $pages);
    expect((int) $pages[1])->toBe(2);
});

it('lists every invoice and every customer with its figures', function () {
    ($this->fill)();
    ($this->export)('pdf')->assertOk();

    expect(array_column($this->sheet['customers'], 'cells'))->toBe([
        ['علي حسن', '07901112233', 'عميل مسجّل', '1', '75,000', '0', '75,000', '5,000', '70,000', '2026-12-10'],
        ['أحمد', '—', 'اسم على الفاتورة فقط', '1', '25,000', '0', '25,000', '0', '0', '2026-12-10'],
        ['بدون اسم', '—', '—', '1', '50,000', '0', '50,000', '50,000', '0', '2026-12-10'],
    ])->and(array_column($this->sheet['customers'], 'memo'))->toBe([false, false, true])
        ->and(array_map(fn (array $row) => array_slice($row['cells'], 2), $this->sheet['invoices']))->toBe([
            ['توصيل', 'أحمد', '1', '25,000', '0', '25,000', '0', '0', 'مكتملة', 'قيد التوصيل'],
            ['آجل', 'علي حسن', '3', '75,000', '0', '75,000', '5,000', '70,000', 'مكتملة', 'مدفوعة جزئياً'],
            ['نقد', 'بدون اسم', '2', '50,000', '0', '50,000', '50,000', '0', 'مكتملة', 'مدفوعة'],
        ])
        // الوقت بتوقيت بغداد
        ->and($this->sheet['invoices'][0]['cells'][0])->toBe('2026-12-10 10:03 ص')
        ->and($this->sheet['invoiceTotal'])->toBe(['6', '150,000', '0', '150,000', '55,000', '70,000'])
        ->and($this->sheet['customerTotal'])->toBe(['3', '150,000', '0', '150,000', '55,000', '70,000']);
});

it('writes the filters in words', function (array $params, array $filters, string $printed) {
    ($this->fill)();
    ($this->export)('pdf', $params)->assertOk();

    expect($this->sheet['filters'])->toBe($filters)->and(($this->html)())->toContain($printed);
})->with([
    'none' => [[], [], 'كل المبيعات'],
    'type' => [['sale_type' => 'credit'], [['النوع', 'آجل']], 'النوع: <b>آجل</b>'],
    'unnamed' => [['customer' => 'unnamed'], [['العميل', 'بدون اسم']], 'العميل: <b>بدون اسم</b>'],
    'all four' => [
        ['sale_type' => 'delivery', 'customer' => 'named', 'status' => 'completed', 'payment_status' => 'in_delivery'],
        [['النوع', 'توصيل'], ['العميل', 'لهم اسم'], ['الحالة', 'مكتملة'], ['الدفع', 'قيد التوصيل']],
        'النوع: <b>توصيل</b> · العميل: <b>لهم اسم</b> · الحالة: <b>مكتملة</b> · الدفع: <b>قيد التوصيل</b>',
    ],
]);

it('names the customer chosen and prints only its invoices', function () {
    ($this->fill)();
    $pdf = ($this->export)('pdf', ['customer' => 'one', 'debtor_id' => $this->customer->id])->assertOk()->getContent();

    expect($this->sheet['filters'])->toBe([['العميل', 'علي حسن']])
        ->and(array_column($this->sheet['invoices'], 'cells'))->toHaveCount(1)
        ->and($this->sheet['invoiceTotal'])->toBe(['3', '75,000', '0', '75,000', '5,000', '70,000'])
        ->and(($this->printed)($pdf))->toContain('07901112233');

    $files = ($this->unzip)(($this->export)('xlsx', ['customer' => 'one', 'debtor_id' => $this->customer->id])->assertOk()->getContent());
    expect(($this->values)($files['xl/worksheets/sheet1.xml'])[4]['B'])->toBe('العميل: علي حسن')
        ->and(($this->values)($files['xl/worksheets/sheet3.xml']))->toHaveCount(3);
});

it('says so when there is nothing to print', function () {
    ($this->export)('pdf')->assertOk();

    expect(($this->html)())->toContain('لا توجد مبيعات بهذه الفلاتر في هذه الفترة.')
        ->and($this->sheet['figures'][0])->toBe(['عدد الفواتير', '0', '']);
});

it('prints what was typed and never runs it', function () {
    $this->user->update(['name' => 'كاشير {PAGENO} {nb}']);
    $this->customer->update(['name' => '<b>&"\' @import']);
    ($this->bulk)(1, ['debtor_user_id' => $this->customer->id, 'sale_type' => Sales::CREDIT]);

    $pdf = ($this->export)('pdf')->assertOk()->getContent();

    expect(($this->html)())->toContain('&lt;b&gt;&amp;&quot;&#039; @')->not->toContain('<b>&')
        // يستبدل mPDF كلمتي {PAGENO} و{nb} برقم الصفحة، ويجب أن يبقى اسم المستخدم كما كُتب
        ->and(($this->timesPrinted)('PAGENO', $pdf))->toBe(1)
        ->and(($this->timesPrinted)('nb', $pdf))->toBe(1)
        // الاسم في جدول العملاء وفي جدول الفواتير
        ->and(($this->timesPrinted)('import', $pdf))->toBe(2);
});

it('prints a long report on several pages with every row once', function () {
    // 160 فاتورة لـ160 اسماً: الجدولان يُقسمان كل 150 صفاً
    $now = now();
    DB::table('sales')->insert(array_map(fn (int $i) => [
        'id' => (string) Str::uuid(), 'user_id' => $this->user->id, 'invoice_number' => "INVOICE{$i}", 'name' => "NAME{$i}",
        'total' => 1000, 'sale_type' => Sales::DELIVERY, 'sale_type_delivery' => Sales::DELIVERED,
        'created_at' => $now->copy()->subMinutes($i), 'updated_at' => $now,
    ], range(1, 160)));

    $pdf = ($this->export)('pdf')->assertOk()->getContent();

    preg_match('/\/Type \/Pages.*?\/Count (\d+)/s', $pdf, $pages);
    expect((int) $pages[1])->toBeGreaterThan(6)
        ->and(($this->timesPrinted)('INVOICE', $pdf))->toBe(160)
        ->and(($this->timesPrinted)('NAME', $pdf))->toBe(320)
        ->and(substr_count(($this->html)(), '<!--split-->'))->toBe(2)
        // الأحدث أولاً كما في الشاشة
        ->and($this->sheet['invoices'][0]['cells'][1])->toBe('INVOICE1')
        ->and($this->sheet['invoices'][159]['cells'][1])->toBe('INVOICE160');

    // أعلى أول صفحة للفواتير «الفواتير (160)»، وأعلى كل صفحة بعدها «— تابع» كجدول العملاء. وحدها الصفحة
    // الأولى وأول صفحة للفواتير بلا «تابع»
    $runs = explode("\n", ($this->printed)($pdf));
    $title = '(160) '.($this->visual)("\u{0627}\u{FEDF}\u{FED4}\u{FEEE}\u{0627}\u{FE97}\u{FEF4}\u{FEAE}");
    $more = ($this->visual)("\u{FE97}\u{FE8E}\u{FE91}\u{FECA}");
    $invoicePages = count(array_keys($runs, $title)) + count(array_keys($runs, "{$more} — {$title}"));
    expect(array_keys($runs, $title))->toHaveCount(1)
        ->and($invoicePages)->toBeGreaterThan(1)
        ->and(count(array_filter($runs, fn (string $run) => str_contains($run, $more))))->toBe((int) $pages[1] - 2);
});

it('names the statuses as the screen does', function () {
    ($this->fill)();
    ($this->at)('2026-12-12 09:00:00');
    $cash = Sales::where('sale_type', Sales::CASH)->sole();
    $this->postJson('/api/retrieve_item', [
        'sale_item_id' => DB::table('sale_items')->where('sale_id', $cash->id)->value('id'), 'quantity' => 1,
    ])->assertOk();
    ($this->at)('2026-12-13 09:00:00');
    $returned = $this->postJson('/api/add_sales', ['sale_type' => 0, 'variants' => [Shop::variant($this->shoes, 1, 25000)]])->json('result.0.id');
    $this->postJson('/api/retrieve_all_items', ['sale_id' => $returned])->assertOk();
    ($this->at)('2026-12-15 18:00:00');

    ($this->export)('pdf')->assertOk();
    expect(array_map(fn (array $row) => $row['cells'][10], $this->sheet['invoices']))
        ->toBe(['راجعة كلياً', 'مكتملة', 'مكتملة', 'راجعة جزئياً']);

    ($this->export)('pdf', ['status' => 'partial_return'])->assertOk();
    expect($this->sheet['filters'])->toBe([['الحالة', 'راجعة جزئياً']])
        ->and(($this->html)())->toContain('الحالة: <b>راجعة جزئياً</b>');

    $files = ($this->unzip)(($this->export)('xlsx', ['status' => 'full_return'])->assertOk()->getContent());
    expect(($this->values)($files['xl/worksheets/sheet1.xml'])[4]['B'])->toBe('الحالة: راجعة كلياً')
        ->and(($this->values)($files['xl/worksheets/sheet3.xml'])[2]['M'])->toBe('راجعة كلياً');

    $files = ($this->unzip)(($this->export)('xlsx')->assertOk()->getContent());
    expect(array_column(array_slice(($this->values)($files['xl/worksheets/sheet3.xml']), 1, 4), 'M'))
        ->toBe(['راجعة كلياً', 'مكتملة', 'مكتملة', 'راجعة جزئياً']);
});

it('never puts another cashier\'s sales in a file', function () {
    ($this->fill)();
    ($this->bulk)(1, ['invoice_number' => 'OTHERCASHIER'], User::factory()->create());

    $pdf = ($this->export)('pdf')->assertOk()->getContent();
    $xlsx = ($this->export)('xlsx')->assertOk()->getContent();

    expect(($this->timesPrinted)('OTHERCASHIER', $pdf))->toBe(0)
        ->and(implode(($this->unzip)($xlsx)))->not->toContain('OTHERCASHIER');
});

it('refuses more invoices than one pdf can carry, and offers excel', function () {
    ($this->bulk)(3001);

    ($this->export)('pdf')->assertStatus(400)
        ->assertJson(['code' => 400, 'message' => 'عدد الفواتير أكبر من 3,000 في ملف PDF واحد. اختر فترة أقصر، أو نزّل ملف Excel.']);
    ($this->export)('xlsx')->assertOk();
    // الحد على ما بعد الفلاتر: نوع البيع في قاعدة البيانات، وحالة الدفع بعد حساب كل فاتورة
    ($this->export)('pdf', ['sale_type' => 'credit'])->assertOk();
    ($this->export)('pdf', ['payment_status' => 'unpaid'])->assertOk();
    ($this->export)('pdf', ['status' => 'completed'])->assertStatus(400)
        ->assertJsonPath('message', 'عدد الفواتير أكبر من 3,000 في ملف PDF واحد. اختر فترة أقصر، أو نزّل ملف Excel.');
});

it('refuses a file that is too big before computing it', function (string $format, array $params, array $columns = []) {
    if (($params['customer'] ?? null) === 'one') {
        $params['debtor_id'] = $this->customer->id;
        $columns['debtor_user_id'] = $this->customer->id;
    }
    ($this->bulk)(3001, $columns);
    DB::flushQueryLog();
    DB::enableQueryLog();

    ($this->export)($format, $params)->assertStatus(400);

    // استعلام COUNT واحد على الفواتير، ولا قراءة لأسطرها ولا دفعاتها ولا مرتجعاتها
    $queries = array_column(DB::getQueryLog(), 'query');
    expect(array_filter($queries, fn (string $query) => str_contains($query, 'count(*)') && str_contains($query, 'from "sales"')))->toHaveCount(1)
        ->and(implode("\n", $queries))->not->toContain('sale_items', 'payment_dates', 'sale_returns');
})->with([
    'all' => ['pdf', []],
    'one type' => ['pdf', ['sale_type' => 'cash']],
    'fully returned' => ['pdf', ['status' => 'full_return', 'sale_type' => 'cash'], ['retrieve' => 1]],
    'one customer' => ['pdf', ['customer' => 'one'], ['sale_type' => Sales::CREDIT]],
]);

it('opens as an excel workbook from right to left', function () {
    ($this->fill)();
    $files = ($this->unzip)(($this->export)('xlsx')->assertOk()->getContent());

    expect(array_keys($files))->toContain('[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml');

    $workbook = simplexml_load_string($files['xl/workbook.xml']);
    $names = [];
    foreach ($workbook->sheets->sheet as $sheet) {
        $names[] = (string) $sheet['name'];
    }
    $filters = [];
    foreach ($workbook->definedNames->definedName as $name) {
        $filters[(int) $name['localSheetId']] = [(string) $name['name'], (string) $name];
    }
    expect($names)->toBe(['الملخص', 'حسب العميل', 'الفواتير'])
        ->and($filters)->toBe([
            1 => ['_xlnm._FilterDatabase', "'حسب العميل'!\$A\$1:\$J\$4"],
            2 => ['_xlnm._FilterDatabase', "'الفواتير'!\$A\$1:\$N\$4"],
        ]);

    foreach ([1 => null, 2 => 'A1:J4', 3 => 'A1:N4'] as $number => $filter) {
        $sheet = simplexml_load_string($files["xl/worksheets/sheet{$number}.xml"]);
        $view = $sheet->sheetViews->sheetView;
        expect((string) $view['rightToLeft'])->toBe('1')
            ->and(count($sheet->cols->col))->toBeGreaterThan(4)
            ->and((string) ($sheet->autoFilter['ref'] ?? ''))->toBe((string) $filter);
        if ($filter) {
            // صف العناوين ثابت عند التمرير
            expect((string) $view->pane['state'])->toBe('frozen')->and((string) $view->pane['ySplit'])->toBe('1');
        }
    }

    // العناوين بخط عريض على خلفية
    $styles = ($this->styles)($files['xl/styles.xml']);
    $header = ($this->rows)($files['xl/worksheets/sheet3.xml'])[1]['A'];
    expect($header[1])->toBe('التاريخ')->and($styles[$header[2]]['bold'])->toBeTrue()->and($styles[$header[2]]['fill'])->not->toBe('');
});

it('writes the same figures as the screen in its three sheets', function () {
    ($this->fill)();
    $files = ($this->unzip)(($this->export)('xlsx')->assertOk()->getContent());

    $summary = ($this->values)($files['xl/worksheets/sheet1.xml']);
    expect(array_column($summary, 'B', 'A'))->toMatchArray([
        'المستخدم' => 'كاشير الصباح',
        'الفلاتر' => 'كل المبيعات',
        'الفترة' => 'من 2026-12-01 إلى 2026-12-15 (15 يوماً)',
        'عدد الفواتير' => '3',
        'القطع المباعة' => '6',
        'الإجمالي قبل المرتجعات' => '150000',
        'المرتجعات' => '0',
        'صافي المبيعات' => '150000',
        'المقبوض' => '55000',
        'المتبقي ديناً' => '70000',
        'متوسط الفاتورة' => '50000',
        'فواتير قيد التوصيل' => '1',
        'قيمة ما هو قيد التوصيل' => '25000',
        'فواتير لها اسم' => '2',
        'صافي الفواتير التي لها اسم' => '100000',
        'فواتير بدون اسم' => '1',
        'صافي الفواتير بدون اسم' => '50000',
    ])->and(array_slice($summary, -4))->toBe([
        ['A' => 'نقد', 'B' => '1', 'C' => '50000', 'D' => '50000', 'E' => '0'],
        ['A' => 'آجل', 'B' => '1', 'C' => '75000', 'D' => '5000', 'E' => '70000'],
        ['A' => 'توصيل', 'B' => '1', 'C' => '25000', 'D' => '0', 'E' => '0'],
        ['A' => 'الإجمالي', 'B' => '3', 'C' => '150000', 'D' => '55000', 'E' => '70000'],
    ]);

    $customers = ($this->values)($files['xl/worksheets/sheet2.xml']);
    expect($customers[1])->toBe(['A' => 'العميل', 'B' => 'الهاتف', 'C' => 'الصفة', 'D' => 'عدد الفواتير', 'E' => 'الإجمالي',
        'F' => 'المرتجعات', 'G' => 'الصافي', 'H' => 'المقبوض', 'I' => 'المتبقي', 'J' => 'آخر بيع'])
        ->and(array_map(fn (array $row) => array_slice($row, 0, 9), array_slice($customers, 1)))->toBe([
            ['A' => 'علي حسن', 'B' => '07901112233', 'C' => 'عميل مسجّل', 'D' => '1', 'E' => '75000', 'F' => '0', 'G' => '75000', 'H' => '5000', 'I' => '70000'],
            ['A' => 'أحمد', 'B' => null, 'C' => 'اسم على الفاتورة فقط', 'D' => '1', 'E' => '25000', 'F' => '0', 'G' => '25000', 'H' => '0', 'I' => '0'],
            ['A' => 'بدون اسم', 'B' => null, 'C' => '—', 'D' => '1', 'E' => '50000', 'F' => '0', 'G' => '50000', 'H' => '50000', 'I' => '0'],
            ['A' => 'الإجمالي', 'B' => null, 'C' => null, 'D' => '3', 'E' => '150000', 'F' => '0', 'G' => '150000', 'H' => '55000', 'I' => '70000'],
        ]);

    $invoices = ($this->values)($files['xl/worksheets/sheet3.xml']);
    expect(array_map(fn (array $row) => array_slice($row, 2), array_slice($invoices, 1)))->toBe([
        ['C' => 'توصيل', 'D' => 'أحمد', 'E' => null, 'F' => '1', 'G' => '1', 'H' => '25000', 'I' => '0', 'J' => '25000', 'K' => '0', 'L' => '0', 'M' => 'مكتملة', 'N' => 'قيد التوصيل'],
        ['C' => 'آجل', 'D' => 'علي حسن', 'E' => '07901112233', 'F' => '1', 'G' => '3', 'H' => '75000', 'I' => '0', 'J' => '75000', 'K' => '5000', 'L' => '70000', 'M' => 'مكتملة', 'N' => 'مدفوعة جزئياً'],
        ['C' => 'نقد', 'D' => 'بدون اسم', 'E' => null, 'F' => '1', 'G' => '2', 'H' => '50000', 'I' => '0', 'J' => '50000', 'K' => '50000', 'L' => '0', 'M' => 'مكتملة', 'N' => 'مدفوعة'],
        ['C' => null, 'D' => null, 'E' => null, 'F' => null, 'G' => '6', 'H' => '150000', 'I' => '0', 'J' => '150000', 'K' => '55000', 'L' => '70000', 'M' => null, 'N' => null],
    ])->and($invoices[5]['A'])->toBe('الإجمالي');
});

it('writes amounts as numbers and times as Baghdad date-times', function () {
    ($this->at)('2026-12-10 23:30:00');
    $this->postJson('/api/add_sales', ['sale_type' => 0, 'variants' => [Shop::variant($this->shoes, 1, 25000.5)]])->assertOk();

    $files = ($this->unzip)(($this->export)('xlsx')->assertOk()->getContent());
    $styles = ($this->styles)($files['xl/styles.xml']);
    $row = ($this->rows)($files['xl/worksheets/sheet3.xml'])[2];

    // 2026-12-10 23:30 في بغداد، أيام منذ 1899-12-30 كما يعدّها Excel، لا 20:30 بتوقيت UTC
    $serial = (Carbon::parse('2026-12-10 23:30:00', 'UTC')->getTimestamp()) / 86400 + 25569;
    expect($row['A'][0])->toBe('')->and((float) $row['A'][1])->toEqualWithDelta($serial, 0.0000001)
        ->and($styles[$row['A'][2]]['format'])->toBe('yyyy-mm-dd hh:mm')
        // بالفلوس: تنسيق Excel الجاهز ‎#,##0.00
        ->and($row['H'][1])->toBe('25000.5')->and($styles[$row['H'][2]]['format'])->toBe(4)
        ->and($styles[$row['G'][2]]['format'])->toBe(3);

    // بلا فلوس في أي مبلغ: ‎#,##0
    Sales::query()->update(['total' => 25000]);
    DB::table('sale_items')->update(['price' => 25000]);
    $files = ($this->unzip)(($this->export)('xlsx')->assertOk()->getContent());
    $row = ($this->rows)($files['xl/worksheets/sheet3.xml'])[2];
    expect($row['H'][1])->toBe('25000')->and(($this->styles)($files['xl/styles.xml'])[$row['H'][2]]['format'])->toBe(3);
});

it('writes names as text that excel never runs', function () {
    $names = ['=HYPERLINK("http://x","y")', '+1', '-2', '@SUM(1)'];
    $now = now();
    foreach ($names as $i => $name) {
        Sales::create([
            'user_id' => $this->user->id, 'invoice_number' => "N{$i}", 'name' => $name, 'phone' => '=1+1',
            'total' => 1000, 'sale_type' => Sales::DELIVERY, 'sale_type_delivery' => Sales::IN_DELIVERY,
        ])->forceFill(['created_at' => $now->copy()->subMinutes($i)])->save();
    }
    $this->user->update(['name' => '=cmd|"/c calc"!A1']);

    $files = ($this->unzip)(($this->export)('xlsx')->assertOk()->getContent());
    $styles = ($this->styles)($files['xl/styles.xml']);
    $customers = ($this->rows)($files['xl/worksheets/sheet2.xml']);
    $invoices = ($this->rows)($files['xl/worksheets/sheet3.xml']);
    $summary = ($this->rows)($files['xl/worksheets/sheet1.xml']);

    $cells = [...array_map(fn (int $row) => $invoices[$row]['D'], [2, 3, 4, 5])];
    expect(array_column($cells, 1))->toBe($names);
    foreach ([...$cells, $invoices[2]['E'], $summary[6]['B'], ...array_map(fn (array $row) => $row['A'], array_slice($customers, 1, 4))] as [$type, $value, $style]) {
        expect($type)->toBe('inlineStr')->and($styles[$style]['quoted'])->toBeTrue();
    }
    expect(array_column(array_map(fn (array $row) => $row['A'], array_slice($customers, 1, 4)), 1))->toEqualCanonicalizing($names)
        ->and($summary[6]['B'][1])->toBe('=cmd|"/c calc"!A1')
        ->and($invoices[2]['E'][1])->toBe('=1+1');
    // لا معادلة في أي ورقة
    foreach ([1, 2, 3] as $number) {
        expect($files["xl/worksheets/sheet{$number}.xml"])->not->toContain('<f>', '<f ');
    }
});

it('refuses more invoices than excel should carry', function () {
    ($this->bulk)(50001);
    DB::flushQueryLog();
    DB::enableQueryLog();

    ($this->export)('xlsx')->assertStatus(400)->assertJson(['code' => 400, 'message' => 'عدد الفواتير أكبر من 50,000. اختر فترة أقصر.']);
    // رُفض بالعدّ وحده قبل حساب التقرير
    expect(implode("\n", array_column(DB::getQueryLog(), 'query')))->not->toContain('sale_items', 'payment_dates', 'sale_returns');
})->group('slow');

it('answers its errors as json', function () {
    ($this->export)('', [])->assertStatus(400)->assertJsonPath('errors.format.0', 'اختر نوع الملف');
    ($this->export)('csv')->assertStatus(400)->assertJsonPath('errors.format.0', 'نوع الملف يجب أن يكون PDF أو Excel');
    $this->getJson('/api/export_sales_report?date_from=2026-12-01&date_to=2026-12-15&format[]=pdf')
        ->assertStatus(400)->assertJsonPath('errors.format.0', 'نوع الملف يجب أن يكون PDF أو Excel');
    ($this->export)('pdf', ['date_from' => '2026-13-01'])->assertStatus(400)->assertJsonPath('errors.date_from.0', 'تاريخ البداية غير صالح');
    ($this->export)('xlsx', ['date_from' => '2026-12-16'])->assertStatus(400)->assertJsonPath('errors.date_to.0', 'تاريخ النهاية يسبق تاريخ البداية');
    ($this->export)('xlsx', ['customer' => 'one'])->assertStatus(400)->assertJsonPath('errors.debtor_id.0', 'اختر العميل');

    $this->app['auth']->forgetGuards();
    ($this->export)('pdf')->assertUnauthorized();
});

it('makes its temporary folders when they are missing and leaves nothing in them', function () {
    $storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.Str::random(20);
    $this->app->useStoragePath($storage);

    try {
        ($this->export)('pdf')->assertOk();
        ($this->export)('xlsx')->assertOk();
        expect("{$storage}/app/mpdf")->toBeDirectory()
            ->and("{$storage}/app/xlsx")->toBeDirectory()
            ->and(File::files("{$storage}/app/xlsx"))->toBe([]);
    } finally {
        File::deleteDirectory($storage);
    }
});
