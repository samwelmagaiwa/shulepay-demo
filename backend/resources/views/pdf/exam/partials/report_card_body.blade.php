{{-- One report card. Variables: $card (ExamResultsService::reportCard), $lh (SchoolLetterhead::for). --}}
@php
    $s = $card['summary'];
    $fmt = fn ($n) => $n === null ? '—' : rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
@endphp

@include('pdf.partials.letterhead', ['lh' => $lh, 'docTitle' => __('pdf.exam.report_card'), 'compact' => true])

<div class="hr"></div>

<table class="kv">
  <tr>
    <td class="k">{{ __('pdf.exam.student') }}</td><td class="v">{{ $card['student']['full_name'] }}</td>
    <td class="k">{{ __('pdf.exam.exam') }}</td><td class="v">{{ $card['exam']['name'] }}</td>
  </tr>
  <tr>
    <td class="k">{{ __('pdf.exam.admission_no') }}</td><td class="v">{{ $card['student']['admission_number'] ?: '—' }}</td>
    <td class="k">{{ __('pdf.exam.term') }}</td><td class="v">{{ $card['exam']['term'] ?: '—' }}</td>
  </tr>
  <tr>
    <td class="k">{{ __('pdf.exam.class') }}</td><td class="v">{{ $card['student']['class'] }}</td>
    <td class="k">{{ __('pdf.exam.academic_year') }}</td><td class="v">{{ $card['exam']['academic_year'] ?: '—' }}</td>
  </tr>
</table>

<table class="marks">
  <thead>
    <tr>
      <th>{{ __('pdf.exam.subject') }}</th>
      <th class="num">{{ __('pdf.exam.marks') }}</th>
      <th class="num">{{ __('pdf.exam.grade') }}</th>
      <th class="num">{{ __('pdf.exam.position') }}</th>
      <th class="num">{{ __('pdf.exam.class_average') }}</th>
      <th>{{ __('pdf.exam.remarks') }}</th>
    </tr>
  </thead>
  <tbody>
    @forelse($card['subjects'] as $row)
      <tr>
        <td>{{ $row['name'] }}</td>
        @if($row['absent'])
          <td class="num absent" colspan="2">{{ __('pdf.exam.did_not_sit') }}</td>
        @else
          <td class="num">{{ $fmt($row['marks']) }}</td>
          <td class="num grade">{{ $row['grade'] ?? '—' }}</td>
        @endif
        <td class="num">{{ $row['position'] ?? '—' }}</td>
        <td class="num">{{ $fmt($row['class_average']) }}</td>
        <td>{{ $row['remark'] ?? '' }}</td>
      </tr>
    @empty
      <tr><td colspan="6" class="num">{{ __('pdf.exam.no_subjects') }}</td></tr>
    @endforelse
  </tbody>
</table>

<table class="summary">
  <tr>
    <td><div class="lbl">{{ __('pdf.exam.total') }}</div><div class="val">{{ $fmt($s['total']) }}</div></td>
    <td><div class="lbl">{{ __('pdf.exam.average') }}</div><div class="val">{{ $fmt($s['average']) }}</div></td>
    <td><div class="lbl">{{ __('pdf.exam.grade') }}</div><div class="val">{{ $s['grade'] ?? '—' }}</div></td>
    <td><div class="lbl">{{ __('pdf.exam.position') }}</div><div class="val">{{ $s['position'] ? $s['position'].' / '.$s['class_size'] : '—' }}</div></td>
    @if($s['total_points'] !== null)
      <td><div class="lbl">{{ __('pdf.exam.points') }}</div><div class="val">{{ $s['total_points'] }}</div></td>
    @endif
    @if(!empty($s['division']))
      <td><div class="lbl">{{ __('pdf.exam.division') }}</div><div class="val">{{ $s['division']['code'] }}</div></td>
    @endif
  </tr>
</table>
@if($s['remark'])
  <div style="margin-top:6px; font-size:11px;"><b>{{ __('pdf.exam.overall_remark') }}</b> {{ $s['remark'] }}@if(!empty($s['division'])) &nbsp;·&nbsp; {{ __('pdf.exam.division_line', ['label' => $s['division']['label'], 'points' => $s['division']['points']]) }}@endif</div>
@endif
@if(($card['exam']['out_of'] ?? 100) != 100)
  <div style="margin-top:4px; font-size:10px; color:#555;">{{ __('pdf.exam.percent_note', ['total' => $card['exam']['out_of']]) }}</div>
@endif
@if(!empty($card['attendance']))
  <div style="margin-top:6px; font-size:11px;"><b>{{ __('pdf.exam.attendance') }}</b>
    {{ __('pdf.exam.attendance_line', ['present' => $card['attendance']['present'] + $card['attendance']['late'], 'days' => $card['attendance']['days'], 'absent' => $card['attendance']['absent'], 'percent' => $card['attendance']['percent']]) }}</div>
@endif
@if(!empty($card['comments']['teacher']) || !empty($card['comments']['head']))
  <table style="width:100%; margin-top:8px; border-collapse:collapse; font-size:11px;">
    @if(!empty($card['comments']['teacher']))
      <tr><td style="width:28%; padding:3px 0; vertical-align:top;"><b>{{ __('pdf.exam.teacher_comment') }}</b></td><td style="padding:3px 0;">{{ $card['comments']['teacher'] }}</td></tr>
    @endif
    @if(!empty($card['comments']['head']))
      <tr><td style="width:28%; padding:3px 0; vertical-align:top;"><b>{{ __('pdf.exam.head_comment') }}</b></td><td style="padding:3px 0;">{{ $card['comments']['head'] }}</td></tr>
    @endif
  </table>
@endif
@if(!empty($card['exam']['next_term_opens']))
  <div style="margin-top:6px; font-size:11px;"><b>{{ __('pdf.exam.next_term') }}</b> {{ \Illuminate\Support\Carbon::parse($card['exam']['next_term_opens'])->translatedFormat('d F Y') }}</div>
@endif

<table class="legend">
  <thead><tr><th>{{ __('pdf.exam.grade') }}</th>@foreach($card['legend'] as $band)<th>{{ $band['grade'] }}</th>@endforeach</tr></thead>
  <tbody>
    <tr><td><b>{{ __('pdf.exam.range') }}</b></td>@foreach($card['legend'] as $band)<td>{{ $fmt($band['from']) }} - {{ $fmt($band['to']) }}</td>@endforeach</tr>
    <tr><td><b>{{ __('pdf.exam.meaning') }}</b></td>@foreach($card['legend'] as $band)<td>{{ $band['remark'] ?? '' }}</td>@endforeach</tr>
  </tbody>
</table>

<table class="sign">
  <tr>
    <td><div class="line">{{ __('pdf.exam.class_teacher') }}</div></td>
    <td><div class="line">{{ __('pdf.exam.head_teacher') }}</div></td>
    <td><div class="line">{{ __('pdf.exam.guardian') }}</div></td>
  </tr>
</table>

<div class="footer">{{ __('pdf.exam.issued', ['date' => now()->format('d/m/Y H:i')]) }}</div>
