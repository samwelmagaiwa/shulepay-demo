{{-- One student's exam report card, on a single A4 page. --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
@include('pdf.exam.partials.report_card_styles')
</head>
<body>
@include('pdf.exam.partials.report_card_body', ['card' => $card, 'lh' => $lh])
</body>
</html>
