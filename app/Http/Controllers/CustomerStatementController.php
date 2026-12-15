<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessException;
use App\Services\CustomerStatementPdf;
use App\Services\CustomerStatementService;
use App\Traits\SendResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CustomerStatementController extends Controller
{
    use SendResponse;

    private const MAX_PRINTED_ROWS = 3000;

    public function getCustomerStatement(Request $request, CustomerStatementService $service)
    {
        $filters = $this->filters($request, [
            'sort' => 'nullable|in:newest,oldest',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $statement = $this->statement($service, $filters);
        $page = $service->page($statement, $filters['sort'], (int) $filters['page'], (int) $filters['per_page']);

        return $this->send_response(200, 'تم احضار كشف الحساب بنجاح', [], $page);
    }

    /** الملف نفسه للطباعة والتنزيل وواتساب: كل الحركات بعد الفلاتر من الأقدم إلى الأحدث. */
    public function exportCustomerStatement(Request $request, CustomerStatementService $service, CustomerStatementPdf $pdf)
    {
        $filters = $this->filters($request);

        // ملف واحد في كل مرة لكل مستخدم، والقفل نفسه لملفي تقرير المبيعات
        return SalesReportController::oneExportAtATime(function () use ($service, $pdf, $filters) {
            $statement = $this->statement($service, $filters);

            if (count($statement['rows']) > self::MAX_PRINTED_ROWS) {
                throw new BusinessException('عدد الحركات أكبر من 3,000 حركة في ملف واحد. حدّد فترة أقصر ثم أعد المحاولة.');
            }

            return response($pdf->render($statement, $filters), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => $pdf->disposition($statement, $filters),
                'Cache-Control' => 'private, no-store',
            ]);
        });
    }

    private function filters(Request $request, array $rules = []): array
    {
        $validator = Validator::make($request->query(), [
            'id' => 'required|uuid',
            'tab' => ['nullable', Rule::in(array_keys(CustomerStatementService::TABS))],
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d',
            'payment_status' => ['nullable', Rule::in(array_keys(CustomerStatementService::PAYMENT_STATUSES))],
            ...$rules,
        ], [
            'id.required' => 'يرجى تحديد العميل',
            'id.uuid' => 'معرف العميل غير صالح',
            'tab.in' => 'نوع الحركات غير صالح',
            'date_from.date_format' => 'تاريخ البداية غير صالح',
            'date_to.date_format' => 'تاريخ النهاية غير صالح',
            'payment_status.in' => 'حالة الدفع غير صالحة',
            'sort.in' => 'ترتيب الحركات غير صالح',
            'page.*' => 'رقم الصفحة غير صالح',
            'per_page.*' => 'عدد الحركات في الصفحة يجب أن يكون من 1 إلى 100',
        ]);

        // لا تُستعمل after_or_equal لأنها تتعطل إذا أُرسل التاريخ الآخر مصفوفة.
        $validator->after(function ($validator) {
            $data = $validator->getData();
            if ($validator->errors()->isEmpty() && isset($data['date_from'], $data['date_to']) && $data['date_to'] < $data['date_from']) {
                $validator->errors()->add('date_to', 'تاريخ النهاية يسبق تاريخ البداية');
            }
        });

        if ($validator->fails()) {
            throw new BusinessException('حصل خطأ في المدخلات', $validator->errors()->toArray());
        }

        return array_filter($validator->validated(), fn ($value) => $value !== null) + [
            'tab' => 'all',
            'date_from' => null,
            'date_to' => null,
            'payment_status' => null,
            'sort' => 'newest',
            'page' => 1,
            'per_page' => 15,
        ];
    }

    private function statement(CustomerStatementService $service, array $filters): array
    {
        return $service->statement($filters['id'], $filters)
            ?? throw new BusinessException('العميل غير موجود', [], 404);
    }
}
