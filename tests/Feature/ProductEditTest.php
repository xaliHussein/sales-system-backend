<?php

use App\Models\Dozens;
use App\Models\Items;
use App\Models\PaymentDate;
use App\Models\Product;
use App\Models\Sale_items;
use App\Models\SaleReturn;
use App\Models\Sales;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Support\Shop;

// تعديل المنتج: الكمية فرق على المخزون الحالي، فما بيع أو رجع والنافذة مفتوحة يبقى محسوباً.

beforeEach(function () {
    $this->user = Shop::signIn();

    // منتج بثلاثة قياسات كما تحفظه نافذة الإضافة
    $this->product = function (User $user, array $sizes = ['41' => 5, '42' => 15, '43' => 3], string $name = 'حذاء رياضي'): Dozens {
        $product = Product::create(['user_id' => $user->id, 'name' => $name, 'type' => 1]);
        $dozen = Dozens::create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'barcode' => Str::upper(Str::random(12)),
            'color' => '#000000',
            'total_pieces' => count($sizes),
            'purchase_price' => '120000',
            'selling_price' => 25000,
            'model' => 'A7',
        ]);

        $index = 0;
        foreach ($sizes as $size => $quantity) {
            Items::create([
                'user_id' => $user->id,
                'product_id' => $product->id,
                'dozen_id' => $dozen->id,
                'size' => (string) $size,
                'quantity' => $quantity,
                'status' => $quantity > 0 ? 'available' : 'sold_out',
                'index_count' => $index++,
            ]);
        }

        return $dozen;
    };

    $this->shoes = ($this->product)($this->user);

    $this->size = fn (string $size, ?Dozens $dozen = null) => Items::where('dozen_id', ($dozen ?? $this->shoes)->id)->where('size', $size)->sole();

    // ما تراه النافذة عند فتحها
    $this->open = fn (?Dozens $dozen = null) => $this->getJson('/api/get_dozen?id='.($dozen ?? $this->shoes)->id)->assertOk()->json('result.0');

    // ما ترسله النافذة: كل الحقول كما ظهرت، والكميات المكتوبة فوقها، و loaded_quantity لكل قياس محفوظ،
    // و loaded_ids معرّفات القياسات التي ظهرت
    $this->form = function (array $shown, array $quantities = [], array $data = []): array {
        $variants = [];
        foreach ($shown['items'] as $i => $item) {
            $variants[] = [
                'id' => $item['id'],
                'size' => $item['size'],
                'index' => $i + 1,
                'quantity' => $quantities[$item['size']] ?? $item['quantity'],
                'loaded_quantity' => $item['quantity'],
            ];
        }

        return array_replace([
            'id_product' => $shown['product']['id'],
            'id_dozen' => $shown['id'],
            'name' => $shown['product']['name'],
            'type' => $shown['product']['type'],
            'barcode' => $shown['barcode'],
            'total_pieces' => $shown['total_pieces'],
            'color' => $shown['color'],
            'purchase_price' => $shown['purchase_price'],
            'selling_price' => $shown['selling_price'],
            'model' => $shown['model'],
            'loaded_ids' => array_column($shown['items'], 'id'),
            'variants' => $variants,
        ], $data);
    };

    $this->save = fn (array $form) => $this->postJson('/api/edit_product', $form);

    $this->sell = fn (Items $item, int $quantity) => $this->postJson('/api/add_sales', [
        'sale_type' => Sales::CASH,
        'variants' => [Shop::variant($item, $quantity)],
    ])->assertOk()->json('result.0.id');

    // صورة كاملة للبضاعة، للتأكد أن الرفض لم يحفظ شيئاً
    $this->stock = fn () => [
        Product::orderBy('id')->get()->toArray(),
        Dozens::orderBy('id')->get()->toArray(),
        Items::orderBy('id')->get()->toArray(),
    ];
});

// ---------------------------------------------------------------- الفرق على المخزون الحالي

it('applies a changed quantity as a difference when pieces were sold while the window was open', function () {
    $shown = ($this->open)();
    ($this->sell)(($this->size)('42'), 2);

    // الكاشير رفع 42 من 15 إلى 20، فيزيد المخزون 5 على الـ 13 الباقية
    $response = ($this->save)(($this->form)($shown, ['42' => 20]))
        ->assertOk()
        ->assertJsonPath('message', 'تم تعديل المنتج بنجاح');

    expect(($this->size)('42')->only('quantity', 'status'))->toBe(['quantity' => 18, 'status' => 'available'])
        ->and(($this->size)('41')->quantity)->toBe(5)
        ->and(($this->size)('43')->quantity)->toBe(3)
        ->and($response->json('result.changed_during_edit'))->toBe([['size' => '42', 'sold' => 2, 'quantity' => 18]]);
});

it('keeps the current stock for a quantity the cashier did not touch', function () {
    $shown = ($this->open)();
    ($this->sell)(($this->size)('42'), 2);

    $response = ($this->save)(($this->form)($shown, [], ['name' => 'حذاء جلد']))->assertOk();

    expect(($this->size)('42')->quantity)->toBe(13)
        ->and($this->shoes->product->fresh()->name)->toBe('حذاء جلد')
        ->and($response->json('result.changed_during_edit'))->toBe([['size' => '42', 'sold' => 2, 'quantity' => 13]]);
});

it('keeps pieces that came back while the window was open', function () {
    $saleId = ($this->sell)(($this->size)('42'), 2);
    $shown = ($this->open)(); // 13

    $this->postJson('/api/retrieve_item', [
        'sale_item_id' => Sale_items::where('sale_id', $saleId)->sole()->id, 'quantity' => 1,
    ])->assertOk();

    // أنقص 3 من الـ 13 التي رآها، والمخزون صار 14 بالإرجاع
    $response = ($this->save)(($this->form)($shown, ['42' => 10]))->assertOk();

    expect(($this->size)('42')->quantity)->toBe(11)
        ->and($response->json('result.changed_during_edit'))->toBe([['size' => '42', 'sold' => -1, 'quantity' => 11]]);
});

it('lists every size that moved, and only those', function () {
    $shown = ($this->open)();
    ($this->sell)(($this->size)('41'), 1);
    ($this->sell)(($this->size)('43'), 3);

    $response = ($this->save)(($this->form)($shown, ['41' => 9, '42' => 16]))->assertOk();

    expect($response->json('result.changed_during_edit'))->toBe([
        ['size' => '41', 'sold' => 1, 'quantity' => 8],
        ['size' => '43', 'sold' => 3, 'quantity' => 0],
    ])
        ->and(($this->size)('42')->quantity)->toBe(16)
        ->and(($this->size)('43')->only('quantity', 'status'))->toBe(['quantity' => 0, 'status' => 'sold_out']);
});

it('answers the saved product with its sizes, and an empty change list when nothing moved', function () {
    $shown = ($this->open)();

    $response = ($this->save)(($this->form)($shown, ['43' => 0, '41' => 7], [
        'name' => 'حذاء جلد', 'type' => 0, 'barcode' => 'NEW-1', 'color' => '#FF0000', 'model' => 'B9',
        'purchase_price' => 150000, 'selling_price' => 30000.5, 'total_pieces' => 3,
    ]))->assertOk();

    $dozen = $this->shoes->fresh();
    expect($response->json('result.changed_during_edit'))->toBe([])
        ->and($response->json('result.0.id'))->toBe($this->shoes->id)
        ->and($response->json('result.0.product.name'))->toBe('حذاء جلد')
        ->and(array_column($response->json('result.0.items'), 'size'))->toBe(['41', '42', '43'])
        ->and(array_column($response->json('result.0.items'), 'quantity'))->toBe([7, 15, 0])
        ->and($dozen->only('barcode', 'color', 'model'))->toBe(['barcode' => 'NEW-1', 'color' => '#FF0000', 'model' => 'B9'])
        ->and((float) $dozen->purchase_price)->toBe(150000.0)
        ->and((float) $dozen->selling_price)->toBe(30000.5)
        ->and($dozen->product->only('name', 'type'))->toBe(['name' => 'حذاء جلد', 'type' => 0])
        ->and(($this->size)('43')->status)->toBe('sold_out');
});

it('makes a sold out size available again', function () {
    $sizes = ($this->product)($this->user, ['40' => 0]);
    $shown = ($this->open)($sizes);

    ($this->save)(($this->form)($shown, ['40' => 4]))->assertOk();

    expect(($this->size)('40', $sizes)->only('quantity', 'status'))->toBe(['quantity' => 4, 'status' => 'available']);
});

// ---------------------------------------------------------------- الرفض

it('refuses a result below zero and saves nothing, not even the name or the price', function () {
    $shown = ($this->open)();
    ($this->sell)(($this->size)('43'), 2); // بقيت قطعة واحدة
    $before = ($this->stock)();

    // رآها 3 فكتب 0، أي أنقص 3، والباقي 1
    $response = ($this->save)(($this->form)($shown, ['43' => 0, '42' => 20], ['name' => 'حذاء جلد', 'selling_price' => 40000]))
        ->assertStatus(400)
        ->assertJsonPath(
            'message',
            'بيعت قطعتان من القياس 43 أثناء التعديل، فصارت كميته 1، ولا تكفي للنقص الذي كتبته. افتح المنتج من جديد لترى كمياته الحالية.'
        );

    expect(($this->stock)())->toBe($before)
        ->and($this->shoes->product->fresh()->name)->toBe('حذاء رياضي')
        ->and((float) $this->shoes->fresh()->selling_price)->toBe(25000.0)
        ->and(($this->size)('43')->quantity)->toBe(1)
        ->and($response->json('result'))->toBe([]);
});

it('names the sold pieces in good Arabic', function (int $sold, string $words) {
    $sizes = ($this->product)($this->user, ['44' => 120]);
    $shown = ($this->open)($sizes);
    ($this->sell)(($this->size)('44', $sizes), $sold);

    ($this->save)(($this->form)($shown, ['44' => 0]))
        ->assertStatus(400)
        ->assertJsonPath('message', "بيعت {$words} من القياس 44 أثناء التعديل، فصارت كميته ".(120 - $sold).'، ولا تكفي للنقص الذي كتبته. افتح المنتج من جديد لترى كمياته الحالية.');
})->with([
    [1, 'قطعة واحدة'],
    [2, 'قطعتان'],
    [3, '3 قطع'],
    [10, '10 قطع'],
    [11, '11 قطعة'],
    [103, '103 قطع'],
]);

it('refuses a size of another product', function () {
    $other = ($this->product)($this->user, ['50' => 8], 'قميص قطن');
    $shown = ($this->open)();
    $form = ($this->form)($shown);
    $form['variants'][0] = ['id' => ($this->size)('50', $other)->id, 'size' => '41', 'index' => 1, 'quantity' => 100, 'loaded_quantity' => 8];
    $form['loaded_ids'][0] = $form['variants'][0]['id'];
    $before = ($this->stock)();

    ($this->save)($form)
        ->assertStatus(400)
        ->assertJsonPath('message', 'أحد المقاسات لم يعد في هذا المنتج، ربما عُدّل من جهاز آخر. افتح المنتج من جديد.');

    expect(($this->stock)())->toBe($before);
});

it('refuses a size removed by another device while the window was open', function () {
    $shown = ($this->open)();
    ($this->size)('43')->delete();
    $before = ($this->stock)();

    ($this->save)(($this->form)($shown))
        ->assertStatus(400)
        ->assertJsonPath('message', 'أحد المقاسات لم يعد في هذا المنتج، ربما عُدّل من جهاز آخر. افتح المنتج من جديد.');

    expect(($this->stock)())->toBe($before);
});

it('hides another cashier\'s product from reading and editing', function () {
    $shown = ($this->open)();
    Shop::signIn(User::factory()->create());
    $before = ($this->stock)();

    $this->getJson('/api/get_dozen?id='.$this->shoes->id)
        ->assertStatus(400)
        ->assertJsonPath('message', 'المنتج غير موجود')
        ->assertJsonPath('result', []);

    ($this->save)(($this->form)($shown, ['42' => 1], ['name' => 'مسروق']))
        ->assertStatus(400)
        ->assertJsonPath('message', 'المنتج غير موجود');

    expect(($this->stock)())->toBe($before);
});

it('refuses a dozen sent with another product', function () {
    $other = ($this->product)($this->user, ['50' => 8], 'قميص قطن');
    $shown = ($this->open)();
    $before = ($this->stock)();

    ($this->save)(($this->form)($shown, [], ['id_product' => $other->product_id]))
        ->assertStatus(400)
        ->assertJsonPath('message', 'المنتج غير موجود');

    ($this->save)(($this->form)($shown, [], ['id_dozen' => '3f2b8a3e-1111-4222-8333-444455556666', 'barcode' => 'FREE-1']))
        ->assertStatus(400)
        ->assertJsonPath('message', 'المنتج غير موجود');

    expect(($this->stock)())->toBe($before);
});

// ---------------------------------------------------------------- إضافة قياس وحذفه

it('adds a new size with the quantity as written', function () {
    $shown = ($this->open)();
    $form = ($this->form)($shown, [], ['total_pieces' => 5]);
    $form['variants'][] = ['id' => null, 'size' => '44', 'index' => 4, 'quantity' => 6];
    $form['variants'][] = ['size' => '45', 'index' => 5, 'quantity' => 0];

    $response = ($this->save)($form)->assertOk();

    expect(($this->size)('44')->only('quantity', 'status', 'index_count', 'user_id', 'product_id'))->toBe([
        'quantity' => 6, 'status' => 'available', 'index_count' => 4, 'user_id' => $this->user->id, 'product_id' => $this->shoes->product_id,
    ])
        ->and(($this->size)('45')->only('quantity', 'status'))->toBe(['quantity' => 0, 'status' => 'sold_out'])
        ->and(Items::where('dozen_id', $this->shoes->id)->count())->toBe(5)
        ->and(array_column($response->json('result.0.items'), 'size'))->toBe(['41', '42', '43', '44', '45']);
});

it('removes a saved size left out of the list', function () {
    $shown = ($this->open)();
    $form = ($this->form)($shown, [], ['total_pieces' => 2]);
    array_pop($form['variants']); // 43

    ($this->save)($form)->assertOk();

    expect(Items::where('dozen_id', $this->shoes->id)->orderBy('size')->pluck('size')->all())->toBe(['41', '42']);
});

it('keeps a size added by another device while the window was open, and reports it', function () {
    $shown = ($this->open)(); // 41، 42، 43

    // جهاز آخر أضاف 44 بخمسين قطعة
    $elsewhere = ($this->form)(($this->open)(), [], ['total_pieces' => 4]);
    $elsewhere['variants'][] = ['id' => null, 'size' => '44', 'index' => 4, 'quantity' => 50];
    ($this->save)($elsewhere)->assertOk();

    // النافذة الأولى غيّرت الاسم وحذفت 43، ولم ترَ 44
    $form = ($this->form)($shown, [], ['name' => 'حذاء جلد', 'total_pieces' => 2]);
    array_pop($form['variants']);
    $response = ($this->save)($form)->assertOk();

    expect(Items::where('dozen_id', $this->shoes->id)->orderBy('size')->pluck('quantity', 'size')->all())->toBe(['41' => 5, '42' => 15, '44' => 50])
        ->and($response->json('result.added_during_edit'))->toBe([['size' => '44', 'quantity' => 50]])
        ->and($response->json('result.changed_during_edit'))->toBe([])
        ->and($this->shoes->fresh()->total_pieces)->toBe(3)
        ->and($this->shoes->product->fresh()->name)->toBe('حذاء جلد');
});

it('refuses to pass 30 sizes with the sizes another device added, and saves nothing', function () {
    $full = ($this->product)($this->user, array_fill_keys(array_map('strval', range(11, 39)), 1)); // 29 مقاساً
    $shown = ($this->open)($full);

    // جهاز آخر أضاف المقاس الثلاثين
    $elsewhere = ($this->form)(($this->open)($full), [], ['total_pieces' => 30]);
    $elsewhere['variants'][] = ['id' => null, 'size' => '50', 'index' => 30, 'quantity' => 4];
    ($this->save)($elsewhere)->assertOk();

    // والنافذة الأولى أضافت مقاساً أيضاً، فيصير 31
    $form = ($this->form)($shown, [], ['total_pieces' => 30, 'name' => 'حذاء جلد']);
    $form['variants'][] = ['id' => null, 'size' => '51', 'index' => 30, 'quantity' => 2];
    $before = ($this->stock)();

    ($this->save)($form)
        ->assertStatus(400)
        ->assertJsonPath('message', 'أُضيفت مقاسات من جهاز آخر أثناء التعديل فصار العدد أكثر من 30. حمّل المنتج من جديد.')
        ->assertJsonPath('errors', []);

    expect(($this->stock)())->toBe($before)
        ->and(Items::where('dozen_id', $full->id)->count())->toBe(30);

    // بعد التحميل من جديد يُحفظ
    ($this->save)(($this->form)(($this->open)($full), [], ['name' => 'حذاء جلد']))->assertOk();
    expect($full->fresh()->total_pieces)->toBe(30)
        ->and($full->product->fresh()->name)->toBe('حذاء جلد');
});

it('accepts a shown size that another device deleted, when the cashier left it out too', function () {
    $shown = ($this->open)();
    ($this->size)('43')->delete();
    $form = ($this->form)($shown, ['42' => 16], ['total_pieces' => 2]);
    array_pop($form['variants']);

    $response = ($this->save)($form)->assertOk();

    expect(Items::where('dozen_id', $this->shoes->id)->orderBy('size')->pluck('quantity', 'size')->all())->toBe(['41' => 5, '42' => 16])
        ->and($response->json('result.added_during_edit'))->toBe([]);
});

it('refuses a shown size that belongs to another product', function () {
    $other = ($this->product)($this->user, ['50' => 8], 'قميص قطن');
    $form = ($this->form)(($this->open)());
    $form['loaded_ids'][] = ($this->size)('50', $other)->id;
    $before = ($this->stock)();

    ($this->save)($form)
        ->assertStatus(400)
        ->assertJsonPath('message', 'أحد المقاسات لم يعد في هذا المنتج، ربما عُدّل من جهاز آخر. افتح المنتج من جديد.');

    expect(($this->stock)())->toBe($before);
});

// ---------------------------------------------------------------- الحذف

it('deletes the product with its dozen and sizes, and leaves its invoices as they were', function () {
    $saleId = ($this->sell)(($this->size)('42'), 2);

    $this->postJson('/api/delete_product', ['id' => $this->shoes->product_id])
        ->assertOk()
        ->assertJsonPath('message', 'تم حذف المنتج بنجاح');

    expect(Product::count())->toBe(0)
        ->and(Dozens::count())->toBe(0)
        ->and(Items::count())->toBe(0)
        ->and(Sale_items::where('sale_id', $saleId)->sole()->only('product_name', 'size', 'quantity'))
        ->toBe(['product_name' => 'حذاء رياضي', 'size' => '42', 'quantity' => 2]);
});

it('returns one line of a cash invoice whose product was deleted, without making stock', function () {
    $saleId = $this->postJson('/api/add_sales', [
        'sale_type' => Sales::CASH,
        'variants' => [Shop::variant(($this->size)('42'), 2, 25000), Shop::variant(($this->size)('41'), 1, 25000)],
    ])->assertOk()->json('result.0.id');
    $line = Sale_items::where('sale_id', $saleId)->where('size', '42')->sole();
    $this->postJson('/api/delete_product', ['id' => $this->shoes->product_id])->assertOk();

    $this->postJson('/api/retrieve_item', ['sale_item_id' => $line->id, 'quantity' => 1])
        ->assertOk()
        ->assertJsonPath('message', 'تم إرجاع المنتج بنجاح.');

    $return = SaleReturn::sole();
    expect([$return->sale_item_id, $return->quantity, (float) $return->amount, (float) $return->refund_amount])->toBe([$line->id, 1, 25000.0, 25000.0])
        ->and($line->fresh()->returned_quantity)->toBe(1)
        ->and(Sales::find($saleId)->only('total', 'retrieve'))->toEqual(['total' => 50000, 'retrieve' => 0])
        ->and(Items::count())->toBe(0)
        ->and(Dozens::count())->toBe(0);
});

it('takes a credit return of a deleted product off the debt as usual', function () {
    $customer = Shop::customer();
    // قطعتان = 50,000، دُفع منها 30,000
    $saleId = $this->postJson('/api/add_sales', [
        'sale_type' => Sales::CREDIT,
        'customer_type' => 'existing',
        'debtor_id' => $customer->id,
        'city' => 'الديوانية',
        'payment_amount' => 30000,
        'variants' => [Shop::variant(($this->size)('42'), 2, 25000)],
    ])->assertOk()->json('result.0.id');
    $sale = Sales::find($saleId);
    $this->postJson('/api/delete_product', ['id' => $this->shoes->product_id])->assertOk();

    $this->postJson('/api/retrieve_item_debtor', [
        'sale_item_id' => Sale_items::where('sale_id', $saleId)->sole()->id,
        'payment_date_id' => PaymentDate::where('sale_id', $saleId)->sole()->id,
        'debtor_user_id' => $sale->debtor_user_id,
        'sale_id' => $saleId,
        'quantity' => 1,
    ])->assertOk();

    // كما لو بقي المنتج: الصافي 25,000 ودُفع 30,000، فيعود 5,000 ولا يبقى دين
    $return = SaleReturn::sole();
    expect([$return->quantity, (float) $return->amount, (float) $return->refund_amount])->toBe([1, 25000.0, 5000.0])
        ->and(PaymentDate::sole()->amount_paid)->toEqual(25000)
        ->and(PaymentDate::sole()->remaining_amount)->toEqual(0)
        ->and($sale->fresh()->total)->toEqual(25000)
        ->and($customer->fresh()->remaining_amount)->toEqual(0)
        ->and(Items::count())->toBe(0);
});

it('hides another cashier\'s product from deleting', function () {
    $mine = ($this->product)($this->user, ['50' => 8], 'قميص قطن');
    Shop::signIn(User::factory()->create());
    $before = ($this->stock)();

    $this->postJson('/api/delete_product', ['id' => $this->shoes->product_id])
        ->assertStatus(400)
        ->assertJsonPath('message', 'المنتج غير موجود');

    expect(($this->stock)())->toBe($before)
        ->and(Items::where('dozen_id', $mine->id)->count())->toBe(1);
});

it('answers 400 to a missing, malformed or unknown product to delete', function (array $data, string $message) {
    $before = ($this->stock)();

    $this->postJson('/api/delete_product', $data)
        ->assertStatus(400)
        ->assertJsonPath('message', $message)
        ->assertJsonPath('result', []);

    expect(($this->stock)())->toBe($before);
})->with([
    'no id' => [[], 'حصل خطأ في المدخلات'],
    'not a uuid' => [['id' => '1 OR 1=1'], 'حصل خطأ في المدخلات'],
    'as a list' => [['id' => ['a']], 'حصل خطأ في المدخلات'],
    'unknown' => [['id' => '3f2b8a3e-1111-4222-8333-444455556666'], 'المنتج غير موجود'],
]);

// ---------------------------------------------------------------- الإضافة

it('adds a product with its sizes, taking the row position for a size sent without an index', function () {
    $response = $this->postJson('/api/add_product_dozen', [
        'barcode' => 'NEW-1', 'name' => 'قميص قطن', 'type' => 0, 'total_pieces' => 2, 'color' => '#FFFFFF', 'selling_price' => 15000,
        'variants' => [['index' => 0, 'size' => 'M', 'quantity' => 4], ['size' => 'L', 'quantity' => 0]],
    ])->assertOk()->assertJsonPath('message', 'تم إضافة المنتج بنجاح');

    $dozen = Dozens::where('barcode', 'NEW-1')->sole();
    expect($dozen->only('purchase_price', 'model', 'user_id'))->toBe(['purchase_price' => null, 'model' => null, 'user_id' => $this->user->id])
        ->and(Items::where('dozen_id', $dozen->id)->orderBy('index_count')->get()->map->only('size', 'quantity', 'status', 'index_count')->all())->toBe([
            ['size' => 'M', 'quantity' => 4, 'status' => 'available', 'index_count' => 0],
            ['size' => 'L', 'quantity' => 0, 'status' => 'sold_out', 'index_count' => 1],
        ])
        ->and($response->json('result.0.id'))->toBe($dozen->id)
        ->and($response->json('result.0.items'))->toHaveCount(2);
});

it('answers 400 to a malformed new product and leaves nothing behind', function (array $data, string $field) {
    $form = array_replace([
        'barcode' => 'NEW-1', 'name' => 'قميص قطن', 'type' => 0, 'total_pieces' => 1, 'color' => '#FFFFFF',
        'purchase_price' => null, 'selling_price' => 15000, 'model' => null,
        'variants' => [['index' => 0, 'size' => 'M', 'quantity' => 4]],
    ], $data);
    $before = ($this->stock)();

    $errors = $this->postJson('/api/add_product_dozen', $form)
        ->assertStatus(400)
        ->assertJsonPath('message', 'خطأ في المدخلات')
        ->json('errors');

    expect(array_keys($errors))->toContain($field)
        ->and(($this->stock)())->toBe($before);
})->with([
    'a size that is not a line' => [['variants' => ['x']], 'variants.0'],
    'index as text' => [['variants' => [['index' => 'first', 'size' => 'M', 'quantity' => 4]]], 'variants.0.index'],
    'negative quantity' => [['variants' => [['index' => 0, 'size' => 'M', 'quantity' => -1]]], 'variants.0.quantity'],
    'more than 30 sizes' => [['variants' => array_fill(0, 31, ['size' => 'M', 'quantity' => 1])], 'variants'],
    'barcode too long' => [['barcode' => str_repeat('1', 256)], 'barcode'],
    'price above the column' => [['selling_price' => 100000000], 'selling_price'],
    'model as a list' => [['model' => ['A']], 'model'],
]);

it('leaves no product behind when a size fails to save half way', function () {
    Items::creating(fn () => throw new RuntimeException('انقطع الاتصال بقاعدة البيانات'));
    $before = ($this->stock)();
    $this->withoutExceptionHandling();

    expect(fn () => $this->postJson('/api/add_product_dozen', [
        'barcode' => 'NEW-1', 'name' => 'قميص قطن', 'type' => 0, 'total_pieces' => 1, 'color' => '#FFFFFF',
        'purchase_price' => null, 'selling_price' => 15000, 'model' => null,
        'variants' => [['index' => 0, 'size' => 'M', 'quantity' => 4]],
    ]))->toThrow(RuntimeException::class);

    expect(($this->stock)())->toBe($before);
});

// ---------------------------------------------------------------- التحقق من المدخلات

it('answers 400 when a saved size comes without the quantity shown at opening', function () {
    $shown = ($this->open)();
    $form = ($this->form)($shown, ['42' => 20]);
    unset($form['variants'][1]['loaded_quantity']);
    $before = ($this->stock)();

    ($this->save)($form)
        ->assertStatus(400)
        ->assertJsonPath('message', 'حصل خطأ في المدخلات')
        ->assertJsonPath('errors', ['variants.1.loaded_quantity' => ['الكمية التي ظهرت عند فتح المنتج مطلوبة لكل مقاس محفوظ']]);

    expect(($this->stock)())->toBe($before);
});

it('answers 400 in Arabic to a missing or wrong field, never 500', function (array $data, string $field) {
    $form = ($this->form)(($this->open)());
    foreach ($data as $path => $value) {
        if ($value === 'ABSENT') {
            data_forget($form, $path);
        } else {
            data_set($form, $path, $value);
        }
    }
    $before = ($this->stock)();

    $errors = ($this->save)($form)
        ->assertStatus(400)
        ->assertJsonPath('message', 'حصل خطأ في المدخلات')
        ->json('errors');

    expect(array_keys($errors))->toContain($field)
        ->and(collect($errors)->flatten()->every(fn ($message) => preg_match('/\p{Arabic}/u', $message) === 1))->toBeTrue()
        ->and(($this->stock)())->toBe($before);
})->with([
    'no product id' => [['id_product' => 'ABSENT'], 'id_product'],
    'product id not a uuid' => [['id_product' => 'x'], 'id_product'],
    'dozen id not a uuid' => [['id_dozen' => '1 OR 1=1'], 'id_dozen'],
    'dozen id as a list' => [['id_dozen' => ['a']], 'id_dozen'],
    'no name' => [['name' => 'ABSENT'], 'name'],
    'short name' => [['name' => 'ab'], 'name'],
    'unknown type' => [['type' => 2], 'type'],
    'type as a list' => [['type' => [1]], 'type'],
    'too many pieces' => [['total_pieces' => 31], 'total_pieces'],
    'no colour' => [['color' => 'ABSENT'], 'color'],
    'purchase price left out' => [['purchase_price' => 'ABSENT'], 'purchase_price'],
    'purchase price as text' => [['purchase_price' => 'غالي'], 'purchase_price'],
    'purchase price too small' => [['purchase_price' => 999], 'purchase_price'],
    'no selling price' => [['selling_price' => 'ABSENT'], 'selling_price'],
    'selling price too small' => [['selling_price' => 500], 'selling_price'],
    'selling price above the column' => [['selling_price' => 100000000], 'selling_price'],
    'model left out' => [['model' => 'ABSENT'], 'model'],
    'model as a list' => [['model' => ['A']], 'model'],
    'no barcode' => [['barcode' => 'ABSENT'], 'barcode'],
    'no sizes' => [['variants' => 'ABSENT'], 'variants'],
    'empty sizes' => [['variants' => []], 'variants'],
    'sizes not a list' => [['variants' => ['a' => ['size' => '40', 'index' => 1, 'quantity' => 1]]], 'variants'],
    'more than 30 sizes' => [['variants' => array_fill(0, 31, ['size' => '40', 'index' => 1, 'quantity' => 1])], 'variants'],
    'a size that is not a line' => [['variants.0' => 'x'], 'variants.0'],
    'size id not a uuid' => [['variants.0.id' => 'abc'], 'variants.0.id'],
    'same size twice' => [['variants.0.id' => '3f2b8a3e-1111-4222-8333-444455556666', 'variants.1.id' => '3f2b8a3e-1111-4222-8333-444455556666'], 'variants.1.id'],
    'no size name' => [['variants.0.size' => 'ABSENT'], 'variants.0.size'],
    'size name too long' => [['variants.0.size' => 'XXXL'], 'variants.0.size'],
    'no index' => [['variants.0.index' => 'ABSENT'], 'variants.0.index'],
    'index as text' => [['variants.0.index' => 'first'], 'variants.0.index'],
    'no quantity' => [['variants.0.quantity' => 'ABSENT'], 'variants.0.quantity'],
    'negative quantity' => [['variants.0.quantity' => -1], 'variants.0.quantity'],
    'fraction of a piece' => [['variants.0.quantity' => 1.5], 'variants.0.quantity'],
    'quantity as text' => [['variants.0.quantity' => 'عشرة'], 'variants.0.quantity'],
    'quantity too large' => [['variants.0.quantity' => 1000000], 'variants.0.quantity'],
    'negative shown quantity' => [['variants.0.loaded_quantity' => -1], 'variants.0.loaded_quantity'],
    'shown sizes left out' => [['loaded_ids' => 'ABSENT'], 'loaded_ids'],
    'shown sizes not a list' => [['loaded_ids' => 'abc'], 'loaded_ids'],
    'shown size not a uuid' => [['loaded_ids.0' => 'abc'], 'loaded_ids.0'],
    'a saved size that was not shown' => [['loaded_ids.0' => '3f2b8a3e-1111-4222-8333-444455556666'], 'variants.0.id'],
    'shown quantity as text' => [['variants.0.loaded_quantity' => 'x'], 'variants.0.loaded_quantity'],
]);

it('answers 400 to an empty request and to numbers too big to hold', function () {
    $this->postJson('/api/edit_product', [])
        ->assertStatus(400)
        ->assertJsonStructure(['errors' => ['id_product', 'id_dozen', 'barcode', 'name', 'type', 'total_pieces', 'color', 'purchase_price', 'selling_price', 'model', 'loaded_ids', 'variants']]);

    $this->call('POST', '/api/edit_product', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        content: '{"selling_price": 1e400, "purchase_price": -1e400, "variants": [{"quantity": 1e400, "loaded_quantity": 1e400, "id": "3f2b8a3e-1111-4222-8333-444455556666"}]}')
        ->assertStatus(400)
        ->assertJsonValidationErrorFor('selling_price', 'errors')
        ->assertJsonValidationErrorFor('purchase_price', 'errors')
        ->assertJsonValidationErrorFor('variants.0.quantity', 'errors')
        ->assertJsonValidationErrorFor('variants.0.loaded_quantity', 'errors');
});

it('keeps the barcode unique among all users, and lets the product keep its own', function () {
    $stranger = User::factory()->create();
    $theirs = ($this->product)($stranger, ['40' => 1], 'بنطرون');
    $shown = ($this->open)();
    $before = ($this->stock)();

    ($this->save)(($this->form)($shown, [], ['barcode' => $theirs->barcode]))
        ->assertStatus(400)
        ->assertJsonPath('errors.barcode', ['الباركود مستخدم من قبل']);
    expect(($this->stock)())->toBe($before);

    ($this->save)(($this->form)($shown, ['41' => 6]))->assertOk();
    expect(($this->size)('41')->quantity)->toBe(6);
});

// ---------------------------------------------------------------- get_dozen

it('reads the product fresh from the database, sizes in display order', function () {
    expect(($this->open)()['items'][1]['quantity'])->toBe(15);

    ($this->sell)(($this->size)('42'), 4);
    ($this->size)('41')->update(['index_count' => 9]);

    $shown = ($this->open)();
    expect(array_column($shown['items'], 'size'))->toBe(['42', '43', '41'])
        ->and($shown['items'][0]['quantity'])->toBe(11)
        ->and($shown['product']['name'])->toBe('حذاء رياضي')
        ->and($shown)->toHaveKeys(['barcode', 'color', 'model', 'purchase_price', 'selling_price', 'total_pieces']);
});

it('answers 400 to a missing, malformed or unknown product id', function (string $query, string $message) {
    $this->getJson('/api/get_dozen'.$query)
        ->assertStatus(400)
        ->assertJsonPath('message', $message)
        ->assertJsonPath('result', []);
})->with([
    'no id' => ['', 'حصل خطأ في المدخلات'],
    'not a uuid' => ['?id=12', 'حصل خطأ في المدخلات'],
    'as a list' => ['?id[]=a', 'حصل خطأ في المدخلات'],
    'unknown' => ['?id=3f2b8a3e-1111-4222-8333-444455556666', 'المنتج غير موجود'],
]);
