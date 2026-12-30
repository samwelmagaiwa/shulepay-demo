{{-- Monthly Payroll Summary — A4 Landscape --}}
@php
    $m = fn ($cents) => 'TZS ' . number_format(((int)$cents) / 100, 0, '.', ',');
    $period = \Illuminate\Support\Carbon::create($year, $month, 1)->translatedFormat('F Y');
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<style>
  body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #1a1a1a; margin: 0; padding: 16px; }
  .school { font-size: 14px; font-weight: bold; color: #1a4d2e; }
  .subtitle { font-size: 9px; color: #666; }
  h2 { font-size: 12px; margin: 0; color: #1a4d2e; }
  table { width: 100%; border-collapse: collapse; margin-top: 10px; }
  th { background: #1a4d2e; color: #fff; padding: 5px 7px; text-align: left; font-size: 8.5px; white-space: nowrap; }
  td { padding: 5px 7px; border-bottom: 1px solid #e0e0e0; white-space: nowrap; }
  tr:nth-child(even) td { background: #f5f9f5; }
  .right { text-align: right; }
  .total-row td { font-weight: bold; background: #d4edda !important; border-top: 2px solid #1a4d2e; }
  .section-box { border: 1px solid #c8e6c9; border-radius: 4px; padding: 8px 12px; margin-top: 12px; }
  .stat-label { color: #666; font-size: 8.5px; }
  .stat-value { font-weight: bold; font-size: 11px; color: #1a4d2e; }
  .footer { margin-top: 14px; font-size: 8px; color: #999; text-align: center; border-top: 1px solid #ddd; padding-top: 6px; }
</style>
</head>
<body>

<table style="width:100%; border-collapse:collapse; margin-top:0;">
  <tr>
    <td style="width:70%">
      <div class="school">{{ $school?->name ?? 'School' }}</div>
      <div class="subtitle">{{ __('pdf.payroll_summary.subtitle', ['period' => $period]) }}</div>
    </td>
    <td style="width:30%; text-align:right; vertical-align:top">
      <h2>{{ __('pdf.payroll_summary.title') }}</h2>
      <div class="subtitle">{{ __('pdf.payroll_summary.generated', ['date' => now()->translatedFormat('d M Y H:i')]) }}</div>
    </td>
  </tr>
</table>

<hr style="border:none; border-top:2px solid #1a4d2e; margin:8px 0;">

{{-- Summary stats --}}
<table style="width:100%; border-collapse:collapse; margin-top:0;" class="section-box">
  <tr>
    <td style="width:16%; text-align:center; border-right:1px solid #c8e6c9;">
      <div class="stat-label">{{ __('pdf.payroll_summary.total_employees') }}</div>
      <div class="stat-value">{{ $entries->count() }}</div>
    </td>
    <td style="width:16%; text-align:center; border-right:1px solid #c8e6c9;">
      <div class="stat-label">{{ __('pdf.payroll_summary.total_gross') }}</div>
      <div class="stat-value" style="font-size:9px;">{{ $m($totals['gross']) }}</div>
    </td>
    <td style="width:16%; text-align:center; border-right:1px solid #c8e6c9;">
      <div class="stat-label">{{ __('pdf.payroll_summary.total_paye') }}</div>
      <div class="stat-value" style="font-size:9px; color:#c62828;">{{ $m($totals['paye']) }}</div>
    </td>
    <td style="width:16%; text-align:center; border-right:1px solid #c8e6c9;">
      <div class="stat-label">{{ __('pdf.payroll_summary.nssf_combined') }}</div>
      <div class="stat-value" style="font-size:9px; color:#c62828;">{{ $m($totals['nssf_employee'] + $totals['nssf_employer']) }}</div>
    </td>
    <td style="width:16%; text-align:center; border-right:1px solid #c8e6c9;">
      <div class="stat-label">{{ __('pdf.payroll_summary.total_net') }}</div>
      <div class="stat-value" style="font-size:9px;">{{ $m($totals['net']) }}</div>
    </td>
    <td style="width:20%; text-align:center;">
      <div class="stat-label">{{ __('pdf.payroll_summary.total_employer_cost') }}</div>
      <div class="stat-value" style="font-size:9px;">{{ $m($totals['gross'] + $totals['nssf_employer'] + $totals['wcf'] + $totals['sdl']) }}</div>
    </td>
  </tr>
</table>

{{-- Detail table --}}
<table>
  <thead>
    <tr>
      <th>#</th>
      <th>{{ __('pdf.payroll.staff_no') }}</th>
      <th>{{ __('pdf.payroll.name') }}</th>
      <th class="right">{{ __('pdf.payroll.basic') }}</th>
      <th class="right">{{ __('pdf.payroll.allowances_short') }}</th>
      <th class="right">{{ __('pdf.payroll.gross') }}</th>
      <th class="right">{{ __('pdf.payroll.paye') }}</th>
      <th class="right">{{ __('pdf.payroll.nssf_employee_short') }}</th>
      <th class="right">{{ __('pdf.payroll.total_deductions_short') }}</th>
      <th class="right">{{ __('pdf.payroll.net_pay') }}</th>
      <th class="right">{{ __('pdf.payroll.nssf_employer_short') }}</th>
      <th class="right">WCF</th>
      <th class="right">SDL</th>
      <th>{{ __('pdf.payroll.status') }}</th>
    </tr>
  </thead>
  <tbody>
    @foreach ($entries as $i => $e)
    @php
      $eGross = $e->getRawOriginal('basic_salary_cents') + $e->getRawOriginal('allowances_cents');
    @endphp
    <tr>
      <td>{{ $i + 1 }}</td>
      <td>{{ $e->employee->staff_number }}</td>
      <td>{{ $e->employee->full_name }}</td>
      <td class="right">{{ $m($e->getRawOriginal('basic_salary_cents')) }}</td>
      <td class="right">{{ $m($e->getRawOriginal('allowances_cents')) }}</td>
      <td class="right">{{ $m($eGross) }}</td>
      <td class="right">{{ $m($e->getRawOriginal('paye_cents') ?? 0) }}</td>
      <td class="right">{{ $m($e->getRawOriginal('nssf_employee_cents') ?? 0) }}</td>
      <td class="right">{{ $m($e->getRawOriginal('deductions_cents')) }}</td>
      <td class="right"><strong>{{ $m($e->getRawOriginal('net_salary_cents')) }}</strong></td>
      <td class="right">{{ $m($e->getRawOriginal('nssf_employer_cents') ?? 0) }}</td>
      <td class="right">{{ $m($e->getRawOriginal('wcf_cents') ?? 0) }}</td>
      <td class="right">{{ $m($e->getRawOriginal('sdl_cents') ?? 0) }}</td>
      <td>{{ \App\Support\Trans::value('payroll.status_values', $e->status) }}</td>
    </tr>
    @endforeach
    <tr class="total-row">
      <td colspan="3">{{ __('pdf.payroll_summary.totals') }}</td>
      <td class="right">{{ $m($totals['basic']) }}</td>
      <td class="right">{{ $m($totals['allowances']) }}</td>
      <td class="right">{{ $m($totals['gross']) }}</td>
      <td class="right">{{ $m($totals['paye']) }}</td>
      <td class="right">{{ $m($totals['nssf_employee']) }}</td>
      <td class="right">{{ $m($totals['deductions']) }}</td>
      <td class="right">{{ $m($totals['net']) }}</td>
      <td class="right">{{ $m($totals['nssf_employer']) }}</td>
      <td class="right">{{ $m($totals['wcf']) }}</td>
      <td class="right">{{ $m($totals['sdl']) }}</td>
      <td></td>
    </tr>
  </tbody>
</table>

{{-- Statutory remittance summary --}}
<div style="margin-top:14px;">
  <h2 style="font-size:11px;">{{ __('pdf.payroll_summary.remittance_summary') }}</h2>
  <table style="width:50%;">
    <tr><th>{{ __('pdf.payroll_summary.authority') }}</th><th class="right">{{ __('pdf.payroll_summary.amount_due') }}</th></tr>
    <tr><td>{{ __('pdf.payroll_summary.tra_paye') }}</td><td class="right">{{ $m($totals['paye']) }}</td></tr>
    <tr><td>{{ __('pdf.payroll_summary.nssf_line', ['employee' => number_format($rates['nssf_employee_pct'] ?? 10, 1), 'employer' => number_format($rates['nssf_employer_pct'] ?? 10, 1)]) }}</td><td class="right">{{ $m($totals['nssf_employee'] + $totals['nssf_employer']) }}</td></tr>
    <tr><td>{{ __('pdf.payroll_summary.wcf_line', ['rate' => number_format($rates['wcf_pct'] ?? 0.5, 2)]) }}</td><td class="right">{{ $m($totals['wcf']) }}</td></tr>
    <tr><td>{{ __('pdf.payroll_summary.sdl_line', ['rate' => number_format($rates['sdl_pct'] ?? 4.5, 2)]) }}</td><td class="right">{{ $m($totals['sdl']) }}</td></tr>
    <tr class="total-row"><td>{{ __('pdf.payroll_summary.total_remittances') }}</td><td class="right">{{ $m($totals['paye'] + $totals['nssf_employee'] + $totals['nssf_employer'] + $totals['wcf'] + $totals['sdl']) }}</td></tr>
  </table>
</div>

<div class="footer">
  {{ __('pdf.payroll_summary.footer', ['period' => $period, 'date' => now()->translatedFormat('d M Y H:i')]) }}
</div>
</body>
</html>
