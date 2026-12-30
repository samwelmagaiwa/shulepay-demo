{{-- Every report card of a class in one document, one card per page. --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
@include('pdf.exam.partials.report_card_styles')
</head>
<body>
@foreach($cards as $card)
  <div @if(! $loop->last) style="page-break-after: always;" @endif>
    @include('pdf.exam.partials.report_card_body', ['card' => $card, 'lh' => $lh])
  </div>
@endforeach
</body>
</html>
