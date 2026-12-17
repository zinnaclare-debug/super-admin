<?php

namespace App\Http\Controllers\Api\SchoolAdmin;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateSchoolAdminDocumentJob;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\GeneratedDocument;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\StudentBehaviourRating;
use App\Models\Term;
use App\Models\TermAttendanceSetting;
use App\Models\TermSubject;
use App\Models\User;
use App\Support\AssessmentSchema;
use App\Support\BehaviourSchema;
use App\Support\ClassicResultComponents;
use App\Support\GeneratedDocumentData;
use App\Support\GradingSchema;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class TranscriptController extends Controller
{
    private function resolveClassTeacherForStudentTerm(
        int $schoolId,
        SchoolClass $class,
        int $studentId,
        int $termId
    ): ?User {
        if (! empty($class->class_teacher_user_id)) {
            $teacher = User::where('id', (int) $class->class_teacher_user_id)
                ->where('school_id', $schoolId)
                ->first(['id', 'name', 'email']);
            if ($teacher) {
                return $teacher;
            }
        }

        if (
            ! Schema::hasTable('class_departments')
            || ! Schema::hasColumn('class_departments', 'class_teacher_user_id')
            || ! Schema::hasColumn('enrollments', 'department_id')
        ) {
            return null;
        }

        $enrollmentQuery = Enrollment::query()
            ->where('enrollments.class_id', (int) $class->id)
            ->where('enrollments.term_id', $termId)
            ->where('enrollments.student_id', $studentId);

        if (Schema::hasColumn('enrollments', 'school_id')) {
            $enrollmentQuery->where('enrollments.school_id', $schoolId);
        }

        $departmentId = (int) ($enrollmentQuery
            ->orderByDesc('enrollments.id')
            ->value('enrollments.department_id') ?? 0);

        if ($departmentId > 0) {
            $teacherUserId = DB::table('class_departments')
                ->where('school_id', $schoolId)
                ->where('class_id', (int) $class->id)
                ->where('id', $departmentId)
                ->value('class_teacher_user_id');

            if (! empty($teacherUserId)) {
                $teacher = User::where('id', (int) $teacherUserId)
                    ->where('school_id', $schoolId)
                    ->first(['id', 'name', 'email']);
                if ($teacher) {
                    return $teacher;
                }
            }
        }

        $candidateTeacherIds = DB::table('class_departments')
            ->where('school_id', $schoolId)
            ->where('class_id', (int) $class->id)
            ->whereNotNull('class_teacher_user_id')
            ->distinct()
            ->pluck('class_teacher_user_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->values();

        if ($candidateTeacherIds->count() === 1) {
            return User::where('id', (int) $candidateTeacherIds->first())
                ->where('school_id', $schoolId)
                ->first(['id', 'name', 'email']);
        }

        return null;
    }

    public function options(Request $request)
    {
        $schoolId = (int) $request->user()->school_id;
        $sessions = $this->sessionsWithTerms($schoolId);
        $selectedSession = $sessions->firstWhere('status', 'current') ?: $sessions->first();

        return response()->json([
            'data' => [
                'sessions' => $this->sessionsPayload($sessions),
                'selected_session_id' => $selectedSession?->id,
            ],
        ]);
    }

    public function show(Request $request)
    {
        $payload = $request->validate([
            'email' => 'required|email',
        ]);

        $email = strtolower(trim((string) $payload['email']));
        $schoolId = (int) $request->user()->school_id;
        $school = $request->user()->school()->first();

        $sessions = $this->sessionsWithTerms($schoolId);
        if ($sessions->isEmpty()) {
            return response()->json([
                'message' => 'No academic session configured for this school.',
            ], 422);
        }

        $resolved = $this->resolveStudent($schoolId, $email);
        if (! $resolved) {
            return response()->json([
                'message' => 'No student found for the supplied email address.',
            ], 404);
        }

        [$studentUser, $student] = $resolved;

        $entries = $this->buildTranscriptEntriesAcrossSessions(
            $schoolId,
            $sessions,
            $student,
            $studentUser,
            $school,
            false
        );
        $entries = $this->filterGradedEntries($entries);

        if (empty($entries)) {
            return response()->json([
                'data' => [],
                'context' => [
                    'student' => [
                        'id' => (int) $studentUser->id,
                        'name' => $studentUser->name,
                        'email' => $studentUser->email,
                        'username' => $studentUser->username,
                    ],
                    'entries_count' => 0,
                ],
                'message' => 'No result records found for the selected criteria.',
            ]);
        }

        $termEntries = array_map(function (array $entry) {
            unset($entry['view_data']);

            return $entry;
        }, $entries);
        $groupedEntries = $this->groupEntriesBySessionClass($termEntries, $schoolId);

        return response()->json([
            'data' => $groupedEntries,
            'term_entries' => $termEntries,
            'context' => [
                'student' => [
                    'id' => (int) $studentUser->id,
                    'name' => $studentUser->name,
                    'email' => $studentUser->email,
                    'username' => $studentUser->username,
                ],
                'entries_count' => count($groupedEntries),
            ],
        ]);
    }

    public function download(Request $request)
    {
        $payload = $request->validate([
            'email' => 'required|email',
        ]);

        try {
            $generated = $this->buildTranscriptPdfDocument(
                (int) $request->user()->school_id,
                $request->user()->school()->first(),
                strtolower(trim((string) $payload['email']))
            );

            return response($generated['pdf_output'], 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$generated['file_name'].'"',
            ]);
        } catch (\RuntimeException $e) {
            $status = $e->getCode();
            if (! is_int($status) || $status < 400 || $status > 599) {
                $status = 422;
            }

            return response()->json([
                'message' => $e->getMessage(),
            ], $status);
        }
    }

    public function requestDownloadJob(Request $request)
    {
        $payload = $request->validate([
            'email' => 'required|email',
        ]);

        $email = strtolower(trim((string) $payload['email']));
        $schoolId = (int) $request->user()->school_id;
        $school = $request->user()->school()->first();

        try {
            $sessions = $this->sessionsWithTerms($schoolId);
            if ($sessions->isEmpty()) {
                throw new \RuntimeException('No academic session configured for this school.', 422);
            }

            $resolved = $this->resolveStudent($schoolId, $email);
            if (! $resolved) {
                throw new \RuntimeException('No student found for the supplied email address.', 404);
            }

            [$studentUser] = $resolved;

            $document = GeneratedDocument::create([
                'school_id' => $schoolId,
                'requested_by_user_id' => (int) $request->user()->id,
                'type' => 'school_admin_transcript_pdf',
                'status' => GeneratedDocument::STATUS_PENDING,
                'disk' => 'local',
                'payload' => [
                    'email' => $email,
                ],
                'file_name' => Str::slug((string) ($studentUser->name ?: 'student')).'_full_transcript.pdf',
            ]);

            GenerateSchoolAdminDocumentJob::dispatch((int) $document->id);

            return response()->json([
                'message' => 'Transcript PDF generation started.',
                'data' => GeneratedDocumentData::payload($document),
            ], 202);
        } catch (\RuntimeException $e) {
            $status = $e->getCode();
            if (! is_int($status) || $status < 400 || $status > 599) {
                $status = 422;
            }

            return response()->json([
                'message' => $e->getMessage(),
            ], $status);
        }
    }

    public function generateTranscriptPdfDocumentForJob(int $requestingUserId, int $schoolId, string $email): array
    {
        $user = User::where('id', $requestingUserId)
            ->where('school_id', $schoolId)
            ->first();

        if (! $user || $user->role !== 'school_admin') {
            throw new \RuntimeException('School admin user not found for transcript generation.');
        }

        return $this->buildTranscriptPdfDocument(
            $schoolId,
            $user->school ?: $user->school()->first(),
            strtolower(trim($email))
        );
    }

    private function buildTranscriptPdfDocument(int $schoolId, ?School $school, string $email): array
    {
        $sessions = $this->sessionsWithTerms($schoolId);
        if ($sessions->isEmpty()) {
            throw new \RuntimeException('No academic session configured for this school.', 422);
        }

        $resolved = $this->resolveStudent($schoolId, $email);
        if (! $resolved) {
            throw new \RuntimeException('No student found for the supplied email address.', 404);
        }

        [$studentUser, $student] = $resolved;

        $entries = $this->buildTranscriptEntriesAcrossSessions(
            $schoolId,
            $sessions,
            $student,
            $studentUser,
            $school,
            true
        );
        $entries = $this->filterGradedEntries($entries);

        if (empty($entries)) {
            throw new \RuntimeException('No result records found for the selected criteria.', 404);
        }

        try {
            @set_time_limit(120);
            @ini_set('memory_limit', '512M');

            $pdfOutput = $this->renderTranscriptPdfFromEntries($entries);
        } catch (Throwable $e) {
            Log::warning('Transcript PDF generation failed with embedded assets, retrying without assets', [
                'school_id' => $schoolId,
                'student_user_id' => $studentUser->id ?? null,
                'session_id' => null,
                'scope' => 'all',
                'error' => $e->getMessage(),
            ]);

            $entriesNoAssets = $this->buildTranscriptEntriesAcrossSessions(
                $schoolId,
                $sessions,
                $student,
                $studentUser,
                $school,
                false
            );
            $entriesNoAssets = $this->filterGradedEntries($entriesNoAssets);

            if (empty($entriesNoAssets)) {
                throw new \RuntimeException('No result records found for the selected criteria.', 404);
            }

            try {
                $pdfOutput = $this->renderTranscriptPdfFromEntries($entriesNoAssets);
            } catch (Throwable $fallbackError) {
                Log::warning('Transcript PDF generation failed after no-asset fallback, trying simplified transcript renderer', [
                    'school_id' => $schoolId,
                    'student_user_id' => $studentUser->id ?? null,
                    'session_id' => null,
                    'scope' => 'all',
                    'error' => $fallbackError->getMessage(),
                ]);

                try {
                    $pdfOutput = $this->renderSimpleTranscriptPdfFromEntries($entries);
                } catch (Throwable $simpleFallbackError) {
                    Log::warning('Transcript simplified renderer with assets failed, retrying without assets', [
                        'school_id' => $schoolId,
                        'student_user_id' => $studentUser->id ?? null,
                        'session_id' => null,
                        'scope' => 'all',
                        'error' => $simpleFallbackError->getMessage(),
                    ]);

                    try {
                        $pdfOutput = $this->renderSimpleTranscriptPdfFromEntries($entriesNoAssets);
                    } catch (Throwable $simpleNoAssetError) {
                        Log::error('Transcript PDF generation failed after simplified no-asset fallback', [
                            'school_id' => $schoolId,
                            'student_user_id' => $studentUser->id ?? null,
                            'session_id' => null,
                            'scope' => 'all',
                            'error' => $simpleNoAssetError->getMessage(),
                        ]);

                        throw new \RuntimeException('Unable to generate transcript PDF. Please check student/session data and branding images.', 500);
                    }
                }
            }
        }

        $safeStudent = Str::slug((string) ($studentUser->name ?: 'student'));

        return [
            'pdf_output' => $pdfOutput,
            'file_name' => "{$safeStudent}_full_transcript.pdf",
        ];
    }

    private function renderTranscriptPdfFromEntries(array $entries): string
    {
        $entries = array_values($entries);
        $firstViewData = $entries[0]['view_data'] ?? [];
        $schoolId = (int) data_get($firstViewData, 'school.id', 0);
        $groups = $this->groupEntriesBySessionClass(array_map(function (array $entry) {
            unset($entry['view_data']);

            return $entry;
        }, $entries), $schoolId);
        $lastViewData = $entries[count($entries) - 1]['view_data'] ?? $firstViewData;

        $html = view('pdf.transcript_sheet', [
            'groups' => $groups,
            'school' => $firstViewData['school'] ?? null,
            'student' => $firstViewData['student'] ?? null,
            'studentUser' => $firstViewData['studentUser'] ?? null,
            'schoolLogoDataUri' => $firstViewData['schoolLogoDataUri'] ?? null,
            'studentPhotoDataUri' => $firstViewData['studentPhotoDataUri'] ?? null,
            'headSignatureDataUri' => $lastViewData['headSignatureDataUri'] ?? ($firstViewData['headSignatureDataUri'] ?? null),
            'behaviourTraits' => $lastViewData['behaviourTraits'] ?? [],
            'schoolHeadComment' => $lastViewData['schoolHeadComment'] ?? '-',
            'teacherComment' => $lastViewData['teacherComment'] ?? '-',
            'classTeacher' => $lastViewData['classTeacher'] ?? null,
        ])->render();

        $html = mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8');

        $options = new Options;
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', true);
        $dompdfTempDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'dompdf';
        if (! is_dir($dompdfTempDir)) {
            @mkdir($dompdfTempDir, 0775, true);
        }
        $options->set('tempDir', $dompdfTempDir);
        $options->set('fontDir', $dompdfTempDir);
        $options->set('fontCache', $dompdfTempDir);
        $options->set('chroot', base_path());

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }

    private function renderSimpleTranscriptPdfFromEntries(array $entries): string
    {
        $entries = array_values($entries);
        $firstViewData = $entries[0]['view_data'] ?? [];
        $schoolId = (int) data_get($firstViewData, 'school.id', 0);
        $groups = $this->groupEntriesBySessionClass(array_map(function (array $entry) {
            unset($entry['view_data']);

            return $entry;
        }, $entries), $schoolId);

        $lastViewData = $entries[count($entries) - 1]['view_data'] ?? $firstViewData;
        $schoolName = strtoupper((string) data_get($firstViewData, 'school.name', 'SCHOOL'));
        $schoolLocation = strtoupper((string) data_get($firstViewData, 'school.location', ''));
        $studentName = strtoupper((string) data_get($firstViewData, 'studentUser.name', '-'));
        $studentSerial = strtoupper((string) data_get($firstViewData, 'studentUser.username', '-'));
        $studentEmail = (string) data_get($firstViewData, 'studentUser.email', '-');
        $teacherComment = strtoupper((string) data_get($lastViewData, 'teacherComment', '-'));
        $headComment = strtoupper((string) data_get($lastViewData, 'schoolHeadComment', '-'));
        $headName = strtoupper((string) data_get($firstViewData, 'school.head_of_school_name', '-'));
        $schoolLogoDataUri = (string) data_get($firstViewData, 'schoolLogoDataUri', '');
        $studentPhotoDataUri = (string) data_get($firstViewData, 'studentPhotoDataUri', '');

        $pageBlocks = [];
        $groupPages = array_chunk($groups, 3);
        foreach ($groupPages as $pageIndex => $groupPage) {
            $groupCells = '';
            for ($i = 0; $i < 3; $i++) {
                if (! isset($groupPage[$i])) {
                    $groupCells .= '<td style="width:33.33%; border:0; padding:0 4px;"></td>';

                    continue;
                }

                $group = $groupPage[$i];
                $sessionName = strtoupper((string) (data_get($group, 'session.academic_year') ?: data_get($group, 'session.session_name', '-')));
                $className = strtoupper((string) data_get($group, 'class.name', '-'));

                $rowsHtml = '';
                foreach ((array) ($group['rows'] ?? []) as $row) {
                    $rowsHtml .= '<tr>'
                        .'<td>'.e(strtoupper((string) ($row['subject_name'] ?? '-'))).'</td>'
                        .'<td style="text-align:center;">'.($row['first_total'] === null ? '-' : (int) $row['first_total']).'</td>'
                        .'<td style="text-align:center;">'.($row['second_total'] === null ? '-' : (int) $row['second_total']).'</td>'
                        .'<td style="text-align:center;">'.($row['third_total'] === null ? '-' : (int) $row['third_total']).'</td>'
                        .'<td style="text-align:center;">'.($row['annual_average'] === null ? '-' : number_format((float) $row['annual_average'], 2)).'</td>'
                        .'<td style="text-align:center;">'.e(strtoupper((string) ($row['annual_grade'] ?? '-'))).'</td>'
                        .'</tr>';
                }

                if ($rowsHtml === '') {
                    $rowsHtml = '<tr><td colspan="6" style="text-align:center;">No graded result.</td></tr>';
                }

                $groupCells .= '<td style="width:33.33%; vertical-align:top; border:0; padding:0 4px;">'
                    .'<div style="border:1px solid #222;">'
                    .'<div style="padding:5px 6px; border-bottom:1px solid #222; font-weight:700; text-align:center;">'
                    .'SESSION: '.e($sessionName).' | CLASS: '.e($className)
                    .'</div>'
                    .'<table style="width:100%; border-collapse:collapse; margin-top:0;">'
                    .'<thead><tr><th style="width:34%;">SUBJECT</th><th style="width:11%; text-align:center;">FIRST</th><th style="width:11%; text-align:center;">SECOND</th><th style="width:11%; text-align:center;">THIRD</th><th style="width:17%; text-align:center;">ANNUAL AVG</th><th style="width:16%; text-align:center;">ANNUAL GRADE</th></tr></thead>'
                    .'<tbody>'.$rowsHtml.'</tbody>'
                    .'</table>'
                    .'</div>'
                    .'</td>';
            }

            $pageBlocks[] = '<div style="'.($pageIndex > 0 ? 'page-break-before: always;' : '').' margin-top:10px;">'
                .'<table style="width:100%; border-collapse:collapse; margin-top:0;"><tr>'
                .$groupCells
                .'</tr></table>'
                .'</div>';
        }

        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Transcript</title>'
            .'<style>'
            .'body{font-family:DejaVu Sans,Arial,sans-serif;font-size:10px;color:#111;}'
            .'.sheet{position:relative;border:1px solid #d1d5db;padding:10px;overflow:hidden;}'
            .'.wm{position:fixed;top:34%;left:50%;width:300px;height:300px;margin-left:-150px;opacity:.06;object-fit:contain;z-index:0;}'
            .'.content{position:relative;z-index:1;}'
            .'h1{margin:0;font-size:18px;text-align:center;}'
            .'h2{margin:3px 0 0 0;font-size:11px;text-align:center;}'
            .'h3{margin:3px 0 8px 0;font-size:11px;text-align:center;letter-spacing:.8px;}'
            .'table{width:100%;border-collapse:collapse;margin-top:8px;}'
            .'th,td{border:1px solid #222;padding:4px;}'
            .'th{background:#f3f4f6;text-align:left;}'
            .'.meta td,.meta th{font-size:10px;}'
            .'.head td{border:1px solid #222;padding:4px;vertical-align:middle;}'
            .'</style></head><body><div class="sheet">'
            .($schoolLogoDataUri !== '' ? '<img class="wm" src="'.e($schoolLogoDataUri).'" alt="" />' : '')
            .'<div class="content">'
            .'<table class="head"><tr>'
            .'<td style="width:82px;text-align:center;">'
            .($studentPhotoDataUri !== '' ? '<img src="'.e($studentPhotoDataUri).'" alt="Student Photo" style="width:72px;height:72px;object-fit:cover;border:1px solid #222;" />' : '<div style="width:72px;height:72px;border:1px solid #222;"></div>')
            .'</td>'
            .'<td>'
            .'<h1>'.e($schoolName).'</h1>'
            .'<h2>'.e($schoolLocation).'</h2>'
            .'<h3>STUDENT TRANSCRIPT</h3>'
            .'</td>'
            .'<td style="width:82px;text-align:center;">'
            .($schoolLogoDataUri !== '' ? '<img src="'.e($schoolLogoDataUri).'" alt="School Logo" style="width:72px;height:72px;object-fit:contain;border:1px solid #222;" />' : '<div style="width:72px;height:72px;border:1px solid #222;"></div>')
            .'</td>'
            .'</tr></table>'
            .'<table class="meta">'
            .'<tr><th style="width:20%;">Student</th><td style="width:30%;">'.e($studentName).'</td><th style="width:20%;">Serial No</th><td style="width:30%;">'.e($studentSerial).'</td></tr>'
            .'<tr><th>Email</th><td colspan="3">'.e($studentEmail).'</td></tr>'
            .'</table>'
            .implode("\n", $pageBlocks)
            .'<table class="meta" style="margin-top:10px;">'
            .'<tr><th style="width:24%;">Head of School Name</th><td>'.e($headName).'</td></tr>'
            .'<tr><th style="width:24%;">Head of School Comment</th><td>'.e($headComment).'</td></tr>'
            .'<tr><th>Class Teacher Comment</th><td>'.e($teacherComment).'</td></tr>'
            .'</table>'
            .'</div></div></body></html>';

        $html = mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8');

        $options = new Options;
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', true);
        $dompdfTempDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'dompdf';
        if (! is_dir($dompdfTempDir)) {
            @mkdir($dompdfTempDir, 0775, true);
        }
        $options->set('tempDir', $dompdfTempDir);
        $options->set('fontDir', $dompdfTempDir);
        $options->set('fontCache', $dompdfTempDir);
        $options->set('chroot', base_path());

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }

    private function sessionsWithTerms(int $schoolId): Collection
    {
        $sessions = AcademicSession::where('school_id', $schoolId)
            ->orderByDesc('id')
            ->get(['id', 'session_name', 'academic_year', 'status']);

        if ($sessions->isEmpty()) {
            return collect();
        }

        $termsBySession = Term::where('school_id', $schoolId)
            ->whereIn('academic_session_id', $sessions->pluck('id')->all())
            ->orderBy('id')
            ->get(['id', 'academic_session_id', 'name', 'is_current'])
            ->groupBy('academic_session_id');

        return $sessions->map(function (AcademicSession $session) use ($termsBySession) {
            $session->terms = $termsBySession->get($session->id, collect());

            return $session;
        });
    }

    private function sessionsPayload(Collection $sessions): array
    {
        return $sessions->map(function (AcademicSession $session) {
            return [
                'id' => (int) $session->id,
                'session_name' => $session->session_name,
                'academic_year' => $session->academic_year,
                'status' => $session->status,
                'is_current' => $session->status === 'current',
                'terms' => collect($session->terms ?? [])->map(function ($term) {
                    return [
                        'id' => (int) $term->id,
                        'name' => $term->name,
                        'is_current' => (bool) $term->is_current,
                    ];
                })->values()->all(),
            ];
        })->values()->all();
    }

    private function resolveSession(Collection $sessions, int $requestedSessionId): ?AcademicSession
    {
        if ($requestedSessionId > 0) {
            $selected = $sessions->firstWhere('id', $requestedSessionId);
            if ($selected) {
                return $selected;
            }
        }

        return $sessions->firstWhere('status', 'current') ?: $sessions->first();
    }

    private function resolveTerms(Collection $sessionTerms, string $scope, int $requestedTermId): Collection
    {
        if ($scope === 'all') {
            return $sessionTerms->values();
        }

        if ($requestedTermId > 0) {
            $selected = $sessionTerms->firstWhere('id', $requestedTermId);
            if ($selected) {
                return collect([$selected]);
            }
        }

        $fallback = $sessionTerms->firstWhere('is_current', true) ?: $sessionTerms->first();

        return $fallback ? collect([$fallback]) : collect();
    }

    private function resolveStudent(int $schoolId, string $email): ?array
    {
        $studentUser = User::where('school_id', $schoolId)
            ->where('role', 'student')
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first(['id', 'name', 'email', 'username', 'school_id', 'photo_path']);

        if (! $studentUser) {
            return null;
        }

        $student = Student::where('school_id', $schoolId)
            ->where('user_id', $studentUser->id)
            ->first();

        if (! $student) {
            return null;
        }

        return [$studentUser, $student];
    }

    private function contextPayload(
        Collection $sessions,
        AcademicSession $selectedSession,
        Collection $selectedTerms,
        string $scope,
        User $studentUser
    ): array {
        $selectedTerm = $selectedTerms->count() === 1 ? $selectedTerms->first() : null;

        return [
            'student' => [
                'id' => (int) $studentUser->id,
                'name' => $studentUser->name,
                'email' => $studentUser->email,
                'username' => $studentUser->username,
            ],
            'scope' => $scope,
            'selected_session' => [
                'id' => (int) $selectedSession->id,
                'session_name' => $selectedSession->session_name,
                'academic_year' => $selectedSession->academic_year,
            ],
            'selected_term' => $selectedTerm ? [
                'id' => (int) $selectedTerm->id,
                'name' => $selectedTerm->name,
            ] : null,
            'sessions' => $this->sessionsPayload($sessions),
        ];
    }

    private function buildTranscriptEntriesAcrossSessions(
        int $schoolId,
        Collection $sessions,
        Student $student,
        User $studentUser,
        $school,
        bool $withEmbeddedAssets = true
    ): array {
        $entries = [];

        $orderedSessions = $sessions->sortBy(function (AcademicSession $session) {
            $year = (string) ($session->academic_year ?? '');
            if (preg_match('/(\d{4})/', $year, $m)) {
                return (int) $m[1];
            }

            return (int) $session->id;
        })->values();

        foreach ($orderedSessions as $session) {
            $sessionTerms = collect($session->terms ?? [])->sortBy('id')->values();
            if ($sessionTerms->isEmpty()) {
                continue;
            }

            $sessionEntries = $this->buildTranscriptEntries(
                $schoolId,
                $session,
                $sessionTerms,
                $student,
                $studentUser,
                $school,
                $withEmbeddedAssets
            );

            foreach ($sessionEntries as $entry) {
                $entries[] = $entry;
            }
        }

        return $this->sortTranscriptEntries($entries);
    }

    private function sortTranscriptEntries(array $entries): array
    {
        usort($entries, function (array $a, array $b) {
            $classRankA = $this->classSortRank((string) ($a['class']['name'] ?? ''), (string) ($a['class']['level'] ?? ''));
            $classRankB = $this->classSortRank((string) ($b['class']['name'] ?? ''), (string) ($b['class']['level'] ?? ''));
            if ($classRankA !== $classRankB) {
                return $classRankA <=> $classRankB;
            }

            $termRankA = $this->termSortRank((string) ($a['term']['name'] ?? ''));
            $termRankB = $this->termSortRank((string) ($b['term']['name'] ?? ''));
            if ($termRankA !== $termRankB) {
                return $termRankA <=> $termRankB;
            }

            $sessionRankA = $this->sessionSortRank(
                (string) ($a['session']['academic_year'] ?? ''),
                (int) ($a['session']['id'] ?? 0)
            );
            $sessionRankB = $this->sessionSortRank(
                (string) ($b['session']['academic_year'] ?? ''),
                (int) ($b['session']['id'] ?? 0)
            );
            if ($sessionRankA !== $sessionRankB) {
                return $sessionRankA <=> $sessionRankB;
            }

            return strcmp(
                strtolower((string) ($a['class']['name'] ?? '')),
                strtolower((string) ($b['class']['name'] ?? ''))
            );
        });

        return $entries;
    }

    private function sessionSortRank(string $academicYear, int $fallbackId): int
    {
        if (preg_match('/(\d{4})/', $academicYear, $m)) {
            return (int) $m[1];
        }

        return $fallbackId;
    }

    private function classSortRank(string $className, string $classLevel): int
    {
        $name = strtolower(trim($className));
        $level = strtolower(trim($classLevel));

        $num = 0;
        if (preg_match('/(\d{1,2})/', $name, $n)) {
            $num = (int) $n[1];
        }

        if (preg_match('/\b(jss?|js|junior\s*secondary)\b/', $name)) {
            return 300 + ($num > 0 ? $num : 99);
        }
        if (preg_match('/\b(sss?|ss|senior\s*secondary)\b/', $name)) {
            return 400 + ($num > 0 ? $num : 99);
        }
        if (preg_match('/\b(primary|pry|pri)\b/', $name) || $level === 'primary') {
            return 200 + ($num > 0 ? $num : 99);
        }
        if (preg_match('/\b(nursery|creche|kg|kindergarten)\b/', $name) || $level === 'nursery') {
            return 100 + ($num > 0 ? $num : 99);
        }
        if ($level === 'secondary') {
            return 350 + ($num > 0 ? $num : 99);
        }

        return 900 + ($num > 0 ? $num : 99);
    }

    private function termSortRank(string $termName): int
    {
        $name = strtolower(trim($termName));
        if (str_contains($name, 'first') || preg_match('/\b1(st)?\b/', $name)) {
            return 1;
        }
        if (str_contains($name, 'second') || preg_match('/\b2(nd)?\b/', $name)) {
            return 2;
        }
        if (str_contains($name, 'third') || preg_match('/\b3(rd)?\b/', $name)) {
            return 3;
        }

        return 9;
    }

    private function buildTranscriptEntries(
        int $schoolId,
        AcademicSession $session,
        Collection $terms,
        Student $student,
        User $studentUser,
        $school,
        bool $withEmbeddedAssets = true
    ): array {
        $entries = [];
        $studentPhotoPath = $student?->photo_path ?: $studentUser?->photo_path;

        foreach ($terms as $term) {
            $classId = $this->resolveClassIdForTerm(
                $schoolId,
                (int) $session->id,
                (int) $term->id,
                (int) $student->id
            );
            if (! $classId) {
                continue;
            }

            $class = SchoolClass::where('id', $classId)
                ->where('school_id', $schoolId)
                ->where('academic_session_id', $session->id)
                ->first();
            if (! $class) {
                continue;
            }

            $rows = $this->subjectRows($schoolId, (int) $class->id, (int) $term->id, (int) $student->id, $school, $class);
            $gradedRows = array_values(array_filter($rows, function (array $row) {
                return (bool) ($row['has_result'] ?? false);
            }));

            $behaviour = StudentBehaviourRating::where('school_id', $schoolId)
                ->where('class_id', $class->id)
                ->where('term_id', $term->id)
                ->where('student_id', $student->id)
                ->first();

            $attendance = StudentAttendance::where('school_id', $schoolId)
                ->where('class_id', $class->id)
                ->where('term_id', $term->id)
                ->where('student_id', $student->id)
                ->first();

            $attendanceSetting = TermAttendanceSetting::where('school_id', $schoolId)
                ->where('class_id', $class->id)
                ->where('term_id', $term->id)
                ->first();

            $classTeacher = $this->resolveClassTeacherForStudentTerm(
                $schoolId,
                $class,
                (int) $student->id,
                (int) $term->id
            );

            $totalScore = round((float) collect($gradedRows)->sum('total'), 1);
            $subjectCount = max(1, count($gradedRows));
            $averageScore = (float) round($totalScore / $subjectCount, 2);
            $overallGrade = $this->gradeFromTotal($schoolId, (float) $averageScore);

            $teacherComment = (string) ($attendance?->comment ?? '');
            if ($teacherComment === '') {
                $teacherComment = $this->defaultTeacherComment((int) round($averageScore));
            }
            $schoolHeadComment = $this->defaultHeadComment((int) round($averageScore));

            $behaviourTraits = BehaviourSchema::traits(
                $behaviour,
                $school?->behaviour_schema,
                $school?->behaviour_rating_format
            );

            $viewData = [
                'school' => $school,
                'session' => $session,
                'term' => $term,
                'class' => $class,
                'student' => $student,
                'studentUser' => $studentUser,
                'rows' => $rows,
                'totalScore' => $totalScore,
                'averageScore' => $averageScore,
                'overallGrade' => $overallGrade,
                'attendance' => $attendance,
                'attendanceSetting' => $attendanceSetting,
                'nextTermBeginDate' => $attendanceSetting?->next_term_begin_date,
                'teacherComment' => $teacherComment,
                'schoolHeadComment' => $schoolHeadComment,
                'classTeacher' => $classTeacher,
                'behaviourTraits' => $behaviourTraits,
                'schoolLogoDataUri' => $withEmbeddedAssets ? $this->toDataUri($school?->logo_path) : null,
                'studentPhotoDataUri' => $withEmbeddedAssets ? $this->toDataUri($studentPhotoPath) : null,
                'headSignatureDataUri' => $withEmbeddedAssets ? $this->toDataUri($school?->head_signature_path) : null,
            ];

            $entries[] = [
                'session' => [
                    'id' => (int) $session->id,
                    'session_name' => $session->session_name,
                    'academic_year' => $session->academic_year,
                ],
                'term' => [
                    'id' => (int) $term->id,
                    'name' => $term->name,
                    'is_current' => (bool) $term->is_current,
                ],
                'class' => [
                    'id' => (int) $class->id,
                    'name' => $class->name,
                    'level' => $class->level,
                ],
                'summary' => [
                    'subjects_count' => count($gradedRows),
                    'total_score' => $totalScore,
                    'average_score' => $averageScore,
                    'overall_grade' => $overallGrade,
                ],
                'is_graded' => count($gradedRows) > 0,
                'rows' => $rows,
                'view_data' => $viewData,
            ];
        }

        return $entries;
    }

    private function resolveClassIdForTerm(
        int $schoolId,
        int $sessionId,
        int $termId,
        int $studentId
    ): ?int {
        $classFromResults = DB::table('results')
            ->join('term_subjects', 'term_subjects.id', '=', 'results.term_subject_id')
            ->where('results.school_id', $schoolId)
            ->where('results.student_id', $studentId)
            ->where('term_subjects.term_id', $termId)
            ->when(Schema::hasColumn('term_subjects', 'school_id'), function ($q) use ($schoolId) {
                $q->where('term_subjects.school_id', $schoolId);
            })
            ->orderByDesc('results.id')
            ->value('term_subjects.class_id');

        if ($classFromResults) {
            return (int) $classFromResults;
        }

        $classFromClassStudents = DB::table('class_students')
            ->where('school_id', $schoolId)
            ->where('student_id', $studentId)
            ->where('academic_session_id', $sessionId)
            ->orderByDesc('id')
            ->value('class_id');

        if ($classFromClassStudents) {
            return (int) $classFromClassStudents;
        }

        $classFromEnrollmentTerm = Enrollment::query()
            ->where('enrollments.student_id', $studentId)
            ->where('enrollments.term_id', $termId)
            ->when(Schema::hasColumn('enrollments', 'school_id'), function ($q) use ($schoolId) {
                $q->where('enrollments.school_id', $schoolId);
            })
            ->orderByDesc('enrollments.id')
            ->value('enrollments.class_id');

        if ($classFromEnrollmentTerm) {
            return (int) $classFromEnrollmentTerm;
        }

        $classFromEnrollmentSession = Enrollment::query()
            ->where('enrollments.student_id', $studentId)
            ->join('terms', 'terms.id', '=', 'enrollments.term_id')
            ->where('terms.academic_session_id', $sessionId)
            ->when(Schema::hasColumn('enrollments', 'school_id'), function ($q) use ($schoolId) {
                $q->where('enrollments.school_id', $schoolId);
            })
            ->orderByDesc('enrollments.id')
            ->value('enrollments.class_id');

        return $classFromEnrollmentSession ? (int) $classFromEnrollmentSession : null;
    }

    private function subjectRows(
        int $schoolId,
        int $classId,
        int $termId,
        int $studentId,
        ?School $school = null,
        ?SchoolClass $class = null
    ): array {
        $school ??= School::find($schoolId);
        $class ??= SchoolClass::where('id', $classId)->where('school_id', $schoolId)->first();
        $assessmentSchema = AssessmentSchema::schemaForTemplateClass(
            $school?->assessment_schema,
            $class?->level,
            $class?->name,
            $school?->result_template_config,
            $school?->class_templates
        );
        $hasClassicComponents = Schema::hasColumn('results', 'classic_components');
        $hasAssessmentProfile = Schema::hasColumn('results', 'assessment_profile');
        $termIsCurrent = (bool) Term::query()->where('id', $termId)->value('is_current');
        $subjects = TermSubject::query()
            ->where('term_subjects.school_id', $schoolId)
            ->where('term_subjects.class_id', $classId)
            ->where('term_subjects.term_id', $termId)
            ->when(Schema::hasColumn('term_subjects', 'is_active'), fn ($query) => $query->where('term_subjects.is_active', true))
            ->when($termIsCurrent, fn ($query) => $query->whereNotNull('term_subjects.teacher_user_id'))
            ->join('subjects', 'subjects.id', '=', 'term_subjects.subject_id')
            ->when(
                $termIsCurrent && Schema::hasTable('student_subject_exclusions'),
                function ($query) use ($schoolId, $class, $studentId) {
                    $query->leftJoin('student_subject_exclusions', function ($join) use ($schoolId, $class, $studentId) {
                        $join->on('student_subject_exclusions.class_id', '=', 'term_subjects.class_id')
                            ->on('student_subject_exclusions.subject_id', '=', 'term_subjects.subject_id')
                            ->where('student_subject_exclusions.school_id', '=', $schoolId)
                            ->where('student_subject_exclusions.academic_session_id', '=', (int) $class->academic_session_id)
                            ->where('student_subject_exclusions.class_id', '=', $class->id)
                            ->where('student_subject_exclusions.student_id', '=', $studentId);
                    })->whereNull('student_subject_exclusions.id');
                }
            )
            ->leftJoin('results', function ($join) use ($studentId) {
                $join->on('results.term_subject_id', '=', 'term_subjects.id')
                    ->where('results.student_id', '=', $studentId);
            })
            ->select([
                'term_subjects.id as term_subject_id',
                'subjects.name as subject_name',
                'subjects.code as subject_code',
                'results.id as result_id',
                'results.student_id as result_student_id',
                'results.ca',
                ...(Schema::hasColumn('results', 'ca_breakdown') ? ['results.ca_breakdown'] : [DB::raw('NULL as ca_breakdown')]),
                'results.exam',
                ...($hasClassicComponents ? ['results.classic_components'] : [DB::raw('NULL as classic_components')]),
                ...($hasAssessmentProfile ? ['results.assessment_profile'] : [DB::raw('NULL as assessment_profile')]),
                'results.created_at as result_created_at',
                'results.updated_at as result_updated_at',
            ])
            ->orderBy('subjects.name')
            ->get();

        $termSubjectIds = $subjects->pluck('term_subject_id')->map(fn ($id) => (int) $id)->all();
        $subjectStats = $this->buildSubjectStats($schoolId, $termSubjectIds, $assessmentSchema);

        return $subjects
            ->map(function ($r) use ($subjectStats, $studentId, $schoolId, $assessmentSchema) {
                $rowSchema = AssessmentSchema::schemaForResult($r->assessment_profile ?? null, $assessmentSchema);
                $hasResult = $this->isResultRecordGraded(
                    $r->result_id ?? null,
                    $r->ca ?? null,
                    $r->exam ?? null,
                    $r->result_created_at ?? null,
                    $r->result_updated_at ?? null,
                    $r->classic_components ?? null
                );
                $caBreakdown = AssessmentSchema::normalizeBreakdown(
                    $r->ca_breakdown ?? null,
                    $rowSchema,
                    (float) ($r->ca ?? 0)
                );
                $ca = AssessmentSchema::breakdownTotal($caBreakdown);
                $exam = max(0, min((float) $rowSchema['exam_max'], (float) ($r->exam ?? 0)));
                $total = AssessmentSchema::totalFromScores(
                    $caBreakdown,
                    $ca,
                    $exam,
                    $r->classic_components ?? null,
                    $rowSchema
                );
                $termSubjectId = (int) $r->term_subject_id;
                $stats = $subjectStats[$termSubjectId] ?? null;
                $position = $stats['positions'][$studentId] ?? null;

                return [
                    'term_subject_id' => $termSubjectId,
                    'subject_name' => $r->subject_name,
                    'subject_code' => $r->subject_code,
                    'has_result' => $hasResult,
                    'ca' => $hasResult ? $ca : '-',
                    'exam' => $hasResult ? $exam : '-',
                    'classic_components' => ClassicResultComponents::normalize($r->classic_components ?? null, $rowSchema),
                    'total' => $hasResult ? $total : '-',
                    'min_score' => $hasResult ? ($stats['min_score'] ?? 0) : '-',
                    'max_score' => $hasResult ? ($stats['max_score'] ?? 0) : '-',
                    'class_average' => $hasResult ? ($stats['class_average'] ?? 0) : '-',
                    'position' => $hasResult ? $position : null,
                    'position_label' => ($position && $hasResult) ? $this->ordinalPosition($position) : '-',
                    'grade' => $hasResult ? $this->gradeFromTotal($schoolId, $total) : '-',
                    'remark' => $hasResult ? $this->remarkFromTotal($schoolId, $total) : '-',
                ];
            })
            ->values()
            ->all();
    }

    private function filterGradedEntries(array $entries): array
    {
        return array_values(array_filter($entries, function (array $entry) {
            if (! empty($entry['is_graded'])) {
                return true;
            }

            foreach ((array) ($entry['rows'] ?? []) as $row) {
                if (! empty($row['has_result'])) {
                    return true;
                }
            }

            return false;
        }));
    }

    private function groupEntriesBySessionClass(array $entries, int $schoolId): array
    {
        $groups = [];

        foreach ($entries as $entry) {
            $sessionId = (int) data_get($entry, 'session.id', 0);
            $classId = (int) data_get($entry, 'class.id', 0);
            $groupKey = $sessionId.'|'.$classId;

            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'session' => (array) ($entry['session'] ?? []),
                    'class' => (array) ($entry['class'] ?? []),
                    'subjects' => [],
                ];
            }

            $termName = (string) data_get($entry, 'term.name', '');
            $termRank = $this->termSortRank($termName);
            $termSlot = match ($termRank) {
                1 => 'first',
                2 => 'second',
                3 => 'third',
                default => null,
            };

            if ($termSlot === null) {
                continue;
            }

            foreach ((array) ($entry['rows'] ?? []) as $row) {
                if (empty($row['has_result'])) {
                    continue;
                }

                $subjectName = trim((string) ($row['subject_name'] ?? ''));
                if ($subjectName === '') {
                    continue;
                }

                $subjectKey = strtolower($subjectName).'|'.strtolower((string) ($row['subject_code'] ?? ''));
                if (! isset($groups[$groupKey]['subjects'][$subjectKey])) {
                    $groups[$groupKey]['subjects'][$subjectKey] = [
                        'subject_name' => $subjectName,
                        'subject_code' => (string) ($row['subject_code'] ?? ''),
                        'first_total' => null,
                        'second_total' => null,
                        'third_total' => null,
                    ];
                }

                $groups[$groupKey]['subjects'][$subjectKey][$termSlot.'_total'] = (float) ($row['total'] ?? 0);
            }
        }

        $result = [];
        foreach ($groups as $group) {
            $rows = array_values($group['subjects']);
            usort($rows, function (array $a, array $b) {
                return strcasecmp((string) ($a['subject_name'] ?? ''), (string) ($b['subject_name'] ?? ''));
            });

            foreach ($rows as &$row) {
                $scores = array_values(array_filter([
                    $row['first_total'] ?? null,
                    $row['second_total'] ?? null,
                    $row['third_total'] ?? null,
                ], fn ($v) => $v !== null));

                $annualAverage = ! empty($scores)
                    ? (float) round(array_sum($scores) / count($scores), 2)
                    : null;
                $row['annual_average'] = $annualAverage;
                $row['annual_grade'] = $annualAverage !== null
                    ? $this->gradeFromTotal($schoolId, (float) $annualAverage)
                    : '-';
            }
            unset($row);

            $group['rows'] = $rows;
            $group['subjects_count'] = count($rows);
            unset($group['subjects']);

            $result[] = $group;
        }

        usort($result, function (array $a, array $b) {
            $classRankA = $this->classSortRank((string) data_get($a, 'class.name', ''), (string) data_get($a, 'class.level', ''));
            $classRankB = $this->classSortRank((string) data_get($b, 'class.name', ''), (string) data_get($b, 'class.level', ''));
            if ($classRankA !== $classRankB) {
                return $classRankA <=> $classRankB;
            }

            $sessionRankA = $this->sessionSortRank(
                (string) data_get($a, 'session.academic_year', ''),
                (int) data_get($a, 'session.id', 0)
            );
            $sessionRankB = $this->sessionSortRank(
                (string) data_get($b, 'session.academic_year', ''),
                (int) data_get($b, 'session.id', 0)
            );
            if ($sessionRankA !== $sessionRankB) {
                return $sessionRankA <=> $sessionRankB;
            }

            return strcasecmp((string) data_get($a, 'class.name', ''), (string) data_get($b, 'class.name', ''));
        });

        return $result;
    }

    private function buildSubjectStats(int $schoolId, array $termSubjectIds, array $assessmentSchema): array
    {
        if (empty($termSubjectIds)) {
            return [];
        }

        $rowsQuery = DB::table('results')
            ->where('results.school_id', $schoolId)
            ->whereIn('results.term_subject_id', $termSubjectIds)
            ->join('term_subjects', 'term_subjects.id', '=', 'results.term_subject_id')
            ->join('terms', 'terms.id', '=', 'term_subjects.term_id');

        if (Schema::hasTable('student_subject_exclusions')) {
            $rowsQuery
                ->leftJoin('student_subject_exclusions', function ($join) use ($schoolId) {
                    $join->on('student_subject_exclusions.student_id', '=', 'results.student_id')
                        ->on('student_subject_exclusions.class_id', '=', 'term_subjects.class_id')
                        ->on('student_subject_exclusions.subject_id', '=', 'term_subjects.subject_id')
                        ->on('student_subject_exclusions.academic_session_id', '=', 'terms.academic_session_id')
                        ->where('student_subject_exclusions.school_id', '=', $schoolId);
                })
                ->where(function ($query) {
                    $query->where('terms.is_current', false)
                        ->orWhereNull('student_subject_exclusions.id');
                });
        }

        $rows = $rowsQuery->select([
                'results.id',
                'results.term_subject_id',
                'results.student_id',
                'results.ca',
                ...(Schema::hasColumn('results', 'ca_breakdown') ? ['results.ca_breakdown'] : [DB::raw('NULL as ca_breakdown')]),
                'results.exam',
                ...(Schema::hasColumn('results', 'classic_components') ? ['results.classic_components'] : [DB::raw('NULL as classic_components')]),
                ...(Schema::hasColumn('results', 'assessment_profile') ? ['results.assessment_profile'] : [DB::raw('NULL as assessment_profile')]),
                'results.created_at',
                'results.updated_at',
            ])
            ->get();

        $gradedRows = $rows->filter(function ($row) {
            return $this->isResultRecordGraded(
                $row->id ?? null,
                $row->ca ?? null,
                $row->exam ?? null,
                $row->created_at ?? null,
                $row->updated_at ?? null,
                $row->classic_components ?? null
            );
        });

        $grouped = $gradedRows->groupBy(fn ($r) => (int) $r->term_subject_id);
        $stats = [];

        foreach ($grouped as $termSubjectId => $subjectRows) {
            $totals = $subjectRows
                ->map(function ($row) use ($assessmentSchema) {
                    return [
                        'student_id' => (int) $row->student_id,
                        'total' => AssessmentSchema::totalForResult(
                            $row->ca_breakdown ?? null,
                            $row->ca ?? 0,
                            $row->exam ?? 0,
                            $row->classic_components ?? null,
                            $row->assessment_profile ?? null,
                            $assessmentSchema
                        ),
                    ];
                })
                ->values();

            if ($totals->isEmpty()) {
                $stats[(int) $termSubjectId] = [
                    'min_score' => 0,
                    'max_score' => 0,
                    'class_average' => 0,
                    'positions' => [],
                ];

                continue;
            }

            $minScore = round((float) $totals->min('total'), 1);
            $maxScore = round((float) $totals->max('total'), 1);
            $classAverage = (float) round((float) $totals->avg('total'), 2);

            $sorted = $totals->sortByDesc('total')->values();
            $positions = [];
            $previousTotal = null;
            $previousRank = 0;

            foreach ($sorted as $index => $row) {
                $rank = ($previousTotal !== null && $row['total'] === $previousTotal)
                    ? $previousRank
                    : ($index + 1);

                $positions[$row['student_id']] = $rank;
                $previousTotal = $row['total'];
                $previousRank = $rank;
            }

            $stats[(int) $termSubjectId] = [
                'min_score' => $minScore,
                'max_score' => $maxScore,
                'class_average' => $classAverage,
                'positions' => $positions,
            ];
        }

        return $stats;
    }

    private function isResultRecordGraded(
        $resultId,
        $ca,
        $exam,
        $createdAt,
        $updatedAt,
        $classicComponents = null
    ): bool {
        if (empty($resultId)) {
            return false;
        }

        $caScore = (float) ($ca ?? 0);
        $examScore = (float) ($exam ?? 0);
        if (($caScore + $examScore) > 0 || ClassicResultComponents::hasEnteredScores($classicComponents)) {
            return true;
        }

        if (empty($createdAt) || empty($updatedAt)) {
            return false;
        }

        $createdTs = strtotime((string) $createdAt);
        $updatedTs = strtotime((string) $updatedAt);

        return $createdTs !== false && $updatedTs !== false && $updatedTs > $createdTs;
    }

    private function gradingSchemaForSchool(int $schoolId): array
    {
        static $cache = [];

        if (isset($cache[$schoolId])) {
            return $cache[$schoolId];
        }

        $schema = School::where('id', $schoolId)->value('grading_schema');
        $cache[$schoolId] = GradingSchema::normalize($schema);

        return $cache[$schoolId];
    }

    private function gradeFromTotal(int $schoolId, float $total): string
    {
        return GradingSchema::gradeForTotal($this->gradingSchemaForSchool($schoolId), $total);
    }

    private function remarkFromTotal(int $schoolId, float $total): string
    {
        return GradingSchema::remarkForTotal($this->gradingSchemaForSchool($schoolId), $total);
    }

    private function ordinalPosition(int $position): string
    {
        if ($position <= 0) {
            return '-';
        }

        $mod100 = $position % 100;
        if ($mod100 >= 11 && $mod100 <= 13) {
            return $position.'th';
        }

        return match ($position % 10) {
            1 => $position.'st',
            2 => $position.'nd',
            3 => $position.'rd',
            default => $position.'th',
        };
    }

    private function defaultTeacherComment(int $score): string
    {
        return match (true) {
            $score >= 70 => 'Excellent performance. Keep maintaining this standard.',
            $score >= 60 => 'Very good result. Keep pushing for excellence.',
            $score >= 50 => 'Good effort. More consistency is needed.',
            $score >= 40 => 'Fair performance. Needs more attention and practice.',
            $score >= 30 => 'Below average performance. Improvement is required.',
            default => 'Poor performance. Immediate intervention is advised.',
        };
    }

    private function defaultHeadComment(int $score): string
    {
        return match (true) {
            $score >= 70 => 'Impressive performance. Keep aiming higher and stay focused.',
            $score >= 60 => 'Very good result. With more effort, you can reach excellent level.',
            $score >= 50 => 'Good progress. Stay consistent and improve in weaker subjects.',
            $score >= 40 => 'You can do better. More reading and guidance are needed.',
            $score >= 30 => 'Significant improvement is required. Parents and teachers should monitor closely.',
            default => 'Performance is below expectation. Immediate academic support is required.',
        };
    }

    private function toDataUri(?string $storagePath): ?string
    {
        try {
            if (! $storagePath) {
                return null;
            }

            $fullPath = Storage::disk('public')->path($storagePath);
            if (! is_file($fullPath)) {
                return null;
            }

            // Oversized images can break Dompdf on lower-memory servers.
            $size = @filesize($fullPath);
            if (is_int($size) && $size > 700 * 1024) {
                return null;
            }

            $mime = strtolower((string) (mime_content_type($fullPath) ?: ''));
            $allowedMimes = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/bmp'];
            if (! in_array($mime, $allowedMimes, true)) {
                return null;
            }

            $binary = @file_get_contents($fullPath);
            if (! is_string($binary) || $binary === '') {
                return null;
            }

            $base64 = base64_encode($binary);

            return "data:{$mime};base64,{$base64}";
        } catch (Throwable $e) {
            Log::warning('Failed to build transcript image data URI', [
                'path' => $storagePath,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
