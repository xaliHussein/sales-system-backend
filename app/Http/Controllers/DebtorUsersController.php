<?php

namespace App\Http\Controllers;

use App\Models\Sales;
use App\Traits\Filter;
use App\Traits\Search;
use App\Traits\OrderBy;
use App\Traits\Pagination;
use App\Models\DebtorUsers;
use App\Models\PaymentDate;
use App\Models\PaymentRequest;
use App\Traits\SendResponse;
use App\Services\CustomerService;
use App\Services\CustomerStatementService;
use App\Services\SaleReturnService;
use App\Exceptions\BusinessException;
use Illuminate\Http\Request;
use App\Models\CustomerPaymentHistories;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

class DebtorUsersController extends Controller
{
    use SendResponse;
    use Pagination;
    use Search;
    use Filter;
    use OrderBy;

    private const PAGING_RULES = [
        'skip' => 'nullable|integer|min:0',
        'limit' => 'nullable|integer|between:1,1000',
    ];

    private const PAGING_MESSAGES = [
        'skip.integer' => 'رقم الصفحة غير صالح',
        'skip.min' => 'رقم الصفحة غير صالح',
        'limit.integer' => 'عدد العناصر غير صالح',
        'limit.between' => 'عدد العناصر يجب أن يكون بين 1 و 1000',
    ];

    private const ID_MESSAGES = [
        'payment_date_id.required' => 'يرجى ادخال معرف تاريخ الدفعة',
        'payment_date_id.uuid' => 'معرف تاريخ الدفعة غير صالح',
        'payment_date_id.exists' => 'تاريخ الدفعة غير موجود',

        'debtor_user_id.required' => 'يرجى ادخال معرف المدين',
        'debtor_user_id.uuid' => 'معرف المدين غير صالح',
        'debtor_user_id.exists' => 'المدين غير موجود',

        'sale_id.required' => 'يرجى ادخال معرف الفاتورة',
        'sale_id.uuid' => 'معرف الفاتورة غير صالح',
        'sale_id.exists' => 'الفاتورة غير موجود',
    ];

    // decimal لا numeric: رقم فائض مثل 1e400 يصل INF فيقبله numeric وتنهار عليه min بخطأ 500.
    // والحد الأعلى يُفحص هنا قبل أي كتابة: المبلغ يُحفظ في payment_requests (decimal(10,2)) قبل مقارنته بالمتبقي،
    // فمبلغ أكبر من العمود يوقف الحفظ بخطأ 500 بدل رسالة.
    private const AMOUNT_RULE = 'bail|required|decimal:0,20|min:0.01|max:'.CustomerService::MAX_AMOUNT;

    private const AMOUNT_MESSAGES = [
        'amount_paid.required' => 'يرجى ادخال مبلغ الدفع',
        'amount_paid.decimal' => 'مبلغ الدفع يجب ان يكون رقم',
        'amount_paid.min' => 'مبلغ الدفع يجب أن يكون أكبر من صفر',
        'amount_paid.max' => 'مبلغ الدفع أكبر من الحد المسموح',
    ];

    // معرف تختاره الواجهة لكل دفعة، وتعيد به الطلب إن ضاع الرد. اختياري كي تبقى الشاشة القديمة تعمل.
    private const REQUEST_ID_RULE = 'bail|nullable|uuid';

    private const REQUEST_ID_MESSAGES = [
        'request_id.uuid' => 'معرف الدفعة غير صالح',
    ];

    private const PAID = 'تم تسجيل الدفعة بنجاح';

    private const PAID_BEFORE = 'هذه الدفعة مسجّلة من قبل، ولم تُسجَّل مرة ثانية.';

    private const OTHER_PAYMENT = 'معرف الدفعة مستعمل لدفعة أخرى. أعد فتح النافذة ثم أعد المحاولة.';

    public function __construct(
        private readonly CustomerService $customers,
        private readonly SaleReturnService $returns,
    ) {}

    public function getDebtorUsers(Request $request)
    {
        $validator = Validator::make($request->query(), [
            'query' => 'nullable|string|max:100',
            'scope' => 'nullable|in:debtors',
        ] + self::PAGING_RULES, [
            'query.string' => 'نص البحث غير صالح',
            'query.max' => 'نص البحث طويل جداً',
            'scope.in' => 'نطاق القائمة غير صالح',
        ] + self::PAGING_MESSAGES);

        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }

        $debtorUsers = $this->customers->search(DebtorUsers::query(), $request->query('query'));

        // «مبيعات الآجل» لا تعرض من اشترى نقداً أو توصيلاً فقط.
        if ($request->query('scope') === 'debtors') {
            $debtorUsers->where(function ($q) {
                $q->where('remaining_amount', '>', 0)
                  ->orWhereDoesntHave('sales')
                  ->orWhereHas('sales', fn ($sales) => $sales->where('sale_type', Sales::CREDIT));
            });
        }

        $res = $this->paging(
            $debtorUsers->orderByDesc('created_at')->orderByDesc('id'),
            $request->query('skip') ?? 0,
            $request->query('limit') ?? 1000
        );
        return $this->send_response(200, 'تم احضار جميع المستخدمين بنجاح', [], $res["model"], null, $res["count"]);

    }


    public function getSalesToDebtor(Request $request)
    {
        $validator = Validator::make($request->query(), [
            'id' => 'required|uuid',
            'query' => 'nullable|string',
        ] + self::PAGING_RULES, [
            'id.required' => 'يرجى ادخال معرف المستخدم',
            'id.uuid' => 'معرف المستخدم غير صالح',
            'query.string' => 'نص البحث غير صالح',
        ] + self::PAGING_MESSAGES);

        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }

        // فواتيره الآجلة فقط: فواتير النقد والتوصيل مرتبطة به أيضاً وليست ديناً.
        $debtorSales = Sales::where("debtor_user_id", $request->query('id'))
            ->where('sale_type', Sales::CREDIT)
            ->with(['paymentDates'])->withCount('sale_items');

        if ($request->query('query') !== null) {
            $debtorSales->where('invoice_number', '=', $request->query('query'));
        }

        if (!empty($request->query('payment_status'))) {
            $status = $request->query('payment_status');

            $debtorSales->whereHas('paymentDates', function ($q) use ($status) {
                // unpaid
                if ($status === 'unpaid') {
                    $q->where(function ($s) {
                        $s->where('amount_paid', 0)
                          ->orWhereNull('amount_paid');
                    });
                }

                // paid
                elseif ($status === 'paid') {
                    $q->where('remaining_amount', 0)->where('amount_paid', '!=', 0);
                }

                // partially_paid
                elseif ($status === 'partially_paid') {
                    $q->where('amount_paid', '>', 0)
                      ->where('remaining_amount', '>', 0);
                }
            });
        }


        $res = $this->paging(
            $debtorSales->orderBy("created_at", "DESC")->orderBy("id"),
            $request->query('skip') ?? 0,
            $request->query('limit') ?? 10
        );

        // 👇 هنا نستدعي الـ attribute يدويًا ونضيفه للنتائج
        $res["model"]->transform(function ($sale) {
            $sale->payment_status = $sale->payment_status;
            $sale->items_count = $sale->sale_items_count;
            unset($sale->sale_items_count, $sale->sale_items);
            return $sale;
        });

        return $this->send_response(200, 'تم احضار جميع المبيعات الاجل بنجاح', [], $res["model"], null, $res["count"]);

    }

    public function getSalesToDebtorWithPaymentsItems(Request $request, CustomerStatementService $statements)
    {
        // اجلب الفاتورة حسب ID مع العلاقات
        $sale = Sales::with(['paymentDates.customer_payment_histories', 'sale_items'])
            ->where('id', $this->idFrom($request))
            ->first();

        // إذا لم يتم العثور على الفاتورة
        if (!$sale) {
            return $this->send_response(404, 'الفاتورة غير موجودة', [], []);
        }

        // استدعاء الـ accessor الخاص بـ payment_status إن وجد
        $sale->payment_status = $sale->payment_status;

        // تطلبه نافذة الفاتورة المفتوحة من كشف الحساب.
        if ($request->boolean('returns')) {
            $sale->returned_amount = $statements->returnedAmount($sale->id);
        }

        return $this->send_response(200, 'تم احضار جميع المبيعات الاجل مع العناصر و الدفعات بنجاح', [], $sale);

    }

    public function getStatisticsDebtorUser(Request $request)
    {

        $debtorUser = DebtorUsers::where('id', $this->idFrom($request))->first();

        if (!$debtorUser) {
            return $this->send_response(404, 'العميل غير موجود', [], []);
        }

        // إجمالي عدد مبيعات الآجل لهذا المستخدم
        $count_sales = Sales::where('debtor_user_id', $debtorUser->id)->where('sale_type', Sales::CREDIT)->count();

        // جلب جميع السجلات الخاصة بالمدفوعات لهذا المستخدم
        $payments = PaymentDate::where('debtor_user_id', $debtorUser->id)->get();

        // الإحصائيات
        $unpaid = $payments->where('amount_paid', 0)->count();
        $paid = $payments->where('remaining_amount', 0)->where('amount_paid', '!=', 0)->count();

        // المدفوعة جزئياً: ليست صفر وليست كاملة
        $partially_paid = $payments
            ->filter(function ($p) {
                return $p->amount_paid > 0 && $p->remaining_amount > 0;
            })
            ->count();

        $data = [
            'debtorUser' => $debtorUser,
            'total_sales' => $count_sales,
            'unpaid' => $unpaid,
            'paid' => $paid,
            'partially_paid' => $partially_paid,
        ];
        return $this->send_response(200, 'تم احضار بيانات الزبون بنجاح', [], $data);
    }


    public function addDebtorUsers(Request $request)
    {
        $requestData = $this->customers->clean($request->json()->all());
        $validator = Validator::make($requestData, CustomerService::RULES, CustomerService::MESSAGES);

        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }

        $debtorUser = DB::transaction(fn () => $this->customers->create($requestData), attempts: 3);

        return $this->send_response(200, 'تم إضافة المستخدم بنجاح', [], DebtorUsers::find($debtorUser->id));
    }

    public function editDebtorUsers(Request $request)
    {
        $requestData = $this->customers->leaveSamePhone($this->customers->clean($request->json()->all()));
        $validator = Validator::make($requestData, [
            'id' => 'bail|required|uuid|exists:debtor_users,id',
        ] + CustomerService::RULES, [
            'id.required' => 'يرجى ادخال معرف المستخدم',
            'id.uuid' => 'معرف المستخدم غير صالح',
            'id.exists' => 'المستخدم غير موجود',
        ] + CustomerService::MESSAGES);

        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }

        DB::transaction(fn () => $this->customers->update($this->lockCustomer($requestData['id']), $requestData), attempts: 3);

        return $this->send_response(200, 'تم تعديل معلومات الزبون بنجاح', [], DebtorUsers::find($requestData['id']));
    }

    public function addNewPayment(Request $request)
    {
        $requestData = $request->json()->all();
        $validator = Validator::make($requestData, [
            'payment_date_id' => 'bail|required|uuid|exists:payment_dates,id',
            'debtor_user_id' => 'bail|required|uuid|exists:debtor_users,id',
            'amount_paid' => self::AMOUNT_RULE,
            'request_id' => self::REQUEST_ID_RULE,
        ], self::ID_MESSAGES + self::AMOUNT_MESSAGES + self::REQUEST_ID_MESSAGES);

        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }

        $intent = $this->paymentIntent($requestData, PaymentRequest::INVOICE, $requestData['debtor_user_id'], $requestData['payment_date_id']);

        [$saleId, $paidBefore] = $this->payOnce($intent, function (DebtorUsers $customer, bool $paidBefore) use ($requestData, $intent) {
            $payment = $this->lockPayment($requestData['payment_date_id'], $customer->id);
            if ($paidBefore) {
                return $payment->sale_id;
            }

            $ownInvoice = Sales::whereKey($payment->sale_id)
                ->where('debtor_user_id', $customer->id)
                ->where('sale_type', Sales::CREDIT)
                ->exists();
            if (!$ownInvoice) {
                throw new BusinessException('هذه الدفعة لا تعود إلى فاتورة آجلة لهذا العميل');
            }

            if ($intent['amount'] > $payment->remaining_amount) {
                throw new BusinessException('مبلغ الدفع أكبر من المبلغ المتبقي');
            }

            $this->pay($payment, $intent['amount']);
            $this->customers->refreshDebt($customer);

            return $payment->sale_id;
        });

        $sale = Sales::with(['paymentDates.customer_payment_histories', 'sale_items','debtorUser'])->find($saleId);

        // استدعاء الـ accessor الخاص بـ payment_status إن وجد
        $sale->payment_status = $sale->payment_status;

        return $this->send_response(200, $paidBefore ? self::PAID_BEFORE : self::PAID, [], $sale);
    }

    public function retrieveItemDebtor(Request $request)
    {
        $requestData = $request->json()->all();
        $validator = Validator::make($requestData, [
            'sale_item_id' => 'bail|required|uuid|exists:sale_items,id',
            'payment_date_id' => 'bail|required|uuid|exists:payment_dates,id',
            'debtor_user_id' => 'bail|required|uuid|exists:debtor_users,id',
            'sale_id' => 'bail|required|uuid|exists:sales,id',
            'quantity' => 'bail|required|integer|min:1',
        ], [
            'sale_item_id.required' => 'معرف العنصر مطلوب',
            'sale_item_id.uuid' => 'العنصر غير موجود',
            'sale_item_id.exists' => 'العنصر غير موجود',
            'quantity.required' => 'الكمية مطلوبة',
            'quantity.integer' => 'الكمية يجب أن تكون عدداً صحيحاً',
            'quantity.min' => 'الكمية يجب أن تكون أكبر من أو تساوي 1',
        ] + self::ID_MESSAGES);

        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }

        $customer = DB::transaction(function () use ($requestData) {
            $sale = $this->lockCreditSale($requestData['sale_id'], $requestData['debtor_user_id']);
            $return = $this->returns->returnItem($sale, $requestData['sale_item_id'], (int) $requestData['quantity']);

            $customer = $this->lockCustomer($sale->debtor_user_id);
            $payment = $this->lockPayment($requestData['payment_date_id'], $customer->id, $sale->id);

            // يُعاد نقداً ما زاد به المدفوع عن صافي الفاتورة بعد الإرجاع، ولا يتجاوز قيمة ما رجع.
            $net = (float) $sale->total;
            $paid = (float) $payment->amount_paid;
            $refund = $net == 0 ? $paid : min(max(0, round($paid - $net, 2)), (float) $return->amount);
            $paid = round($paid - $refund, 2);

            $payment->update(['amount_paid' => $paid, 'remaining_amount' => max(0, round($net - $paid, 2))]);
            $return->update(['refund_amount' => $refund]);
            $this->customers->refreshDebt($customer);

            return $customer;
        }, attempts: 3);

        $sale = Sales::with(['paymentDates.customer_payment_histories', 'sale_items'])->find($requestData['sale_id']);

        // استدعاء الـ accessor الخاص بـ payment_status إن وجد
        $sale->payment_status = $sale->payment_status;

        return $this->send_response(200, 'تم استرجاع العناصر بنجاح', [], [
            'sale' => $sale,
            'debtor_user_remaining' => (float) $customer->remaining_amount,
        ]);

    }


    public function getInvoiceToPrint(Request $request)
    {
        $request = $request->json()->all();
        $validator = Validator::make($request, [
            'id' => 'required|uuid|exists:debtor_users,id',
        ], [
           'id.required' => 'يرجى ادخال معرف المستخدم',
            'id.uuid' => 'معرف المستخدم غير صالح',
            'id.exists' => 'المستخدم غير موجود',
        ]);
        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }


        $debtorUsersQuery = DebtorUsers::where('id', $request['id'])
        ->with(['sales' => function ($q) {
            // 🔹 جلب فقط المبيعات unpaid أو partially_paid
            $q->whereHas('paymentDates', function ($query) {
                $query->where(function ($s) {
                    $s->where('amount_paid', 0)
                      ->orWhereNull('amount_paid');
                })
                ->orWhere(function ($s) {
                    $s->where('amount_paid', '>', 0)
                      ->where('remaining_amount', '>', 0);
                });
            });

            // 🔹 استبعاد المبيعات المسترجعة بالكامل (retrieve = 1)
            $q->where('retrieve', '!=', 1);


            // 🔹 نحسب عدد الأصناف داخل sale_items
            $q->withCount('sale_items as sale_items_count');

            // 🔹 نحسب مجموع الكمية - المرتجع
            $q->withSum('sale_items as total_quantity', DB::raw('quantity - returned_quantity'));

            // 🔹 نضيف علاقة الدفع فقط (بدون sale_items)
            $q->with('paymentDates');
        }]);

        $debtorUser = $debtorUsersQuery->first();

        return $this->send_response(200, 'تم جلب بيانات الفواتير بنجاح', [], $debtorUser);
    }



    public function addGeneralPayment(Request $request)
    {
        $requestData = $request->json()->all();
        $validator = Validator::make($requestData, [
            'id' => 'bail|required|uuid|exists:debtor_users,id',
            'amount_paid' => self::AMOUNT_RULE,
            'request_id' => self::REQUEST_ID_RULE,
        ], [
            'id.required' => 'يرجى ادخال معرف المدين',
            'id.uuid' => 'معرف المدين غير صالح',
            'id.exists' => 'المدين غير موجود',
        ] + self::AMOUNT_MESSAGES + self::REQUEST_ID_MESSAGES);

        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }

        $intent = $this->paymentIntent($requestData, PaymentRequest::GENERAL, $requestData['id'], null);

        [, $paidBefore] = $this->payOnce($intent, function (DebtorUsers $customer, bool $paidBefore) use ($intent) {
            if ($paidBefore) {
                return;
            }

            // تُسدَّد فواتيره المفتوحة من الأقدم إلى الأحدث
            $payments = PaymentDate::where('debtor_user_id', $customer->id)
                ->where('remaining_amount', '>', 0)
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $left = $intent['amount'];
            if ($left > round((float) $payments->sum('remaining_amount'), 2)) {
                throw new BusinessException('مبلغ الدفع أكبر من المبلغ المتبقي');
            }

            foreach ($payments as $payment) {
                if ($left <= 0) {
                    break;
                }
                $amount = min($left, (float) $payment->remaining_amount);
                $this->pay($payment, $amount);
                $left = round($left - $amount, 2);
            }

            $this->customers->refreshDebt($customer);
        });

        return $this->send_response(200, $paidBefore ? self::PAID_BEFORE : self::PAID, [], []);
    }


    public function changeDebitType(Request $request)
    {
        $requestData = $request->json()->all();
        $validator = Validator::make($requestData, [
            'payment_date_id' => 'bail|required|uuid|exists:payment_dates,id',
            'debtor_user_id' => 'bail|required|uuid|exists:debtor_users,id',
            'sale_id' => 'bail|required|uuid|exists:sales,id',
        ], self::ID_MESSAGES);

        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }

        DB::transaction(function () use ($requestData) {
            $sale = $this->lockCreditSale($requestData['sale_id'], $requestData['debtor_user_id']);
            $customer = $this->lockCustomer($sale->debtor_user_id);
            $payment = $this->lockPayment($requestData['payment_date_id'], $customer->id, $sale->id);

            // حذف جميع سجلات الدفع الخاصة بهذه الفاتورة
            CustomerPaymentHistories::where('payment_date_id', $payment->id)->delete();
            $payment->delete();

            // تبقى الفاتورة باسم العميل كي تظهر في كشف حسابه. الفواتير القديمة بلا نسخة من بياناته.
            $sale->update(['sale_type' => Sales::CASH] + ($sale->name === null
                ? ['name' => $customer->name, 'phone' => $customer->phone, 'city' => $customer->city]
                : []));
            // صارت مدفوعة نقداً بالكامل، فما رجع منها أُعيد ثمنه كاملاً.
            $sale->saleReturns()->update(['refund_amount' => DB::raw('amount')]);

            $this->customers->refreshDebt($customer);
        }, attempts: 3);

        return $this->send_response(200, "تم تحويل الفاتورة من آجل إلى نقدي بنجاح.", [], []);

    }

    /** معرّف من رابط الطلب، أو null إن لم يكن نصاً. */
    private function idFrom(Request $request): ?string
    {
        $id = $request->query('id');

        return is_string($id) ? $id : null;
    }

    /**
     * فاتورة آجلة باسم هذا العميل، مقفلة حتى نهاية المعاملة.
     * لا تُقيَّد بمن باعها: شاشة الديون مشتركة، ويُرجع فيها أي كاشير أو يحوّل كما يقبض.
     */
    private function lockCreditSale(string $id, string $customerId): Sales
    {
        $sale = Sales::whereKey($id)->lockForUpdate()->first();

        if (!$sale) {
            throw new BusinessException('الفاتورة غير موجودة');
        }
        if ((int) $sale->sale_type !== Sales::CREDIT) {
            throw new BusinessException('هذه الفاتورة ليست آجلة');
        }
        if ($sale->debtor_user_id !== $customerId) {
            throw new BusinessException('هذه الفاتورة ليست لهذا العميل');
        }

        return $sale;
    }

    /** صف العميل المقفل يحرس كل صفوف دفعاته: لا يعدّلها أحد قبل أن يقفله. */
    private function lockCustomer(string $id): DebtorUsers
    {
        return DebtorUsers::lockForUpdate()->find($id) ?? throw new BusinessException('العميل غير موجود');
    }

    private function lockPayment(string $id, string $customerId, ?string $saleId = null): PaymentDate
    {
        $payment = PaymentDate::whereKey($id)
            ->where('debtor_user_id', $customerId)
            ->when($saleId, fn ($q) => $q->where('sale_id', $saleId))
            ->lockForUpdate()
            ->first();

        return $payment ?? throw new BusinessException($saleId
            ? 'سجل الدفعات لا يعود لهذه الفاتورة'
            : 'هذه الدفعة لا تعود إلى فاتورة آجلة لهذا العميل');
    }

    /** ما يميّز الدفعة: يُحفظ مع request_id، وتُقارن به كل إعادة للطلب. */
    private function paymentIntent(array $data, string $kind, string $customerId, ?string $paymentDateId): array
    {
        return [
            'id' => isset($data['request_id']) ? strtolower($data['request_id']) : null,
            'kind' => $kind,
            'debtor_user_id' => $customerId,
            'payment_date_id' => $paymentDateId,
            'amount' => round((float) $data['amount_paid'], 2),
        ];
    }

    /**
     * يسجّل الدفعة مرة واحدة لكل request_id. إن انقطع الاتصال بعد حفظها وقبل وصول الرد، أعادت الواجهة الطلب
     * بالمعرف نفسه، فيُعاد الجواب دون كتابة شيء. $pay تأخذ العميل المقفل، وهل الدفعة محفوظة من قبل.
     *
     * @return array{0: mixed, 1: bool} ما أعادته $pay، وهل كانت الدفعة محفوظة من قبل
     */
    private function payOnce(array $intent, Closure $pay): array
    {
        $run = fn () => DB::transaction(function () use ($intent, $pay) {
            // يُفحص المعرف بعد قفل العميل: الطلب المكرر الذي يصل مع الأول ينتظر هنا حتى تُحفظ دفعته، ثم يجدها.
            // ويُفحص قبل المبلغ: الدفعة الأولى أنقصت المتبقي، فالإعادة قد تبدو «أكبر من المتبقي» وهي ليست دفعة جديدة.
            $customer = $this->lockCustomer($intent['debtor_user_id']);
            $paidBefore = $this->paidBefore($intent);

            if (!$paidBefore && $intent['id'] !== null) {
                // في المعاملة نفسها: الدفعة المرفوضة لا تترك معرفها محفوظاً.
                PaymentRequest::create([
                    'id' => $intent['id'],
                    'user_id' => auth()->id(),
                    'debtor_user_id' => $customer->id,
                    'payment_date_id' => $intent['payment_date_id'],
                    'kind' => $intent['kind'],
                    'amount' => $intent['amount'],
                ]);
            }

            return [$pay($customer, $paidBefore), $paidBefore];
        }, attempts: 3);

        try {
            return $run();
        } catch (UniqueConstraintViolationException $clash) {
            // المفتاح الأساسي حارس أخير إن حُفظ المعرف بين الفحص والكتابة: المحاولة الثانية تجده فتعامله إعادة.
            if ($intent['id'] === null || !PaymentRequest::whereKey($intent['id'])->exists()) {
                throw $clash;
            }

            return $run();
        }
    }

    /** هل سُجّلت هذه الدفعة من قبل بالمعرف نفسه؟ المعرف نفسه على دفعة أخرى يُرفض ولا يُكتب شيء. */
    private function paidBefore(array $intent): bool
    {
        $saved = $intent['id'] === null ? null : PaymentRequest::find($intent['id']);
        if ($saved === null) {
            return false;
        }

        $same = $saved->kind === $intent['kind']
            && strcasecmp($saved->debtor_user_id, $intent['debtor_user_id']) === 0
            && strcasecmp((string) $saved->payment_date_id, (string) $intent['payment_date_id']) === 0
            && (int) round((float) $saved->amount * 100) === (int) round($intent['amount'] * 100);

        if (!$same) {
            throw new BusinessException(self::OTHER_PAYMENT, ['request_id' => [self::OTHER_PAYMENT]]);
        }

        return true;
    }

    private function pay(PaymentDate $payment, float $amount): void
    {
        $payment->update([
            'amount_paid' => round($payment->amount_paid + $amount, 2),
            'remaining_amount' => round($payment->remaining_amount - $amount, 2),
        ]);
        // 🧾 حفظ سجل الدفع في customer_payment_histories
        CustomerPaymentHistories::create([
            'debtor_user_id' => $payment->debtor_user_id,
            'payment_date_id' => $payment->id,
            'amount_paid' => $amount,
        ]);
    }
}
