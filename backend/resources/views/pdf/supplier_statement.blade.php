{{--
  One supplier's statement: every approved bill and payment with a running balance.
  All wording comes from lang/{en,sw}/pdf.php (supplier_statement.*).
--}}
@php
    $fmt = fn ($cents) => number_format($cents / 100, 0);
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<style>
  * { margin: 0; padding: 0; box-sizing: border-box; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #111; padding: 40px 32px 24px; }
  table.kv { width: 100%; border-collapse: collapse; margin-top: 14px; }
  table.kv td { padding: 3px 0; font-size: 12px; vertical-align: top; }
  table.kv td.k { color: #555; width: 18%; }
  table.items { width: 100%; border-collapse: collapse; margin-top: 12px; }
  table.items th { font-size: 10px; text-transform: uppercase; color: #555; border-bottom: 1.5px solid #999; padding: 5px 3px; text-align: left; }
  table.items td { font-size: 11.5px; padding: 5px 3px; border-bottom: 1px dashed #aaa; }
  .r { text-align: right; }
  .total-box { border: 2px solid #007f3e; border-radius: 4px; padding: 10px; margin-top: 16px; text-align: center; }
  .total-box .lbl { font-size: 11px; color: #555; letter-spacing: 1px; }
  .total-box .amt { font-size: 22px; font-weight: bold; margin-top: 2px; }
  .footer { font-size: 10.5px; color: #777; text-align: center; margin-top: 18px; }
</style>
</head>
<body>

@include('pdf.partials.letterhead', ['lh' => $lh, 'docTitle' => __('pdf.supplier_statement.title')])

<table class="kv">
  <tr>
    <td class="k">{{ __('pdf.supplier_statement.supplier') }}</td><td><strong>{{ $supplier->name }}</strong></td>
    <td class="k">{{ __('pdf.supplier_statement.code') }}</td><td>{{ $supplier->code }}</td>
  </tr>
  <tr>
    <td class="k">{{ __('pdf.supplier_statement.tin') }}</td><td>{{ $supplier->tin }}</td>
    <td class="k">{{ __('pdf.supplier_statement.phone') }}</td><td>{{ $supplier->phone }}</td>
  </tr>
  <tr>
    <td class="k">{{ __('pdf.supplier_statement.period') }}</td>
    <td colspan="3">{{ ($from || $to) ? trim(($from ?: '…').' → '.($to ?: '…')) : __('pdf.supplier_statement.all_time') }}</td>
  </tr>
</table>

<table class="items">
  <thead>
    <tr>
      <th>{{ __('pdf.supplier_statement.date') }}</th>
      <th>{{ __('pdf.supplier_statement.type') }}</th>
      <th>{{ __('pdf.supplier_statement.reference') }}</th>
      <th class="r">{{ __('pdf.supplier_statement.billed') }}</th>
      <th class="r">{{ __('pdf.supplier_statement.paid') }}</th>
      <th class="r">{{ __('pdf.supplier_statement.balance') }}</th>
    </tr>
  </thead>
  <tbody>
    <tr>
      <td colspan="5">{{ __('pdf.supplier_statement.opening') }}</td>
      <td class="r">{{ $fmt($statement['opening_balance_cents']) }}</td>
    </tr>
    @forelse($statement['lines'] as $line)
      <tr>
        <td>{{ $line['date'] }}</td>
        <td>{{ $line['type'] === 'bill' ? __('pdf.supplier_statement.bill') : __('pdf.supplier_statement.payment') }}</td>
        <td>{{ $line['ref'] }}</td>
        <td class="r">{{ $line['debit_cents'] ? $fmt($line['debit_cents']) : '' }}</td>
        <td class="r">{{ $line['credit_cents'] ? $fmt($line['credit_cents']) : '' }}</td>
        <td class="r">{{ $fmt($line['balance_cents']) }}</td>
      </tr>
    @empty
      <tr><td colspan="6">{{ __('pdf.supplier_statement.no_lines') }}</td></tr>
    @endforelse
    <tr>
      <td colspan="3"><strong>{{ __('pdf.supplier_statement.total_billed') }} / {{ __('pdf.supplier_statement.total_paid') }}</strong></td>
      <td class="r"><strong>{{ $fmt($statement['total_billed_cents']) }}</strong></td>
      <td class="r"><strong>{{ $fmt($statement['total_paid_cents']) }}</strong></td>
      <td></td>
    </tr>
  </tbody>
</table>

<div class="total-box">
  <div class="lbl">{{ strtoupper(__('pdf.supplier_statement.closing')) }}</div>
  <div class="amt">TZS {{ $fmt($statement['closing_balance_cents']) }}</div>
</div>

<div class="footer">{{ __('pdf.supplier_statement.footer') }}</div>
</body>
</html>
