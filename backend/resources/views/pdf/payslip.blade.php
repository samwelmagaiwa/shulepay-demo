{{-- Payslip PDF — A4. DomPDF: use tables not flexbox. --}}
@php
    $m = fn ($cents) => 'TZS ' . number_format(((int)$cents) / 100, 0, '.', ',');
    $period = \Illuminate\Support\Carbon::create($payroll->year, $payroll->month, 1)->translatedFormat('F Y');
    $gross  = $payroll->getRawOriginal('basic_salary_cents') + $payroll->getRawOriginal('allowances_cents');
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<style>
  body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1a1a1a; margin: 0; padding: 20px; }
  h1 { font-size: 16px; margin: 0; }
  .school { font-size: 13px; font-weight: bold; color: #1a4d2e; }
  .subtitle { font-size: 10px; color: #666; }
  .period-badge { background: #1a4d2e; color: #fff; padding: 4px 12px; border-radius: 4px; font-size: 11px; }
  table.layout { width: 100%; border-collapse: collapse; }
  table.data { width: 100%; border-collapse: collapse; margin-top: 8px; }
  table.data th { background: #1a4d2e; color: #fff; padding: 6px 10px; text-align: left; font-size: 10px; }
  table.data td { padding: 6px 10px; border-bottom: 1px solid #e8e8e8; }
  table.data tr:nth-child(even) td { background: #f7f9f7; }
  .section-title { font-weight: bold; font-size: 11px; color: #1a4d2e; margin-top: 14px; margin-bottom: 4px; border-bottom: 2px solid #1a4d2e; padding-bottom: 3px; }
  .total-row td { font-weight: bold; background: #e8f4ee !important; }
  .net-row td { font-weight: bold; font-size: 13px; background: #1a4d2e !important; color: #fff !important; }
  .right { text-align: right; }
  .stamp { border: 2px solid #1a4d2e; border-radius: 50%; width: 80px; height: 80px; text-align: center; color: #1a4d2e; font-size: 9px; font-weight: bold; padding-top: 28px; margin: auto; }
  .footer { margin-top: 30px; font-size: 9px; color: #999; text-align: center; border-top: 1px solid #ddd; padding-top: 8px; }
</style>
</head>
<body>

{{-- Header --}}
<table class="layout">
  <tr>
    <td style="width:70%">
      <div class="school">{{ $school?->name ?? 'School' }}</div>
      <div class="subtitle">{{ __('pdf.payslip.department_line') }}</div>
    </td>
    <td style="width:30%; text-align:right; vertical-align:top">
      <span class="period-badge">{{ $period }}</span>
      <div class="subtitle" style="margin-top:4px;">{{ __('pdf.payslip.title') }}</div>
    </td>
  </tr>
</table>

<hr style="border:none; border-top:2px solid #1a4d2e; margin:10px 0;">

{{-- Employee details --}}
<div class="section-title">{{ __('pdf.payslip.employee_details') }}</div>
<table class="layout">
  <tr>
    <td style="width:50%">
      <table style="width:100%">
        <tr><td style="color:#666; width:40%">{{ __('pdf.payroll.name') }}</td><td><strong>{{ $payroll->employee->full_name }}</strong></td></tr>
        <tr><td style="color:#666">{{ __('pdf.payroll.staff_no') }}</td><td>{{ $payroll->employee->staff_number }}</td></tr>
        <tr><td style="color:#666">{{ __('pdf.payroll.department') }}</td><td>{{ $payroll->employee->department ?? '—' }}</td></tr>
      </table>
    </td>
    <td style="width:50%">
      <table style="width:100%">
        <tr><td style="color:#666; width:40%">{{ __('pdf.payroll.role') }}</td><td>{{ $payroll->employee->role ?? '—' }}</td></tr>
        <tr><td style="color:#666">{{ __('pdf.payslip.pay_method') }}</td><td>{{ \App\Support\Trans::value('payroll.method_values', $payroll->payment_method) }}</td></tr>
        <tr><td style="color:#666">{{ __('pdf.payslip.pay_date') }}</td><td>{{ $payroll->payment_date?->translatedFormat('d M Y') ?? __('pdf.payslip.pending') }}</td></tr>
      </table>
    </td>
  </tr>
</table>

{{-- Earnings --}}
<div class="section-title">{{ __('pdf.payslip.earnings') }}</div>
<table class="data">
  <tr><th>{{ __('pdf.payslip.description') }}</th><th class="right">{{ __('pdf.payslip.amount') }}</th></tr>
  <tr><td>{{ __('pdf.payslip.basic_salary') }}</td><td class="right">{{ $m($payroll->getRawOriginal('basic_salary_cents')) }}</td></tr>
  @if($payroll->getRawOriginal('allowances_cents') > 0)
  <tr><td>{{ __('pdf.payslip.allowances') }}</td><td class="right">{{ $m($payroll->getRawOriginal('allowances_cents')) }}</td></tr>
  @endif
  <tr class="total-row"><td>{{ __('pdf.payslip.gross_salary') }}</td><td class="right">{{ $m($gross) }}</td></tr>
</table>

{{-- Statutory Deductions (Employee) --}}
<div class="section-title">{{ __('pdf.payslip.statutory_deductions') }}</div>
<table class="data">
  <tr><th>{{ __('pdf.payslip.description') }}</th><th class="right">{{ __('pdf.payslip.rate') }}</th><th class="right">{{ __('pdf.payslip.amount') }}</th></tr>
  <tr>
    <td>{{ __('pdf.payslip.paye') }}</td>
    <td class="right">{{ __('pdf.payslip.graduated') }}</td>
    <td class="right">{{ $m($payroll->getRawOriginal('paye_cents') ?? 0) }}</td>
  </tr>
  <tr>
    <td>{{ __('pdf.payslip.nssf_employee') }}</td>
    <td class="right">{{ number_format($rates['nssf_employee_pct'] ?? 10, 1) }}%</td>
    <td class="right">{{ $m($payroll->getRawOriginal('nssf_employee_cents') ?? 0) }}</td>
  </tr>
  <tr class="total-row">
    <td colspan="2">{{ __('pdf.payslip.total_employee_deductions') }}</td>
    <td class="right">{{ $m($payroll->getRawOriginal('deductions_cents')) }}</td>
  </tr>
</table>

{{-- Net Pay --}}
<table class="data" style="margin-top:10px;">
  <tr class="net-row">
    <td>{{ __('pdf.payslip.net_pay') }}</td>
    <td class="right">{{ $m($payroll->getRawOriginal('net_salary_cents')) }}</td>
  </tr>
</table>

{{-- Employer costs (informational) --}}
<div class="section-title" style="margin-top:14px;">{{ __('pdf.payslip.employer_contributions') }}</div>
<table class="data">
  <tr><th>{{ __('pdf.payslip.description') }}</th><th class="right">{{ __('pdf.payslip.rate') }}</th><th class="right">{{ __('pdf.payslip.amount') }}</th></tr>
  <tr>
    <td>{{ __('pdf.payslip.nssf_employer') }}</td>
    <td class="right">{{ number_format($rates['nssf_employer_pct'] ?? 10, 1) }}%</td>
    <td class="right">{{ $m($payroll->getRawOriginal('nssf_employer_cents') ?? 0) }}</td>
  </tr>
  <tr>
    <td>{{ __('pdf.payslip.wcf') }}</td>
    <td class="right">{{ number_format($rates['wcf_pct'] ?? 0.5, 2) }}%</td>
    <td class="right">{{ $m($payroll->getRawOriginal('wcf_cents') ?? 0) }}</td>
  </tr>
  <tr>
    <td>{{ __('pdf.payslip.sdl') }}</td>
    <td class="right">{{ number_format($rates['sdl_pct'] ?? 4.5, 2) }}%</td>
    <td class="right">{{ $m($payroll->getRawOriginal('sdl_cents') ?? 0) }}</td>
  </tr>
</table>

@if($payroll->notes)
<div class="section-title" style="margin-top:10px;">{{ __('pdf.payslip.notes') }}</div>
<p style="margin:4px 0; color:#444;">{{ $payroll->notes }}</p>
@endif

{{-- Signatures --}}
<table class="layout" style="margin-top:30px;">
  <tr>
    <td style="width:40%; text-align:center;">
      <div style="border-top:1px solid #999; padding-top:4px; color:#666; font-size:10px;">{{ __('pdf.payroll.employee_signature') }}</div>
    </td>
    <td style="width:20%"></td>
    <td style="width:40%; text-align:center;">
      <div style="border-top:1px solid #999; padding-top:4px; color:#666; font-size:10px;">{{ __('pdf.payroll.authorized_signatory') }}</div>
    </td>
  </tr>
</table>

<div class="footer">
  {{ __('pdf.payslip.footer', ['date' => now()->translatedFormat('d M Y H:i')]) }}
</div>
</body>
</html>
