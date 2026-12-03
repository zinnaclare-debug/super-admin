<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentBehaviourRating;
use App\Models\Term;
use App\Support\BehaviourSchema;
use App\Support\CommentOnlySchema;
use App\Support\ClassTemplateSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BehaviourRatingController extends Controller
{
  private function resolveCurrentContext(int $schoolId, int $staffUserId, ?int $classId = null, ?int $termId = null): array
  {
    $session = AcademicSession::where('school_id', $schoolId)
      ->where('status', 'current')
      ->first();

    if (!$session) {
      return ['session' => null, 'class' => null, 'term' => null, 'classes' => collect(), 'terms' => collect()];
    }

    $directClassIds = SchoolClass::query()
      ->where('school_id', $schoolId)
      ->where('academic_session_id', $session->id)
      ->where('class_teacher_user_id', $staffUserId)
      ->pluck('id')
      ->map(fn($id) => (int) $id)
      ->values();

    $departmentScopeByClass = [];
    if (
      Schema::hasTable('class_departments')
      && Schema::hasColumn('class_departments', 'class_teacher_user_id')
    ) {
      $departmentRows = DB::table('class_departments')
        ->join('classes', 'classes.id', '=', 'class_departments.class_id')
        ->where('class_departments.school_id', $schoolId)
        ->where('classes.school_id', $schoolId)
        ->where('classes.academic_session_id', $session->id)
        ->where('class_departments.class_teacher_user_id', $staffUserId)
        ->get([
          'class_departments.class_id',
          'class_departments.id as department_id',
        ]);

      foreach ($departmentRows as $row) {
        $cid = (int) $row->class_id;
        $did = (int) $row->department_id;
        if ($cid < 1 || $did < 1) continue;
        $departmentScopeByClass[$cid] = $departmentScopeByClass[$cid] ?? [];
        $departmentScopeByClass[$cid][] = $did;
      }
      foreach ($departmentScopeByClass as $cid => $ids) {
        $departmentScopeByClass[$cid] = array_values(array_unique(array_map('intval', $ids)));
      }
    }

    $classIds = $directClassIds
      ->merge(array_keys($departmentScopeByClass))
      ->map(fn($id) => (int) $id)
      ->filter(fn($id) => $id > 0)
      ->unique()
      ->values();

    $classes = $classIds->isEmpty()
      ? collect()
      : SchoolClass::query()
          ->where('school_id', $schoolId)
          ->where('academic_session_id', $session->id)
          ->whereIn('id', $classIds->all())
          ->orderBy('level')
          ->orderBy('name')
          ->get(['id', 'name', 'level', 'academic_session_id']);

    $school = School::find($schoolId);
    // Comments-only classes are assessed from the Staff Results assessment sheet, not here.
    $classes = $classes
      ->filter(fn (SchoolClass $class) => ! ClassTemplateSchema::commentsOnlyForClass(
        $school?->class_templates,
        $class->level,
        $class->name
      ))
      ->values();
    $selectedClass = $classId ? $classes->firstWhere('id', $classId) : $classes->first();

    $terms = Term::where('school_id', $schoolId)
      ->where('academic_session_id', $session->id)
      ->where('is_current', true)
      ->orderBy('id')
      ->get(['id', 'name', 'academic_session_id']);

    $selectedTerm = $termId ? $terms->firstWhere('id', $termId) : $terms->first();

    return [
      'session' => $session,
      'class' => $selectedClass,
      'term' => $selectedTerm,
      'classes' => $classes,
      'terms' => $terms,
      'direct_class_ids' => $directClassIds->all(),
      'department_scope_by_class' => $departmentScopeByClass,
    ];
  }

  private function hasDirectClassAccess(array $ctx, int $classId): bool
  {
    $ids = array_map('intval', $ctx['direct_class_ids'] ?? []);
    return in_array($classId, $ids, true);
  }

  private function departmentScopeForClass(array $ctx, int $classId): array
  {
    $scopes = $ctx['department_scope_by_class'] ?? [];
    $raw = $scopes[$classId] ?? $scopes[(string) $classId] ?? [];
    return array_values(array_unique(array_map('intval', (array) $raw)));
  }

  // GET /api/staff/behaviour-rating/status
  public function status(Request $request)
  {
    $user = $request->user();
    abort_unless($user->role === 'staff', 403);

    $ctx = $this->resolveCurrentContext((int)$user->school_id, (int)$user->id);

    return response()->json([
      'data' => [
        'can_access' => (bool)$ctx['class'],
        'class_count' => $ctx['classes']->count(),
      ]
    ]);
  }

  // GET /api/staff/behaviour-rating?class_id=&term_id=
  public function index(Request $request)
  {
    $user = $request->user();
    abort_unless($user->role === 'staff', 403);

    $schoolId = (int)$user->school_id;
    $data = $request->validate([
      'class_id' => 'nullable|integer',
      'term_id' => 'nullable|integer',
    ]);

    $ctx = $this->resolveCurrentContext(
      $schoolId,
      (int)$user->id,
      $data['class_id'] ?? null,
      $data['term_id'] ?? null
    );

    if (!$ctx['session']) {
      return response()->json(['data' => null, 'message' => 'No current session'], 200);
    }

    if (!$ctx['class']) {
      return response()->json(['data' => null, 'message' => 'Only class teachers can access behaviour rating'], 403);
    }

    if (!$ctx['term']) {
      return response()->json(['data' => null, 'message' => 'No terms found for current session'], 422);
    }

    $studentIds = $this->eligibleStudentIds($schoolId, $ctx);
    if ($studentIds === null) {
      return response()->json(['data' => null, 'message' => 'Only class teachers can access behaviour rating'], 403);
    }

    $enrollments = Student::query()
      ->join('users', 'users.id', '=', 'students.user_id')
      ->where('students.school_id', $schoolId)
      ->where('users.school_id', $schoolId)
      ->whereIn('students.id', $studentIds)
      ->orderBy('users.name')
      ->get([
      'students.id as student_id',
      'users.name as student_name',
    ]);

    $ratings = StudentBehaviourRating::query()
      ->where('school_id', $schoolId)
      ->where('class_id', $ctx['class']->id)
      ->where('term_id', $ctx['term']->id)
      ->get()
      ->keyBy('student_id');

    $school = School::find($schoolId);
    $behaviourSchema = BehaviourSchema::normalize($school?->behaviour_schema);
    $commentOnly = ClassTemplateSchema::commentsOnlyForClass($school?->class_templates, $ctx['class']->level ?? null, $ctx['class']->name ?? null);
    $commentOnlySchema = CommentOnlySchema::normalize($school?->comment_only_schema);
    $behaviourRatingFormat = BehaviourSchema::normalizeFormat($school?->behaviour_rating_format);

    $students = $enrollments->map(function ($s) use ($ratings, $behaviourSchema, $commentOnlySchema, $behaviourRatingFormat) {
      $r = $ratings->get($s->student_id);
      return [
        'student_id' => (int)$s->student_id,
        'student_name' => $s->student_name,
        'ratings' => BehaviourSchema::values($r, $behaviourSchema),
        'behaviour_rating_format' => BehaviourSchema::normalizeFormat($r?->behaviour_rating_format ?? $behaviourRatingFormat),
        'teacher_comment' => (string)($r->teacher_comment ?? ''),
        'learning_observations' => CommentOnlySchema::observations($r?->learning_observations, $commentOnlySchema),
      ];
    })->values();

    return response()->json([
      'data' => [
        'session' => [
          'id' => $ctx['session']->id,
          'session_name' => $ctx['session']->session_name,
          'academic_year' => $ctx['session']->academic_year,
        ],
        'classes' => $ctx['classes'],
        'terms' => $ctx['terms'],
        'selected_class_id' => (int)$ctx['class']->id,
        'selected_term_id' => (int)$ctx['term']->id,
        'behaviour_schema' => $behaviourSchema,
        'behaviour_rating_format' => $behaviourRatingFormat,
        'comments_only' => $commentOnly,
        'comment_only_schema' => $commentOnlySchema,
        'students' => $students,
      ],
    ]);
  }

  // POST /api/staff/behaviour-rating
  public function save(Request $request)
  {
    $user = $request->user();
    abort_unless($user->role === 'staff', 403);

    $schoolId = (int)$user->school_id;

    $data = $request->validate([
      'class_id' => 'required|integer',
      'term_id' => 'required|integer',
      'rows' => 'required|array',
      'rows.*.student_id' => 'required|integer',
      'rows.*.ratings' => 'required|array|size:10',
      'rows.*.ratings.*' => 'required|integer|min:0|max:5',
      'rows.*.teacher_comment' => 'nullable|string|max:500',
      'rows.*.learning_observations' => 'nullable|array|max:' . CommentOnlySchema::MAX_CRITERIA_COUNT,
      'rows.*.learning_observations.*' => 'nullable|string|max:1000',
    ]);

    $ctx = $this->resolveCurrentContext($schoolId, (int)$user->id, (int)$data['class_id'], (int)$data['term_id']);
    if (!$ctx['class']) {
      return response()->json(['message' => 'Only class teachers can save behaviour ratings'], 403);
    }
    if (!$ctx['term']) {
      return response()->json(['message' => 'Invalid term'], 422);
    }

    $validStudentIds = $this->eligibleStudentIds($schoolId, $ctx);
    if ($validStudentIds === null) {
      return response()->json(['message' => 'Only class teachers can save behaviour ratings'], 403);
    }
    $validSet = array_flip($validStudentIds);

    $school = School::find($schoolId);
    $criteria = BehaviourSchema::normalize($school?->behaviour_schema)['criteria'];
    $commentOnly = ClassTemplateSchema::commentsOnlyForClass($school?->class_templates, $ctx['class']->level ?? null, $ctx['class']->name ?? null);
    $commentOnlySchema = CommentOnlySchema::normalize($school?->comment_only_schema);
    DB::transaction(function () use ($data, $schoolId, $school, $user, $ctx, $validSet, $criteria, $commentOnly, $commentOnlySchema) {
      foreach ($data['rows'] as $row) {
        $studentId = (int)$row['student_id'];
        if (!isset($validSet[$studentId])) continue;

        $ratings = [];
        foreach ($criteria as $criterion) {
          $key = $criterion['key'];
          $ratings[$key] = max(0, min(5, (int) ($row['ratings'][$key] ?? 0)));
        }

        $rating = StudentBehaviourRating::firstOrNew([
          'school_id' => $schoolId,
          'class_id' => $ctx['class']->id,
          'term_id' => $ctx['term']->id,
          'student_id' => $studentId,
        ]);
        if (!$rating->exists) {
          $rating->behaviour_rating_format = BehaviourSchema::normalizeFormat($school?->behaviour_rating_format);
        }

        $rating->fill([
          ...BehaviourSchema::legacyValues($ratings),
          'ratings' => $ratings,
          'teacher_comment' => isset($row['teacher_comment']) ? (trim((string)$row['teacher_comment']) ?: null) : null,
          ...($commentOnly ? [
            'learning_observations' => CommentOnlySchema::observations($row['learning_observations'] ?? [], $commentOnlySchema),
            'learning_area_schema' => $commentOnlySchema,
          ] : []),
          'set_by_user_id' => $user->id,
        ]);
        $rating->save();
      }
    });

    return response()->json(['message' => 'Behaviour ratings saved']);
  }

  /**
   * Use the same current-session membership fallback as Users recovery. Some
   * repaired students have a class_students row before every term enrollment
   * has been rebuilt, and they must still be visible to their class teacher.
   */
  private function eligibleStudentIds(int $schoolId, array $ctx): ?array
  {
    $classId = (int) $ctx['class']->id;
    $termId = (int) $ctx['term']->id;
    $sessionId = (int) $ctx['session']->id;
    $hasDirectAccess = $this->hasDirectClassAccess($ctx, $classId);

    $enrollmentQuery = Enrollment::query()
      ->where('class_id', $classId)
      ->where('term_id', $termId)
      ->when(Schema::hasColumn('enrollments', 'school_id'), function ($q) use ($schoolId) {
        $q->where('school_id', $schoolId);
      });

    if (!$hasDirectAccess && Schema::hasColumn('enrollments', 'department_id')) {
      $departmentIds = $this->departmentScopeForClass($ctx, $classId);
      if (empty($departmentIds)) {
        return null;
      }

      $allClassDepartmentIds = Schema::hasTable('class_departments')
        ? DB::table('class_departments')
          ->where('school_id', $schoolId)
          ->where('class_id', $classId)
          ->pluck('id')
          ->map(fn ($id) => (int) $id)
          ->all()
        : [];
      $hasWholeClassDepartmentScope = !empty($allClassDepartmentIds)
        && empty(array_diff($allClassDepartmentIds, $departmentIds));

      if ($hasWholeClassDepartmentScope) {
        // This staff member owns every class department, so they are the
        // effective class teacher. Do not hide recovered students that have
        // no department yet; we deliberately do not assign one here.
        $hasDirectAccess = true;
      } else {
        $enrollmentQuery->whereIn('department_id', $departmentIds);
      }
    }

    $studentIds = $enrollmentQuery
      ->pluck('student_id')
      ->map(fn ($id) => (int) $id)
      ->all();

    // A department teacher with only part of a class stays enrollment-scoped.
    if (!$hasDirectAccess || !Schema::hasTable('class_students')) {
      return array_values(array_unique($studentIds));
    }

    $membershipIds = DB::table('class_students')
      ->where('school_id', $schoolId)
      ->where('academic_session_id', $sessionId)
      ->where('class_id', $classId)
      ->pluck('student_id')
      ->map(fn ($id) => (int) $id)
      ->all();

    // Results are the final safe source for a direct class teacher. It covers
    // older promotion repairs where the current membership was lost but the
    // student's result is still correctly tied to this class and term.
    $resultStudentIds = DB::table('results')
      ->join('term_subjects', 'term_subjects.id', '=', 'results.term_subject_id')
      ->where('results.school_id', $schoolId)
      ->where('term_subjects.class_id', $classId)
      ->where('term_subjects.term_id', $termId)
      ->pluck('results.student_id')
      ->map(fn ($id) => (int) $id)
      ->all();

    return array_values(array_unique([...$studentIds, ...$membershipIds, ...$resultStudentIds]));
  }
}
