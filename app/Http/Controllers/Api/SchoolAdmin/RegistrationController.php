<?php

namespace App\Http\Controllers\Api\SchoolAdmin;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessBulkRegistrationImport;
use App\Models\AcademicSession;
use App\Models\BulkRegistrationImport;
use App\Models\ClassDepartment;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Term;
use App\Models\User;
use App\Support\ClassTemplateSchema;
use App\Support\DepartmentTemplateSync;
use App\Support\UserCredentialStore;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class RegistrationController extends Controller
{
    private const BULK_PREVIEW_PAGE_SIZE = 200;
    private const BULK_PREVIEW_CACHE_TTL_MINUTES = 30;

    public function enrollmentOptions(Request $request)
    {
        $schoolId = (int) $request->user()->school_id;

        $payload = $request->validate([
            'education_level' => 'nullable|string|max:60',
        ]);

        $educationLevel = $this->normalizeEducationLevel($payload['education_level'] ?? null);
        if ($educationLevel !== null && !$this->isValidEducationLevel($schoolId, $educationLevel)) {
            return response()->json(['message' => 'Invalid education level selected.'], 422);
        }

        $session = AcademicSession::query()
            ->where('school_id', $schoolId)
            ->where('status', 'current')
            ->first();

        if (!$session) {
            return response()->json([
                'data' => [
                    'current_session' => null,
                    'current_term' => null,
                    'classes' => [],
                ],
                'message' => 'No current academic session',
            ]);
        }

        $termQuery = Term::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $session->id);

        $currentTerm = null;
        if (Schema::hasColumn('terms', 'is_current')) {
            $currentTerm = (clone $termQuery)->where('is_current', true)->first();
        }
        if (!$currentTerm) {
            $currentTerm = (clone $termQuery)->orderBy('id')->first();
        }

        $classesQuery = SchoolClass::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $session->id)
            ->orderBy('level')
            ->orderBy('name');

        if ($educationLevel !== null) {
            $classesQuery->whereRaw('LOWER(level) = ?', [$educationLevel]);
        }

        $this->onlyTemplateActive($classesQuery, 'classes');
        $classes = $classesQuery->get(['id', 'name', 'level', 'academic_session_id']);

        return response()->json([
            'data' => [
                'current_session' => [
                    'id' => (int) $session->id,
                    'session_name' => $session->session_name,
                    'academic_year' => $session->academic_year,
                    'status' => $session->status,
                ],
                'current_term' => $currentTerm ? [
                    'id' => (int) $currentTerm->id,
                    'name' => $currentTerm->name,
                ] : null,
                'classes' => $classes->map(function ($class) use ($schoolId) {
                    $departments = $this->loadTemplateScopedClassDepartments($schoolId, $class);
                    return [
                        'id' => (int) $class->id,
                        'name' => $class->name,
                        'level' => strtolower(trim((string) $class->level)),
                        'departments' => $departments
                            ->map(fn ($department) => [
                                'id' => (int) $department->id,
                                'name' => $department->name,
                            ])
                            ->values()
                            ->all(),
                    ];
                })->values()->all(),
            ],
        ]);
    }

    public function preview(Request $request)
    {
        $school = $request->user()->school;
        $schoolId = (int) $school->id;

        $request->validate([
            'role' => 'required|in:student,staff',
            'name' => 'required|string',
            'password' => 'required|min:6',
            'education_level' => 'nullable|string|max:60',
            'class_id' => 'required_if:role,student|integer|exists:classes,id',
            'department_id' => 'nullable|integer|exists:class_departments,id',
            'sex' => 'required_if:role,staff|nullable|in:M,F,male,female',
            'dob' => 'required_if:role,staff|nullable|date',
            'photo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:150',
        ]);

        $educationLevel = $this->normalizeEducationLevel($request->input('education_level'));
        if ($request->input('role') === 'student') {
            $placement = $this->resolveStudentPlacement(
                $schoolId,
                (int) $request->input('class_id'),
                $request->filled('department_id') ? (int) $request->input('department_id') : null,
                $educationLevel
            );
            if ($educationLevel === null) {
                $educationLevel = strtolower(trim((string) $placement['class']->level));
            }
        }

        if ($educationLevel !== null && !$this->isValidEducationLevel($schoolId, $educationLevel)) {
            return response()->json(['message' => 'Invalid education level selected.'], 422);
        }

        $username = $this->generateUsername($school, (string) $request->name);

        return response()->json([
            'username' => $username,
            'message' => 'Username generated successfully',
        ]);
    }

    public function confirm(Request $request)
    {
        $school = $request->user()->school;
        $schoolId = (int) $school->id;

        $emailRule = $request->input('role') === 'staff'
            ? 'required|string|email|unique:users,email'
            : 'nullable|string|email|unique:users,email';

        $request->validate([
            'role' => 'required|in:student,staff',
            'name' => 'required|string',
            'email' => $emailRule,
            'password' => 'required|min:6',
            'username' => 'required|string|unique:users,username',
            'education_level' => 'nullable|string|max:60',
            'class_id' => 'required_if:role,student|integer|exists:classes,id',
            'department_id' => 'nullable|integer|exists:class_departments,id',
            'sex' => 'required_if:role,staff|nullable|in:M,F,male,female',
            'dob' => 'required_if:role,staff|nullable|date',
            'photo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:150',
        ]);

        $duplicateNameWarning = $this->duplicateFullNameWarning(
            $schoolId,
            (string) $request->input('name'),
            (string) $request->input('role')
        );
        $educationLevel = $this->normalizeEducationLevel($request->input('education_level'));
        $result = $this->createRegisteredUser($request, $schoolId, (string) $request->input('username'), $educationLevel);

        return response()->json([
            'message' => 'User registered successfully',
            'username' => $result['username'],
            'photo_url' => $this->storageUrl($result['photo_path']),
            'warning' => $duplicateNameWarning,
        ], 201);
    }

    public function register(Request $request)
    {
        $school = $request->user()->school;
        $schoolId = (int) $school->id;

        $emailRule = $request->input('role') === 'staff'
            ? 'required|string|email|unique:users,email'
            : 'nullable|string|email|unique:users,email';

        $request->validate([
            'role' => 'required|in:student,staff',
            'name' => 'required|string',
            'password' => 'required|min:6',
            'email' => $emailRule,
            'education_level' => 'nullable|string|max:60',
            'class_id' => 'required_if:role,student|integer|exists:classes,id',
            'department_id' => 'nullable|integer|exists:class_departments,id',
            'sex' => 'required_if:role,staff|nullable|in:M,F,male,female',
            'dob' => 'required_if:role,staff|nullable|date',
            'photo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:150',
        ]);

        $duplicateNameWarning = $this->duplicateFullNameWarning(
            $schoolId,
            (string) $request->input('name'),
            (string) $request->input('role')
        );
        $username = $this->generateUsername($school, (string) $request->name);
        $educationLevel = $this->normalizeEducationLevel($request->input('education_level'));
        $result = $this->createRegisteredUser($request, $schoolId, $username, $educationLevel);

        return response()->json([
            'message' => 'Registration successful',
            'username' => $result['username'],
            'photo_url' => $this->storageUrl($result['photo_path']),
            'warning' => $duplicateNameWarning,
        ], 201);
    }

    public function bulkTemplate(Request $request)
    {
        $payload = $request->validate([
            'import_type' => 'nullable|in:student,staff',
            'education_level' => 'nullable|string|max:60',
        ]);

        $importType = $payload['import_type'] ?? 'student';
        $school = $request->user()->school;
        $activeLevels = $this->activeEducationLevelKeys($school);
        $requestedLevel = strtolower(trim((string) ($payload['education_level'] ?? '')));
        $mixedLevelTemplate = $requestedLevel === ''
            || in_array($requestedLevel, ['all', 'all_levels', 'mixed'], true);
        $templateLevel = $mixedLevelTemplate
            ? null
            : $this->normalizeEducationLevel($payload['education_level'] ?? null);

        if (!$mixedLevelTemplate && $templateLevel !== null && !in_array($templateLevel, $activeLevels, true)) {
            throw ValidationException::withMessages([
                'education_level' => [
                    'Education level is not enabled for this school. Use one of: '
                    . implode(', ', $activeLevels),
                ],
            ]);
        }

        $templateLevels = $mixedLevelTemplate
            ? ($activeLevels ?: ['primary'])
            : [$templateLevel ?: ($activeLevels[0] ?? 'primary')];

        $exampleClassNames = [];
        foreach ($templateLevels as $level) {
            $exampleClassNames[$level] = $this->exampleClassNameForLevel($school, $level);
        }

        ['headers' => $headers, 'examples' => $examples, 'filename' => $filename] = $this->bulkTemplateDefinition(
            $importType,
            $templateLevels,
            $activeLevels,
            $exampleClassNames,
            $mixedLevelTemplate
        );

        $encode = fn (array $row) => implode(',', array_map(function ($value) {
            $text = (string) $value;
            $escaped = str_replace('"', '""', $text);
            return "\"{$escaped}\"";
        }, $row));

        $csv = $encode($headers) . "\n" . collect($examples)
            ->map(fn (array $example) => $encode($example))
            ->implode("\n") . "\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    public function bulkPreview(Request $request)
    {
        $payload = $request->validate([
            'csv' => 'required|file|mimes:csv,txt|max:150',
            'import_type' => 'nullable|in:student,staff',
        ]);

        $importType = $payload['import_type'] ?? 'student';
        $school = $request->user()->school;
        $schoolId = (int) $school->id;
        $currentSession = AcademicSession::query()
            ->where('school_id', $schoolId)
            ->where('status', 'current')
            ->first();

        $parsed = $this->parseBulkCsv($request->file('csv'), $importType);
        $rows = $parsed['rows'];

        if (empty($rows)) {
            $summary = [
                'total_rows' => 0,
                'valid_rows' => 0,
                'invalid_rows' => 0,
            ];

            return response()->json([
                'message' => 'CSV file is empty.',
                'data' => $this->buildBulkPreviewResponseData(null, $importType, $summary, [], 1),
            ], 422);
        }

        $usedUsernames = [];
        $usedEmails = [];
        $previewRows = [];
        $validRows = 0;
        $invalidRows = 0;

        foreach ($rows as $index => $row) {
            $validated = $this->validateBulkRowSafely(
                $importType,
                $school,
                $schoolId,
                $currentSession,
                $row,
                $index + 2,
                $usedUsernames,
                $usedEmails
            );

            if ($validated['ok']) {
                $validRows++;
            } else {
                $invalidRows++;
            }

            $previewRows[] = $this->buildBulkPreviewRow($validated, $index + 2, $importType);
        }

        $summary = [
            'total_rows' => count($rows),
            'valid_rows' => $validRows,
            'invalid_rows' => $invalidRows,
        ];

        $previewToken = $this->storeBulkPreviewCache($request, $importType, $summary, $previewRows);

        return response()->json([
            'message' => 'Bulk preview generated.',
            'data' => $this->buildBulkPreviewResponseData($previewToken, $importType, $summary, $previewRows, 1),
        ]);
    }

    public function bulkPreviewPage(Request $request)
    {
        $payload = $request->validate([
            'preview_token' => 'required|string',
            'page' => 'nullable|integer|min:1',
        ]);

        $userId = (int) $request->user()->id;
        $schoolId = (int) $request->user()->school_id;
        $page = (int) ($payload['page'] ?? 1);
        $cacheKey = $this->bulkPreviewCacheKey($userId, $schoolId, (string) $payload['preview_token']);
        $cachedPreview = Cache::get($cacheKey);

        if (!is_array($cachedPreview)) {
            return response()->json([
                'message' => 'Bulk preview session expired. Upload the CSV again.',
            ], 404);
        }

        if (
            (int) ($cachedPreview['requested_by_user_id'] ?? 0) !== $userId ||
            (int) ($cachedPreview['school_id'] ?? 0) !== $schoolId
        ) {
            return response()->json([
                'message' => 'You are not allowed to view this bulk preview.',
            ], 403);
        }

        return response()->json([
            'message' => 'Bulk preview page loaded.',
            'data' => $this->buildBulkPreviewResponseData(
                (string) $payload['preview_token'],
                (string) ($cachedPreview['import_type'] ?? 'student'),
                $cachedPreview['summary'] ?? [
                    'total_rows' => 0,
                    'valid_rows' => 0,
                    'invalid_rows' => 0,
                ],
                $cachedPreview['rows'] ?? [],
                $page
            ),
        ]);
    }

    public function bulkConfirm(Request $request)
    {
        $payload = $request->validate([
            'csv' => 'required|file|mimes:csv,txt|max:150',
            'import_type' => 'nullable|in:student,staff',
        ]);

        $importType = $payload['import_type'] ?? 'student';
        $school = $request->user()->school;
        $schoolId = (int) $school->id;
        $currentSession = AcademicSession::query()
            ->where('school_id', $schoolId)
            ->where('status', 'current')
            ->first();

        $parsed = $this->parseBulkCsv($request->file('csv'), $importType);
        $rows = $parsed['rows'];
        if (empty($rows)) {
            return response()->json(['message' => 'CSV file is empty.'], 422);
        }

        $usedUsernames = [];
        $usedEmails = [];
        $validPayloads = [];
        $previewRows = [];
        $invalidRows = 0;

        foreach ($rows as $index => $row) {
            $validated = $this->validateBulkRowSafely(
                $importType,
                $school,
                $schoolId,
                $currentSession,
                $row,
                $index + 2,
                $usedUsernames,
                $usedEmails
            );

            $previewRows[] = $this->buildBulkPreviewRow($validated, $index + 2, $importType);
            if ($validated['ok']) {
                $validPayloads[] = ['row_number' => $index + 2, 'data' => $validated['data']];
            } else {
                $invalidRows++;
            }
        }

        if ($invalidRows > 0) {
            return response()->json([
                'message' => 'CSV has invalid rows. Fix errors and preview again before confirm.',
                'data' => [
                    'import_type' => $importType,
                    'summary' => [
                        'total_rows' => count($rows),
                        'valid_rows' => count($validPayloads),
                        'invalid_rows' => $invalidRows,
                    ],
                    'rows' => $previewRows,
                ],
            ], 422);
        }

        $activeImportExists = BulkRegistrationImport::query()
            ->where('school_id', $schoolId)
            ->whereIn('status', [BulkRegistrationImport::STATUS_QUEUED, BulkRegistrationImport::STATUS_PROCESSING])
            ->exists();
        if ($activeImportExists) {
            return response()->json([
                'message' => 'A bulk import is already running for this school. Wait for it to finish before starting another one.',
            ], 409);
        }

        $import = BulkRegistrationImport::create([
            'school_id' => $schoolId,
            'requested_by_user_id' => (int) $request->user()->id,
            'import_type' => $importType,
            'status' => BulkRegistrationImport::STATUS_QUEUED,
            'total_rows' => count($validPayloads),
            'payload_encrypted' => Crypt::encryptString(json_encode($validPayloads, JSON_THROW_ON_ERROR)),
        ]);

        ProcessBulkRegistrationImport::dispatch((int) $import->id);

        return response()->json([
            'message' => 'Bulk import queued. You can stay on this page while accounts are created.',
            'data' => $this->bulkImportPayload($import),
        ], 202);
    }

    public function bulkImportStatus(Request $request, BulkRegistrationImport $bulkRegistrationImport)
    {
        abort_unless(
            (int) $bulkRegistrationImport->school_id === (int) $request->user()->school_id
                && (int) $bulkRegistrationImport->requested_by_user_id === (int) $request->user()->id,
            403
        );

        return response()->json(['data' => $this->bulkImportPayload($bulkRegistrationImport->fresh())]);
    }

    public function processBulkImportChunk(int $bulkRegistrationImportId): void
    {
        $import = BulkRegistrationImport::query()->find($bulkRegistrationImportId);
        if (!$import || in_array($import->status, [BulkRegistrationImport::STATUS_COMPLETED, BulkRegistrationImport::STATUS_FAILED], true)) {
            return;
        }

        $payloads = json_decode(Crypt::decryptString($import->payload_encrypted), true, 512, JSON_THROW_ON_ERROR);
        $credentials = $import->credentials_encrypted
            ? json_decode(Crypt::decryptString($import->credentials_encrypted), true, 512, JSON_THROW_ON_ERROR)
            : [];
        $offset = (int) $import->processed_rows;
        $chunk = array_slice($payloads, $offset, 3);

        if (empty($chunk)) {
            $import->forceFill([
                'status' => BulkRegistrationImport::STATUS_COMPLETED,
                'completed_at' => now(),
            ])->save();
            return;
        }

        $import->forceFill([
            'status' => BulkRegistrationImport::STATUS_PROCESSING,
            'started_at' => $import->started_at ?: now(),
            'error_message' => null,
        ])->save();

        try {
            foreach ($chunk as $item) {
                $credentials[] = DB::transaction(fn () => $this->createBulkRegistrationRow(
                    (int) $import->school_id,
                    (int) $import->requested_by_user_id,
                    (string) $import->import_type,
                    $item
                ));
            }
        } catch (Throwable $exception) {
            $import->forceFill([
                'status' => BulkRegistrationImport::STATUS_FAILED,
                'error_message' => $this->friendlyBulkExceptionMessage($exception),
                'completed_at' => now(),
            ])->save();
            return;
        }

        $processedRows = $offset + count($chunk);
        $isComplete = $processedRows >= count($payloads);
        $import->forceFill([
            'processed_rows' => $processedRows,
            'imported_rows' => count($credentials),
            'credentials_encrypted' => Crypt::encryptString(json_encode($credentials, JSON_THROW_ON_ERROR)),
            'status' => $isComplete ? BulkRegistrationImport::STATUS_COMPLETED : BulkRegistrationImport::STATUS_QUEUED,
            'completed_at' => $isComplete ? now() : null,
        ])->save();

        if (!$isComplete) {
            ProcessBulkRegistrationImport::dispatch((int) $import->id);
        }
    }

    private function createBulkRegistrationRow(int $schoolId, int $actorUserId, string $importType, array $item): array
    {
        $data = $item['data'];
        $user = User::create([
            'school_id' => $schoolId,
            'name' => $data['name'],
            'username' => $data['username'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'role' => $importType,
        ]);

        UserCredentialStore::sync($user, $data['password'], $actorUserId);

        if ($importType === 'student') {
            $class = SchoolClass::query()
                ->where('school_id', $schoolId)
                ->where('id', (int) $data['class_id'])
                ->firstOrFail();
            $studentPayload = [
                'user_id' => $user->id,
                'school_id' => $schoolId,
                'sex' => $data['sex'],
                'religion' => $data['religion'],
                'dob' => $data['dob'],
                'address' => $data['address'],
            ];
            if (Schema::hasColumn('students', 'education_level')) {
                $studentPayload['education_level'] = $data['education_level'];
            }
            if (Schema::hasColumn('students', 'first_registered_term_id')) {
                $studentPayload['first_registered_term_id'] = $this->resolveCurrentSessionTermId($schoolId, (int) $class->academic_session_id);
            }

            $student = Student::create($studentPayload);
            $this->enrollStudentInClassSession(
                $schoolId,
                $student,
                $class,
                $data['session_term_ids'],
                $data['department_id']
            );

            if (!empty($data['guardian_name'])) {
                Guardian::create([
                    'school_id' => $schoolId,
                    'user_id' => $user->id,
                    'name' => $data['guardian_name'],
                    'email' => $data['guardian_email'],
                    'mobile' => $data['guardian_mobile'],
                    'location' => $data['guardian_location'],
                    'state_of_origin' => $data['guardian_state_of_origin'],
                    'occupation' => $data['guardian_occupation'],
                    'relationship' => $data['guardian_relationship'],
                ]);
            }
        } else {
            Staff::create([
                'user_id' => $user->id,
                'school_id' => $schoolId,
                'sex' => $data['sex'],
                'dob' => $data['dob'],
                'address' => $data['address'],
                'position' => $data['staff_position'],
                'education_level' => $data['education_level'],
                'education_levels' => [$data['education_level']],
            ]);
        }

        return [
            'row_number' => $item['row_number'],
            'name' => $data['name'],
            'username' => $data['username'],
            'password' => $data['password'],
            'class_name' => $data['class_name'] ?? null,
            'department_name' => $data['department_name'] ?? null,
            'staff_position' => $data['staff_position'] ?? null,
        ];
    }

    private function bulkImportPayload(BulkRegistrationImport $import): array
    {
        $credentials = [];
        if ($import->status === BulkRegistrationImport::STATUS_COMPLETED && $import->credentials_encrypted) {
            try {
                $credentials = json_decode(Crypt::decryptString($import->credentials_encrypted), true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                $credentials = [];
            }
        }

        return [
            'id' => (int) $import->id,
            'import_type' => $import->import_type,
            'status' => $import->status,
            'total_rows' => (int) $import->total_rows,
            'processed_rows' => (int) $import->processed_rows,
            'imported_rows' => (int) $import->imported_rows,
            'error_message' => $import->error_message,
            'credentials' => $credentials,
        ];
    }
    private function storeBulkPreviewCache(Request $request, string $importType, array $summary, array $previewRows): string
    {
        $userId = (int) $request->user()->id;
        $schoolId = (int) $request->user()->school_id;
        $previewToken = (string) Str::uuid();

        Cache::put(
            $this->bulkPreviewCacheKey($userId, $schoolId, $previewToken),
            [
                'requested_by_user_id' => $userId,
                'school_id' => $schoolId,
                'import_type' => $importType,
                'summary' => $summary,
                'rows' => $previewRows,
            ],
            now()->addMinutes(self::BULK_PREVIEW_CACHE_TTL_MINUTES)
        );

        return $previewToken;
    }

    private function bulkPreviewCacheKey(int $userId, int $schoolId, string $previewToken): string
    {
        return sprintf('bulk-preview:%d:%d:%s', $schoolId, $userId, $previewToken);
    }

    private function buildBulkPreviewResponseData(?string $previewToken, string $importType, array $summary, array $previewRows, int $page): array
    {
        $pagination = $this->buildBulkPreviewPagination(count($previewRows), $page);
        $offset = ($pagination['page'] - 1) * self::BULK_PREVIEW_PAGE_SIZE;

        return [
            'import_type' => $importType,
            'preview_token' => $previewToken,
            'summary' => $summary,
            'pagination' => $pagination,
            'rows' => array_values(array_slice($previewRows, $offset, self::BULK_PREVIEW_PAGE_SIZE)),
        ];
    }

    private function buildBulkPreviewPagination(int $totalRows, int $page): array
    {
        $perPage = self::BULK_PREVIEW_PAGE_SIZE;
        $totalPages = $totalRows > 0 ? (int) ceil($totalRows / $perPage) : 1;
        $currentPage = min(max($page, 1), $totalPages);
        $from = $totalRows === 0 ? 0 : (($currentPage - 1) * $perPage) + 1;
        $to = $totalRows === 0 ? 0 : min($totalRows, $currentPage * $perPage);

        return [
            'page' => $currentPage,
            'per_page' => $perPage,
            'total_rows' => $totalRows,
            'total_pages' => $totalPages,
            'from' => $from,
            'to' => $to,
            'has_prev' => $currentPage > 1,
            'has_next' => $currentPage < $totalPages,
        ];
    }

    private function bulkTemplateDefinition(
        string $importType,
        array $templateLevels,
        array $activeLevels,
        array $exampleClassNames,
        bool $mixedLevelTemplate
    ): array
    {
        $firstLevel = $templateLevels[0] ?? ($activeLevels[0] ?? 'primary');
        $templateLevelForFile = $mixedLevelTemplate
            ? 'all_levels'
            : (preg_replace('/[^a-z0-9_]+/i', '_', $firstLevel) ?: 'level');
        $templateNote = $mixedLevelTemplate
            ? 'You can mix enabled education levels in one file. Each row must use its own exact education_level and class_name/class_id from the current session.'
            : 'Use the exact education_level value shown in this template.';

        if ($importType === 'staff') {
            return [
                'headers' => [
                    'name',
                    'email',
                    'password',
                    'username',
                    'level',
                    'sex',
                    'dob',
                    'address',
                ],
                'examples' => collect($templateLevels)->map(fn (string $level, int $index) => [
                    $index === 0 ? 'Samuel Adeyemi' : 'Teacher ' . ucwords(str_replace('_', ' ', $level)),
                    $index === 0 ? 'samuel.ade@example.com' : 'teacher.' . str_replace('_', '.', $level) . '@example.com',
                    'Pass1234',
                    '',
                    $level,
                    'M',
                    '1990-08-12',
                    '12 School Road',
                ])->values()->all(),
                'filename' => "staff_bulk_template_{$templateLevelForFile}.csv",
            ];
        }

        return [
            'headers' => [
                'name',
                'email',
                'password',
                'username',
                'level',
                'class',
                'department',
                'sex',
                'religion',
                'dob',
                'address',
                'guardian_name',
                'guardian_mobile',
                'guardian_location',
                'guardian_state_of_origin',
                'guardian_occupation',
                'guardian_relationship',
            ],
            'examples' => collect($templateLevels)->map(fn (string $level, int $index) => [
                $index === 0 ? 'Amina Yusuf' : 'Student ' . ucwords(str_replace('_', ' ', $level)),
                $index === 0 ? 'amina@example.com' : 'student.' . str_replace('_', '.', $level) . '@example.com',
                'Pass1234',
                '',
                $level,
                $exampleClassNames[$level] ?? $this->exampleClassNameForLevel(null, $level),
                $level === 'secondary' ? 'Science' : '',
                'F',
                'Religion',
                '2012-01-15',
                '12 School Road',
                'Hafsat Yusuf',
                '08030000000',
                'Lagos',
                'Kano',
                'Trader',
                'mother',
            ])->values()->all(),
            'filename' => "student_bulk_template_{$templateLevelForFile}.csv",
        ];
    }

    private function buildBulkPreviewRow(array $validated, int $rowNumber, string $importType): array
    {
        $row = [
            'row_number' => $rowNumber,
            'status' => $validated['ok'] ? 'valid' : 'invalid',
            'errors' => $validated['errors'],
            'data' => [
                'name' => $validated['data']['name'] ?? null,
                'email' => $validated['data']['email'] ?? null,
                'username' => $validated['data']['username'] ?? null,
                'education_level' => $validated['data']['education_level'] ?? null,
            ],
        ];

        if ($importType === 'student') {
            $row['data']['class_name'] = $validated['data']['class_name'] ?? null;
            $row['data']['department_name'] = $validated['data']['department_name'] ?? null;
        } else {
            $row['data']['staff_position'] = $validated['data']['staff_position'] ?? null;
        }

        return $row;
    }

    private function validateBulkRowSafely(
        string $importType,
        School $school,
        int $schoolId,
        ?AcademicSession $currentSession,
        array $row,
        int $rowNumber,
        array &$usedUsernames,
        array &$usedEmails
    ): array {
        try {
            return $importType === 'student'
                ? $this->validateBulkStudentRow(
                    $school,
                    $schoolId,
                    $currentSession,
                    $row,
                    $usedUsernames,
                    $usedEmails
                )
                : $this->validateBulkStaffRow(
                    $school,
                    $schoolId,
                    $row,
                    $usedUsernames,
                    $usedEmails
                );
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'errors' => [
                    "Row {$rowNumber} could not be checked: " . $this->friendlyBulkExceptionMessage($exception),
                ],
                'data' => [
                    'name' => $this->csvValue($row, ['name', 'full_name', 'student_name', 'staff_name']),
                    'email' => $this->csvValue($row, ['email', 'student_email', 'staff_email']),
                    'username' => $this->csvValue($row, ['username', 'user_name', 'login_username']),
                    'education_level' => $this->normalizeEducationLevel($this->csvValue($row, ['education_level', 'level'])),
                    'class_name' => $this->csvValue($row, ['class_name', 'class']),
                    'department_name' => $this->csvValue($row, ['department_name', 'department']),
                    'staff_position' => $this->csvValue($row, ['staff_position', 'position']),
                ],
            ];
        }
    }

    private function parseBulkCsv(UploadedFile $file, string $importType): array
    {
        $path = $file->getRealPath();
        if (!$path) {
            throw ValidationException::withMessages([
                'csv' => ['Unable to read uploaded CSV file.'],
            ]);
        }

        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw ValidationException::withMessages([
                'csv' => ['Unable to open uploaded CSV file.'],
            ]);
        }

        try {
            $headerRow = fgetcsv($handle);
            if (!is_array($headerRow) || empty($headerRow)) {
                throw ValidationException::withMessages([
                    'csv' => ['CSV must include a header row.'],
                ]);
            }

            $headers = array_map(fn ($value) => $this->normalizeCsvHeader((string) $value), $headerRow);
            $this->validateBulkHeaders($headers, $importType);

            $rows = [];
            while (($values = fgetcsv($handle)) !== false) {
                if ($values === [null] || empty($values)) {
                    continue;
                }

                $values = array_pad($values, count($headers), null);
                $values = array_slice($values, 0, count($headers));
                $row = array_combine($headers, $values);
                if (!$row) {
                    continue;
                }

                $nonEmpty = collect($row)->contains(fn ($value) => trim((string) $value) !== '');
                if (!$nonEmpty) {
                    continue;
                }

                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }

        return [
            'headers' => $headers,
            'rows' => $rows,
        ];
    }

    private function validateBulkHeaders(array $headers, string $importType): void
    {
        if (!$this->csvHasHeader($headers, ['name', 'full_name', 'student_name', 'staff_name'])) {
            throw ValidationException::withMessages([
                'csv' => ['CSV header must include "name".'],
            ]);
        }

        if (!$this->csvHasHeader($headers, ['password', 'passcode'])) {
            throw ValidationException::withMessages([
                'csv' => ['CSV header must include "password".'],
            ]);
        }

        if ($importType === 'student') {
            if (
                !$this->csvHasHeader($headers, ['class_name', 'class']) &&
                !$this->csvHasHeader($headers, ['class_id'])
            ) {
                throw ValidationException::withMessages([
                    'csv' => ['Student CSV header must include "class_name" or "class_id".'],
                ]);
            }

            return;
        }

        if (!$this->csvHasHeader($headers, ['email', 'staff_email'])) {
            throw ValidationException::withMessages([
                'csv' => ['Staff CSV header must include "email".'],
            ]);
        }
    }

    private function validateBulkStudentRow(
        School $school,
        int $schoolId,
        ?AcademicSession $currentSession,
        array $row,
        array &$usedUsernames,
        array &$usedEmails
    ): array {
        $errors = [];

        $name = $this->csvValue($row, ['name', 'full_name', 'student_name']);
        if (!$name) {
            $errors[] = 'Name is required.';
        }

        $password = $this->csvValue($row, ['password', 'passcode']);
        if (!$password) {
            $errors[] = 'Password is required.';
        } elseif (mb_strlen($password) < 6) {
            $errors[] = 'Password must be at least 6 characters.';
        }

        $email = $this->csvValue($row, ['email', 'student_email']);
        $normalizedEmail = null;
        if ($email !== null) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Email format is invalid.';
            } else {
                $normalizedEmail = strtolower($email);
                if (in_array($normalizedEmail, $usedEmails, true)) {
                    $errors[] = 'Email is duplicated in CSV.';
                } elseif (
                    User::query()
                        ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
                        ->exists()
                ) {
                    $errors[] = 'Email already exists.';
                }
            }
        }

        if (!$currentSession) {
            $errors[] = 'No current academic session is configured.';
        }

        $educationLevel = $this->normalizeEducationLevel($this->csvValue($row, ['education_level', 'level']));
        $educationLevelInvalid = $educationLevel !== null && !$this->isValidEducationLevel($schoolId, $educationLevel);
        if ($educationLevelInvalid) {
            $errors[] = $this->invalidEducationLevelMessage($school, $educationLevel);
        }

        $classIdInput = $this->csvValue($row, ['class_id']);
        $classNameInput = $this->csvValue($row, ['class_name', 'class']);

        $class = null;
        if ($currentSession) {
            $classQuery = SchoolClass::query()
                ->where('school_id', $schoolId)
                ->where('academic_session_id', (int) $currentSession->id);
            $this->onlyTemplateActive($classQuery, 'classes');

            if ($classIdInput !== null) {
                if (!ctype_digit($classIdInput)) {
                    $errors[] = 'Class ID must be numeric.';
                } else {
                    $class = (clone $classQuery)
                        ->where('id', (int) $classIdInput)
                        ->first();
                }
            } elseif ($classNameInput !== null) {
                $classLookupQuery = clone $classQuery;
                if ($educationLevel !== null && !$educationLevelInvalid) {
                    $classLookupQuery->whereRaw('LOWER(level) = ?', [$educationLevel]);
                }

                $class = $classLookupQuery
                    ->whereRaw('LOWER(name) = ?', [strtolower($classNameInput)])
                    ->first();
            } else {
                $errors[] = 'Class is required (class_name or class_id).';
            }

            if (!$class && ($classIdInput !== null || $classNameInput !== null)) {
                $availableClasses = $currentSession
                    ? $this->availableClassNamesForSession($schoolId, (int) $currentSession->id)
                    : [];
                $classInput = $classNameInput ?? $classIdInput ?? '';
                $errors[] = 'Class "' . $classInput . '" was not found in current session '
                    . '"' . ($currentSession?->session_name ?? $currentSession?->academic_year ?? 'selected session') . '". '
                    . 'Check the spelling/capitalization.'
                    . (!empty($availableClasses) ? ' Available classes: ' . $this->formatBulkList($availableClasses) . '.' : '');
            }
        }

        $departmentId = null;
        $departmentName = null;
        $sessionTermIds = [];

        if ($class) {
            $classLevel = $this->normalizeEducationLevel((string) $class->level);
            if ($educationLevel !== null && $educationLevel !== $classLevel) {
                $errors[] = 'Education level "' . $educationLevel . '" does not match selected class level "'
                    . $classLevel . '". Use the level that belongs to the class, or leave education_level blank.';
            }
            $educationLevel = $classLevel;

            if (!$educationLevelInvalid && !$this->isValidEducationLevel($schoolId, $educationLevel)) {
                $errors[] = $this->invalidEducationLevelMessage($school, $educationLevel);
            }

            $sessionTermIds = Term::query()
                ->where('school_id', $schoolId)
                ->where('academic_session_id', (int) $class->academic_session_id)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
            if (empty($sessionTermIds)) {
                $errors[] = 'No terms found for selected class session.';
            }

            $classDepartments = $this->loadTemplateScopedClassDepartments($schoolId, $class);

            $departmentIdInput = $this->csvValue($row, ['department_id']);
            $departmentNameInput = $this->csvValue($row, ['department_name', 'department']);

            if ($classDepartments->isNotEmpty()) {
                if ($departmentIdInput !== null) {
                    if (!ctype_digit($departmentIdInput)) {
                        $errors[] = 'Department ID must be numeric.';
                    } else {
                        $resolved = $classDepartments->first(
                            fn ($department) => (int) $department->id === (int) $departmentIdInput
                        );
                        if (!$resolved) {
                            $errors[] = 'Department ID is invalid for selected class.';
                        } else {
                            $departmentId = (int) $resolved->id;
                            $departmentName = (string) $resolved->name;
                        }
                    }
                } elseif ($departmentNameInput !== null) {
                    $resolved = $classDepartments->first(
                        fn ($department) => strtolower((string) $department->name) === strtolower($departmentNameInput)
                    );
                    if (!$resolved) {
                        $errors[] = 'Department "' . $departmentNameInput . '" is invalid for selected class "'
                            . $class->name . '". Available departments: '
                            . $this->formatBulkList($classDepartments->pluck('name')->all()) . '.';
                    } else {
                        $departmentId = (int) $resolved->id;
                        $departmentName = (string) $resolved->name;
                    }
                } else {
                    $errors[] = 'Department is required for selected class.';
                }
            } elseif ($departmentIdInput !== null || $departmentNameInput !== null) {
                $errors[] = 'Selected class has no departments configured.';
            }
        }

        $username = $this->csvValue($row, ['username', 'user_name', 'login_username']);
        if ($username !== null) {
            if (!preg_match('/^[A-Za-z0-9._-]+$/', $username)) {
                $errors[] = 'Username may only contain letters, numbers, dot, underscore, and hyphen.';
            } else {
                $normalizedUsername = strtolower($username);
                if (in_array($normalizedUsername, $usedUsernames, true)) {
                    $errors[] = 'Username is duplicated in CSV.';
                } elseif (
                    User::query()
                        ->whereRaw('LOWER(username) = ?', [$normalizedUsername])
                        ->exists()
                ) {
                    $errors[] = 'Username already exists.';
                }
            }
        } elseif ($name) {
            $username = $this->generateBulkUsername($school, $name, $usedUsernames);
        }

        $sex = $this->csvValue($row, ['sex', 'gender']);
        if ($sex !== null) {
            $sexKey = strtolower($sex);
            if (in_array($sexKey, ['m', 'male'], true)) {
                $sex = 'M';
            } elseif (in_array($sexKey, ['f', 'female'], true)) {
                $sex = 'F';
            } else {
                $errors[] = 'Sex must be M, F, male, or female.';
            }
        }

        $dob = $this->csvValue($row, ['dob', 'date_of_birth', 'dob_yyyy_mm_dd']);
        if ($dob !== null) {
            $timestamp = strtotime($dob);
            if ($timestamp === false) {
                $errors[] = 'Date of birth is invalid.';
            } else {
                $dob = date('Y-m-d', $timestamp);
            }
        }

        $data = [
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'username' => $username,
            'education_level' => $educationLevel,
            'class_id' => $class ? (int) $class->id : null,
            'class_name' => $class ? (string) $class->name : null,
            'department_id' => $departmentId,
            'department_name' => $departmentName,
            'session_term_ids' => $sessionTermIds,
            'sex' => $sex,
            'religion' => $this->csvValue($row, ['religion']),
            'dob' => $dob,
            'address' => $this->csvValue($row, ['address']),
            'guardian_name' => $this->csvValue($row, ['guardian_name']),
            'guardian_email' => $this->csvValue($row, ['guardian_email']),
            'guardian_mobile' => $this->csvValue($row, ['guardian_mobile', 'guardian_phone']),
            'guardian_location' => $this->csvValue($row, ['guardian_location']),
            'guardian_state_of_origin' => $this->csvValue($row, ['guardian_state_of_origin']),
            'guardian_occupation' => $this->csvValue($row, ['guardian_occupation']),
            'guardian_relationship' => $this->csvValue($row, ['guardian_relationship']),
        ];

        $ok = empty($errors);
        if ($ok) {
            if ($username !== null) {
                $usedUsernames[] = strtolower($username);
            }
            if ($normalizedEmail !== null) {
                $usedEmails[] = $normalizedEmail;
            }
        }

        return [
            'ok' => $ok,
            'errors' => $errors,
            'data' => $data,
        ];
    }

    private function validateBulkStaffRow(
        School $school,
        int $schoolId,
        array $row,
        array &$usedUsernames,
        array &$usedEmails
    ): array {
        $errors = [];

        $name = $this->csvValue($row, ['name', 'full_name', 'staff_name']);
        if (!$name) {
            $errors[] = 'Name is required.';
        }

        $password = $this->csvValue($row, ['password', 'passcode']);
        if (!$password) {
            $errors[] = 'Password is required.';
        } elseif (mb_strlen($password) < 6) {
            $errors[] = 'Password must be at least 6 characters.';
        }

        $email = $this->csvValue($row, ['email', 'staff_email']);
        $normalizedEmail = null;
        if ($email === null) {
            $errors[] = 'Email is required for staff.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Email format is invalid.';
        } else {
            $normalizedEmail = strtolower($email);
            if (in_array($normalizedEmail, $usedEmails, true)) {
                $errors[] = 'Email is duplicated in CSV.';
            } elseif (
                User::query()
                    ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
                    ->exists()
            ) {
                $errors[] = 'Email already exists.';
            }
        }

        $educationLevel = $this->normalizeEducationLevel($this->csvValue($row, ['education_level', 'level']));
        if ($educationLevel !== null && !$this->isValidEducationLevel($schoolId, $educationLevel)) {
            $errors[] = $this->invalidEducationLevelMessage($school, $educationLevel);
        }

        $username = $this->csvValue($row, ['username', 'user_name', 'login_username']);
        if ($username !== null) {
            if (!preg_match('/^[A-Za-z0-9._-]+$/', $username)) {
                $errors[] = 'Username may only contain letters, numbers, dot, underscore, and hyphen.';
            } else {
                $normalizedUsername = strtolower($username);
                if (in_array($normalizedUsername, $usedUsernames, true)) {
                    $errors[] = 'Username is duplicated in CSV.';
                } elseif (
                    User::query()
                        ->whereRaw('LOWER(username) = ?', [$normalizedUsername])
                        ->exists()
                ) {
                    $errors[] = 'Username already exists.';
                }
            }
        } elseif ($name) {
            $username = $this->generateBulkUsername($school, $name, $usedUsernames);
        }

        $sex = $this->csvValue($row, ['sex', 'gender']);
        if ($sex === null) {
            $errors[] = 'Sex is required for staff.';
        } else {
            $sexKey = strtolower($sex);
            if (in_array($sexKey, ['m', 'male'], true)) {
                $sex = 'M';
            } elseif (in_array($sexKey, ['f', 'female'], true)) {
                $sex = 'F';
            } else {
                $errors[] = 'Sex must be M, F, male, or female.';
            }
        }

        $dob = $this->csvValue($row, ['dob', 'date_of_birth', 'dob_yyyy_mm_dd']);
        if ($dob === null) {
            $errors[] = 'Date of birth is required for staff.';
        } else {
            $timestamp = strtotime($dob);
            if ($timestamp === false) {
                $errors[] = 'Date of birth is invalid.';
            } else {
                $dob = date('Y-m-d', $timestamp);
            }
        }

        $data = [
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'username' => $username,
            'education_level' => $educationLevel,
            'sex' => $sex,
            'dob' => $dob,
            'address' => $this->csvValue($row, ['address']),
            'staff_position' => $this->csvValue($row, ['staff_position', 'position']),
        ];

        $ok = empty($errors);
        if ($ok) {
            if ($username !== null) {
                $usedUsernames[] = strtolower($username);
            }
            if ($normalizedEmail !== null) {
                $usedEmails[] = $normalizedEmail;
            }
        }

        return [
            'ok' => $ok,
            'errors' => $errors,
            'data' => $data,
        ];
    }

    private function normalizeCsvHeader(string $header): string
    {
        $header = preg_replace('/^\xEF\xBB\xBF/', '', $header);
        $header = strtolower(trim($header));
        $header = preg_replace('/[^a-z0-9]+/i', '_', $header);
        return trim((string) $header, '_');
    }

    private function csvHasHeader(array $headers, array $accepted): bool
    {
        foreach ($accepted as $key) {
            if (in_array($key, $headers, true)) {
                return true;
            }
        }

        return false;
    }

    private function csvValue(array $row, array $accepted): ?string
    {
        foreach ($accepted as $key) {
            if (!array_key_exists($key, $row)) {
                continue;
            }

            $value = trim((string) $row[$key]);
            if ($value === '') {
                continue;
            }

            return $value;
        }

        return null;
    }

    private function generateBulkUsername(School $_school, string $name, array $usedUsernames): string
    {
        $base = $this->usernameBaseFromName($name);

        return $this->generateUniqueUsernameCandidate(
            $base,
            fn (string $candidate) => $this->bulkUsernameTaken($candidate, $usedUsernames)
        );
    }

    private function bulkUsernameTaken(string $username, array $usedUsernames): bool
    {
        $normalized = strtolower($username);
        if (in_array($normalized, $usedUsernames, true)) {
            return true;
        }

        return User::query()
            ->whereRaw('LOWER(username) = ?', [$normalized])
            ->exists();
    }

    private function createRegisteredUser(
        Request $request,
        int $schoolId,
        string $username,
        ?string $educationLevel
    ): array {
        $studentPlacement = null;
        if ($request->input('role') === 'student') {
            $studentPlacement = $this->resolveStudentPlacement(
                $schoolId,
                (int) $request->input('class_id'),
                $request->filled('department_id') ? (int) $request->input('department_id') : null,
                $educationLevel
            );

            if ($educationLevel === null) {
                $educationLevel = strtolower(trim((string) $studentPlacement['class']->level));
            }
        }

        if ($educationLevel !== null && !$this->isValidEducationLevel($schoolId, $educationLevel)) {
            throw ValidationException::withMessages([
                'education_level' => ['Invalid education level selected.'],
            ]);
        }

        $photoPath = null;
        if ($request->hasFile('photo')) {
            $dir = "schools/{$schoolId}/profiles";
            $ext = $request->file('photo')->getClientOriginalExtension();
            $filename = $username . '.' . $ext;
            $photoPath = $request->file('photo')->storeAs($dir, $filename, 'public');
        }

        try {
            DB::transaction(function () use (
                $request,
                $schoolId,
                $username,
                $educationLevel,
                $photoPath,
                $studentPlacement
            ) {
                $user = User::create([
                    'school_id' => $schoolId,
                    'name' => $request->input('name'),
                    'username' => $username,
                    'email' => $request->input('email'),
                    'photo_path' => $photoPath,
                    'password' => Hash::make((string) $request->input('password')),
                    'role' => $request->input('role'),
                ]);

                UserCredentialStore::sync(
                    $user,
                    (string) $request->input('password'),
                    (int) $request->user()->id
                );

                if ($request->input('role') === 'student') {
                    $studentPayload = [
                        'user_id' => $user->id,
                        'school_id' => $schoolId,
                        'sex' => $request->input('sex'),
                        'religion' => $request->input('religion'),
                        'dob' => $request->input('dob'),
                        'address' => $request->input('address'),
                        'photo_path' => $photoPath,
                    ];
                    if (Schema::hasColumn('students', 'education_level')) {
                        $studentPayload['education_level'] = $educationLevel;
                    }
                    if (Schema::hasColumn('students', 'first_registered_term_id') && $studentPlacement) {
                        $studentPayload['first_registered_term_id'] = $this->resolveCurrentSessionTermId(
                            $schoolId,
                            (int) $studentPlacement['class']->academic_session_id
                        );
                    }

                    $student = Student::create($studentPayload);
                    if ($studentPlacement) {
                        $this->enrollStudentInClassSession(
                            $schoolId,
                            $student,
                            $studentPlacement['class'],
                            $studentPlacement['session_term_ids'],
                            $studentPlacement['department_id']
                        );
                    }
                } else {
                    Staff::create([
                        'user_id' => $user->id,
                        'school_id' => $schoolId,
                        'sex' => $request->input('sex') ?? null,
                        'dob' => $request->input('dob') ?? null,
                        'address' => $request->input('address') ?? null,
                        'position' => $request->input('staff_position') ?? null,
                        'education_level' => $educationLevel,
                        'education_levels' => [$educationLevel],
                        'photo_path' => $photoPath,
                    ]);
                }

                if ($request->filled('guardian_name')) {
                    Guardian::create([
                        'school_id' => $schoolId,
                        'user_id' => $user->id,
                        'name' => $request->input('guardian_name'),
                        'email' => $request->input('guardian_email'),
                        'mobile' => $request->input('guardian_mobile'),
                        'location' => $request->input('guardian_location'),
                        'state_of_origin' => $request->input('guardian_state_of_origin'),
                        'occupation' => $request->input('guardian_occupation'),
                        'relationship' => $request->input('guardian_relationship'),
                    ]);
                }
            });
        } catch (\Throwable $exception) {
            if ($photoPath && Storage::disk('public')->exists($photoPath)) {
                Storage::disk('public')->delete($photoPath);
            }
            throw $exception;
        }

        return [
            'username' => $username,
            'photo_path' => $photoPath,
        ];
    }

    private function resolveStudentPlacement(
        int $schoolId,
        int $classId,
        ?int $departmentId,
        ?string $educationLevel
    ): array {
        $classQuery = SchoolClass::query()
            ->where('school_id', $schoolId)
            ->where('id', $classId);

        $class = $this->onlyTemplateActive($classQuery, 'classes')
            ->first();

        if (!$class) {
            throw ValidationException::withMessages([
                'class_id' => ['Invalid class selected.'],
            ]);
        }

        $classLevel = strtolower(trim((string) $class->level));
        if ($educationLevel !== null && $educationLevel !== $classLevel) {
            throw ValidationException::withMessages([
                'class_id' => ['Selected class does not match the chosen education level.'],
            ]);
        }

        $sessionTermIds = Term::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $class->academic_session_id)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if (empty($sessionTermIds)) {
            throw ValidationException::withMessages([
                'class_id' => ['No terms found for the selected class session.'],
            ]);
        }

        $classDepartments = $this->loadTemplateScopedClassDepartments($schoolId, $class);

        $resolvedDepartmentId = null;
        if ($classDepartments->isNotEmpty()) {
            if (!$departmentId) {
                throw ValidationException::withMessages([
                    'department_id' => ['Select department for the selected class.'],
                ]);
            }

            $departmentExists = $classDepartments
                ->pluck('id')
                ->contains((int) $departmentId);

            if (!$departmentExists) {
                throw ValidationException::withMessages([
                    'department_id' => ['Invalid department selected for this class.'],
                ]);
            }

            $resolvedDepartmentId = (int) $departmentId;
        } elseif ($departmentId) {
            throw ValidationException::withMessages([
                'department_id' => ['Selected class has no departments configured.'],
            ]);
        }

        return [
            'class' => $class,
            'department_id' => $resolvedDepartmentId,
            'session_term_ids' => $sessionTermIds,
        ];
    }

    private function enrollStudentInClassSession(
        int $schoolId,
        Student $student,
        SchoolClass $class,
        array $sessionTermIds,
        ?int $departmentId
    ): void {
        $currentSessionTermId = $this->resolveCurrentSessionTermId($schoolId, (int) $class->academic_session_id);
        if ($currentSessionTermId) {
            $existingClassId = $this->resolveCurrentTermEnrollmentClassId(
                $schoolId,
                (int) $student->id,
                (int) $currentSessionTermId
            );

            if ($existingClassId && (int) $existingClassId !== (int) $class->id) {
                throw ValidationException::withMessages([
                    'class_id' => ['Student already has a class in the current term/session.'],
                ]);
            }
        }

        DB::table('class_students')->updateOrInsert([
            'school_id' => $schoolId,
            'academic_session_id' => $class->academic_session_id,
            'class_id' => $class->id,
            'student_id' => $student->id,
        ], [
            'updated_at' => now(),
            'created_at' => now(),
        ]);

        foreach ($sessionTermIds as $termId) {
            $where = [
                'student_id' => $student->id,
                'class_id' => $class->id,
                'term_id' => (int) $termId,
            ];

            if (Schema::hasColumn('enrollments', 'school_id')) {
                $where['school_id'] = $schoolId;
            }

            $exists = Enrollment::query()->where($where)->exists();
            if ($exists) {
                Enrollment::query()->where($where)->update([
                    'department_id' => $departmentId,
                    'updated_at' => now(),
                ]);
                continue;
            }

            Enrollment::create([
                ...$where,
                'department_id' => $departmentId,
            ]);
        }
    }

    private function resolveCurrentSessionTermId(int $schoolId, int $academicSessionId): ?int
    {
        $isCurrentSession = AcademicSession::query()
            ->where('school_id', $schoolId)
            ->where('id', $academicSessionId)
            ->where('status', 'current')
            ->exists();

        if (!$isCurrentSession) {
            return null;
        }

        $termQuery = Term::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $academicSessionId);

        if (Schema::hasColumn('terms', 'is_current')) {
            $current = (clone $termQuery)->where('is_current', true)->value('id');
            if ($current) {
                return (int) $current;
            }
        }

        $fallback = (clone $termQuery)->orderBy('id')->value('id');
        return $fallback ? (int) $fallback : null;
    }

    private function resolveCurrentTermEnrollmentClassId(int $schoolId, int $studentId, int $termId): ?int
    {
        $query = Enrollment::query()
            ->where('student_id', $studentId)
            ->where('term_id', $termId)
            ->orderByDesc('id');

        if (Schema::hasColumn('enrollments', 'school_id')) {
            $query->where('school_id', $schoolId);
        }

        $classId = $query->value('class_id');
        return $classId ? (int) $classId : null;
    }

    private function loadTemplateScopedClassDepartments(int $schoolId, SchoolClass $class)
    {
        $templateNames = $this->syncClassDepartmentsFromTemplates($schoolId, $class);
        $allowedNames = collect($templateNames)
            ->map(fn ($name) => strtolower(trim((string) $name)))
            ->filter(fn ($name) => $name !== '')
            ->unique()
            ->values()
            ->all();

        if (empty($allowedNames)) {
            return collect();
        }

        $departmentsQuery = ClassDepartment::query()
            ->where('school_id', $schoolId)
            ->where('class_id', $class->id);
        $this->onlyTemplateActive($departmentsQuery, 'class_departments');

        return $departmentsQuery
            ->orderBy('name')
            ->get(['id', 'name'])
            ->filter(fn ($department) => in_array(
                strtolower(trim((string) $department->name)),
                $allowedNames,
                true
            ))
            ->values();
    }

    private function syncClassDepartmentsFromTemplates(int $schoolId, SchoolClass $class): array
    {
        $school = School::query()
            ->where('id', $schoolId)
            ->first(['id', 'class_templates', 'department_templates']);

        if (!$school) {
            return [];
        }

        $templateNames = DepartmentTemplateSync::classTemplateNamesForClass(
            $school->department_templates ?? [],
            ClassTemplateSchema::normalize($school->class_templates),
            (string) $class->level,
            (string) $class->name
        );

        foreach ($templateNames as $name) {
            $departmentName = trim((string) $name);
            if ($departmentName === '') {
                continue;
            }
            $department = ClassDepartment::firstOrCreate([
                'school_id' => $schoolId,
                'class_id' => $class->id,
                'name' => $departmentName,
            ]);
            $this->setModelTemplateActive($department, 'class_departments', true);
            $department->save();
        }

        return $templateNames;
    }

    private function duplicateFullNameWarning(int $schoolId, string $fullName, string $role): ?string
    {
        $normalizedName = strtolower(trim(preg_replace('/\s+/', ' ', $fullName) ?? ''));
        if ($normalizedName === '' || !in_array($role, ['student', 'staff'], true)) {
            return null;
        }

        $existing = User::query()
            ->where('school_id', $schoolId)
            ->where('role', $role)
            ->whereRaw("LOWER(TRIM(name)) = ?", [$normalizedName])
            ->first(['name', 'username', 'email']);

        if (!$existing) {
            return null;
        }

        return sprintf(
            'Warning: a %s with the same full name already exists (%s%s). This registration was saved because matching names can belong to different people.',
            $role,
            $existing->username ? 'username: ' . $existing->username : 'existing record',
            $existing->email ? ', email: ' . $existing->email : ''
        );
    }

    private function generateUsername(School $_school, string $fullName): string
    {
        $base = $this->usernameBaseFromName($fullName);

        return $this->generateUniqueUsernameCandidate(
            $base,
            fn (string $candidate) => User::query()
                ->whereRaw('LOWER(username) = ?', [strtolower($candidate)])
                ->exists()
        );
    }

    private function usernameBaseFromName(string $fullName): string
    {
        $lettersOnly = strtoupper(preg_replace('/[^a-z]+/i', '', $fullName) ?? '');
        $base = substr($lettersOnly, 0, 3);

        if ($base === '') {
            $base = 'USR';
        }

        return $base;
    }

    private function generateUniqueUsernameCandidate(string $base, callable $isTaken): string
    {
        $base = trim(strtoupper($base));
        if ($base === '') {
            $base = 'USR';
        }

        for ($attempt = 0; $attempt < 600; $attempt++) {
            $candidate = $base . $this->randomDigits(4);
            if (!$isTaken($candidate)) {
                return $candidate;
            }
        }

        $counter = 0;
        do {
            $candidate = $base . str_pad((string) $counter, 4, '0', STR_PAD_LEFT);
            $counter++;
        } while ($isTaken($candidate));

        return $candidate;
    }

    private function randomDigits(int $digits): string
    {
        $digits = max(1, $digits);
        $max = (10 ** $digits) - 1;

        return str_pad((string) random_int(0, $max), $digits, '0', STR_PAD_LEFT);
    }

    private function normalizeEducationLevel(?string $value): ?string
    {
        $normalized = strtolower(trim((string) $value));
        $normalized = preg_replace('/[^a-z0-9]+/', '_', $normalized) ?: '';
        $normalized = trim($normalized, '_');
        return $normalized !== '' ? $normalized : null;
    }

    private function invalidEducationLevelMessage(?School $school, ?string $level): string
    {
        $accepted = $this->activeEducationLevelKeys($school);
        $message = 'Education level "' . ($level ?: 'blank') . '" is invalid or misspelled.';

        if (!empty($accepted)) {
            $message .= ' Use one of: ' . $this->formatBulkList($accepted) . '.';
        }

        return $message;
    }

    private function activeEducationLevelKeys(?School $school): array
    {
        if (!$school) {
            return [];
        }

        return ClassTemplateSchema::activeLevelKeys(
            ClassTemplateSchema::normalize($school->class_templates)
        );
    }

    private function availableClassNamesForSession(int $schoolId, int $sessionId): array
    {
        $query = SchoolClass::query()
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $sessionId)
            ->orderBy('level')
            ->orderBy('name');

        return $this->onlyTemplateActive($query, 'classes')
            ->pluck('name')
            ->map(fn ($name) => (string) $name)
            ->values()
            ->all();
    }

    private function formatBulkList(array $items, int $limit = 12): string
    {
        $values = collect($items)
            ->map(fn ($item) => trim((string) $item))
            ->filter()
            ->unique(fn ($item) => strtolower($item))
            ->values();

        $shown = $values->take($limit)->all();
        $suffix = $values->count() > $limit ? ', and ' . ($values->count() - $limit) . ' more' : '';

        return implode(', ', $shown) . $suffix;
    }

    private function friendlyBulkExceptionMessage(Throwable $exception): string
    {
        if ($exception instanceof ValidationException) {
            $first = collect($exception->errors())->flatten()->first();
            if ($first) {
                return (string) $first;
            }
        }

        $message = $exception->getMessage();
        $lowerMessage = strtolower($message);

        if (str_contains($lowerMessage, 'duplicate') || str_contains($lowerMessage, 'integrity constraint')) {
            if (str_contains($lowerMessage, 'email')) {
                return 'Email already exists. Change the email in this row and try again.';
            }
            if (str_contains($lowerMessage, 'username')) {
                return 'Username already exists. Change the username in this row and try again.';
            }

            return 'Duplicate value found. Check username, email, admission number, or other unique fields in this row.';
        }

        if (str_contains($lowerMessage, 'no query results')) {
            return 'A referenced record was not found. Check class, department, session, or term spelling in this row.';
        }

        if (str_contains($lowerMessage, 'foreign key')) {
            return 'A related record is missing. Check class, department, session, or term values in this row.';
        }

        return 'Unable to process this row. Check spelling, required fields, and duplicate username/email. Technical detail: '
            . Str::limit($message, 180);
    }

    private function exampleClassNameForLevel(?School $school, string $level): string
    {
        $level = $this->normalizeEducationLevel($level) ?: 'primary';

        if ($school) {
            $currentSessionId = AcademicSession::query()
                ->where('school_id', (int) $school->id)
                ->where('status', 'current')
                ->value('id');

            if ($currentSessionId) {
                $currentClassQuery = SchoolClass::query()
                    ->where('school_id', (int) $school->id)
                    ->where('academic_session_id', (int) $currentSessionId)
                    ->whereRaw('LOWER(level) = ?', [$level])
                    ->orderBy('id');

                $currentClassName = $this->onlyTemplateActive($currentClassQuery, 'classes')
                    ->value('name');

                if ($currentClassName) {
                    return (string) $currentClassName;
                }
            }

            $templates = ClassTemplateSchema::normalize($school->class_templates);
            foreach ($templates as $section) {
                if (($section['key'] ?? null) !== $level) {
                    continue;
                }

                $classNames = ClassTemplateSchema::activeClassNames($section);
                if (!empty($classNames)) {
                    return (string) $classNames[0];
                }
            }
        }

        return match ($level) {
            'creche' => 'Creche 1',
            'pre_nursery' => 'Pre Nursery 1',
            'nursery' => 'Nursery 1',
            'secondary' => 'SS 1',
            default => 'Primary 1',
        };
    }

    private function isValidEducationLevel(int $schoolId, string $level): bool
    {
        $normalizedLevel = $this->normalizeEducationLevel($level);
        if (!$normalizedLevel) {
            return false;
        }

        $existsQuery = SchoolClass::query()
            ->where('school_id', $schoolId)
            ->whereRaw('LOWER(level) = ?', [$normalizedLevel]);

        $existsInClasses = $this->onlyTemplateActive($existsQuery, 'classes')
            ->exists();
        if ($existsInClasses) {
            return true;
        }

        $school = School::query()->find($schoolId);
        if (!$school) {
            return false;
        }

        $activeTemplateLevels = ClassTemplateSchema::activeLevelKeys(
            ClassTemplateSchema::normalize($school->class_templates)
        );

        return in_array($normalizedLevel, $activeTemplateLevels, true);
    }

    private function storageUrl(?string $path): ?string
    {
        if (!$path) {
            return null;
        }

        $relativeOrAbsolute = Storage::disk('public')->url($path);
        return str_starts_with($relativeOrAbsolute, 'http://')
            || str_starts_with($relativeOrAbsolute, 'https://')
            ? $relativeOrAbsolute
            : url($relativeOrAbsolute);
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

    private function setModelTemplateActive(object $model, string $table, bool $active): void
    {
        if (Schema::hasColumn($table, 'is_template_active')) {
            $model->is_template_active = $active;
        }
    }
}
