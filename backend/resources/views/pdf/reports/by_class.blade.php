<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="UTF-8">
<style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #222; }
    .header { text-align: center; border-bottom: 2px solid #1d4ed8; padding-bottom: 10px; margin-bottom: 16px; }
    .header h1 { font-size: 18px; color: #1e3a8a; }
    .header p  { font-size: 11px; color: #555; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
    th { background: #f3f4f6; color: #374151; text-align: left; padding: 5px 8px; font-size: 10px; }
    th:not(:first-child), td:not(:first-child) { text-align: right; }
    td { padding: 4px 8px; border-bottom: 1px solid #e5e7eb; font-size: 10px; }
    tr:nth-child(even) td { background: #fafafa; }
    tr.total-row td { font-weight: bold; background: #dbeafe; border-top: 2px solid #1d4ed8; }
    .footer { margin-top: 20px; font-size: 9px; color: #9ca3af; text-align: center; }
</style>
</head>
<body>

<div class="header">
    <h1>{{ $school?->name ?? 'ShulePay' }}</h1>
    <p>{{ __('pdf.reports.by_class.title') }}</p>
    <p>{{ __('pdf.generated', ['date' => now()->translatedFormat('d M Y H:i')]) }}</p>
</div>

@php
    $rows = $report['rows'] ?? [];
    $totalStudents = collect($rows)->sum('student_count');
    $totalBilled = collect($rows)->sum('total_billed_cents');
    $totalCollected = collect($rows)->sum('total_collected_cents');
    $totalOutstanding = collect($rows)->sum('total_outstanding_cents');
@endphp

<table>
    <thead>
        <tr>
            <th>{{ __('pdf.reports.by_class.class') }}</th>
            <th>{{ __('pdf.reports.by_class.students') }}</th>
            <th>{{ __('pdf.reports.by_class.billed') }}</th>
            <th>{{ __('pdf.reports.by_class.collected') }}</th>
            <th>{{ __('pdf.reports.by_class.outstanding') }}</th>
            <th>{{ __('pdf.reports.by_class.paid') }}</th>
            <th>{{ __('pdf.reports.by_class.partial') }}</th>
            <th>{{ __('pdf.reports.by_class.unpaid') }}</th>
        </tr>
    </thead>
    <tbody>
        @forelse($rows as $r)
        <tr>
            <td>{{ $r['class_name'] }}</td>
            <td>{{ $r['student_count'] }}</td>
            <td>{{ number_format($r['total_billed_cents'] / 100, 2) }}</td>
            <td>{{ number_format($r['total_collected_cents'] / 100, 2) }}</td>
            <td>{{ number_format($r['total_outstanding_cents'] / 100, 2) }}</td>
            <td>{{ $r['paid_count'] }}</td>
            <td>{{ $r['partial_count'] }}</td>
            <td>{{ $r['unpaid_count'] }}</td>
        </tr>
        @empty
        <tr><td colspan="8" style="text-align:center; color:#6b7280;">{{ __('pdf.reports.no_data') }}</td></tr>
        @endforelse
    </tbody>
    @if(count($rows))
    <tfoot>
        <tr class="total-row">
            <td>{{ __('pdf.reports.total') }}</td>
            <td>{{ $totalStudents }}</td>
            <td>{{ number_format($totalBilled / 100, 2) }}</td>
            <td>{{ number_format($totalCollected / 100, 2) }}</td>
            <td>{{ number_format($totalOutstanding / 100, 2) }}</td>
            <td colspan="3"></td>
        </tr>
    </tfoot>
    @endif
</table>

<div class="footer">{{ __('pdf.brand_footer') }}</div>
</body>
</html>
