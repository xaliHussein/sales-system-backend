<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessException;
use App\Models\Dozens;
use App\Models\Items;
use App\Services\CustomerService;
use App\Traits\Filter;
use App\Traits\Search;
use App\Models\Product;
use App\Traits\OrderBy;
use App\Traits\Pagination;
use App\Traits\UploadImage;
use App\Traits\SendResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DozensController extends Controller
{
    use SendResponse;
    use UploadImage;
    use Pagination;
    use Search;
    use Filter;
    use OrderBy;

    /** أكبر كمية لقياس واحد. */
    private const MAX_QUANTITY = 999999;

    /** أكثر عدد من المقاسات للمنتج الواحد. */
    private const MAX_SIZES = 30;

    /** أطول قائمة لما ظهر عند فتح نافذة التعديل: ضعف حد المقاسات، والزيادة هامش فقط. */
    private const MAX_LOADED_IDS = 60;

    public function getDozen()
    {
        $dozens = Dozens::where("user_id", auth()->user()->id)->with(['product','items' => function ($q) {
            $q->orderBy('index_count', 'asc');
        }]);

        if (isset($_GET["query"])) {
            $query = $_GET["query"];
             $dozens->where(function ($q) use ($query) {
                $q->where('barcode', '=', $query)
                ->orWhere('model', 'like', "%$query%") // 🔹 البحث في حقل model
                ->orWhereHas('product', function ($q2) use ($query) {
                    $q2->where('name', 'like', "%$query%");
                });
            });
        }

        if (!isset($_GET['skip'])) {
            $_GET['skip'] = 0;
        }
        if (!isset($_GET['limit'])) {
            $_GET['limit'] = 10;
        }
        $res = $this->paging($dozens, $_GET['skip'], $_GET['limit']);
        return $this->send_response(200, 'تم احضار المنتج بنجاح', [], $res["model"], null, $res["count"]);

    }

    /**
     * يضيف منتجاً بدزينته وقياساته في معاملة واحدة: طلب ناقص يُرفض بـ 400، وعطل في منتصفه لا يترك منتجاً بلا قياسات.
     */
    public function addProductDozen(Request $request)
    {
        $requestData = $request->json()->all();

        $validator = Validator::make($requestData, [
            'barcode' => 'required|string|max:255|unique:dozens,barcode',
            'name' => 'required|string|max:255|min:3',
            'type' => 'required|in:0,1',
            'total_pieces' => 'required|integer|between:1,'.self::MAX_SIZES,
            'color' => 'required|string|max:50',
            // decimal لا numeric: رقم فائض مثل 1e400 يصل INF فيقبله numeric وتنهار عليه min بخطأ 500.
            'purchase_price' => 'bail|nullable|decimal:0,20|min:1000|max:'.CustomerService::MAX_AMOUNT,
            'selling_price' => 'bail|required|decimal:0,20|min:1000|max:'.CustomerService::MAX_AMOUNT,
            'model' => 'nullable|string|max:255',
            'variants' => 'required|array|max:'.self::MAX_SIZES,
            'variants.*' => 'required|array',
            'variants.*.size' => 'required|string|max:3',
            'variants.*.quantity' => 'required|integer|min:0|max:'.self::MAX_QUANTITY,
            // الواجهة ترسل ترتيب الصف من صفر. غيابه يعني ترتيب السطر في الطلب
            'variants.*.index' => 'nullable|integer|between:0,1000',
        ], [
            'name.required' => 'يرجى ادخال اسم الدزينة',
            'name.string' => 'اسم الدزينة يجب أن يكون نصاً',
            'name.max' => 'اسم الدزينة يجب أن لا يتجاوز 255 حرفاً',
            'name.min' => 'اسم الدزينة يجب أن يكون على الأقل 3 أحرف',
            'type.required' => 'يرجى تحديد نوع الدزينة',
            'type.in' => 'نوع الدزينة يجب أن يكون إما "ملابس" أو "احذيه"',
            'total_pieces.required' => 'يرجى تحديد عدد القطع في الدزينة',
            'total_pieces.integer' => 'عدد القطع يجب أن يكون رقماً صحيحاً',
            'total_pieces.between' => 'عدد القطع يجب أن يكون بين 1 و 30',
            'barcode.string' => 'الباركود يجب أن يكون نصاً',
            'barcode.max' => 'الباركود يجب أن لا يتجاوز 255 حرفاً',
            'barcode.required' => 'يرجى ادخال الباركود',
            'barcode.unique' => 'الباركود مستخدم من قبل',
            'color.required' => 'يرجى ادخال اللون',
            'color.string' => 'اللون غير صالح',
            'color.max' => 'اللون غير صالح',
            'purchase_price.decimal' => 'سعر الشراء يجب أن يكون رقماً',
            'purchase_price.min' => 'سعر الشراء يجب أن يكون أكبر من أو يساوي 1000',
            'purchase_price.max' => 'سعر الشراء أكبر من الحد المسموح',
            'selling_price.decimal' => 'سعر البيع يجب أن يكون رقماً',
            'selling_price.min' => 'سعر البيع يجب أن يكون أكبر من أو يساوي 1000',
            'selling_price.max' => 'سعر البيع أكبر من الحد المسموح',
            'selling_price.required' => 'يرجى ادخال سعر البيع',
            'model.string' => 'الموديل يجب أن يكون نصاً',
            'model.max' => 'الموديل يجب أن لا يتجاوز 255 حرفاً',
            'variants.required' => 'يرجى ادخال المقاسات',
            'variants.array' => 'المقاسات يجب أن تكون مصفوفة',
            'variants.max' => 'المقاسات 30 على الأكثر',
            'variants.*.required' => 'كل مقاس يجب أن يكون سطراً فيه المقاس والكمية',
            'variants.*.array' => 'كل مقاس يجب أن يكون سطراً فيه المقاس والكمية',
            'variants.*.size.required' => 'يرجى ادخال المقاس',
            'variants.*.size.string' => 'المقاس يجب أن يكون نصاً',
            'variants.*.size.max' => 'المقاس يجب أن لا يتجاوز 3 أحرف',
            'variants.*.quantity.required' => 'يرجى ادخال الكمية لكل مقاس',
            'variants.*.quantity.integer' => 'الكمية يجب أن تكون رقماً صحيحاً',
            'variants.*.quantity.min' => 'الكمية لا يمكن أن تكون سالبة',
            'variants.*.quantity.max' => 'الكمية أكبر من الحد المسموح (999999)',
            'variants.*.index.integer' => 'ترتيب المقاس غير صالح',
            'variants.*.index.between' => 'ترتيب المقاس غير صالح',
        ]);

        if ($validator->fails()) {
            return $this->send_response(400, 'خطأ في المدخلات', $validator->errors(), []);
        }

        try {
            $dozenId = DB::transaction(function () use ($requestData) {
                $userId = auth()->id();

                $product = Product::create([
                    'user_id' => $userId,
                    'name' => $requestData['name'],
                    'type' => $requestData['type'],
                ]);

                $dozen = Dozens::create([
                    'user_id' => $userId,
                    'product_id' => $product->id,
                    'barcode' => $requestData['barcode'],
                    'color' => $requestData['color'],
                    'total_pieces' => $requestData['total_pieces'],
                    // رقم لا نص كما وصل، كما في التعديل: purchase_price عمود نصي، فنص مثل "15e2" كان يُحفظ كما هو
                    'purchase_price' => isset($requestData['purchase_price']) ? round((float) $requestData['purchase_price'], 2) : null,
                    'selling_price' => round((float) $requestData['selling_price'], 2),
                    'model' => $requestData['model'] ?? null,
                ]);

                foreach (array_values($requestData['variants']) as $position => $variant) {
                    Items::create([
                        'user_id' => $userId,
                        'product_id' => $product->id,
                        'dozen_id' => $dozen->id,
                        'size' => $variant['size'],
                        'quantity' => (int) $variant['quantity'],
                        'status' => $this->stockStatus((int) $variant['quantity']),
                        'index_count' => (int) ($variant['index'] ?? $position),
                    ]);
                }

                return $dozen->id;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            // منتج آخر أخذ الباركود نفسه بين الفحص والحفظ
            return $this->send_response(400, 'خطأ في المدخلات', ['barcode' => ['الباركود مستخدم من قبل']], []);
        }

        return $this->send_response(200, 'تم إضافة المنتج بنجاح', [], Dozens::with(['product', 'items'])->find($dozenId));
    }


    /**
     * يحذف المنتج ودزينته وقياساته نهائياً، ولو كانت له فواتير (سطر الفاتورة يحفظ نسخة من بياناته).
     * بضاعة غيره كأنها غير موجودة. ترتيب القفل كالتعديل: الدزينة ← المنتج ← القياسات (حسب id).
     */
    public function deleteDozenProduct(Request $request)
    {
        $requestData = $request->json()->all();

        $validator = Validator::make($requestData, [
            'id' => 'bail|required|string|uuid',
        ], [
            'id.required' => 'معرف المنتج مطلوب',
            'id.string' => 'المنتج غير موجود',
            'id.uuid' => 'المنتج غير موجود',
        ]);

        if ($validator->fails()) {
            return $this->send_response(400, 'حصل خطأ في المدخلات', $validator->errors(), []);
        }

        $userId = auth()->id();
        $productId = $requestData['id'];
        // تُقرأ قبل المعاملة: القفل بالمعرّف لا بـ product_id، فالعمود بلا فهرس وقفله يقفل كل الدزينات
        $dozenIds = Dozens::where('product_id', $productId)->where('user_id', $userId)->pluck('id')->all();

        DB::transaction(function () use ($productId, $dozenIds, $userId) {
            $dozens = Dozens::whereIn('id', $dozenIds)->where('user_id', $userId)->where('product_id', $productId)
                ->orderBy('id')->lockForUpdate()->get();

            $product = Product::whereKey($productId)->where('user_id', $userId)->lockForUpdate()->first();
            if (! $product) {
                throw new BusinessException('المنتج غير موجود');
            }

            // قراءة القياسات بعد قفل الدزينة: تعديل جارٍ أضاف قياساً يكون قد انتهى
            $ids = Items::whereIn('dozen_id', $dozens->modelKeys())->pluck('id')->all();
            Items::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();

            Items::whereIn('id', $ids)->delete();
            Dozens::whereIn('id', $dozens->modelKeys())->delete();
            $product->delete();
        }, attempts: 3);

        return $this->send_response(200, 'تم حذف المنتج بنجاح', [], []);
    }


    /** المنتج كما هو الآن في قاعدة البيانات. نافذة التعديل تطلبه كل مرة تُفتح، فلا تعرض كميات قديمة. */
    public function showDozen(Request $request)
    {
        $validator = Validator::make($request->query(), [
            'id' => 'bail|required|string|uuid',
        ], [
            'id.required' => 'معرف المنتج مطلوب',
            'id.string' => 'معرف المنتج غير صالح',
            'id.uuid' => 'معرف المنتج غير صالح',
        ]);

        if ($validator->fails()) {
            return $this->send_response(400, 'حصل خطأ في المدخلات', $validator->errors(), []);
        }

        // بضاعة غيره كأنها غير موجودة
        $dozen = $this->withProductAndSizes(Dozens::where('user_id', auth()->id()))
            ->whereHas('product')
            ->find($request->query('id'));

        if (! $dozen) {
            return $this->send_response(400, 'المنتج غير موجود', [], []);
        }

        return $this->send_response(200, 'تم احضار المنتج بنجاح', [], $dozen);
    }

    /**
     * يحفظ نافذة تعديل المنتج. كمية كل قياس محفوظ تُطبَّق فرقاً على المخزون الحالي:
     * الجديد = الحالي + (المكتوب − ما ظهر عند فتح النافذة). فما بيع أو رجع والنافذة مفتوحة يبقى محسوباً.
     *
     * لذلك الطلب لا يُكرَّر: إرساله مرتين يطبّق الفرق مرتين. الواجهة تأخذ الكميات من جديد بعد كل حفظ.
     */
    public function editDozenProduct(Request $request)
    {
        $requestData = $request->json()->all();
        $dozenId = $requestData['id_dozen'] ?? null;

        $rules = [
            'id_product' => 'bail|required|string|uuid',
            'id_dozen' => 'bail|required|string|uuid',
            // الباركود لا يتكرر بين كل المستخدمين، عدا باركود هذه الدزينة نفسها
            'barcode' => ['bail', 'required', 'string', 'max:255',
                Rule::unique('dozens', 'barcode')->ignore(Str::isUuid($dozenId) ? $dozenId : null)],
            'name' => 'bail|required|string|min:3|max:255',
            'type' => 'bail|required|integer|in:0,1',
            'total_pieces' => 'bail|required|integer|between:1,'.self::MAX_SIZES,
            'color' => 'bail|required|string|max:50',
            // المفتاحان مطلوبان ولو null: غيابهما لا يعني مسح السعر أو الموديل
            'purchase_price' => 'bail|present|nullable|decimal:0,20|min:1000|max:'.CustomerService::MAX_AMOUNT,
            'selling_price' => 'bail|required|decimal:0,20|min:1000|max:'.CustomerService::MAX_AMOUNT,
            'model' => 'bail|present|nullable|string|max:255',
            // معرّفات القياسات كما ظهرت عند فتح النافذة: لا يُحذف إلا ما ظهر فيها ثم تُرك
            'loaded_ids' => 'bail|present|array|list|max:'.self::MAX_LOADED_IDS,
            'loaded_ids.*' => 'bail|string|uuid|distinct',
            'variants' => 'bail|required|array|list|max:'.self::MAX_SIZES,
            'variants.*' => 'bail|required|array',
            'variants.*.id' => 'bail|nullable|string|uuid|distinct|in_array:loaded_ids.*',
            'variants.*.size' => 'bail|required|string|max:3',
            'variants.*.index' => 'bail|required|integer|between:0,1000',
            'variants.*.quantity' => 'bail|required|integer|min:0|max:'.self::MAX_QUANTITY,
            'variants.*.loaded_quantity' => 'bail|required_with:variants.*.id|nullable|integer|min:0|max:'.self::MAX_QUANTITY,
        ];
        $messages = [
            'id_product.required' => 'معرف المنتج مطلوب',
            'id_product.string' => 'المنتج غير موجود',
            'id_product.uuid' => 'المنتج غير موجود',
            'id_dozen.required' => 'معرف الدزينة مطلوب',
            'id_dozen.string' => 'المنتج غير موجود',
            'id_dozen.uuid' => 'المنتج غير موجود',
            'barcode.required' => 'يرجى ادخال الباركود',
            'barcode.string' => 'الباركود يجب أن يكون نصاً',
            'barcode.max' => 'الباركود يجب أن لا يتجاوز 255 حرفاً',
            'barcode.unique' => 'الباركود مستخدم من قبل',
            'name.required' => 'يرجى ادخال اسم المنتج',
            'name.string' => 'اسم المنتج يجب أن يكون نصاً',
            'name.min' => 'اسم المنتج يجب أن يكون 3 أحرف على الأقل',
            'name.max' => 'اسم المنتج يجب أن لا يتجاوز 255 حرفاً',
            'type.required' => 'يرجى تحديد نوع المنتج',
            'type.integer' => 'نوع المنتج يجب أن يكون «ملابس» أو «أحذية»',
            'type.in' => 'نوع المنتج يجب أن يكون «ملابس» أو «أحذية»',
            'total_pieces.required' => 'يرجى تحديد عدد المقاسات',
            'total_pieces.integer' => 'عدد المقاسات يجب أن يكون عدداً صحيحاً',
            'total_pieces.between' => 'عدد المقاسات يجب أن يكون بين 1 و 30',
            'color.required' => 'يرجى اختيار اللون',
            'color.string' => 'اللون غير صالح',
            'color.max' => 'اللون غير صالح',
            'purchase_price.present' => 'سعر الشراء ناقص من الطلب',
            'purchase_price.decimal' => 'سعر الشراء يجب أن يكون رقماً',
            'purchase_price.min' => 'سعر الشراء يجب أن يكون أكبر من أو يساوي 1000',
            'purchase_price.max' => 'سعر الشراء أكبر من الحد المسموح',
            'selling_price.required' => 'يرجى ادخال سعر البيع',
            'selling_price.decimal' => 'سعر البيع يجب أن يكون رقماً',
            'selling_price.min' => 'سعر البيع يجب أن يكون أكبر من أو يساوي 1000',
            'selling_price.max' => 'سعر البيع أكبر من الحد المسموح',
            'model.present' => 'الموديل ناقص من الطلب',
            'model.string' => 'الموديل يجب أن يكون نصاً',
            'model.max' => 'الموديل يجب أن لا يتجاوز 255 حرفاً',
            'loaded_ids.present' => 'قائمة المقاسات التي ظهرت عند فتح المنتج ناقصة من الطلب',
            'loaded_ids.array' => 'قائمة المقاسات التي ظهرت عند فتح المنتج غير صالحة',
            'loaded_ids.list' => 'قائمة المقاسات التي ظهرت عند فتح المنتج غير صالحة',
            'loaded_ids.max' => 'قائمة المقاسات التي ظهرت عند فتح المنتج أطول من المسموح',
            'loaded_ids.*.string' => 'قائمة المقاسات التي ظهرت عند فتح المنتج غير صالحة',
            'loaded_ids.*.uuid' => 'قائمة المقاسات التي ظهرت عند فتح المنتج غير صالحة',
            'loaded_ids.*.distinct' => 'تكرر أحد المقاسات في قائمة ما ظهر عند فتح المنتج',
            'variants.required' => 'يرجى ادخال المقاسات',
            'variants.array' => 'المقاسات يجب أن تكون قائمة',
            'variants.list' => 'المقاسات يجب أن تكون قائمة',
            'variants.max' => 'المقاسات 30 على الأكثر',
            'variants.*.required' => 'كل مقاس يجب أن يكون سطراً فيه المقاس والكمية',
            'variants.*.array' => 'كل مقاس يجب أن يكون سطراً فيه المقاس والكمية',
            'variants.*.id.string' => 'أحد المقاسات غير موجود',
            'variants.*.id.uuid' => 'أحد المقاسات غير موجود',
            'variants.*.id.distinct' => 'تكرر أحد المقاسات في الطلب',
            'variants.*.id.in_array' => 'أحد المقاسات المرسلة لم يظهر عند فتح المنتج',
            'variants.*.size.required' => 'يرجى ادخال المقاس',
            'variants.*.size.string' => 'المقاس يجب أن يكون نصاً',
            'variants.*.size.max' => 'المقاس يجب أن لا يتجاوز 3 أحرف',
            'variants.*.index.required' => 'ترتيب المقاس مطلوب',
            'variants.*.index.integer' => 'ترتيب المقاس غير صالح',
            'variants.*.index.between' => 'ترتيب المقاس غير صالح',
            'variants.*.quantity.required' => 'يرجى ادخال الكمية لكل مقاس',
            'variants.*.quantity.integer' => 'الكمية يجب أن تكون عدداً صحيحاً',
            'variants.*.quantity.min' => 'الكمية لا يمكن أن تكون سالبة',
            'variants.*.quantity.max' => 'الكمية أكبر من الحد المسموح (999999)',
            'variants.*.loaded_quantity.required_with' => 'الكمية التي ظهرت عند فتح المنتج مطلوبة لكل مقاس محفوظ',
            'variants.*.loaded_quantity.integer' => 'الكمية التي ظهرت عند فتح المنتج غير صالحة',
            'variants.*.loaded_quantity.min' => 'الكمية التي ظهرت عند فتح المنتج غير صالحة',
            'variants.*.loaded_quantity.max' => 'الكمية التي ظهرت عند فتح المنتج غير صالحة',
        ];

        // طول القائمتين يُفحص وحده أولاً: distinct وin_array تقارنان كل عنصر بكل عنصر، وbail لا يوقفهما عند max
        // لأن loaded_ids.* حقل غير loaded_ids، فقائمة من 16,000 معرّف كانت تأخذ 13 ثانية قبل أن تُرفض.
        // ما ليس قائمة يُترك للفحص الكامل.
        $validator = Validator::make(array_filter(Arr::only($requestData, ['loaded_ids', 'variants']), 'is_array'), [
            'loaded_ids' => 'max:'.self::MAX_LOADED_IDS,
            'variants' => 'max:'.self::MAX_SIZES,
        ], $messages);
        if ($validator->passes()) {
            $validator = Validator::make($requestData, $rules, $messages);
        }

        if ($validator->fails()) {
            return $this->send_response(400, 'حصل خطأ في المدخلات', $validator->errors(), []);
        }

        try {
            [$dozenId, $changed, $added] = DB::transaction(fn () => $this->saveEdit($requestData), attempts: 3);
        } catch (UniqueConstraintViolationException) {
            // منتج آخر أخذ الباركود نفسه بين الفحص والحفظ
            return $this->send_response(400, 'حصل خطأ في المدخلات', ['barcode' => ['الباركود مستخدم من قبل']], []);
        }

        return $this->send_response(200, 'تم تعديل المنتج بنجاح', [], [
            $this->withProductAndSizes(Dozens::query())->find($dozenId),
            'changed_during_edit' => $changed,
            'added_during_edit' => $added,
        ]);
    }

    /**
     * يكتب التعديل داخل المعاملة، أو يرمي BusinessException فلا يُحفظ شيء.
     *
     * ترتيب القفل: الدزينة ← منتجها ← قياساتها (حسب id). البيع والإرجاع لا يقفلان الدزينة ولا المنتج،
     * ويقفلان القياسات بترتيب id نفسه، فلا تعلق عملية بأخرى. وقفل الدزينة أولاً يمنع تعديلاً آخر للمنتج
     * من إضافة قياس أو حذفه بين قراءة القياسات وقفلها.
     *
     * @return array{0: string, 1: array<int, array{size: string, sold: int, quantity: int}>, 2: array<int, array{size: string, quantity: int}>}
     */
    private function saveEdit(array $data): array
    {
        $userId = auth()->id();

        $dozen = Dozens::whereKey($data['id_dozen'])->where('user_id', $userId)->lockForUpdate()->first();
        if (! $dozen || $dozen->product_id !== $data['id_product']) {
            throw new BusinessException('المنتج غير موجود');
        }

        $product = Product::whereKey($dozen->product_id)->where('user_id', $userId)->lockForUpdate()->first();
        if (! $product) {
            throw new BusinessException('المنتج غير موجود');
        }

        // القفل بالمعرّف لا بـ dozen_id: العمود بلا فهرس، فقفله يقفل كل أصناف المحل حتى نهاية المعاملة.
        $ids = Items::where('dozen_id', $dozen->id)->pluck('id')->all();
        $sizes = Items::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        // قياس دزينة أخرى في قائمة ما ظهر: الطلب لا يصف هذا المنتج. وما حُذف منذ الفتح لا يُسأل عنه
        if (Items::whereIn('id', $data['loaded_ids'])->where('dozen_id', '!=', $dozen->id)->exists()) {
            throw new BusinessException('أحد المقاسات لم يعد في هذا المنتج، ربما عُدّل من جهاز آخر. افتح المنتج من جديد.');
        }

        // ما أُضيف من جهاز آخر بعد فتح النافذة لم يره الكاشير، فيبقى كما هو ويُحسب مع صفوفها
        $added = $sizes->reject(fn ($item) => in_array($item->id, $data['loaded_ids'], true))
            ->sortBy('index_count')
            ->map(fn ($item) => ['size' => $item->size, 'quantity' => (int) $item->quantity])
            ->values()->all();

        // حد المنتج 30 مقاساً. بعد التحميل من جديد يرى الكاشير كل المقاسات فيقرر ما يحذف،
        // ولو حُفظ 31 لرُفض كل حفظ بعده، وإنقاص العدد يحذف مقاساً لم يختره.
        if (max(count($data['variants']), (int) $data['total_pieces']) + count($added) > self::MAX_SIZES) {
            throw new BusinessException('أُضيفت مقاسات من جهاز آخر أثناء التعديل فصار العدد أكثر من 30. حمّل المنتج من جديد.');
        }

        $kept = [];
        $changed = [];

        foreach ($data['variants'] as $variant) {
            $wanted = (int) $variant['quantity'];

            if (empty($variant['id'])) {
                Items::create([
                    'user_id' => $userId,
                    'product_id' => $product->id,
                    'dozen_id' => $dozen->id,
                    'size' => $variant['size'],
                    'quantity' => $wanted,
                    'status' => $this->stockStatus($wanted),
                    'index_count' => (int) $variant['index'],
                ]);

                continue;
            }

            $item = $sizes->get($variant['id']);
            if (! $item) {
                throw new BusinessException('أحد المقاسات لم يعد في هذا المنتج، ربما عُدّل من جهاز آخر. افتح المنتج من جديد.');
            }

            $current = (int) $item->quantity;
            $loaded = (int) $variant['loaded_quantity'];
            // ما بيع منذ فُتحت النافذة، وسالب إن رجعت قطع إلى المخزون
            $sold = $loaded - $current;
            $quantity = $current + $wanted - $loaded;

            // لا يكون سالباً إلا إن بيع منه شيء، لأن المكتوب لا يقل عن صفر
            if ($quantity < 0) {
                throw new BusinessException(
                    "بيعت {$this->pieces($sold)} من القياس {$variant['size']} أثناء التعديل، فصارت كميته {$current}، "
                    .'ولا تكفي للنقص الذي كتبته. افتح المنتج من جديد لترى كمياته الحالية.'
                );
            }
            if ($quantity > self::MAX_QUANTITY) {
                throw new BusinessException("كمية القياس {$variant['size']} أكبر من الحد المسموح (999999)");
            }

            if ($sold !== 0) {
                $changed[] = ['size' => $variant['size'], 'sold' => $sold, 'quantity' => $quantity];
            }

            $item->update(['size' => $variant['size'], 'quantity' => $quantity, 'status' => $this->stockStatus($quantity)]);
            $kept[] = $item->id;
        }

        // يُحذف ما ظهر في النافذة ثم تركه الكاشير، وما في $added يبقى
        Items::whereIn('id', $sizes->keys()->intersect($data['loaded_ids'])->diff($kept)->all())->delete();

        $product->update(['name' => $data['name'], 'type' => (int) $data['type']]);
        $dozen->update([
            'barcode' => $data['barcode'],
            'color' => $data['color'],
            'model' => $data['model'],
            // صفوف النافذة وما بقي من جهاز آخر
            'total_pieces' => (int) $data['total_pieces'] + count($added),
            'purchase_price' => $data['purchase_price'] === null ? null : round((float) $data['purchase_price'], 2),
            'selling_price' => round((float) $data['selling_price'], 2),
        ]);

        return [$dozen->id, $changed, $added];
    }

    /** الدزينة مع منتجها وقياساتها بترتيب عرضها. */
    private function withProductAndSizes(Builder $query): Builder
    {
        return $query->with(['product', 'items' => fn ($q) => $q->orderBy('index_count')->orderBy('id')]);
    }

    private function stockStatus(int $quantity): string
    {
        return $quantity > 0 ? 'available' : 'sold_out';
    }

    /** «قطعة واحدة»، «قطعتان»، «3 قطع»، «11 قطعة». */
    private function pieces(int $count): string
    {
        return match (true) {
            $count === 1 => 'قطعة واحدة',
            $count === 2 => 'قطعتان',
            $count % 100 >= 3 && $count % 100 <= 10 => "{$count} قطع",
            default => "{$count} قطعة",
        };
    }

    public function getProductsByBarcode()
    {
        if ($_GET['query'] != null || $_GET['query'] != "") {
            $dozen = Dozens::where("user_id", auth()->user()->id)->where('barcode', $_GET['query'])->with(['product', 'items'])->first();
            ;
        } else {
            return $this->send_response(400, "الباركود مطلوب", [], []);
        }

        return $this->send_response(200, "تم العثور على المنتج بنجاح", [], $dozen);
    }


    public function checkBarcode(Request $request)
    {
        $barcode = $request->query('barcode');

        if (!$barcode) {
            return $this->send_response(400, "الباركود مطلوب", [], []);
        }

        $exists = Dozens::where('barcode', $barcode)->exists();

        return $this->send_response(200, "تم الفحص", [], ['exists' => $exists]);
    }
}
