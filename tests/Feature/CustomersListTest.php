<?php

use App\Models\DebtorUsers;
use App\Models\PaymentDate;
use App\Models\Sale_items;
use App\Models\Sales;
use Illuminate\Support\Carbon;
use Tests\Support\Shop;

// قوائم العملاء والبحث فيها، وشاشة «مبيعات الآجل» القديمة بعد أن صار الجدول يضم عملاء النقد والتوصيل.

beforeEach(function () {
    $this->user = Shop::signIn();
    $this->item = Shop::item($this->user, 100, 25000);

    // عميل أُضيف في يوم معلوم من كانون الأول
    $this->customer = function (string $name, ?string $phone = null, int $day = 1) {
        $customer = Shop::customer(['name' => $name, 'phone' => $phone]);
        $customer->forceFill(['created_at' => Carbon::parse("2026-12-{$day} 08:00:00", 'UTC')])->save();

        return $customer;
    };

    // فاتورة لعميل في يوم معلوم: قطع بسعر 25,000
    $this->sell = function (DebtorUsers $customer, int $type, int $quantity, int $day, int $paid = 0): Sales {
        Carbon::setTestNow(Carbon::parse("2026-12-{$day} 10:00:00", 'UTC'));
        $id = $this->postJson('/api/add_sales', [
            'sale_type' => $type, 'customer_type' => 'existing', 'debtor_id' => $customer->id, 'city' => 'عفك',
            'payment_amount' => $paid, 'variants' => [Shop::variant($this->item, $quantity, 25000)],
        ])->assertOk()->json('result.0.id');
        Carbon::setTestNow();

        return Sales::find($id);
    };

    $this->returnAll = fn (Sales $sale) => $this->postJson('/api/retrieve_all_items', ['sale_id' => $sale->id])->assertOk();

    $this->list = fn (array $params = []) => $this->getJson('/api/get_customers?'.http_build_query($params));
    $this->suggest = fn (array $params = []) => $this->getJson('/api/search_customers?'.http_build_query($params));
    $this->debtors = fn (array $params = []) => $this->getJson('/api/get_debtor_users?'.http_build_query($params));
    $this->names = fn ($response, string $path = 'result') => array_column($response->assertOk()->json($path), 'name');
});

// ---------------------------------------------------------------- شاشة العملاء

describe('the customers screen', function () {
    beforeEach(function () {
        $this->ahmad = ($this->customer)('أحمد علي', '07801234567', 1);
        $this->zainab = ($this->customer)('زينب محمد', null, 3);
        $this->ibrahim = ($this->customer)('إبراهيم حسن', '07901112233', 2);

        ($this->sell)($this->ahmad, Sales::CASH, 2, 4);
        ($this->returnAll)(($this->sell)($this->ahmad, Sales::CASH, 1, 4));
        ($this->sell)($this->ahmad, Sales::DELIVERY, 1, 5)->update(['sale_type_delivery' => Sales::DELIVERED]);
        ($this->sell)($this->ahmad, Sales::DELIVERY, 3, 6);
        $credit = ($this->sell)($this->ahmad, Sales::CREDIT, 4, 5, 25000);
        $this->postJson('/api/retrieve_item_debtor', [
            'sale_item_id' => Sale_items::where('sale_id', $credit->id)->sole()->id, 'quantity' => 1, 'sale_id' => $credit->id,
            'debtor_user_id' => $this->ahmad->id, 'payment_date_id' => PaymentDate::where('sale_id', $credit->id)->sole()->id,
        ])->assertOk();
        ($this->sell)($this->ibrahim, Sales::CREDIT, 1, 7, 25000);
    });

    it('adds up each customer and the whole shop', function () {
        $response = ($this->list)()->assertOk()->assertJsonPath('count', 1);
        $rows = collect($response->json('result.customers'))->keyBy('name');

        // نقد 50,000 + توصيل مُسلَّم 25,000 + آجل بعد الإرجاع 75,000. قيد التوصيل والراجعة بالكامل خارج المجموع.
        expect($rows['أحمد علي'])->toEqual([
            'id' => $this->ahmad->id,
            'name' => 'أحمد علي',
            'phone' => '07801234567',
            'city' => 'عفك',
            'remaining_amount' => 50000,
            'sales_count' => 5,
            'sales_net' => 150000,
            'last_sale_at' => '2026-12-06T10:00:00.000000Z',
            'created_at' => '2026-12-01T08:00:00.000000Z',
        ])
            ->and($rows['زينب محمد'])->toEqual([
                'id' => $this->zainab->id,
                'name' => 'زينب محمد',
                'phone' => null,
                'city' => null,
                'remaining_amount' => 0,
                'sales_count' => 0,
                'sales_net' => 0,
                'last_sale_at' => null,
                'created_at' => '2026-12-03T08:00:00.000000Z',
            ])
            ->and($response->json('result.totals'))->toEqual(['customers' => 3, 'with_debt' => 1, 'debt_total' => 50000]);

        foreach (['remaining_amount', 'sales_count', 'sales_net'] as $field) {
            expect($rows['أحمد علي'][$field])->not->toBeString();
        }
        foreach ($response->json('result.totals') as $total) {
            expect($total)->not->toBeString();
        }
    });

    it('filters and sorts without changing the totals', function (array $params, array $names) {
        $response = ($this->list)($params);

        expect(($this->names)($response, 'result.customers'))->toBe($names)
            ->and($response->json('result.totals'))->toEqual(['customers' => 3, 'with_debt' => 1, 'debt_total' => 50000]);
    })->with([
        'default: last invoice first' => [[], ['إبراهيم حسن', 'أحمد علي', 'زينب محمد']],
        'latest' => [['sort' => 'latest'], ['إبراهيم حسن', 'أحمد علي', 'زينب محمد']],
        'debt' => [['sort' => 'debt'], ['أحمد علي', 'إبراهيم حسن', 'زينب محمد']],
        'with debt' => [['balance' => 'debt'], ['أحمد علي']],
        'without debt' => [['balance' => 'clear'], ['إبراهيم حسن', 'زينب محمد']],
        'search' => [['query' => 'ابراهيم'], ['إبراهيم حسن']],
        'search and filter together' => [['query' => '07', 'balance' => 'clear'], ['إبراهيم حسن']],
        'nobody' => [['query' => 'لا أحد'], []],
        'empty params' => [['query' => '', 'balance' => '', 'sort' => '', 'skip' => '', 'limit' => ''], ['إبراهيم حسن', 'أحمد علي', 'زينب محمد']],
    ]);

    it('pages the filtered list', function () {
        expect(($this->names)(($this->list)(['limit' => 2])->assertJsonPath('count', 2), 'result.customers'))->toBe(['إبراهيم حسن', 'أحمد علي'])
            ->and(($this->names)(($this->list)(['limit' => 2, 'skip' => 2]), 'result.customers'))->toBe(['زينب محمد'])
            ->and(($this->names)(($this->list)(['limit' => 2, 'skip' => 4]), 'result.customers'))->toBe([])
            ->and(($this->list)(['limit' => 1, 'balance' => 'clear'])->json('count'))->toEqual(2)
            ->and(($this->list)(['query' => 'لا أحد'])->json('count'))->toEqual(0);
    });

    it('shows a customer added today first', function () {
        ($this->customer)('حيدر عباس', null, 9);

        expect(($this->names)(($this->list)(), 'result.customers')[0])->toBe('حيدر عباس');
    });
});

it('sorts by name, however the same letter is written', function () {
    foreach (['زينب', 'احمد كاظم', 'بشير', 'أحمد ناصر', 'أحمد علي', 'إبراهيم'] as $name) {
        ($this->customer)($name);
    }
    $sorted = ['إبراهيم', 'أحمد علي', 'احمد كاظم', 'أحمد ناصر', 'بشير', 'زينب'];

    // وعند تساوي الدين يُرتَّبون بالاسم كذلك
    expect(($this->names)(($this->list)(['sort' => 'name']), 'result.customers'))->toBe($sorted)
        ->and(($this->names)(($this->list)(['sort' => 'debt']), 'result.customers'))->toBe($sorted)
        ->and(($this->names)(($this->suggest)(['query' => 'احمد'])))->toBe(['أحمد علي', 'احمد كاظم', 'أحمد ناصر']);
});

it('counts an empty shop', function () {
    ($this->list)()->assertOk()
        ->assertJsonPath('result.customers', [])
        ->assertJsonPath('result.totals.customers', 0)
        ->assertJsonPath('result.totals.with_debt', 0);
});

it('refuses wrong list params', function (string $url, array $params, string $field) {
    $this->getJson("/api/{$url}?".http_build_query($params))
        ->assertStatus(400)
        ->assertJsonPath('message', 'حصل خطأ في المدخلات')
        ->assertJsonStructure(['errors' => [$field]]);
})->with([
    ['get_customers', ['limit' => 0], 'limit'],
    ['get_customers', ['limit' => 101], 'limit'],
    ['get_customers', ['skip' => -1], 'skip'],
    ['get_customers', ['skip' => 'x'], 'skip'],
    ['get_customers', ['balance' => 'all'], 'balance'],
    ['get_customers', ['sort' => 'phone'], 'sort'],
    ['get_customers', ['query' => ['x']], 'query'],
    ['get_customers', ['query' => str_repeat('ا', 101)], 'query'],
    ['search_customers', ['limit' => 51], 'limit'],
    ['search_customers', ['limit' => 0], 'limit'],
    ['search_customers', ['query' => ['x']], 'query'],
    ['get_debtor_users', ['limit' => 0], 'limit'],
    ['get_debtor_users', ['skip' => -1], 'skip'],
    ['get_debtor_users', ['query' => ['x']], 'query'],
    ['get_debtor_users', ['scope' => 'all'], 'scope'],
]);

// ---------------------------------------------------------------- البحث

it('finds the customer however his name or phone is typed', function (string $typed, array $names) {
    foreach ([
        ['أحمد علي', '07801234567'], ['حمادة إبراهيم', '07901112233'], ['مصطفى كاظم', null],
        ['قطن 100%', null], ['A_B', null], ['O\'Brien!', null],
    ] as [$name, $phone]) {
        ($this->customer)($name, $phone);
    }

    // البحث واحد في الشاشات الثلاث
    expect(($this->names)(($this->suggest)(['query' => $typed])))->toEqualCanonicalizing($names)
        ->and(($this->names)(($this->list)(['query' => $typed]), 'result.customers'))->toEqualCanonicalizing($names)
        ->and(($this->names)(($this->debtors)(['query' => $typed])))->toEqualCanonicalizing($names);
})->with([
    'without the hamza' => ['احمد', ['أحمد علي']],
    'with diacritics' => ['أَحْمَد', ['أحمد علي']],
    'words in another order' => ['على احمد', ['أحمد علي']],
    'ة as ه and إ as ا' => ['حماده ابراهيم', ['حمادة إبراهيم']],
    'ى as ي' => ['مصطفي', ['مصطفى كاظم']],
    'every word must match' => ['احمد كاظم', []],
    'part of a word' => ['حم', ['أحمد علي', 'حمادة إبراهيم']],
    'start of a phone' => ['0780', ['أحمد علي']],
    'middle of a phone' => ['1112', ['حمادة إبراهيم']],
    'arabic digits' => ['٠٧٨٠١٢٣', ['أحمد علي']],
    'international form' => ['+964 780 123 4567', ['أحمد علي']],
    'international form, unfinished' => ['+964 780 12', ['أحمد علي']],
    'international form with 00, unfinished' => ['0096479011', ['حمادة إبراهيم']],
    'latin in any case' => ['o\'brien', ['O\'Brien!']],
    'percent is a letter' => ['%', ['قطن 100%']],
    'underscore is a letter' => ['_', ['A_B']],
    'the escape character is a letter' => ['!', ['O\'Brien!']],
    'digits in a name' => ['100', ['قطن 100%']],
    'an injection is only text' => ["' OR 1=1 -- ", []],
    'a backslash' => ['\\', []],
]);

it('suggests names that start with the typed text first', function () {
    foreach (['أحمد علي', 'علي حسن', 'حسن علي', 'على كاظم'] as $name) {
        ($this->customer)($name);
    }

    $names = ($this->names)(($this->suggest)(['query' => 'علي']));
    expect(array_slice($names, 0, 2))->toEqualCanonicalizing(['علي حسن', 'على كاظم'])
        ->and(array_slice($names, 2))->toEqualCanonicalizing(['أحمد علي', 'حسن علي']);
});

it('marks the customers whose name is the typed one', function () {
    foreach (['احمد علي', 'أحمد علي حسن', 'حسن أحمد علي'] as $name) {
        ($this->customer)($name);
    }

    $same = fn (string $typed) => collect(($this->suggest)(['query' => $typed])->assertOk()->json('result'))->pluck('same_name', 'name')->all();

    expect($same('أحمد  على'))->toBe(['احمد علي' => true, 'أحمد علي حسن' => false, 'حسن أحمد علي' => false])
        ->and($same('أحمد عل'))->toBe(['احمد علي' => false, 'أحمد علي حسن' => false, 'حسن أحمد علي' => false]);
});

it('suggests the most recent customers before anything is typed', function () {
    $old = ($this->customer)('أحمد علي', '07801234567', 1);
    ($this->customer)('زينب محمد', null, 2);
    ($this->customer)('حيدر عباس', null, 3);
    ($this->sell)($old, Sales::CREDIT, 2, 8, 10000);

    foreach ([[], ['query' => ''], ['query' => '  ']] as $params) {
        expect(($this->names)(($this->suggest)($params)))->toBe(['أحمد علي', 'حيدر عباس', 'زينب محمد']);
    }

    $first = ($this->suggest)()->json('result.0');
    expect($first)->toEqual([
        'id' => $old->id, 'name' => 'أحمد علي', 'phone' => '07801234567', 'city' => 'عفك', 'remaining_amount' => 40000, 'same_name' => false,
    ])
        ->and($first['remaining_amount'])->not->toBeString();
});

it('limits the suggestions', function () {
    foreach (range(1, 25) as $number) {
        ($this->customer)("عميل {$number}");
    }

    expect(($this->suggest)()->json('result'))->toHaveCount(20)
        ->and(($this->suggest)(['limit' => 3])->json('result'))->toHaveCount(3)
        ->and(($this->suggest)(['limit' => 50])->json('result'))->toHaveCount(25);
});

// ---------------------------------------------------------------- مبيعات الآجل

describe('the old debts screen', function () {
    beforeEach(function () {
        ($this->sell)(($this->customer)('نقد فقط', '07800000001', 1), Sales::CASH, 1, 10);
        ($this->sell)(($this->customer)('توصيل فقط', '07800000002', 2), Sales::DELIVERY, 1, 10);
        $this->debtor = ($this->customer)('آجل ونقد', '07800000003', 3);
        $this->open = ($this->sell)($this->debtor, Sales::CREDIT, 4, 11, 30000);
        $this->unpaid = ($this->sell)($this->debtor, Sales::CREDIT, 1, 12);
        $this->paid = ($this->sell)($this->debtor, Sales::CREDIT, 1, 13, 25000);
        $this->cash = ($this->sell)($this->debtor, Sales::CASH, 2, 14);
        ($this->sell)(($this->customer)('آجل مسدد', '07800000004', 4), Sales::CREDIT, 1, 10, 25000);
        ($this->customer)('بلا فواتير', null, 5);
        // بيانات قديمة: دين مسجّل بلا فاتورة آجلة
        $legacy = ($this->customer)('دين قديم', null, 6);
        ($this->sell)($legacy, Sales::CASH, 1, 10);
        $legacy->update(['remaining_amount' => 9000]);
    });

    it('hides those who only buy for cash or delivery', function () {
        $debtors = ['دين قديم', 'بلا فواتير', 'آجل مسدد', 'آجل ونقد'];

        expect(($this->names)(($this->debtors)(['scope' => 'debtors'])))->toBe($debtors)
            ->and(($this->names)(($this->debtors)()))->toBe([...$debtors, 'توصيل فقط', 'نقد فقط'])
            ->and(($this->names)(($this->debtors)(['query' => ''])))->toHaveCount(6);
    });

    it('keeps the scope while searching', function () {
        expect(($this->names)(($this->debtors)(['query' => '0780000', 'scope' => 'debtors'])))->toBe(['آجل مسدد', 'آجل ونقد'])
            ->and(($this->names)(($this->debtors)(['query' => 'فقط', 'scope' => 'debtors'])))->toBe([]);

        // أرقام في الاسم: شرط «الاسم أو الهاتف» لا يتجاوز النطاق ولا فلتر الرصيد
        ($this->sell)(($this->customer)('نقد 555', null, 7), Sales::CASH, 1, 10);
        expect(($this->names)(($this->debtors)(['query' => '555'])))->toBe(['نقد 555'])
            ->and(($this->names)(($this->debtors)(['query' => '555', 'scope' => 'debtors'])))->toBe([])
            ->and(($this->names)(($this->list)(['query' => '555', 'balance' => 'debt']), 'result.customers'))->toBe([]);
    });

    it('pages newest first and returns the whole row', function () {
        $response = ($this->debtors)(['scope' => 'debtors', 'skip' => 3, 'limit' => 3])->assertJsonPath('count', 2);

        expect(($this->names)($response))->toBe(['آجل ونقد'])
            ->and($response->json('result.0.remaining_amount'))->toEqual(95000)
            ->and(array_keys($response->json('result.0')))->toEqualCanonicalizing([
                'id', 'name', 'phone', 'city', 'remaining_amount', 'created_at', 'updated_at',
            ]);
    });

    it('lists credit invoices only', function () {
        $list = fn (array $params = []) => $this->getJson('/api/get_sales_to_debtor?'.http_build_query($params + ['id' => $this->debtor->id]))->assertOk();
        $ids = fn (array $params = []) => array_column($list($params)->json('result'), 'id');

        $response = $list()->assertJsonPath('count', 1);
        expect($ids())->toBe([$this->paid->id, $this->unpaid->id, $this->open->id])
            ->and($response->json('result.2.payment_status'))->toBe('partially_paid')
            ->and($response->json('result.2.items_count'))->toBe(1)
            ->and($response->json('result.2.payment_dates.remaining_amount'))->toEqual(70000)
            ->and($ids(['payment_status' => 'paid']))->toBe([$this->paid->id])
            ->and($ids(['payment_status' => 'unpaid']))->toBe([$this->unpaid->id])
            ->and($ids(['payment_status' => 'partially_paid']))->toBe([$this->open->id])
            ->and($ids(['query' => $this->open->invoice_number]))->toBe([$this->open->id])
            ->and($ids(['query' => $this->cash->invoice_number]))->toBe([])
            ->and($ids(['skip' => 1, 'limit' => 1]))->toBe([$this->unpaid->id]);

        $this->getJson('/api/get_sales_to_debtor')->assertStatus(400)->assertJsonStructure(['errors' => ['id']]);
    });

    it('counts credit invoices only', function () {
        $response = $this->getJson('/api/get_statistics_debtor_user?id='.$this->debtor->id)->assertOk();

        expect($response->json('result.debtorUser.id'))->toBe($this->debtor->id)
            ->and($response->json('result.debtorUser.remaining_amount'))->toEqual(95000)
            ->and(collect($response->json('result'))->except('debtorUser')->all())
            ->toBe(['total_sales' => 3, 'unpaid' => 1, 'paid' => 1, 'partially_paid' => 1]);

        foreach (['', '?id=x', '?id[]=x', '?id=3f2b8a3e-1111-4222-8333-444455556666'] as $query) {
            $this->getJson('/api/get_statistics_debtor_user'.$query)->assertStatus(404);
        }
    });

    it('prints open credit invoices only', function () {
        $response = $this->postJson('/api/get_invoice_to_print', ['id' => $this->debtor->id])->assertOk();

        expect(array_column($response->json('result.0.sales'), 'id'))->toEqualCanonicalizing([$this->open->id, $this->unpaid->id]);
    });

    it('opens any invoice of the customer', function () {
        $open = fn (string $id) => $this->getJson('/api/get_sales_to_debtor_with_payments_items?id='.$id);

        $open($this->open->id)->assertOk()
            ->assertJsonPath('result.0.payment_status', 'partially_paid')
            ->assertJsonCount(1, 'result.0.sale_items')
            ->assertJsonCount(1, 'result.0.payment_dates.customer_payment_histories');
        $open($this->cash->id)->assertOk()->assertJsonPath('result.0.payment_dates', null)->assertJsonCount(1, 'result.0.sale_items');
        $open('3f2b8a3e-1111-4222-8333-444455556666')->assertStatus(404)->assertJsonPath('message', 'الفاتورة غير موجودة');
    });
});

// ---------------------------------------------------------------- إضافة العميل وتعديله

describe('saving a customer', function () {
    beforeEach(function () {
        $this->add = fn (array $data) => $this->postJson('/api/add_debtor_users', $data);
        $this->edit = fn (DebtorUsers $customer, array $data) => $this->postJson('/api/edit_debtor_users', $data + ['id' => $customer->id]);
        $this->saved = fn (DebtorUsers $customer) => array_values($customer->fresh()->only('name', 'phone', 'city'));
    });

    it('adds a customer', function () {
        ($this->add)(['name' => ' أحمد  علي ', 'phone' => '٠٧٨٠-١٢٣-٤٥٦٧', 'city' => 'الديوانية', 'remaining_amount' => 777])
            ->assertOk()
            ->assertJsonPath('message', 'تم إضافة المستخدم بنجاح')
            ->assertJsonPath('result.0.name', 'أحمد علي');
        ($this->add)(['name' => 'زينب'])->assertOk();

        expect(($this->saved)(DebtorUsers::where('phone', '07801234567')->sole()))->toBe(['أحمد علي', '07801234567', 'الديوانية'])
            ->and(($this->saved)(DebtorUsers::whereNull('phone')->sole()))->toBe(['زينب', null, null])
            // الدين تحسبه الفواتير، ولا يُكتب من الطلب.
            ->and(DebtorUsers::sum('remaining_amount'))->toEqual(0);
    });

    it('edits only what was sent', function () {
        $customer = Shop::customer(['name' => 'أحمد علي', 'phone' => '07801234567', 'city' => 'عفك', 'remaining_amount' => 5000]);

        ($this->edit)($customer, ['name' => 'أحمد حسن', 'remaining_amount' => 0])->assertOk()
            ->assertJsonPath('message', 'تم تعديل معلومات الزبون بنجاح')
            ->assertJsonPath('result.0.name', 'أحمد حسن')
            ->assertJsonPath('result.0.city', 'عفك');
        expect(($this->saved)($customer))->toBe(['أحمد حسن', '07801234567', 'عفك'])
            ->and($customer->fresh()->remaining_amount)->toEqual(5000);

        ($this->edit)($customer, ['name' => 'أحمد حسن', 'phone' => '0780 123 4567', 'city' => ''])->assertOk();
        expect(($this->saved)($customer))->toBe(['أحمد حسن', '07801234567', null]);

        ($this->edit)($customer, ['name' => 'أحمد حسن', 'phone' => null])->assertOk();
        expect(($this->saved)($customer))->toBe(['أحمد حسن', null, null]);
    });

    it('leaves printed invoices with the old name', function () {
        $customer = Shop::customer();
        $sale = ($this->sell)($customer, Sales::CASH, 1, 1);

        ($this->edit)($customer, ['name' => 'اسم جديد'])->assertOk();

        expect($sale->fresh()->name)->toBe('أحمد علي');
    });

    it('refuses the phone of another customer', function () {
        Shop::customer(['name' => 'علي حسن', 'phone' => '07901112233']);
        $customer = Shop::customer(['name' => 'زينب', 'phone' => '07801234567']);
        $message = ['رقم الهاتف مسجّل للعميل «علي حسن»'];

        ($this->add)(['name' => 'حيدر', 'phone' => '+9647901112233'])->assertStatus(400)->assertJsonPath('errors.phone', $message);
        ($this->edit)($customer, ['name' => 'زينب', 'phone' => '+9647901112233'])->assertStatus(400)->assertJsonPath('errors.phone', $message);

        expect(DebtorUsers::count())->toBe(2)->and($customer->fresh()->phone)->toBe('07801234567');
    });

    it('edits a customer whose old phone would be refused today', function (string $phone, string $sent) {
        Shop::customer(['name' => 'علي حسن', 'phone' => '07901112233']);
        $customer = Shop::customer(['name' => 'زينب', 'phone' => $phone]);

        ($this->edit)($customer, ['name' => 'زينب كاظم', 'phone' => $sent, 'city' => 'عفك'])->assertOk();
        expect(($this->saved)($customer))->toBe(['زينب كاظم', $phone, 'عفك']);

        // ويُفحص ما تغيّر
        ($this->edit)($customer, ['name' => 'زينب', 'phone' => '123'])->assertStatus(400)->assertJsonStructure(['errors' => ['phone']]);
        ($this->edit)($customer, ['name' => 'زينب', 'phone' => null])->assertOk();
        expect(($this->saved)($customer))->toBe(['زينب', null, 'عفك']);
    })->with([
        'shared with another customer' => ['07901112233', '07901112233'],
        'not a mobile number' => ['0366123', '0366 123'],
    ]);

    it('refuses bad fields', function (array $data, string $field) {
        $customer = Shop::customer(['name' => 'زينب', 'phone' => '07801234567']);
        $data += ['name' => 'حيدر'];

        ($this->add)($data)->assertStatus(400)->assertJsonStructure(['errors' => [$field]]);
        ($this->edit)($customer, $data)->assertStatus(400)->assertJsonStructure(['errors' => [$field]]);

        expect(DebtorUsers::count())->toBe(1)->and(($this->saved)($customer))->toBe(['زينب', '07801234567', null]);
    })->with([
        [['name' => null], 'name'],
        [['name' => 'ح'], 'name'],
        [['name' => ['حيدر']], 'name'],
        [['name' => "\u{1}\u{2}\u{3}"], 'name'],
        [['name' => "\u{E0041}\u{E0042}"], 'name'],
        [['phone' => '123'], 'phone'],
        [['phone' => ['07801234567']], 'phone'],
        [['city' => str_repeat('ا', 101)], 'city'],
        [['city' => ['عفك']], 'city'],
    ]);

    it('answers 400 to an unknown customer', function () {
        foreach ([null, 'x', ['x'], '3f2b8a3e-1111-4222-8333-444455556666'] as $id) {
            $this->postJson('/api/edit_debtor_users', ['id' => $id, 'name' => 'زينب'])->assertStatus(400)->assertJsonStructure(['errors' => ['id']]);
        }
        $this->postJson('/api/edit_debtor_users', [])->assertStatus(400)->assertJsonStructure(['errors' => ['id', 'name']]);
    });
});
