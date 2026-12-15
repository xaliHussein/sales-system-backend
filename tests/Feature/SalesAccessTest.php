<?php

use App\Models\PaymentDate;
use App\Models\Sales;
use Illuminate\Support\Facades\DB;
use Tests\Support\Shop;

// الوصول: لا شيء بلا تسجيل دخول، ولا يغيّر مستخدم فاتورة غيره.

it('asks for a sign in first', function (string $method, string $url) {
    $this->json($method, "/api/{$url}")->assertStatus(401);
})->with([
    ['GET', 'get_customers'],
    ['GET', 'search_customers'],
    ['GET', 'get_customer_statement'],
    ['GET', 'export_customer_statement'],
    ['GET', 'get_debtor_users'],
    ['POST', 'add_sales'],
    ['POST', 'change_sale_type'],
    ['POST', 'add_debtor_users'],
]);

describe('two cashiers', function () {
    beforeEach(function () {
        $this->owner = Shop::signIn();
        $this->item = Shop::item($this->owner, 10, 25000);
        $this->customer = Shop::customer();

        // فاتورة لصاحبها: قطعتان بسعر 25,000
        $this->sell = fn (int $type): Sales => Sales::with(['sale_items', 'paymentDates'])->find(
            $this->postJson('/api/add_sales', [
                'sale_type' => $type, 'customer_type' => 'existing', 'debtor_id' => $this->customer->id, 'city' => 'عفك',
                'variants' => [Shop::variant($this->item, 2, 25000)],
            ])->assertOk()->json('result.0.id')
        );

        $this->everything = fn () => array_map(
            fn ($table) => DB::table($table)->orderBy('id')->get()->toArray(),
            ['sales', 'sale_items', 'items', 'payment_dates', 'customer_payment_histories', 'debtor_users', 'sale_returns']
        );
    });

    it('refuses to change the invoice of another cashier', function (string $url, int $type, Closure $payload) {
        $sale = ($this->sell)($type);
        $body = $payload($sale);
        $before = ($this->everything)();

        Shop::signIn();
        $this->postJson("/api/{$url}", $body)->assertStatus(400)->assertJsonPath('message', 'الفاتورة غير موجودة');
        expect(($this->everything)())->toEqual($before);

        // الطلب نفسه من صاحب الفاتورة مقبول: سبب الرفض المستخدم لا الطلب.
        Shop::signIn($this->owner);
        $this->postJson("/api/{$url}", $body)->assertOk();
        expect(($this->everything)())->not->toEqual($before);
    })->with([
        'edit' => ['update_sale', Sales::CASH, fn ($sale) => ['sale_id' => $sale->id, 'items' => [['id' => $sale->sale_items[0]->id, 'quantity' => 1, 'price' => 1000]]]],
        'return one item' => ['retrieve_item', Sales::CASH, fn ($sale) => ['sale_item_id' => $sale->sale_items[0]->id, 'quantity' => 1]],
        'return all' => ['retrieve_all_items', Sales::CASH, fn ($sale) => ['sale_id' => $sale->id]],
        'deliver' => ['change_type_delivery', Sales::DELIVERY, fn ($sale) => ['sale_id' => $sale->id]],
        'to credit' => ['change_sale_type', Sales::CASH, fn ($sale) => ['sale_id' => $sale->id, 'sale_type' => 1, 'debtor_id' => $sale->debtor_user_id]],
        'to credit for a new customer' => ['change_sale_type', Sales::CASH, fn ($sale) => ['sale_id' => $sale->id, 'sale_type' => 1, 'customer_type' => 'new', 'name' => 'زينب']],
        'name the customer' => ['add_info_customer', Sales::CASH, fn ($sale) => ['sale_id' => $sale->id, 'name' => 'زينب']],
    ]);

    it('shares the customers, their debts and their credit invoices', function () {
        $sale = ($this->sell)(Sales::CREDIT);

        Shop::signIn();
        $this->getJson('/api/search_customers')->assertOk()->assertJsonPath('result.0.id', $this->customer->id);
        $this->getJson('/api/get_sales_to_debtor_with_payments_items?id='.$sale->id)->assertOk()->assertJsonPath('result.0.id', $sale->id);
        $this->postJson('/api/add_new_payment', [
            'payment_date_id' => $sale->paymentDates->id, 'debtor_user_id' => $this->customer->id, 'amount_paid' => 10000,
        ])->assertOk();

        expect(PaymentDate::sole()->remaining_amount)->toEqual(40000)
            ->and($this->customer->fresh()->remaining_amount)->toEqual(40000);

        // شاشة «مبيعات الآجل» تعرض فواتير كل المستخدمين، فأزرارها تعمل عليها كلها.
        $ids = ['sale_id' => $sale->id, 'debtor_user_id' => $this->customer->id, 'payment_date_id' => $sale->paymentDates->id];
        $this->postJson('/api/retrieve_item_debtor', $ids + ['sale_item_id' => $sale->sale_items[0]->id, 'quantity' => 1])
            ->assertOk()->assertJsonPath('result.debtor_user_remaining', 15000);
        expect($this->item->fresh()->quantity)->toEqual(9);

        $this->postJson('/api/change_debit_type', $ids)->assertOk();
        expect((int) $sale->fresh()->sale_type)->toBe(Sales::CASH)
            ->and($this->customer->fresh()->remaining_amount)->toEqual(0);
    });
});
