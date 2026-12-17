<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateStudentResultPdfJob;
use App\Models\AcademicSession;
use App\Models\GeneratedDocument;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\School;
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
use App\Support\CommentOnlySchema;
use App\Support\GradingSchema;
use App\Support\ResultPdfTemplate;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ResultsController extends Controller
{
    private const RESULT_TYPE_TERM = 'term';
    private const RESULT_TYPE_CUMULATIVE = 'cumulative';

    private function resolveClassTeacherForStudentTerm(
        int $schoolId,
        SchoolClass $class,
        int $studentId,
        int $termId
    ): ?User {
        if (!empty($class->class_teacher_user_id)) {
            $teacher = User::where('id', (int) $class->class_teacher_user_id)
                ->where('school_id', $schoolId)
                ->first(['id', 'name', 'email']);
            if ($teacher) {
                return $teacher;
            }
        }

        if (
            !Schema::hasTable('class_departments')
            || !Schema::hasColumn('class_departments', 'class_teacher_user_id')
            || !Schema::hasColumn('enrollments', 'department_id')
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

            if (!empty($teacherUserId)) {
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
            ->map(fn($id) => (int) $id)
            ->filter(fn($id) => $id > 0)
            ->values();

        if ($candidateTeacherIds->count() === 1) {
            return User::where('id', (int) $candidateTeacherIds->first())
                ->where('school_id', $schoolId)
                ->first(['id', 'name', 'email']);
        }

        return null;
    }

    private function currentSessionClassIds(int $schoolId, int $sessionId, int $studentId): array
    {
        $classIds = DB::table('class_students')
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $sessionId)
            ->where('student_id', $studentId)
            ->pluck('class_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        // Keep historical enrolments and saved results visible if class assignment data is incomplete.
        $enrollmentsQuery = Enrollment::query()
            ->where('enrollments.student_id', $studentId)
            ->join('terms', 'terms.id', '=', 'enrollments.term_id')
            ->where('terms.academic_session_id', $sessionId);

        if (Schema::hasColumn('enrollments', 'school_id')) {
            $enrollmentsQuery->where('enrollments.school_id', $schoolId);
        }

        $enrollmentClassIds = $enrollmentsQuery
            ->distinct()
            ->pluck('enrollments.class_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $resultClassIds = DB::table('results')
            ->join('term_subjects', 'term_subjects.id', '=', 'results.term_subject_id')
            ->join('terms', 'terms.id', '=', 'term_subjects.term_id')
            ->where('results.school_id', $schoolId)
            ->where('results.student_id', $studentId)
            ->where('terms.school_id', $schoolId)
            ->where('terms.academic_session_id', $sessionId)
            ->when(Schema::hasColumn('term_subjects', 'school_id'), function ($query) use ($schoolId) {
                $query->where('term_subjects.school_id', $schoolId);
            })
            ->distinct()
            ->pluck('term_subjects.class_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        return collect([$classIds, $enrollmentClassIds, $resultClassIds])
            ->flatten()
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    private function resultPeriodIsOpen(?School $school, AcademicSession $session, Term $term): bool
    {
        if ((string) $session->status !== 'current') {
            return true;
        }

        if (Schema::hasColumn('terms', 'is_current') && !(bool) ($term->is_current ?? false)) {
            return true;
        }

        return $school?->resultsArePublished() ?? false;
    }

    private function resultLockedMessage(AcademicSession $session, Term $term): string
    {
        return (string) $session->status === 'current' && (bool) ($term->is_current ?? false)
            ? 'Current term result has not been published yet. Please check back later.'
            : 'This result is not available yet.';
    }

    private function resolveStudentResultSelection(User $user, int $classId, int $termId): array
    {
        $schoolId = (int) $user->school_id;
        $school = $user->school ?: $user->school()->first();

        $student = Student::where('user_id', $user->id)
            ->where('school_id', $schoolId)
            ->first();
        if (!$student) {
            throw new \RuntimeException('Student record not found.');
        }

        $term = Term::where('id', $termId)
            ->where('school_id', $schoolId)
            ->first();
        if (!$term) {
            throw new \RuntimeException('Term not found.');
        }

        $session = AcademicSession::where('id', (int) $term->academic_session_id)
            ->where('school_id', $schoolId)
            ->first();
        if (!$session) {
            throw new \RuntimeException('Academic session not found.');
        }

        $classIds = $this->currentSessionClassIds($schoolId, (int) $session->id, (int) $student->id);
        if (!in_array($classId, $classIds, true)) {
            throw new \RuntimeException('You are not enrolled in the selected class for this session.');
        }

        $class = SchoolClass::where('id', $classId)
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $session->id)
            ->first();
        if (!$class) {
            throw new \RuntimeException('Class not found.');
        }

        if (!$this->resultPeriodIsOpen($school, $session, $term)) {
            throw new \RuntimeException($this->resultLockedMessage($session, $term));
        }

        return [$school, $student, $session, $term, $class];
    }

    private function normalizeResultType(?string $value): string
    {
        return strtolower(trim((string) $value)) === self::RESULT_TYPE_CUMULATIVE
            ? self::RESULT_TYPE_CUMULATIVE
            : self::RESULT_TYPE_TERM;
    }

    private function termOrderFromName(?string $name): ?int
    {
        $value = strtolower(trim((string) $name));
        if ($value === '') {
            return null;
        }

        return match (true) {
            str_contains($value, 'first') || preg_match('/(^|\D)1(st)?(\D|$)/', $value) === 1 => 1,
            str_contains($value, 'second') || preg_match('/(^|\D)2(nd)?(\D|$)/', $value) === 1 => 2,
            str_contains($value, 'third') || str_contains($value, 'three') || preg_match('/(^|\D)3(rd)?(\D|$)/', $value) === 1 => 3,
            default => null,
        };
    }

    private function termSupportsCumulative(Term $term): bool
    {
        return $this->termOrderFromName($term->name) === 3;
    }

    private function assertCumulativeTerm(string $resultType, Term $term): void
    {
        if ($resultType === self::RESULT_TYPE_CUMULATIVE && !$this->termSupportsCumulative($term)) {
            throw new \InvalidArgumentException('Cumulative result is only available for third term.');
        }
    }

    private function resultPdfTemplateForSchool(?School $school, string $resultType, Term $term): array
    {
        return ResultPdfTemplate::forPdf(
            $school?->result_template_config,
            $this->normalizeResultType($resultType),
            $term->name ?? null
        );
    }

    private function scoreNumber(mixed $value): ?float
    {
        if ($value === null || $value === '' || $value === '-') {
            return null;
        }

        return is_numeric($value) ? (float) $value : null;
    }

    private function addThirdTermPreviousTotalsToRows(
        int $schoolId,
        int $classId,
        AcademicSession $session,
        Term $term,
        int $studentId,
        string $resultType,
        ?School $school,
        array $rows,
        ?array $resultTemplate = null
    ): array {
        $resultType = $this->normalizeResultType($resultType);
        $resultTemplate ??= $this->resultPdfTemplateForSchool($school, $resultType, $term);

        if (
            $resultType !== self::RESULT_TYPE_TERM
            || !(bool) ($resultTemplate['show_third_term_previous_totals'] ?? false)
        ) {
            return $rows;
        }

        $cumulativeRowsBySubject = collect(
            $this->cumulativeSubjectRows($schoolId, $classId, $session, $term, $studentId)
        )->keyBy(fn ($row) => (int) ($row['subject_id'] ?? 0));

        return collect($rows)
            ->map(function (array $row) use ($cumulativeRowsBySubject, $schoolId) {
                $subjectId = (int) ($row['subject_id'] ?? 0);
                $cumulativeRow = $subjectId > 0 ? $cumulativeRowsBySubject->get($subjectId) : null;
                $firstScore = $this->scoreNumber($cumulativeRow['first_term_score'] ?? $cumulativeRow['first_term_total'] ?? null);
                $secondScore = $this->scoreNumber($cumulativeRow['second_term_score'] ?? $cumulativeRow['second_term_total'] ?? null);
                $thirdScore = $this->scoreNumber($cumulativeRow['third_term_score'] ?? $cumulativeRow['third_term_total'] ?? $row['total'] ?? null);
                $availableScores = array_values(array_filter(
                    [$firstScore, $secondScore, $thirdScore],
                    fn ($score) => $score !== null
                ));
                $combinedTotal = !empty($availableScores) ? round(array_sum($availableScores), 2) : null;
                $combinedAverage = $combinedTotal !== null ? round($combinedTotal / count($availableScores), 2) : null;

                return array_merge($row, [
                    'first_term_total' => $cumulativeRow['first_term_total'] ?? '-',
                    'second_term_total' => $cumulativeRow['second_term_total'] ?? '-',
                    'third_term_total' => $cumulativeRow['third_term_total'] ?? ($row['total'] ?? '-'),
                    'combined_total_score' => $this->formatCumulativeScore($combinedTotal),
                    'combined_average' => $this->formatCumulativeScore($combinedAverage),
                    'third_term_combined_grade' => $combinedAverage !== null
                        ? $this->gradeFromTotal($schoolId, (float) $combinedAverage)
                        : ($row['grade'] ?? '-'),
                    'third_term_combined_remark' => $combinedAverage !== null
                        ? $this->remarkFromTotal($schoolId, (float) $combinedAverage)
                        : ($row['remark'] ?? '-'),
                ]);
            })
            ->values()
            ->all();
    }

    private function resolveCurrentTermId(int $schoolId, int $sessionId): ?int
    {
        if (Schema::hasColumn('terms', 'is_current')) {
            $current = Term::where('school_id', $schoolId)
                ->where('academic_session_id', $sessionId)
                ->where('is_current', true)
                ->first();
            if ($current) return (int)$current->id;
        }

        $fallback = Term::where('school_id', $schoolId)
            ->where('academic_session_id', $sessionId)
            ->orderBy('id')
            ->first();

        return $fallback ? (int)$fallback->id : null;
    }

    // GET /api/student/results/classes
    public function classes(Request $request)
    {
        $user = $request->user();
        abort_unless($user->role === 'student', 403);

        $schoolId = (int) $user->school_id;
        $school = $user->school ?: $user->school()->first();

        $student = Student::where('user_id', $user->id)
            ->where('school_id', $schoolId)
            ->first();

        if (!$student) {
            return response()->json(['data' => []]);
        }

        $items = [];
        $sessions = AcademicSession::where('school_id', $schoolId)
            ->orderByDesc('id')
            ->get(['id', 'session_name', 'academic_year', 'status']);

        foreach ($sessions as $session) {
            $classIds = $this->currentSessionClassIds($schoolId, (int) $session->id, (int) $student->id);
            if (empty($classIds)) {
                continue;
            }

            $classes = SchoolClass::where('school_id', $schoolId)
                ->where('academic_session_id', $session->id)
                ->whereIn('id', $classIds)
                ->orderBy('level')
                ->orderBy('name')
                ->get(['id', 'name', 'level'])
                ->keyBy('id');

            $terms = Term::where('school_id', $schoolId)
                ->where('academic_session_id', $session->id)
                ->orderBy('id')
                ->get(['id', 'name', 'is_current']);

            $preferredResultClassIdByTerm = [];
            $sessionHasResultRecord = false;
            $sessionScoredClassId = null;
            if ($terms->isNotEmpty()) {
                $resultRows = DB::table('results')
                    ->join('term_subjects', 'term_subjects.id', '=', 'results.term_subject_id')
                    ->where('results.school_id', $schoolId)
                    ->where('results.student_id', (int) $student->id)
                    ->whereIn('term_subjects.term_id', $terms->pluck('id')->all())
                    ->when(Schema::hasColumn('term_subjects', 'school_id'), function ($query) use ($schoolId) {
                        $query->where('term_subjects.school_id', $schoolId);
                    })
                    ->get([
                        'term_subjects.term_id',
                        'term_subjects.class_id',
                        'results.id as result_id',
                        'results.ca',
                        'results.exam',
                        'results.teacher_comment',
                        'results.created_at as result_created_at',
                        'results.updated_at as result_updated_at',
                    ]);
                $sessionHasResultRecord = $resultRows->isNotEmpty();
                $preferredResultClassIdByTerm = $resultRows
                    ->groupBy('term_id')
                    ->map(function ($termRows) {
                        return $termRows
                            ->filter(fn ($row) => $this->isResultRecordGraded(
                                $row->result_id ?? null,
                                $row->ca ?? null,
                                $row->exam ?? null,
                                $row->result_created_at ?? null,
                                $row->result_updated_at ?? null,
                                $row->teacher_comment ?? null
                            ))
                            ->groupBy('class_id')
                            ->sortByDesc(fn ($classRows) => $classRows->count())
                            ->keys()
                            ->map(fn ($id) => (int) $id)
                            ->first();
                    })
                    ->filter(fn ($classId) => (int) $classId > 0)
                    ->all();

                $sessionScoredClassId = collect($preferredResultClassIdByTerm)
                    ->countBy()
                    ->sortDesc()
                    ->keys()
                    ->map(fn ($id) => (int) $id)
                    ->first();
            }

            if ((string) $session->status === 'completed' && !$sessionHasResultRecord) {
                continue;
            }

            $latestAssignedClassId = DB::table('class_students')
                ->where('school_id', $schoolId)
                ->where('academic_session_id', (int) $session->id)
                ->where('student_id', (int) $student->id)
                ->orderByDesc('id')
                ->value('class_id');
            $latestAssignedClassId = $latestAssignedClassId ? (int) $latestAssignedClassId : null;

            foreach ($classes as $class) {
            foreach ($terms as $term) {
                $preferredClassId = (int) ($preferredResultClassIdByTerm[(int) $term->id]
                    ?? $sessionScoredClassId
                    ?? $latestAssignedClassId
                    ?? 0);
                if ($preferredClassId > 0 && (int) $class->id !== $preferredClassId) {
                    continue;
                }
                $isOpen = $this->resultPeriodIsOpen($school, $session, $term);
                $items[] = [
                    'academic_session_id' => (int) $session->id,
                    'session_name' => $session->session_name,
                    'academic_year' => $session->academic_year,
                    'session_status' => $session->status,
                    'class_id' => (int) $class->id,
                    'term_id' => (int) $term->id,
                    'class_name' => $class->name,
                    'class_level' => $class->level,
                    'term_name' => $term->name,
                    'term_is_current' => (bool) ($term->is_current ?? false),
                    'is_current_period' => (string) $session->status === 'current' && (bool) ($term->is_current ?? false),
                    'results_open' => $isOpen,
                    'locked_message' => $isOpen ? null : $this->resultLockedMessage($session, $term),
                    'supports_cumulative' => $this->termSupportsCumulative($term),
                ];
            }
            }
        }

        return response()->json(['data' => $items]);
    }

    // GET /api/student/results?class_id=1&term_id=2
    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user->role === 'student', 403);

        $payload = $request->validate([
            'class_id' => 'required|integer',
            'term_id' => 'required|integer',
            'result_type' => 'nullable|string|in:term,cumulative',
        ]);

        $schoolId = (int) $user->school_id;
        $classId = (int) $payload['class_id'];
        $termId = (int) $payload['term_id'];
        $resultType = $this->normalizeResultType($payload['result_type'] ?? null);

        try {
            [$school, $student, $session, $term] = $this->resolveStudentResultSelection($user, $classId, $termId);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage(), 'data' => []], 403);
        }

        try {
            $this->assertCumulativeTerm($resultType, $term);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $assessmentSchema = $this->assessmentSchemaForClass($schoolId, $classId);
        $commentsOnly = (bool) ($assessmentSchema['comments_only'] ?? false);
        $rows = $resultType === self::RESULT_TYPE_CUMULATIVE
            ? $this->cumulativeSubjectRows($schoolId, $classId, $session, $term, (int) $student->id)
            : $this->subjectRows($schoolId, $classId, $termId, (int) $student->id);
        $resultTemplate = $this->resultPdfTemplateForSchool($school, $resultType, $term);
        if ($commentsOnly) {
            $resultTemplate['layout'] = 'comments_only';
        }
        $rows = $this->addThirdTermPreviousTotalsToRows(
            $schoolId,
            $classId,
            $session,
            $term,
            (int) $student->id,
            $resultType,
            $school,
            $rows,
            $resultTemplate
        );
        $attendance = StudentAttendance::query()
            ->where('school_id', $schoolId)
            ->where('class_id', $classId)
            ->where('term_id', $termId)
            ->where('student_id', (int) $student->id)
            ->first(['comment']);
        $behaviour = StudentBehaviourRating::query()
            ->where('school_id', $schoolId)
            ->where('class_id', $classId)
            ->where('term_id', $termId)
            ->where('student_id', (int) $student->id)
            ->first();
        $behaviourTraits = $this->behaviourTraitsFromRating(
            $behaviour,
            $school?->behaviour_schema,
            $school?->behaviour_rating_format
        );
        if ($commentsOnly && !((bool) ($resultTemplate['show_comments_only_behaviour'] ?? true))) {
            $behaviourTraits = [];
        }
        $classTeacherComment = trim((string) ($behaviour?->teacher_comment ?? ''));
        if ($classTeacherComment === '') {
            $classTeacherComment = trim((string) ($attendance?->comment ?? ''));
        }
        if ($classTeacherComment === '' && $commentsOnly) {
            $classTeacherComment = $this->defaultCommentsOnlyTeacherComment();
        }

        return response()->json([
            'data' => $rows,
            'assessment_schema' => $assessmentSchema,
            'result_template' => $resultTemplate,
            'result_type' => $resultType,
            'supports_cumulative' => $this->termSupportsCumulative($term),
            'class_teacher_comment' => $classTeacherComment !== '' ? $classTeacherComment : null,
            'behaviour_traits' => $behaviourTraits,
        ]);
    }
    // GET /api/student/results/download?class_id=1&term_id=2
    public function download(Request $request)
    {
        $user = $request->user();
        abort_unless($user->role === 'student', 403);

        $payload = $request->validate([
            'class_id' => 'required|integer',
            'term_id' => 'required|integer',
            'result_type' => 'nullable|string|in:term,cumulative',
        ]);

        $schoolId = (int) $user->school_id;
        $classId = (int) $payload['class_id'];
        $termId = (int) $payload['term_id'];
        $resultType = $this->normalizeResultType($payload['result_type'] ?? null);

        try {
            [, $student, $session, $term, $class] = $this->resolveStudentResultSelection($user, $classId, $termId);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        try {
            $this->assertCumulativeTerm($resultType, $term);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        try {
            $generated = $this->buildStudentResultPdfForResolvedStudent(
                $user,
                $user,
                $student,
                $session,
                $term,
                $class,
                $classId,
                $termId,
                $resultType
            );

            return response($generated['pdf_output'], 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="' . $generated['file_name'] . '"',
            ]);
        } catch (Throwable $e) {
            Log::error('Student result PDF generation failed', [
                'school_id' => $schoolId,
                'user_id' => $user->id ?? null,
                'student_id' => $student->id ?? null,
                'class_id' => $classId,
                'term_id' => $termId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Unable to generate result PDF. Please check student/session data and branding images.',
            ], 500);
        }
    }

    // POST /api/student/results/download-jobs
    public function requestDownloadJob(Request $request)
    {
        $user = $request->user();
        abort_unless($user->role === 'student', 403);

        $payload = $request->validate([
            'class_id' => 'required|integer',
            'term_id' => 'required|integer',
            'result_type' => 'nullable|string|in:term,cumulative',
        ]);

        $schoolId = (int) $user->school_id;
        $classId = (int) $payload['class_id'];
        $termId = (int) $payload['term_id'];
        $resultType = $this->normalizeResultType($payload['result_type'] ?? null);

        try {
            [, , $session, $term] = $this->resolveStudentResultSelection($user, $classId, $termId);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        try {
            $this->assertCumulativeTerm($resultType, $term);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $safeStudent = Str::slug((string) ($user->name ?: 'student'));
        $safeTerm = Str::slug((string) ($term->name ?: 'term'));
        $safeSession = Str::slug((string) ($session->academic_year ?: $session->session_name ?: 'session'));
        $suffix = $resultType === self::RESULT_TYPE_CUMULATIVE ? '_cumulative_result' : '_result';

        $document = GeneratedDocument::create([
            'school_id' => $schoolId,
            'requested_by_user_id' => (int) $user->id,
            'type' => 'student_result_pdf',
            'status' => GeneratedDocument::STATUS_PENDING,
            'disk' => 'local',
            'payload' => [
                'class_id' => $classId,
                'term_id' => $termId,
                'result_type' => $resultType,
            ],
            'file_name' => "{$safeStudent}_{$safeSession}_{$safeTerm}{$suffix}.pdf",
        ]);

        GenerateStudentResultPdfJob::dispatch((int) $document->id);

        return response()->json([
            'message' => 'Result PDF generation started.',
            'data' => $this->generatedDocumentPayload($document),
        ], 202);
    }

    // GET /api/student/results/download-jobs/{generatedDocument}
    public function downloadJobStatus(Request $request, GeneratedDocument $generatedDocument)
    {
        $user = $request->user();
        abort_unless($user->role === 'student', 403);

        if (
            (int) $generatedDocument->requested_by_user_id !== (int) $user->id
            || (int) $generatedDocument->school_id !== (int) $user->school_id
            || (string) $generatedDocument->type !== 'student_result_pdf'
        ) {
            return response()->json(['message' => 'Document not found.'], 404);
        }

        $generatedDocument->refresh();

        return response()->json([
            'data' => $this->generatedDocumentPayload($generatedDocument),
        ]);
    }

    // GET /api/student/results/download-jobs/{generatedDocument}/file
    public function downloadGeneratedFile(Request $request, GeneratedDocument $generatedDocument)
    {
        $user = $request->user();
        abort_unless($user->role === 'student', 403);

        if (
            (int) $generatedDocument->requested_by_user_id !== (int) $user->id
            || (int) $generatedDocument->school_id !== (int) $user->school_id
            || (string) $generatedDocument->type !== 'student_result_pdf'
        ) {
            return response()->json(['message' => 'Document not found.'], 404);
        }

        if ($generatedDocument->status !== GeneratedDocument::STATUS_COMPLETED || !$generatedDocument->file_path) {
            return response()->json(['message' => 'Document is still processing.'], 409);
        }

        $disk = (string) ($generatedDocument->disk ?: 'local');
        if (!Storage::disk($disk)->exists($generatedDocument->file_path)) {
            return response()->json(['message' => 'Generated file not found.'], 404);
        }

        return Storage::disk($disk)->download(
            $generatedDocument->file_path,
            $generatedDocument->file_name ?: 'student_result.pdf',
            ['Content-Type' => 'application/pdf']
        );
    }

    public function generateStudentResultPdfDocumentForJob(
        int $requestingUserId,
        int $schoolId,
        int $classId,
        int $termId,
        string $resultType = self::RESULT_TYPE_TERM
    ): array
    {
        $user = User::where('id', $requestingUserId)
            ->where('school_id', $schoolId)
            ->first();

        if (!$user || $user->role !== 'student') {
            throw new \RuntimeException('Student user not found for document generation.');
        }

        [, $student, $session, $term, $class] = $this->resolveStudentResultSelection($user, $classId, $termId);

        $resultType = $this->normalizeResultType($resultType);
        $this->assertCumulativeTerm($resultType, $term);

        return $this->buildStudentResultPdfForResolvedStudent(
            $user,
            $user,
            $student,
            $session,
            $term,
            $class,
            $classId,
            $termId,
            $resultType
        );
    }

    private function generatedDocumentPayload(GeneratedDocument $generatedDocument): array
    {
        return [
            'id' => (int) $generatedDocument->id,
            'type' => (string) $generatedDocument->type,
            'status' => (string) $generatedDocument->status,
            'file_name' => $generatedDocument->file_name,
            'error_message' => $generatedDocument->error_message,
            'can_download' => $generatedDocument->status === GeneratedDocument::STATUS_COMPLETED && !empty($generatedDocument->file_path),
            'created_at' => optional($generatedDocument->created_at)->toIso8601String(),
            'started_at' => optional($generatedDocument->started_at)->toIso8601String(),
            'completed_at' => optional($generatedDocument->completed_at)->toIso8601String(),
        ];
    }

    // GET /api/school-admin/reports/student-result/download?student=...&academic_session_id=...&term_id=...
    public function downloadForSchoolAdmin(Request $request)
    {
        $actor = $request->user();
        abort_unless($actor->role === 'school_admin', 403);

        $payload = $request->validate([
            'student' => 'nullable|string',
            'email' => 'nullable|string',
            'academic_session_id' => 'required|integer',
            'term_id' => 'required|integer',
            'result_type' => 'nullable|string|in:term,cumulative',
        ]);
        $resultType = $this->normalizeResultType($payload['result_type'] ?? null);

        $identifier = trim((string) ($payload['student'] ?? $payload['email'] ?? ''));
        if ($identifier === '') {
            return response()->json(['message' => 'Provide student email or name'], 422);
        }

        $schoolId = (int) $actor->school_id;
        $resolved = $this->resolveStudentByIdentifier($schoolId, $identifier);
        if (!$resolved) {
            return response()->json(['message' => 'Student not found for the supplied search value'], 404);
        }
        [$studentUser, $student] = $resolved;

        $session = AcademicSession::where('id', (int) $payload['academic_session_id'])
            ->where('school_id', $schoolId)
            ->first();
        if (!$session) {
            return response()->json(['message' => 'Academic session not found'], 422);
        }

        $term = Term::where('id', (int) $payload['term_id'])
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $session->id)
            ->first();
        if (!$term) {
            return response()->json(['message' => 'Term not found for selected session'], 404);
        }

        try {
            $this->assertCumulativeTerm($resultType, $term);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $classId = $this->resolveClassIdForTerm($schoolId, (int) $session->id, (int) $term->id, (int) $student->id);
        if (!$classId) {
            return response()->json(['message' => 'No class enrollment/result found for the selected student, session and term'], 404);
        }

        $class = SchoolClass::where('id', $classId)
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $session->id)
            ->first();
        if (!$class) {
            $class = SchoolClass::where('id', $classId)
                ->where('school_id', $schoolId)
                ->first();
        }
        if (!$class) {
            return response()->json(['message' => 'Class not found'], 404);
        }

        return $this->downloadPdfForResolvedStudent(
            $actor,
            $studentUser,
            $student,
            $session,
            $term,
            $class,
            $classId,
            (int) $term->id,
            $resultType
        );
    }


    public function generateSchoolAdminStudentResultPdfDocumentForJob(
        int $requestingUserId,
        int $schoolId,
        string $identifier,
        int $academicSessionId,
        int $termId,
        string $resultType = self::RESULT_TYPE_TERM
    ): array {
        $actor = User::where('id', $requestingUserId)
            ->where('school_id', $schoolId)
            ->first();

        if (!$actor || $actor->role !== 'school_admin') {
            throw new \RuntimeException('School admin user not found for result generation.');
        }

        $school = $actor->school ?: $actor->school()->first();

        $identifier = trim($identifier);
        if ($identifier === '') {
            throw new \RuntimeException('Provide student email or name.');
        }

        $resolved = $this->resolveStudentByIdentifier($schoolId, $identifier);
        if (!$resolved) {
            throw new \RuntimeException('Student not found for the supplied search value.');
        }
        [$studentUser, $student] = $resolved;

        $session = AcademicSession::where('id', $academicSessionId)
            ->where('school_id', $schoolId)
            ->first();
        if (!$session) {
            throw new \RuntimeException('Academic session not found.');
        }

        $term = Term::where('id', $termId)
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $session->id)
            ->first();
        if (!$term) {
            throw new \RuntimeException('Term not found for selected session.');
        }

        $resultType = $this->normalizeResultType($resultType);
        $this->assertCumulativeTerm($resultType, $term);

        $classId = $this->resolveClassIdForTerm($schoolId, (int) $session->id, (int) $term->id, (int) $student->id);
        if (!$classId) {
            throw new \RuntimeException('No class enrollment/result found for the selected student, session and term.');
        }

        $class = SchoolClass::where('id', $classId)
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $session->id)
            ->first();
        if (!$class) {
            $class = SchoolClass::where('id', $classId)
                ->where('school_id', $schoolId)
                ->first();
        }
        if (!$class) {
            throw new \RuntimeException('Class not found.');
        }

        return $this->buildStudentResultPdfForResolvedStudent(
            $actor,
            $studentUser,
            $student,
            $session,
            $term,
            $class,
            (int) $class->id,
            (int) $term->id,
            $resultType
        );
    }
    // GET /api/school-admin/reports/student-result?student=...&academic_session_id=...&term_id=...
    public function showForSchoolAdmin(Request $request)
    {
        $actor = $request->user();
        abort_unless($actor->role === 'school_admin', 403);

        $payload = $request->validate([
            'student' => 'nullable|string',
            'email' => 'nullable|string',
            'academic_session_id' => 'required|integer',
            'term_id' => 'required|integer',
            'result_type' => 'nullable|string|in:term,cumulative',
        ]);
        $resultType = $this->normalizeResultType($payload['result_type'] ?? null);

        $identifier = trim((string) ($payload['student'] ?? $payload['email'] ?? ''));
        if ($identifier === '') {
            return response()->json(['message' => 'Provide student email or name'], 422);
        }

        $schoolId = (int) $actor->school_id;
        $school = $actor->school ?: $actor->school()->first();
        if (!$school) {
            return response()->json(['message' => 'School not found for this account'], 404);
        }

        $resolved = $this->resolveStudentByIdentifier($schoolId, $identifier);
        if (!$resolved) {
            return response()->json(['message' => 'Student not found for the supplied search value'], 404);
        }
        [$studentUser, $student] = $resolved;

        $session = AcademicSession::where('id', (int) $payload['academic_session_id'])
            ->where('school_id', $schoolId)
            ->first();
        if (!$session) {
            return response()->json(['message' => 'Academic session not found'], 422);
        }

        $term = Term::where('id', (int) $payload['term_id'])
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $session->id)
            ->first();
        if (!$term) {
            return response()->json(['message' => 'Term not found for selected session'], 404);
        }

        try {
            $this->assertCumulativeTerm($resultType, $term);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $classId = $this->resolveClassIdForTerm($schoolId, (int) $session->id, (int) $term->id, (int) $student->id);
        if (!$classId) {
            return response()->json([
                'data' => [],
                'context' => [
                    'student' => [
                        'id' => (int) $studentUser->id,
                        'name' => $studentUser->name,
                        'email' => $studentUser->email,
                        'username' => $studentUser->username,
                    ],
                    'selected_session' => [
                        'id' => (int) $session->id,
                        'session_name' => $session->session_name,
                        'academic_year' => $session->academic_year,
                    ],
                    'selected_term' => [
                        'id' => (int) $term->id,
                        'name' => $term->name,
                    ],
                ],
                'message' => 'No class enrollment/result found for the selected student, session and term.',
            ]);
        }

        $class = SchoolClass::where('id', $classId)
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $session->id)
            ->first();
        if (!$class) {
            $class = SchoolClass::where('id', $classId)
                ->where('school_id', $schoolId)
                ->first();
        }
        if (!$class) {
            return response()->json(['message' => 'Class not found'], 404);
        }

        $assessmentSchema = $this->assessmentSchemaForClass($schoolId, (int) $class->id);
        $commentsOnly = (bool) ($assessmentSchema['comments_only'] ?? false);
        $rows = $resultType === self::RESULT_TYPE_CUMULATIVE
            ? $this->cumulativeSubjectRows($schoolId, (int) $class->id, $session, $term, (int) $student->id)
            : $this->subjectRows($schoolId, (int) $class->id, (int) $term->id, (int) $student->id);
        $resultTemplate = $this->resultPdfTemplateForSchool($school, $resultType, $term);
        if ($commentsOnly) {
            $resultTemplate['layout'] = 'comments_only';
        }
        $rows = $this->addThirdTermPreviousTotalsToRows(
            $schoolId,
            (int) $class->id,
            $session,
            $term,
            (int) $student->id,
            $resultType,
            $school,
            $rows,
            $resultTemplate
        );
        $summary = $resultType === self::RESULT_TYPE_CUMULATIVE
            ? $this->summarizeCumulativeRows($schoolId, $rows)
            : $this->summarizeRows($schoolId, $rows);
        $totalScore = $summary['total_score'];
        $averageScore = $summary['average_score'];
        $overallGrade = $summary['overall_grade'];
        if ($commentsOnly) {
            $totalScore = null;
            $averageScore = null;
            $overallGrade = '-';
        }

        $behaviour = StudentBehaviourRating::where('school_id', $schoolId)
            ->where('class_id', (int) $class->id)
            ->where('term_id', (int) $term->id)
            ->where('student_id', (int) $student->id)
            ->first();

        $attendance = StudentAttendance::where('school_id', $schoolId)
            ->where('class_id', (int) $class->id)
            ->where('term_id', (int) $term->id)
            ->where('student_id', (int) $student->id)
            ->first();

        $teacherComment = trim((string) ($behaviour?->teacher_comment ?? ''));
        if ($teacherComment === '') {
            $teacherComment = trim((string) ($attendance?->comment ?? ''));
        }
        if ($teacherComment === '') {
            $teacherComment = $commentsOnly
                ? $this->defaultCommentsOnlyTeacherComment()
                : ($overallGrade !== '-'
                ? $this->defaultTeacherComment((float) $averageScore)
                : 'No graded subject available yet.');
        }

        $behaviourTraits = $this->behaviourTraitsFromRating(
            $behaviour,
            $school?->behaviour_schema,
            $school?->behaviour_rating_format
        );
        if ($commentsOnly && !((bool) ($resultTemplate['show_comments_only_behaviour'] ?? true))) {
            $behaviourTraits = [];
        }

        $behaviourSummary = collect($behaviourTraits)
            ->map(function (array $trait) {
                $words = preg_split('/\\s+/', trim((string) ($trait['label'] ?? ''))) ?: [];
                $label = strtoupper(substr(implode('', array_map(fn ($word) => substr($word, 0, 1), $words)), 0, 3));

                return $label . ':' . ($trait['value'] ?? '-');
            })
            ->implode(', ');

        return response()->json([
            'data' => [[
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
                    'subjects_count' => count($rows),
                    'graded_subjects_count' => $commentsOnly ? 0 : $summary['graded_subjects_count'],
                    'total_score' => $totalScore,
                    'average_score' => $commentsOnly || $summary['graded_subjects_count'] === 0 ? null : $averageScore,
                    'overall_grade' => $overallGrade,
                ],
                'result_type' => $resultType,
                'supports_cumulative' => $this->termSupportsCumulative($term),
                'teacher_comment' => $teacherComment,
                'school_head_comment' => $commentsOnly ? $this->defaultCommentsOnlyHeadComment() : null,
                'behaviour_summary' => $behaviourSummary,
                'behaviour_traits' => $behaviourTraits,
                'rows' => $rows,
                'assessment_schema' => $assessmentSchema,
                'result_template' => $resultTemplate,
            ]],
            'context' => [
                'student' => [
                    'id' => (int) $studentUser->id,
                    'name' => $studentUser->name,
                    'email' => $studentUser->email,
                    'username' => $studentUser->username,
                ],
                'selected_session' => [
                    'id' => (int) $session->id,
                    'session_name' => $session->session_name,
                    'academic_year' => $session->academic_year,
                ],
                'selected_term' => [
                    'id' => (int) $term->id,
                    'name' => $term->name,
                ],
                'result_type' => $resultType,
                'supports_cumulative' => $this->termSupportsCumulative($term),
                'result_template' => $resultTemplate,
            ],
            'assessment_schema' => $assessmentSchema,
            'result_template' => $resultTemplate,
            'result_type' => $resultType,
            'supports_cumulative' => $this->termSupportsCumulative($term),
            'message' => count($rows) === 0 ? 'No result records found for the selected criteria.' : null,
        ]);
    }

    private function resolveStudentByIdentifier(int $schoolId, string $identifier): ?array
    {
        $identifier = strtolower(trim($identifier));
        if ($identifier === '') {
            return null;
        }

        $query = User::query()
            ->where('school_id', $schoolId)
            ->where('role', 'student');

        if (str_contains($identifier, '@')) {
            $query->whereRaw('LOWER(email) = ?', [$identifier]);
        } else {
            $like = '%' . $identifier . '%';
            $query->where(function ($q) use ($identifier, $like) {
                $q->whereRaw('LOWER(name) = ?', [$identifier])
                    ->orWhereRaw('LOWER(username) = ?', [$identifier])
                    ->orWhereRaw('LOWER(email) = ?', [$identifier])
                    ->orWhereRaw('LOWER(name) LIKE ?', [$like]);
            });
            $query->orderByRaw(
                'CASE WHEN LOWER(name)=? THEN 0 WHEN LOWER(username)=? THEN 1 WHEN LOWER(email)=? THEN 2 ELSE 3 END',
                [$identifier, $identifier, $identifier]
            );
        }

        $studentUser = $query
            ->orderBy('name')
            ->first(['id', 'name', 'email', 'username', 'photo_path', 'school_id']);

        if (!$studentUser) {
            return null;
        }

        $student = Student::where('school_id', $schoolId)
            ->where('user_id', (int) $studentUser->id)
            ->first();

        if (!$student) {
            return null;
        }

        return [$studentUser, $student];
    }

    private function resolveClassIdForTerm(int $schoolId, int $sessionId, int $termId, int $studentId): ?int
    {
        $classFromResults = DB::table('results')
            ->join('term_subjects', 'term_subjects.id', '=', 'results.term_subject_id')
            ->where('results.school_id', $schoolId)
            ->where('results.student_id', $studentId)
            ->where('term_subjects.term_id', $termId)
            ->when(Schema::hasColumn('term_subjects', 'school_id'), function ($q) use ($schoolId) {
                $q->where('term_subjects.school_id', $schoolId);
            })
            ->orderByRaw('CASE WHEN results.ca > 0 OR results.exam > 0 OR results.updated_at > results.created_at THEN 0 ELSE 1 END')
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
    private function buildStudentResultPdfForResolvedStudent(
        User $actor,
        User $studentUser,
        Student $student,
        AcademicSession $session,
        Term $term,
        SchoolClass $class,
        int $classId,
        int $termId,
        string $resultType = self::RESULT_TYPE_TERM
    ): array {
        $schoolId = (int) $actor->school_id;
        $resultType = $this->normalizeResultType($resultType);
        $this->assertCumulativeTerm($resultType, $term);

        @set_time_limit(120);
        @ini_set('memory_limit', '512M');

        $assessmentSchema = $this->assessmentSchemaForClass($schoolId, $classId);
        $commentsOnly = (bool) ($assessmentSchema['comments_only'] ?? false);
        $rows = $resultType === self::RESULT_TYPE_CUMULATIVE
            ? $this->cumulativeSubjectRows($schoolId, $classId, $session, $term, (int) $student->id)
            : $this->subjectRows($schoolId, $classId, $termId, (int) $student->id);

        $behaviour = StudentBehaviourRating::where('school_id', $schoolId)
            ->where('class_id', $classId)
            ->where('term_id', $termId)
            ->where('student_id', $student->id)
            ->first();

        $attendance = StudentAttendance::where('school_id', $schoolId)
            ->where('class_id', $classId)
            ->where('term_id', $termId)
            ->where('student_id', $student->id)
            ->first();
        $attendanceSetting = TermAttendanceSetting::where('school_id', $schoolId)
            ->where('class_id', $classId)
            ->where('term_id', $termId)
            ->first();

        $classTeacher = $this->resolveClassTeacherForStudentTerm(
            $schoolId,
            $class,
            (int) $student->id,
            $termId
        );

        $school = $actor->school ?: $actor->school()->first();
        $schoolWebsiteContent = \App\Support\SchoolPublicWebsiteData::normalizeWebsiteContent($school?->website_content, $school);
        $studentPhotoPath = $student?->photo_path ?: $studentUser?->photo_path;
        $resultTemplate = $this->resultPdfTemplateForSchool($school, $resultType, $term);
        if ((bool) ($assessmentSchema['comments_only'] ?? false)) {
            $resultTemplate['layout'] = 'comments_only';
        }
        $rows = $this->addThirdTermPreviousTotalsToRows(
            $schoolId,
            $classId,
            $session,
            $term,
            (int) $student->id,
            $resultType,
            $school,
            $rows,
            $resultTemplate
        );

        $summary = $resultType === self::RESULT_TYPE_CUMULATIVE
            ? $this->summarizeCumulativeRows($schoolId, $rows)
            : $this->summarizeRows($schoolId, $rows);
        $totalScore = $summary['total_score'];
        $averageScore = $summary['average_score'];
        $overallGrade = $summary['overall_grade'];
        $averageDisplay = $summary['average_display'];
        if ($commentsOnly) {
            $totalScore = null;
            $averageScore = null;
            $averageDisplay = '-';
            $overallGrade = '-';
        }
        $showResultPosition = (bool) ($schoolWebsiteContent['show_result_position'] ?? true)
            && (bool) ($resultTemplate['show_result_position'] ?? true);
        if ($commentsOnly) {
            $showResultPosition = false;
        }
        $classPositionStats = $resultType === self::RESULT_TYPE_CUMULATIVE
            ? $this->buildCumulativeClassPositionStats($schoolId, $classId, $session, $term)
            : $this->buildClassPositionStats($schoolId, $classId, $termId);
        $classPosition = $classPositionStats['positions'][(int) $student->id] ?? null;
        $classSize = (int) ($classPositionStats['class_count'] ?? 0);
        $classPositionDisplay = $classPosition !== null
            ? (string) $classPosition
            : '-';

        $teacherComment = trim((string) ($behaviour?->teacher_comment ?? ''));
        if ($teacherComment === '') {
            $teacherComment = trim((string) ($attendance?->comment ?? ''));
        }
        if ($teacherComment === '') {
            $teacherComment = $commentsOnly
                ? $this->defaultCommentsOnlyTeacherComment()
                : ($overallGrade !== '-'
                ? $this->defaultTeacherComment((float) $averageScore)
                : 'No graded subject available yet.');
        }
        $schoolHeadComment = $commentsOnly
            ? $this->defaultCommentsOnlyHeadComment()
            : ($overallGrade !== '-'
            ? $this->defaultHeadComment((float) $averageScore)
            : 'No graded subject available yet.');

        $behaviourTraits = $resultType === self::RESULT_TYPE_CUMULATIVE
            ? $this->cumulativeBehaviourTraits(
                $schoolId,
                (int) $class->id,
                $session,
                (int) $student->id,
                $school?->behaviour_schema,
                $school?->behaviour_rating_format
            )
            : $this->behaviourTraitsFromRating(
                $behaviour,
                $school?->behaviour_schema,
                $school?->behaviour_rating_format
            );
        if ($commentsOnly && !((bool) ($resultTemplate['show_comments_only_behaviour'] ?? true))) {
            $behaviourTraits = [];
        }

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
            'averageDisplay' => $averageDisplay,
            'showResultPosition' => $showResultPosition,
            'classPosition' => $classPosition,
            'classSize' => $classSize,
            'classPositionDisplay' => $classPositionDisplay,
            'overallGrade' => $overallGrade,
            'attendance' => $attendance,
            'attendanceSetting' => $attendanceSetting,
            'nextTermBeginDate' => $attendanceSetting?->next_term_begin_date,
            'teacherComment' => $teacherComment,
            'schoolHeadComment' => $schoolHeadComment,
            'classTeacher' => $classTeacher,
            'behaviourTraits' => $behaviourTraits,
            'assessmentSchema' => $assessmentSchema,
            'resultTemplate' => $resultTemplate,
            'schoolLogoDataUri' => $this->toDataUri($school?->logo_path),
            'studentPhotoDataUri' => $this->studentPhotoDataUri($studentPhotoPath),
            'headSignatureDataUri' => $this->toDataUri($school?->head_signature_path),
            'resultType' => $resultType,
            'isCumulativeResult' => $resultType === self::RESULT_TYPE_CUMULATIVE,
        ];

        $viewDataWithAssets = $viewData;
        $viewDataWithoutAssets = $viewData;
        $viewDataWithoutAssets['schoolLogoDataUri'] = null;
        $viewDataWithoutAssets['studentPhotoDataUri'] = null;
        $viewDataWithoutAssets['headSignatureDataUri'] = null;

        try {
            $pdfOutput = $this->renderStudentResultPdf($viewDataWithAssets);
        } catch (Throwable $pdfError) {
            Log::warning('Student result PDF primary render failed, retrying without embedded images', [
                'school_id' => $schoolId,
                'actor_user_id' => $actor->id ?? null,
                'student_user_id' => $studentUser->id ?? null,
                'student_id' => $student->id ?? null,
                'class_id' => $classId,
                'term_id' => $termId,
                'error' => $pdfError->getMessage(),
            ]);

            try {
                $pdfOutput = $this->renderStudentResultPdf($viewDataWithoutAssets);
            } catch (Throwable $fallbackError) {
                Log::warning('Student result PDF image-free render failed, trying simplified template with assets', [
                    'school_id' => $schoolId,
                    'actor_user_id' => $actor->id ?? null,
                    'student_user_id' => $studentUser->id ?? null,
                    'student_id' => $student->id ?? null,
                    'class_id' => $classId,
                    'term_id' => $termId,
                    'error' => $fallbackError->getMessage(),
                ]);

                try {
                    $pdfOutput = $this->renderSimpleStudentResultPdf($viewDataWithAssets);
                } catch (Throwable $simpleWithAssetError) {
                    Log::warning('Student result simplified template with assets failed, using simplified template without assets', [
                        'school_id' => $schoolId,
                        'actor_user_id' => $actor->id ?? null,
                        'student_user_id' => $studentUser->id ?? null,
                        'student_id' => $student->id ?? null,
                        'class_id' => $classId,
                        'term_id' => $termId,
                        'error' => $simpleWithAssetError->getMessage(),
                    ]);

                    $pdfOutput = $this->renderSimpleStudentResultPdf($viewDataWithoutAssets);
                }
            }
        }

        $safeStudent = Str::slug((string) ($studentUser->name ?: 'student'));
        $safeTerm = Str::slug((string) ($term->name ?: 'term'));
        $safeSession = Str::slug((string) ($session->academic_year ?: $session->session_name ?: 'session'));
        $suffix = $resultType === self::RESULT_TYPE_CUMULATIVE ? '_cumulative_result' : '_result';

        return [
            'pdf_output' => $pdfOutput,
            'file_name' => "{$safeStudent}_{$safeSession}_{$safeTerm}{$suffix}.pdf",
        ];
    }

    private function downloadPdfForResolvedStudent(
        User $actor,
        User $studentUser,
        Student $student,
        AcademicSession $session,
        Term $term,
        SchoolClass $class,
        int $classId,
        int $termId,
        string $resultType = self::RESULT_TYPE_TERM
    ) {
        $schoolId = (int) $actor->school_id;

        try {
            $generated = $this->buildStudentResultPdfForResolvedStudent(
                $actor,
                $studentUser,
                $student,
                $session,
                $term,
                $class,
                $classId,
                $termId,
                $resultType
            );

            return response($generated['pdf_output'], 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="' . $generated['file_name'] . '"',
            ]);
        } catch (Throwable $e) {
            Log::error('School-admin student result PDF generation failed', [
                'school_id' => $schoolId,
                'actor_user_id' => $actor->id ?? null,
                'student_user_id' => $studentUser->id ?? null,
                'student_id' => $student->id ?? null,
                'class_id' => $classId,
                'term_id' => $termId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Unable to generate result PDF. Please check student/session data and branding images.',
            ], 500);
        }
    }

    private function cumulativeTermsByOrder(int $schoolId, int $sessionId): array
    {
        $terms = Term::where('school_id', $schoolId)
            ->where('academic_session_id', $sessionId)
            ->orderBy('id')
            ->get(['id', 'name']);

        $ordered = [];
        foreach ($terms as $index => $term) {
            $order = $this->termOrderFromName($term->name);
            if ($order !== null && $order >= 1 && $order <= 3 && !isset($ordered[$order])) {
                $ordered[$order] = $term;
            }

            $fallbackOrder = $index + 1;
            if ($fallbackOrder >= 1 && $fallbackOrder <= 3 && !isset($ordered[$fallbackOrder])) {
                $ordered[$fallbackOrder] = $term;
            }
        }

        return [
            1 => $ordered[1] ?? null,
            2 => $ordered[2] ?? null,
            3 => $ordered[3] ?? null,
        ];
    }

    private function gradedTotalFromResultRow(object $row, array $assessmentSchema): ?float
    {
        if (!$this->isResultRecordGraded(
            $row->result_id ?? $row->id ?? null,
            $row->ca ?? null,
            $row->exam ?? null,
            $row->result_created_at ?? $row->created_at ?? null,
            $row->result_updated_at ?? $row->updated_at ?? null,
            null,
            $row->classic_components ?? null
        )) {
            return null;
        }

        $rowSchema = AssessmentSchema::schemaForResult($row->assessment_profile ?? null, $assessmentSchema);
        $caBreakdown = AssessmentSchema::normalizeBreakdown($row->ca_breakdown ?? null, $rowSchema, (float) ($row->ca ?? 0));
        $exam = max(0, min((float) ($rowSchema['exam_max'] ?? 0), (float) ($row->exam ?? 0)));

        return AssessmentSchema::totalFromScores($caBreakdown, AssessmentSchema::breakdownTotal($caBreakdown), $exam, $row->classic_components ?? null, $rowSchema);
    }

    private function formatCumulativeScore(?float $value)
    {
        if ($value === null) {
            return '-';
        }

        $rounded = round($value, 2);
        return abs($rounded - round($rounded)) < 0.00001 ? (int) round($rounded) : $rounded;
    }

    private function cumulativeSubjectRows(
        int $schoolId,
        int $classId,
        AcademicSession $session,
        Term $selectedTerm,
        int $studentId
    ): array {
        $assessmentSchema = $this->assessmentSchemaForClass($schoolId, $classId);
        if ((bool) ($assessmentSchema['comments_only'] ?? false)) {
            return $this->subjectRows($schoolId, $classId, (int) $selectedTerm->id, $studentId);
        }

        $termsByOrder = $this->cumulativeTermsByOrder($schoolId, (int) $session->id);
        $termIdsByOrder = collect($termsByOrder)
            ->filter()
            ->map(fn (Term $term) => (int) $term->id)
            ->all();

        if (empty($termIdsByOrder)) {
            return [];
        }

        $baseSubjects = TermSubject::query()
            ->where('term_subjects.school_id', $schoolId)
            ->where('term_subjects.class_id', $classId)
            ->where('term_subjects.term_id', (int) $selectedTerm->id)
            ->when(Schema::hasColumn('term_subjects', 'is_active'), fn ($query) => $query->where('term_subjects.is_active', true))
            ->when((bool) $selectedTerm->is_current, fn ($query) => $query->whereNotNull('term_subjects.teacher_user_id'))
            ->join('subjects', 'subjects.id', '=', 'term_subjects.subject_id')
            ->when(
                (bool) $selectedTerm->is_current && Schema::hasTable('student_subject_exclusions'),
                function ($query) use ($schoolId, $classId, $studentId, $session) {
                    $query->leftJoin('student_subject_exclusions', function ($join) use ($schoolId, $classId, $studentId, $session) {
                        $join->on('student_subject_exclusions.class_id', '=', 'term_subjects.class_id')
                            ->on('student_subject_exclusions.subject_id', '=', 'term_subjects.subject_id')
                            ->where('student_subject_exclusions.school_id', '=', $schoolId)
                            ->where('student_subject_exclusions.academic_session_id', '=', (int) $session->id)
                            ->where('student_subject_exclusions.class_id', '=', $classId)
                            ->where('student_subject_exclusions.student_id', '=', $studentId);
                    })->whereNull('student_subject_exclusions.id');
                }
            )
            ->select([
                'term_subjects.id as term_subject_id',
                'term_subjects.subject_id',
                'subjects.name as subject_name',
                'subjects.code as subject_code',
            ])
            ->orderBy('subjects.name')
            ->get();

        if ($baseSubjects->isEmpty()) {
            return [];
        }

        $subjectIds = $baseSubjects
            ->pluck('subject_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $resultRows = TermSubject::query()
            ->where('term_subjects.school_id', $schoolId)
            ->where('term_subjects.class_id', $classId)
            ->whereIn('term_subjects.term_id', array_values($termIdsByOrder))
            ->whereIn('term_subjects.subject_id', $subjectIds)
            ->when(Schema::hasColumn('term_subjects', 'is_active'), fn ($query) => $query->where('term_subjects.is_active', true))
            ->leftJoin('results', function ($join) use ($studentId) {
                $join->on('results.term_subject_id', '=', 'term_subjects.id')
                    ->where('results.student_id', '=', $studentId);
            })
            ->select([
                'term_subjects.term_id',
                'term_subjects.subject_id',
                'results.id as result_id',
                'results.ca',
                'results.ca_breakdown',
                'results.exam',
                'results.teacher_comment',
                ...(Schema::hasColumn('results', 'classic_components') ? ['results.classic_components'] : [DB::raw('NULL as classic_components')]),
                ...(Schema::hasColumn('results', 'assessment_profile') ? ['results.assessment_profile'] : [DB::raw('NULL as assessment_profile')]),
                'results.created_at as result_created_at',
                'results.updated_at as result_updated_at',
            ])
            ->get();

        $totalsBySubjectAndOrder = [];
        foreach ($resultRows as $row) {
            $order = array_search((int) $row->term_id, $termIdsByOrder, true);
            if ($order === false) {
                continue;
            }

            $totalsBySubjectAndOrder[(int) $row->subject_id][(int) $order] =
                $this->gradedTotalFromResultRow($row, $assessmentSchema);
        }

        return $baseSubjects
            ->map(function ($subject) use ($totalsBySubjectAndOrder, $schoolId) {
                $subjectId = (int) $subject->subject_id;
                $first = $totalsBySubjectAndOrder[$subjectId][1] ?? null;
                $second = $totalsBySubjectAndOrder[$subjectId][2] ?? null;
                $third = $totalsBySubjectAndOrder[$subjectId][3] ?? null;
                $availableScores = array_values(array_filter([$first, $second, $third], fn ($value) => $value !== null));
                $average = !empty($availableScores)
                    ? round(array_sum($availableScores) / count($availableScores), 2)
                    : null;

                return [
                    'term_subject_id' => (int) $subject->term_subject_id,
                    'subject_id' => $subjectId,
                    'subject_name' => $subject->subject_name,
                    'subject_code' => $subject->subject_code,
                    'is_cumulative' => true,
                    'is_graded' => $average !== null,
                    'first_term_score' => $first,
                    'second_term_score' => $second,
                    'third_term_score' => $third,
                    'first_term_total' => $this->formatCumulativeScore($first === null ? null : (float) $first),
                    'second_term_total' => $this->formatCumulativeScore($second === null ? null : (float) $second),
                    'third_term_total' => $this->formatCumulativeScore($third === null ? null : (float) $third),
                    'average_score' => $average,
                    'average' => $this->formatCumulativeScore($average),
                    'total' => $this->formatCumulativeScore($average),
                    'grade' => $average !== null ? $this->gradeFromTotal($schoolId, (float) $average) : '-',
                    'remark' => $average !== null ? $this->remarkFromTotal($schoolId, (float) $average) : '-',
                ];
            })
            ->values()
            ->all();
    }

    private function summarizeCumulativeRows(int $schoolId, array $rows): array
    {
        $gradedRows = collect($rows)
            ->filter(fn ($row) => (bool) ($row['is_graded'] ?? false) && ($row['average_score'] ?? null) !== null)
            ->values();

        $gradedCount = $gradedRows->count();
        $totalScore = $gradedCount > 0
            ? round((float) $gradedRows->sum(fn ($row) => (float) ($row['average_score'] ?? 0)), 2)
            : 0.0;
        $averageScore = $gradedCount > 0
            ? round($totalScore / $gradedCount, 2)
            : 0.0;

        return [
            'graded_subjects_count' => $gradedCount,
            'total_score' => $this->formatCumulativeScore($totalScore),
            'average_score' => $averageScore,
            'average_display' => $gradedCount > 0 ? number_format($averageScore, 2) : '-',
            'overall_grade' => $gradedCount > 0
                ? $this->gradeFromTotal($schoolId, (float) $averageScore)
                : '-',
        ];
    }

    private function behaviourTraitsFromRating(?StudentBehaviourRating $behaviour, mixed $schema, mixed $fallbackFormat = null): array
    {
        return BehaviourSchema::traits($behaviour, $schema, $fallbackFormat);
    }

    private function cumulativeBehaviourTraits(
        int $schoolId,
        int $classId,
        AcademicSession $session,
        int $studentId,
        mixed $schema,
        mixed $fallbackFormat = null
    ): array
    {
        $termIds = collect($this->cumulativeTermsByOrder($schoolId, (int) $session->id))
            ->filter()
            ->map(fn (Term $term) => (int) $term->id)
            ->values()
            ->all();

        if (empty($termIds)) {
            return $this->behaviourTraitsFromRating(null, $schema, $fallbackFormat);
        }

        $ratings = StudentBehaviourRating::where('school_id', $schoolId)
            ->where('class_id', $classId)
            ->where('student_id', $studentId)
            ->whereIn('term_id', $termIds)
            ->get();

        $ratingsByTerm = $ratings->keyBy('term_id');
        $displayFormat = collect(array_reverse($termIds))
            ->map(fn ($termId) => $ratingsByTerm->get($termId)?->behaviour_rating_format)
            ->first(fn ($format) => filled($format)) ?? $fallbackFormat;
        $criteria = BehaviourSchema::normalize($schema)['criteria'];
        return collect($criteria)
            ->map(function (array $criterion) use ($ratings, $schema, $displayFormat) {
                $values = $ratings
                    ->map(fn ($rating) => BehaviourSchema::values($rating, $schema)[$criterion['key']] ?? 0)
                    ->filter(fn (int $value) => $value > 0)
                    ->values();
                $average = $values->isEmpty() ? 0 : (int) round((float) $values->avg());

                return [
                    'label' => $criterion['label'],
                    'score' => $average,
                    'value' => BehaviourSchema::formatValue($average, $displayFormat),
                    'format' => BehaviourSchema::normalizeFormat($displayFormat),
                ];
            })
            ->values()
            ->all();
    }
    private function buildCumulativeClassPositionStats(int $schoolId, int $classId, AcademicSession $session, Term $selectedTerm): array
    {
        $studentIdsQuery = Enrollment::query()
            ->where('enrollments.class_id', $classId)
            ->where('enrollments.term_id', (int) $selectedTerm->id)
            ->select('enrollments.student_id');

        if (Schema::hasColumn('enrollments', 'school_id')) {
            $studentIdsQuery->where('enrollments.school_id', $schoolId);
        }

        $studentIds = $studentIdsQuery
            ->distinct()
            ->pluck('enrollments.student_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if (empty($studentIds) && Schema::hasTable('class_students')) {
            $studentIds = DB::table('class_students')
                ->where('school_id', $schoolId)
                ->where('academic_session_id', (int) $session->id)
                ->where('class_id', $classId)
                ->pluck('student_id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
        }

        $rankingRows = [];
        foreach (array_unique($studentIds) as $studentId) {
            $summary = $this->summarizeCumulativeRows(
                $schoolId,
                $this->cumulativeSubjectRows($schoolId, $classId, $session, $selectedTerm, (int) $studentId)
            );

            $rankingRows[] = [
                'student_id' => (int) $studentId,
                'average' => ($summary['graded_subjects_count'] ?? 0) > 0 ? (float) $summary['average_score'] : null,
            ];
        }

        usort($rankingRows, function (array $a, array $b) {
            if ($a['average'] === null && $b['average'] === null) {
                return ((int) $a['student_id']) <=> ((int) $b['student_id']);
            }
            if ($a['average'] === null) {
                return 1;
            }
            if ($b['average'] === null) {
                return -1;
            }
            if (abs((float) $a['average'] - (float) $b['average']) < 0.00001) {
                return ((int) $a['student_id']) <=> ((int) $b['student_id']);
            }
            return ((float) $b['average']) <=> ((float) $a['average']);
        });

        $positions = [];
        $previousAverage = null;
        $previousRank = 0;
        foreach ($rankingRows as $index => $row) {
            if ($row['average'] === null) {
                continue;
            }

            $average = (float) $row['average'];
            $rank = ($previousAverage !== null && abs($average - $previousAverage) < 0.00001)
                ? $previousRank
                : ($index + 1);

            $positions[(int) $row['student_id']] = $rank;
            $previousAverage = $average;
            $previousRank = $rank;
        }

        return [
            'class_count' => count(array_unique($studentIds)),
            'positions' => $positions,
        ];
    }

    private function commentOnlyLearningAreaRows(int $schoolId, int $classId, int $termId, int $studentId): array
    {
        $school = School::find($schoolId);
        $rating = StudentBehaviourRating::query()
            ->where('school_id', $schoolId)
            ->where('class_id', $classId)
            ->where('term_id', $termId)
            ->where('student_id', $studentId)
            ->first();
        // A saved observation keeps its original labels even if the school later changes its setup.
        $schema = CommentOnlySchema::normalize($rating?->learning_area_schema ?: $school?->comment_only_schema);
        $observations = CommentOnlySchema::observations($rating?->learning_observations, $schema);
        return collect($schema['criteria'])
            ->values()
            ->map(function (array $criterion) use ($observations) {
                $observation = trim((string) ($observations[$criterion['key']] ?? ''));
                return [
                    'term_subject_id' => 'comment-only-' . $criterion['key'],
                    'subject_id' => 0,
                    'subject_name' => $criterion['label'],
                    'subject_code' => '',
                    'is_graded' => $observation !== '',
                    'teacher_comment' => $observation,
                    'ca' => '-',
                    'ca_breakdown' => array_fill(0, 5, null),
                    'ca_breakdown_text' => '-',
                    'exam' => '-',
                    'classic_components' => ClassicResultComponents::normalize(null),
                    'total' => '-',
                    'min_score' => '-',
                    'max_score' => '-',
                    'class_average' => '-',
                    'position' => null,
                    'position_label' => '-',
                    'grade' => '-',
                    'remark' => $observation,
                ];
            })
            ->all();
    }
    private function subjectRows(int $schoolId, int $classId, int $termId, int $studentId): array
    {
        $assessmentSchema = $this->assessmentSchemaForClass($schoolId, $classId);
        $commentsOnly = (bool) ($assessmentSchema['comments_only'] ?? false);
        if ($commentsOnly) {
            return $this->commentOnlyLearningAreaRows($schoolId, $classId, $termId, $studentId);
        }
        $hasClassicComponents = Schema::hasColumn('results', 'classic_components');
        $hasAssessmentProfile = Schema::hasColumn('results', 'assessment_profile');
        $termRecord = Term::query()->where('id', $termId)->first(['academic_session_id', 'is_current']);
        $termSessionId = (int) ($termRecord->academic_session_id ?? 0);
        $termIsCurrent = (bool) ($termRecord->is_current ?? false);

        $subjects = TermSubject::query()
            ->where('term_subjects.school_id', $schoolId)
            ->where('term_subjects.class_id', $classId)
            ->where('term_subjects.term_id', $termId)
            ->when(Schema::hasColumn('term_subjects', 'is_active'), fn ($query) => $query->where('term_subjects.is_active', true))
            ->when($termIsCurrent, fn ($query) => $query->whereNotNull('term_subjects.teacher_user_id'))
            ->join('subjects', 'subjects.id', '=', 'term_subjects.subject_id')
            ->when(
                $termIsCurrent && $termSessionId > 0 && Schema::hasTable('student_subject_exclusions'),
                function ($query) use ($schoolId, $classId, $studentId, $termSessionId) {
                    $query->leftJoin('student_subject_exclusions', function ($join) use ($schoolId, $classId, $studentId, $termSessionId) {
                        $join->on('student_subject_exclusions.class_id', '=', 'term_subjects.class_id')
                            ->on('student_subject_exclusions.subject_id', '=', 'term_subjects.subject_id')
                            ->where('student_subject_exclusions.school_id', '=', $schoolId)
                            ->where('student_subject_exclusions.academic_session_id', '=', $termSessionId)
                            ->where('student_subject_exclusions.class_id', '=', $classId)
                            ->where('student_subject_exclusions.student_id', '=', $studentId);
                    })
                    ->whereNull('student_subject_exclusions.id');
                }
            )
            ->leftJoin('results', function ($join) use ($studentId) {
                $join->on('results.term_subject_id', '=', 'term_subjects.id')
                    ->where('results.student_id', '=', $studentId);
            })
            ->select([
                'term_subjects.id as term_subject_id',
                'term_subjects.subject_id',
                'subjects.name as subject_name',
                'subjects.code as subject_code',
                'results.id as result_id',
                'results.student_id as result_student_id',
                'results.ca',
                'results.ca_breakdown',
                'results.exam',
                'results.teacher_comment',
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
            ->map(function ($r) use ($subjectStats, $studentId, $assessmentSchema, $schoolId, $commentsOnly) {
                $rowSchema = AssessmentSchema::schemaForResult($r->assessment_profile ?? null, $assessmentSchema);
                $teacherComment = trim((string) ($r->teacher_comment ?? ''));
                $isGraded = $this->isResultRecordGraded(
                    $r->result_id ?? null,
                    $r->ca ?? null,
                    $r->exam ?? null,
                    $r->result_created_at ?? null,
                    $r->result_updated_at ?? null,
                    null,
                    $r->classic_components ?? null
                );
                $termSubjectId = (int) $r->term_subject_id;
                $stats = $subjectStats[$termSubjectId] ?? null;
                $position = (!$commentsOnly && $isGraded) ? ($stats['positions'][$studentId] ?? null) : null;

                if ($commentsOnly) {
                    $caBreakdown = array_fill(0, 5, null);
                    $ca = '-';
                    $exam = '-';
                    $total = '-';
                    $grade = '-';
                    $remark = $teacherComment;
                    $caBreakdownText = '-';
                } elseif ($isGraded) {
                    $caBreakdown = AssessmentSchema::normalizeBreakdown(
                        $r->ca_breakdown ?? null,
                        $rowSchema,
                        (float) ($r->ca ?? 0)
                    );
                    $ca = AssessmentSchema::breakdownTotal($caBreakdown);
                    $exam = max(0, min((float) $rowSchema['exam_max'], (float) ($r->exam ?? 0)));
                    $total = AssessmentSchema::totalFromScores($caBreakdown, $ca, $exam, $r->classic_components ?? null, $rowSchema);
                    $grade = $this->gradeFromTotal($schoolId, $total);
                    $remark = $this->remarkFromTotal($schoolId, $total);
                    $caBreakdownText = AssessmentSchema::formatBreakdown($caBreakdown, $rowSchema);
                } else {
                    $caBreakdown = array_fill(0, 5, null);
                    $ca = '-';
                    $exam = '-';
                    $total = '-';
                    $grade = '-';
                    $remark = '-';
                    $caBreakdownText = '-';
                }

                return [
                    'term_subject_id' => $termSubjectId,
                    'subject_id' => (int) $r->subject_id,
                    'subject_name' => $r->subject_name,
                    'subject_code' => $r->subject_code,
                    'is_graded' => $commentsOnly ? $teacherComment !== '' : $isGraded,
                    'teacher_comment' => $teacherComment,
                    'ca' => $ca,
                    'ca_breakdown' => $caBreakdown,
                    'ca_breakdown_text' => $caBreakdownText,
                    'exam' => $exam,
                    'classic_components' => ClassicResultComponents::normalize($r->classic_components ?? null, $rowSchema),
                    'total' => $total,
                    'min_score' => $isGraded ? ($stats['min_score'] ?? 0) : '-',
                    'max_score' => $isGraded ? ($stats['max_score'] ?? 0) : '-',
                    'class_average' => $isGraded ? ($stats['class_average'] ?? 0) : '-',
                    'position' => $position,
                    'position_label' => $position ? $this->ordinalPosition($position) : '-',
                    'grade' => $grade,
                    'remark' => $remark,
                ];
            })
            ->values()
            ->all();
    }

    private function buildSubjectStats(int $schoolId, array $termSubjectIds, ?array $assessmentSchema = null): array
    {
        if (empty($termSubjectIds)) {
            return [];
        }
        $assessmentSchema = $assessmentSchema ?: $this->assessmentSchemaForSchool($schoolId);

        $rowsQuery = DB::table('results')
            ->where('results.school_id', $schoolId)
            ->whereIn('results.term_subject_id', $termSubjectIds);

        if (Schema::hasTable('student_subject_exclusions')) {
            $rowsQuery
                ->join('term_subjects', 'term_subjects.id', '=', 'results.term_subject_id')
                ->join('terms', 'terms.id', '=', 'term_subjects.term_id')
                ->leftJoin('student_subject_exclusions', function ($join) use ($schoolId) {
                    $join->on('student_subject_exclusions.class_id', '=', 'term_subjects.class_id')
                        ->on('student_subject_exclusions.subject_id', '=', 'term_subjects.subject_id')
                        ->on('student_subject_exclusions.student_id', '=', 'results.student_id')
                        ->on('student_subject_exclusions.academic_session_id', '=', 'terms.academic_session_id')
                        ->where('student_subject_exclusions.school_id', '=', $schoolId);
                })
                ->where(function ($query) {
                    $query->where('terms.is_current', false)
                        ->orWhereNull('student_subject_exclusions.id');
                });
        }

        $hasClassicComponents = Schema::hasColumn('results', 'classic_components');
        $hasAssessmentProfile = Schema::hasColumn('results', 'assessment_profile');
        $rows = $rowsQuery
            ->select(['results.id', 'results.term_subject_id', 'results.student_id', 'results.ca', 'results.ca_breakdown', 'results.exam', ...($hasClassicComponents ? ['results.classic_components'] : [DB::raw('NULL as classic_components')]), ...($hasAssessmentProfile ? ['results.assessment_profile'] : [DB::raw('NULL as assessment_profile')]), 'results.created_at', 'results.updated_at'])
            ->get();

        $gradedRows = $rows->filter(function ($row) {
            return $this->isResultRecordGraded(
                $row->id ?? null,
                $row->ca ?? null,
                $row->exam ?? null,
                $row->created_at ?? null,
                $row->updated_at ?? null,
                null,
                $row->classic_components ?? null
            );
        });

        $grouped = $gradedRows->groupBy(fn ($r) => (int) $r->term_subject_id);
        $stats = [];

        foreach ($grouped as $termSubjectId => $subjectRows) {
            $totals = $subjectRows
                ->map(function ($row) use ($assessmentSchema) {
                    $rowSchema = AssessmentSchema::schemaForResult($row->assessment_profile ?? null, $assessmentSchema);
                    $breakdown = AssessmentSchema::normalizeBreakdown($row->ca_breakdown ?? null, $rowSchema, (float) ($row->ca ?? 0));
                    $exam = max(0, min((float) $rowSchema['exam_max'], (float) ($row->exam ?? 0)));
                    return [
                        'student_id' => (int) $row->student_id,
                        'total' => AssessmentSchema::totalFromScores(
                            $breakdown,
                            AssessmentSchema::breakdownTotal($breakdown),
                            $exam,
                            $row->classic_components ?? null,
                            $rowSchema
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

    private function summarizeRows(int $schoolId, array $rows): array
    {
        $gradedRows = collect($rows)
            ->filter(fn ($row) => (bool) ($row['is_graded'] ?? false))
            ->values();

        $gradedCount = $gradedRows->count();
        $totalScore = round((float) $gradedRows->sum(fn ($row) => (float) ($row['total'] ?? 0)), 1);
        $averageScore = $gradedCount > 0
            ? (float) round($totalScore / $gradedCount, 2)
            : 0.0;

        return [
            'graded_subjects_count' => $gradedCount,
            'total_score' => $totalScore,
            'average_score' => $averageScore,
            'average_display' => $gradedCount > 0 ? number_format($averageScore, 2) : '-',
            'overall_grade' => $gradedCount > 0
                ? $this->gradeFromTotal($schoolId, (float) $averageScore)
                : '-',
        ];
    }

    private function buildClassPositionStats(int $schoolId, int $classId, int $termId): array
    {
        $assessmentSchema = $this->assessmentSchemaForClass($schoolId, $classId);
        $termSessionId = (int) (Term::query()->where('id', $termId)->value('academic_session_id') ?? 0);

        $enrolledStudentIdsQuery = Enrollment::query()
            ->where('enrollments.class_id', $classId)
            ->where('enrollments.term_id', $termId)
            ->select('enrollments.student_id');

        if (Schema::hasColumn('enrollments', 'school_id')) {
            $enrolledStudentIdsQuery->where('enrollments.school_id', $schoolId);
        }

        $enrolledStudentIds = $enrolledStudentIdsQuery
            ->distinct()
            ->pluck('enrollments.student_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $termSubjects = TermSubject::query()
            ->where('school_id', $schoolId)
            ->where('class_id', $classId)
            ->where('term_id', $termId)
            ->when(Schema::hasColumn('term_subjects', 'is_active'), fn ($query) => $query->where('term_subjects.is_active', true))
            ->when((bool) Term::query()->where('id', $termId)->value('is_current'), fn ($query) => $query->whereNotNull('term_subjects.teacher_user_id'))
            ->get(['id', 'subject_id']);

        if ($termSubjects->isEmpty()) {
            return [
                'class_count' => count($enrolledStudentIds),
                'positions' => [],
            ];
        }

        $termSubjectIds = $termSubjects
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $subjectIdByTermSubjectId = $termSubjects
            ->mapWithKeys(fn ($termSubject) => [(int) $termSubject->id => (int) $termSubject->subject_id])
            ->all();

        $excludedSubjectsByStudent = [];
        if (
            (bool) Term::query()->where('id', $termId)->value('is_current')
            &&
            $termSessionId > 0
            && !empty($enrolledStudentIds)
            && Schema::hasTable('student_subject_exclusions')
        ) {
            $exclusionRows = DB::table('student_subject_exclusions')
                ->where('school_id', $schoolId)
                ->where('academic_session_id', $termSessionId)
                ->where('class_id', $classId)
                ->whereIn('student_id', $enrolledStudentIds)
                ->whereIn('subject_id', array_values(array_unique($subjectIdByTermSubjectId)))
                ->get(['student_id', 'subject_id']);

            foreach ($exclusionRows as $row) {
                $excludedSubjectsByStudent[(int) $row->student_id][(int) $row->subject_id] = true;
            }
        }

        $resultsQuery = DB::table('results')
            ->where('results.school_id', $schoolId)
            ->whereIn('results.term_subject_id', $termSubjectIds);

        if (!empty($enrolledStudentIds)) {
            $resultsQuery->whereIn('results.student_id', $enrolledStudentIds);
        }

        $resultRows = $resultsQuery
            ->select([
                'results.id',
                'results.student_id',
                'results.term_subject_id',
                'results.ca',
                'results.ca_breakdown',
                'results.exam',
                ...(Schema::hasColumn('results', 'classic_components') ? ['results.classic_components'] : [DB::raw('NULL as classic_components')]),
                ...(Schema::hasColumn('results', 'assessment_profile') ? ['results.assessment_profile'] : [DB::raw('NULL as assessment_profile')]),
                'results.created_at',
                'results.updated_at',
            ])
            ->get();

        $totalsByStudentAndSubject = [];
        foreach ($resultRows as $row) {
            if (!$this->isResultRecordGraded(
                $row->id ?? null,
                $row->ca ?? null,
                $row->exam ?? null,
                $row->created_at ?? null,
                $row->updated_at ?? null
            )) {
                continue;
            }

            $rowSchema = AssessmentSchema::schemaForResult($row->assessment_profile ?? null, $assessmentSchema);
            $caBreakdown = AssessmentSchema::normalizeBreakdown($row->ca_breakdown ?? null, $rowSchema, (float) ($row->ca ?? 0));
            $exam = max(0, min((float) ($rowSchema['exam_max'] ?? 0), (float) ($row->exam ?? 0)));
            $totalsByStudentAndSubject[(int) $row->student_id][(int) $row->term_subject_id] =
                AssessmentSchema::totalFromScores($caBreakdown, AssessmentSchema::breakdownTotal($caBreakdown), $exam, $row->classic_components ?? null, $rowSchema);
        }

        $studentIds = !empty($enrolledStudentIds)
            ? $enrolledStudentIds
            : array_keys($totalsByStudentAndSubject);

        $rows = [];
        foreach ($studentIds as $studentId) {
            $total = 0.0;
            $scoredCount = 0;

            foreach ($termSubjectIds as $termSubjectId) {
                $subjectId = (int) ($subjectIdByTermSubjectId[$termSubjectId] ?? 0);
                if (
                    $subjectId > 0
                    && !empty($excludedSubjectsByStudent[$studentId][$subjectId])
                ) {
                    continue;
                }

                if (!array_key_exists($termSubjectId, $totalsByStudentAndSubject[$studentId] ?? [])) {
                    continue;
                }

                $total += (float) $totalsByStudentAndSubject[$studentId][$termSubjectId];
                $scoredCount++;
            }

            $rows[] = [
                'student_id' => (int) $studentId,
                'average' => $scoredCount > 0 ? round($total / $scoredCount, 2) : null,
            ];
        }

        $ranking = $rows;
        usort($ranking, function (array $a, array $b) {
            if ($a['average'] === null && $b['average'] === null) {
                return ((int) $a['student_id']) <=> ((int) $b['student_id']);
            }
            if ($a['average'] === null) {
                return 1;
            }
            if ($b['average'] === null) {
                return -1;
            }
            if ((float) $a['average'] === (float) $b['average']) {
                return ((int) $a['student_id']) <=> ((int) $b['student_id']);
            }
            return ((float) $b['average']) <=> ((float) $a['average']);
        });

        $positions = [];
        $previousAverage = null;
        $previousRank = 0;
        foreach ($ranking as $index => $item) {
            if ($item['average'] === null) {
                continue;
            }

            $average = (float) $item['average'];
            $rank = ($previousAverage !== null && abs($average - $previousAverage) < 0.00001)
                ? $previousRank
                : ($index + 1);

            $positions[(int) $item['student_id']] = $rank;
            $previousAverage = $average;
            $previousRank = $rank;
        }

        return [
            'class_count' => count($studentIds),
            'positions' => $positions,
        ];
    }

    private function isResultRecordGraded(
        $resultId,
        $ca,
        $exam,
        $createdAt,
        $updatedAt,
        $teacherComment = null,
        $classicComponents = null
    ): bool {
        if (empty($resultId)) {
            return false;
        }

        if (trim((string) ($teacherComment ?? '')) !== '') {
            return true;
        }

        $caScore = (float) ($ca ?? 0);
        $examScore = (float) ($exam ?? 0);
        if (($caScore + $examScore) > 0) {
            return true;
        }

        $components = is_string($classicComponents) ? json_decode($classicComponents, true) : $classicComponents;
        $components = is_array($components) ? $components : [];
        if (filter_var($components['_initialized'] ?? false, FILTER_VALIDATE_BOOL)) {
            return true;
        }
        $psychomotor = is_array($components['psychomotor'] ?? null) ? $components['psychomotor'] : [];
        if (array_sum(array_map('floatval', $psychomotor)) + (float) ($components['quiz'] ?? 0) + (float) ($components['note_copying'] ?? 0) > 0) {
            return true;
        }

        if (empty($createdAt) || empty($updatedAt)) {
            return false;
        }

        $createdTs = strtotime((string) $createdAt);
        $updatedTs = strtotime((string) $updatedAt);

        return $createdTs !== false && $updatedTs !== false && $updatedTs > $createdTs;
    }

    private function assessmentSchemaForSchool(int $schoolId): array
    {
        static $cache = [];

        if (isset($cache[$schoolId])) {
            return $cache[$schoolId];
        }

        $schema = School::where('id', $schoolId)->value('assessment_schema');
        $cache[$schoolId] = AssessmentSchema::normalizeSchema($schema);

        return $cache[$schoolId];
    }

    private function assessmentSchemaForClass(int $schoolId, int $classId): array
    {
        static $cache = [];
        $cacheKey = $schoolId . ':' . $classId;

        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $row = DB::table('classes')
            ->join('schools', 'schools.id', '=', 'classes.school_id')
            ->where('classes.id', $classId)
            ->where('classes.school_id', $schoolId)
            ->select(['classes.level', 'classes.name as class_name', 'schools.assessment_schema', 'schools.result_template_config', 'schools.class_templates'])
            ->first();

        if (!$row) {
            $cache[$cacheKey] = $this->assessmentSchemaForSchool($schoolId);
            return $cache[$cacheKey];
        }

        $rawSchema = $row->assessment_schema;
        if (is_string($rawSchema)) {
            $decoded = json_decode($rawSchema, true);
            $rawSchema = is_array($decoded) ? $decoded : null;
        }

        $cache[$cacheKey] = AssessmentSchema::schemaForTemplateClass(
            $rawSchema,
            $row->level ?? null,
            $row->class_name ?? null,
            $row->result_template_config ?? null,
            $row->class_templates ?? null
        );

        return $cache[$cacheKey];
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
            return $position . 'th';
        }

        return match ($position % 10) {
            1 => $position . 'st',
            2 => $position . 'nd',
            3 => $position . 'rd',
            default => $position . 'th',
        };
    }

    private function defaultTeacherComment(float $score): string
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

    private function defaultHeadComment(float $score): string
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

    private function defaultCommentsOnlyTeacherComment(): string
    {
        return 'The learner is developing steadily across the learning areas. Continued encouragement will support further progress.';
    }

    private function defaultCommentsOnlyHeadComment(): string
    {
        return 'The learner is making positive progress and showing good development. Keep encouraging this excellent effort.';
    }

    private function studentPhotoDataUri(?string $storagePath): ?string
    {
        return $this->toDataUri($storagePath)
            ?: $this->localImageToDataUri(base_path('public/defaults/student-photo-placeholder.svg'));
    }

    private function toDataUri(?string $storagePath): ?string
    {
        try {
            if (!$storagePath) {
                return null;
            }

            $fullPath = Storage::disk('public')->path($storagePath);
            return $this->localImageToDataUri($fullPath);
        } catch (Throwable $e) {
            Log::warning('Failed to build image data URI for student result PDF', [
                'path' => $storagePath,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    private function localImageToDataUri(string $fullPath): ?string
    {
        if (!is_file($fullPath)) {
            return null;
        }

        $size = @filesize($fullPath);
        if (is_int($size) && $size > 700 * 1024) {
            return null;
        }

        $mime = strtolower((string) (mime_content_type($fullPath) ?: ''));
        $allowedMimes = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/bmp', 'image/svg+xml', 'text/plain'];
        if (!in_array($mime, $allowedMimes, true)) {
            return null;
        }

        $binary = @file_get_contents($fullPath);
        if (!is_string($binary) || $binary === '') {
            return null;
        }

        $mime = str_ends_with(strtolower($fullPath), '.svg') ? 'image/svg+xml' : $mime;
        $base64 = base64_encode($binary);

        return "data:{$mime};base64,{$base64}";
    }

    private function renderStudentResultPdf(array $viewData): string
    {
        $layout = (string) data_get($viewData, 'resultTemplate.layout', 'compact');
        $view = match ($layout) {
            'classic' => 'pdf.student_result_classic',
            'comments_only' => 'pdf.student_result_comments',
            default => 'pdf.student_result',
        };

        $html = view($view, $viewData)->render();
        return $this->renderPdfFromHtml($html);
    }

    private function renderSimpleStudentResultPdf(array $viewData): string
    {
        $schoolName = strtoupper((string) data_get($viewData, 'school.name', 'SCHOOL'));
        $schoolLocation = strtoupper((string) data_get($viewData, 'school.location', ''));
        $studentName = strtoupper((string) data_get($viewData, 'studentUser.name', '-'));
        $studentSerial = strtoupper((string) data_get($viewData, 'studentUser.username', '-'));
        $studentSexRaw = trim((string) data_get($viewData, 'student.sex', ''));
        $studentSex = $studentSexRaw !== '' ? strtoupper($studentSexRaw) : '-';
        $className = strtoupper((string) data_get($viewData, 'class.name', '-'));
        $termName = strtoupper((string) data_get($viewData, 'term.name', '-'));
        $sessionName = strtoupper((string) (data_get($viewData, 'session.academic_year') ?: data_get($viewData, 'session.session_name', '-')));
        $teacherComment = strtoupper((string) data_get($viewData, 'teacherComment', '-'));
        $headComment = strtoupper((string) data_get($viewData, 'schoolHeadComment', '-'));
        $classTeacherName = strtoupper((string) data_get($viewData, 'classTeacher.name', '-'));
        $average = (string) data_get(
            $viewData,
            'averageDisplay',
            number_format((float) data_get($viewData, 'averageScore', 0), 2)
        );
        $showResultPosition = (bool) data_get($viewData, 'showResultPosition', true);
        $classPositionDisplay = (string) data_get($viewData, 'classPositionDisplay', '-');
        $total = AssessmentSchema::formatScore(data_get($viewData, 'totalScore', 0));
        $schoolLogoDataUri = (string) data_get($viewData, 'schoolLogoDataUri', '');
        $studentPhotoDataUri = (string) data_get($viewData, 'studentPhotoDataUri', '');
        $headSignatureDataUri = (string) data_get($viewData, 'headSignatureDataUri', '');
        $behaviourTraits = (array) data_get($viewData, 'behaviourTraits', []);
        $commentsOnly = (bool) data_get($viewData, 'assessmentSchema.comments_only', false);
        $showBehaviour = !$commentsOnly || (bool) data_get($viewData, 'resultTemplate.show_comments_only_behaviour', true);
        $headName = strtoupper((string) data_get($viewData, 'school.head_of_school_name', '-'));
        $isCumulative = (bool) data_get($viewData, 'isCumulativeResult', data_get($viewData, 'resultType') === self::RESULT_TYPE_CUMULATIVE);
        $timesPresent = (int) data_get($viewData, 'attendance.days_present', 0);
        $timesSchoolOpened = (int) data_get($viewData, 'attendanceSetting.total_school_days', 0);
        $attendanceSummary = $timesSchoolOpened > 0
            ? ($timesPresent . '/' . $timesSchoolOpened)
            : (string) $timesPresent;
        $nextTermBeginLabel = '-';
        $nextTermBeginDate = data_get($viewData, 'nextTermBeginDate');
        if (!empty($nextTermBeginDate)) {
            try {
                $nextTermBeginLabel = \Carbon\Carbon::parse($nextTermBeginDate)->format('jS M, Y');
            } catch (Throwable $e) {
                $nextTermBeginLabel = '-';
            }
        }
        $assessmentSchema = AssessmentSchema::normalizeSchema(data_get($viewData, 'assessmentSchema', []));
        $resultTemplate = (array) data_get($viewData, 'resultTemplate', []);
        $isClassic = !$isCumulative && (string) ($resultTemplate['layout'] ?? 'compact') === 'classic';
        if ($isClassic && ($assessmentSchema['layout'] ?? 'compact') !== 'classic') {
            $classicProfile = ResultPdfTemplate::normalize($resultTemplate)['score_profile'] ?? [];
            $classicProfile['layout'] = 'classic';
            $assessmentSchema = AssessmentSchema::normalizeSchema($classicProfile);
        }
        $showThirdTermPreviousTotals = !$isCumulative
            && (string) ($resultTemplate['layout'] ?? 'compact') !== 'classic'
            && (bool) ($resultTemplate['show_third_term_previous_totals'] ?? false);
        $caSummaryParts = [];
        $activeCaIndices = AssessmentSchema::activeCaIndices($assessmentSchema);
        foreach ($activeCaIndices as $index) {
            $caLabel = (string) ($assessmentSchema['ca_labels'][$index] ?? ('CA' . ($index + 1)));
            $caSummaryParts[] = $caLabel . ' (' . ((int) ($assessmentSchema['ca_maxes'][$index] ?? 0)) . ')';
        }
        $classicAssessmentParts = [];
        if ($isClassic) {
            foreach (range(0, 4) as $index) {
                $classicAssessmentParts[] = strtoupper((string) ($assessmentSchema['psychomotor_labels'][$index] ?? ('P' . ($index + 1))))
                    . ' (' . ((int) ($assessmentSchema['psychomotor_maxes'][$index] ?? 0)) . ')';
            }
            $classicAssessmentParts[] = strtoupper((string) ($assessmentSchema['quiz_label'] ?? 'QUIZ'))
                . ' (' . ((int) ($assessmentSchema['quiz_max'] ?? 0)) . ')';
            $classicAssessmentParts[] = strtoupper((string) ($assessmentSchema['note_copying_label'] ?? 'NOTE COPYING'))
                . ' (' . ((int) ($assessmentSchema['note_copying_max'] ?? 0)) . ')';
        }
        $assessmentSummary = $isCumulative
            ? 'FIRST TERM TOTAL | SECOND TERM TOTAL | THIRD TERM TOTAL | AVERAGE'
            : implode(' | ', array_merge(
                $caSummaryParts,
                [($showThirdTermPreviousTotals ? 'THIRD TERM EXAM' : 'EXAM') . ' (' . ((int) $assessmentSchema['exam_max']) . ')'],
                $classicAssessmentParts,
                $showThirdTermPreviousTotals
                    ? ['FIRST TERM TOTAL', 'SECOND TERM TOTAL', 'TOTAL SCORE', 'TOTAL AVERAGE']
                    : ['TOTAL']
            ));

        $scoreSubjectWidth = $isClassic ? '22%' : '30%';
        $scoreRemarkWidth = $isClassic ? '13%' : '16%';
        $scoreCellWidth = $isClassic
            ? number_format(65 / max(1, count($activeCaIndices) + 10), 2, '.', '') . '%'
            : '8%';

        $caHeaderHtml = '';
        if ($isCumulative) {
            $caHeaderHtml = '<th style="width:10%;">First Term</th><th style="width:10%;">Second Term</th><th style="width:10%;">Third Term</th><th style="width:10%;">Average</th>';
        } else {
            foreach ($activeCaIndices as $index) {
                $caLabel = (string) ($assessmentSchema['ca_labels'][$index] ?? ('CA' . ($index + 1)));
                $caHeaderHtml .= '<th style="width:' . $scoreCellWidth . ';">' . e(strtoupper($caLabel)) . ' (' . ((int) ($assessmentSchema['ca_maxes'][$index] ?? 0)) . ')</th>';
            }
        }
        $classicHeaderHtml = '';
        if ($isClassic) {
            foreach (range(0, 4) as $index) {
                $label = strtoupper((string) ($assessmentSchema['psychomotor_labels'][$index] ?? ('P' . ($index + 1))));
                $maximum = (int) ($assessmentSchema['psychomotor_maxes'][$index] ?? 0);
                $classicHeaderHtml .= '<th style="width:' . $scoreCellWidth . ';">' . e($label) . ' (' . $maximum . ')</th>';
            }
            $classicHeaderHtml .= '<th style="width:' . $scoreCellWidth . ';">' . e(strtoupper((string) ($assessmentSchema['quiz_label'] ?? 'QUIZ'))) . ' (' . ((int) ($assessmentSchema['quiz_max'] ?? 0)) . ')</th>';
            $classicHeaderHtml .= '<th style="width:' . $scoreCellWidth . ';">' . e(strtoupper((string) ($assessmentSchema['note_copying_label'] ?? 'NOTE COPYING'))) . ' (' . ((int) ($assessmentSchema['note_copying_max'] ?? 0)) . ')</th>';
        }
        $thirdTermHeaderHtml = $showThirdTermPreviousTotals
            ? '<th style="width:8%;">First Term Total</th><th style="width:8%;">Second Term Total</th><th style="width:8%;">Total Score</th><th style="width:8%;">Total Average</th>'
            : '';

        $rowsHtml = '';
        foreach ((array) data_get($viewData, 'rows', []) as $row) {
            $subject = strtoupper((string) ($row['subject_name'] ?? '-'));
            $exam = $row['exam'] ?? '-';
            $score = $row['total'] ?? '-';
            $grade = strtoupper((string) ($row['grade'] ?? '-'));
            $remark = strtoupper((string) ($row['remark'] ?? '-'));
            $caCellsHtml = '';
            $classicCellsHtml = '';
            $thirdTermCellsHtml = '';
            if ($isCumulative) {
                $caCellsHtml = '<td style="text-align:center;">' . e((string) ($row['first_term_total'] ?? '-')) . '</td>'
                    . '<td style="text-align:center;">' . e((string) ($row['second_term_total'] ?? '-')) . '</td>'
                    . '<td style="text-align:center;">' . e((string) ($row['third_term_total'] ?? '-')) . '</td>'
                    . '<td style="text-align:center;">' . e((string) ($row['average'] ?? '-')) . '</td>';
                $score = null;
            } else {
                foreach ($activeCaIndices as $index) {
                    $caValue = $row['ca_breakdown'][$index] ?? null;
                    $caCellsHtml .= '<td style="text-align:center;">'
                        . (($caValue === null || $caValue === '') ? '-' : AssessmentSchema::formatScore($caValue))
                        . '</td>';
                }
                if ($isClassic) {
                    $classicComponents = ClassicResultComponents::normalize($row['classic_components'] ?? null, $assessmentSchema);
                    foreach ($classicComponents['psychomotor'] as $component) {
                        $classicCellsHtml .= '<td style="text-align:center;">' . e((string) $component) . '</td>';
                    }
                    $classicCellsHtml .= '<td style="text-align:center;">' . e((string) $classicComponents['quiz']) . '</td>';
                    $classicCellsHtml .= '<td style="text-align:center;">' . e((string) $classicComponents['note_copying']) . '</td>';
                }
                if ($showThirdTermPreviousTotals) {
                    $thirdTermCellsHtml = '<td style="text-align:center;">' . e((string) ($row['first_term_total'] ?? '-')) . '</td>'
                        . '<td style="text-align:center;">' . e((string) ($row['second_term_total'] ?? '-')) . '</td>'
                        . '<td style="text-align:center;">' . e((string) ($row['combined_total_score'] ?? '-')) . '</td>'
                        . '<td style="text-align:center;">' . e((string) ($row['combined_average'] ?? '-')) . '</td>';
                }
            }
            $gradeDisplay = $showThirdTermPreviousTotals
                ? strtoupper((string) ($row['third_term_combined_grade'] ?? $row['grade'] ?? '-'))
                : $grade;
            $remarkDisplay = $showThirdTermPreviousTotals
                ? strtoupper((string) ($row['third_term_combined_remark'] ?? $row['remark'] ?? '-'))
                : $remark;

            $rowsHtml .= '<tr>'
                . '<td>' . e($subject) . '</td>'
                . $caCellsHtml
                . ($isCumulative ? '' : '<td style="text-align:center;">' . $exam . '</td>' . $classicCellsHtml . ($showThirdTermPreviousTotals ? '' : '<td style="text-align:center;">' . $score . '</td>'))
                . $thirdTermCellsHtml
                . '<td style="text-align:center;">' . e($gradeDisplay) . '</td>'
                . '<td>' . e($remarkDisplay) . '</td>'
                . '</tr>';
        }

        if ($rowsHtml === '') {
            $rowsHtml = '<tr><td colspan="' . ($isCumulative ? 7 : 5 + count($activeCaIndices) + ($isClassic ? 7 : 0) + ($showThirdTermPreviousTotals ? 4 : 0)) . '" style="text-align:center;">No result data found.</td></tr>';
        }

        $behaviourRatingFormat = (string) data_get($behaviourTraits, '0.format', 'number');
        $behaviourKey = BehaviourSchema::displayKey($behaviourRatingFormat);
        $behaviourCellsPerRow = 5;
        $behaviourRowsHtml = '';
        $behaviourChunks = $showBehaviour ? collect($behaviourTraits)->values()->chunk($behaviourCellsPerRow) : collect();
        if ($behaviourChunks->isEmpty()) {
            $behaviourChunks = collect([collect()]);
        }
        foreach ($behaviourChunks as $chunk) {
            if ($isClassic) {
                $behaviourRowsHtml .= '<table style="width:100%;border-collapse:collapse;margin-top:5px;table-layout:fixed;"><thead><tr>';
                foreach ($chunk as $trait) {
                    $label = strtoupper((string) ($trait['label'] ?? 'QUALITY'));
                    $behaviourRowsHtml .= '<th style="border:1px solid #222;padding:3px;text-align:center;font-size:5.8px;">'
                        . e($label) . '</th>';
                }
                for ($emptyCell = $chunk->count(); $emptyCell < $behaviourCellsPerRow; $emptyCell++) {
                    $behaviourRowsHtml .= '<th style="border:1px solid #222;padding:3px;">&nbsp;</th>';
                }
                $behaviourRowsHtml .= '</tr></thead><tbody><tr>';
                foreach ($chunk as $trait) {
                    $value = (string) ($trait['value'] ?? '-');
                    $behaviourRowsHtml .= '<td style="border:1px solid #222;padding:3px;text-align:center;font-weight:700;">GRADE: '
                        . e($value) . '</td>';
                }
                for ($emptyCell = $chunk->count(); $emptyCell < $behaviourCellsPerRow; $emptyCell++) {
                    $behaviourRowsHtml .= '<td style="border:1px solid #222;padding:3px;">&nbsp;</td>';
                }
                $behaviourRowsHtml .= '</tr></tbody></table>';
                continue;
            }

            $behaviourRowsHtml .= '<table style="width:100%;border-collapse:collapse;margin-top:8px;table-layout:fixed;"><thead><tr>';
            foreach ($chunk as $trait) {
                $label = strtoupper((string) ($trait['label'] ?? 'QUALITY'));
                $behaviourRowsHtml .= '<th style="border:1px solid #222;padding:3px;text-align:center;">' . e($label) . '</th>';
            }
            $behaviourRowsHtml .= '</tr></thead><tbody><tr>';
            foreach ($chunk as $trait) {
                $value = (string) ($trait['value'] ?? '-');
                $behaviourRowsHtml .= '<td style="border:1px solid #222;padding:3px;text-align:center;">GRADE: ' . e($value) . '</td>';
            }
            $behaviourRowsHtml .= '</tr></tbody></table>';
        }

        $gradeReferenceHtml = $isClassic
            ? '<table class="meta"><tr><th style="width:18%;">GRADES / KEY RATING</th><td style="width:82%;font-weight:600;">'
                . '<strong>GRADES:</strong> ' . e(GradingSchema::displayKey(data_get($viewData, 'school.grading_schema')))
                . ($showBehaviour ? '<br><strong>KEY RATING:</strong> ' . e($behaviourKey) : '')
                . '</td></tr></table>'
            : '<table class="meta"><tr><th style="width:18%;">GRADES</th>'
                . '<td style="width:82%;">' . e(GradingSchema::displayKey(data_get($viewData, 'school.grading_schema'))) . '</td></tr></table>'
                . ($showBehaviour
                    ? '<table class="meta" style="margin-top:0;"><tr><th style="width:18%;">KEY RATING</th>'
                        . '<td style="width:82%;">' . e($behaviourKey) . '</td></tr></table>'
                    : '');
        $classTeacherFooterHtml = '<table class="info-box"><tr><th>Class Teacher Name</th><td>' . e($classTeacherName) . '</td></tr></table>';
        $classTeacherFooterHtml .= '<table class="info-box"><tr><th>Class Teacher Comment</th><td>' . e($teacherComment) . '</td></tr></table>';
        $studentPhotoBlock = $studentPhotoDataUri !== ''
            ? '<img src="' . e($studentPhotoDataUri) . '" alt="Student Photo" style="width:72px;height:72px;object-fit:cover;border:1px solid #222;" />'
            : '<div style="width:72px;height:72px;border:1px solid #222;"></div>';
        $schoolLogoBlock = $schoolLogoDataUri !== ''
            ? '<img src="' . e($schoolLogoDataUri) . '" alt="School Logo" style="width:72px;height:72px;object-fit:contain;border:1px solid #222;" />'
            : '<div style="width:72px;height:72px;border:1px solid #222;"></div>';

        $signatureBlock = $headSignatureDataUri !== ''
            ? '<img src="' . e($headSignatureDataUri) . '" alt="Head Signature" style="width:140px;height:48px;object-fit:contain;border-bottom:1px dashed #6b7280;" />'
            : '<div style="width:140px;height:48px;border-bottom:1px dashed #6b7280;"></div>';
        $watermarkBlock = $schoolLogoDataUri !== ''
            ? '<img class="wm" src="' . e($schoolLogoDataUri) . '" alt="" />'
            : '';

        $classicPdfCss = $isClassic
            ? '@page { size: A4 portrait; margin: 7mm; }.scores{width:100%;table-layout:fixed;font-size:6px;}.scores th,.scores td{padding:3px 1px;overflow-wrap:anywhere;word-wrap:break-word;}.classic-result .meta td,.classic-result .scores td{font-weight:600;}.classic-result .scores th{font-size:5.4px;font-weight:700;line-height:1.1;}.classic-result .scores tr{page-break-inside:avoid;}'
            : '';
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Student Result</title>'
            . '<style>'
            . $classicPdfCss
            . 'body{font-family:Arial,Helvetica,DejaVu Sans,sans-serif;font-size:' . ($isClassic ? '7px' : '9px') . ';color:#111;}'
            . '.sheet{position:relative;border:1px solid #d1d5db;padding:10px;overflow:hidden;}'
            . '.wm{position:absolute;top:28%;left:50%;width:300px;height:300px;margin-left:-150px;opacity:.07;object-fit:contain;z-index:0;}'
            . '.content{position:relative;z-index:1;}'
            . 'h1{margin:0;font-size:16px;text-align:center;}'
            . 'h2{margin:3px 0 8px 0;font-size:11px;text-align:center;font-weight:600;}'
            . 'table{width:100%;border-collapse:collapse;margin-top:8px;}'
            . 'th,td{border:1px solid #222;padding:4px;}'
            . 'th{background:#f3f4f6;text-align:left;}'
            . '.meta td,.meta th{font-size:9px;}'
            . '.grid{width:100%;margin-top:8px;}'
            . '.grid td{vertical-align:top;border:0;padding:0;}'
            . '.section-title{font-weight:bold;margin-top:8px;}'
            . '.footer-container{margin-top:8px;border:1px solid #222;padding:6px;}'
            . '.info-box{width:100%;border-collapse:collapse;margin-top:4px;}'
            . '.info-box:first-child{margin-top:0;}'
            . '.info-box th,.info-box td{border:1px solid #222;padding:5px 6px;}'
            . '.info-box th{background:#f3f4f6;text-align:left;width:28%;}'
            . '.signature-only{border:1px solid #222;min-height:64px;display:flex;align-items:center;justify-content:center;padding:4px;text-align:center;}'
            . '</style></head><body><div class="sheet">' . $watermarkBlock . '<div class="content' . ($isClassic ? ' classic-result' : '') . '">'
            . '<table class="grid"><tr><td style="width:80px;">' . $studentPhotoBlock . '</td><td>'
            . '<h1>' . e($schoolName) . '</h1>'
            . '<h2>' . e($schoolLocation) . '</h2>'
            . '<h2>' . ($isCumulative ? 'CUMULATIVE RESULT SHEET FOR ' : 'RESULT SHEET FOR ') . e($termName) . ' - ' . e($sessionName) . '</h2>'
            . '</td><td style="width:80px;text-align:right;">' . $schoolLogoBlock . '</td></tr></table>'
            . '<table class="meta">'
            . '<tr><th style="width:20%;">Student</th><td style="width:30%;">' . e($studentName) . '</td><th style="width:20%;">Serial No</th><td style="width:30%;">' . e($studentSerial) . '</td></tr>'
            . '<tr><th>Class</th><td>' . e($className) . '</td><th>Average</th><td>' . e($average) . '</td></tr>'
            . ($showResultPosition
                ? '<tr><th>Position</th><td colspan="3">' . e($classPositionDisplay) . '</td></tr>'
                : '')
            . '<tr><th>Gender</th><td>' . e($studentSex) . '</td><th>Next Term Begins</th><td>' . e($nextTermBeginLabel) . '</td></tr>'
            . '<tr><th>Attendance</th><td>' . e($attendanceSummary) . '</td><th>Total Students</th><td>' . e((string) data_get($viewData, 'classSize', '-')) . '</td></tr>'
            . '<tr><th>Total Score</th><td>' . $total . '</td><th>Term</th><td>' . e($termName) . '</td></tr>'
            . '<tr><th>Assessment Pattern</th><td colspan="3">' . e($assessmentSummary) . '</td></tr>'
            . '</table>'
            . '<table class="scores">'
            . '<thead><tr><th style="width:' . $scoreSubjectWidth . ';">Subject</th>'
            . $caHeaderHtml
            . ($isCumulative ? '' : '<th style="width:' . $scoreCellWidth . ';">' . ($showThirdTermPreviousTotals ? 'Third Term Exam' : 'Exam') . ' (' . ((int) $assessmentSchema['exam_max']) . ')</th>' . $classicHeaderHtml . ($showThirdTermPreviousTotals ? '' : '<th style="width:' . $scoreCellWidth . ';">Total</th>'))
            . $thirdTermHeaderHtml
            . '<th style="width:' . $scoreCellWidth . ';">Grade</th><th style="width:' . $scoreRemarkWidth . ';">Remark</th></tr></thead>'
            . '<tbody>' . $rowsHtml . '</tbody>'
            . '</table>'
            . $gradeReferenceHtml
            . $behaviourRowsHtml
            . '<div class="footer-container">'
            . '<table class="grid" style="margin-top:0;"><tr><td style="width:74%;">'
            . '<table class="info-box"><tr><th>Head of School Name</th><td>' . e($headName) . '</td></tr></table>'
            . '<table class="info-box"><tr><th>Head of School Comment</th><td>' . e($headComment) . '</td></tr></table>'
            . $classTeacherFooterHtml
            . '</td><td style="width:2%;"></td><td style="width:16%;">'
            . '<div class="signature-only">' . $signatureBlock . '</div>'
            . '</td></tr></table>'
            . '</div>'
            . '</div></div></body></html>';

        return $this->renderPdfFromHtml($html);
    }

    private function renderPdfFromHtml(string $html): string
    {
        $html = mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8');

        $options = new Options();
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', true);
        $dompdfTempDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'dompdf';
        if (!is_dir($dompdfTempDir)) {
            @mkdir($dompdfTempDir, 0775, true);
        }
        $options->set('tempDir', $dompdfTempDir);
        $options->set('fontDir', $dompdfTempDir);
        $options->set('fontCache', $dompdfTempDir);
        $options->set('chroot', base_path());

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', str_contains($html, '@page { size: A4 landscape') ? 'landscape' : 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }
}










