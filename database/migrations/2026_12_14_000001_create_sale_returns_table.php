<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * الفهارس التي يحتاجها كشف حساب العميل وقوائم الفواتير وفحص تكرار هاتف العميل.
     */
    private array $indexes = [
        'debtor_users' => ['phone'],
        'sales' => ['debtor_user_id'],
        'sale_items' => ['sale_id'],
        'payment_dates' => ['debtor_user_id', 'sale_id'],
        'customer_payment_histories' => ['debtor_user_id', 'payment_date_id'],
    ];

    /**
     * سجل المرتجعات: كل إرجاع بتاريخه وقيمته وما أُعيد نقداً للعميل.
     *
     * الشروط قبل كل خطوة مقصودة: استرجاع نسخة احتياطية قديمة يعيد جدول migrations إلى ما قبل
     * هذا الترحيل ويُبقي الجدول، فيجب أن ينجح تشغيله مرة ثانية.
     */
    public function up(): void
    {
        if (! Schema::hasTable('sale_returns')) {
            Schema::create('sale_returns', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('user_id');
                $table->uuid('sale_id')->index();
                $table->uuid('sale_item_id')->index();
                $table->integer('quantity');
                $table->decimal('price', 10, 2);                    // سعر القطعة وقت الإرجاع
                $table->decimal('amount', 10, 2);                   // السعر × الكمية
                $table->decimal('refund_amount', 10, 2)->default(0); // المُعاد نقداً للعميل
                $table->timestamps();
            });
        }

        foreach ($this->indexes as $table => $columns) {
            foreach ($columns as $column) {
                if (! Schema::hasIndex($table, [$column])) {
                    Schema::table($table, function (Blueprint $blueprint) use ($column) {
                        $blueprint->index($column);
                    });
                }
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasIndex($table, [$column])) {
                    Schema::table($table, function (Blueprint $blueprint) use ($column) {
                        $blueprint->dropIndex([$column]);
                    });
                }
            }
        }

        Schema::dropIfExists('sale_returns');
    }
};
