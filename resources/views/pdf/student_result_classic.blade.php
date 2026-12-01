@php
    $template = \App\Support\ResultPdfTemplate::normalize($resultTemplate ?? []);
    $primary = $template['primary_color'] ?? '#111827';
    $accent = $template['accent_color'] ?? '#1D4ED8';
    $watermarkOpacity = $template['watermark_opacity'] ?? 0.07;
    $isCumulative = (bool) ($isCumulativeResult ?? (($resultType ?? 'term') === 'cumulative'));
    $schema = \App\Support\AssessmentSchema::normalizeSchema($assessmentSchema ?? []);
    $caIndices = \App\Support\AssessmentSchema::activeCaIndices($schema);
    $showTermTotals = (bool) data_get($template, 'cumulative.show_term_totals', true);
    $showAverage = (bool) data_get($template, 'cumulative.show_average', true);
    $showPhoto = (bool) ($template['show_student_photo'] ?? true);
    $showLogo = (bool) ($template['show_school_logo'] ?? true);
    $showWatermark = (bool) ($template['show_watermark'] ?? true);
    $showAttendance = (bool) ($template['show_attendance'] ?? true);
    $showBehaviour = (bool) ($template['show_behaviour'] ?? true);
    $showSignature = (bool) ($template['show_signature'] ?? true);
    $showPosition = (bool) ($showResultPosition ?? false);
    $sessionLabel = strtoupper($session?->academic_year ?: $session?->session_name ?: '-');
    $daysPresent = (int) ($attendance?->days_present ?? 0);
    $schoolDays = (int) ($attendanceSetting?->total_school_days ?? 0);
    $totalObtainable = max(1, count($rows ?? [])) * (int) ($schema['total_max'] ?? 100);
    $displayScore = static function (mixed $value): string {
        return ($value === null || $value === '')
            ? '-'
            : \App\Support\AssessmentSchema::formatScore($value);
    };
    $displayBehaviourValue = static function (array $trait): string {
        if (array_key_exists('score', $trait)) {
            return \App\Support\BehaviourSchema::formatValue(
                $trait['score'],
                $trait['format'] ?? 'number'
            );
        }

        return (string) ($trait['value'] ?? '-');
    };
    $nextTerm = '-';
    if (! empty($nextTermBeginDate)) {
        try {
            $nextTerm = \Carbon\Carbon::parse($nextTermBeginDate)->format('j M Y');
        } catch (\Throwable $error) {
            $nextTerm = '-';
        }
    }

    $assessmentParts = [];
    if ($isCumulative) {
        if ($showTermTotals) {
            $assessmentParts = ['FIRST TERM TOTAL', 'SECOND TERM TOTAL', 'THIRD TERM TOTAL'];
        }
        if ($showAverage) {
            $assessmentParts[] = 'AVERAGE';
        }
    } else {
        foreach ($caIndices as $index) {
            $assessmentParts[] = strtoupper((string) ($schema['ca_labels'][$index] ?? ('CA' . ($index + 1))))
                . ' (' . ((int) ($schema['ca_maxes'][$index] ?? 0)) . ')';
        }
        $assessmentParts[] = 'EXAM (' . ((int) ($schema['exam_max'] ?? 0)) . ')';
        foreach (range(0, 4) as $index) {
            $assessmentParts[] = strtoupper((string) ($schema['psychomotor_labels'][$index] ?? ('P' . ($index + 1))))
                . ' (' . ((int) ($schema['psychomotor_maxes'][$index] ?? 0)) . ')';
        }
        $assessmentParts[] = strtoupper((string) ($schema['quiz_label'] ?? 'QUIZ'))
            . ' (' . ((int) ($schema['quiz_max'] ?? 0)) . ')';
        $assessmentParts[] = strtoupper((string) ($schema['note_copying_label'] ?? 'NOTE COPYING'))
            . ' (' . ((int) ($schema['note_copying_max'] ?? 0)) . ')';
    }
    $assessmentPattern = implode(' | ', $assessmentParts);

    $termMetricColumns = count($caIndices) + 10;
    $termSubjectWidth = 22;
    $termRemarkWidth = 13;
    $termMetricWidth = (100 - $termSubjectWidth - $termRemarkWidth) / max(1, $termMetricColumns);
    $cumulativeMetricColumns = ($showTermTotals ? 3 : 0) + ($showAverage ? 1 : 0) + 1;
    $cumulativeSubjectWidth = 38;
    $cumulativeRemarkWidth = 18;
    $cumulativeMetricWidth = (100 - $cumulativeSubjectWidth - $cumulativeRemarkWidth) / max(1, $cumulativeMetricColumns);
    $scoreColspan = $isCumulative
        ? 1 + ($showTermTotals ? 3 : 0) + ($showAverage ? 1 : 0) + 2
        : 1 + count($caIndices) + 1 + 5 + 2 + 3;
    $behaviourTraitRows = collect($behaviourTraits ?? [])->values()->chunk(5);
    $hasBehaviour = $showBehaviour && $behaviourTraitRows->isNotEmpty();
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Classic Student Result</title>
    <style>
        @page { size: A4 portrait; margin: 7mm; }

        body {
            margin: 0;
            font-family: DejaVu Sans, Arial, sans-serif;
            font-size: 7.3px;
            color: #111827;
        }

        .sheet { position: relative; overflow: hidden; }
        .content { position: relative; z-index: 1; }
        .watermark {
            position: absolute;
            top: 31%;
            left: 50%;
            width: 245px;
            height: 245px;
            margin-left: -122px;
            object-fit: contain;
            opacity: {{ $watermarkOpacity }};
            z-index: 0;
        }

        table { width: 100%; border-collapse: collapse; }
        .header { margin-bottom: 7px; }
        .header td { border: 0; padding: 1px 3px; vertical-align: middle; }
        .header-title { text-align: center; }
        .school-name {
            margin: 0;
            color: {{ $primary }};
            font-size: 15px;
            font-weight: bold;
            letter-spacing: .3px;
            line-height: 1.15;
        }
        .school-location {
            margin-top: 2px;
            font-size: 7.2px;
            font-weight: bold;
            line-height: 1.25;
        }
        .report-name {
            margin-top: 7px;
            font-size: 8px;
            font-weight: bold;
            letter-spacing: .35px;
        }
        .photo, .logo, .image-placeholder {
            width: 65px;
            height: 65px;
            border: 1px solid #111827;
        }
        .photo { object-fit: cover; }
        .logo { object-fit: contain; }

        .meta { margin-top: 0; table-layout: fixed; }
        .meta th, .meta td,
        .scores th, .scores td,
        .key-reference th, .key-reference td,
        .behaviour-table th, .behaviour-table td,
        .footer-info th, .footer-info td,
        .signature-panel {
            border: 1px solid #111827;
        }
        .meta th, .meta td { padding: 3.5px 5px; }
        .meta th {
            background: #F3F4F6;
            color: {{ $primary }};
            font-weight: bold;
            text-align: left;
        }
        .meta td { font-weight: 600; }
        .assessment-pattern td {
            font-size: 6.4px;
            font-weight: 600;
            line-height: 1.25;
        }

        .scores {
            margin-top: 6px;
            table-layout: fixed;
            font-size: 7.15px;
        }
        .scores thead { display: table-header-group; }
        .scores tr { page-break-inside: avoid; }
        .scores th, .scores td {
            padding: 4.35px 1.2px;
            vertical-align: middle;
            overflow-wrap: break-word;
            word-wrap: break-word;
        }
        .scores th {
            background: #E5E7EB;
            text-align: center;
            font-size: 6px;
            font-weight: bold;
            line-height: 1.08;
        }
        .scores td { text-align: center; font-weight: 600; }
        .scores th.subject, .scores td.subject {
            padding-left: 3px;
            text-align: left;
            font-weight: bold;
        }
        .scores th.remark, .scores td.remark { text-align: left; }
        .score-maximum { display: block; font-size: 5.35px; font-weight: normal; }

        .key-reference { margin-top: 5px; table-layout: fixed; }
        .key-reference th, .key-reference td { padding: 3px 5px; }
        .key-reference th {
            width: 17%;
            background: #F3F4F6;
            color: {{ $primary }};
            text-align: left;
            font-weight: bold;
        }
        .key-reference td { font-size: 6.5px; font-weight: 600; line-height: 1.25; }

        .behaviour-table { margin-top: 5px; table-layout: fixed; }
        .behaviour-table th, .behaviour-table td { padding: 3px 2px; text-align: center; }
        .behaviour-table th {
            background: #F3F4F6;
            color: {{ $primary }};
            font-size: 6.1px;
            font-weight: bold;
            line-height: 1.1;
        }
        .behaviour-table td { font-size: 6.8px; font-weight: bold; }

        .footer { margin-top: 6px; page-break-inside: avoid; }
        .footer td { padding: 0; vertical-align: top; }
        .footer-gap { width: 2%; border: 0 !important; }
        .footer-info { table-layout: fixed; }
        .footer-info th, .footer-info td { padding: 4px 5px; }
        .footer-info th {
            width: 30%;
            background: #F3F4F6;
            color: {{ $primary }};
            text-align: left;
            font-size: 6.2px;
            font-weight: bold;
        }
        .footer-info td { font-size: 6.7px; font-weight: 600; }
        .signature-panel {
            min-height: 78px;
            padding: 4px;
            text-align: center;
            vertical-align: middle !important;
        }
        .signature { max-width: 100%; max-height: 66px; object-fit: contain; }
        .center { text-align: center; }
    </style>
</head>
<body>
    <div class="sheet">
        @if($showWatermark && $schoolLogoDataUri)
            <img class="watermark" src="{{ $schoolLogoDataUri }}" alt="">
        @endif

        <div class="content">
            <table class="header">
                <tr>
                    <td style="width: 72px;" class="center">
                        @if($showPhoto)
                            @if($studentPhotoDataUri)
                                <img class="photo" src="{{ $studentPhotoDataUri }}" alt="Student photo">
                            @else
                                <div class="image-placeholder"></div>
                            @endif
                        @endif
                    </td>
                    <td class="header-title">
                        <div class="school-name">{{ strtoupper($school?->name ?? 'SCHOOL NAME') }}</div>
                        <div class="school-location">{{ strtoupper($school?->location ?? '') }}</div>
                        <div class="report-name">
                            {{ $isCumulative
                                ? 'CUMULATIVE RESULT SHEET FOR ' . $sessionLabel
                                : 'RESULT SHEET FOR ' . strtoupper($term?->name ?? '-') . ' - ' . $sessionLabel }}
                        </div>
                    </td>
                    <td style="width: 72px;" class="center">
                        @if($showLogo)
                            @if($schoolLogoDataUri)
                                <img class="logo" src="{{ $schoolLogoDataUri }}" alt="School logo">
                            @else
                                <div class="image-placeholder"></div>
                            @endif
                        @endif
                    </td>
                </tr>
            </table>

            <table class="meta">
                <tr>
                    <th style="width:17%;">CHILD'S NAME</th>
                    <td style="width:33%;">{{ strtoupper($studentUser?->name ?? '-') }}</td>
                    <th style="width:17%;">ADMISSION NO.</th>
                    <td style="width:33%;">{{ strtoupper($studentUser?->username ?? '-') }}</td>
                </tr>
                <tr>
                    <th>CLASS</th>
                    <td>{{ strtoupper($class?->name ?? '-') }}</td>
                    <th>AVERAGE</th>
                    <td>{{ $averageDisplay ?? number_format((float) $averageScore, 2) }}</td>
                </tr>
                <tr>
                    <th>GENDER</th>
                    <td>{{ strtoupper((string) ($student?->sex ?? '-')) }}</td>
                    <th>NEXT TERM BEGINS</th>
                    <td>{{ $nextTerm }}</td>
                </tr>
                <tr>
                    <th>{{ $showAttendance ? 'ATTENDANCE' : 'TERM' }}</th>
                    <td>{{ $showAttendance ? ($daysPresent . '/' . $schoolDays) : strtoupper($term?->name ?? '-') }}</td>
                    <th>TOTAL STUDENTS</th>
                    <td>{{ $classSize ?? '-' }}</td>
                </tr>
                <tr>
                    <th>TOTAL SCORE</th>
                    <td>{{ $displayScore($totalScore ?? null) }}</td>
                    <th>TERM</th>
                    <td>{{ strtoupper($term?->name ?? '-') }}</td>
                </tr>
                @if($showPosition)
                    <tr>
                        <th>POSITION</th>
                        <td colspan="3">{{ $classPositionDisplay ?? '-' }}</td>
                    </tr>
                @endif
                <tr class="assessment-pattern">
                    <th>ASSESSMENT PATTERN</th>
                    <td colspan="3">{{ $assessmentPattern !== '' ? $assessmentPattern : '-' }}</td>
                </tr>
            </table>

            <table class="scores">
                <colgroup>
                    @if($isCumulative)
                        <col style="width: {{ $cumulativeSubjectWidth }}%;">
                        @if($showTermTotals)<col style="width: {{ $cumulativeMetricWidth }}%;"><col style="width: {{ $cumulativeMetricWidth }}%;"><col style="width: {{ $cumulativeMetricWidth }}%;">@endif
                        @if($showAverage)<col style="width: {{ $cumulativeMetricWidth }}%;">@endif
                        <col style="width: {{ $cumulativeMetricWidth }}%;">
                        <col style="width: {{ $cumulativeRemarkWidth }}%;">
                    @else
                        <col style="width: {{ $termSubjectWidth }}%;">
                        @foreach($caIndices as $index)<col style="width: {{ $termMetricWidth }}%;">@endforeach
                        <col style="width: {{ $termMetricWidth }}%;">
                        @foreach(range(0, 4) as $index)<col style="width: {{ $termMetricWidth }}%;">@endforeach
                        <col style="width: {{ $termMetricWidth }}%;"><col style="width: {{ $termMetricWidth }}%;">
                        <col style="width: {{ $termMetricWidth }}%;"><col style="width: {{ $termMetricWidth }}%;">
                        <col style="width: {{ $termRemarkWidth }}%;">
                    @endif
                </colgroup>
                <thead>
                    <tr>
                        <th class="subject" style="width: {{ $isCumulative ? $cumulativeSubjectWidth : $termSubjectWidth }}%;">SUBJECT</th>
                        @if($isCumulative)
                            @if($showTermTotals)
                                <th style="width: {{ $cumulativeMetricWidth }}%;">FIRST TERM</th>
                                <th style="width: {{ $cumulativeMetricWidth }}%;">SECOND TERM</th>
                                <th style="width: {{ $cumulativeMetricWidth }}%;">THIRD TERM</th>
                            @endif
                            @if($showAverage)<th style="width: {{ $cumulativeMetricWidth }}%;">AVERAGE</th>@endif
                        @else
                            @foreach($caIndices as $index)
                                <th style="width: {{ $termMetricWidth }}%;">{{ strtoupper($schema['ca_labels'][$index] ?? ('CA' . ($index + 1))) }}<span class="score-maximum">({{ (int) ($schema['ca_maxes'][$index] ?? 0) }})</span></th>
                            @endforeach
                            <th style="width: {{ $termMetricWidth }}%;">EXAM<span class="score-maximum">({{ (int) ($schema['exam_max'] ?? 0) }})</span></th>
                            @foreach(range(0, 4) as $index)
                                <th style="width: {{ $termMetricWidth }}%;">{{ strtoupper($schema['psychomotor_labels'][$index] ?? ('P' . ($index + 1))) }}<span class="score-maximum">({{ (int) ($schema['psychomotor_maxes'][$index] ?? 0) }})</span></th>
                            @endforeach
                            <th style="width: {{ $termMetricWidth }}%;">{{ strtoupper($schema['quiz_label'] ?? 'QUIZ') }}<span class="score-maximum">({{ (int) ($schema['quiz_max'] ?? 0) }})</span></th>
                            <th style="width: {{ $termMetricWidth }}%;">{{ strtoupper($schema['note_copying_label'] ?? 'NOTE COPYING') }}<span class="score-maximum">({{ (int) ($schema['note_copying_max'] ?? 0) }})</span></th>
                            <th style="width: {{ $termMetricWidth }}%;">TOTAL</th>
                        @endif
                        <th style="width: {{ $isCumulative ? $cumulativeMetricWidth : $termMetricWidth }}%;">GRADE</th>
                        <th class="remark" style="width: {{ $isCumulative ? $cumulativeRemarkWidth : $termRemarkWidth }}%;">REMARK</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr>
                            <td class="subject">{{ strtoupper($row['subject_name'] ?? '-') }}</td>
                            @if($isCumulative)
                                @if($showTermTotals)
                                    <td>{{ $displayScore($row['first_term_total'] ?? null) }}</td>
                                    <td>{{ $displayScore($row['second_term_total'] ?? null) }}</td>
                                    <td>{{ $displayScore($row['third_term_total'] ?? null) }}</td>
                                @endif
                                @if($showAverage)<td>{{ $displayScore($row['average'] ?? null) }}</td>@endif
                            @else
                                @foreach($caIndices as $index)
                                    <td>{{ $displayScore($row['ca_breakdown'][$index] ?? null) }}</td>
                                @endforeach
                                <td>{{ $displayScore($row['exam'] ?? null) }}</td>
                                @php($classicComponents = \App\Support\ClassicResultComponents::normalize($row['classic_components'] ?? null, $schema))
                                @foreach($classicComponents['psychomotor'] as $component)<td>{{ $displayScore($component) }}</td>@endforeach
                                <td>{{ $displayScore($classicComponents['quiz'] ?? null) }}</td>
                                <td>{{ $displayScore($classicComponents['note_copying'] ?? null) }}</td>
                                <td>{{ $displayScore($row['total'] ?? null) }}</td>
                            @endif
                            <td>{{ strtoupper($row['grade'] ?? '-') }}</td>
                            <td class="remark">{{ strtoupper($row['remark'] ?? '-') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ $scoreColspan }}" class="center">No result data found.</td></tr>
                    @endforelse
                </tbody>
            </table>

            <table class="key-reference">
                <tr>
                    <th>GRADES</th>
                    <td>{{ \App\Support\GradingSchema::displayKey($school->grading_schema ?? null) }}</td>
                </tr>
                @if($hasBehaviour)
                    <tr>
                        <th>KEY RATING</th>
                        <td>{{ \App\Support\BehaviourSchema::displayKey($behaviourTraits[0]['format'] ?? 'number') }}</td>
                    </tr>
                @endif
            </table>

            @if($hasBehaviour)
                @foreach($behaviourTraitRows as $traitRow)
                    <table class="behaviour-table">
                        <thead><tr>
                            @foreach($traitRow as $trait)<th>{{ strtoupper((string) ($trait['label'] ?? 'QUALITY')) }}</th>@endforeach
                            @for($index = $traitRow->count(); $index < 5; $index++)<th>&nbsp;</th>@endfor
                        </tr></thead>
                        <tbody><tr>
                            @foreach($traitRow as $trait)<td>GRADE: {{ $displayBehaviourValue($trait) }}</td>@endforeach
                            @for($index = $traitRow->count(); $index < 5; $index++)<td>&nbsp;</td>@endfor
                        </tr></tbody>
                    </table>
                @endforeach
            @endif

            <table class="footer">
                <tr>
                    <td style="width: {{ $showSignature ? '77%' : '100%' }};">
                        <table class="footer-info">
                            <tr><th>Head of School Name</th><td>{{ strtoupper($school?->head_of_school_name ?: '-') }}</td></tr>
                            <tr><th>Head of School Comment</th><td>{{ strtoupper($schoolHeadComment ?? '-') }}</td></tr>
                            <tr><th>Class Teacher Name</th><td>{{ strtoupper($classTeacher?->name ?? '-') }}</td></tr>
                            <tr><th>Class Teacher Comment</th><td>{{ strtoupper($teacherComment ?? '-') }}</td></tr>
                        </table>
                    </td>
                    @if($showSignature)
                        <td class="footer-gap"></td>
                        <td style="width: 21%;" class="signature-panel">
                            @if($headSignatureDataUri)<img class="signature" src="{{ $headSignatureDataUri }}" alt="Head of school signature">@endif
                        </td>
                    @endif
                </tr>
            </table>
        </div>
    </div>
</body>
</html>
