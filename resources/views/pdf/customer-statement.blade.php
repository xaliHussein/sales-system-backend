{{--
    كشف حساب العميل على A4 عمودي. كل نص يمر بـ {{ }}، فاسم العميل يُطبع حرفياً مهما كان فيه.

    الحركات جداول متتابعة بعرض واحد يفصلها $split كي لا تستهلك آلافها الذاكرة، ورؤوس أعمدتها في الصفحات التالية
    هي ترويسة الصفحة (columns).
--}}
@php
    // يعمل mPDF بما يجده حتى داخل اسم العميل: رقم الصفحة مكان {nb} و{PAGENO}، وتحميل ملف أو رابط بعد @import.
    // الوسم الفارغ بعد العلامة يُبقي الاسم كما كُتب. وتُحذف المحارف التي لا حرف لها، فمنها ما يوقعه في حلقة بلا نهاية.
    $typed = fn (?string $text) => new \Illuminate\Support\HtmlString(str_replace(
        ['{', '@'],
        ['{<span></span>', '@<span></span>'],
        e(preg_replace('/[\p{Cc}\p{Cn}\p{Co}]/u', '', (string) $text))
    ));
    $money = \App\Services\CustomerStatementService::format(...);
    $currency = $store['currency'];
    $lines = [
        ['إجمالي المبيعات', '+', $summary['sales']],
        ['المقبوض', '−', $summary['receipts']],
        ['المرتجعات', '−', $summary['returns']],
        ['المُعاد نقداً للعميل', '+', $summary['refunds']],
    ];
    if ($summary['difference'] != 0) {
        $lines[] = ['فرق غير مطابق', $summary['difference'] > 0 ? '+' : '−', abs($summary['difference'])];
    }
    $figures = array_filter($columns, fn ($column) => isset($column['total']));
    $labelSpan = 1 + array_key_first($figures);
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 17.2mm 10mm 16mm; margin-header: 10mm; margin-footer: 7mm; header: html_columns; footer: html_pages; }
    @page :first { margin-top: 10mm; header: _blank; }
    body { font-family: xbriyaz; font-size: 9pt; color: #1a1a2e; }
    table { width: 100%; border-collapse: collapse; }
    td, th { vertical-align: middle; }
    .muted { color: #64607d; }

    .store { font-size: 17pt; font-weight: bold; color: #1f2544; }
    .title { width: 34%; text-align: center; background: #ece9f8; color: #4a3a9e; font-size: 16pt; font-weight: bold; padding: 2.5mm; }
    .rule { border-top: 0.7mm solid #624fc6; height: 2mm; font-size: 1pt; }

    .to td { background: #faf9fe; border: 0.2mm solid #d9d5ec; padding: 2mm 3mm; }
    .to .name { font-size: 11pt; }

    h2 { font-size: 11.5pt; color: #4a3a9e; margin: 4mm 0 1.5mm; }

    .summary td { border: 0.2mm solid #d9d5ec; padding: 1.6mm 3mm; font-size: 10pt; }
    .summary .sign { width: 7%; text-align: center; font-weight: bold; color: #64607d; }
    .summary .amount { width: 24%; direction: ltr; text-align: right; font-weight: bold; }
    .summary .net { width: 36%; text-align: center; background: #f1eff9; border: 0.4mm solid #624fc6; }

    .note { background: #faf9fe; border: 0.2mm solid #d9d5ec; padding: 1.5mm 3mm; margin-bottom: 2mm; }

    .log th { background: #ece9f8; color: #1f2544; border: 0.2mm solid #c9c3e6; height: 7.2mm; padding: 0 1mm; }
    .log td { border: 0.2mm solid #d9d5ec; padding: 1.4mm 1.2mm; }
    .log .num { direction: ltr; text-align: right; }
    .log .ref { direction: ltr; text-align: center; }
    .log .mid { text-align: center; }
    .log .notes { font-size: 8.5pt; }
    .log .memo td { color: #64607d; }
    .log .line td { background: #f1eff9; font-weight: bold; }
    .log .empty { padding: 6mm; text-align: center; color: #64607d; }
</style>
</head>
<body>
@section('columns')
<tr>
    <th width="5%">ت</th>
    @foreach ($columns as $column)
        <th width="{{ $column['width'] }}%">{{ $column['title'] }}</th>
    @endforeach
</tr>
@endsection
<htmlpageheader name="columns"><table class="log">@yield('columns')</table></htmlpageheader>
<htmlpagefooter name="pages">
    <table style="font-size: 8pt; color: #64607d;">
        <tr>
            <td>كشف حساب {{ $typed(Str::limit($customer['name'], 60)) }}</td>
            <td style="width: 25%; text-align: left;">صفحة {PAGENO} من {nb}</td>
        </tr>
    </table>
</htmlpagefooter>

<table>
    <tr>
        <td style="padding-bottom: 1.5mm;">
            <div class="store">{{ $store['name'] }}</div>
            @if ($store['address'])<div class="muted">{{ $store['address'] }}</div>@endif
            @if ($store['phone'])<div class="muted">هاتف <span dir="ltr">{{ $store['phone'] }}</span></div>@endif
        </td>
        <td class="title">كشف حساب</td>
    </tr>
</table>
<div class="rule"></div>

<table class="to">
    <tr>
        <td>
            <span class="name">حضرت السيد/ة: <b>{{ $typed($customer['name']) }}</b> المحترم/ة</span>
            @if ($customer['phone'] || $customer['city'])
                <div class="muted">
                    @if ($customer['phone'])الهاتف: <span dir="ltr">{{ $typed($customer['phone']) }}</span>@endif
                    @if ($customer['phone'] && $customer['city']) — @endif
                    @if ($customer['city'])المدينة: {{ $typed($customer['city']) }}@endif
                </div>
            @endif
        </td>
        <td width="38%">
            <div>
                الفترة:
                @if ($dateFrom)من <b dir="ltr">{{ $dateFrom }}</b>@endif
                @if ($dateTo){{ $dateFrom ? 'إلى' : 'حتى' }} <b dir="ltr">{{ $dateTo }}</b>@endif
                @if (! $dateFrom && ! $dateTo)<b>كل الفترات</b>@endif
            </div>
            @if ($paymentStatus)<div>الفواتير: <b>{{ $paymentStatus }}</b></div>@endif
            <div class="muted">تاريخ الطباعة: <span dir="rtl">{{ $printedAt }}</span></div>
        </td>
    </tr>
</table>

<h2>ملخص الحساب{{ $dateFrom || $dateTo ? ' — كل الفترات' : '' }}</h2>
<table class="summary">
    @foreach ($lines as [$label, $sign, $amount])
        <tr>
            <td>{{ $label }}</td>
            <td class="sign">{{ $sign }}</td>
            <td class="amount">{{ $money($amount) }}</td>
            @if ($loop->first)
                <td class="net" rowspan="{{ count($lines) }}">
                    <div>صافي الرصيد</div>
                    <div style="font-size: 18pt; font-weight: bold; color: #4a3a9e;">{{ $money($summary['closing']) }} <span style="font-size: 11pt;">{{ $currency }}</span></div>
                    <div style="font-size: 11pt; font-weight: bold;">{{ $summary['side'] === 'owed' ? 'مستحق لنا' : 'لا يوجد دين' }}</div>
                </td>
            @endif
        </tr>
    @endforeach
</table>
@if ($summary['in_delivery']['count'])
    <div class="muted" style="margin-top: 1mm;">فواتير قيد التوصيل: {{ $summary['in_delivery']['count'] }} بقيمة {{ $money($summary['in_delivery']['amount']) }} {{ $currency }} — خارج الرصيد حتى التسليم</div>
@endif

<h2>سجل الحركات — {{ $tab }}</h2>
@if ($note)<div class="note">{{ $note }}</div>@endif
<table class="log">
    @yield('columns')
    @if ($hasOpening)
        <tr class="line">
            <td class="mid" colspan="{{ $labelSpan }}">رصيد أول المدة</td>
            @foreach ($figures as $column)<td class="num">{{ $column['opening'] }}</td>@endforeach
            <td></td>
        </tr>
    @endif
    @forelse ($rows as $row)
        @if ($loop->index && $loop->index % 150 === 0)
</table>{!! $split !!}<table class="log">
        @endif
        <tr @if ($row['memo']) class="memo" @endif>
            <td class="mid" width="5%">{{ $loop->iteration }}</td>
            @foreach ($columns as $i => $column)<td class="{{ $column['class'] }}" width="{{ $column['width'] }}%">{{ $row['cells'][$i] }}</td>@endforeach
        </tr>
    @empty
        <tr><td class="empty" colspan="{{ count($columns) + 1 }}">لا توجد حركات في هذه الفترة.</td></tr>
    @endforelse
    @if ($rows || $hasOpening)
        <tr class="line">
            <td class="mid" colspan="{{ $labelSpan }}">الإجمالي</td>
            @foreach ($figures as $column)<td class="num">{{ $column['total'] }}</td>@endforeach
            <td></td>
        </tr>
    @endif
</table>
</body>
</html>
