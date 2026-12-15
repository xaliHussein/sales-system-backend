<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['sale_id', 'returned_quantity', 'quantity'];

    /**
     * تقرير المبيعات يحسب من أسطر كل فاتورة عددها وقطعها وما رجع منها، وكل ذلك في هذه الأعمدة الثلاثة.
     * بهذا الفهرس يُقرأ الفهرس وحده بدل صف كامل لكل سطر بمكان عشوائي (المعرّفات UUID)، وهو مع إعادة كتابة
     * الاستعلام ما خفّض تقرير سنة على MariaDB من نحو 25 ثانية إلى نحو 3 ثوانٍ عند القياس. ويكفي أيضاً لإيجاد الأسطر الراجعة في كشف الحساب.
     *
     * الشرط قبل الإضافة مقصود: استرجاع نسخة احتياطية قديمة قد يعيد تشغيل الترحيل والجدول قائم.
     */
    public function up(): void
    {
        if (! Schema::hasIndex('sale_items', self::COLUMNS)) {
            Schema::table('sale_items', function (Blueprint $table) {
                $table->index(self::COLUMNS, 'sale_items_report_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('sale_items', self::COLUMNS)) {
            Schema::table('sale_items', function (Blueprint $table) {
                $table->dropIndex('sale_items_report_index');
            });
        }
    }
};
