<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * معرّفات الدفعات التي اختارتها الواجهة، كي لا تُسجَّل الدفعة مرتين إذا ضاع الرد وأُعيد إرسالها.
     *
     * الشرط مقصود: استرجاع نسخة احتياطية قديمة يعيد جدول migrations إلى ما قبل هذا الترحيل
     * ويُبقي الجدول، فيجب أن ينجح تشغيله مرة ثانية.
     */
    public function up(): void
    {
        if (Schema::hasTable('payment_requests')) {
            return;
        }

        Schema::create('payment_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();                // request_id كما أرسلته الواجهة
            $table->uuid('user_id');                      // من سجّل الدفعة
            $table->uuid('debtor_user_id')->index();
            $table->uuid('payment_date_id')->nullable();  // الفاتورة في الدفعة على فاتورة، وفارغ في الدفعة العامة
            $table->string('kind', 10);                   // invoice أو general
            $table->decimal('amount', 10, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_requests');
    }
};
