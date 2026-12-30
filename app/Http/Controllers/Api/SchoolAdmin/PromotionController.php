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
use App\Models\User;
use App\Support\ClassTemplateSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PromotionController extends Controller
{
    // GET /api/school-admin/promotion/classes
    public function classes(Request $request)
    {
        $schoolId = (int) $request->user()->school_id;
        [$session, $term] = $this->resolveCurrentSessionAndTerm($schoolId);

        if (!$session || !$term) {
            return response()->json([
                'message' => 'No current academic session/term configured.',
            ], 422);
        }

        $classesQuery = SchoolClass::where('school_id', $schoolId)
            ->where('academic_session_id', $session->id)
            ->orderBy('level')
            ->orderBy('id');

        $classes = $this->onlyTemplateActive($classesQuery, 'classes')
            ->get(['id', 'name', 'level']);

        $levels = $classes
            ->groupBy('level')
            ->map(function ($items, $level) {
                return [
                    'level' => $level,
                    'classes' => $items->values(),
                ];
            })
            ->values();

        return response()->json([
            'data' => [
                'current_session' => [
                    'id' => (int) $session->id,
                    'session_name' => $session->session_name,
                    'academic_year' => $session->academic_year,
                ],
                'current_term' => [
                    'id' => (int) $term->id,
                    'name' => $term->name,
                ],
                'levels' => $levels,
            ],
        ]);
    }

    // GET /api/school-admin/promotion/graduated-students
    // Lists only students who are still marked as graduated so an accidental
    // graduation can be repaired without changing valid historical records.
    public function graduatedStudents(Request $request)
    {
        if (!Schema::hasColumn('students', 'status')) {
            return response()->json([
                'message' => 'Graduation recovery is not available until the latest database migrations have been run.',
            ], 503);
        }

        $schoolId = (int) $request->user()->school_id;
        [$session, $term] = $this->resolveCurrentSessionAndTerm($schoolId);
        if (!$session || !$term) {
            return response()->json([
                'message' => 'Set a current academic session and term before restoring a student from graduation.',
            ], 422);
        }

        $rows = Student::query()
            ->join('users', 'users.id', '=', 'students.user_id')
            ->leftJoin('academic_sessions as graduation_sessions', 'graduation_sessions.id', '=', 'students.graduation_session_id')
            ->where('students.school_id', $schoolId)
            ->where('students.status', 'graduated')
            ->orderBy('users.name')
            ->get([
                'students.id as student_id',
                'students.user_id',
                'students.education_level',
                'students.graduated_at',
                'students.graduation_session_id',
                'users.name',
                'users.email',
                'graduation_sessions.session_name as graduation_session_name',
                'graduation_sessions.academic_year as graduation_academic_year',
            ]);

        $studentIds = $rows->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $graduationClassesByStudentId = [];
        if (!empty($studentIds)) {
            $graduationClassesByStudentId = DB::table('class_students as cs')
                ->join('students as s', 's.id', '=', 'cs.student_id')
                ->join('classes as c', 'c.id', '=', 'cs.class_id')
                ->where('cs.school_id', $schoolId)
                ->whereIn('cs.student_id', $studentIds)
                ->whereColumn('cs.academic_session_id', 's.graduation_session_id')
                ->orderByDesc('cs.id')
                ->get([
                    'cs.student_id',
                    'c.id as class_id',
                    'c.name as class_name',
                    'c.level as class_level',
                ])
                ->unique('student_id')
                ->keyBy('student_id')
                ->all();
        }

        return response()->json([
            'data' => [
                'students' => $rows->values()->map(function ($row, int $index) use ($graduationClassesByStudentId) {
                    $lastClass = $graduationClassesByStudentId[(int) $row->student_id] ?? null;

                    return [
                        'sn' => $index + 1,
                        'student_id' => (int) $row->student_id,
                        'user_id' => (int) $row->user_id,
                        'name' => (string) $row->name,
                        'email' => (string) ($row->email ?? ''),
                        'education_level' => (string) ($row->education_level ?? ''),
                        'graduated_at' => $row->graduated_at,
                        'graduation_session' => $row->graduation_session_name ?: $row->graduation_academic_year,
                        'last_class' => $lastClass ? [
                            'id' => (int) $lastClass->class_id,
                            'name' => (string) $lastClass->class_name,
                            'level' => (string) $lastClass->class_level,
                        ] : null,
                    ];
                })->all(),
            ],
        ]);
    }

    // GET /api/school-admin/promotion/unassigned-students
    // Finds students that are visible in Users but cannot appear in Promotion
    // because their current-session class membership is missing.
    public function unassignedStudents(Request $request)
    {
        $schoolId = (int) $request->user()->school_id;
        [$session, $term] = $this->resolveCurrentSessionAndTerm($schoolId);
        if (!$session || !$term) {
            return response()->json([
                'message' => 'Set a current academic session and term before restoring missing class records.',
            ], 422);
        }

        $rowsQuery = Student::query()
            ->join('users', 'users.id', '=', 'students.user_id')
            ->where('students.school_id', $schoolId)
            ->where('users.school_id', $schoolId)
            ->where('users.role', 'student')
            ->whereNotExists(function ($membershipQuery) use ($schoolId, $session) {
                $membershipQuery->select(DB::raw(1))
                    ->from('class_students as current_memberships')
                    ->whereColumn('current_memberships.student_id', 'students.id')
                    ->where('current_memberships.school_id', $schoolId)
                    ->where('current_memberships.academic_session_id', (int) $session->id);
            })
            ->orderBy('users.name');

        if (Schema::hasColumn('students', 'status')) {
            $rowsQuery->where(function ($statusQuery) {
                $statusQuery->whereNull('students.status')
                    ->orWhere('students.status', '!=', 'graduated');
            });
        }

        $rows = $rowsQuery->get([
            'students.id as student_id',
            'students.user_id',
            'students.education_level',
            'users.name',
            'users.email',
            'users.is_active',
        ]);

        $studentIds = $rows->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $lastClassesByStudentId = [];
        $currentEnrollmentsByStudentId = [];
        if (!empty($studentIds)) {
            $lastClassesByStudentId = DB::table('class_students as cs')
                ->join('classes as c', 'c.id', '=', 'cs.class_id')
                ->join('academic_sessions as sessions', 'sessions.id', '=', 'cs.academic_session_id')
                ->where('cs.school_id', $schoolId)
                ->whereIn('cs.student_id', $studentIds)
                ->orderByDesc('cs.id')
                ->get([
                    'cs.student_id',
                    'c.name as class_name',
                    'c.level as class_level',
                    'sessions.session_name',
                    'sessions.academic_year',
                ])
                ->unique('student_id')
                ->keyBy('student_id')
                ->all();

            $currentEnrollmentsByStudentId = DB::table('enrollments as e')
                ->join('terms as t', 't.id', '=', 'e.term_id')
                ->join('classes as c', 'c.id', '=', 'e.class_id')
                ->where('t.school_id', $schoolId)
                ->where('t.academic_session_id', (int) $session->id)
                ->whereIn('e.student_id', $studentIds)
                ->when(Schema::hasColumn('enrollments', 'school_id'), fn ($query) => $query->where('e.school_id', $schoolId))
                ->orderByDesc('e.id')
                ->get([
                    'e.student_id',
                    'c.name as class_name',
                    'c.level as class_level',
                ])
                ->unique('student_id')
                ->keyBy('student_id')
                ->all();
        }

        return response()->json([
            'data' => [
                'students' => $rows->values()->map(function ($row, int $index) use ($lastClassesByStudentId, $currentEnrollmentsByStudentId) {
                    $lastClass = $lastClassesByStudentId[(int) $row->student_id] ?? null;
                    $currentEnrollment = $currentEnrollmentsByStudentId[(int) $row->student_id] ?? null;

                    return [
                        'sn' => $index + 1,
                        'student_id' => (int) $row->student_id,
                        'user_id' => (int) $row->user_id,
                        'name' => (string) $row->name,
                        'email' => (string) ($row->email ?? ''),
                        'education_level' => (string) ($row->education_level ?? ''),
                        'account_status' => $row->is_active ? 'Active' : 'Inactive',
                        'last_class' => $lastClass ? [
                            'name' => (string) $lastClass->class_name,
                            'level' => (string) $lastClass->class_level,
                            'session' => $lastClass->session_name ?: $lastClass->academic_year,
                        ] : null,
                        'current_enrollment' => $currentEnrollment ? [
                            'name' => (string) $currentEnrollment->class_name,
                            'level' => (string) $currentEnrollment->class_level,
                        ] : null,
                    ];
                })->all(),
            ],
        ]);
    }

    // POST /api/school-admin/promotion/unassigned-students/restore
    // Restores the current-session membership only. It deliberately leaves
    // account access and all historic records unchanged.
    public function restoreUnassignedStudents(Request $request)
    {
        $schoolId = (int) $request->user()->school_id;
        [$session, $currentTerm] = $this->resolveCurrentSessionAndTerm($schoolId);
        if (!$session || !$currentTerm) {
            return response()->json([
                'message' => 'Set a current academic session and term before restoring missing class records.',
            ], 422);
        }

        $payload = $request->validate([
            'target_class_id' => ['required', 'integer'],
            'student_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'student_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        $targetClass = SchoolClass::query()
            ->where('id', (int) $payload['target_class_id'])
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $session->id)
            ->first();

        if (!$targetClass || !$this->classIsTemplateActive($targetClass)) {
            return response()->json([
                'message' => 'Choose an active class in the current academic session for the students being restored.',
            ], 422);
        }

        $studentIds = collect($payload['student_ids'])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $studentsQuery = Student::query()
            ->where('school_id', $schoolId)
            ->whereIn('id', $studentIds)
            ->whereNotExists(function ($membershipQuery) use ($schoolId, $session) {
                $membershipQuery->select(DB::raw(1))
                    ->from('class_students as current_memberships')
                    ->whereColumn('current_memberships.student_id', 'students.id')
                    ->where('current_memberships.school_id', $schoolId)
                    ->where('current_memberships.academic_session_id', (int) $session->id);
            });

        if (Schema::hasColumn('students', 'status')) {
            $studentsQuery->where(function ($statusQuery) {
                $statusQuery->whereNull('status')
                    ->orWhere('status', '!=', 'graduated');
            });
        }

        $students = $studentsQuery->get(['id']);
        if ($students->count() !== count($studentIds)) {
            return response()->json([
                'message' => 'One or more selected students now have a current class record or are graduated. Refresh the list and try again.',
            ], 422);
        }

        // Never move already graded current-session records to a different class.
        $studentIdsWithConflictingResults = DB::table('results')
            ->join('term_subjects', 'term_subjects.id', '=', 'results.term_subject_id')
            ->join('terms', 'terms.id', '=', 'term_subjects.term_id')
            ->where('results.school_id', $schoolId)
            ->where('terms.academic_session_id', (int) $session->id)
            ->where('term_subjects.class_id', '!=', (int) $targetClass->id)
            ->whereIn('results.student_id', $studentIds)
            ->distinct()
            ->pluck('results.student_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (!empty($studentIdsWithConflictingResults)) {
            return response()->json([
                'message' => 'Recovery was not applied because one or more selected students already have current-session results in another class. Choose that class or contact support before moving graded records.',
            ], 422);
        }

        $termIds = Term::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $session->id)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $lastMembershipsByStudentId = DB::table('class_students')
            ->where('school_id', $schoolId)
            ->whereIn('student_id', $studentIds)
            ->orderByDesc('id')
            ->get(['student_id', 'roll_number', 'enrolled_at'])
            ->unique('student_id')
            ->keyBy('student_id');

        DB::transaction(function () use ($schoolId, $session, $targetClass, $students, $termIds, $lastMembershipsByStudentId) {
            foreach ($students as $student) {
                $studentId = (int) $student->id;
                $lastMembership = $lastMembershipsByStudentId->get($studentId);
                $sourceDepartmentId = $this->resolveMostRecentDepartmentId($schoolId, $studentId);
                $targetDepartmentId = $this->resolveTargetDepartmentId($schoolId, $targetClass, $sourceDepartmentId);

                DB::table('class_students')->updateOrInsert([
                    'school_id' => $schoolId,
                    'academic_session_id' => (int) $session->id,
                    'class_id' => (int) $targetClass->id,
                    'student_id' => $studentId,
                ], [
                    'roll_number' => $lastMembership?->roll_number,
                    'enrolled_at' => $lastMembership?->enrolled_at ?? now()->toDateString(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                foreach ($termIds as $termId) {
                    $otherEnrollments = DB::table('enrollments')
                        ->where('student_id', $studentId)
                        ->where('term_id', $termId);
                    if (Schema::hasColumn('enrollments', 'school_id')) {
                        $otherEnrollments->where('school_id', $schoolId);
                    }
                    $otherEnrollments
                        ->where('class_id', '!=', (int) $targetClass->id)
                        ->delete();

                    $targetEnrollments = DB::table('enrollments')
                        ->where('student_id', $studentId)
                        ->where('term_id', $termId)
                        ->where('class_id', (int) $targetClass->id)
                        ->orderByDesc('id');
                    if (Schema::hasColumn('enrollments', 'school_id')) {
                        $targetEnrollments->where('school_id', $schoolId);
                    }

                    $targetEnrollmentRows = $targetEnrollments->get(['id']);
                    if ($targetEnrollmentRows->isNotEmpty()) {
                        DB::table('enrollments')
                            ->where('id', (int) $targetEnrollmentRows->first()->id)
                            ->update([
                                'department_id' => $targetDepartmentId,
                                'updated_at' => now(),
                            ]);

                        $duplicateIds = $targetEnrollmentRows->skip(1)
                            ->pluck('id')
                            ->map(fn ($id) => (int) $id)
                            ->all();
                        if (!empty($duplicateIds)) {
                            DB::table('enrollments')->whereIn('id', $duplicateIds)->delete();
                        }
                        continue;
                    }

                    $enrollmentData = [
                        'student_id' => $studentId,
                        'class_id' => (int) $targetClass->id,
                        'term_id' => $termId,
                        'department_id' => $targetDepartmentId,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                    if (Schema::hasColumn('enrollments', 'school_id')) {
                        $enrollmentData['school_id'] = $schoolId;
                    }
                    DB::table('enrollments')->insert($enrollmentData);
                }

                Student::query()
                    ->where('id', $studentId)
                    ->where('school_id', $schoolId)
                    ->update([
                        'education_level' => $targetClass->level,
                        'updated_at' => now(),
                    ]);
            }
        });

        return response()->json([
            'message' => count($studentIds) . ' student(s) restored to ' . $targetClass->name . '. Their account status and historic records were left unchanged.',
            'data' => [
                'restored_count' => count($studentIds),
                'class' => [
                    'id' => (int) $targetClass->id,
                    'name' => (string) $targetClass->name,
                    'level' => (string) $targetClass->level,
                ],
            ],
        ]);
    }

    // GET /api/school-admin/promotion/class-correction-students
    // Mirrors the current placement shown in Users: current-term enrollment
    // first, then the current-session class membership as a fallback.
    public function classCorrectionStudents(Request $request)
    {
        $schoolId = (int) $request->user()->school_id;
        [$session, $term] = $this->resolveCurrentSessionAndTerm($schoolId);
        if (!$session || !$term) {
            return response()->json([
                'message' => 'Set a current academic session and term before correcting student class placements.',
            ], 422);
        }

        $payload = $request->validate([
            'source_class_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        $sourceClassId = !empty($payload['source_class_id']) ? (int) $payload['source_class_id'] : null;
        if ($sourceClassId) {
            $sourceClassExists = SchoolClass::query()
                ->where('id', $sourceClassId)
                ->where('school_id', $schoolId)
                ->where('academic_session_id', (int) $session->id)
                ->exists();

            if (!$sourceClassExists) {
                return response()->json([
                    'message' => 'Choose a class from the current academic session.',
                ], 422);
            }
        }

        $rows = $this->currentSessionStudentPlacementQuery($schoolId, (int) $session->id, (int) $term->id)
            ->where('users.is_active', true)
            ->whereRaw('COALESCE(current_enrollments.class_id, current_memberships.class_id) IS NOT NULL')
            ->when(Schema::hasColumn('students', 'status'), function ($query) {
                $query->where(function ($statusQuery) {
                    $statusQuery->whereNull('students.status')
                        ->orWhere('students.status', '!=', 'graduated');
                });
            })
            ->when($sourceClassId, function ($query) use ($sourceClassId) {
                $query->whereRaw('COALESCE(current_enrollments.class_id, current_memberships.class_id) = ?', [$sourceClassId]);
            })
            ->when(trim((string) ($payload['q'] ?? '')) !== '', function ($query) use ($payload) {
                $needle = '%' . trim((string) $payload['q']) . '%';
                $query->where(function ($searchQuery) use ($needle) {
                    $searchQuery->where('users.name', 'like', $needle)
                        ->orWhere('users.email', 'like', $needle)
                        ->orWhere('users.username', 'like', $needle);
                });
            })
            ->orderBy('users.name')
            ->get([
                'students.id as student_id',
                'students.education_level',
                'users.name',
                'users.email',
                'current_enrollments.class_id as enrollment_class_id',
                'current_enrollments.department_id as enrollment_department_id',
                'current_memberships.class_id as membership_class_id',
                'enrollment_classes.name as enrollment_class_name',
                'enrollment_classes.level as enrollment_class_level',
                'membership_classes.name as membership_class_name',
                'membership_classes.level as membership_class_level',
            ]);

        return response()->json([
            'data' => [
                'students' => $rows->values()->map(function ($row, int $index) {
                    $usesEnrollment = !empty($row->enrollment_class_id);
                    $currentClassId = $usesEnrollment
                        ? (int) $row->enrollment_class_id
                        : (int) $row->membership_class_id;

                    return [
                        'sn' => $index + 1,
                        'student_id' => (int) $row->student_id,
                        'name' => (string) $row->name,
                        'email' => (string) ($row->email ?? ''),
                        'education_level' => (string) ($row->education_level ?? ''),
                        'current_class' => [
                            'id' => $currentClassId,
                            'name' => (string) ($usesEnrollment ? $row->enrollment_class_name : $row->membership_class_name),
                            'level' => (string) ($usesEnrollment ? $row->enrollment_class_level : $row->membership_class_level),
                            'source' => $usesEnrollment ? 'Current-term enrollment' : 'Current-session class record',
                        ],
                        'class_record' => $row->membership_class_id ? [
                            'id' => (int) $row->membership_class_id,
                            'name' => (string) $row->membership_class_name,
                            'level' => (string) $row->membership_class_level,
                        ] : null,
                    ];
                })->all(),
            ],
        ]);
    }

    // POST /api/school-admin/promotion/class-correction-students/correct
    // Corrects only selected active students in the current session. Results in
    // another class block the operation rather than being silently moved.
    public function correctStudentClasses(Request $request)
    {
        $schoolId = (int) $request->user()->school_id;
        [$session, $currentTerm] = $this->resolveCurrentSessionAndTerm($schoolId);
        if (!$session || !$currentTerm) {
            return response()->json([
                'message' => 'Set a current academic session and term before correcting student class placements.',
            ], 422);
        }

        $payload = $request->validate([
            'target_class_id' => ['required', 'integer'],
            'student_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'student_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        $targetClass = SchoolClass::query()
            ->where('id', (int) $payload['target_class_id'])
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $session->id)
            ->first();

        if (!$targetClass || !$this->classIsTemplateActive($targetClass)) {
            return response()->json([
                'message' => 'Choose an active class in the current academic session.',
            ], 422);
        }

        $studentIds = collect($payload['student_ids'])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $studentsQuery = Student::query()
            ->join('users', 'users.id', '=', 'students.user_id')
            ->where('students.school_id', $schoolId)
            ->where('users.school_id', $schoolId)
            ->where('users.role', 'student')
            ->where('users.is_active', true)
            ->whereIn('students.id', $studentIds);

        if (Schema::hasColumn('students', 'status')) {
            $studentsQuery->where(function ($statusQuery) {
                $statusQuery->whereNull('students.status')
                    ->orWhere('students.status', '!=', 'graduated');
            });
        }

        $students = $studentsQuery->get(['students.id']);
        if ($students->count() !== count($studentIds)) {
            return response()->json([
                'message' => 'One or more selected students are no longer active, belong to another school, or are graduated. Refresh the list and try again.',
            ], 422);
        }

        $currentPlacementsByStudentId = $this->currentSessionStudentPlacementQuery($schoolId, (int) $session->id, (int) $currentTerm->id)
            ->whereIn('students.id', $studentIds)
            ->whereRaw('COALESCE(current_enrollments.class_id, current_memberships.class_id) IS NOT NULL')
            ->get([
                'students.id as student_id',
                'current_enrollments.class_id as enrollment_class_id',
                'current_enrollments.department_id as enrollment_department_id',
                'current_memberships.class_id as membership_class_id',
            ])
            ->keyBy('student_id');

        if ($currentPlacementsByStudentId->count() !== count($studentIds)) {
            return response()->json([
                'message' => 'One or more selected students do not have a current class placement. Use Missing Current-Class Recovery for those students.',
            ], 422);
        }

        $studentIdsWithConflictingResults = DB::table('results')
            ->join('term_subjects', 'term_subjects.id', '=', 'results.term_subject_id')
            ->join('terms', 'terms.id', '=', 'term_subjects.term_id')
            ->where('results.school_id', $schoolId)
            ->where('terms.academic_session_id', (int) $session->id)
            ->where('term_subjects.class_id', '!=', (int) $targetClass->id)
            ->whereIn('results.student_id', $studentIds)
            ->distinct()
            ->pluck('results.student_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (!empty($studentIdsWithConflictingResults)) {
            return response()->json([
                'message' => 'The class correction was not applied because one or more selected students already have current-session results in another class. Their marks were left unchanged.',
            ], 422);
        }

        $termIds = Term::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $session->id)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $currentMembershipsByStudentId = DB::table('class_students')
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $session->id)
            ->whereIn('student_id', $studentIds)
            ->orderByDesc('id')
            ->get(['id', 'student_id', 'class_id', 'roll_number', 'enrolled_at'])
            ->groupBy('student_id');

        DB::transaction(function () use ($schoolId, $session, $currentTerm, $targetClass, $studentIds, $termIds, $currentMembershipsByStudentId, $currentPlacementsByStudentId) {
            foreach ($studentIds as $studentId) {
                $currentMemberships = $currentMembershipsByStudentId->get($studentId, collect());
                $membership = $currentMemberships
                    ->first(fn ($row) => (int) $row->class_id === (int) $targetClass->id)
                    ?: $currentMemberships->first();
                $placement = $currentPlacementsByStudentId->get($studentId);
                $sourceClassId = $placement->enrollment_class_id
                    ? (int) $placement->enrollment_class_id
                    : (int) $placement->membership_class_id;
                $sourceDepartmentId = $placement->enrollment_department_id
                    ? (int) $placement->enrollment_department_id
                    : $this->resolveSourceDepartmentId($schoolId, (int) $session->id, (int) $currentTerm->id, $sourceClassId, $studentId);
                $targetDepartmentId = $this->resolveTargetDepartmentId($schoolId, $targetClass, $sourceDepartmentId ?: $this->resolveMostRecentDepartmentId($schoolId, $studentId));

                DB::table('class_students')
                    ->where('school_id', $schoolId)
                    ->where('academic_session_id', (int) $session->id)
                    ->where('student_id', $studentId)
                    ->where('class_id', '!=', (int) $targetClass->id)
                    ->delete();

                DB::table('class_students')->updateOrInsert([
                    'school_id' => $schoolId,
                    'academic_session_id' => (int) $session->id,
                    'class_id' => (int) $targetClass->id,
                    'student_id' => $studentId,
                ], [
                    'roll_number' => $membership?->roll_number,
                    'enrolled_at' => $membership?->enrolled_at ?? now()->toDateString(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                foreach ($termIds as $termId) {
                    $otherEnrollments = DB::table('enrollments')
                        ->where('student_id', $studentId)
                        ->where('term_id', $termId);
                    if (Schema::hasColumn('enrollments', 'school_id')) {
                        $otherEnrollments->where('school_id', $schoolId);
                    }
                    $otherEnrollments
                        ->where('class_id', '!=', (int) $targetClass->id)
                        ->delete();

                    $targetEnrollments = DB::table('enrollments')
                        ->where('student_id', $studentId)
                        ->where('term_id', $termId)
                        ->where('class_id', (int) $targetClass->id)
                        ->orderByDesc('id');
                    if (Schema::hasColumn('enrollments', 'school_id')) {
                        $targetEnrollments->where('school_id', $schoolId);
                    }

                    $targetEnrollmentRows = $targetEnrollments->get(['id']);
                    if ($targetEnrollmentRows->isNotEmpty()) {
                        DB::table('enrollments')
                            ->where('id', (int) $targetEnrollmentRows->first()->id)
                            ->update([
                                'department_id' => $targetDepartmentId,
                                'updated_at' => now(),
                            ]);

                        $duplicateIds = $targetEnrollmentRows->skip(1)
                            ->pluck('id')
                            ->map(fn ($id) => (int) $id)
                            ->all();
                        if (!empty($duplicateIds)) {
                            DB::table('enrollments')->whereIn('id', $duplicateIds)->delete();
                        }
                        continue;
                    }

                    $enrollmentData = [
                        'student_id' => $studentId,
                        'class_id' => (int) $targetClass->id,
                        'term_id' => $termId,
                        'department_id' => $targetDepartmentId,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                    if (Schema::hasColumn('enrollments', 'school_id')) {
                        $enrollmentData['school_id'] = $schoolId;
                    }
                    DB::table('enrollments')->insert($enrollmentData);
                }

                Student::query()
                    ->where('id', $studentId)
                    ->where('school_id', $schoolId)
                    ->update([
                        'education_level' => $targetClass->level,
                        'updated_at' => now(),
                    ]);
            }
        });

        return response()->json([
            'message' => count($studentIds) . ' student(s) moved to ' . $targetClass->name . '. Their account status and past records were left unchanged.',
            'data' => [
                'corrected_count' => count($studentIds),
                'class' => [
                    'id' => (int) $targetClass->id,
                    'name' => (string) $targetClass->name,
                    'level' => (string) $targetClass->level,
                ],
            ],
        ]);
    }

    // POST /api/school-admin/promotion/graduated-students/restore
    // Reinstates selected students in the current session while preserving
    // records from the session in which they were originally marked graduated.
    public function restoreGraduatedStudents(Request $request)
    {
        if (!Schema::hasColumn('students', 'status')) {
            return response()->json([
                'message' => 'Graduation recovery is not available until the latest database migrations have been run.',
            ], 503);
        }

        $schoolId = (int) $request->user()->school_id;
        [$session, $currentTerm] = $this->resolveCurrentSessionAndTerm($schoolId);
        if (!$session || !$currentTerm) {
            return response()->json([
                'message' => 'Set a current academic session and term before restoring a student from graduation.',
            ], 422);
        }

        $payload = $request->validate([
            'target_class_id' => ['required', 'integer'],
            'student_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'student_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        $targetClass = SchoolClass::query()
            ->where('id', (int) $payload['target_class_id'])
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $session->id)
            ->first();

        if (!$targetClass || !$this->classIsTemplateActive($targetClass)) {
            return response()->json([
                'message' => 'Choose an active class in the current academic session for the students being restored.',
            ], 422);
        }

        $studentIds = collect($payload['student_ids'])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $students = Student::query()
            ->where('school_id', $schoolId)
            ->where('status', 'graduated')
            ->whereIn('id', $studentIds)
            ->get(['id', 'user_id', 'graduation_session_id']);

        if ($students->count() !== count($studentIds)) {
            return response()->json([
                'message' => 'One or more selected students are no longer marked as graduated. Refresh the list and try again.',
            ], 422);
        }

        // A current-session result tied to another class cannot be moved safely.
        $studentIdsWithConflictingResults = DB::table('results')
            ->join('term_subjects', 'term_subjects.id', '=', 'results.term_subject_id')
            ->join('terms', 'terms.id', '=', 'term_subjects.term_id')
            ->where('results.school_id', $schoolId)
            ->where('terms.academic_session_id', (int) $session->id)
            ->where('term_subjects.class_id', '!=', (int) $targetClass->id)
            ->whereIn('results.student_id', $studentIds)
            ->distinct()
            ->pluck('results.student_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (!empty($studentIdsWithConflictingResults)) {
            return response()->json([
                'message' => 'Recovery was not applied because one or more selected students already have current-session results in another class. Contact support before moving those graded records.',
            ], 422);
        }

        $termIds = Term::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $session->id)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $currentMembershipsByStudentId = DB::table('class_students')
            ->where('school_id', $schoolId)
            ->where('academic_session_id', (int) $session->id)
            ->whereIn('student_id', $studentIds)
            ->orderByDesc('id')
            ->get(['id', 'student_id', 'class_id', 'roll_number', 'enrolled_at'])
            ->groupBy('student_id');

        $graduationMembershipsByStudentId = DB::table('class_students as cs')
            ->join('students as s', 's.id', '=', 'cs.student_id')
            ->where('cs.school_id', $schoolId)
            ->whereIn('cs.student_id', $studentIds)
            ->whereColumn('cs.academic_session_id', 's.graduation_session_id')
            ->orderByDesc('cs.id')
            ->get(['cs.student_id', 'cs.roll_number', 'cs.enrolled_at'])
            ->unique('student_id')
            ->keyBy('student_id');

        DB::transaction(function () use (
            $schoolId,
            $session,
            $targetClass,
            $students,
            $termIds,
            $currentMembershipsByStudentId,
            $graduationMembershipsByStudentId
        ) {
            foreach ($students as $student) {
                $studentId = (int) $student->id;
                $currentMemberships = $currentMembershipsByStudentId->get($studentId, collect());
                $targetMembership = $currentMemberships
                    ->first(fn ($membership) => (int) $membership->class_id === (int) $targetClass->id);
                $membership = $targetMembership
                    ?: $currentMemberships->first()
                    ?: $graduationMembershipsByStudentId->get($studentId);

                $sourceDepartmentId = $this->resolveMostRecentDepartmentId($schoolId, $studentId);
                $targetDepartmentId = $this->resolveTargetDepartmentId($schoolId, $targetClass, $sourceDepartmentId);

                DB::table('class_students')
                    ->where('school_id', $schoolId)
                    ->where('academic_session_id', (int) $session->id)
                    ->where('student_id', $studentId)
                    ->where('class_id', '!=', (int) $targetClass->id)
                    ->delete();

                DB::table('class_students')->updateOrInsert([
                    'school_id' => $schoolId,
                    'academic_session_id' => (int) $session->id,
                    'class_id' => (int) $targetClass->id,
                    'student_id' => $studentId,
                ], [
                    'roll_number' => $membership?->roll_number,
                    'enrolled_at' => $membership?->enrolled_at ?? now()->toDateString(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                foreach ($termIds as $termId) {
                    $termEnrollments = DB::table('enrollments')
                        ->where('student_id', $studentId)
                        ->where('term_id', $termId);
                    if (Schema::hasColumn('enrollments', 'school_id')) {
                        $termEnrollments->where('school_id', $schoolId);
                    }

                    $termEnrollments
                        ->where('class_id', '!=', (int) $targetClass->id)
                        ->delete();

                    $targetEnrollments = DB::table('enrollments')
                        ->where('student_id', $studentId)
                        ->where('term_id', $termId)
                        ->where('class_id', (int) $targetClass->id)
                        ->orderByDesc('id');
                    if (Schema::hasColumn('enrollments', 'school_id')) {
                        $targetEnrollments->where('school_id', $schoolId);
                    }

                    $targetEnrollmentRows = $targetEnrollments->get(['id']);
                    if ($targetEnrollmentRows->isNotEmpty()) {
                        DB::table('enrollments')
                            ->where('id', (int) $targetEnrollmentRows->first()->id)
                            ->update([
                                'department_id' => $targetDepartmentId,
                                'updated_at' => now(),
                            ]);

                        $duplicateIds = $targetEnrollmentRows->skip(1)
                            ->pluck('id')
                            ->map(fn ($id) => (int) $id)
                            ->all();
                        if (!empty($duplicateIds)) {
                            DB::table('enrollments')->whereIn('id', $duplicateIds)->delete();
                        }
                        continue;
                    }

                    $enrollmentData = [
                        'student_id' => $studentId,
                        'class_id' => (int) $targetClass->id,
                        'term_id' => $termId,
                        'department_id' => $targetDepartmentId,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                    if (Schema::hasColumn('enrollments', 'school_id')) {
                        $enrollmentData['school_id'] = $schoolId;
                    }
                    DB::table('enrollments')->insert($enrollmentData);
                }

                $studentUpdate = [
                    'status' => 'active',
                    'education_level' => $targetClass->level,
                    'updated_at' => now(),
                ];
                if (Schema::hasColumn('students', 'graduated_at')) {
                    $studentUpdate['graduated_at'] = null;
                }
                if (Schema::hasColumn('students', 'graduation_session_id')) {
                    $studentUpdate['graduation_session_id'] = null;
                }
                if (Schema::hasColumn('students', 'exit_reason')) {
                    $studentUpdate['exit_reason'] = null;
                }
                foreach (['reactivation_requested_at', 'reactivation_requested_by_user_id', 'reactivation_approved_at', 'reactivation_approved_by_user_id'] as $column) {
                    if (Schema::hasColumn('students', $column)) {
                        $studentUpdate[$column] = null;
                    }
                }

                Student::query()
                    ->where('id', $studentId)
                    ->where('school_id', $schoolId)
                    ->update($studentUpdate);

                User::query()
                    ->where('id', (int) $student->user_id)
                    ->where('school_id', $schoolId)
                    ->where('role', 'student')
                    ->update([
                        'is_active' => true,
                        'updated_at' => now(),
                    ]);
            }
        });

        return response()->json([
            'message' => count($studentIds) . ' student(s) restored from Graduated to ' . $targetClass->name . '. Their previous session results were kept unchanged.',
            'data' => [
                'restored_count' => count($studentIds),
                'class' => [
                    'id' => (int) $targetClass->id,
                    'name' => (string) $targetClass->name,
                    'level' => (string) $targetClass->level,
                ],
            ],
        ]);
    }

    // GET /api/school-admin/promotion/classes/{class}/students
    public function classStudents(Request $request, SchoolClass $class)
    {
        $schoolId = (int) $request->user()->school_id;
        abort_unless((int) $class->school_id === $schoolId, 403);

        [$session, $term] = $this->resolveCurrentSessionAndTerm($schoolId);
        if (!$session || !$term) {
            return response()->json([
                'message' => 'No current academic session/term configured.',
            ], 422);
        }

        if ((int) $class->academic_session_id !== (int) $session->id) {
            return response()->json([
                'message' => 'Promotion is only available for classes in the current academic session.',
            ], 422);
        }

        if (!$this->classIsTemplateActive($class)) {
            return response()->json([
                'message' => 'This class is no longer active for this school. Refresh promotion and choose an active class.',
            ], 422);
        }

        [$targetSession, $nextClass] = $this->resolvePromotionDestination($schoolId, $session, $class);

        $rows = DB::table('class_students as cs')
            ->join('students as s', 's.id', '=', 'cs.student_id')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->where('cs.school_id', $schoolId)
            ->where('cs.academic_session_id', $session->id)
            ->where('cs.class_id', $class->id)
            ->select([
                'cs.student_id',
                'u.name',
                'u.email',
            ])
            ->orderBy('u.name')
            ->get();

        $alreadyInNextClass = [];
        if ($nextClass && $targetSession) {
            $alreadyInNextClass = DB::table('class_students')
                ->where('school_id', $schoolId)
                ->where('academic_session_id', $targetSession->id)
                ->where('class_id', $nextClass->id)
                ->pluck('student_id')
                ->map(fn ($id) => (int) $id)
                ->flip()
                ->all();
        }

        $students = $rows->values()->map(function ($row, $index) use ($nextClass, $targetSession, $alreadyInNextClass) {
            $isAlreadyPromoted = isset($alreadyInNextClass[(int) $row->student_id]);
            return [
                'sn' => $index + 1,
                'student_id' => (int) $row->student_id,
                'name' => $row->name,
                'email' => $row->email,
                'can_promote' => $nextClass !== null && !$isAlreadyPromoted,
                'next_class' => $nextClass ? [
                    'id' => (int) $nextClass->id,
                    'name' => $nextClass->name,
                    'level' => $nextClass->level,
                ] : null,
                'next_session' => $targetSession ? [
                    'id' => (int) $targetSession->id,
                    'session_name' => $targetSession->session_name,
                    'academic_year' => $targetSession->academic_year,
                    'status' => $targetSession->status,
                ] : null,
                'already_promoted' => $isAlreadyPromoted,
            ];
        });

        return response()->json([
            'data' => [
                'class' => [
                    'id' => (int) $class->id,
                    'name' => $class->name,
                    'level' => $class->level,
                ],
                'next_class' => $nextClass ? [
                    'id' => (int) $nextClass->id,
                    'name' => $nextClass->name,
                    'level' => $nextClass->level,
                ] : null,
                'next_session' => $targetSession ? [
                    'id' => (int) $targetSession->id,
                    'session_name' => $targetSession->session_name,
                    'academic_year' => $targetSession->academic_year,
                    'status' => $targetSession->status,
                ] : null,
                'students' => $students,
            ],
        ]);
    }

    // POST /api/school-admin/promotion/classes/{class}/students/{student}/promote
    public function promote(Request $request, SchoolClass $class, Student $student)
    {
        $schoolId = (int) $request->user()->school_id;
        abort_unless((int) $class->school_id === $schoolId, 403);
        abort_unless((int) $student->school_id === $schoolId, 403);

        [$session, $term] = $this->resolveCurrentSessionAndTerm($schoolId);
        if (!$session || !$term) {
            return response()->json([
                'message' => 'No current academic session/term configured.',
            ], 422);
        }

        if ((int) $class->academic_session_id !== (int) $session->id) {
            return response()->json([
                'message' => 'Promotion is only available for classes in the current academic session.',
            ], 422);
        }

        if (!$this->classIsTemplateActive($class)) {
            return response()->json([
                'message' => 'This class is no longer active for this school. Refresh promotion and choose an active class.',
            ], 422);
        }

        [$targetSession, $nextClass] = $this->resolvePromotionDestination($schoolId, $session, $class);

        if (!$targetSession || !$nextClass) {
            return response()->json([
                'message' => 'No next class available in the destination academic session for promotion.',
            ], 422);
        }

        $currentClassEnrollment = DB::table('class_students')
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $session->id)
            ->where('class_id', $class->id)
            ->where('student_id', $student->id)
            ->first();

        if (!$currentClassEnrollment) {
            return response()->json([
                'message' => 'Student is not enrolled in the selected class.',
            ], 404);
        }

        $sourceDepartmentId = $this->resolveSourceDepartmentId(
            $schoolId,
            (int) $session->id,
            (int) $term->id,
            (int) $class->id,
            (int) $student->id
        );
        $targetDepartmentId = $this->resolveTargetDepartmentId($schoolId, $nextClass, $sourceDepartmentId);

        DB::transaction(function () use (
            $schoolId,
            $session,
            $targetSession,
            $class,
            $nextClass,
            $student,
            $currentClassEnrollment,
            $targetDepartmentId
        ) {
            $targetSessionTermIds = Term::query()
                ->where('school_id', $schoolId)
                ->where('academic_session_id', $targetSession->id)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

            $alreadyInNextClass = DB::table('class_students')
                ->where('school_id', $schoolId)
                ->where('academic_session_id', $targetSession->id)
                ->where('class_id', $nextClass->id)
                ->where('student_id', $student->id)
                ->exists();

            if (!$alreadyInNextClass) {
                DB::table('class_students')->insert([
                    'school_id' => $schoolId,
                    'academic_session_id' => $targetSession->id,
                    'class_id' => $nextClass->id,
                    'student_id' => $student->id,
                    'roll_number' => $currentClassEnrollment->roll_number ?? null,
                    'enrolled_at' => $currentClassEnrollment->enrolled_at ?? now()->toDateString(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if ((int) $targetSession->id === (int) $session->id) {
                DB::table('class_students')
                    ->where('school_id', $schoolId)
                    ->where('academic_session_id', $session->id)
                    ->where('class_id', $class->id)
                    ->where('student_id', $student->id)
                    ->delete();
            }

            foreach ($targetSessionTermIds as $termId) {
                $targetEnrollmentQuery = DB::table('enrollments')
                    ->where('student_id', $student->id)
                    ->where('class_id', $nextClass->id)
                    ->where('term_id', $termId);
                if (Schema::hasColumn('enrollments', 'school_id')) {
                    $targetEnrollmentQuery->where('school_id', $schoolId);
                }

                if ($targetEnrollmentQuery->exists()) {
                    if ($targetDepartmentId !== null) {
                        $targetEnrollmentQuery->update([
                            'department_id' => $targetDepartmentId,
                            'updated_at' => now(),
                        ]);
                    }
                    continue;
                }

                if ((int) $targetSession->id === (int) $session->id) {
                    $oldEnrollmentQuery = DB::table('enrollments')
                        ->where('student_id', $student->id)
                        ->where('class_id', $class->id)
                        ->where('term_id', $termId);
                    if (Schema::hasColumn('enrollments', 'school_id')) {
                        $oldEnrollmentQuery->where('school_id', $schoolId);
                    }

                    $updated = $oldEnrollmentQuery->update([
                        'class_id' => $nextClass->id,
                        'department_id' => $targetDepartmentId,
                        'updated_at' => now(),
                    ]);
                    if ($updated > 0) {
                        continue;
                    }
                }

                $insertData = [
                    'student_id' => $student->id,
                    'class_id' => $nextClass->id,
                    'term_id' => $termId,
                    'department_id' => $targetDepartmentId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                if (Schema::hasColumn('enrollments', 'school_id')) {
                    $insertData['school_id'] = $schoolId;
                }
                DB::table('enrollments')->insert($insertData);
            }
            $student->update(['education_level' => $nextClass->level]);
        });

        return response()->json([
            'message' => 'Student promoted successfully.',
            'data' => [
                'student_id' => (int) $student->id,
                'from_class' => [
                    'id' => (int) $class->id,
                    'name' => $class->name,
                    'level' => $class->level,
                ],
                'to_class' => [
                    'id' => (int) $nextClass->id,
                    'name' => $nextClass->name,
                    'level' => $nextClass->level,
                ],
                'to_session' => [
                    'id' => (int) $targetSession->id,
                    'session_name' => $targetSession->session_name,
                    'academic_year' => $targetSession->academic_year,
                    'status' => $targetSession->status,
                ],
            ],
        ]);
    }

    // POST /api/school-admin/promotion/classes/{class}/students/{student}/demote
    public function demote(Request $request, SchoolClass $class, Student $student)
    {
        $schoolId = (int) $request->user()->school_id;
        abort_unless((int) $class->school_id === $schoolId, 403);
        abort_unless((int) $student->school_id === $schoolId, 403);

        [$session, $term] = $this->resolveCurrentSessionAndTerm($schoolId);
        if (!$session || !$term || (int) $class->academic_session_id !== (int) $session->id) {
            return response()->json(['message' => 'Demotion is only available for a class in the current academic session.'], 422);
        }

        $targetSession = AcademicSession::query()
            ->where('school_id', $schoolId)
            ->where('status', 'pending')
            ->where('id', '!=', $session->id)
            ->latest('id')
            ->first();
        if (!$targetSession) {
            return response()->json(['message' => 'Create the next academic session first. Demotion repeats the student in that pending session.'], 422);
        }

        $sameClass = SchoolClass::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $targetSession->id)
            ->where('name', $class->name)
            ->where('level', $class->level)
            ->first();
        if (!$sameClass) {
            return response()->json(['message' => 'The same class is not available in the pending academic session.'], 422);
        }

        $sourceEnrollment = DB::table('class_students')
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $session->id)
            ->where('class_id', $class->id)
            ->where('student_id', $student->id)
            ->first();
        if (!$sourceEnrollment) {
            return response()->json(['message' => 'Student is not enrolled in the selected class.'], 404);
        }

        DB::transaction(function () use ($schoolId, $session, $targetSession, $class, $sameClass, $student, $sourceEnrollment) {
            $exists = DB::table('class_students')
                ->where('school_id', $schoolId)
                ->where('academic_session_id', $targetSession->id)
                ->where('class_id', $sameClass->id)
                ->where('student_id', $student->id)
                ->exists();
            if (!$exists) {
                DB::table('class_students')->insert([
                    'school_id' => $schoolId,
                    'academic_session_id' => $targetSession->id,
                    'class_id' => $sameClass->id,
                    'student_id' => $student->id,
                    'roll_number' => $sourceEnrollment->roll_number ?? null,
                    'enrolled_at' => now()->toDateString(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $termIds = Term::query()
                ->where('school_id', $schoolId)
                ->where('academic_session_id', $targetSession->id)
                ->pluck('id');
            foreach ($termIds as $termId) {
                $enrollment = DB::table('enrollments')
                    ->where('student_id', $student->id)
                    ->where('class_id', $sameClass->id)
                    ->where('term_id', $termId);
                if (Schema::hasColumn('enrollments', 'school_id')) {
                    $enrollment->where('school_id', $schoolId);
                }
                if (!$enrollment->exists()) {
                    $data = [
                        'student_id' => $student->id,
                        'class_id' => $sameClass->id,
                        'term_id' => $termId,
                        'department_id' => null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                    if (Schema::hasColumn('enrollments', 'school_id')) {
                        $data['school_id'] = $schoolId;
                    }
                    DB::table('enrollments')->insert($data);
                }
            }
            $student->update(['education_level' => $sameClass->level]);
        });

        return response()->json([
            'message' => 'Student will repeat this class in the pending academic session. Previous scores remain in their original session history.',
            'data' => [
                'student_id' => (int) $student->id,
                'class' => ['id' => (int) $sameClass->id, 'name' => $sameClass->name, 'level' => $sameClass->level],
                'session' => ['id' => (int) $targetSession->id, 'session_name' => $targetSession->session_name, 'academic_year' => $targetSession->academic_year, 'status' => $targetSession->status],
            ],
        ]);
    }
    // POST /api/school-admin/promotion/classes/{class}/restore
    // Repairs an accidental same-session promotion without touching unselected new students.
    public function restoreAccidentallyPromotedStudents(Request $request, SchoolClass $class)
    {
        $user = $request->user();
        $schoolId = (int) $user->school_id;
        abort_unless((int) $class->school_id === $schoolId, 403);

        [$session, $currentTerm] = $this->resolveCurrentSessionAndTerm($schoolId);
        if (!$session || !$currentTerm || (int) $class->academic_session_id !== (int) $session->id) {
            return response()->json(['message' => 'Class recovery is only available for the current academic session.'], 422);
        }

        $payload = $request->validate([
            'target_class_id' => 'required|integer',
            'student_ids' => 'required|array|min:1|max:1000',
            'student_ids.*' => 'required|integer|distinct',
        ]);

        $targetClass = SchoolClass::query()
            ->where('id', (int) $payload['target_class_id'])
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $session->id)
            ->first();

        if (!$targetClass || (int) $targetClass->id === (int) $class->id || !$this->classIsTemplateActive($targetClass)) {
            return response()->json(['message' => 'Choose a different active class in the current academic session to restore the selected students to.'], 422);
        }

        $studentIds = collect($payload['student_ids'])->map(fn ($id) => (int) $id)->unique()->values()->all();
        $currentMemberships = DB::table('class_students')
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $session->id)
            ->where('class_id', $class->id)
            ->whereIn('student_id', $studentIds)
            ->get()
            ->keyBy('student_id');

        if ($currentMemberships->count() !== count($studentIds)) {
            return response()->json(['message' => 'One or more selected students are no longer enrolled in the incorrectly promoted class. Refresh the list and try again.'], 422);
        }

        // Moving an already graded student would leave marks tied to the wrong class subjects.
        $studentIdsWithResults = DB::table('results')
            ->join('term_subjects', 'term_subjects.id', '=', 'results.term_subject_id')
            ->join('terms', 'terms.id', '=', 'term_subjects.term_id')
            ->where('results.school_id', $schoolId)
            ->where('term_subjects.class_id', $class->id)
            ->where('terms.academic_session_id', $session->id)
            ->whereIn('results.student_id', $studentIds)
            ->distinct()
            ->pluck('results.student_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if (!empty($studentIdsWithResults)) {
            return response()->json([
                'message' => 'Recovery was not applied because one or more selected students already have current-session results in this class. Contact support before moving graded records.',
            ], 422);
        }

        $termIds = Term::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $session->id)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        DB::transaction(function () use ($schoolId, $session, $currentTerm, $class, $targetClass, $studentIds, $currentMemberships, $termIds) {
            foreach ($studentIds as $studentId) {
                $membership = $currentMemberships->get($studentId);
                $sourceDepartmentId = $this->resolveSourceDepartmentId(
                    $schoolId,
                    (int) $session->id,
                    (int) $currentTerm->id,
                    (int) $class->id,
                    $studentId
                );
                $targetDepartmentId = $this->resolveTargetDepartmentId($schoolId, $targetClass, $sourceDepartmentId);

                DB::table('class_students')
                    ->where('school_id', $schoolId)
                    ->where('academic_session_id', $session->id)
                    ->where('class_id', $class->id)
                    ->where('student_id', $studentId)
                    ->delete();

                DB::table('class_students')->updateOrInsert([
                    'school_id' => $schoolId,
                    'academic_session_id' => $session->id,
                    'class_id' => $targetClass->id,
                    'student_id' => $studentId,
                ], [
                    'roll_number' => $membership->roll_number ?? null,
                    'enrolled_at' => $membership->enrolled_at ?? now()->toDateString(),
                    'updated_at' => now(),
                    'created_at' => now(),
                ]);

                foreach ($termIds as $termId) {
                    $sourceEnrollment = DB::table('enrollments')
                        ->where('student_id', $studentId)
                        ->where('class_id', $class->id)
                        ->where('term_id', $termId);
                    if (Schema::hasColumn('enrollments', 'school_id')) {
                        $sourceEnrollment->where('school_id', $schoolId);
                    }
                    $sourceEnrollment->delete();

                    $targetEnrollment = DB::table('enrollments')
                        ->where('student_id', $studentId)
                        ->where('class_id', $targetClass->id)
                        ->where('term_id', $termId);
                    if (Schema::hasColumn('enrollments', 'school_id')) {
                        $targetEnrollment->where('school_id', $schoolId);
                    }

                    if ($targetEnrollment->exists()) {
                        $targetEnrollment->update([
                            'department_id' => $targetDepartmentId,
                            'updated_at' => now(),
                        ]);
                        continue;
                    }

                    $enrollmentData = [
                        'student_id' => $studentId,
                        'class_id' => $targetClass->id,
                        'term_id' => $termId,
                        'department_id' => $targetDepartmentId,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                    if (Schema::hasColumn('enrollments', 'school_id')) {
                        $enrollmentData['school_id'] = $schoolId;
                    }
                    DB::table('enrollments')->insert($enrollmentData);
                }

                Student::query()->where('id', $studentId)->where('school_id', $schoolId)->update([
                    'education_level' => $targetClass->level,
                    'updated_at' => now(),
                ]);
            }
        });

        return response()->json([
            'message' => count($studentIds) . ' selected student(s) restored to ' . $targetClass->name . '. New students not selected were left in ' . $class->name . '.',
            'data' => [
                'restored_count' => count($studentIds),
                'from_class' => ['id' => (int) $class->id, 'name' => $class->name, 'level' => $class->level],
                'to_class' => ['id' => (int) $targetClass->id, 'name' => $targetClass->name, 'level' => $targetClass->level],
            ],
        ]);
    }
    private function resolvePromotionDestination(int $schoolId, AcademicSession $sourceSession, SchoolClass $sourceClass): array
    {
        $targetSession = $this->resolveTargetPromotionSession($schoolId, (int) $sourceSession->id);
        if (!$targetSession) {
            return [null, null];
        }

        $nextClass = $this->resolveNextClassInSession($schoolId, (int) $targetSession->id, $sourceClass);
        return [$targetSession, $nextClass];
    }

    private function resolveTargetPromotionSession(int $schoolId, int $sourceSessionId): ?AcademicSession
    {
        $pendingSession = AcademicSession::query()
            ->where('school_id', $schoolId)
            ->where('status', 'pending')
            ->orderByDesc('id')
            ->first();
        if ($pendingSession && (int) $pendingSession->id !== $sourceSessionId) {
            return $pendingSession;
        }

        $currentSession = AcademicSession::query()
            ->where('school_id', $schoolId)
            ->where('status', 'current')
            ->orderByDesc('id')
            ->first();
        if ($currentSession) {
            return $currentSession;
        }

        return AcademicSession::query()
            ->where('school_id', $schoolId)
            ->orderByDesc('id')
            ->first();
    }

    private function resolveNextClassInSession(int $schoolId, int $targetSessionId, SchoolClass $sourceClass): ?SchoolClass
    {
        $classesQuery = SchoolClass::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $targetSessionId);

        $classes = $this->onlyTemplateActive($classesQuery, 'classes')
            ->get(['id', 'name', 'level']);

        if ($classes->isEmpty()) {
            return null;
        }

        $templateMapped = $this->resolveNextClassUsingTemplates($schoolId, $targetSessionId, $sourceClass, $classes);
        if ($templateMapped) {
            return $templateMapped;
        }

        $sourceRank = $this->classProgressionRank((string) $sourceClass->name, (string) $sourceClass->level);
        $targetRank = $this->nextClassProgressionRank($sourceRank);

        if ($targetRank !== null) {
            $matched = $classes->first(function (SchoolClass $class) use ($targetRank) {
                return $this->classProgressionRank((string) $class->name, (string) $class->level) === $targetRank;
            });
            if ($matched) {
                return $matched;
            }
        }

        if ($sourceRank !== null) {
            $matched = $classes
                ->map(function (SchoolClass $class) {
                    return [
                        'class' => $class,
                        'rank' => $this->classProgressionRank((string) $class->name, (string) $class->level),
                    ];
                })
                ->filter(fn ($item) => $item['rank'] !== null && $item['rank'] > $sourceRank)
                ->sortBy('rank')
                ->first();
            if ($matched) {
                return $matched['class'];
            }
        }

        return $classes
            ->where('level', $sourceClass->level)
            ->sortBy('id')
            ->first();
    }

    private function resolveNextClassUsingTemplates(
        int $schoolId,
        int $targetSessionId,
        SchoolClass $sourceClass,
        $targetClasses
    ): ?SchoolClass {
        $school = School::query()->find($schoolId);
        if (!$school) {
            return null;
        }

        $sections = ClassTemplateSchema::activeSections(
            ClassTemplateSchema::normalize($school->class_templates)
        );
        if (empty($sections)) {
            return null;
        }

        $sequence = [];
        foreach ($sections as $section) {
            $level = strtolower(trim((string) ($section['key'] ?? '')));
            if ($level === '') {
                continue;
            }

            $classNames = ClassTemplateSchema::activeClassNames($section);

            foreach ($classNames as $className) {
                $sequence[] = [
                    'level' => $level,
                    'name' => strtolower(trim($className)),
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

        if ($sourceIndex === false) {
            $sourceSessionClassesQuery = SchoolClass::query()
                ->where('school_id', $schoolId)
                ->where('academic_session_id', $sourceClass->academic_session_id)
                ->orderBy('id');

            $sourceSessionClasses = $this->onlyTemplateActive($sourceSessionClassesQuery, 'classes')
                ->get(['id', 'name', 'level']);

            $levelClasses = $sourceSessionClasses
                ->filter(fn (SchoolClass $class) => strtolower(trim((string) $class->level)) === $sourceLevel)
                ->values();

            $sourceLevelIndex = $levelClasses->search(
                fn (SchoolClass $class) => (int) $class->id === (int) $sourceClass->id
            );

            if ($sourceLevelIndex !== false) {
                $sequenceIndexes = collect($sequence)
                    ->map(fn ($item, $idx) => $item['level'] === $sourceLevel ? $idx : null)
                    ->filter(fn ($idx) => $idx !== null)
                    ->values();

                if ($sequenceIndexes->has((int) $sourceLevelIndex)) {
                    $sourceIndex = (int) $sequenceIndexes[(int) $sourceLevelIndex];
                }
            }
        }

        if ($sourceIndex === false || $sourceIndex === null) {
            return null;
        }

        $nextIndex = (int) $sourceIndex + 1;
        if (!isset($sequence[$nextIndex])) {
            return null;
        }

        $nextSpec = $sequence[$nextIndex];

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

        if (preg_match('/nursery\D*(\d+)/i', $name, $m)) {
            return 10 + (int) $m[1];
        }
        if (preg_match('/primary\D*(\d+)/i', $name, $m)) {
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

        if ($level === 'nursery') {
            return 10;
        }
        if ($level === 'primary') {
            return 20;
        }
        if ($level === 'secondary') {
            return 30;
        }

        return null;
    }

    private function nextClassProgressionRank(?int $currentRank): ?int
    {
        if ($currentRank === null) {
            return null;
        }

        return match (true) {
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

    private function resolveSourceDepartmentId(
        int $schoolId,
        int $sessionId,
        int $currentTermId,
        int $classId,
        int $studentId
    ): ?int {
        $query = DB::table('enrollments')
            ->join('terms', 'terms.id', '=', 'enrollments.term_id')
            ->where('terms.school_id', $schoolId)
            ->where('terms.academic_session_id', $sessionId)
            ->where('enrollments.student_id', $studentId)
            ->where('enrollments.class_id', $classId)
            ->whereNotNull('enrollments.department_id')
            ->orderByRaw('CASE WHEN enrollments.term_id = ? THEN 0 ELSE 1 END', [$currentTermId])
            ->orderByDesc('enrollments.id');

        if (Schema::hasColumn('enrollments', 'school_id')) {
            $query->where('enrollments.school_id', $schoolId);
        }

        $departmentId = $query->value('enrollments.department_id');
        return $departmentId ? (int) $departmentId : null;
    }

    private function resolveMostRecentDepartmentId(int $schoolId, int $studentId): ?int
    {
        $query = DB::table('enrollments')
            ->where('student_id', $studentId)
            ->whereNotNull('department_id')
            ->orderByDesc('id');

        if (Schema::hasColumn('enrollments', 'school_id')) {
            $query->where('school_id', $schoolId);
        }

        $departmentId = $query->value('department_id');
        return $departmentId ? (int) $departmentId : null;
    }

    private function resolveTargetDepartmentId(int $schoolId, SchoolClass $targetClass, ?int $sourceDepartmentId): ?int
    {
        if (!$sourceDepartmentId) {
            return null;
        }

        $sourceDepartment = ClassDepartment::query()
            ->where('id', $sourceDepartmentId)
            ->where('school_id', $schoolId)
            ->first(['id', 'name']);
        if (!$sourceDepartment || trim((string) $sourceDepartment->name) === '') {
            return null;
        }

        $this->syncClassDepartmentsFromLevel($schoolId, $targetClass);

        $targetDepartment = ClassDepartment::query()
            ->where('school_id', $schoolId)
            ->where('class_id', $targetClass->id)
            ->whereRaw('LOWER(name) = ?', [strtolower((string) $sourceDepartment->name)])
            ->first();

        if ($targetDepartment) {
            return (int) $targetDepartment->id;
        }

        $created = ClassDepartment::create([
            'school_id' => $schoolId,
            'class_id' => $targetClass->id,
            'name' => (string) $sourceDepartment->name,
        ]);

        return (int) $created->id;
    }

    private function syncClassDepartmentsFromLevel(int $schoolId, SchoolClass $class): void
    {
        $levelDepartmentsQuery = LevelDepartment::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $class->academic_session_id)
            ->where('level', $class->level);

        $levelDepartments = $this->onlyTemplateActive($levelDepartmentsQuery, 'level_departments')
            ->get(['name']);

        foreach ($levelDepartments as $department) {
            ClassDepartment::firstOrCreate([
                'school_id' => $schoolId,
                'class_id' => $class->id,
                'name' => (string) $department->name,
            ]);
        }
    }

    private function resolveCurrentSessionAndTerm(int $schoolId): array
    {
        $session = AcademicSession::where('school_id', $schoolId)
            ->where('status', 'current')
            ->first();
        if (!$session) {
            return [null, null];
        }

        $term = Term::where('school_id', $schoolId)
            ->where('academic_session_id', $session->id)
            ->where('is_current', true)
            ->first();
        if (!$term) {
            $term = Term::where('school_id', $schoolId)
                ->where('academic_session_id', $session->id)
                ->orderBy('id')
                ->first();
        }

        return [$session, $term];
    }

    // Uses the same order as Users: current-term enrollment wins, then the
    // current-session class record provides a safe fallback.
    private function currentSessionStudentPlacementQuery(int $schoolId, int $sessionId, int $termId)
    {
        $latestEnrollmentIds = DB::table('enrollments as enrollment_rows')
            ->selectRaw('enrollment_rows.student_id, MAX(enrollment_rows.id) as enrollment_id')
            ->where('enrollment_rows.term_id', $termId)
            ->when(
                Schema::hasColumn('enrollments', 'school_id'),
                fn ($query) => $query->where('enrollment_rows.school_id', $schoolId)
            )
            ->groupBy('enrollment_rows.student_id');

        $latestMembershipIds = DB::table('class_students as membership_rows')
            ->selectRaw('membership_rows.student_id, MAX(membership_rows.id) as membership_id')
            ->where('membership_rows.school_id', $schoolId)
            ->where('membership_rows.academic_session_id', $sessionId)
            ->groupBy('membership_rows.student_id');

        return DB::table('students')
            ->join('users', 'users.id', '=', 'students.user_id')
            ->leftJoinSub($latestEnrollmentIds, 'latest_enrollments', function ($join) {
                $join->on('latest_enrollments.student_id', '=', 'students.id');
            })
            ->leftJoin('enrollments as current_enrollments', 'current_enrollments.id', '=', 'latest_enrollments.enrollment_id')
            ->leftJoinSub($latestMembershipIds, 'latest_memberships', function ($join) {
                $join->on('latest_memberships.student_id', '=', 'students.id');
            })
            ->leftJoin('class_students as current_memberships', 'current_memberships.id', '=', 'latest_memberships.membership_id')
            ->leftJoin('classes as enrollment_classes', 'enrollment_classes.id', '=', 'current_enrollments.class_id')
            ->leftJoin('classes as membership_classes', 'membership_classes.id', '=', 'current_memberships.class_id')
            ->where('students.school_id', $schoolId)
            ->where('users.school_id', $schoolId)
            ->where('users.role', 'student');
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

    private function classIsTemplateActive(SchoolClass $class): bool
    {
        if (!Schema::hasColumn('classes', 'is_template_active')) {
            return true;
        }

        return (bool) $class->is_template_active;
    }
}
