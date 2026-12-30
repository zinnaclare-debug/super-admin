<?php

namespace App\Http\Controllers\Api\SchoolAdmin;

use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\CbtExam;
use App\Models\CbtExamQuestion;
use App\Models\Enrollment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentSubjectExclusion;
use App\Models\Term;
use App\Models\Subject;
use App\Models\TermSubject;
use App\Support\ClassTemplateSchema;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AcademicsController extends Controller
{
    /**
     * GET /api/school-admin/academics
     * Shows ONLY activated levels (session->levels) and their classes
     */
    public function index(Request $request)
    {
        $schoolId = $request->user()->school_id;
        $school = School::query()->find($schoolId);

        $session = AcademicSession::where('school_id', $schoolId)
            ->where('status', 'current')
            ->first();

        if (!$session) {
            return response()->json([
                'data' => null,
                'message' => 'No current academic session'
            ], 200);
        }

        $templateSections = ClassTemplateSchema::activeSections(
            ClassTemplateSchema::normalize($school?->class_templates)
        );
        $activeLevels = collect($templateSections)
            ->map(fn (array $section) => strtolower(trim((string) ($section['key'] ?? ''))))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $activeTemplateClassNamesByLevel = collect($templateSections)
            ->mapWithKeys(function (array $section) {
                $level = strtolower(trim((string) ($section['key'] ?? '')));

                return [
                    $level => collect(ClassTemplateSchema::activeClassNames($section))
                        ->map(fn ($name) => strtolower(trim((string) $name)))
                        ->filter()
                        ->unique()
                        ->values()
                        ->all(),
                ];
            })
            ->filter(fn (array $names, string $level) => $level !== '' && !empty($names))
            ->all();

        if (empty($activeLevels)) {
            $activeLevels = collect((array) ($session->levels ?? []))
            ->map(function ($item) {
                if (is_array($item)) {
                    return isset($item['level']) ? strtolower($item['level']) : null;
                }
                return is_string($item) ? strtolower($item) : null;
            })
            ->filter()
            ->unique()
            ->values()
            ->toArray();
        }

        if (empty($activeLevels)) {
            $activeLevelsQuery = SchoolClass::query()
                ->where('school_id', $schoolId)
                ->where('academic_session_id', $session->id);

            $activeLevels = $this->onlyTemplateActive($activeLevelsQuery, 'classes')
                ->pluck('level')
                ->map(fn ($level) => strtolower(trim((string) $level)))
                ->filter()
                ->unique()
                ->values()
                ->all();
        }

        $classesQuery = SchoolClass::where('school_id', $schoolId)
            ->where('academic_session_id', $session->id)
            ->orderBy('level')
            ->orderBy('id');

        if (!empty($activeLevels)) {
            $classesQuery->whereIn('level', $activeLevels);
        }

        $classes = $this->onlyTemplateActive($classesQuery, 'classes')
            ->get()
            ->filter(function (SchoolClass $class) use ($activeTemplateClassNamesByLevel) {
                if (empty($activeTemplateClassNamesByLevel)) {
                    return true;
                }

                $level = strtolower(trim((string) $class->level));
                $name = strtolower(trim((string) $class->name));

                return in_array($name, $activeTemplateClassNamesByLevel[$level] ?? [], true);
            })
            ->values();

        return response()->json([
            'data' => [
                'session' => $session,
                'active_levels' => $activeLevels,
                'classes' => $classes,
            ]
        ]);
    }

    /**
     * GET /api/school-admin/classes/{class}/terms/{term}/subjects
     * Return subjects attached to this class + term.
     */
    public function termSubjects(Request $request, SchoolClass $class, Term $term)
    {
        $schoolId = $request->user()->school_id;

        abort_unless($class->school_id === $schoolId, 403);
        abort_unless($term->school_id === $schoolId, 403);
        abort_unless((int)$term->academic_session_id === (int)$class->academic_session_id, 400);

        // If term_subjects has school_id column (your new migration), we use it.
        $hasSchoolId = Schema::hasColumn('term_subjects', 'school_id');

        $columns = ['subjects.id', 'subjects.name', 'subjects.code'];
        if (Schema::hasColumn('term_subjects', 'is_active')) {
            // School administrators must be able to see a retired subject so
            // they can restore it. Staff-facing queries still use active only.
            $columns[] = 'term_subjects.is_active';
            $columns[] = 'term_subjects.retired_at';
        }

        $query = Subject::query()
            ->select($columns)
            ->join('term_subjects', 'term_subjects.subject_id', '=', 'subjects.id')
            ->where('term_subjects.class_id', $class->id)
            ->where('term_subjects.term_id', $term->id)
            ->where('subjects.school_id', $schoolId)
            ->orderBy('subjects.name');

        if ($hasSchoolId) {
            $query->where('term_subjects.school_id', $schoolId);
        }

        $items = $query->get();

        return response()->json(['data' => $items]);
    }

// GET /api/school-admin/classes/{class}/terms/{term}/courses
public function termCourses(Request $request, SchoolClass $class, Term $term)
{
    $schoolId = $request->user()->school_id;

    abort_unless($class->school_id === $schoolId, 403);
    abort_unless($term->school_id === $schoolId, 403);
    abort_unless($term->academic_session_id === $class->academic_session_id, 400);

    // term_subjects = the assignment table for courses per class+term
    $query = TermSubject::query()
        ->where('term_subjects.school_id', $schoolId)
        ->where('term_subjects.class_id', $class->id)
        ->where('term_subjects.term_id', $term->id)
        ->join('subjects', 'subjects.id', '=', 'term_subjects.subject_id')
        ->leftJoin('users as teacher', 'teacher.id', '=', 'term_subjects.teacher_user_id')
        ->orderBy('subjects.name');

    $this->onlyActiveTermSubjects($query);

    $rows = $query->get([
            'term_subjects.id as term_subject_id',
            'subjects.id as subject_id',
            'subjects.name as name',
            'subjects.code as code',
            'term_subjects.teacher_user_id',
            'teacher.name as teacher_name',
        ]);

    return response()->json([
        'data' => $rows
    ]);
}




    /**
     * POST /api/school-admin/classes/{class}/subjects
     * Bulk create subjects and assign them to selected terms
     *
     * Payload:
     * {
     *   "subjects": [{"name":"Mathematics","code":"MTH"}, ...],
     *   "term_ids": [1,2,3]
     * }
     */
    public function createSubjects(Request $request, SchoolClass $class)
    {
        $schoolId = $request->user()->school_id;
        abort_unless($class->school_id === $schoolId, 403);

        $payload = $request->validate([
            'subjects' => 'required|array|min:1',
            'subjects.*.name' => 'required|string|max:100',
            'subjects.*.code' => 'nullable|string|max:20',
            'term_ids' => 'required|array|min:1',
            'term_ids.*' => 'integer',
        ]);

        $terms = Term::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $class->academic_session_id)
            ->orderBy('id')
            ->get(['id', 'name', 'is_current']);

        $termIds = collect($payload['term_ids'])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($terms->isEmpty()) {
            return response()->json(['message' => 'No terms found for this class session'], 422);
        }

        $knownTermIds = $terms->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (!empty(array_diff($termIds, $knownTermIds))) {
            return response()->json(['message' => 'One or more selected terms do not belong to this class session.'], 422);
        }

        $currentTermIndex = $terms->search(fn (Term $term) => (bool) $term->is_current);
        if ($currentTermIndex === false) {
            return response()->json(['message' => 'Set the current term before adding a subject.'], 422);
        }

        $pastTermIds = $terms->take($currentTermIndex)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (!empty(array_intersect($termIds, $pastTermIds))) {
            return response()->json([
                'message' => 'New subjects can only be added to the current term or a future term. Past terms are protected academic records.',
            ], 422);
        }

        $hasSchoolId = Schema::hasColumn('term_subjects', 'school_id');

        return DB::transaction(function () use ($payload, $schoolId, $class, $termIds, $hasSchoolId) {

            foreach ($payload['subjects'] as $s) {
                $name = trim($s['name']);

                // Subject is per-school
                $subject = Subject::updateOrCreate(
                    ['school_id' => $schoolId, 'name' => $name],
                    ['code' => $s['code'] ?? null]
                );

                foreach ($termIds as $tid) {
                    $where = [
                        'class_id' => $class->id,
                        'term_id' => $tid,
                        'subject_id' => $subject->id,
                    ];

                    if ($hasSchoolId) {
                        $where['school_id'] = $schoolId;
                    }

                    $termSubject = TermSubject::query()->firstOrNew($where);
                    if ($termSubject->exists && !$this->termSubjectIsActive($termSubject)
                        && $this->termSubjectHasActivity((int) $termSubject->id)) {
                        abort(response()->json([
                            'message' => "{$name} cannot be reactivated for a term with saved academic records. Create a new subject instead.",
                        ], 422));
                    }

                    if (Schema::hasColumn('term_subjects', 'is_active')) {
                        $termSubject->is_active = true;
                        $termSubject->retired_at = null;
                        $termSubject->retired_by_user_id = null;
                    }
                    $termSubject->save();
                }
            }

            return response()->json([
                'message' => 'Subjects created for the selected terms.'
            ], 201);
        });
    }

    /**
     * PATCH /api/school-admin/subjects/{subject}
     * Update subject name/code for this school.
     */
    public function updateSubject(Request $request, Subject $subject)
    {
        $schoolId = $request->user()->school_id;
        abort_unless((int) $subject->school_id === (int) $schoolId, 403);

        $payload = $request->validate([
            'name' => 'required|string|max:100',
            'code' => 'nullable|string|max:20',
        ]);

        $name = trim((string) $payload['name']);
        $code = filled($payload['code'] ?? null) ? trim((string) $payload['code']) : null;
        if ($name === '') {
            return response()->json(['message' => 'Subject name is required'], 422);
        }

        $duplicate = Subject::where('school_id', $schoolId)
            ->where('id', '!=', $subject->id)
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
            ->exists();

        if ($duplicate) {
            return response()->json(['message' => 'A subject with this name already exists'], 422);
        }

        if ($code !== null) {
            $codeInUse = Subject::where('school_id', $schoolId)
                ->where('id', '!=', $subject->id)
                ->whereRaw('LOWER(code) = ?', [strtolower($code)])
                ->exists();

            if ($codeInUse) {
                return response()->json([
                    'message' => 'Another subject in this school already uses this subject code.',
                ], 422);
            }
        }

        $subject->name = $name;
        $subject->code = $code;

        try {
            $subject->save();
        } catch (QueryException $e) {
            return response()->json([
                'message' => 'This subject could not be updated because its name or code is already in use.',
            ], 422);
        }

        return response()->json([
            'message' => 'Subject updated successfully',
            'data' => [
                'id' => $subject->id,
                'name' => $subject->name,
                'code' => $subject->code,
            ],
        ]);
    }

    private function onlyTemplateActive($query, string $table)
    {
        if (Schema::hasColumn($table, 'is_template_active')) {
            $query->where(function ($activeQuery) use ($table) {
                $activeQuery
                    ->where($table . '.is_template_active', true)
                    ->orWhereNull($table . '.is_template_active');
            });
        }

        return $query;
    }

    private function onlyActiveTermSubjects($query)
    {
        if (Schema::hasColumn('term_subjects', 'is_active')) {
            $query->where('term_subjects.is_active', true);
        }

        return $query;
    }

    private function termSubjectIsActive(TermSubject $termSubject): bool
    {
        return !Schema::hasColumn('term_subjects', 'is_active') || (bool) $termSubject->is_active;
    }

    private function termSubjectHasActivity(int $termSubjectId): bool
    {
        // These tables are linked to a subject assignment and must survive retirement.
        foreach ([
            'results',
            'cbt_exams',
            'class_activities',
            'topic_materials',
            'virtual_classes',
            'e_library_books',
            'teaching_materials',
            'teaching_ai_generation_jobs',
        ] as $table) {
            if (Schema::hasTable($table)
                && Schema::hasColumn($table, 'term_subject_id')
                && DB::table($table)->where('term_subject_id', $termSubjectId)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Legacy destructive endpoint. Keep older browser sessions safe.
     */
    public function deleteSubjectFromClassSession(Request $request, SchoolClass $class, Subject $subject)
    {
        $schoolId = (int) $request->user()->school_id;

        abort_unless((int) $class->school_id === $schoolId, 403);
        abort_unless((int) $subject->school_id === $schoolId, 403);

        return response()->json([
            'message' => 'Subjects are no longer deleted because that can remove saved records. Use Retire and choose the affected current or future terms.',
        ], 409);
    }

    /**
     * Retire a subject from selected current/future terms without deleting history.
     */
    public function retireSubject(Request $request, SchoolClass $class, Subject $subject)
    {
        $schoolId = (int) $request->user()->school_id;
        abort_unless((int) $class->school_id === $schoolId, 403);
        abort_unless((int) $subject->school_id === $schoolId, 403);

        if (!Schema::hasColumn('term_subjects', 'is_active')) {
            return response()->json([
                'message' => 'The subject retirement update is not installed yet. Run the database migration first.',
            ], 503);
        }

        $payload = $request->validate([
            'term_ids' => 'required|array|min:1',
            'term_ids.*' => 'integer',
        ]);

        $terms = Term::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $class->academic_session_id)
            ->orderBy('id')
            ->get(['id', 'name', 'is_current']);
        $requestedIds = collect($payload['term_ids'])->map(fn ($id) => (int) $id)->unique()->values()->all();
        $knownTermIds = $terms->pluck('id')->map(fn ($id) => (int) $id)->all();

        if (!empty(array_diff($requestedIds, $knownTermIds))) {
            return response()->json(['message' => 'One or more selected terms do not belong to this class session.'], 422);
        }

        $currentTermIndex = $terms->search(fn (Term $term) => (bool) $term->is_current);
        if ($currentTermIndex === false) {
            return response()->json(['message' => 'Set the current term before retiring a subject.'], 422);
        }

        $pastTermIds = $terms->take($currentTermIndex)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (!empty(array_intersect($requestedIds, $pastTermIds))) {
            return response()->json([
                'message' => 'Past-term subjects are protected. They remain available for historical records and cannot be retired.',
            ], 422);
        }

        return DB::transaction(function () use ($schoolId, $class, $subject, $request, $requestedIds) {
            $assignments = TermSubject::query()
                ->where('class_id', (int) $class->id)
                ->where('subject_id', (int) $subject->id)
                ->whereIn('term_id', $requestedIds)
                ->when(Schema::hasColumn('term_subjects', 'school_id'), fn ($query) => $query->where('school_id', $schoolId))
                ->get();

            if ($assignments->isEmpty()) {
                return response()->json(['message' => 'Subject is not assigned to the selected terms.'], 404);
            }

            $blockedTermIds = $assignments
                ->filter(fn (TermSubject $assignment) => $this->termSubjectHasActivity((int) $assignment->id))
                ->pluck('term_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            if (!empty($blockedTermIds)) {
                $names = Term::query()->whereIn('id', $blockedTermIds)->pluck('name')->implode(', ');
                return response()->json([
                    'message' => "This subject has saved scores or learning records in: {$names}. Those records are protected and cannot be retired.",
                ], 422);
            }

            foreach ($assignments as $assignment) {
                $assignment->update([
                    'is_active' => false,
                    'retired_at' => now(),
                    'retired_by_user_id' => (int) $request->user()->id,
                ]);
            }

            return response()->json([
                'message' => 'Subject retired from the selected terms. Historical records were not changed.',
                'meta' => ['retired_term_subjects' => $assignments->count()],
            ]);
        });
    }

    /**
     * Restore a subject to selected current/future terms without changing
     * historical result, transcript, or student-result data.
     */
    public function restoreSubject(Request $request, SchoolClass $class, Subject $subject)
    {
        $schoolId = (int) $request->user()->school_id;
        abort_unless((int) $class->school_id === $schoolId, 403);
        abort_unless((int) $subject->school_id === $schoolId, 403);

        if (!Schema::hasColumn('term_subjects', 'is_active')) {
            return response()->json([
                'message' => 'The subject retirement update is not installed yet. Run the database migration first.',
            ], 503);
        }

        $payload = $request->validate([
            'term_ids' => 'required|array|min:1',
            'term_ids.*' => 'integer',
        ]);

        $terms = Term::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $class->academic_session_id)
            ->orderBy('id')
            ->get(['id', 'name', 'is_current']);
        $requestedIds = collect($payload['term_ids'])->map(fn ($id) => (int) $id)->unique()->values()->all();
        $knownTermIds = $terms->pluck('id')->map(fn ($id) => (int) $id)->all();

        if (!empty(array_diff($requestedIds, $knownTermIds))) {
            return response()->json(['message' => 'One or more selected terms do not belong to this class session.'], 422);
        }

        $currentTermIndex = $terms->search(fn (Term $term) => (bool) $term->is_current);
        if ($currentTermIndex === false) {
            return response()->json(['message' => 'Set the current term before restoring a subject.'], 422);
        }

        $pastTermIds = $terms->take($currentTermIndex)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (!empty(array_intersect($requestedIds, $pastTermIds))) {
            return response()->json([
                'message' => 'Past-term subjects are protected and cannot be changed.',
            ], 422);
        }

        $assignments = TermSubject::query()
            ->where('class_id', (int) $class->id)
            ->where('subject_id', (int) $subject->id)
            ->whereIn('term_id', $requestedIds)
            ->where('is_active', false)
            ->when(Schema::hasColumn('term_subjects', 'school_id'), fn ($query) => $query->where('school_id', $schoolId))
            ->get();

        if ($assignments->isEmpty()) {
            return response()->json(['message' => 'This subject is already active for the selected terms.'], 422);
        }

        foreach ($assignments as $assignment) {
            $assignment->update([
                'is_active' => true,
                'retired_at' => null,
                'retired_by_user_id' => null,
            ]);
        }

        return response()->json([
            'message' => 'Subject restored for the selected terms. Historical records were not changed.',
            'meta' => ['restored_term_subjects' => $assignments->count()],
        ]);
    }

    /**
     * PATCH /api/school-admin/classes/{class}/terms/{term}/subjects/{subject}/assign-teacher
     * Assign a teacher to a subject for a specific class+term
     */
public function assignTeacherToSubject(Request $request, SchoolClass $class, Term $term, Subject $subject)
{
    $schoolId = $request->user()->school_id;

    abort_unless($class->school_id === $schoolId, 403);
    abort_unless($term->school_id === $schoolId, 403);
    abort_unless($subject->school_id === $schoolId, 403);
    abort_unless($term->academic_session_id === $class->academic_session_id, 400);

    $data = $request->validate([
        'teacher_user_id' => 'required|integer|exists:users,id',
    ]);

    // (Optional but recommended) ensure teacher belongs to same school and is staff/teacher
    $teacher = \App\Models\User::where('id', $data['teacher_user_id'])
        ->where('school_id', $schoolId)
        ->firstOrFail();

    $sessionTerms = Term::where('school_id', $schoolId)
        ->where('academic_session_id', $class->academic_session_id)
        ->orderBy('id')
        ->get(['id', 'is_current']);
    $currentIndex = $sessionTerms->search(fn (Term $item) => (bool) $item->is_current);
    $sessionTermIds = $sessionTerms
        ->slice($currentIndex === false ? 0 : $currentIndex)
        ->pluck('id')
        ->all();

    TermSubject::where('school_id', $schoolId)
        ->where('class_id', $class->id)
        ->whereIn('term_id', $sessionTermIds)
        ->where('subject_id', $subject->id)
        ->update(['teacher_user_id' => $teacher->id]);

    return response()->json(['message' => 'Teacher assigned for all terms in this session']);
}

public function unassignTeacherFromSubject(Request $request, SchoolClass $class, Term $term, Subject $subject)
{
    $schoolId = $request->user()->school_id;

    abort_unless($class->school_id === $schoolId, 403);
    abort_unless($term->school_id === $schoolId, 403);
    abort_unless($subject->school_id === $schoolId, 403);
    abort_unless($term->academic_session_id === $class->academic_session_id, 400);

    $sessionTerms = Term::where('school_id', $schoolId)
        ->where('academic_session_id', $class->academic_session_id)
        ->orderBy('id')
        ->get(['id', 'is_current']);
    $currentIndex = $sessionTerms->search(fn (Term $item) => (bool) $item->is_current);
    $sessionTermIds = $sessionTerms
        ->slice($currentIndex === false ? 0 : $currentIndex)
        ->pluck('id')
        ->all();

    TermSubject::where('school_id', $schoolId)
        ->where('class_id', $class->id)
        ->whereIn('term_id', $sessionTermIds)
        ->where('subject_id', $subject->id)
        ->update(['teacher_user_id' => null]);

    return response()->json(['message' => 'Teacher unassigned for all terms in this session']);
}

    /**
     * GET /api/school-admin/classes/{class}/terms/{term}/subjects/{subject}/students
     * List students in class+term and whether they currently offer this subject.
     */
    public function subjectStudents(Request $request, SchoolClass $class, Term $term, Subject $subject)
    {
        $schoolId = (int) $request->user()->school_id;

        abort_unless((int) $class->school_id === $schoolId, 403);
        abort_unless((int) $term->school_id === $schoolId, 403);
        abort_unless((int) $subject->school_id === $schoolId, 403);
        abort_unless((int) $term->academic_session_id === (int) $class->academic_session_id, 400);

        if (!Schema::hasTable('student_subject_exclusions')) {
            return response()->json([
                'message' => 'Student subject exclusions table is missing. Run migrations first.',
            ], 422);
        }

        $termSubject = TermSubject::query()
            ->where('class_id', (int) $class->id)
            ->where('term_id', (int) $term->id)
            ->where('subject_id', (int) $subject->id)
            ->when(Schema::hasColumn('term_subjects', 'school_id'), function ($query) use ($schoolId) {
                $query->where('school_id', $schoolId);
            })
            ->first();

        if (!$termSubject) {
            return response()->json([
                'message' => 'Subject is not mapped to the selected class and term.',
            ], 404);
        }

        $studentQuery = Enrollment::query()
            ->join('students', 'students.id', '=', 'enrollments.student_id')
            ->join('users', 'users.id', '=', 'students.user_id')
            ->leftJoin('class_departments', 'class_departments.id', '=', 'enrollments.department_id')
            ->where('enrollments.class_id', (int) $class->id)
            ->where('enrollments.term_id', (int) $term->id)
            ->where('students.school_id', $schoolId)
            ->where('users.is_active', true)
            ->select([
                'students.id as student_id',
                'users.name as student_name',
                'users.username as student_username',
                'class_departments.name as department_name',
            ])
            ->distinct()
            ->orderBy('users.name');

        if (Schema::hasColumn('enrollments', 'school_id')) {
            $studentQuery->where('enrollments.school_id', $schoolId);
        }

        if (Schema::hasColumn('students', 'status')) {
            $studentQuery->where(function ($query) {
                $query->whereNull('students.status')
                    ->orWhere('students.status', '!=', 'graduated');
            });
        }

        $students = $studentQuery->get();
        $studentIds = $students->pluck('student_id')->map(fn ($id) => (int) $id)->all();

        $excludedStudentIds = [];
        if (!empty($studentIds)) {
            $excludedStudentIds = StudentSubjectExclusion::query()
                ->where('school_id', $schoolId)
                ->where('academic_session_id', (int) $class->academic_session_id)
                ->where('class_id', (int) $class->id)
                ->where('subject_id', (int) $subject->id)
                ->whereIn('student_id', $studentIds)
                ->pluck('student_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        return response()->json([
            'data' => $students->map(function ($student) use ($excludedStudentIds) {
                $studentId = (int) $student->student_id;
                $offering = !in_array($studentId, $excludedStudentIds, true);

                return [
                    'student_id' => $studentId,
                    'student_name' => (string) $student->student_name,
                    'student_username' => (string) $student->student_username,
                    'department_name' => $student->department_name,
                    'offering' => $offering,
                ];
            })->values()->all(),
            'meta' => [
                'class_id' => (int) $class->id,
                'class_name' => (string) $class->name,
                'term_id' => (int) $term->id,
                'term_name' => (string) $term->name,
                'subject_id' => (int) $subject->id,
                'subject_name' => (string) $subject->name,
            ],
        ]);
    }

    /**
     * PATCH /api/school-admin/classes/{class}/terms/{term}/subjects/{subject}/students/{student}/offering
     * Toggle if a student offers this subject for the whole class session.
     */
    public function setStudentSubjectOffering(
        Request $request,
        SchoolClass $class,
        Term $term,
        Subject $subject,
        Student $student
    ) {
        $schoolId = (int) $request->user()->school_id;

        abort_unless((int) $class->school_id === $schoolId, 403);
        abort_unless((int) $term->school_id === $schoolId, 403);
        abort_unless((int) $subject->school_id === $schoolId, 403);
        abort_unless((int) $student->school_id === $schoolId, 403);
        abort_unless((int) $term->academic_session_id === (int) $class->academic_session_id, 400);

        if (Schema::hasColumn('students', 'status') && $student->status === 'graduated') {
            return response()->json([
                'message' => 'Graduated students cannot be assigned to subjects.',
            ], 422);
        }

        if (!Schema::hasTable('student_subject_exclusions')) {
            return response()->json([
                'message' => 'Student subject exclusions table is missing. Run migrations first.',
            ], 422);
        }

        $payload = $request->validate([
            'offering' => 'required|boolean',
        ]);
        $offering = (bool) $payload['offering'];

        $isEnrolledQuery = Enrollment::query()
            ->where('class_id', (int) $class->id)
            ->where('term_id', (int) $term->id)
            ->where('student_id', (int) $student->id);
        if (Schema::hasColumn('enrollments', 'school_id')) {
            $isEnrolledQuery->where('school_id', $schoolId);
        }

        $isEnrolled = $isEnrolledQuery->exists();
        $isInClassSession = DB::table('class_students')
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $class->academic_session_id)
            ->where('class_id', (int) $class->id)
            ->where('student_id', (int) $student->id)
            ->exists();

        if (!$isEnrolled && !$isInClassSession) {
            return response()->json([
                'message' => 'Student is not assigned to the selected class/session.',
            ], 422);
        }

        $termSubjectIds = $this->sessionTermSubjectIds($schoolId, $class, $subject);
        if (empty($termSubjectIds)) {
            return response()->json([
                'message' => 'Subject is not mapped for this class session.',
            ], 404);
        }

        DB::transaction(function () use (
            $offering,
            $schoolId,
            $class,
            $subject,
            $student
        ) {
            if ($offering) {
                StudentSubjectExclusion::query()
                    ->where('school_id', $schoolId)
                    ->where('academic_session_id', (int) $class->academic_session_id)
                    ->where('class_id', (int) $class->id)
                    ->where('subject_id', (int) $subject->id)
                    ->where('student_id', (int) $student->id)
                    ->delete();
                return;
            }

            StudentSubjectExclusion::query()->updateOrCreate([
                'school_id' => $schoolId,
                'academic_session_id' => (int) $class->academic_session_id,
                'class_id' => (int) $class->id,
                'subject_id' => (int) $subject->id,
                'student_id' => (int) $student->id,
            ], []);
        });

        return response()->json([
            'message' => $offering
                ? 'Student restored to this subject for the class session.'
                : 'Student removed from this subject for the class session.',
            'meta' => [
                'offering' => $offering,
                'deleted_results' => 0,
            ],
        ]);
    }

    /**
     * Bulk toggle subject offering without deleting saved academic records.
     */
    public function setStudentsSubjectOfferingBulk(
        Request $request,
        SchoolClass $class,
        Term $term,
        Subject $subject
    ) {
        $schoolId = (int) $request->user()->school_id;

        abort_unless((int) $class->school_id === $schoolId, 403);
        abort_unless((int) $term->school_id === $schoolId, 403);
        abort_unless((int) $subject->school_id === $schoolId, 403);
        abort_unless((int) $term->academic_session_id === (int) $class->academic_session_id, 400);

        if (!Schema::hasTable('student_subject_exclusions')) {
            return response()->json([
                'message' => 'Student subject exclusions table is missing. Run migrations first.',
            ], 422);
        }

        $payload = $request->validate([
            'student_ids' => 'required|array|min:1',
            'student_ids.*' => 'integer|distinct',
            'offering' => 'required|boolean',
        ]);
        $studentIds = collect($payload['student_ids'])->map(fn ($id) => (int) $id)->unique()->values()->all();
        $offering = (bool) $payload['offering'];

        $termSubjectExists = TermSubject::query()
            ->where('class_id', (int) $class->id)
            ->where('term_id', (int) $term->id)
            ->where('subject_id', (int) $subject->id)
            ->when(Schema::hasColumn('term_subjects', 'school_id'), fn ($query) => $query->where('school_id', $schoolId))
            ->exists();
        if (!$termSubjectExists) {
            return response()->json(['message' => 'Subject is not mapped to the selected class and term.'], 404);
        }

        $enrolledQuery = Enrollment::query()
            ->where('class_id', (int) $class->id)
            ->where('term_id', (int) $term->id)
            ->whereIn('student_id', $studentIds);
        if (Schema::hasColumn('enrollments', 'school_id')) {
            $enrolledQuery->where('school_id', $schoolId);
        }

        $validIds = $enrolledQuery->pluck('student_id')->map(fn ($id) => (int) $id)->all();
        $validIds = array_values(array_unique(array_merge(
            $validIds,
            DB::table('class_students')
                ->where('school_id', $schoolId)
                ->where('academic_session_id', (int) $class->academic_session_id)
                ->where('class_id', (int) $class->id)
                ->whereIn('student_id', $studentIds)
                ->pluck('student_id')
                ->map(fn ($id) => (int) $id)
                ->all()
        )));

        $invalidIds = array_values(array_diff($studentIds, $validIds));
        if (!empty($invalidIds)) {
            return response()->json([
                'message' => 'One or more selected students are not assigned to this class and session.',
                'student_ids' => $invalidIds,
            ], 422);
        }

        DB::transaction(function () use ($offering, $schoolId, $class, $subject, $studentIds) {
            $query = StudentSubjectExclusion::query()
                ->where('school_id', $schoolId)
                ->where('academic_session_id', (int) $class->academic_session_id)
                ->where('class_id', (int) $class->id)
                ->where('subject_id', (int) $subject->id)
                ->whereIn('student_id', $studentIds);

            if ($offering) {
                $query->delete();
                return;
            }

            foreach ($studentIds as $studentId) {
                StudentSubjectExclusion::query()->updateOrCreate([
                    'school_id' => $schoolId,
                    'academic_session_id' => (int) $class->academic_session_id,
                    'class_id' => (int) $class->id,
                    'subject_id' => (int) $subject->id,
                    'student_id' => $studentId,
                ], []);
            }
        });

        return response()->json([
            'message' => $offering
                ? 'Selected students restored to this subject.'
                : 'Selected students removed from this subject. Existing results were preserved.',
            'meta' => [
                'offering' => $offering,
                'updated_students' => count($studentIds),
            ],
        ]);
    }

    private function sessionTermSubjectIds(int $schoolId, SchoolClass $class, Subject $subject): array
    {
        $sessionTermIds = Term::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $class->academic_session_id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (empty($sessionTermIds)) {
            return [];
        }

        return TermSubject::query()
            ->where('class_id', (int) $class->id)
            ->where('subject_id', (int) $subject->id)
            ->whereIn('term_id', $sessionTermIds)
            ->when(Schema::hasColumn('term_subjects', 'school_id'), function ($query) use ($schoolId) {
                $query->where('school_id', $schoolId);
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * GET /api/school-admin/classes/{class}/terms/{term}/subjects/{subject}/cbt-exams
     * List CBT exams created by staff for this subject assignment.
     */
    public function cbtExamsForSubject(Request $request, SchoolClass $class, Term $term, Subject $subject)
    {
        $schoolId = $request->user()->school_id;

        abort_unless((int) $class->school_id === (int) $schoolId, 403);
        abort_unless((int) $term->school_id === (int) $schoolId, 403);
        abort_unless((int) $subject->school_id === (int) $schoolId, 403);
        abort_unless((int) $term->academic_session_id === (int) $class->academic_session_id, 400);

        $termSubject = TermSubject::query()
            ->where('school_id', $schoolId)
            ->where('class_id', $class->id)
            ->where('term_id', $term->id)
            ->where('subject_id', $subject->id)
            ->first();

        if (!$termSubject) {
            return response()->json(['data' => []]);
        }

        $rows = CbtExam::query()
            ->where('cbt_exams.school_id', $schoolId)
            ->where('cbt_exams.term_subject_id', $termSubject->id)
            ->leftJoin('users as staff', 'staff.id', '=', 'cbt_exams.teacher_user_id')
            ->orderByDesc('cbt_exams.id')
            ->get([
                'cbt_exams.id',
                'cbt_exams.title',
                'cbt_exams.instructions',
                'cbt_exams.starts_at',
                'cbt_exams.ends_at',
                'cbt_exams.duration_minutes',
                'cbt_exams.status',
                'cbt_exams.teacher_user_id',
                'staff.name as teacher_name',
            ])
            ->map(function ($exam) use ($schoolId) {
                $exam->questions_count = CbtExamQuestion::where('school_id', $schoolId)
                    ->where('cbt_exam_id', $exam->id)
                    ->count();
                return $exam;
            });

        return response()->json([
            'data' => $rows,
            'meta' => [
                'term_subject_id' => $termSubject->id,
                'class_name' => $class->name,
                'class_level' => $class->level,
                'term_name' => $term->name,
                'subject_name' => $subject->name,
            ],
        ]);
    }

    /**
     * PATCH /api/school-admin/cbt/exams/{exam}/publish
     * Final school-admin publish control for student visibility.
     */
    public function publishCbtExam(Request $request, CbtExam $exam)
    {
        $schoolId = $request->user()->school_id;
        abort_unless((int) $exam->school_id === (int) $schoolId, 403);

        $termSubject = TermSubject::query()
            ->where('school_id', $schoolId)
            ->where('id', $exam->term_subject_id)
            ->first();

        if (!$termSubject) {
            return response()->json(['message' => 'Exam subject mapping not found'], 404);
        }

        $class = SchoolClass::query()
            ->where('school_id', $schoolId)
            ->where('id', $termSubject->class_id)
            ->first();

        if (!$class) {
            return response()->json(['message' => 'Class not found for this exam mapping'], 404);
        }

        $questionCount = CbtExamQuestion::where('school_id', $schoolId)
            ->where('cbt_exam_id', $exam->id)
            ->count();
        if ($questionCount < 1) {
            return response()->json(['message' => 'Cannot publish exam without questions'], 422);
        }

        $exam->status = 'published';
        $exam->save();

        return response()->json([
            'message' => 'CBT exam published',
            'data' => [
                'id' => $exam->id,
                'status' => $exam->status,
            ],
        ]);
    }


}
