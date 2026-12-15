{{--
    تقرير المبيعات على A4 بالعرض. الصفحة الأولى: الترويسة والملخص وجدول الأنواع، ثم جدول العملاء. الفواتير تبدأ
    صفحة جديدة.

    الجدولان الطويلان أجزاء بعرض واحد يفصلها $split كل $perTable صفاً كي لا تستهلك آلافها الذاكرة، ورؤوس أعمدتهما
    في الصفحات التالية هي ترويسة الصفحة: customers ثم invoices من أول صفحة للفواتير.
--}}
@php
    // الدالة نفسها التي في customer-statement.blade.php: يعمل mPDF بما يجده داخل النص، رقم الصفحة مكان {nb}
    // و{PAGENO}، وتحميل ملف أو رابط بعد @import. الوسم الفارغ بعد العلامة يُبقي النص كما كُتب. وتُحذف المحارف التي
    // لا حرف لها، فمنها ما يوقعه في حلقة بلا نهاية.
    $typed = fn (?string $text) => new \Illuminate\Support\HtmlString(str_replace(
        ['{', '@'],
        ['{<span></span>', '@<span></span>'],
        e(preg_replace('/[\p{Cc}\p{Cn}\p{Co}]/u', '', (string) $text))
    ));
    $days = \App\Services\SalesReportService::days($period['days']);
    // التاريخ داخل نص عربي يُعرض بلا dir="ltr" مقلوباً: 15-12-2026 بدل 2026-12-15.
    $period = new \Illuminate\Support\HtmlString("من <span dir=\"ltr\">{$period['from']}</span> إلى <span dir=\"ltr\">{$period['to']}</span>");
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 23mm 8mm 14mm; margin-header: 8mm; margin-footer: 6mm; header: html_customers; footer: html_pages; }
    @page :first { margin-top: 10mm; header: _blank; }
    @page invoices { margin: 23mm 8mm 14mm; margin-header: 8mm; margin-footer: 6mm; header: html_invoicesMore; footer: html_pages; }
    /* أول صفحة للفواتير بعنوانها، وما بعدها «— تابع» كجدول العملاء */
    @page invoices :first { header: html_invoices; }
    body { font-family: xbriyaz; font-size: 9pt; color: #1a1a2e; }
    table { width: 100%; border-collapse: collapse; }
    td, th { vertical-align: middle; }
    .muted { color: #64607d; }

    .store { font-size: 17pt; font-weight: bold; color: #1f2544; }
    .title { width: 30%; text-align: center; background: #ece9f8; color: #4a3a9e; font-size: 16pt; font-weight: bold; padding: 2.5mm; }
    .rule { border-top: 0.7mm solid #624fc6; height: 2mm; font-size: 1pt; }

    .about td { background: #faf9fe; border: 0.2mm solid #d9d5ec; padding: 1.6mm 3mm; }
    .about .label { width: 12%; color: #64607d; }

    h2 { font-size: 11.5pt; color: #4a3a9e; margin: 4mm 0 1.5mm; }
    .running { font-size: 10pt; font-weight: bold; color: #4a3a9e; padding-bottom: 1mm; }

    .figures td { border: 0.2mm solid #d9d5ec; padding: 1.6mm 2mm; text-align: center; width: 25%; }
    .figures .label { color: #64607d; font-size: 8.5pt; }
    .figures .value { font-size: 12.5pt; font-weight: bold; direction: ltr; }
    .figures .net { background: #f1eff9; border: 0.4mm solid #624fc6; }
    .figures .net .value { color: #4a3a9e; }
    .note { margin-top: 1mm; }

    .grid th { background: #ece9f8; color: #1f2544; border: 0.2mm solid #c9c3e6; height: 7mm; padding: 0 1mm; font-size: 8.5pt; }
    .grid td { border: 0.2mm solid #d9d5ec; padding: 1.2mm 1mm; font-size: 8.5pt; }
    .grid .num { direction: ltr; text-align: right; }
    .grid .ref { direction: ltr; text-align: center; }
    /* التاريخ والساعة وص أو م: من اليمين، فيُقرأ التاريخ ثم الساعة ثم ص أو م */
    .grid .when { direction: rtl; text-align: center; }
    .grid .mid { text-align: center; }
    .grid .memo td { background: #f6f5f9; color: #64607d; }
    .grid .line td { background: #f1eff9; font-weight: bold; }
    .types { width: 70%; }
    .empty { padding: 6mm; text-align: center; color: #64607d; border: 0.2mm solid #d9d5ec; margin-top: 4mm; }
</style>
</head>
<body>
@section('customerColumns')
<tr>
    <th width="4%">ت</th>
    @foreach ($customerColumns as [$title, $width])<th width="{{ $width }}%">{{ $title }}</th>@endforeach
</tr>
@endsection
@section('invoiceColumns')
<tr>
    <th width="4%">ت</th>
    @foreach ($invoiceColumns as [$title, $width])<th width="{{ $width }}%">{{ $title }}</th>@endforeach
</tr>
@endsection
<htmlpageheader name="customers"><div class="running">حسب العميل — تابع</div><table class="grid">@yield('customerColumns')</table></htmlpageheader>
<htmlpageheader name="invoices"><div class="running">الفواتير ({{ number_format(count($invoices)) }})</div><table class="grid">@yield('invoiceColumns')</table></htmlpageheader>
<htmlpageheader name="invoicesMore"><div class="running">الفواتير ({{ number_format(count($invoices)) }}) — تابع</div><table class="grid">@yield('invoiceColumns')</table></htmlpageheader>
<htmlpagefooter name="pages">
    <table style="font-size: 8pt; color: #64607d;">
        <tr>
            <td>تقرير المبيعات {{ $period }}</td>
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
        <td class="title">تقرير المبيعات</td>
    </tr>
</table>
<div class="rule"></div>

<table class="about">
    <tr>
        <td class="label">الفترة</td>
        <td><b>{{ $period }}</b> <span class="muted">— مدتها {{ $days }}</span></td>
        <td class="label">أُنشئ في</td>
        <td><span dir="rtl">{{ $printedAt }}</span></td>
    </tr>
    <tr>
        <td class="label">الفلاتر</td>
        <td>
            @forelse ($filters as [$label, $value]){{ $loop->first ? '' : ' · ' }}{{ $label }}: <b>{{ $typed($value) }}</b>@empty كل المبيعات @endforelse
        </td>
        <td class="label">المستخدم</td>
        <td>{{ $typed($userName) }}</td>
    </tr>
</table>

<h2>الملخص</h2>
<table class="figures">
    @foreach (array_chunk($figures, 4) as $row)
        <tr>
            @foreach ($row as [$label, $value, $unit])
                <td @if ($label === 'صافي المبيعات') class="net" @endif>
                    <div class="label">{{ $label }}</div>
                    <div class="value">{{ $value }} @if ($unit)<span style="font-size: 8.5pt;">{{ $unit }}</span>@endif</div>
                </td>
            @endforeach
        </tr>
    @endforeach
</table>
@foreach ($notes as $note)<div class="note muted">{{ $note }}</div>@endforeach

<h2>حسب نوع البيع</h2>
<table class="grid types">
    <tr><th width="20%">النوع</th><th width="20%">الفواتير</th><th width="20%">الصافي</th><th width="20%">المقبوض</th><th width="20%">المتبقي</th></tr>
    @foreach ($types['rows'] as $cells)
        <tr>@foreach ($cells as $i => $cell)<td class="{{ $i ? 'num' : 'mid' }}">{{ $cell }}</td>@endforeach</tr>
    @endforeach
    <tr class="line">@foreach ($types['total'] as $i => $cell)<td class="{{ $i ? 'num' : 'mid' }}">{{ $cell }}</td>@endforeach</tr>
</table>

@if ($customers)
    <h2>حسب العميل</h2>
    <table class="grid">
        @yield('customerColumns')
        @foreach ($customers as $row)
            @if ($loop->index && $loop->index % $perTable === 0)
    </table>{!! $split !!}<table class="grid">
            @endif
            <tr @if ($row['memo']) class="memo" @endif>
                <td class="mid" width="4%">{{ $loop->iteration }}</td>
                @foreach ($customerColumns as $i => [$title, $width, $class])<td class="{{ $class }}" width="{{ $width }}%">{{ $typed($row['cells'][$i]) }}</td>@endforeach
            </tr>
        @endforeach
        <tr class="line">
            <td class="mid" colspan="4">الإجمالي</td>
            @foreach ($customerTotal as $cell)<td class="num">{{ $cell }}</td>@endforeach
            <td></td>
        </tr>
    </table>
@endif

@if ($invoices)
    <pagebreak page-selector="invoices" />
    <table class="grid">
        @foreach ($invoices as $row)
            @if ($loop->index && $loop->index % $perTable === 0)
    </table>{!! $split !!}<table class="grid">
            @endif
            <tr>
                <td class="mid" width="4%">{{ $loop->iteration }}</td>
                @foreach ($invoiceColumns as $i => [$title, $width, $class])<td class="{{ $class }}" width="{{ $width }}%">{{ $typed($row['cells'][$i]) }}</td>@endforeach
            </tr>
        @endforeach
        <tr class="line">
            <td class="mid" colspan="5">الإجمالي</td>
            @foreach ($invoiceTotal as $cell)<td class="num">{{ $cell }}</td>@endforeach
            <td colspan="2"></td>
        </tr>
    </table>
@else
    <div class="empty">لا توجد مبيعات بهذه الفلاتر في هذه الفترة.</div>
@endif
</body>
</html>
