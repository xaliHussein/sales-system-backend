<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use App\Models\Items;
use App\Models\Sales;
use App\Models\Dozens;
use App\Traits\Filter;
use App\Traits\Search;
use App\Models\Product;
use App\Traits\OrderBy;
use App\Models\Sale_items;
use App\Traits\Pagination;
use App\Models\DebtorUsers;
use App\Models\PaymentDate;
use App\Traits\UploadImage;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use App\Traits\SendResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Services\CustomerService;
use App\Services\SaleReturnService;
use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use App\Models\CustomerPaymentHistories;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\UniqueConstraintViolationException;

class SalesController extends Controller
{
    use SendResponse;
    use UploadImage;
    use Pagination;
    use Search;
    use Filter;
    use OrderBy;

    // decimal لا numeric في المبالغ: رقم فائض مثل 1e400 يصل INF فيقبله numeric وتنهار عليه min بخطأ 500.
    private const FIRST_PAYMENT_RULE = 'bail|nullable|decimal:0,20|min:0';

    private const FIRST_PAYMENT_MESSAGES = [
        'payment_amount.decimal' => 'الدفعة الأولى يجب أن تكون رقماً',
        'payment_amount.min' => 'الدفعة الأولى لا يمكن أن تكون سالبة',
    ];

    public function __construct(
        private readonly CustomerService $customers,
        private readonly SaleReturnService $returns,
    ) {}

    public function random_code()
    {
        $code = substr(str_shuffle("0123456789ABCDEFGHIJKPQWRZX"), 0, 10);
        $get = Sales::where('invoice_number', $code)->first();
        if ($get) {
            return $this->random_code();
        } else {
            return $code;
        }
    }

    public function getSales()
    {
        $sales = Sales::where("user_id", auth()->user()->id)->with(['sale_items'])->where('sale_type', '=', 0);
        if (isset($_GET["query"])) {
            $sales->where('invoice_number', '=', $_GET["query"]);
        }

        if (isset($_GET["filter_date"])) {
            $date = json_decode($_GET["filter_date"]);

            $start = Carbon::parse($date->start_date, 'Asia/Baghdad')->startOfDay();
            $end = Carbon::parse($date->end_date, 'Asia/Baghdad')->endOfDay();

            $sales->whereBetween('created_at', [$start, $end]);
        }

        if (isset($_GET["status"])) {
            $status = $_GET["status"];

            if ($status === 'full_return') {
                $sales->where('retrieve', 1);
            } elseif ($status === 'partial_return') {
                $sales->where('retrieve', '!=', 1)
                      ->whereHas('sale_items', function ($q) {
                          $q->where('returned_quantity', '>', 0);
                      });
            } elseif ($status === 'completed') {
                $sales->where('retrieve', '!=', 1)
                      ->whereDoesntHave('sale_items', function ($q) {
                          $q->where('returned_quantity', '>', 0);
                      });
            }

        }

        if (!isset($_GET['skip'])) {
            $_GET['skip'] = 0;
        }
        if (!isset($_GET['limit'])) {
            $_GET['limit'] = 10;
        }

        $res = $this->paging($sales->orderBy("created_at", "DESC"), $_GET['skip'], $_GET['limit']);
        return $this->send_response(200, 'تم احضار جميع المبيعات', [], $res["model"], null, $res["count"]);
    }


    public function getSalesDelivery()
    {
        $sales = Sales::where("user_id", auth()->user()->id)->with(['sale_items'])->where('sale_type', 2);
        if (isset($_GET["query"])) {
            $sales->where('invoice_number', '=', $_GET["query"]);
        }

        if (isset($_GET["filter_date"])) {
            $date = json_decode($_GET["filter_date"]);

            $start = Carbon::parse($date->start_date, 'Asia/Baghdad')->startOfDay();
            $end = Carbon::parse($date->end_date, 'Asia/Baghdad')->endOfDay();

            $sales->whereBetween('created_at', [$start, $end]);
        }

        if (isset($_GET["sale_type_delivery"])) {
            if ($_GET["sale_type_delivery"] == "progress") {
                $sales->where('sale_type_delivery', 0);
            } elseif ($_GET["sale_type_delivery"] == "delivered") {
                $sales->where('sale_type_delivery', 1);
            }
        }

        if (isset($_GET["status"])) {
            $status = $_GET["status"];

            if ($status === 'full_return') {
                $sales->where('retrieve', 1);
            } elseif ($status === 'partial_return') {
                $sales->where('retrieve', '!=', 1)
                      ->whereHas('sale_items', function ($q) {
                          $q->where('returned_quantity', '>', 0);
                      });
            } elseif ($status === 'completed') {
                $sales->where('retrieve', '!=', 1)
                      ->whereDoesntHave('sale_items', function ($q) {
                          $q->where('returned_quantity', '>', 0);
                      });
            }

        }

        if (!isset($_GET['skip'])) {
            $_GET['skip'] = 0;
        }
        if (!isset($_GET['limit'])) {
            $_GET['limit'] = 10;
        }

        $res = $this->paging($sales->orderBy("created_at", "DESC"), $_GET['skip'], $_GET['limit']);
        return $this->send_response(200, 'تم احضار جميع المبيعات', [], $res["model"], null, $res["count"]);
    }

    public function addSales(Request $request)
    {
        $requestData = $this->customers->clean($request->json()->all());
        $saleType = filter_var($requestData['sale_type'] ?? null, FILTER_VALIDATE_INT);

        if ($saved = $this->savedSale($requestData)) {
            return $this->saleAdded($saved);
        }

        $rules = [
            'id' => ['bail', 'nullable', 'uuid', Rule::unique('sales', 'id')->whereNot('user_id', auth()->id())],
            'variants' => 'required|array',
            'variants.*.id' => 'bail|required|uuid|exists:items,id',
            'variants.*.quantity' => 'bail|required|integer|min:1',
            'variants.*.dozen_id' => 'bail|required|uuid|exists:dozens,id',
            'variants.*.final_price' => 'bail|required|decimal:0,20|min:0|max:'.CustomerService::MAX_AMOUNT,
            'sale_type' => 'required|in:0,1,2',
        ] + $this->customers->saleRules($requestData, $saleType);

        if ($saleType === Sales::CREDIT) {
            $rules['payment_amount'] = self::FIRST_PAYMENT_RULE;
        }

        $validator = Validator::make($requestData, $rules, [
            'id.uuid' => 'معرف الفاتورة غير صالح',
            'id.unique' => 'معرف الفاتورة غير صالح',
            'variants.required' => 'معرف المتغيرات مطلوب',
            'variants.array' => 'المتغيرات يجب أن تكون مصفوفة',
            'variants.*.id.required' => 'معرف العنصر مطلوب',
            'variants.*.id.uuid' => 'العنصر غير موجود',
            'variants.*.id.exists' => 'العنصر غير موجود',
            'variants.*.quantity.required' => 'الكمية مطلوبة',
            'variants.*.quantity.integer' => 'الكمية يجب أن تكون عدد صحيح',
            'variants.*.quantity.min' => 'الكمية يجب أن تكون أكبر من أو تساوي 1',
            'variants.*.dozen_id.required' => 'معرف الدزينة مطلوب',
            'variants.*.dozen_id.uuid' => 'الدزينة غير موجودة',
            'variants.*.dozen_id.exists' => 'الدزينة غير موجودة',
            'variants.*.final_price.required' => 'سعر البيع مطلوب',
            'variants.*.final_price.decimal' => 'سعر البيع يجب أن يكون رقماً',
            'variants.*.final_price.min' => 'سعر البيع لا يمكن أن يكون سالباً',
            'variants.*.final_price.max' => 'سعر البيع أكبر من الحد المسموح',
            'sale_type.required' => 'نوع البيع مطلوب',
            'sale_type.in' => 'نوع البيع غير صالح',
        ] + self::FIRST_PAYMENT_MESSAGES + CustomerService::MESSAGES);

        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }

        try {
            $sale = DB::transaction(function () use ($requestData, $saleType) {
                [$lines, $total] = $this->takeFromStock($requestData['variants']);
                [$customer, $snapshot] = $this->customers->forSale($requestData, $saleType);

                $sale = Sales::create($snapshot + [
                    'id' => $requestData['id'] ?? null,
                    'user_id' => auth()->id(),
                    'debtor_user_id' => $customer?->id,
                    'invoice_number' => $this->random_code(),
                    'total' => $total,
                    'sale_type' => $saleType,
                    'sale_type_delivery' => $saleType === Sales::DELIVERY ? Sales::IN_DELIVERY : null,
                ]);
                $sale->sale_items()->createMany($lines);

                if ($saleType === Sales::CREDIT) {
                    $this->openCredit($sale, $customer, $requestData['payment_amount'] ?? 0);
                }

                return $sale;
            }, attempts: 3);
        } catch (BusinessException|UniqueConstraintViolationException $refusal) {
            // الطلب نفسه وصل مرتين معاً: الأول حفظ الفاتورة، والثاني اصطدم بها أو بعميلها أو بما نقص من المخزون.
            $sale = $this->savedSale($requestData) ?? throw $refusal;
        }

        return $this->saleAdded($sale);
    }

    /**
     * الفاتورة إن كانت محفوظة بالمعرف المُرسل. نقطة البيع تختار المعرف وتعيد إرسال الطلب نفسه إن انقطع الاتصال
     * قبل وصول الرد، فتأخذ الفاتورة المحفوظة ولا تتكرر.
     */
    private function savedSale(array $data): ?Sales
    {
        $id = $data['id'] ?? null;

        return Str::isUuid($id) ? Sales::where('user_id', auth()->id())->find($id) : null;
    }

    private function saleAdded(Sales $sale)
    {
        return $this->send_response(200, 'تمت العملية بنجاح', [], Sales::with(['sale_items', 'paymentDates', 'debtorUser'])->find($sale->id));
    }

    public function updateSale(Request $request)
    {
        $requestData = $request->json()->all();
        $validator = Validator::make($requestData, [
            'sale_id' => 'bail|required|uuid|exists:sales,id',
            'items' => 'required|array|min:1',
            'items.*.id' => 'bail|required|uuid|exists:sale_items,id',
            'items.*.quantity' => 'bail|required|integer|min:0',
            'items.*.price' => 'bail|required|decimal:0,20|min:0|max:'.CustomerService::MAX_AMOUNT,
        ], [
            'sale_id.required' => 'معرف الفاتورة مطلوب',
            'sale_id.uuid' => 'الفاتورة غير موجودة',
            'sale_id.exists' => 'الفاتورة غير موجودة',
            'items.required' => 'عناصر الفاتورة مطلوبة',
            'items.array' => 'عناصر الفاتورة يجب أن تكون مصفوفة',
            'items.min' => 'يجب إرسال عنصر واحد على الأقل',
            'items.*.id.required' => 'معرف عنصر الفاتورة مطلوب',
            'items.*.id.uuid' => 'عنصر الفاتورة غير موجود',
            'items.*.id.exists' => 'عنصر الفاتورة غير موجود',
            'items.*.quantity.required' => 'الكمية مطلوبة',
            'items.*.quantity.integer' => 'الكمية يجب أن تكون عدداً صحيحاً',
            'items.*.quantity.min' => 'الكمية لا يمكن أن تكون سالبة',
            'items.*.price.required' => 'السعر مطلوب',
            'items.*.price.decimal' => 'السعر يجب أن يكون رقماً',
            'items.*.price.min' => 'السعر لا يمكن أن يكون سالباً',
            'items.*.price.max' => 'السعر أكبر من الحد المسموح',
        ]);

        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }

        DB::transaction(function () use ($requestData) {
            $sale = $this->lockOwnSale($requestData['sale_id']);

            if ((int) $sale->retrieve === 1) {
                throw new BusinessException('لا يمكن تعديل فاتورة راجعة بالكامل');
            }
            if ((int) $sale->sale_type === Sales::CREDIT) {
                throw new BusinessException('لا يمكن تعديل فاتورة آجلة من هنا');
            }

            $ids = collect($requestData['items'])->pluck('id');
            if ($ids->count() !== $ids->unique()->count()) {
                throw new BusinessException('تكرار في عناصر الفاتورة');
            }

            $lines = Sale_items::where('sale_id', $sale->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $stock = Items::whereIn('id', $lines->pluck('item_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($requestData['items'] as $row) {
                $line = $lines->get($row['id']);
                if (!$line) {
                    throw new BusinessException('أحد عناصر الفاتورة غير تابع لهذه الفاتورة');
                }

                $quantity = (int) $row['quantity'];
                if ($quantity === 0 && $line->returned_quantity > 0) {
                    throw new BusinessException('لا يمكن حذف عنصر عليه استرجاع');
                }
                if ($quantity < $line->returned_quantity) {
                    throw new BusinessException('الكمية لا يمكن أن تكون أقل من الكمية المسترجعة');
                }

                $this->moveStock($stock->get($line->item_id), $quantity - $line->quantity);

                if ($quantity === 0) {
                    $line->delete();
                    $lines->forget($line->id);
                } else {
                    // تاريخ السطر هو تاريخ مرتجعه القديم في كشف الحساب، فلا يغيّره تعديل السعر أو الكمية.
                    Sale_items::withoutTimestamps(fn () => $line->update(['quantity' => $quantity, 'price' => round((float) $row['price'], 2)]));
                }
            }

            $allReturned = $lines->every(fn ($line) => $line->returned_quantity >= $line->quantity);
            $total = $lines->sum(fn ($line) => $line->price * ($line->quantity - $line->returned_quantity));

            $sale->update([
                'total' => $allReturned ? 0 : $this->invoiceTotal($total),
                'retrieve' => $allReturned ? 1 : 0,
            ]);
        }, attempts: 3);

        return $this->send_response(200, 'تم تعديل الفاتورة بنجاح', [], Sales::with(['sale_items'])->find($requestData['sale_id']));
    }

    public function retrieveItem(Request $request)
    {
        $requestData = $request->json()->all();
        $validator = Validator::make($requestData, [
            'sale_item_id' => 'bail|required|uuid|exists:sale_items,id',
            'quantity' => 'bail|required|integer|min:1',
        ], [
            'sale_item_id.required' => 'معرف العنصر مطلوب',
            'sale_item_id.uuid' => 'العنصر غير موجود',
            'sale_item_id.exists' => 'العنصر غير موجود',
            'quantity.required' => 'الكمية مطلوبة',
            'quantity.integer' => 'الكمية يجب أن تكون عدداً صحيحاً',
            'quantity.min' => 'الكمية يجب أن تكون أكبر من أو تساوي 1',
        ]);

        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }

        $saleId = (string) Sale_items::whereKey($requestData['sale_item_id'])->value('sale_id');

        DB::transaction(function () use ($requestData, $saleId) {
            $sale = $this->lockOwnSale($saleId);
            $this->refuseCreditReturn($sale);
            $this->returns->returnItem($sale, $requestData['sale_item_id'], (int) $requestData['quantity']);
        }, attempts: 3);

        return $this->send_response(200, 'تم إرجاع المنتج بنجاح.', [], Sales::with(['sale_items'])->find($saleId));
    }

    public function retrieveAllItems(Request $request)
    {
        $requestData = $request->json()->all();
        $validator = $this->saleIdValidator($requestData);

        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }

        DB::transaction(function () use ($requestData) {
            $sale = $this->lockOwnSale($requestData['sale_id']);
            $this->refuseCreditReturn($sale);

            if ((int) $sale->retrieve === 1) {
                throw new BusinessException('هذه الفاتورة راجعة بالكامل من قبل');
            }
            $this->returns->returnAll($sale);
        }, attempts: 3);

        return $this->send_response(200, 'تم إرجاع كامل الفاتورة بنجاح.', [], Sales::with(['sale_items'])->find($requestData['sale_id']));
    }

    public function changeTypeDelivery(Request $request)
    {
        $requestData = $request->json()->all();
        $validator = $this->saleIdValidator($requestData);

        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }

        DB::transaction(function () use ($requestData) {
            $sale = $this->lockOwnSale($requestData['sale_id']);

            if ((int) $sale->sale_type !== Sales::DELIVERY) {
                throw new BusinessException('هذه الفاتورة ليست فاتورة توصيل');
            }
            $sale->update(['sale_type_delivery' => Sales::DELIVERED]);
        }, attempts: 3);

        return $this->send_response(200, 'تم تغير حالة التوصيل بنجاح.', [], Sales::with(['sale_items'])->find($requestData['sale_id']));
    }

    public function changeSaleType(Request $request)
    {
        $requestData = $this->customers->clean($request->json()->all());
        $validator = Validator::make($requestData, [
            'sale_id' => 'bail|required|uuid|exists:sales,id',
            'sale_type' => 'required|in:1',
            'payment_amount' => self::FIRST_PAYMENT_RULE,
        ] + $this->customers->saleRules($requestData, Sales::CREDIT), [
            'sale_id.required' => 'معرف الفاتورة مطلوب',
            'sale_id.uuid' => 'هذه الفاتورة غير موجود',
            'sale_id.exists' => 'هذه الفاتورة غير موجود',
            'sale_type.required' => 'نوع البيع مطلوب',
            'sale_type.in' => 'نوع البيع غير صالح',
        ] + self::FIRST_PAYMENT_MESSAGES + CustomerService::MESSAGES);

        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }

        DB::transaction(function () use ($requestData) {
            $sale = $this->lockOwnSale($requestData['sale_id']);

            if ((int) $sale->sale_type !== Sales::CASH) {
                throw new BusinessException((int) $sale->sale_type === Sales::CREDIT
                    ? 'هذه الفاتورة آجلة من قبل'
                    : 'لا يمكن تحويل فاتورة توصيل إلى آجل');
            }
            if ((int) $sale->retrieve === 1) {
                throw new BusinessException('لا يمكن تحويل فاتورة راجعة بالكامل إلى آجل');
            }

            [$customer, $snapshot] = $this->customers->forSale($requestData, Sales::CREDIT);

            $sale->update($snapshot + ['sale_type' => Sales::CREDIT, 'debtor_user_id' => $customer->id]);
            // صارت الفاتورة كأنها لم تُدفع، فما رجع منها قبل التحويل لم يُعَد ثمنه نقداً.
            $sale->saleReturns()->update(['refund_amount' => 0]);

            $this->openCredit($sale, $customer, $requestData['payment_amount'] ?? 0);
        }, attempts: 3);

        return $this->send_response(200, 'تم تغير حالة البيع بنجاح.', [], Sales::with(['sale_items'])->find($requestData['sale_id']));
    }

    public function addInfoCustomer(Request $request)
    {
        $requestData = $this->customers->clean($request->json()->all());
        $validator = Validator::make($requestData, [
            'sale_id' => 'bail|required|uuid|exists:sales,id',
        ] + CustomerService::RULES, [
            'sale_id.required' => 'معرف العنصر مطلوب',
            'sale_id.uuid' => 'العنصر غير موجود',
            'sale_id.exists' => 'العنصر غير موجود',
        ] + CustomerService::MESSAGES);

        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }

        DB::transaction(function () use ($requestData) {
            // إضافة فقط: حقل فارغ في الطلب لا يمسح هاتفاً أو مدينة محفوظة على الفاتورة.
            $this->lockOwnSale($requestData['sale_id'])
                ->update(array_filter(Arr::only($requestData, ['name', 'phone', 'city'])));
        }, attempts: 3);

        return $this->send_response(200, 'تم اضافة معلومات الزبون بنجاح.', [], Sales::with(['sale_items'])->find($requestData['sale_id']));
    }

    /**
     * يضيف عميلاً إلى فاتورة نقد محفوظة، أو يبدّله، أو يزيله. الكاشير يبيع بلا عميل حين يستعجل ثم يكتب اسمه بعد ذلك.
     * لا مال يتحرك: النقد مدفوع كاملاً، فتنتقل الفاتورة ومرتجعاتها من كشف عميل إلى كشف آخر ولا يتغير دين أحد.
     */
    public function setSaleCustomer(Request $request)
    {
        $requestData = $this->customers->clean($request->json()->all());
        $kind = $requestData['customer_type'] ?? null;

        // الإزالة لا تقرأ حقول العميل، فلا يُرفض طلبها بسبب حقل لن يُستعمل.
        $customerRules = in_array($kind, ['new', 'existing'], true) ? $this->customers->saleRules($requestData, Sales::CASH) : [];

        $validator = Validator::make($requestData, [
            'sale_id' => 'bail|required|uuid|exists:sales,id',
            'customer_type' => 'bail|required|in:new,existing,none',
        ] + $customerRules, [
            'sale_id.required' => 'معرف الفاتورة مطلوب',
            'sale_id.uuid' => 'الفاتورة غير موجودة',
            'sale_id.exists' => 'الفاتورة غير موجودة',
            'customer_type.required' => 'اختر العميل',
        ] + CustomerService::MESSAGES);

        if ($validator->fails()) {
            return $this->send_response(400, "حصل خطأ في المدخلات", $validator->errors(), []);
        }

        DB::transaction(function () use ($requestData, $kind) {
            $sale = $this->lockOwnSale($requestData['sale_id']);
            $this->refuseCustomerChange($sale);

            if ($kind === 'none') {
                $sale->update(['debtor_user_id' => null, 'name' => null, 'phone' => null, 'city' => null]);

                return;
            }

            // القفل بعد الفاتورة كما في التحويل: العميل الموجود يُقفل، والجديد يُفحص تكراره بقفل.
            [$customer, $snapshot] = $this->customers->forSale($requestData, Sales::CASH);

            $sale->update($sale->debtor_user_id === $customer->id
                // العميل نفسه: نسخة الوصل تبقى كما هي، إلا هاتفاً أو مدينة أُكملا عنده الآن.
                ? Arr::only($snapshot, array_keys($customer->getChanges()))
                : $snapshot + ['debtor_user_id' => $customer->id]);
        }, attempts: 3);

        return $this->send_response(
            200,
            $kind === 'none' ? 'أُزيل العميل من الفاتورة.' : 'تم حفظ عميل الفاتورة.',
            [],
            Sales::with(['sale_items', 'debtorUser'])->find($requestData['sale_id'])
        );
    }

    /** عميل الفاتورة الآجلة يحمل دينها، وبيانات زبون التوصيل تُكتب من شاشته، فلا يُغيَّر عميلهما من هنا. */
    private function refuseCustomerChange(Sales $sale): void
    {
        $type = (int) $sale->sale_type;

        if ($type === Sales::CREDIT) {
            throw new BusinessException('يمكن تغيير العميل لفواتير النقد فقط. هذه فاتورة آجلة ودينها على عميلها.');
        }
        if ($type !== Sales::CASH) {
            throw new BusinessException('يمكن تغيير العميل لفواتير النقد فقط. بيانات زبون التوصيل تُعدَّل من شاشة «التوصيل».');
        }
    }

    private function saleIdValidator(array $requestData)
    {
        return Validator::make($requestData, [
            'sale_id' => 'bail|required|uuid|exists:sales,id',
        ], [
            'sale_id.required' => 'معرف العنصر مطلوب',
            'sale_id.uuid' => 'العنصر غير موجود',
            'sale_id.exists' => 'العنصر غير موجود',
        ]);
    }

    /** يقفل فاتورة المستخدم الحالي حتى نهاية المعاملة. فاتورة غيره كأنها غير موجودة. */
    private function lockOwnSale(string $id): Sales
    {
        $sale = Sales::whereKey($id)->where('user_id', auth()->id())->lockForUpdate()->first();

        if (!$sale) {
            throw new BusinessException('الفاتورة غير موجودة');
        }

        return $sale;
    }

    private function refuseCreditReturn(Sales $sale): void
    {
        if ((int) $sale->sale_type === Sales::CREDIT) {
            throw new BusinessException('هذه فاتورة آجلة. أرجع أصنافها من شاشة «مبيعات الآجل» حتى يُعدَّل دين العميل.');
        }
    }

    /**
     * يخصم أصناف البيع من المخزون.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: float} أسطر الفاتورة ومجموعها
     */
    private function takeFromStock(array $variants): array
    {
        // قفل الأصناف كلها بترتيب المعرّف كي لا يعلّق بيعان متزامنان أحدهما الآخر.
        $items = Items::whereIn('id', array_column($variants, 'id'))
            ->where('user_id', auth()->id())
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $dozens = Dozens::with('product')
            ->whereIn('id', array_column($variants, 'dozen_id'))
            ->where('user_id', auth()->id())
            ->get()->keyBy('id');

        $lines = [];
        $total = 0;

        foreach ($variants as $variant) {
            $item = $items->get($variant['id']);
            if (!$item || $item->dozen_id !== $variant['dozen_id']) {
                throw new BusinessException('العنصر غير موجود أو لا يتبع هذه الدزينة');
            }

            $dozen = $dozens->get($item->dozen_id);
            if (!$dozen?->product) {
                throw new BusinessException('الدزينة غير موجودة');
            }

            $quantity = (int) $variant['quantity'];
            $price = round((float) $variant['final_price'], 2);

            $this->moveStock($item, $quantity);

            $total += $price * $quantity;
            $lines[] = [
                'user_id' => auth()->id(),
                'item_id' => $item->id,
                'price' => $price,
                'quantity' => $quantity,
                'color' => $dozen->color,
                'product_name' => $dozen->product->name,
                'size' => $item->size,
                'barcode' => $dozen->barcode,
            ];
        }

        return [$lines, $this->invoiceTotal($total)];
    }

    /** ينقص المخزون بالكمية المباعة، أو يزيده إن كانت سالبة (تقليل كمية في فاتورة). */
    private function moveStock(?Items $item, int $sold): void
    {
        if ($sold === 0) {
            return;
        }
        if (!$item) {
            throw new BusinessException('عنصر المخزون غير موجود');
        }
        if ($item->quantity < $sold) {
            throw new BusinessException('الكمية المطلوبة أكبر من المتاحة لأحد العناصر');
        }

        $left = $item->quantity - $sold;
        $item->update(['quantity' => $left, 'status' => $left > 0 ? 'available' : 'sold_out']);
    }

    private function invoiceTotal(float $total): float
    {
        $total = round($total, 2);

        if ($total > CustomerService::MAX_AMOUNT) {
            throw new BusinessException('مجموع الفاتورة أكبر من الحد المسموح');
        }

        return $total;
    }

    /** يفتح دين فاتورة آجلة محفوظة: المدفوع والمتبقي عليها، وسجل الدفعة الأولى، ثم رصيد العميل. */
    private function openCredit(Sales $sale, DebtorUsers $customer, mixed $firstPayment): void
    {
        $paid = round((float) $firstPayment, 2);

        if ($paid > $sale->total) {
            throw new BusinessException(CustomerService::INVALID, [
                'payment_amount' => ['الدفعة الأولى أكبر من مجموع الفاتورة'],
            ]);
        }

        $payment = PaymentDate::create([
            'debtor_user_id' => $customer->id,
            'sale_id' => $sale->id,
            'amount_paid' => $paid,
            'remaining_amount' => round($sale->total - $paid, 2),
        ]);
        CustomerPaymentHistories::create([
            'debtor_user_id' => $customer->id,
            'payment_date_id' => $payment->id,
            'amount_paid' => $paid,
        ]);

        $this->customers->refreshDebt($customer);
    }
}
