{{-- The statements and notes as printed (PR 16): drawn from a version's payload by App\Services\Exports\StatementsPdf, which
     decides every figure and what is hidden; mPDF renders it. mPDF tags: htmlpageheader / htmlpagefooter, sethtmlpageheader,
     pagebreak, bookmark.
     2026-12-19: laid out as the office's issued statements («مؤسسة لؤلؤة الطب» 2022): cover, index, each statement on its own page
     under its centred heading with «ريال سعودي» under its years and the notes' sentence under it, the notes under their own
     heading on every page. Bookmarks mark where each part starts: the first pass reads them for the index's pages. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<style>
    body { font-family: xbriyaz; font-size: 11pt; direction: rtl; color: #000; }
    p { margin: 3pt 0; line-height: 1.6; text-align: justify; }
    p.heading { font-weight: bold; margin-top: 8pt; }
    p.item { padding-right: 14pt; }
    {{-- The centred heading of every page: the company, its legal form, the page's title, underlined as the office prints them. --}}
    .page-head { text-align: center; font-weight: bold; }
    .page-head div { margin-bottom: 3pt; }
    .page-head .u { text-decoration: underline; }
    .page-head.notes { border-bottom: 1.2px solid #000; padding-bottom: 3pt; }
    table.fs { width: 100%; border-collapse: collapse; margin: 4pt 0 6pt; }
    table.fs th { font-weight: bold; padding: 3pt 4pt; text-align: center; }
    table.fs th.unit { border-top: 1px solid #000; border-bottom: 1px solid #000; font-weight: bold; }
    table.fs th.date { border-bottom: 0; }
    table.fs td { padding: 2.5pt 4pt; vertical-align: top; }
    {{-- A statement fits its page, as the office's does: a little tighter than the notes. --}}
    table.statement { font-size: 10.5pt; }
    table.statement td { padding: 1.4pt 4pt; }
    table.statement tr.heading td { padding-top: 5pt; font-size: 11pt; }
    table.equity td, table.equity th { padding: 3pt 4pt; }
    td.num { text-align: center; direction: ltr; white-space: nowrap; }
    .amount-col { width: 32mm; }
    .note-col { width: 16mm; text-align: center; }
    td.note-no { text-align: center; }
    tr.unit td { font-weight: bold; border-bottom: 1px solid #000; }
    td.num-head { text-align: center; font-weight: bold; white-space: nowrap; }
    tr.heading td { font-weight: bold; padding-top: 8pt; font-size: 12pt; }
    tr.heading.first td { text-decoration: underline; }
    tr.total td { font-weight: bold; }
    tr.total td.num { border-top: 1px solid #000; border-bottom: 1px solid #000; }
    tr.grand td { font-weight: bold; }
    tr.grand td.num { border-top: 1px solid #000; border-bottom: 3px double #000; }
    tr.head td { font-weight: bold; border-bottom: 1px solid #000; }
    table.medium { font-size: 9pt; }
    table.wide { font-size: 7.5pt; }
    table.medium td, table.wide td { padding: 2pt 1.5pt; }
    table.medium td.num-head, table.wide td.num-head { white-space: normal; }
    .integral { text-align: center; font-weight: bold; text-decoration: underline; margin-top: 8pt; font-size: 10pt; }
    h3.note { font-size: 12pt; margin: 12pt 0 4pt; text-decoration: underline; }
    .missing { color: #c00000; }
    .flag { color: #b45f06; font-size: 8.5pt; }
    .bad { color: #c00000; font-size: 8.5pt; }
    .cover { text-align: center; padding-top: 75mm; font-weight: bold; font-size: 14pt; }
    .cover div { margin-bottom: 8pt; }
    .cover .u { text-decoration: underline; }
    .index-head { text-align: center; font-weight: bold; font-size: 14pt; padding-top: 30mm; }
    .index-head div { margin-bottom: 6pt; text-decoration: underline; }
    table.index { width: 80%; margin: 40mm auto 0; border-collapse: collapse; font-size: 12pt; }
    table.index td { padding: 5pt 4pt; }
    table.index th { font-weight: bold; text-decoration: underline; padding: 5pt 4pt 10pt; }
    .draft-mark { color: #c00000; font-size: 20pt; font-weight: bold; margin-top: 25mm; }
    .draft-title { color: #c00000; font-size: 18pt; font-weight: bold; text-align: center; }
    .draft-heading { font-weight: bold; font-size: 13pt; margin-top: 10pt; }
    div.draft { color: #c00000; font-weight: bold; text-align: center; font-size: 11pt; }
    .footer { text-align: center; font-size: 10pt; }
</style>
</head>
<body>
{{-- One heading per statement, and the notes' heading: the company, its legal form, the page's title. --}}
@foreach ($pages as $s)
<htmlpageheader name="h_{{ $s['key'] }}">
    <div class="page-head">
        @if ($draft)<div class="draft">{{ __('exports.draft.header', [], 'ar') }}</div>@endif
        <div class="u">{{ $company }}</div>
        <div class="u">( {{ $legalForm }} )</div>
        <div class="u">{{ $s['heading'] }}</div>
    </div>
</htmlpageheader>
@endforeach
<htmlpageheader name="h_notes">
    <div class="page-head notes">
        @if ($draft)<div class="draft">{{ __('exports.draft.header', [], 'ar') }}</div>@endif
        <div class="u">{{ $company }}</div>
        <div class="u">( {{ $legalForm }} )</div>
        <div>{{ $notesHeader }}</div>
    </div>
</htmlpageheader>
<htmlpagefooter name="pageno"><div class="footer">{PAGENO}</div></htmlpagefooter>

{{-- Cover --}}
<div class="cover">
    <div class="u">{{ $company }}</div>
    <div class="u">( {{ $legalForm }} )</div>
    <div>{{ $t('cover_statements') }}</div>
    <div>{{ $t('cover_period', ['date' => $periodEnd]) }}</div>
    <div class="u">{{ $t('cover_report') }}</div>
    @if ($draft)
        <div class="draft-mark">{{ __('exports.draft.mark', [], 'ar') }}</div>
        <div style="font-size: 11pt; font-weight: normal">{{ $version }}</div>
    @endif
</div>

{{-- A draft's own page: what it still lacks --}}
@if ($draft)
    <pagebreak />
    @foreach ($draftLines as [$text, $style])
        <div class="{{ $style === 'title' ? 'draft-title' : ($style === 'heading' ? 'draft-heading' : '') }}">{{ $text }}</div>
    @endforeach
@endif

{{-- Index --}}
<pagebreak />
<div class="index-head">
    <div>{{ $company }}</div>
    <div>( {{ $legalForm }} )</div>
    <div>" {{ $country }} "</div>
</div>
<table class="index">
    <tr><th style="text-align: right">{{ $t('index') }}</th><th style="text-align: left; width: 30mm">{{ $t('index_page') }}</th></tr>
    @foreach ($index as [$key, $label])
        <tr><td>{{ $label }}</td><td style="text-align: left; width: 30mm">{{ $indexPages[$key] ?? '-' }}</td></tr>
    @endforeach
</table>

{{-- The statements, each on its own page under its own heading, numbered from 1 --}}
@foreach ($pages as $i => $s)
    <pagebreak orientation="{{ $s['orientation'] }}" @if ($i === 0) resetpagenum="1" pagenumstyle="arabic-indic" @endif odd-header-name="html_h_{{ $s['key'] }}" odd-header-value="1" odd-footer-name="html_pageno" odd-footer-value="1" />
    <bookmark content="{{ $indexPages === [] ? $s['key'] : $s['title'] }}" />
    @if ($s['kind'] === 'equity')
        <table class="fs equity" data-statement="{{ $s['key'] }}" style="margin-top: 10mm">
            <thead>
            <tr><th></th>@foreach ($s['columns'] as $c)<th class="amount-col">{{ $c }}</th>@endforeach</tr>
            <tr><th></th>@foreach ($s['columns'] as $c)<th class="unit">{{ $unit }}</th>@endforeach</tr>
            </thead>
            @foreach ($s['years'] as $y => $year)
                @if (count($s['years']) > 1)<tr class="heading"><td colspan="{{ count($s['columns']) + 1 }}">{{ $year['title'] }}</td></tr>@endif
                @foreach ($year['rows'] as $r)
                    <tr class="{{ $r['total'] ? 'total' : '' }}">
                        <td>{{ $r['label'] }}</td>
                        @foreach ($r['cells'] as $c)<td class="num{{ $c['missing'] ? ' missing' : '' }}">{{ $c['text'] }}</td>@endforeach
                    </tr>
                @endforeach
            @endforeach
        </table>
    @else
        <table class="fs statement" data-statement="{{ $s['key'] }}">
            <thead>
            <tr>
                <th></th>
                @if ($s['notes'])<th class="note-col">{{ $t('col_note') }}</th>@endif
                <th class="amount-col date">{{ $currentLabel }}</th>
                @if ($comparative)<th class="amount-col date">{{ $comparativeLabel }}</th>@endif
            </tr>
            <tr>
                <th></th>
                @if ($s['notes'])<th></th>@endif
                <th class="unit">{{ $unit }}</th>
                @if ($comparative)<th class="unit">{{ $unit }}</th>@endif
            </tr>
            </thead>
            @php($firstHeading = true)
            @foreach ($s['rows'] as $k => $r)
                @if ($r['type'] === 'heading')
                    <tr class="heading{{ $firstHeading ? ' first' : '' }}"><td colspan="{{ 2 + ($s['notes'] ? 1 : 0) + ($comparative ? 1 : 0) }}">{{ $r['label'] }}</td></tr>
                    @php($firstHeading = false)
                @else
                    {{-- The statement's last total (total assets, total equity and liabilities, the year's result, the closing cash) double-ruled. --}}
                    @php($grand = $r['type'] === 'total' && (! isset($s['rows'][$k + 1]) || $s['rows'][$k + 1]['type'] === 'heading' && ! isset($s['rows'][$k + 2])
                        || in_array($r['key'], ['sofp.total_assets', 'sofp.total_equity_and_liabilities', 'is.net_profit', 'is.total_comprehensive_income', 'cf.closing_cash'], true)))
                    <tr class="{{ $r['type'] }}{{ $grand ? ' grand' : '' }}" data-line="{{ $r['key'] }}">
                        <td>{{ $r['label'] }}@if ($draft && $r['current']['pending']) <span class="flag">({{ $t('pending') }})</span>@endif @foreach ($r['checks'] as $c) <span class="bad">({{ $c }})</span>@endforeach</td>
                        @if ($s['notes'])<td class="note-no">{{ $r['note'] }}</td>@endif
                        <td class="num{{ $r['current']['missing'] ? ' missing' : '' }}">{{ $r['current']['text'] }}</td>
                        @if ($comparative)<td class="num{{ $r['comparative']['missing'] ? ' missing' : '' }}">{{ $r['comparative']['text'] }}</td>@endif
                    </tr>
                @endif
            @endforeach
        </table>
    @endif
    @if ($integral)<div class="integral">{{ $integral }}</div>@endif
@endforeach

{{-- The notes: under their own heading on every page, running on in portrait; a wide table's note on a landscape page of its own --}}
@foreach ($notes as $i => $n)
    @if ($i === 0)
        <pagebreak orientation="P" odd-header-name="html_h_notes" odd-header-value="1" odd-footer-name="html_pageno" odd-footer-value="1" />
        <bookmark content="{{ $indexPages === [] ? 'notes' : $t('notes') }}" />
    @elseif ($n['landscape'] || ($notes[$i - 1]['landscape'] ?? false))
        <pagebreak orientation="{{ $n['landscape'] ? 'L' : 'P' }}" odd-header-name="html_h_notes" odd-header-value="1" odd-footer-name="html_pageno" odd-footer-value="1" />
    @endif
    <h3 class="note" data-note="{{ $n['number'] }}">{{ $n['number'] }}- {{ $n['title'] }}</h3>
    @foreach ($n['blocks'] as $b)
        @if ($b['type'] === 'table')
            <table class="fs {{ $b['size'] }}">
                @foreach ($b['rows'] as $row)
                    <tr class="{{ $row['head'] ? 'head' : ($row['total'] ? 'total' : '') }}">
                        @foreach ($row['cells'] as $c)
                            <td class="{{ $c['num'] ? ($c['amount'] ? 'num' : 'num-head') : '' }}{{ ($c['missing'] ?? false) ? ' missing' : '' }}"@if ($c['num']) style="width: {{ $b['amountWidth'] }}mm"@endif>{{ $c['text'] }}</td>
                        @endforeach
                    </tr>
                    {{-- Under a heading of years, the currency under each, as the office prints its notes. --}}
                    @if ($row['head'] && collect($row['cells'])->contains(fn ($c) => $c['num'] && ! $c['amount'] && preg_match('/\d{4}/', $c['text'])))
                        <tr class="unit">@foreach ($row['cells'] as $c)<td class="{{ $c['num'] ? 'num-head' : '' }}"@if ($c['num']) style="width: {{ $b['amountWidth'] }}mm"@endif>{{ $c['num'] ? $unit : '' }}</td>@endforeach</tr>
                    @endif
                @endforeach
            </table>
        @else
            <p class="{{ $b['style'] }}">{{ $b['number'] ? $b['number'].' ' : '' }}@foreach ($b['lines'] as $k => $line)@if ($k > 0)<br>@endif{{ $line }}@endforeach</p>
        @endif
    @endforeach
@endforeach
</body>
</html>
