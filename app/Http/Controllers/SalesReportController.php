<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessException;
use App\Services\SalesReportExcel;
use App\Services\SalesReportPdf;
use App\Services\SalesReportService;
use App\Traits\SendResponse;
use Closure;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** تقرير مبيعات المستخدم الحالي: الشاشة، وملفا PDF وExcel بالفلاتر نفسها. الحساب كله في SalesReportService. */
class SalesReportController extends Controller
{
    use SendResponse;

    private const MAX_DAYS = 366;

    private const MAX_PDF_INVOICES = 3000;

    private const MAX_XLSX_INVOICES = 50000;

    /**
     * مدة قفل الملف إن انتهى الطلب قبل أن يفكّه (توقف PHP عند max_execution_time مثلاً، وفي DEPLOYMENT.md أنه 120).
     * أطول من أبطأ ملف، فلا يبدأ ملف ثانٍ والأول ما زال يُجهَّز.
     */
    public const EXPORT_LOCK_SECONDS = 180;

    public const EXPORT_BUSY = 'يُجهَّز لك ملف آخر الآن. انتظر حتى ينتهي ثم أعد المحاولة.';

    public function __construct(private readonly SalesReportService $reports) {}

    public function index(Request $request)
    {
        $filters = $this->filters($request, [
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $report = $this->reports->report(auth()->id(), $filters);
        $page = $this->reports->page($report, (int) ($filters['page'] ?? 1), (int) ($filters['per_page'] ?? 25));

        return $this->send_response(200, 'تم احضار تقرير المبيعات بنجاح', [], $page);
    }

    /** الملف لا JSON عند النجاح. الأخطاء تبقى JSON بالرمز 400. */
    public function export(Request $request, SalesReportPdf $pdf, SalesReportExcel $excel)
    {
        $filters = $this->filters($request, ['format' => 'bail|required|string|in:pdf,xlsx']);
        [$limit, $refusal] = $filters['format'] === 'pdf'
            ? [self::MAX_PDF_INVOICES, 'عدد الفواتير أكبر من 3,000 في ملف PDF واحد. اختر فترة أقصر، أو نزّل ملف Excel.']
            : [self::MAX_XLSX_INVOICES, 'عدد الفواتير أكبر من 50,000. اختر فترة أقصر.'];

        return self::oneExportAtATime(function () use ($filters, $limit, $refusal, $pdf, $excel) {
            // عدّ سريع قبل حساب التقرير كله، فلا تنتظر فترة كبيرة عشرات الثواني لتُرفض. إن بقي بعده فلتر قد
            // يُسقط فواتير فالعدد حد أعلى فقط، ويُحسب التقرير ويُفحص عدده الدقيق.
            ['count' => $count, 'exact' => $exact] = $this->reports->count(auth()->id(), $filters);
            if ($exact && $count > $limit) {
                throw new BusinessException($refusal);
            }

            $report = $this->reports->report(auth()->id(), $filters);
            if ($report['summary']['invoices'] > $limit) {
                throw new BusinessException($refusal);
            }

            $user = (string) auth()->user()->name;
            [$content, $type] = $filters['format'] === 'pdf'
                ? [$pdf->render($report, $user), 'application/pdf']
                : [$excel->render($report, $user), SalesReportExcel::MIME];

            return response($content, 200, [
                'Content-Type' => $type,
                'Content-Disposition' => $this->reports->disposition($report['period'], $filters['format']),
                'Cache-Control' => 'private, no-store',
            ]);
        });
    }

    /**
     * ملف واحد في كل مرة لكل مستخدم، من هذا التقرير أو من كشف الحساب (CustomerStatementController).
     * الملف ثقيل (PDF بـ 3,000 فاتورة يأخذ نحو 24 ثانية)، فعدة ملفات معاً من رمز واحد تُبطئ الخادم
     * على كل الكاشيرية. القفل في مخزن الـ cache الافتراضي (جدول cache_locks)، ويُفك بعد الملف ولو رُفض أو تعطّل.
     */
    public static function oneExportAtATime(Closure $build): mixed
    {
        $lock = Cache::lock('export:'.auth()->id(), self::EXPORT_LOCK_SECONDS);
        if (! $lock->get()) {
            throw new BusinessException(self::EXPORT_BUSY);
        }

        try {
            return $build();
        } finally {
            $lock->release();
        }
    }

    private function filters(Request $request, array $rules): array
    {
        $validator = Validator::make($request->query(), [
            'date_from' => 'bail|required|date_format:Y-m-d',
            'date_to' => 'bail|required|date_format:Y-m-d',
            'sale_type' => ['nullable', Rule::in(array_keys(SalesReportService::SALE_TYPES))],
            'customer' => ['nullable', Rule::in(array_keys(SalesReportService::CUSTOMERS))],
            // يُقرأ مع «عميل محدد» فقط، فمعرّف بقي من اختيار سابق لا يرفض الطلب.
            'debtor_id' => ['bail', 'exclude_unless:customer,one', 'required', 'uuid', 'exists:debtor_users,id'],
            'status' => ['nullable', Rule::in(array_keys(SalesReportService::STATUSES))],
            'payment_status' => ['nullable', Rule::in(array_keys(SalesReportService::PAYMENT_STATUSES))],
            ...$rules,
        ], [
            'date_from.required' => 'اختر تاريخ البداية',
            'date_from.date_format' => 'تاريخ البداية غير صالح',
            'date_to.required' => 'اختر تاريخ النهاية',
            'date_to.date_format' => 'تاريخ النهاية غير صالح',
            'sale_type.in' => 'نوع البيع غير صالح',
            'customer.in' => 'فلتر العميل غير صالح',
            'debtor_id.required' => 'اختر العميل',
            'debtor_id.uuid' => 'العميل غير موجود',
            'debtor_id.exists' => 'العميل غير موجود',
            'status.in' => 'حالة الفاتورة غير صالحة',
            'payment_status.in' => 'حالة الدفع غير صالحة',
            'page.*' => 'رقم الصفحة غير صالح',
            'per_page.*' => 'عدد الفواتير في الصفحة يجب أن يكون من 1 إلى 100',
            'format.required' => 'اختر نوع الملف',
            'format.*' => 'نوع الملف يجب أن يكون PDF أو Excel',
        ]);

        // لا تُستعمل after_or_equal لأنها تتعطل إذا أُرسل التاريخ الآخر مصفوفة.
        $validator->after(function ($validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $data = $validator->getData();
            $days = (new DateTimeImmutable($data['date_from']))->diff(new DateTimeImmutable($data['date_to']));

            if ($days->invert) {
                $validator->errors()->add('date_to', 'تاريخ النهاية يسبق تاريخ البداية');
            } elseif ($days->days + 1 > self::MAX_DAYS) {
                $validator->errors()->add('date_to', 'الفترة أطول من سنة. اختر فترة أقصر.');
            }
        });

        if ($validator->fails()) {
            throw new BusinessException('حصل خطأ في المدخلات', $validator->errors()->toArray());
        }

        return array_filter($validator->validated(), fn ($value) => $value !== null) + SalesReportService::DEFAULTS;
    }
}
