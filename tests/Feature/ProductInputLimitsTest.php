<?php

use App\Models\Dozens;
use App\Models\Items;
use App\Models\Product;
use Illuminate\Support\Str;
use Tests\Support\Shop;

// حدود مدخلات المنتج: أسعار الإضافة بقاعدة decimal كالتعديل، وطول loaded_ids في التعديل.

beforeEach(function () {
    $this->user = Shop::signIn();

    $this->stock = fn () => [
        Product::orderBy('id')->get()->toArray(),
        Dozens::orderBy('id')->get()->toArray(),
        Items::orderBy('id')->get()->toArray(),
    ];

    $this->newProduct = fn (array $data = []) => array_replace([
        'barcode' => 'NEW-1', 'name' => 'قميص قطن', 'type' => 0, 'total_pieces' => 1, 'color' => '#FFFFFF',
        'purchase_price' => null, 'selling_price' => 15000, 'model' => null,
        'variants' => [['index' => 0, 'size' => 'M', 'quantity' => 4]],
    ], $data);

    // الطلب كما ترسله الواجهة، والنص كما هو: json_encode يكتب 1e400 رقماً لا يمثله PHP
    $this->rawPost = fn (string $uri, string $json) => $this->call('POST', $uri,
        server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: $json);

    // منتج بثلاثة قياسات لاختبارات التعديل
    $this->postJson('/api/add_product_dozen', ($this->newProduct)([
        'barcode' => 'EDIT-1', 'total_pieces' => 3,
        'variants' => [['size' => '41', 'quantity' => 5], ['size' => '42', 'quantity' => 15], ['size' => '43', 'quantity' => 3]],
    ]))->assertOk();
    $this->shoes = Dozens::where('barcode', 'EDIT-1')->sole();

    // ما ترسله نافذة التعديل بلا تغيير، و loaded_ids معرّفات القياسات التي ظهرت عند فتحها
    $this->form = function (array $data = []): array {
        $shown = $this->getJson('/api/get_dozen?id='.$this->shoes->id)->assertOk()->json('result.0');

        return array_replace([
            'id_product' => $shown['product']['id'], 'id_dozen' => $shown['id'], 'name' => $shown['product']['name'],
            'type' => $shown['product']['type'], 'barcode' => $shown['barcode'], 'total_pieces' => $shown['total_pieces'],
            'color' => $shown['color'], 'purchase_price' => $shown['purchase_price'], 'selling_price' => $shown['selling_price'],
            'model' => $shown['model'], 'loaded_ids' => array_column($shown['items'], 'id'),
            'variants' => array_map(fn ($item, $index) => [
                'id' => $item['id'], 'size' => $item['size'], 'index' => $index,
                'quantity' => $item['quantity'], 'loaded_quantity' => $item['quantity'],
            ], $shown['items'], array_keys($shown['items'])),
        ], $data);
    };

    // معرّفات لا تعود لأي قياس، كما قد يرسلها من يعبث بالطلب
    $this->strangers = fn (int $count) => array_map(fn () => (string) Str::uuid(), range(1, $count));
});

// ---------------------------------------------------------------- أسعار الإضافة

it('refuses an infinite price in a new product with a 400, never 500', function (string $field, string $number) {
    $before = ($this->stock)();
    $json = json_encode(($this->newProduct)([$field => 'PLACEHOLDER']));

    ($this->rawPost)('/api/add_product_dozen', str_replace('"PLACEHOLDER"', $number, $json))
        ->assertStatus(400)
        ->assertJsonPath('message', 'خطأ في المدخلات')
        ->assertJsonValidationErrorFor($field, 'errors');

    expect(($this->stock)())->toBe($before);
})->with(['selling_price', 'purchase_price'])->with(['1e400', '-1e400', '1E999']);

it('refuses a price that is huge, negative, small or not a plain number', function (string $field, mixed $price, string $message) {
    $before = ($this->stock)();

    $this->postJson('/api/add_product_dozen', ($this->newProduct)([$field => $price]))
        ->assertStatus(400)
        ->assertJsonPath('message', 'خطأ في المدخلات')
        ->assertJsonPath("errors.{$field}", [$message]);

    expect(($this->stock)())->toBe($before);
})->with([
    'selling: huge' => ['selling_price', 1e20, 'سعر البيع يجب أن يكون رقماً'],
    'selling: above the column' => ['selling_price', 100000000, 'سعر البيع أكبر من الحد المسموح'],
    'selling: negative' => ['selling_price', -15000, 'سعر البيع يجب أن يكون أكبر من أو يساوي 1000'],
    'selling: text' => ['selling_price', 'غالي', 'سعر البيع يجب أن يكون رقماً'],
    'selling: exponent 15e2' => ['selling_price', '15e2', 'سعر البيع يجب أن يكون رقماً'],
    'selling: exponent 1e3' => ['selling_price', '1e3', 'سعر البيع يجب أن يكون رقماً'],
    'selling: a list' => ['selling_price', [15000], 'سعر البيع يجب أن يكون رقماً'],
    'purchase: huge' => ['purchase_price', '1000000000000', 'سعر الشراء أكبر من الحد المسموح'],
    'purchase: negative' => ['purchase_price', -1500, 'سعر الشراء يجب أن يكون أكبر من أو يساوي 1000'],
    'purchase: text' => ['purchase_price', 'abc', 'سعر الشراء يجب أن يكون رقماً'],
    'purchase: exponent 15e2' => ['purchase_price', '15e2', 'سعر الشراء يجب أن يكون رقماً'],
    'purchase: exponent 1e3' => ['purchase_price', '1e3', 'سعر الشراء يجب أن يكون رقماً'],
    'purchase: hex' => ['purchase_price', '0x5DC', 'سعر الشراء يجب أن يكون رقماً'],
]);

it('saves the prices as numbers rounded to fils, the way the edit window does', function () {
    $this->postJson('/api/add_product_dozen', ($this->newProduct)(['purchase_price' => '1500.50', 'selling_price' => '15000.756']))
        ->assertOk()
        ->assertJsonPath('message', 'تم إضافة المنتج بنجاح');

    $dozen = Dozens::where('barcode', 'NEW-1')->sole();
    expect($dozen->getRawOriginal('purchase_price'))->toBe('1500.5')
        ->and((float) $dozen->selling_price)->toBe(15000.76);

    // ونافذة التعديل تحفظه كما فتحته
    $shown = $this->getJson('/api/get_dozen?id='.$dozen->id)->assertOk()->json('result.0');
    $this->postJson('/api/edit_product', [
        'id_product' => $shown['product']['id'], 'id_dozen' => $shown['id'], 'name' => $shown['product']['name'],
        'type' => $shown['product']['type'], 'barcode' => $shown['barcode'], 'total_pieces' => $shown['total_pieces'],
        'color' => $shown['color'], 'purchase_price' => $shown['purchase_price'], 'selling_price' => $shown['selling_price'],
        'model' => $shown['model'], 'loaded_ids' => array_column($shown['items'], 'id'),
        'variants' => array_map(fn ($item) => [
            'id' => $item['id'], 'size' => $item['size'], 'index' => 0, 'quantity' => $item['quantity'], 'loaded_quantity' => $item['quantity'],
        ], $shown['items']),
    ])->assertOk();
});

it('still adds a product with whole prices and without a purchase price', function () {
    $this->postJson('/api/add_product_dozen', ($this->newProduct)(['purchase_price' => 12000, 'selling_price' => 15000]))->assertOk();
    $this->postJson('/api/add_product_dozen', ($this->newProduct)(['barcode' => 'NEW-2']))->assertOk();

    expect((float) Dozens::where('barcode', 'NEW-1')->sole()->purchase_price)->toBe(12000.0)
        ->and(Dozens::where('barcode', 'NEW-2')->sole()->purchase_price)->toBeNull();
});

// ---------------------------------------------------------------- طول loaded_ids في التعديل

it('refuses more than 60 shown sizes with a 400, and saves nothing', function () {
    $form = ($this->form)();
    $form['loaded_ids'] = [...$form['loaded_ids'], ...($this->strangers)(58)];
    $before = ($this->stock)();

    $this->postJson('/api/edit_product', $form)
        ->assertStatus(400)
        ->assertJsonPath('message', 'حصل خطأ في المدخلات')
        ->assertJsonPath('errors', ['loaded_ids' => ['قائمة المقاسات التي ظهرت عند فتح المنتج أطول من المسموح']]);

    expect(count($form['loaded_ids']))->toBe(61)
        ->and(($this->stock)())->toBe($before);
});

it('refuses a list of thousands of ids at once, before comparing them with each other', function (string $field) {
    $form = ($this->form)();
    if ($field === 'loaded_ids') {
        $form['loaded_ids'] = ($this->strangers)(16000);
    } else {
        $form['variants'] = array_map(fn ($id) => ['id' => $id, 'size' => '40', 'index' => 0, 'quantity' => 1, 'loaded_quantity' => 1], ($this->strangers)(16000));
        $form['loaded_ids'] = array_column($form['variants'], 'id');
        $form['loaded_ids'] = array_slice($form['loaded_ids'], 0, 3);
    }
    $before = ($this->stock)();

    $started = microtime(true);
    $errors = $this->postJson('/api/edit_product', $form)
        ->assertStatus(400)
        ->assertJsonPath('message', 'حصل خطأ في المدخلات')
        ->json('errors');
    $seconds = microtime(true) - $started;

    // كان الرفض يأخذ 12.9 ثانية لـ 16,000 معرّف، والآن أقل من ثانية. المهلة واسعة كي لا يفشل الاختبار
    // على جهاز مشغول (فشل مرة بمهلة ثانيتين أثناء بناء الواجهة)، وتبقى أقل بكثير من البطء القديم
    expect(array_keys($errors))->toBe([$field])
        ->and($seconds)->toBeLessThan(5.0)
        ->and(($this->stock)())->toBe($before);
})->with(['loaded_ids', 'variants']);

it('still saves an edit with 60 shown ids, the shown sizes among them', function () {
    $form = ($this->form)();
    $form['loaded_ids'] = [...($this->strangers)(57), ...$form['loaded_ids']];
    $form['variants'][1]['quantity'] = 20;

    $this->postJson('/api/edit_product', $form)
        ->assertOk()
        ->assertJsonPath('message', 'تم تعديل المنتج بنجاح');

    expect(count($form['loaded_ids']))->toBe(60)
        ->and(Items::where('dozen_id', $this->shoes->id)->orderBy('index_count')->pluck('quantity')->all())->toBe([5, 20, 3]);
});

it('still answers the usual field errors for a list that is short enough', function () {
    $form = ($this->form)();
    $form['loaded_ids'][] = $form['loaded_ids'][0];

    $this->postJson('/api/edit_product', $form)
        ->assertStatus(400)
        ->assertJsonValidationErrors(['loaded_ids.3' => 'تكرر أحد المقاسات في قائمة ما ظهر عند فتح المنتج'], 'errors');

    // وما ليس قائمة يصل إلى الفحص الكامل
    $this->postJson('/api/edit_product', ($this->form)(['loaded_ids' => 'abc', 'name' => 'ab']))
        ->assertStatus(400)
        ->assertJsonValidationErrorFor('loaded_ids', 'errors')
        ->assertJsonValidationErrorFor('name', 'errors');
});
