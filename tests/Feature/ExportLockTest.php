<?php

use App\Http\Controllers\SalesReportController;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\Support\Shop;

// ملف واحد في كل مرة لكل مستخدم: ملفا تقرير المبيعات وملف كشف الحساب يشتركون في قفل export:<user id>.
// الطلب الثاني والأول ما زال يُجهَّز يُرد 400 برسالة، والقفل يُفك بعد الملف ولو رُفض أو تعطّل.
// يعمل على مخزن الاختبار (array) وعلى مخزن المحل (database، جدول cache_locks).

const EXPORT_BUSY_MESSAGE = 'يُجهَّز لك ملف آخر الآن. انتظر حتى ينتهي ثم أعد المحاولة.';

beforeEach(function () {
    $this->user = Shop::signIn();
    $this->customer = Shop::customer();
    $item = Shop::item($this->user, 10, 25000);
    $this->postJson('/api/add_sales', ['sale_type' => 0, 'variants' => [Shop::variant($item, 1, 25000)]])->assertOk();

    $today = now('Asia/Baghdad')->toDateString();
    $this->exports = [
        'sales report pdf' => fn () => $this->get('/api/export_sales_report?'.http_build_query(['date_from' => $today, 'date_to' => $today, 'format' => 'pdf']), ['Accept' => 'application/json']),
        'sales report xlsx' => fn () => $this->get('/api/export_sales_report?'.http_build_query(['date_from' => $today, 'date_to' => $today, 'format' => 'xlsx']), ['Accept' => 'application/json']),
        'customer statement' => fn () => $this->get('/api/export_customer_statement?id='.$this->customer->id, ['Accept' => 'application/json']),
    ];

    // ملف آخر يُجهَّز الآن لهذا المستخدم: يأخذ القفل نفسه كما يأخذه الطلب الأول
    $this->busy = fn (?User $user = null) => tap(Cache::lock('export:'.($user ?? $this->user)->id, 60), fn ($lock) => expect($lock->get())->toBeTrue());
});

dataset('stores', ['array', 'database']);
dataset('exports', ['sales report pdf', 'sales report xlsx', 'customer statement']);

it('refuses a second file while the first is being made, then makes it once the first is done', function (string $store, string $export) {
    config(['cache.default' => $store]);
    $first = ($this->busy)();

    ($this->exports[$export])()
        ->assertStatus(400)
        ->assertJsonPath('message', EXPORT_BUSY_MESSAGE)
        ->assertJsonPath('errors', [])
        ->assertJsonPath('result', []);

    // الرفض لم يفك قفل الملف الأول
    expect(Cache::lock('export:'.$this->user->id, 60)->get())->toBeFalse();

    $first->release();
    ($this->exports[$export])()->assertOk();
})->with('stores')->with('exports');

it('shares one lock between the sales report and the customer statement', function (string $store) {
    config(['cache.default' => $store]);
    $first = ($this->busy)();

    foreach ($this->exports as $export) {
        $export()->assertStatus(400)->assertJsonPath('message', EXPORT_BUSY_MESSAGE);
    }

    $first->release();
})->with('stores');

it('frees the lock after a file, so the next file is made at once', function (string $store, string $export) {
    config(['cache.default' => $store]);

    ($this->exports[$export])()->assertOk();
    ($this->exports[$export])()->assertOk();

    $lock = Cache::lock('export:'.$this->user->id, 60);
    expect($lock->get())->toBeTrue();
    $lock->release();
    if ($store === 'database') {
        expect(DB::table('cache_locks')->count())->toBe(0);
    }
})->with('stores')->with('exports');

it('keeps the lock in the cache_locks table of the shop store while a file is made', function () {
    config(['cache.default' => 'database']);
    $first = ($this->busy)();

    expect(DB::table('cache_locks')->pluck('key')->all())->toHaveCount(1)
        ->and(DB::table('cache_locks')->value('key'))->toEndWith('export:'.$this->user->id);

    $first->release();
    expect(DB::table('cache_locks')->count())->toBe(0);
});

it('frees the lock after a refused file', function (string $store) {
    config(['cache.default' => $store]);

    // عميل غير موجود: يُرفض من داخل القفل بالرمز 404
    $this->get('/api/export_customer_statement?id='.Str::uuid(), ['Accept' => 'application/json'])
        ->assertNotFound()
        ->assertJsonPath('message', 'العميل غير موجود');

    $lock = Cache::lock('export:'.$this->user->id, 60);
    expect($lock->get())->toBeTrue();
    $lock->release();
})->with('stores');

it('frees the lock after a file that broke half way', function (string $store, string $export, string $view) {
    config(['cache.default' => $store]);
    View::composer($view, fn () => throw new RuntimeException('نفدت الذاكرة'));

    ($this->exports[$export])()->assertStatus(500);

    $lock = Cache::lock('export:'.$this->user->id, 60);
    expect($lock->get())->toBeTrue();
    $lock->release();
})->with('stores')->with([
    'sales report' => ['sales report pdf', 'pdf.sales-report'],
    'customer statement' => ['customer statement', 'pdf.customer-statement'],
]);

it('does not hold back another cashier', function (string $store) {
    config(['cache.default' => $store]);
    $other = User::factory()->create();
    $theirs = ($this->busy)($other);

    ($this->exports['sales report pdf'])()->assertOk();
    ($this->exports['customer statement'])()->assertOk();

    $theirs->release();
})->with('stores');

it('does not take the lock for a request with wrong filters', function (string $store) {
    config(['cache.default' => $store]);
    $first = ($this->busy)();

    // الخطأ في المدخلات يُرد كما هو، لا «يُجهَّز لك ملف آخر»
    $this->get('/api/export_sales_report?format=pdf', ['Accept' => 'application/json'])
        ->assertStatus(400)
        ->assertJsonPath('message', 'حصل خطأ في المدخلات');

    $first->release();
})->with('stores');

it('keeps the lock long enough for the slowest file', function () {
    expect(SalesReportController::EXPORT_LOCK_SECONDS)->toBeGreaterThanOrEqual(120)
        ->and(SalesReportController::EXPORT_BUSY)->toBe(EXPORT_BUSY_MESSAGE);
});
