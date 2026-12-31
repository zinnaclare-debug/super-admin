<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateQuestionBankQuestionsJob;
use App\Models\AcademicSession;
use App\Models\Term;
use App\Models\QuestionBankGenerationJob;
use App\Models\QuestionBankQuestion;
use App\Models\Subject;
use App\Models\TermSubject;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

class QuestionBankController extends Controller
{
  private function questionKey(array $q): string
  {
    $text = strtolower(trim((string)($q['question_text'] ?? '')));
    $text = preg_replace('/\(\s*#?\d+\s*\)\s*$/', '', $text) ?? $text;
    $text = preg_replace('/#\d+\s*$/', '', $text) ?? $text;
    $normalized = preg_replace('/\s+/', ' ', $text) ?? '';

    return trim((string)$normalized);
  }

  private function uniqueQuestions(array $rows): array
  {
    $seen = [];
    $unique = [];
    foreach ($rows as $q) {
      $row = (array)$q;
      $key = $this->questionKey($row);
      if ($key === '' || isset($seen[$key])) {
        continue;
      }
      $seen[$key] = true;
      $unique[] = $row;
    }
    return $unique;
  }

  private function withUniqueFallbackFill(array $rows, string $subjectName, string $prompt, int $count): array
  {
    $unique = $this->uniqueQuestions($rows);
    if (count($unique) >= $count) {
      return array_slice($unique, 0, $count);
    }

    $needed = $count - count($unique);
    $pool = $this->buildFallbackQuestions($subjectName, $prompt, max($count * 2, $needed + 2));
    $merged = $this->uniqueQuestions(array_merge($unique, $pool));

    return array_slice($merged, 0, $count);
  }

  private function extractPromptTopic(string $prompt, string $subjectName): string
  {
    $clean = trim((string) (preg_replace('/\s+/', ' ', strip_tags($prompt)) ?? ''));
    $clean = preg_replace('/^(what\s+is|define|explain|describe|discuss|write\s+about)\s+/i', '', $clean) ?? $clean;
    $clean = preg_replace('/[?.!]+$/', '', $clean) ?? $clean;

    $words = preg_split('/\s+/', $clean) ?: [];
    $topic = trim(implode(' ', array_slice($words, 0, 8)));

    if ($topic !== '') {
      return $topic;
    }

    return trim($subjectName) !== '' ? trim($subjectName) : 'this topic';
  }

  private function buildFallbackMcq(
    string $questionText,
    string $correctOptionText,
    array $wrongPool,
    string $explanation,
    int $index
  ): array {
    $correct = trim($correctOptionText);
    if ($correct === '') {
      $correct = 'Correct option';
    }

    $wrong = [];
    $wrongSeen = [];
    foreach ($wrongPool as $item) {
      $candidate = trim((string)$item);
      $key = strtolower($candidate);
      if ($candidate === '' || strcasecmp($candidate, $correct) === 0 || isset($wrongSeen[$key])) {
        continue;
      }
      $wrongSeen[$key] = true;
      $wrong[] = $candidate;
      if (count($wrong) >= 3) {
        break;
      }
    }

    $fallbackWrong = [
      'It is based on guessing without understanding.',
      'It avoids practice and ignores feedback.',
      'It relies only on unrelated facts.',
    ];
    foreach ($fallbackWrong as $item) {
      if (count($wrong) >= 3) {
        break;
      }
      if (strcasecmp($item, $correct) !== 0 && !in_array(strtolower($item), array_map('strtolower', $wrong), true)) {
        $wrong[] = $item;
      }
    }

    $options = array_merge([$correct], array_slice($wrong, 0, 3));
    while (count($options) < 4) {
      $options[] = 'None of the above';
    }

    $shift = $index % 4;
    $rotated = array_merge(array_slice($options, $shift), array_slice($options, 0, $shift));
    $letters = ['A', 'B', 'C', 'D'];
    $correctIndex = 0;
    foreach ($rotated as $i => $opt) {
      if ($opt === $correct) {
        $correctIndex = $i;
        break;
      }
    }

    return [
      'question_text' => trim($questionText),
      'option_a' => $rotated[0],
      'option_b' => $rotated[1],
      'option_c' => $rotated[2],
      'option_d' => $rotated[3],
      'correct_option' => $letters[$correctIndex] ?? 'A',
      'explanation' => trim($explanation),
      'source_type' => 'ai',
    ];
  }

  private function buildBiologyFallbackQuestions(string $topic, int $count): array
  {
    $topicKey = strtolower($topic);
    $templates = [];

    if (str_contains($topicKey, 'brain')) {
      $templates = [
        [
          'Which part of the brain controls balance and coordination of voluntary movement?',
          'Cerebellum',
          ['Cerebrum', 'Medulla oblongata', 'Hypothalamus'],
          'The cerebellum coordinates balance, posture, and smooth movement.',
        ],
        [
          'Which part of the brain is mainly responsible for thinking, memory, learning, and voluntary actions?',
          'Cerebrum',
          ['Cerebellum', 'Spinal cord', 'Medulla oblongata'],
          'The cerebrum handles higher mental activities and voluntary actions.',
        ],
        [
          'The medulla oblongata controls which of the following activities?',
          'Breathing and heartbeat',
          ['Bone growth', 'Food digestion in the stomach', 'Blood filtration'],
          'The medulla controls involuntary activities such as breathing and heartbeat.',
        ],
        [
          'What protects the brain from physical injury?',
          'The skull',
          ['The rib cage', 'The backbone only', 'The diaphragm'],
          'The skull is the hard bony structure that protects the brain.',
        ],
        [
          'Which cells carry messages in the nervous system?',
          'Neurons',
          ['Red blood cells', 'Platelets', 'Muscle fibres'],
          'Neurons are nerve cells that transmit impulses around the body.',
        ],
        [
          'Which structure connects the brain to the spinal cord?',
          'Brain stem',
          ['Cerebral cortex', 'Rib cage', 'Pelvis'],
          'The brain stem links the brain with the spinal cord.',
        ],
        [
          'Which part of the brain helps regulate body temperature and hunger?',
          'Hypothalamus',
          ['Cerebellum', 'Skull', 'Optic nerve'],
          'The hypothalamus helps maintain body temperature, hunger, and thirst.',
        ],
        [
          'A quick withdrawal of the hand from a hot object is called a',
          'Reflex action',
          ['Voluntary action', 'Digestive action', 'Respiratory action'],
          'Reflex actions are fast automatic responses to harmful stimuli.',
        ],
        [
          'Which organ receives information from sense organs and interprets it?',
          'Brain',
          ['Heart', 'Liver', 'Kidney'],
          'The brain receives and interprets information from the sense organs.',
        ],
        [
          'Damage to the cerebellum is most likely to affect',
          'Balance and coordinated movement',
          ['Urine formation', 'Blood clotting', 'Food absorption'],
          'The cerebellum controls coordination and balance.',
        ],
      ];
    } elseif (str_contains($topicKey, 'human body') || str_contains($topicKey, 'body')) {
      $templates = [
        [
          'Which system transports oxygen and nutrients around the human body?',
          'Circulatory system',
          ['Digestive system', 'Skeletal system', 'Excretory system'],
          'The circulatory system moves blood, oxygen, and nutrients around the body.',
        ],
        [
          'Which organ pumps blood to all parts of the body?',
          'Heart',
          ['Lungs', 'Stomach', 'Kidney'],
          'The heart pumps blood through blood vessels to the body.',
        ],
        [
          'Which body system is responsible for breaking down food into simpler substances?',
          'Digestive system',
          ['Respiratory system', 'Nervous system', 'Muscular system'],
          'The digestive system breaks food down so nutrients can be absorbed.',
        ],
        [
          'The lungs are the main organs of which body system?',
          'Respiratory system',
          ['Circulatory system', 'Skeletal system', 'Reproductive system'],
          'The lungs are used for breathing and gaseous exchange.',
        ],
        [
          'Which body system gives shape, support, and protection to the body?',
          'Skeletal system',
          ['Digestive system', 'Nervous system', 'Endocrine system'],
          'The skeleton supports the body and protects delicate organs.',
        ],
        [
          'Which organs remove excess water, salts, and urea from the blood?',
          'Kidneys',
          ['Lungs', 'Small intestine', 'Pancreas'],
          'The kidneys filter blood and produce urine.',
        ],
        [
          'Which system controls and coordinates body activities using nerve impulses?',
          'Nervous system',
          ['Digestive system', 'Circulatory system', 'Skeletal system'],
          'The nervous system controls body responses through nerve impulses.',
        ],
        [
          'What is the basic structural and functional unit of the human body?',
          'Cell',
          ['Tissue', 'Organ', 'System'],
          'The cell is the smallest living unit of the body.',
        ],
        [
          'A group of similar cells performing the same function is called a',
          'Tissue',
          ['System', 'Skeleton', 'Joint'],
          'A tissue is made up of similar cells working together.',
        ],
        [
          'Which body system enables movement by working with bones?',
          'Muscular system',
          ['Respiratory system', 'Excretory system', 'Digestive system'],
          'Muscles contract and relax to move bones at joints.',
        ],
      ];
    }

    if (empty($templates)) {
      return [];
    }

    $rows = [];
    foreach (array_slice($templates, 0, $count) as $index => [$question, $correct, $wrong, $explanation]) {
      $rows[] = $this->buildFallbackMcq($question, $correct, $wrong, $explanation, $index);
    }

    return $this->uniqueQuestions($rows);
  }

  private function buildFallbackQuestions(string $subjectName, string $prompt, int $count): array
  {
    $cleanPrompt = trim((string)(preg_replace('/\s+/', ' ', $prompt) ?? ''));
    $subjectLabel = trim($subjectName) !== '' ? $subjectName : 'the subject';
    $topic = $this->extractPromptTopic($cleanPrompt, $subjectLabel);
    $topicTitle = ucfirst($topic);
    $subjectKey = strtolower($subjectLabel);

    if (str_contains($subjectKey, 'biology') || str_contains($subjectKey, 'basic science')) {
      $biologyRows = $this->buildBiologyFallbackQuestions($topic, $count);
      if (count($biologyRows) >= $count) {
        return array_slice($biologyRows, 0, $count);
      }
    }

    preg_match_all('/[A-Za-z][A-Za-z0-9\-]{2,}/', strtolower($cleanPrompt), $matches);
    $keywords = array_values(array_unique(array_slice($matches[0] ?? [], 0, 10)));
    if (empty($keywords)) {
      $keywords = ['concept', 'practice', 'application', 'understanding'];
    }

    $k1 = ucfirst($keywords[0] ?? 'Concept');
    $k2 = ucfirst($keywords[1] ?? 'Practice');
    $k3 = ucfirst($keywords[2] ?? 'Application');
    $k4 = ucfirst($keywords[3] ?? 'Understanding');

    $rows = [];
    $rows[] = $this->buildFallbackMcq(
      "Which statement best defines {$topicTitle}?",
      "{$topicTitle} means understanding core ideas and applying them correctly.",
      [
        "{$topicTitle} means memorizing terms without understanding.",
        "{$topicTitle} means avoiding examples and real tasks.",
        "{$topicTitle} means using unrelated facts only.",
      ],
      "A good definition includes understanding and correct application.",
      0
    );

    $rows[] = $this->buildFallbackMcq(
      "Which activity is the best practical example of {$topicTitle}?",
      "Applying {$topicTitle} concepts to solve a real classroom task.",
      [
        "Copying answers without checking how they were obtained.",
        "Skipping practice and waiting for final exams.",
        "Studying topics that are unrelated to {$topicTitle}.",
      ],
      "Practical examples involve real application, not passive memorization.",
      1
    );

    $rows[] = $this->buildFallbackMcq(
      "Which study habit most improves performance in {$topicTitle}?",
      "Regular practice, correction of mistakes, and feedback review.",
      [
        "Relying only on last-minute cramming.",
        "Ignoring feedback after each attempt.",
        "Studying without solving any questions.",
      ],
      "Consistent practice and feedback are the strongest improvement tools.",
      2
    );

    $rows[] = $this->buildFallbackMcq(
      "Which option is NOT a good approach to learning {$topicTitle}?",
      "Guessing answers without understanding the underlying idea.",
      [
        "Reviewing worked examples and explanations.",
        "Linking new ideas to what was learned before.",
        "Practicing with varied question formats.",
      ],
      "Guessing without understanding prevents long-term mastery.",
      3
    );

    $rows[] = $this->buildFallbackMcq(
      "In {$subjectLabel}, what should a student do first when learning {$topicTitle}?",
      "Understand the key concept, then apply it with guided examples.",
      [
        "Jump straight to difficult tests without learning basics.",
        "Memorize answers only and skip concept review.",
        "Avoid asking questions when confused.",
      ],
      "Strong foundations come before advanced problem-solving.",
      4
    );

    $rows[] = $this->buildFallbackMcq(
      "Which pair best matches {$topicTitle}?",
      "{$k1} and {$k3} used together in problem-solving.",
      [
        "{$k2} and random guessing without checking.",
        "{$k4} and ignoring correction feedback.",
        "{$k1} and unrelated assumptions only.",
      ],
      "The best pair combines concept and application.",
      5
    );

    $extraTemplates = [
      [
        "What shows that a learner understands {$topicTitle} in {$subjectLabel}?",
        "The learner can explain the idea and use it correctly in a new example.",
        [
          "The learner only repeats definitions without examples.",
          "The learner avoids all practical questions on the topic.",
          "The learner guesses answers without checking the reason.",
        ],
        "True understanding is shown through explanation and correct application.",
      ],
      [
        "Why is feedback useful when studying {$topicTitle}?",
        "It helps the learner identify mistakes and improve future answers.",
        [
          "It replaces the need to practise any question.",
          "It makes wrong answers automatically correct.",
          "It removes the need to understand the lesson.",
        ],
        "Feedback is valuable because it guides correction and improvement.",
      ],
      [
        "Which question should a student ask after solving a {$topicTitle} problem?",
        "Can I explain why my answer is correct?",
        [
          "Can I avoid checking the answer?",
          "Can I copy the same answer everywhere?",
          "Can I skip the next example completely?",
        ],
        "Explaining the reason behind an answer strengthens learning.",
      ],
      [
        "Which method best supports long-term memory of {$topicTitle}?",
        "Reviewing the concept regularly and applying it in different examples.",
        [
          "Reading the topic once and never revising it.",
          "Memorizing only one answer from the lesson.",
          "Ignoring examples because they take time.",
        ],
        "Regular review and varied practice support long-term memory.",
      ],
      [
        "What is the best way to correct a mistake in {$topicTitle}?",
        "Compare the wrong answer with the explanation and practise a similar question.",
        [
          "Erase the answer without checking why it was wrong.",
          "Repeat the same mistake until it looks familiar.",
          "Stop studying the topic completely.",
        ],
        "Correction works best when the learner understands the cause of the mistake.",
      ],
      [
        "Which learning behaviour should be avoided in {$subjectLabel}?",
        "Depending on guessing instead of understanding the lesson.",
        [
          "Practising with examples after learning the concept.",
          "Asking for clarification when confused.",
          "Reviewing mistakes after each exercise.",
        ],
        "Guessing weakens learning because it ignores the reason behind answers.",
      ],
      [
        "How can a teacher check understanding of {$topicTitle}?",
        "Ask learners to solve a new problem and explain their reasoning.",
        [
          "Ask learners only to copy notes silently.",
          "Avoid questions that require explanation.",
          "Use unrelated examples from another topic only.",
        ],
        "New examples and explanations reveal whether learners understand the topic.",
      ],
      [
        "What makes an answer strong in {$topicTitle}?",
        "It is correct and supported by a clear reason.",
        [
          "It is long even when it does not answer the question.",
          "It is copied without understanding.",
          "It ignores the instruction in the question.",
        ],
        "A strong answer combines correctness with clear reasoning.",
      ],
    ];

    foreach ($extraTemplates as $i => [$question, $correct, $wrong, $explanation]) {
      if (count($rows) >= $count) {
        break;
      }

      $rows[] = $this->buildFallbackMcq($question, $correct, $wrong, $explanation, count($rows) + $i);
      $rows = $this->uniqueQuestions($rows);
    }

    return array_slice($rows, 0, $count);
  }

  private function maybeImportToBank(array $generated, int $schoolId, int $teacherUserId, int $subjectId): int
  {
    $seen = $this->existingQuestionKeys($schoolId, $teacherUserId, $subjectId);
    $imported = 0;

    foreach ($generated as $q) {
      $key = $this->questionKey((array) $q);
      if ($key === '' || isset($seen[$key])) {
        continue;
      }

      QuestionBankQuestion::create([
        'school_id' => $schoolId,
        'teacher_user_id' => $teacherUserId,
        'subject_id' => $subjectId,
        ...$q,
        'media_path' => null,
        'media_type' => null,
      ]);

      $seen[$key] = true;
      $imported++;
    }

    return $imported;
  }

  private function existingQuestionKeys(int $schoolId, int $teacherUserId, int $subjectId): array
  {
    $keys = [];

    QuestionBankQuestion::query()
      ->where('school_id', $schoolId)
      ->where('teacher_user_id', $teacherUserId)
      ->where('subject_id', $subjectId)
      ->pluck('question_text')
      ->each(function ($text) use (&$keys) {
        $key = $this->questionKey(['question_text' => $text]);
        if ($key !== '') {
          $keys[$key] = true;
        }
      });

    return $keys;
  }

  private function aiErrorMeta($response): array
  {
    $providerStatus = (int) $response->status();
    $errorCode = data_get($response->json(), 'error.code');
    $providerMessage = trim((string) (
      data_get($response->json(), 'error.message')
      ?: data_get($response->json(), 'message')
      ?: ''
    ));

    return [$providerStatus, $errorCode, $providerMessage];
  }

  private function localModelFallbackCandidates(string $model): array
  {
    $fallback = trim((string) config('services.ai.fallback_model', ''));
    $base = preg_replace('/:.+$/', '', $model);

    $candidates = array_values(array_filter([
      $fallback,
      $base,
      $base !== '' ? "{$base}:latest" : null,
    ], fn($v) => is_string($v) && trim($v) !== ''));

    $seen = [];
    $unique = [];
    foreach ($candidates as $candidate) {
      $key = strtolower(trim($candidate));
      if ($key === '' || isset($seen[$key])) {
        continue;
      }
      $seen[$key] = true;
      $unique[] = trim($candidate);
    }

    return $unique;
  }

  private function stripQuestionPrefix(string $text): string
  {
    $cleaned = preg_replace('/^\s*(?:\(?\d+\)?[\).\-\:]*|[ivxlcdm]+[\).\-\:])\s*/i', '', $text);
    return trim((string)$cleaned);
  }

  private function extractJsonObject(string $content): ?array
  {
    $trimmed = trim($content);

    if (str_starts_with($trimmed, '```')) {
      $trimmed = preg_replace('/^```(?:json)?\s*/i', '', $trimmed);
      $trimmed = preg_replace('/\s*```$/', '', (string)$trimmed);
      $trimmed = trim((string)$trimmed);
    }

    $decoded = json_decode($trimmed, true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
      return $decoded;
    }

    if (preg_match('/\{.*\}/s', $content, $m)) {
      $decoded2 = json_decode($m[0], true);
      if (json_last_error() === JSON_ERROR_NONE && is_array($decoded2)) {
        return $decoded2;
      }
    }

    return null;
  }

  private function hasTeacherAssignmentColumn(): bool
  {
    return Schema::hasColumn('term_subjects', 'teacher_user_id');
  }

  // GET /api/staff/question-bank/subjects?session_id=&term_id=
  // Questions belong to a subject, not to a class or term. Return each taught
  // subject once so multiple class assignments do not duplicate the same bank.
  public function subjects(Request $request)
  {
    $user = $request->user();
    abort_unless($user->role === 'staff', 403);

    $schoolId = $user->school_id;
    $data = $request->validate([
      'session_id' => 'nullable|integer',
      'term_id' => 'nullable|integer',
    ]);

    if (!$this->hasTeacherAssignmentColumn()) {
      return response()->json([
        'data' => [],
        'message' => 'Teacher assignment schema is missing. Run database migrations and try again.'
      ]);
    }

    $session = null;
    if (!empty($data['session_id'])) {
      $session = AcademicSession::where('id', $data['session_id'])
        ->where('school_id', $schoolId)
        ->first();
    }
    if (!$session) {
      $session = AcademicSession::where('school_id', $schoolId)->where('status', 'current')->first();
    }

    if (!$session) return response()->json(['data' => []]);

    $currentTermQuery = Term::where('school_id', $schoolId)
      ->where('academic_session_id', $session->id);

    $currentTerm = (clone $currentTermQuery)
      ->where('is_current', true)
      ->first();

    // Older school data may not have a current-term flag; use the first
    // configured term instead of making the Question Bank appear empty.
    $currentTerm ??= $currentTermQuery->orderBy('id')->first();

    if (!$currentTerm) return response()->json(['data' => [], 'current_term' => null]);

    $query = TermSubject::query()
      ->where('term_subjects.school_id', $schoolId)
      ->where('term_subjects.teacher_user_id', $user->id)
      ->where('term_subjects.term_id', $currentTerm->id)
      ->when(Schema::hasColumn('term_subjects', 'is_active'), fn ($query) => $query->where('term_subjects.is_active', true))
      ->join('subjects', 'subjects.id', '=', 'term_subjects.subject_id')
      ->join('terms', 'terms.id', '=', 'term_subjects.term_id')
      ->join('classes', 'classes.id', '=', 'term_subjects.class_id')
      // Match Staff Results: a repaired class link must not hide an assigned subject.
      ->where('terms.academic_session_id', $session->id);

    if (!empty($data['term_id'])) {
      $query->where('term_subjects.term_id', (int)$data['term_id']);
    }

    $rows = $query
      ->groupBy('term_subjects.subject_id', 'subjects.name', 'subjects.code', 'terms.id', 'terms.name')
      ->orderBy('subjects.name')
      ->get([
        DB::raw('MIN(term_subjects.id) as term_subject_id'),
        'term_subjects.subject_id as subject_id',
        'subjects.name as subject_name',
        'subjects.code as subject_code',
        DB::raw("GROUP_CONCAT(DISTINCT classes.name ORDER BY classes.name SEPARATOR ', ') as class_name"),
        'terms.id as term_id',
        'terms.name as term_name',
      ]);

    return response()->json([
      'data' => $rows,
      'current_term' => [
        'id' => (int) $currentTerm->id,
        'name' => (string) $currentTerm->name,
      ],
      'session' => [
        'id' => (int) $session->id,
        'session_name' => (string) $session->session_name,
      ],
    ]);
  }

  // GET /api/staff/question-bank?subject_id=&term_subject_id=
  // not session-guided: shows all questions teacher created in school
  public function index(Request $request)
  {
    $user = $request->user();
    abort_unless($user->role === 'staff', 403);
    $schoolId = $user->school_id;

    $data = $request->validate([
      'subject_id' => 'nullable|integer',
      'term_subject_id' => 'nullable|integer',
      'page' => 'nullable|integer|min:1',
      'per_page' => 'nullable|integer|min:1|max:100',
    ]);

    $query = QuestionBankQuestion::query()
      ->leftJoin('subjects', 'subjects.id', '=', 'question_bank_questions.subject_id')
      ->where('question_bank_questions.school_id', $schoolId)
      ->where('question_bank_questions.teacher_user_id', $user->id);

    if (!empty($data['subject_id'])) {
      $query->where('question_bank_questions.subject_id', (int)$data['subject_id']);
    }

    if (!empty($data['term_subject_id'])) {
      $subjectId = TermSubject::where('school_id', $schoolId)
        ->where('id', (int)$data['term_subject_id'])
        ->value('subject_id');

      if ($subjectId) {
        $query->where('question_bank_questions.subject_id', (int)$subjectId);
      }
    }

    $perPage = (int) ($data['per_page'] ?? 30);
    $page = (int) ($data['page'] ?? 1);

    $paginator = $query
      ->orderByDesc('question_bank_questions.id')
      ->paginate($perPage, [
        'question_bank_questions.*',
        'subjects.name as subject_name',
      ], 'page', $page);

    $items = $paginator->getCollection()
      ->map(function ($q) {
        $q->media_url = $q->media_path ? Storage::disk('public')->url($q->media_path) : null;
        return $q;
      });

    return response()->json([
      'data' => $items->values(),
      'meta' => [
        'current_page' => $paginator->currentPage(),
        'per_page' => $paginator->perPage(),
        'total' => $paginator->total(),
        'last_page' => $paginator->lastPage(),
        'from' => $paginator->firstItem(),
        'to' => $paginator->lastItem(),
      ],
    ]);
  }

  // POST /api/staff/question-bank
  public function store(Request $request)
  {
    $user = $request->user();
    abort_unless($user->role === 'staff', 403);
    $schoolId = $user->school_id;

    $data = $request->validate([
      'subject_id' => 'required|integer',
      'question_text' => 'required|string',
      'option_a' => 'required|string',
      'option_b' => 'required|string',
      'option_c' => 'nullable|string',
      'option_d' => 'nullable|string',
      'correct_option' => 'required|string|in:A,B,C,D',
      'explanation' => 'nullable|string',
      'media' => 'nullable|file|mimes:jpg,jpeg,png,mp4,webm,pdf|max:150',
      'media_type' => 'nullable|string|in:image,video,formula',
      'source_type' => 'nullable|string|in:manual,ai',
    ]);

    $subject = Subject::where('id', $data['subject_id'])
      ->where('school_id', $schoolId)
      ->first();

    if (!$subject) return response()->json(['message' => 'Invalid subject'], 422);

    $mediaPath = null;
    if ($request->hasFile('media')) {
      $mediaPath = $request->file('media')->store("schools/{$schoolId}/question-bank", 'public');
    }

    $row = QuestionBankQuestion::create([
      'school_id' => $schoolId,
      'teacher_user_id' => $user->id,
      'subject_id' => $subject->id,
      'question_text' => $data['question_text'],
      'option_a' => $data['option_a'],
      'option_b' => $data['option_b'],
      'option_c' => $data['option_c'] ?? null,
      'option_d' => $data['option_d'] ?? null,
      'correct_option' => $data['correct_option'],
      'explanation' => $data['explanation'] ?? null,
      'source_type' => $data['source_type'] ?? 'manual',
      'media_path' => $mediaPath,
      'media_type' => $data['media_type'] ?? null,
    ]);

    return response()->json(['message' => 'Saved', 'data' => $row], 201);
  }

  public function generateQuestionsForQueue(
    int $schoolId,
    int $teacherUserId,
    int $subjectId,
    string $prompt,
    int $count,
    bool $importToBank
  ): array {
    $subject = Subject::where('id', $subjectId)
      ->where('school_id', $schoolId)
      ->first();

    if (!$subject) {
      throw new \RuntimeException('Invalid subject');
    }

    $aiBaseUrl = trim((string) config('services.ai.base_url', 'https://api.openai.com/v1'));
    $aiModel = trim((string) config('services.ai.model', 'gpt-4.1-mini'));
    $aiApiKey = trim((string) config('services.ai.api_key', ''));
    $aiCaBundle = trim((string) config('services.ai.ca_bundle', ''));
    $chatCompletionsUrl = rtrim($aiBaseUrl, '/') . '/chat/completions';
    $isLocalAiEndpoint = (bool) preg_match('/^https?:\/\/(127\.0\.0\.1|localhost)(:\d+)?(\/|$)/i', $aiBaseUrl);

    $fallbackResult = function (string $message) use ($subject, $prompt, $count, $schoolId, $teacherUserId, $subjectId, $importToBank) {
      $fallback = $this->withUniqueFallbackFill([], $subject->name, $prompt, $count);
      $imported = $importToBank ? $this->maybeImportToBank($fallback, $schoolId, $teacherUserId, $subjectId) : 0;

      return [
        'message' => $message,
        'fallback' => true,
        'data' => $fallback,
        'imported_count' => $imported,
      ];
    };

    if ($aiApiKey === '' && !$isLocalAiEndpoint) {
      return $fallbackResult('AI API key missing on server. Generated fallback questions.');
    }

    $systemPrompt = "You generate multiple-choice questions from the user's statement.
Return STRICT JSON only:
{
  \"questions\": [
    {
      \"question_text\": \"...\",
      \"option_a\": \"...\",
      \"option_b\": \"...\",
      \"option_c\": \"...\",
      \"option_d\": \"...\",
      \"correct_option\": \"A|B|C|D\",
      \"explanation\": \"...\"
    }
  ]
}
Rules:
- Generate exactly the requested count.
- Every question must be unique. Do not repeat or rephrase the same stem.
- Questions must be based on the statement and subject.
- question_text must NOT include numbering/prefixes.
- Keep options concise and plausible.
- correct_option must be one of A,B,C,D.
- Keep explanation to one short sentence.";

    $userPrompt = "Subject: {$subject->name}\nCount: {$count}\nStatement:\n{$prompt}";

    $configuredTimeout = (int) config('services.ai.timeout', 45);
    $configuredConnectTimeout = (int) config('services.ai.connect_timeout', 10);
    $http = Http::timeout(max(5, min($configuredTimeout, 25)))
      ->connectTimeout(max(3, min($configuredConnectTimeout, 8)))
      ->acceptJson();

    if ($aiApiKey !== '') {
      $http = $http->withToken($aiApiKey);
    }

    $verifyPath = null;
    if (str_starts_with(strtolower($chatCompletionsUrl), 'https://')) {
      $verifyCandidates = array_values(array_filter([
        $aiCaBundle,
        ini_get('curl.cainfo'),
        ini_get('openssl.cafile'),
        base_path('cacert.pem'),
        'C:\\Users\\EMMY\\AppData\\Local\\Programs\\PHP\\current\\extras\\ssl\\cacert.pem',
      ], fn($v) => is_string($v) && trim($v) !== ''));

      foreach ($verifyCandidates as $cand) {
        if (file_exists($cand)) {
          $verifyPath = $cand;
          break;
        }
      }

      if ($verifyPath) {
        $http = $http->withOptions([
          'verify' => $verifyPath,
          'curl' => [
            CURLOPT_CAINFO => $verifyPath,
          ],
        ]);
      }
    }

    try {
      $response = $http->retry(1, 500)->post($chatCompletionsUrl, [
        'model' => $aiModel,
        'temperature' => 0.3,
        'max_tokens' => max(250, min(1200, $count * 120)),
        'stream' => false,
        'messages' => [
          ['role' => 'system', 'content' => $systemPrompt],
          ['role' => 'user', 'content' => $userPrompt],
        ],
      ]);
    } catch (Throwable $e) {
      Log::error('Queued AI question generation failed', [
        'base_url' => $aiBaseUrl,
        'subject_id' => $subjectId,
        'teacher_user_id' => $teacherUserId,
        'message' => $e->getMessage(),
      ]);

      return $fallbackResult('AI provider unavailable. Generated fallback questions.');
    }

    if ($response->failed()) {
      [$providerStatus, , $providerMessage] = $this->aiErrorMeta($response);
      $message = $providerMessage !== ''
        ? "AI provider failed ({$providerMessage}). Generated fallback questions."
        : "AI provider failed with status {$providerStatus}. Generated fallback questions.";

      return $fallbackResult($message);
    }

    $content = (string) data_get($response->json(), 'choices.0.message.content', '');
    $payload = $this->extractJsonObject($content);

    if (!$payload || !is_array($payload['questions'] ?? null)) {
      return $fallbackResult('AI returned invalid format. Generated fallback questions.');
    }

    $generated = collect($payload['questions'])
      ->take($count)
      ->map(function ($q) {
        $correct = strtoupper(trim((string)($q['correct_option'] ?? 'A')));
        if (!in_array($correct, ['A', 'B', 'C', 'D'], true)) {
          $correct = 'A';
        }

        return [
          'question_text' => $this->stripQuestionPrefix((string)($q['question_text'] ?? '')),
          'option_a' => trim((string)($q['option_a'] ?? '')),
          'option_b' => trim((string)($q['option_b'] ?? '')),
          'option_c' => trim((string)($q['option_c'] ?? '')),
          'option_d' => trim((string)($q['option_d'] ?? '')),
          'correct_option' => $correct,
          'explanation' => trim((string)($q['explanation'] ?? '')),
          'source_type' => 'ai',
        ];
      })
      ->filter(fn($q) => $q['question_text'] !== '' && $q['option_a'] !== '' && $q['option_b'] !== '')
      ->values()
      ->all();

    $generated = $this->withUniqueFallbackFill($generated, $subject->name, $prompt, $count);
    $imported = $importToBank ? $this->maybeImportToBank($generated, $schoolId, $teacherUserId, $subjectId) : 0;

    return [
      'message' => 'Generated',
      'fallback' => false,
      'data' => $generated,
      'imported_count' => $imported,
    ];
  }

  // POST /api/staff/question-bank/ai-generate
  // Generate objective questions from a statement using an OpenAI-compatible API.
  public function aiGenerate(Request $request)
  {
    $user = $request->user();
    abort_unless($user->role === 'staff', 403);
    $schoolId = $user->school_id;

    $data = $request->validate([
      'subject_id' => 'required|integer',
      'prompt' => 'required|string|max:2000',
      'count' => 'required|integer|in:3,5,10',
      'import_to_bank' => 'nullable|boolean',
    ]);

    $subject = Subject::where('id', $data['subject_id'])
      ->where('school_id', $schoolId)
      ->first();
    if (!$subject) return response()->json(['message' => 'Invalid subject'], 422);

    $generationJob = QuestionBankGenerationJob::create([
      'school_id' => $schoolId,
      'teacher_user_id' => $user->id,
      'subject_id' => $subject->id,
      'status' => QuestionBankGenerationJob::STATUS_QUEUED,
      'prompt' => $data['prompt'],
      'question_count' => (int) $data['count'],
      'import_to_bank' => (bool) ($data['import_to_bank'] ?? true),
    ]);

    GenerateQuestionBankQuestionsJob::dispatch($generationJob->id);

    return response()->json([
      'message' => 'AI question generation queued.',
      'job' => [
        'id' => $generationJob->id,
        'status' => $generationJob->status,
      ],
    ], 202);

    $aiBaseUrl = trim((string) config('services.ai.base_url', 'https://api.openai.com/v1'));
    $aiModel = trim((string) config('services.ai.model', 'gpt-4.1-mini'));
    $aiApiKey = trim((string) config('services.ai.api_key', ''));
    $aiCaBundle = trim((string) config('services.ai.ca_bundle', ''));
    // Keep request time below typical proxy/gateway limits to avoid surfacing 504 to the UI.
    $configuredTimeout = (int) config('services.ai.timeout', 45);
    $configuredConnectTimeout = (int) config('services.ai.connect_timeout', 10);
    $aiTimeout = max(5, min($configuredTimeout, 25));
    $aiConnectTimeout = max(3, min($configuredConnectTimeout, 8));

    $chatCompletionsUrl = rtrim($aiBaseUrl, '/') . '/chat/completions';
    $isLocalAiEndpoint = (bool) preg_match('/^https?:\/\/(127\.0\.0\.1|localhost)(:\d+)?(\/|$)/i', $aiBaseUrl);

    if ($aiApiKey === '' && !$isLocalAiEndpoint) {
      $fallback = $this->withUniqueFallbackFill([], $subject->name, (string) $data['prompt'], (int) $data['count']);
      if (!empty($data['import_to_bank'])) {
        $this->maybeImportToBank($fallback, (int) $schoolId, (int) $user->id, (int) $subject->id);
      }
      return response()->json([
        'message' => 'AI API key missing on server. Generated fallback questions.',
        'fallback' => true,
        'data' => $fallback,
      ]);
    }

    $systemPrompt = "You generate multiple-choice questions from the user's statement.
Return STRICT JSON only:
{
  \"questions\": [
    {
      \"question_text\": \"...\",
      \"option_a\": \"...\",
      \"option_b\": \"...\",
      \"option_c\": \"...\",
      \"option_d\": \"...\",
      \"correct_option\": \"A|B|C|D\",
      \"explanation\": \"...\"
    }
  ]
}
Rules:
- Generate exactly the requested count.
- Every question must be unique. Do not repeat or rephrase the same stem.
- Questions must be based on the statement and subject.
- question_text must NOT include numbering/prefixes.
- Keep options concise and plausible.
- correct_option must be one of A,B,C,D.
- Keep explanation to one short sentence.";

    $userPrompt = "Subject: {$subject->name}\nCount: {$data['count']}\nStatement:\n{$data['prompt']}";

    $http = Http::timeout($aiTimeout)->connectTimeout($aiConnectTimeout);

    $isHttpsEndpoint = str_starts_with(strtolower($chatCompletionsUrl), 'https://');
    $verifyPath = null;
    if ($isHttpsEndpoint) {
      $verifyCandidates = array_values(array_filter([
        $aiCaBundle,
        ini_get('curl.cainfo'),
        ini_get('openssl.cafile'),
        base_path('cacert.pem'),
        'C:\\Users\\EMMY\\AppData\\Local\\Programs\\PHP\\current\\extras\\ssl\\cacert.pem',
      ], fn($v) => is_string($v) && trim($v) !== ''));

      foreach ($verifyCandidates as $cand) {
        if (file_exists($cand)) {
          $verifyPath = $cand;
          break;
        }
      }

      if ($verifyPath) {
        $http = $http->withOptions([
          'verify' => $verifyPath,
          'curl' => [
            CURLOPT_CAINFO => $verifyPath,
          ],
        ]);
      }
    }

    $activeModel = $aiModel;
    $content = '';
    try {
      $requestBuilder = $http->acceptJson();
      if ($aiApiKey !== '') {
        $requestBuilder = $requestBuilder->withToken($aiApiKey);
      }

      $maxTokens = max(250, min(1200, ((int) $data['count']) * 120));
      $response = $requestBuilder
        ->retry(1, 500)
        ->post($chatCompletionsUrl, [
          'model' => $activeModel,
          'temperature' => 0.3,
          'max_tokens' => $maxTokens,
          'stream' => false,
          'messages' => [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userPrompt],
          ],
        ]);

      // Ollama often exposes models as "<name>:latest". Retry with compatible local tags when needed.
      if ($response->failed() && $isLocalAiEndpoint) {
        [$providerStatus, , $providerMessage] = $this->aiErrorMeta($response);
        $errorLower = strtolower($providerMessage);
        $isLikelyModelIssue = $providerStatus === 404
          || str_contains($errorLower, 'model')
          || str_contains($errorLower, 'not found');

        if ($isLikelyModelIssue) {
          foreach ($this->localModelFallbackCandidates($aiModel) as $candidateModel) {
            if (strcasecmp($candidateModel, $activeModel) === 0) {
              continue;
            }

            $retry = $requestBuilder->post($chatCompletionsUrl, [
              'model' => $candidateModel,
              'temperature' => 0.3,
              'max_tokens' => $maxTokens,
              'stream' => false,
              'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
              ],
            ]);

            if ($retry->successful()) {
              $response = $retry;
              $activeModel = $candidateModel;
              break;
            }
          }
        }

        // Fallback for older/non-OpenAI Ollama routes.
        if ($response->failed()) {
          [$providerStatus, , $providerMessage] = $this->aiErrorMeta($response);
          $errorLower = strtolower($providerMessage);
          $isLikelyCompatIssue = in_array($providerStatus, [404, 405, 501], true)
            || str_contains($errorLower, 'not found')
            || str_contains($errorLower, 'unsupported')
            || str_contains($errorLower, 'route');

          if ($isLikelyCompatIssue) {
            $nativeBase = preg_replace('/\/v1\/?$/i', '', rtrim($aiBaseUrl, '/'));
            $nativeUrl = rtrim((string) $nativeBase, '/') . '/api/chat';
            $nativeCandidates = array_values(array_unique(array_filter([
              $activeModel,
              ...$this->localModelFallbackCandidates($aiModel),
            ])));

            foreach ($nativeCandidates as $candidateModel) {
              $native = $requestBuilder->post($nativeUrl, [
                'model' => $candidateModel,
                'stream' => false,
                'format' => 'json',
                'options' => [
                  'temperature' => 0.3,
                  'num_predict' => $maxTokens,
                ],
                'messages' => [
                  ['role' => 'system', 'content' => $systemPrompt],
                  ['role' => 'user', 'content' => $userPrompt],
                ],
              ]);

              if ($native->successful()) {
                $nativeContent = trim((string) data_get($native->json(), 'message.content', ''));
                if ($nativeContent !== '') {
                  $response = $native;
                  $activeModel = $candidateModel;
                  $content = $nativeContent;
                  break;
                }
              }
            }
          }
        }
      }

      if ($content === '' && $response->successful()) {
        $content = (string) data_get($response->json(), 'choices.0.message.content', '');
      }
    } catch (ConnectionException $e) {
      Log::error('AI provider connection failed', [
        'base_url' => $aiBaseUrl,
        'endpoint' => $chatCompletionsUrl,
        'model' => $activeModel,
        'verify_path' => $verifyPath,
        'message' => $e->getMessage(),
      ]);
      $fallback = $this->withUniqueFallbackFill([], $subject->name, (string) $data['prompt'], (int) $data['count']);
      if (!empty($data['import_to_bank'])) {
        $this->maybeImportToBank($fallback, (int) $schoolId, (int) $user->id, (int) $subject->id);
      }
      return response()->json([
        'message' => 'AI provider unavailable. Generated fallback questions.',
        'fallback' => true,
        'ai_base_url' => $aiBaseUrl,
        'ca_verify' => $verifyPath,
        'error' => $e->getMessage(),
        'data' => $fallback,
      ]);
    } catch (Throwable $e) {
      Log::error('AI provider unexpected failure', [
        'base_url' => $aiBaseUrl,
        'endpoint' => $chatCompletionsUrl,
        'model' => $activeModel,
        'verify_path' => $verifyPath,
        'message' => $e->getMessage(),
      ]);
      $fallback = $this->withUniqueFallbackFill([], $subject->name, (string) $data['prompt'], (int) $data['count']);
      if (!empty($data['import_to_bank'])) {
        $this->maybeImportToBank($fallback, (int) $schoolId, (int) $user->id, (int) $subject->id);
      }
      return response()->json([
        'message' => 'AI provider failed. Generated fallback questions.',
        'fallback' => true,
        'ai_base_url' => $aiBaseUrl,
        'ca_verify' => $verifyPath,
        'error' => $e->getMessage(),
        'data' => $fallback,
      ]);
    }

    if ($response->failed()) {
      [$providerStatus, $errorCode, $providerMessage] = $this->aiErrorMeta($response);

      $fallback = $this->withUniqueFallbackFill([], $subject->name, (string) $data['prompt'], (int) $data['count']);
      if (!empty($data['import_to_bank'])) {
        $this->maybeImportToBank($fallback, (int) $schoolId, (int) $user->id, (int) $subject->id);
      }
      return response()->json([
        'message' => $providerMessage !== '' ? "AI provider failed ({$providerMessage}). Generated fallback questions." : 'AI provider failed. Generated fallback questions.',
        'fallback' => true,
        'code' => $errorCode,
        'provider_status' => $providerStatus ?: null,
        'provider_message' => $providerMessage !== '' ? $providerMessage : null,
        'model' => $activeModel,
        'ca_verify' => $verifyPath ?: null,
        'details' => $response->json(),
        'data' => $fallback,
      ]);
    }

    if ($content === '') {
      $content = (string) data_get($response->json(), 'choices.0.message.content', '');
    }
    $payload = $this->extractJsonObject($content);

    if (!$payload || !is_array($payload['questions'] ?? null)) {
      $fallback = $this->withUniqueFallbackFill([], $subject->name, (string) $data['prompt'], (int) $data['count']);
      if (!empty($data['import_to_bank'])) {
        $this->maybeImportToBank($fallback, (int) $schoolId, (int) $user->id, (int) $subject->id);
      }
      return response()->json([
        'message' => 'AI returned invalid format. Generated fallback questions.',
        'fallback' => true,
        'data' => $fallback,
      ]);
    }

    $generated = collect($payload['questions'])
      ->take((int) $data['count'])
      ->map(function ($q) {
        $correct = strtoupper(trim((string)($q['correct_option'] ?? 'A')));
        if (!in_array($correct, ['A', 'B', 'C', 'D'], true)) {
          $correct = 'A';
        }

        return [
          'question_text' => $this->stripQuestionPrefix((string)($q['question_text'] ?? '')),
          'option_a' => trim((string)($q['option_a'] ?? '')),
          'option_b' => trim((string)($q['option_b'] ?? '')),
          'option_c' => trim((string)($q['option_c'] ?? '')),
          'option_d' => trim((string)($q['option_d'] ?? '')),
          'correct_option' => $correct,
          'explanation' => trim((string)($q['explanation'] ?? '')),
          'source_type' => 'ai',
        ];
      })
      ->filter(fn($q) => $q['question_text'] !== '' && $q['option_a'] !== '' && $q['option_b'] !== '')
      ->values()
      ->all();

    $generated = $this->withUniqueFallbackFill(
      $generated,
      $subject->name,
      (string) $data['prompt'],
      (int) $data['count']
    );

    if (count($generated) === 0) {
      $fallback = $this->withUniqueFallbackFill([], $subject->name, (string) $data['prompt'], (int) $data['count']);
      if (!empty($data['import_to_bank'])) {
        $this->maybeImportToBank($fallback, (int) $schoolId, (int) $user->id, (int) $subject->id);
      }
      return response()->json([
        'message' => 'AI did not return usable questions. Generated fallback questions.',
        'fallback' => true,
        'data' => $fallback,
      ]);
    }

    if (!empty($data['import_to_bank'])) {
      $this->maybeImportToBank($generated, (int) $schoolId, (int) $user->id, (int) $subject->id);
    }

    return response()->json([
      'message' => 'Generated',
      'data' => $generated,
    ]);
  }

  public function generationStatus(Request $request, QuestionBankGenerationJob $generationJob)
  {
    $user = $request->user();
    abort_unless($user->role === 'staff', 403);
    abort_unless((int) $generationJob->school_id === (int) $user->school_id, 403);
    abort_unless((int) $generationJob->teacher_user_id === (int) $user->id, 403);

    return response()->json([
      'data' => [
        'id' => $generationJob->id,
        'status' => $generationJob->status,
        'generated_count' => $generationJob->generated_count,
        'imported_count' => $generationJob->imported_count,
        'message' => data_get($generationJob->result_json, 'message'),
        'fallback' => (bool) data_get($generationJob->result_json, 'fallback', false),
        'error_message' => $generationJob->error_message,
        'completed_at' => optional($generationJob->completed_at)->toISOString(),
      ],
    ]);
  }

  public function destroy(Request $request, QuestionBankQuestion $question)
  {
    $user = $request->user();
    abort_unless($user->role === 'staff', 403);
    $schoolId = $user->school_id;

    abort_unless((int)$question->school_id === (int)$schoolId, 403);
    abort_unless((int)$question->teacher_user_id === (int)$user->id, 403);

    if ($question->media_path && Storage::disk('public')->exists($question->media_path)) {
      Storage::disk('public')->delete($question->media_path);
    }

    $question->delete();

    return response()->json(['message' => 'Deleted']);
  }

  public function bulkDestroy(Request $request)
  {
    $user = $request->user();
    abort_unless($user->role === 'staff', 403);
    $schoolId = $user->school_id;

    $data = $request->validate([
      'question_ids' => 'required|array|min:1|max:200',
      'question_ids.*' => 'required|integer',
    ]);

    $questions = QuestionBankQuestion::query()
      ->where('school_id', $schoolId)
      ->where('teacher_user_id', $user->id)
      ->whereIn('id', array_values(array_unique($data['question_ids'])))
      ->get();

    foreach ($questions as $question) {
      if ($question->media_path && Storage::disk('public')->exists($question->media_path)) {
        Storage::disk('public')->delete($question->media_path);
      }
      $question->delete();
    }

    return response()->json([
      'message' => 'Selected questions deleted.',
      'deleted_count' => $questions->count(),
    ]);
  }
}
