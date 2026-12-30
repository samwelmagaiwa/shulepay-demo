<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <title>{{ __('pdf.clearance.page_title') }}</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }

        @page {
            size: A4 portrait;
            margin: 0;
        }

        body {
            font-family: DejaVu Sans, Arial, sans-serif;
            font-size: 10.5pt;
            color: #1a1a2e;
            background: #fff;
            width: 210mm;
            height: 297mm;
            position: relative;
            overflow: hidden;
        }

        /* ── Outer decorative border ── */
        .border-outer {
            position: absolute;
            top: 8mm;
            left: 8mm;
            right: 8mm;
            bottom: 8mm;
            border: 3px solid #1a3c6e;
        }
        .border-inner {
            position: absolute;
            top: 11mm;
            left: 11mm;
            right: 11mm;
            bottom: 11mm;
            border: 1px solid #c9a84c;
        }
        /* Corner ornaments */
        .corner {
            position: absolute;
            width: 18mm;
            height: 18mm;
            border-color: #c9a84c;
            border-style: solid;
        }
        .corner-tl { top: 7mm;  left: 7mm;  border-width: 4px 0 0 4px; }
        .corner-tr { top: 7mm;  right: 7mm; border-width: 4px 4px 0 0; }
        .corner-bl { bottom: 7mm; left: 7mm;  border-width: 0 0 4px 4px; }
        .corner-br { bottom: 7mm; right: 7mm; border-width: 0 4px 4px 0; }

        /* ── Page content ── */
        .page {
            position: absolute;
            top: 14mm;
            left: 14mm;
            right: 14mm;
            bottom: 14mm;
            display: flex;
            flex-direction: column;
        }

        /* ── Header ── */
        .header {
            text-align: center;
            padding-bottom: 8px;
            border-bottom: 2px double #1a3c6e;
            margin-bottom: 10px;
        }
        .school-name {
            font-size: 17pt;
            font-weight: bold;
            color: #1a3c6e;
            letter-spacing: 1.5px;
            text-transform: uppercase;
        }
        .school-sub {
            font-size: 8.5pt;
            color: #555;
            margin-top: 2px;
        }
        .doc-title {
            font-size: 14pt;
            font-weight: bold;
            color: #1a3c6e;
            text-transform: uppercase;
            letter-spacing: 3px;
            margin-top: 8px;
        }
        .doc-subtitle {
            font-size: 9pt;
            color: #7a6830;
            font-style: italic;
            margin-top: 2px;
            letter-spacing: 1px;
        }

        /* ── Ref line ── */
        .ref-line {
            font-size: 8pt;
            color: #888;
            text-align: right;
            margin-bottom: 10px;
        }

        /* ── Body intro ── */
        .intro {
            font-size: 10pt;
            line-height: 1.65;
            margin-bottom: 12px;
            text-align: justify;
        }
        .intro em { font-style: italic; color: #444; }

        /* ── Student row: photo + table ── */
        .student-row {
            width: 100%;
            margin-bottom: 14px;
        }
        .student-row td { vertical-align: top; border: none; padding: 0; }
        .photo-cell { width: 32mm; padding-right: 10px; }
        .photo-box {
            width: 32mm;
            height: 40mm;
            border: 1.5px solid #1a3c6e;
            display: flex;
            align-items: center;
            justify-content: center;
            text-align: center;
            color: #aaa;
            font-size: 7.5pt;
            background: #f7f9fc;
        }
        .details-cell { width: 100%; }
        .details-table {
            width: 100%;
            border-collapse: collapse;
        }
        .details-table td {
            padding: 5px 8px;
            border: 1px solid #cdd5e0;
            font-size: 10pt;
        }
        .details-table td.lbl {
            font-weight: bold;
            background: #f0f4fb;
            width: 42%;
            color: #1a3c6e;
        }

        /* ── Gold divider ── */
        .gold-divider {
            border: none;
            border-top: 2px solid #c9a84c;
            margin: 10px 0;
        }

        /* ── Footer note (italic) ── */
        .footer-note {
            font-size: 8.5pt;
            color: #555;
            font-style: italic;
            line-height: 1.6;
            margin-bottom: 14px;
            text-align: justify;
            border-left: 3px solid #c9a84c;
            padding-left: 8px;
        }

        /* ── Signature block ── */
        .sig-table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        .sig-table td { border: none; vertical-align: bottom; padding: 0; }
        .sig-block { border-top: 1px solid #333; padding-top: 4px; margin-top: 36px; }
        .sig-label { font-size: 8.5pt; color: #444; }
        .sig-sub   { font-size: 7.5pt; color: #888; }
        .stamp-box {
            width: 28mm; height: 28mm;
            border: 1px dashed #bbb;
            display: inline-block;
            text-align: center;
            font-size: 7pt; color: #bbb;
            padding-top: 10mm;
            margin-top: 4px;
        }

        /* ── Watermark footer ── */
        .watermark {
            text-align: center;
            font-size: 7.5pt;
            color: #bbb;
            margin-top: auto;
            padding-top: 8px;
            border-top: 1px solid #eee;
        }
    </style>
</head>
<body>

    {{-- Decorative borders --}}
    <div class="border-outer"></div>
    <div class="border-inner"></div>
    <div class="corner corner-tl"></div>
    <div class="corner corner-tr"></div>
    <div class="corner corner-bl"></div>
    <div class="corner corner-br"></div>

    <div class="page">

        {{-- Header --}}
        <div class="header">
            {{-- Logo + school info row --}}
            <table style="width:100%; border:none; margin-bottom:6px;">
                <tr>
                    {{-- Logo --}}
                    <td style="width:24mm; border:none; vertical-align:middle; text-align:center; padding:0 10px 0 0;">
                        @if(!empty($logoBase64))
                            <img src="{{ $logoBase64 }}" style="max-width:22mm; max-height:22mm; display:block; margin:0 auto;" />
                        @endif
                    </td>
                    {{-- School details centre --}}
                    <td style="border:none; vertical-align:middle; text-align:center; padding:0;">
                        <div class="school-name">{{ $school?->name ?? 'School Name' }}</div>
                        @php
                            $tagline = $school?->settings['branding']['app_tagline'] ?? null;
                        @endphp
                        @if($tagline)
                            <div style="font-size:9pt; color:#7a6830; font-style:italic; letter-spacing:1px;">{{ $tagline }}</div>
                        @endif
                        @if($school?->motto)
                            <div style="font-size:8.5pt; color:#555; font-style:italic; margin-top:1px;">&ldquo;{{ $school->motto }}&rdquo;</div>
                        @endif
                        <div class="school-sub" style="margin-top:3px;">
                            @if($school?->address){{ $school->address }}@endif
                            @if($school?->region || $school?->district)
                                @if($school?->address), @endif
                                {{ implode(', ', array_filter([$school?->district, $school?->region])) }}
                            @endif
                            @if($school?->phone) &bull; {{ $school->phone }}@endif
                            @if($school?->email) &bull; {{ $school->email }}@endif
                            @if($school?->website) &bull; {{ $school->website }}@endif
                        </div>
                        @if($school?->registration_number)
                            <div style="font-size:7.5pt; color:#888; margin-top:2px;">{{ __('pdf.clearance.reg_no', ['number' => $school->registration_number]) }}</div>
                        @endif
                        @if($school?->established_year)
                            <div style="font-size:7.5pt; color:#888;">{{ __('pdf.clearance.established', ['year' => $school->established_year]) }}</div>
                        @endif
                    </td>
                    {{-- Mirror logo space for balance --}}
                    <td style="width:22mm; border:none;"></td>
                </tr>
            </table>
            <div class="doc-title">{{ __('pdf.clearance.title') }}</div>
            <div class="doc-subtitle">{{ __('pdf.clearance.subtitle') }}</div>
        </div>

        {{-- Ref --}}
        <div class="ref-line">
            {{ __('pdf.clearance.ref', ['ref' => 'CLR-'.$student->id.'-'.$academicYear->id.'-'.$issuedAt->format('Ymd')]) }}
            &nbsp;&bull;&nbsp; {{ __('pdf.clearance.date', ['date' => $issuedAt->translatedFormat('d F Y')]) }}
        </div>

        {{-- Intro --}}
        <div class="intro">
            {!! __('pdf.clearance.intro', ['school' => e($school?->name ?? __('pdf.clearance.this_school'))]) !!}
        </div>

        {{-- Student details: passport photo + table --}}
        <table class="student-row">
            <tr>
                <td class="photo-cell">
                    <div class="photo-box">
                        {!! __('pdf.clearance.photo') !!}
                    </div>
                </td>
                <td class="details-cell">
                    <table class="details-table">
                        <tr>
                            <td class="lbl">{{ __('pdf.clearance.full_name') }}</td>
                            <td>{{ $student->fullName() }}</td>
                        </tr>
                        <tr>
                            <td class="lbl">{{ __('pdf.clearance.admission_no') }}</td>
                            <td>{{ $enrollment?->admission_number ?? '—' }}</td>
                        </tr>
                        <tr>
                            <td class="lbl">{{ __('pdf.clearance.class') }}</td>
                            <td>{{ $enrollment?->schoolClass?->name ?? '—' }}</td>
                        </tr>
                        <tr>
                            <td class="lbl">{{ __('pdf.clearance.academic_year') }}</td>
                            <td>{{ $academicYear->name ?? $academicYear->year ?? $academicYear->id }}</td>
                        </tr>
                        <tr>
                            <td class="lbl">{{ __('pdf.clearance.gender') }}</td>
                            <td>{{ $student->gender ? \App\Support\Trans::value('gender', $student->gender) : '—' }}</td>
                        </tr>
                        <tr>
                            <td class="lbl">{{ __('pdf.clearance.date_of_birth') }}</td>
                            <td>{{ $student->date_of_birth?->format('d/m/Y') ?? '—' }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>

        <hr class="gold-divider">

        {{-- Footer note (italic) --}}
        <div class="footer-note">
            <em>{{ __('pdf.clearance.footer_note') }}</em>
            <br><br>
            <em>{{ __('pdf.clearance.issued_by') }}: <strong style="font-style:normal;">{{ $issuedBy?->name ?? __('pdf.clearance.system') }}</strong>
            &nbsp;&bull;&nbsp; {{ $issuedAt->translatedFormat('d F Y, H:i') }}</em>
        </div>

        {{-- Signatures --}}
        <table class="sig-table">
            <tr>
                <td style="width:38%;">
                    <div class="sig-block">
                        <div class="sig-label">{{ __('pdf.clearance.accountant') }}</div>
                        <div class="sig-sub">{{ __('pdf.clearance.signature_date') }}</div>
                    </div>
                </td>
                <td style="width:24%; text-align:center; vertical-align:bottom; padding-bottom:4px;">
                    <div class="stamp-box">{!! __('pdf.clearance.stamp') !!}</div>
                </td>
                <td style="width:38%; text-align:right;">
                    <div class="sig-block">
                        <div class="sig-label">{{ __('pdf.clearance.principal') }}</div>
                        <div class="sig-sub">{{ __('pdf.clearance.signature_date') }}</div>
                    </div>
                </td>
            </tr>
        </table>

        {{-- Watermark --}}
        <div class="watermark">
            {{ __('pdf.clearance.watermark', ['year' => $issuedAt->format('Y')]) }}
        </div>

    </div>

</body>
</html>
