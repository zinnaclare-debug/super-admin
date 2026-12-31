<?php

namespace App\Http\Controllers\Api\SchoolAdmin;

use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\ClassDepartment;
use App\Models\LevelDepartment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Term;
use App\Models\TermSubject;
use App\Models\User;
use App\Support\ClassTemplateSchema;
use App\Support\DepartmentTemplateSync;
use App\Support\SchoolSubscriptionBilling;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AcademicSessionController extends Controller
{
    public function index(Request $request)
    {
        $schoolId = (int) $request->user()->school_id;

        $sessions = AcademicSession::query()
            ->where('school_id', $schoolId)
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['data' => $sessions]);
    }

    public function store(Request $request)
    {
        $schoolId = (int) $request->user()->school_id;

        $data = $request->validate([
            'session_name' => 'required|string|max:50',
            'academic_year' => 'nullable|string|max:20',
        ]);

        return DB::transaction(function () use ($schoolId, $data) {
            $school = School::query()->find($schoolId);
            if (!$school) {
                return response()->json(['message' => 'School not found.'], 404);
            }

            $classTemplates = ClassTemplateSchema::normalize($school->class_templates);
            $activeSections = ClassTemplateSchema::activeSections($classTemplates);
            if (empty($activeSections)) {
                return response()->json([
                    'message' => 'No class template configured. Set class templates in School Information first.',
                ], 422);
            }

            $activeLevels = array_values(array_map(
                fn (array $section) => strtolower(trim((string) ($section['key'] ?? ''))),
                $activeSections
            ));

            $session = AcademicSession::create([
                'school_id' => $schoolId,
                'session_name' => $data['session_name'],
                'academic_year' => $data['academic_year'] ?? $data['session_name'],
                'status' => 'pending',
                'levels' => $activeLevels,
            ]);

            foreach (['First Term', 'Second Term', 'Third Term'] as $name) {
                Term::firstOrCreate([
                    'school_id' => $schoolId,
                    'academic_session_id' => $session->id,
                    'name' => $name,
                ], [
                    'is_current' => false,
                ]);
            }

            foreach ($activeSections as $section) {
                $level = strtolower(trim((string) ($section['key'] ?? '')));
                $classNames = ClassTemplateSchema::activeClassNames($section);

                foreach ($classNames as $className) {
                    SchoolClass::firstOrCreate([
                        'school_id' => $schoolId,
                        'academic_session_id' => $session->id,
                        'level' => $level,
                        'name' => $className,
                    ]);
                }
            }

            $departmentTemplateMap = DepartmentTemplateSync::normalizeClassTemplateMap(
                $school->department_templates ?? [],
                $classTemplates
            );
            DepartmentTemplateSync::syncClassTemplatesToSession(
                $schoolId,
                (int) $session->id,
                $classTemplates,
                ['by_class' => $departmentTemplateMap]
            );

            $this->copyPreviousSessionTeacherAssignments($schoolId, (int) $session->id);
            $this->copyPreviousSessionSubjectMappings($schoolId, (int) $session->id);
            $this->graduateStudentsWithoutNextClass($schoolId, (int) $session->id, $classTemplates);

            return response()->json(['data' => $session], 201);
        });
    }

    public function update(Request $request, AcademicSession $session)
    {
        $schoolId = (int) $request->user()->school_id;
        abort_unless((int) $session->school_id === $schoolId, 403);

        $payload = $request->validate([
            'session_name' => 'required|string|max:50',
            'academic_year' => 'nullable|string|max:50',
        ]);

        $session->update([
            'session_name' => $payload['session_name'],
            'academic_year' => $payload['academic_year'] ?? null,
        ]);

        return response()->json(['data' => $session]);
    }

    public function destroy(Request $request, AcademicSession $session)
    {
        return response()->json([
            'message' => 'Only platform administrators can delete academic sessions.',
        ], 403);
    }

    public function setStatus(Request $request, AcademicSession $session)
    {
        $schoolId = (int) $request->user()->school_id;
        abort_unless((int) $session->school_id === $schoolId, 403);

        $payload = $request->validate([
            'status' => ['required', 'in:current,completed'],
            'current_selection_code' => ['nullable', 'digits:4'],
        ]);

        if ($payload['status'] === 'current' && ! hash_equals('4722', (string) ($payload['current_selection_code'] ?? ''))) {
            return response()->json([
                'message' => 'Invalid current selection confirmation code.',
                'errors' => [
                    'current_selection_code' => ['Invalid current selection confirmation code.'],
                ],
            ], 422);
        }

        return DB::transaction(function () use ($schoolId, $session, $payload) {
            $school = School::query()->findOrFail($schoolId);

            if ($payload['status'] === 'current') {
                AcademicSession::query()
                    ->where('school_id', $schoolId)
                    ->where('status', 'current')
                    ->where('id', '!=', $session->id)
                    ->update(['status' => 'completed']);

                $hasCurrentTerm = Term::query()
                    ->where('school_id', $schoolId)
                    ->where('academic_session_id', $session->id)
                    ->where('is_current', true)
                    ->exists();

                if (! $hasCurrentTerm) {
                    Term::query()
                        ->where('school_id', $schoolId)
                        ->where('academic_session_id', $session->id)
                        ->update(['is_current' => false]);

                    $firstTerm = Term::query()
                        ->where('school_id', $schoolId)
                        ->where('academic_session_id', $session->id)
                        ->orderBy('id')
                        ->first();

                    if ($firstTerm) {
                        $firstTerm->update(['is_current' => true]);
                    }
                }

                $school->school_results_published = false;
                $school->save();

                $settings = SchoolSubscriptionBilling::getSettings($school);
                SchoolSubscriptionBilling::clearPendingOverride($settings);
            } else {
                Term::query()
                    ->where('school_id', $schoolId)
                    ->where('academic_session_id', $session->id)
                    ->update(['is_current' => false]);
            }

            $session->update(['status' => $payload['status']]);

            return response()->json([
                'message' => 'Academic session status updated successfully.',
                'data' => $session->fresh(),
                'sessions' => AcademicSession::query()->where('school_id', $schoolId)->orderByDesc('created_at')->get(),
                'results_published' => (bool) $school->results_published,
                'school_results_published' => (bool) $school->school_results_published,
                'results_effectively_published' => $school->resultsArePublished(),
            ]);
        });
    }

    public function details(Request $request, AcademicSession $session)
    {
        $schoolId = (int) $request->user()->school_id;
        abort_unless((int) $session->school_id === $schoolId, 403);

        $levels = collect((array) ($session->levels ?? []))
            ->map(function ($item) {
                $value = is_array($item) ? ($item['level'] ?? null) : $item;
                return strtolower(trim((string) $value));
            })
            ->filter(fn ($value) => $value !== '')
            ->unique()
            ->values()
            ->all();

        // The stored session-level list can become stale after class templates
        // are edited. Always merge in levels from the actual session classes so
        // configured classes remain visible on the session overview.
        $classLevelsQuery = SchoolClass::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $session->id)
            ->orderBy('id');

        $classLevels = $this->onlyTemplateActive($classLevelsQuery, 'classes')
            ->pluck('level')
            ->map(fn ($value) => strtolower(trim((string) $value)))
            ->filter(fn ($value) => $value !== '')
            ->unique()
            ->values()
            ->all();

        $levels = collect(array_merge($levels, $classLevels))
            ->filter(fn ($value) => $value !== '')
            ->unique()
            ->values()
            ->all();

        $data = [];
        foreach ($levels as $level) {
            $classesQuery = SchoolClass::query()
                ->where('school_id', $schoolId)
                ->where('academic_session_id', $session->id)
                ->where('level', $level);

            $classes = $this->onlyTemplateActive($classesQuery, 'classes')
                ->orderBy('id')
                ->get();
            $classIds = $classes->pluck('id')->map(fn ($id) => (int) $id)->all();
            $departmentsByClass = collect();

            if (!empty($classIds) && Schema::hasTable('class_departments')) {
                $departmentsQuery = ClassDepartment::query()
                    ->leftJoin('users as department_teachers', 'department_teachers.id', '=', 'class_departments.class_teacher_user_id')
                    ->where('class_departments.school_id', $schoolId)
                    ->whereIn('class_departments.class_id', $classIds)
                    ->orderBy('class_departments.name');

                $departmentsByClass = $this->onlyTemplateActive($departmentsQuery, 'class_departments')
                    ->get([
                        'class_departments.id',
                        'class_departments.class_id',
                        'class_departments.name',
                        'class_departments.class_teacher_user_id',
                        'department_teachers.name as class_teacher_name',
                    ])
                    ->groupBy('class_id');
            }

            $data[] = [
                'level' => $level,
                'classes' => $classes->map(function (SchoolClass $class) use ($departmentsByClass) {
                    $class->setAttribute('departments', collect($departmentsByClass->get($class->id, []))
                        ->map(fn ($department) => [
                            'id' => (int) $department->id,
                            'name' => (string) $department->name,
                            'class_teacher_user_id' => $department->class_teacher_user_id ? (int) $department->class_teacher_user_id : null,
                            'class_teacher_name' => $department->class_teacher_name ? (string) $department->class_teacher_name : '',
                        ])
                        ->values()
                        ->all());

                    return $class;
                })->values(),
            ];
        }

        $terms = Term::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $session->id)
            ->orderBy('id')
            ->get(['id', 'name', 'is_current']);
        $currentTerm = $terms->firstWhere('is_current', true);

        return response()->json([
            'data' => [
                'session' => $session,
                'terms' => $terms,
                'current_term' => $currentTerm,
                'levels' => $data,
            ],
        ]);
    }

    public function setCurrentTerm(Request $request, Term $term)
    {
        $schoolId = (int) $request->user()->school_id;
        abort_unless((int) $term->school_id === $schoolId, 403);

        $session = AcademicSession::query()
            ->where('id', $term->academic_session_id)
            ->where('school_id', $schoolId)
            ->first();

        if (!$session || $session->status !== 'current') {
            return response()->json([
                'message' => 'Current term can only be set for the current academic session',
            ], 422);
        }

        Term::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $term->academic_session_id)
            ->update(['is_current' => false]);

        $term->update(['is_current' => true]);

        return response()->json(['data' => $term]);
    }

    public function createLevelDepartment(Request $request, AcademicSession $session)
    {
        $schoolId = (int) $request->user()->school_id;
        abort_unless((int) $session->school_id === $schoolId, 403);

        $payload = $request->validate([
            'level' => 'required|string|max:60',
            'name' => 'required|string|max:50',
        ]);

        $requestedLevel = strtolower(trim((string) $payload['level']));

        $allowedLevels = collect((array) ($session->levels ?? []))
            ->map(function ($item) {
                $value = is_array($item) ? ($item['level'] ?? null) : $item;
                return strtolower(trim((string) $value));
            })
            ->filter(fn ($value) => $value !== '')
            ->unique()
            ->values()
            ->all();

        if (empty($allowedLevels)) {
            $allowedLevelsQuery = SchoolClass::query()
                ->where('school_id', $schoolId)
                ->where('academic_session_id', $session->id);

            $allowedLevels = $this->onlyTemplateActive($allowedLevelsQuery, 'classes')
                ->pluck('level')
                ->map(fn ($value) => strtolower(trim((string) $value)))
                ->filter(fn ($value) => $value !== '')
                ->unique()
                ->values()
                ->all();
        }

        abort_unless(in_array($requestedLevel, $allowedLevels, true), 403);

        $exists = LevelDepartment::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $session->id)
            ->where('level', $requestedLevel)
            ->where('name', trim((string) $payload['name']))
            ->exists();
        if ($exists) {
            return response()->json(['message' => 'Department already exists'], 409);
        }

        $department = LevelDepartment::create(array_merge([
            'school_id' => $schoolId,
            'academic_session_id' => $session->id,
            'level' => $requestedLevel,
            'name' => trim((string) $payload['name']),
        ], $this->templateActiveValues('level_departments', true)));

        return response()->json(['data' => $department], 201);
    }

    public function classTerms(Request $request, SchoolClass $class)
    {
        $schoolId = (int) $request->user()->school_id;
        abort_unless((int) $class->school_id === $schoolId, 403);

        $terms = Term::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $class->academic_session_id)
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => [
                'class' => $class,
                'terms' => $terms,
            ],
        ]);
    }

    public function updateTerm(Request $request, Term $term)
    {
        $schoolId = (int) $request->user()->school_id;
        abort_unless((int) $term->school_id === $schoolId, 403);

        $payload = $request->validate([
            'name' => 'required|string|max:50',
        ]);

        $term->update(['name' => $payload['name']]);

        return response()->json(['data' => $term]);
    }

    public function deleteTerm(Request $request, Term $term)
    {
        $schoolId = (int) $request->user()->school_id;
        abort_unless((int) $term->school_id === $schoolId, 403);

        $term->delete();

        return response()->json(['message' => 'Term deleted']);
    }



    private function resolveSourceSessionForCarryOver(int $schoolId, int $newSessionId): ?AcademicSession
    {
        $currentSession = AcademicSession::query()
            ->where('school_id', $schoolId)
            ->where('id', '!=', $newSessionId)
            ->where('status', 'current')
            ->latest('created_at')
            ->first();

        if ($currentSession) {
            return $currentSession;
        }

        return AcademicSession::query()
            ->where('school_id', $schoolId)
            ->where('id', '!=', $newSessionId)
            ->latest('created_at')
            ->first();
    }
    private function copyPreviousSessionTeacherAssignments(int $schoolId, int $newSessionId): void
    {
        $previousSession = $this->resolveSourceSessionForCarryOver($schoolId, $newSessionId);

        if (!$previousSession) {
            return;
        }

        $previousClasses = SchoolClass::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $previousSession->id)
            ->get(['id', 'level', 'name', 'class_teacher_user_id'])
            ->keyBy(fn ($class) => strtolower((string) $class->level) . '|' . strtolower(trim((string) $class->name)));

        $newClasses = SchoolClass::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $newSessionId)
            ->get(['id', 'level', 'name', 'class_teacher_user_id']);

        if ($previousClasses->isEmpty() || $newClasses->isEmpty()) {
            return;
        }

        $canCopyDepartmentTeachers = Schema::hasTable('class_departments')
            && Schema::hasColumn('class_departments', 'class_teacher_user_id');

        foreach ($newClasses as $newClass) {
            $classKey = strtolower((string) $newClass->level) . '|' . strtolower(trim((string) $newClass->name));
            $previousClass = $previousClasses->get($classKey);

            if (!$previousClass) {
                continue;
            }

            if (!empty($previousClass->class_teacher_user_id)) {
                $newClass->class_teacher_user_id = (int) $previousClass->class_teacher_user_id;
                $newClass->save();
            }

            if (!$canCopyDepartmentTeachers) {
                continue;
            }

            $previousDepartments = ClassDepartment::query()
                ->where('school_id', $schoolId)
                ->where('class_id', (int) $previousClass->id)
                ->get(['id', 'name', 'class_teacher_user_id'])
                ->keyBy(fn ($department) => strtolower(trim((string) $department->name)));

            if ($previousDepartments->isEmpty()) {
                continue;
            }

            $newDepartments = ClassDepartment::query()
                ->where('school_id', $schoolId)
                ->where('class_id', (int) $newClass->id)
                ->get(['id', 'name', 'class_teacher_user_id']);

            foreach ($newDepartments as $newDepartment) {
                $departmentKey = strtolower(trim((string) $newDepartment->name));
                $previousDepartment = $previousDepartments->get($departmentKey);

                if (!$previousDepartment || empty($previousDepartment->class_teacher_user_id)) {
                    continue;
                }

                $newDepartment->class_teacher_user_id = (int) $previousDepartment->class_teacher_user_id;
                $newDepartment->save();
            }
        }
    }
    private function copyPreviousSessionSubjectMappings(int $schoolId, int $newSessionId): void
    {
        $previousSession = $this->resolveSourceSessionForCarryOver($schoolId, $newSessionId);

        if (!$previousSession) {
            return;
        }

        $previousTerms = Term::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $previousSession->id)
            ->get(['id', 'name']);
        $newTerms = Term::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $newSessionId)
            ->get(['id', 'name']);

        if ($previousTerms->isEmpty() || $newTerms->isEmpty()) {
            return;
        }

        $previousTermNameById = $previousTerms->mapWithKeys(
            fn ($term) => [(int) $term->id => strtolower(trim((string) $term->name))]
        );
        $newTermByName = $newTerms->keyBy(fn ($term) => strtolower(trim((string) $term->name)));

        $previousClasses = SchoolClass::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $previousSession->id)
            ->get(['id', 'level', 'name'])
            ->keyBy(fn ($class) => strtolower((string) $class->level) . '|' . strtolower(trim((string) $class->name)));
        $newClasses = SchoolClass::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $newSessionId)
            ->get(['id', 'level', 'name']);

        if ($previousClasses->isEmpty() || $newClasses->isEmpty()) {
            return;
        }

        $hasSchoolId = Schema::hasColumn('term_subjects', 'school_id');
        $hasTeacherUserId = Schema::hasColumn('term_subjects', 'teacher_user_id');

        foreach ($newClasses as $newClass) {
            $classKey = strtolower((string) $newClass->level) . '|' . strtolower(trim((string) $newClass->name));
            $previousClass = $previousClasses->get($classKey);
            if (!$previousClass) {
                continue;
            }

            $assignmentQuery = TermSubject::query()
                ->where('class_id', $previousClass->id)
                ->whereIn('term_id', $previousTerms->pluck('id'));
            if ($hasSchoolId) {
                $assignmentQuery->where('school_id', $schoolId);
            }

            $assignments = $assignmentQuery->get();
            if ($assignments->isEmpty()) {
                continue;
            }

            foreach ($assignments as $assignment) {
                $oldTermName = $previousTermNameById->get((int) $assignment->term_id);
                if (!$oldTermName) {
                    continue;
                }

                $newTerm = $newTermByName->get($oldTermName);
                if (!$newTerm) {
                    continue;
                }

                $where = [
                    'class_id' => (int) $newClass->id,
                    'term_id' => (int) $newTerm->id,
                    'subject_id' => (int) $assignment->subject_id,
                ];
                if ($hasSchoolId) {
                    $where['school_id'] = $schoolId;
                }

                $values = [];
                if ($hasTeacherUserId) {
                    $values['teacher_user_id'] = $assignment->teacher_user_id;
                }

                TermSubject::updateOrCreate($where, $values);
            }
        }
    }

    private function graduateStudentsWithoutNextClass(int $schoolId, int $newSessionId, array $classTemplates): void
    {
        if (!Schema::hasColumn('students', 'status')) {
            return;
        }

        $previousSession = $this->resolveSourceSessionForCarryOver($schoolId, $newSessionId);
        if (!$previousSession) {
            return;
        }

        $sourceClasses = SchoolClass::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $previousSession->id)
            ->get(['id', 'level', 'name']);

        $targetClasses = SchoolClass::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $newSessionId)
            ->get(['id', 'level', 'name']);

        if ($sourceClasses->isEmpty() || $targetClasses->isEmpty()) {
            return;
        }

        $graduatingClassIds = $sourceClasses
            ->filter(fn (SchoolClass $class) => $this->resolveNextClassForGraduationCheck($schoolId, $class, $targetClasses, $classTemplates) === null)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if (empty($graduatingClassIds)) {
            return;
        }

        $studentIds = DB::table('class_students')
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $previousSession->id)
            ->whereIn('class_id', $graduatingClassIds)
            ->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (empty($studentIds)) {
            return;
        }

        $userIds = Student::query()
            ->where('school_id', $schoolId)
            ->whereIn('id', $studentIds)
            ->where(function ($query) {
                $query->whereNull('status')->orWhere('status', '!=', 'graduated');
            })
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        Student::query()
            ->where('school_id', $schoolId)
            ->whereIn('id', $studentIds)
            ->update([
                'status' => 'graduated',
                'graduated_at' => now(),
                'graduation_session_id' => (int) $previousSession->id,
                'updated_at' => now(),
            ]);

        if (!empty($userIds)) {
            User::query()
                ->where('school_id', $schoolId)
                ->whereIn('id', $userIds)
                ->where('role', 'student')
                ->update([
                    'is_active' => false,
                    'updated_at' => now(),
                ]);
        }
    }

    private function resolveNextClassForGraduationCheck(int $schoolId, SchoolClass $sourceClass, $targetClasses, array $classTemplates): ?SchoolClass
    {
        $templateMapped = $this->resolveNextClassUsingTemplatesForGraduation($sourceClass, $targetClasses, $classTemplates);
        if ($templateMapped) {
            return $templateMapped;
        }

        $sourceRank = $this->classProgressionRank((string) $sourceClass->name, (string) $sourceClass->level);
        $targetRank = $this->nextClassProgressionRank($sourceRank);
        if ($targetRank === null) {
            return null;
        }

        return $targetClasses->first(function (SchoolClass $class) use ($targetRank) {
            return $this->classProgressionRank((string) $class->name, (string) $class->level) === $targetRank;
        });
    }

    private function resolveNextClassUsingTemplatesForGraduation(SchoolClass $sourceClass, $targetClasses, array $classTemplates): ?SchoolClass
    {
        $sections = ClassTemplateSchema::activeSections($classTemplates);
        $sequence = [];

        foreach ($sections as $section) {
            $level = strtolower(trim((string) ($section['key'] ?? '')));
            if ($level === '') {
                continue;
            }

            foreach (ClassTemplateSchema::activeClassNames($section) as $className) {
                $sequence[] = [
                    'level' => $level,
                    'name' => strtolower(trim((string) $className)),
                ];
            }
        }

        if (count($sequence) < 2) {
            return null;
        }

        $sourceLevel = strtolower(trim((string) $sourceClass->level));
        $sourceName = strtolower(trim((string) $sourceClass->name));
        $sourceIndex = collect($sequence)
            ->search(fn ($item) => $item['level'] === $sourceLevel && $item['name'] === $sourceName);

        if ($sourceIndex === false || !isset($sequence[(int) $sourceIndex + 1])) {
            return null;
        }

        $nextSpec = $sequence[(int) $sourceIndex + 1];
        $exact = $targetClasses->first(function (SchoolClass $class) use ($nextSpec) {
            return strtolower(trim((string) $class->level)) === $nextSpec['level']
                && strtolower(trim((string) $class->name)) === $nextSpec['name'];
        });

        if ($exact) {
            return $exact;
        }

        return $targetClasses
            ->filter(fn (SchoolClass $class) => strtolower(trim((string) $class->level)) === $nextSpec['level'])
            ->sortBy('id')
            ->first();
    }

    private function classProgressionRank(string $className, string $classLevel = ''): ?int
    {
        $name = strtolower(trim($className));
        $level = strtolower(trim($classLevel));

        if (preg_match('/(?:creche)\D*(\d+)/i', $name, $m)) {
            return (int) $m[1];
        }
        if (preg_match('/(?:pre\s*[-_]?\s*nursery|prenursery)\D*(\d+)/i', $name, $m)) {
            return 5 + (int) $m[1];
        }
        if (preg_match('/(?:nursery|kg)\D*(\d+)/i', $name, $m)) {
            return 10 + (int) $m[1];
        }
        if (preg_match('/(?:primary|pry|basic)\D*(\d+)/i', $name, $m)) {
            return 20 + (int) $m[1];
        }
        if (preg_match('/(?:^|\b)(?:js|jss|junior\s*secondary)\D*(\d+)/i', $name, $m)) {
            return 30 + (int) $m[1];
        }
        if (preg_match('/(?:^|\b)(?:ss|sss|senior\s*secondary)\D*(\d+)/i', $name, $m)) {
            return 40 + (int) $m[1];
        }
        if (preg_match('/grade\D*(\d+)/i', $name, $m)) {
            return 20 + (int) $m[1];
        }

        return null;
    }

    private function onlyTemplateActive($query, string $table)
    {
        if (Schema::hasColumn($table, 'is_template_active')) {
            $query->where(function ($activeQuery) use ($table) {
                $activeQuery
                    ->where($table . '.is_template_active', true)
                    // Rows created before the template-active flag was introduced are active legacy rows.
                    ->orWhereNull($table . '.is_template_active');
            });
        }

        return $query;
    }

    private function templateActiveValues(string $table, bool $active): array
    {
        return Schema::hasColumn($table, 'is_template_active')
            ? ['is_template_active' => $active]
            : [];
    }

    private function nextClassProgressionRank(?int $currentRank): ?int
    {
        if ($currentRank === null) {
            return null;
        }

        return match (true) {
            $currentRank >= 1 && $currentRank < 3 => $currentRank + 1,
            $currentRank === 3 => 6,
            $currentRank >= 6 && $currentRank < 8 => $currentRank + 1,
            $currentRank === 8 => 11,
            $currentRank >= 11 && $currentRank < 13 => $currentRank + 1,
            $currentRank === 13 => 21,
            $currentRank >= 21 && $currentRank < 26 => $currentRank + 1,
            $currentRank === 26 => 31,
            $currentRank >= 31 && $currentRank < 33 => $currentRank + 1,
            $currentRank === 33 => 41,
            $currentRank >= 41 && $currentRank < 43 => $currentRank + 1,
            default => null,
        };
    }
}


