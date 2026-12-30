<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="UTF-8">
<style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #222; }
    .header { text-align: center; border-bottom: 2px solid #dc2626; padding-bottom: 10px; margin-bottom: 16px; }
    .header h1 { font-size: 18px; color: #991b1b; }
    .header p  { font-size: 11px; color: #555; }
    .summary-box { border: 1px solid #fecaca; border-radius: 4px; padding: 8px 14px; margin-bottom: 16px; display: inline-block; }
    .summary-box .label { font-size: 10px; color: #6b7280; }
    .summary-box .value { font-size: 15px; font-weight: bold; color: #b91c1c; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
    th { background: #f3f4f6; color: #374151; text-align: left; padding: 5px 8px; font-size: 10px; }
    th:last-child, td:last-child { text-align: right; }
    td { padding: 4px 8px; border-bottom: 1px solid #e5e7eb; font-size: 10px; }
    tr:nth-child(even) td { background: #fafafa; }
    tr.total-row td { font-weight: bold; background: #fee2e2; border-top: 2px solid #dc2626; }
    .footer { margin-top: 20px; font-size: 9px; color: #9ca3af; text-align: center; }
</style>
</head>
<body>

<div class="header">
    <h1>{{ $school?->name ?? 'ShulePay' }}</h1>
    <p>{{ __('pdf.reports.outstanding_debts.title') }}</p>
    <p>{{ __('pdf.generated', ['date' => now()->translatedFormat('d M Y H:i')]) }}</p>
</div>

@php
    $rows = $report['rows'] ?? [];
    $totalDebt = collect($rows)->sum('debt_cents');
@endphp

<div class="summary-box">
    <div class="label">{{ __('pdf.reports.outstanding_debts.total_outstanding', ['count' => count($rows)]) }}</div>
    <div class="value">TZS {{ number_format($totalDebt / 100, 2) }}</div>
</div>

<table>
    <thead>
        <tr>
            <th>{{ __('pdf.reports.outstanding_debts.student_name') }}</th>
            <th>{{ __('pdf.reports.outstanding_debts.class') }}</th>
            <th>{{ __('pdf.reports.outstanding_debts.guardian') }}</th>
            <th>{{ __('pdf.reports.outstanding_debts.phone') }}</th>
            <th>{{ __('pdf.reports.outstanding_debts.village_street') }}</th>
            <th>{{ __('pdf.reports.outstanding_debts.terms_unpaid') }}</th>
            <th>{{ __('pdf.reports.outstanding_debts.debt') }}</th>
        </tr>
    </thead>
    <tbody>
        @forelse($rows as $r)
        <tr>
            <td>{{ $r['student_name'] }}</td>
            <td>{{ $r['student_class'] }}</td>
            <td>{{ $r['guardian_name'] }}</td>
            <td>{{ $r['guardian_phone'] }}</td>
            <td>{{ $r['village_street'] }}</td>
            <td>{{ implode(', ', $r['terms'] ?? []) }}</td>
            <td>{{ number_format($r['debt_cents'] / 100, 2) }}</td>
        </tr>
        @empty
        <tr><td colspan="7" style="text-align:center; color:#6b7280;">{{ __('pdf.reports.outstanding_debts.none') }}</td></tr>
        @endforelse
    </tbody>
    @if(count($rows))
    <tfoot>
        <tr class="total-row">
            <td colspan="6">{{ __('pdf.reports.total') }}</td>
            <td>{{ number_format($totalDebt / 100, 2) }}</td>
        </tr>
    </tfoot>
    @endif
</table>

<div class="footer">{{ __('pdf.brand_footer') }}</div>
</body>
</html>
