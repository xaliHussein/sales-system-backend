<?php

namespace App\Http\Controllers;

use App\Models\DebtorUsers;
use App\Models\Sales;
use App\Services\CustomerService;
use App\Support\ArabicText;
use App\Traits\Pagination;
use App\Traits\SendResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

class CustomersController extends Controller
{
    use Pagination;
    use SendResponse;

    private const MESSAGES = [
        'query.string' => 'نص البحث غير صالح',
        'query.max' => 'نص البحث طويل جداً',
        'skip.integer' => 'رقم الصفحة غير صالح',
        'skip.min' => 'رقم الصفحة غير صالح',
        'limit.integer' => 'عدد العملاء المطلوب غير صالح',
        'limit.between' => 'عدد العملاء المطلوب يجب أن يكون بين :min و :max',
        'balance.in' => 'فلتر الرصيد غير صالح',
        'sort.in' => 'ترتيب القائمة غير صالح',
    ];

    public function __construct(private readonly CustomerService $customers) {}

    /** شاشة «العملاء»: القائمة حسب البحث والفلتر، ومعها مجاميع المحل كله. */
    public function getCustomers(Request $request)
    {
        $validator = Validator::make($request->query(), [
            'skip' => 'nullable|integer|min:0',
            'limit' => 'nullable|integer|between:1,100',
            'query' => 'nullable|string|max:100',
            'balance' => 'nullable|in:debt,clear',
            'sort' => 'nullable|in:latest,name,debt',
        ], self::MESSAGES);

        if ($validator->fails()) {
            return $this->send_response(400, 'حصل خطأ في المدخلات', $validator->errors(), []);
        }

        $customers = $this->customers->search(DebtorUsers::query(), $request->query('query'))
            ->withCount('sales')
            ->withMax('sales as last_sale_at', 'created_at')
            ->withSum(['sales as sales_net' => fn ($sales) => $sales
                ->where('retrieve', '!=', 1)
                // ما زال قيد التوصيل لم يُبَع بعد
                ->where(fn ($sale) => $sale
                    ->where('sale_type', '!=', Sales::DELIVERY)
                    ->orWhere('sale_type_delivery', Sales::DELIVERED)),
            ], 'total');

        if ($request->query('balance') !== null) {
            $customers->where('remaining_amount', $request->query('balance') === 'debt' ? '>' : '<=', 0);
        }

        match ($request->query('sort')) {
            'name' => $this->byName($customers),
            'debt' => $this->byName($customers->orderByDesc('remaining_amount')),
            default => $this->latestFirst($customers),
        };

        $page = $this->paging(
            $customers->orderBy('id'),
            $request->query('skip') ?? 0,
            $request->query('limit') ?? 15
        );

        $totals = DebtorUsers::toBase()->selectRaw(
            'count(*) as customers, sum(case when remaining_amount > 0 then 1 else 0 end) as with_debt, sum(remaining_amount) as debt_total'
        )->first();

        return $this->send_response(200, 'تم احضار العملاء بنجاح', [], [
            'customers' => $page['model']->map(fn (DebtorUsers $customer) => $this->row($customer) + [
                'sales_count' => (int) $customer->sales_count,
                'sales_net' => (float) $customer->sales_net,
                'last_sale_at' => $customer->last_sale_at ? Carbon::parse($customer->last_sale_at)->toJSON() : null,
                'created_at' => $customer->created_at?->toJSON(),
            ]),
            'totals' => [
                'customers' => (int) $totals->customers,
                'with_debt' => (int) $totals->with_debt,
                'debt_total' => (float) $totals->debt_total,
            ],
        ], null, $page['count']);
    }

    /** اقتراحات نافذة «عميل الفاتورة» أثناء الكتابة. */
    public function searchCustomers(Request $request)
    {
        $validator = Validator::make($request->query(), [
            'query' => 'nullable|string|max:100',
            'limit' => 'nullable|integer|between:1,50',
        ], self::MESSAGES);

        if ($validator->fails()) {
            return $this->send_response(400, 'حصل خطأ في المدخلات', $validator->errors(), []);
        }

        $text = (string) $request->query('query');
        $name = ArabicText::fold($text);
        $customers = $this->customers->search(DebtorUsers::query(), $text);

        if ($text === '') {
            $this->latestFirst($customers->withMax('sales as last_sale_at', 'created_at'));
        } else {
            // من يبدأ اسمه بالمكتوب أولاً، وإلا ضاع «علي حسن» خلف كل من في اسمه «علي».
            $startsWith = substr(ArabicText::likeContains($name), 1);
            $this->byName($customers->orderByRaw(
                ArabicText::foldSql('debtor_users.name')." LIKE ? ESCAPE '!' DESC",
                [$startsWith]
            ));
        }

        $customers = $customers->orderBy('id')->limit((int) ($request->query('limit') ?? 20))->get();

        return $this->send_response(
            200,
            'تم احضار العملاء بنجاح',
            [],
            $customers->map(fn (DebtorUsers $customer) => $this->row($customer) + [
                // الاسم نفسه ولو كُتب «احمد» بدل «أحمد»: لا يُضاف مرة أخرى بلا رقم هاتف
                'same_name' => ArabicText::fold($customer->name) === $name,
            ])->all()
        );
    }

    /** الأحدث تعاملاً أولاً: تاريخ آخر فاتورة، أو تاريخ الإضافة لمن لم يشترِ بعد فيظهر فور إضافته. */
    private function latestFirst(Builder $customers): Builder
    {
        return $customers->orderByRaw('COALESCE(last_sale_at, debtor_users.created_at) DESC');
    }

    /** ترتيب أبجدي لا يفرّق بين «احمد» و«أحمد». */
    private function byName(Builder $customers): Builder
    {
        return $customers->orderByRaw(ArabicText::foldSql('debtor_users.name'))->orderBy('name');
    }

    private function row(DebtorUsers $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'city' => $customer->city,
            'remaining_amount' => (float) $customer->remaining_amount,
        ];
    }
}
