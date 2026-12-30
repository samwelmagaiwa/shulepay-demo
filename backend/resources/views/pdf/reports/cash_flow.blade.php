<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="UTF-8">
<style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #222; }
    .header { text-align: center; border-bottom: 2px solid #0369a1; padding-bottom: 10px; margin-bottom: 20px; }
    .header h1 { font-size: 18px; color: #075985; }
    .header p  { font-size: 11px; color: #555; }
    .statement { max-width: 560px; margin: 0 auto; }
    .section-title {
        font-size: 12px; font-weight: bold; color: #fff;
        background: #075985; padding: 6px 10px; margin: 16px 0 0;
        border-radius: 3px 3px 0 0;
    }
    table { width: 100%; border-collapse: collapse; border: 1px solid #e0f2fe; margin-bottom: 0; }
    tr td { padding: 5px 10px; border-bottom: 1px solid #e0f2fe; font-size: 10px; }
    tr td:last-child { text-align: right; }
    tr.subtotal td { font-weight: bold; background: #f0f9ff; }
    tr.net-change td { font-size: 14px; font-weight: bold; }
    tr.net-change.positive td { background: #d1fae5; color: #065f46; }
    tr.net-change.negative td { background: #fee2e2; color: #991b1b; }
    .footer { margin-top: 30px; font-size: 9px; color: #9ca3af; text-align: center; }
</style>
</head>
<body>

<div class="header">
    <h1>{{ $school?->name ?? 'ShulePay' }}</h1>
    <p>{{ __('pdf.reports.cash_flow.title') }}</p>
    <p>{{ __('pdf.reports.cash_flow.period', ['from' => $report['period']['from'], 'to' => $report['period']['to']]) }}</p>
    <p>{{ __('pdf.generated', ['date' => now()->translatedFormat('d M Y H:i')]) }}</p>
</div>

<div class="statement">
    {{-- OPERATING ACTIVITIES --}}
    <div class="section-title">{{ __('pdf.reports.cash_flow.operating') }}</div>
    <table>
        <tr>
            <td>{{ __('pdf.reports.cash_flow.fee_collections') }}</td>
            <td>TZS {{ number_format($report['operating']['fee_collections'] / 100, 2) }}</td>
        </tr>
        <tr>
            <td>{{ __('pdf.reports.cash_flow.expense_payments') }}</td>
            <td>({{ number_format($report['operating']['expense_payments'] / 100, 2) }})</td>
        </tr>
        <tr>
            <td>{{ __('pdf.reports.cash_flow.payroll_payments') }}</td>
            <td>({{ number_format($report['operating']['payroll_payments'] / 100, 2) }})</td>
        </tr>
        <tr>
            <td>{{ __('pdf.reports.cash_flow.supplier_payments') }}</td>
            <td>({{ number_format($report['operating']['supplier_payments'] / 100, 2) }})</td>
        </tr>
        <tr class="subtotal">
            <td>{{ __('pdf.reports.cash_flow.net_operating') }}</td>
            <td>TZS {{ number_format($report['operating']['net'] / 100, 2) }}</td>
        </tr>
    </table>

    {{-- INVESTING ACTIVITIES --}}
    <div class="section-title">{{ __('pdf.reports.cash_flow.investing') }}</div>
    <table>
        <tr>
            <td>{{ __('pdf.reports.cash_flow.asset_purchases') }}</td>
            <td>({{ number_format($report['investing']['asset_purchases'] / 100, 2) }})</td>
        </tr>
        <tr class="subtotal">
            <td>{{ __('pdf.reports.cash_flow.net_investing') }}</td>
            <td>TZS {{ number_format($report['investing']['net'] / 100, 2) }}</td>
        </tr>
    </table>

    {{-- NET CHANGE --}}
    <table style="margin-top: 16px;">
        @php $net = $report['net_change_cents']; @endphp
        <tr class="net-change {{ $net >= 0 ? 'positive' : 'negative' }}">
            <td>{{ $net >= 0 ? __('pdf.reports.cash_flow.net_increase') : __('pdf.reports.cash_flow.net_decrease') }}</td>
            <td>TZS {{ number_format(abs($net) / 100, 2) }}</td>
        </tr>
    </table>
</div>

<div class="footer">{{ __('pdf.brand_footer') }}</div>
</body>
</html>
