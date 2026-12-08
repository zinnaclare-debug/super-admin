<?php

namespace App\Support;

class AssessmentSchema
{
    public static function default(): array
    {
        return [
            'ca_maxes' => [30, 0, 0, 0, 0],
            'ca_labels' => ['CA1', 'CA2', 'CA3', 'CA4', 'CA5'],
            'exam_max' => 70,
            'total_max' => 100,
            'layout' => 'compact',
            'profile_version' => 0,
            'classic_fixed_components' => false,
            'psychomotor_maxes' => [0, 0, 0, 0, 0],
            'psychomotor_labels' => ['P1', 'P2', 'P3', 'P4', 'P5'],
            'quiz_max' => 0,
            'quiz_label' => 'Quiz',
            'note_copying_max' => 0,
            'note_copying_label' => 'Note Copying',
            'comments_only' => false,
        ];
    }

    public static function normalizeSchema(mixed $raw): array
    {
        $base = self::default();
        $schema = is_array($raw) ? $raw : [];
        if (isset($schema['default']) && is_array($schema['default'])) {
            $schema = $schema['default'];
        }

        $layout = strtolower(trim((string) ($schema['layout'] ?? 'compact')));
        $layout = $layout === 'classic' ? 'classic' : 'compact';
        $isClassic = $layout === 'classic';
        $caMaxes = is_array($schema['ca_maxes'] ?? null) ? $schema['ca_maxes'] : $base['ca_maxes'];
        $caLabels = is_array($schema['ca_labels'] ?? null) ? $schema['ca_labels'] : $base['ca_labels'];
        $psychomotorMaxes = is_array($schema['psychomotor_maxes'] ?? null) ? $schema['psychomotor_maxes'] : ($isClassic ? [2, 2, 2, 2, 2] : [0, 0, 0, 0, 0]);
        $psychomotorLabels = is_array($schema['psychomotor_labels'] ?? null) ? $schema['psychomotor_labels'] : $base['psychomotor_labels'];
        $normalizedCa = [];
        $labels = [];
        $normalizedPsychomotor = [];
        $normalizedPsychomotorLabels = [];

        for ($index = 0; $index < 5; $index++) {
            // Each school controls the full Classic Full allocation, including
            // CA, examination, psychomotor, quiz, and note-copying maxima.
            $normalizedCa[$index] = max(0, min(100, (int) ($caMaxes[$index] ?? 0)));
            $label = trim((string) ($caLabels[$index] ?? ''));
            $labels[$index] = $label !== '' ? substr($label, 0, 30) : 'CA'.($index + 1);
            $normalizedPsychomotor[$index] = $isClassic
                ? max(0, min(100, (int) ($psychomotorMaxes[$index] ?? 0)))
                : 0;
            $psychomotorLabel = trim((string) ($psychomotorLabels[$index] ?? ''));
            $normalizedPsychomotorLabels[$index] = $psychomotorLabel !== '' ? substr($psychomotorLabel, 0, 30) : 'P'.($index + 1);
        }

        $quizMax = $isClassic ? max(0, min(100, (int) ($schema['quiz_max'] ?? 5))) : 0;
        $noteCopyingMax = $isClassic ? max(0, min(100, (int) ($schema['note_copying_max'] ?? 5))) : 0;
        $componentsTotalMax = array_sum($normalizedPsychomotor) + $quizMax + $noteCopyingMax;
        $numericTotalMax = max(0, 100 - $componentsTotalMax);
        $caTotalMax = array_sum($normalizedCa);
        $examMax = isset($schema['exam_max']) ? (int) $schema['exam_max'] : ($numericTotalMax - $caTotalMax);
        $examMax = max(0, min(100, $examMax));
        if (($caTotalMax + $examMax) !== $numericTotalMax) {
            $examMax = max(0, $numericTotalMax - $caTotalMax);
        }

        $quizLabel = trim((string) ($schema['quiz_label'] ?? $base['quiz_label']));
        $noteCopyingLabel = trim((string) ($schema['note_copying_label'] ?? $base['note_copying_label']));

        return [
            'ca_maxes' => $normalizedCa,
            'ca_labels' => $labels,
            'exam_max' => $examMax,
            'total_max' => 100,
            'layout' => $layout,
            'profile_version' => max(0, (int) ($schema['profile_version'] ?? 0)),
            'classic_fixed_components' => false,
            'psychomotor_maxes' => $normalizedPsychomotor,
            'psychomotor_labels' => $normalizedPsychomotorLabels,
            'quiz_max' => $quizMax,
            'quiz_label' => $quizLabel !== '' ? substr($quizLabel, 0, 30) : 'Quiz',
            'note_copying_max' => $noteCopyingMax,
            'note_copying_label' => $noteCopyingLabel !== '' ? substr($noteCopyingLabel, 0, 30) : 'Note Copying',
            'components_total_max' => $componentsTotalMax,
            'comments_only' => filter_var($schema['comments_only'] ?? false, FILTER_VALIDATE_BOOL),
        ];
    }

    public static function normalizeLevelKey(?string $level): ?string
    {
        $normalized = strtolower(trim((string) $level));
        $normalized = preg_replace('/[^a-z0-9]+/', '_', $normalized) ?: '';
        $normalized = trim($normalized, '_');

        return $normalized !== '' ? $normalized : null;
    }

    public static function normalizeLevelSchemas(mixed $raw, array $levels = []): array
    {
        $source = is_array($raw) ? $raw : [];
        $defaultSchema = self::normalizeSchema($source['default'] ?? $source);
        $byLevelSource = isset($source['by_level']) && is_array($source['by_level'])
            ? $source['by_level']
            : [];

        $normalizedLevels = [];
        foreach ($levels as $level) {
            $levelKey = self::normalizeLevelKey((string) $level);
            if ($levelKey !== null) {
                $normalizedLevels[] = $levelKey;
            }
        }
        $normalizedLevels = array_values(array_unique($normalizedLevels));

        if (empty($normalizedLevels)) {
            $normalizedLevels = array_values(array_unique(array_filter(array_map(
                fn ($level) => self::normalizeLevelKey((string) $level),
                array_keys($byLevelSource)
            ))));
        }

        $byLevel = [];
        foreach ($normalizedLevels as $levelKey) {
            $levelSchema = null;
            foreach ($byLevelSource as $rawKey => $rawSchema) {
                if (self::normalizeLevelKey((string) $rawKey) === $levelKey) {
                    $levelSchema = $rawSchema;
                    break;
                }
            }

            $byLevel[$levelKey] = self::normalizeSchema(is_array($levelSchema) ? $levelSchema : $defaultSchema);
        }

        return [
            'default' => $defaultSchema,
            'by_level' => $byLevel,
        ];
    }

    public static function schemaForLevel(mixed $raw, ?string $level): array
    {
        $normalized = self::normalizeLevelSchemas($raw);
        $levelKey = self::normalizeLevelKey($level);

        if ($levelKey !== null && isset($normalized['by_level'][$levelKey])) {
            return self::normalizeSchema($normalized['by_level'][$levelKey]);
        }

        return self::normalizeSchema($normalized['default'] ?? $raw);
    }

    public static function commentsOnlyForLevel(mixed $raw, ?string $level): bool
    {
        return (bool) (self::schemaForLevel($raw, $level)['comments_only'] ?? false);
    }

    public static function schemaForTemplateLevel(mixed $raw, ?string $level, mixed $templateRaw): array
    {
        $levelSchema = self::schemaForLevel($raw, $level);
        $template = ResultPdfTemplate::normalize($templateRaw);

        // Preserve historical behaviour until a level has explicitly been
        // saved in the new editor. This keeps existing school templates and
        // already-entered records safe during the upgrade.
        if ((int) ($levelSchema['profile_version'] ?? 0) < 1) {
            if (
                (int) ($template['score_profile_version'] ?? 0) < 1
                && ($template['layout'] ?? 'compact') !== 'classic'
            ) {
                return $levelSchema;
            }

            $profile = $template['score_profile'] ?? [];
            $profile['layout'] = ($template['layout'] ?? 'compact') === 'classic' ? 'classic' : 'compact';
            $profile['profile_version'] = 1;
            $profile['comments_only'] = false;

            return self::normalizeSchema($profile);
        }

        $profile = $template['score_profile'] ?? [];

        // The selected template controls the visual layout. Each education
        // level owns its assessment allocation, so CA and exam settings are
        // never overwritten by the school-wide template profile.
        foreach (['ca_maxes', 'ca_labels', 'exam_max'] as $field) {
            if (array_key_exists($field, $levelSchema)) {
                $profile[$field] = $levelSchema[$field];
            }
        }

        if ((int) ($levelSchema['profile_version'] ?? 0) >= 1) {
            foreach ([
                'psychomotor_maxes',
                'psychomotor_labels',
                'quiz_max',
                'quiz_label',
                'note_copying_max',
                'note_copying_label',
            ] as $field) {
                if (array_key_exists($field, $levelSchema)) {
                    $profile[$field] = $levelSchema[$field];
                }
            }
        }
        $profile['layout'] = ($template['layout'] ?? 'compact') === 'classic' ? 'classic' : 'compact';
        $profile['profile_version'] = max(0, (int) ($levelSchema['profile_version'] ?? 0));
        // Result mode is now selected by the individual class template, not its whole level.
        $profile['comments_only'] = false;

        return self::normalizeSchema($profile);
    }

    public static function schemaForTemplateClass(
        mixed $raw,
        ?string $level,
        ?string $className,
        mixed $templateRaw,
        mixed $classTemplates
    ): array {
        $schema = self::schemaForTemplateLevel($raw, $level, $templateRaw);
        $schema['comments_only'] = ClassTemplateSchema::commentsOnlyForClass($classTemplates, $level, $className);

        return self::normalizeSchema($schema);
    }

    public static function schemaForResult(mixed $savedProfile, array $fallback): array
    {
        $decoded = is_string($savedProfile) ? json_decode($savedProfile, true) : null;
        $profile = is_array($savedProfile) ? $savedProfile : (is_array($decoded) ? $decoded : null);

        if (is_array($profile) && isset($profile['ca_maxes'])) {
            return self::normalizeSchema($profile);
        }

        return self::normalizeSchema($fallback);
    }

    public static function usesClassicComponents(array $schema): bool
    {
        return self::normalizeSchema($schema)['layout'] === 'classic';
    }

    /**
     * Return the parts of a schema that affect how a score is entered and
     * validated. Labels deliberately do not participate: renaming "P1" or a
     * CA heading must not make an otherwise compatible result profile conflict.
     */
    public static function scoringProfileSignature(mixed $schema): string
    {
        $normalized = self::normalizeSchema($schema);

        return json_encode([
            'layout' => $normalized['layout'],
            'ca_maxes' => $normalized['ca_maxes'],
            'exam_max' => $normalized['exam_max'],
            'psychomotor_maxes' => $normalized['psychomotor_maxes'],
            'quiz_max' => $normalized['quiz_max'],
            'note_copying_max' => $normalized['note_copying_max'],
            'comments_only' => $normalized['comments_only'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    }

    public static function hasMatchingScoringProfile(mixed $savedProfile, array $currentSchema): bool
    {
        $decoded = is_string($savedProfile) ? json_decode($savedProfile, true) : null;
        $profile = is_array($savedProfile) ? $savedProfile : (is_array($decoded) ? $decoded : null);

        // Records created before profile snapshots were introduced should keep
        // their visible CA columns instead of being redistributed blindly.
        if (! is_array($profile) || ! isset($profile['ca_maxes'])) {
            return true;
        }

        return self::scoringProfileSignature($profile) === self::scoringProfileSignature($currentSchema);
    }

    /**
     * Move an existing CA total into a newly configured set of CA slots.
     * This is used only for an active term after a school changes its layout,
     * preserving the entered total without assuming that a particular CA label
     * has a fixed mark allocation.
     */
    public static function redistributeBreakdown(mixed $rawBreakdown, array $schema, float $legacyCa = 0): array
    {
        $source = [];
        if (is_string($rawBreakdown)) {
            $decoded = json_decode($rawBreakdown, true);
            $source = is_array($decoded) ? $decoded : [];
        } elseif (is_array($rawBreakdown)) {
            $source = $rawBreakdown;
        }

        $enteredTotal = 0.0;
        for ($index = 0; $index < 5; $index++) {
            $value = array_key_exists($index, $source)
                ? $source[$index]
                : ($source['ca' . ($index + 1)] ?? 0);
            $enteredTotal += max(0, (float) $value);
        }
        $remaining = round($enteredTotal > 0 ? $enteredTotal : max(0, $legacyCa), 1);
        $maxes = self::normalizeSchema($schema)['ca_maxes'];
        $breakdown = [];

        for ($index = 0; $index < 5; $index++) {
            $slot = min($remaining, (float) ($maxes[$index] ?? 0));
            $breakdown[$index] = round($slot, 1);
            $remaining = round(max(0, $remaining - $breakdown[$index]), 1);
        }

        return $breakdown;
    }

    public static function componentsTotal(mixed $rawComponents, array $schema): int
    {
        if (! self::usesClassicComponents($schema)) {
            return 0;
        }

        $components = ClassicResultComponents::normalize($rawComponents, $schema);

        return array_sum($components['psychomotor']) + $components['quiz'] + $components['note_copying'];
    }

    public static function totalFromScores(
        mixed $rawBreakdown,
        float $legacyCa,
        float $exam,
        mixed $rawComponents,
        array $schema
    ): float {
        $normalized = self::normalizeSchema($schema);
        $breakdown = self::normalizeBreakdown($rawBreakdown, $normalized, $legacyCa);
        $examScore = max(0, min((float) $normalized['exam_max'], $exam));

        return round(min(100, self::breakdownTotal($breakdown) + $examScore + self::componentsTotal($rawComponents, $normalized)), 1);
    }

    public static function totalForResult(
        mixed $rawBreakdown,
        mixed $legacyCa,
        mixed $exam,
        mixed $rawComponents,
        mixed $savedProfile,
        array $fallbackSchema
    ): float {
        $schema = self::schemaForResult($savedProfile, $fallbackSchema);
        $breakdown = self::normalizeBreakdown($rawBreakdown, $schema, (float) ($legacyCa ?? 0));

        return self::totalFromScores(
            $breakdown,
            self::breakdownTotal($breakdown),
            (float) ($exam ?? 0),
            $rawComponents,
            $schema
        );
    }

    public static function activeCaIndices(array $schema): array
    {
        $indices = [];
        $caMaxes = self::normalizeSchema($schema)['ca_maxes'];
        foreach ($caMaxes as $index => $max) {
            if ((int) $max > 0) {
                $indices[] = (int) $index;
            }
        }

        if (empty($indices)) {
            $indices[] = 0;
        }

        return $indices;
    }

    public static function normalizeBreakdown(mixed $rawBreakdown, array $schema, float $legacyCa = 0): array
    {
        $normalizedSchema = self::normalizeSchema($schema);
        $caMaxes = $normalizedSchema['ca_maxes'];

        $source = [];
        if (is_string($rawBreakdown)) {
            $decoded = json_decode($rawBreakdown, true);
            if (is_array($decoded)) {
                $source = $decoded;
            }
        } elseif (is_array($rawBreakdown)) {
            $source = $rawBreakdown;
        }

        $breakdown = [];
        for ($i = 0; $i < 5; $i++) {
            $value = 0;

            if (array_key_exists($i, $source)) {
                $value = (float) $source[$i];
            } elseif (array_key_exists('ca'.($i + 1), $source)) {
                $value = (float) $source['ca'.($i + 1)];
            }

            $breakdown[$i] = round(max(0, min((float) $caMaxes[$i], $value)), 1);
        }

        if (self::breakdownTotal($breakdown) === 0.0 && $legacyCa > 0) {
            $remaining = max(0, $legacyCa);
            for ($i = 0; $i < 5; $i++) {
                if ($remaining <= 0) {
                    break;
                }
                $slot = min((float) $caMaxes[$i], $remaining);
                $breakdown[$i] = $slot;
                $remaining -= $slot;
            }
        }

        return $breakdown;
    }

    public static function breakdownTotal(array $breakdown): float
    {
        return round(array_sum(array_map(fn ($v) => (float) $v, $breakdown)), 1);
    }

    public static function formatScore(mixed $score): string
    {
        $value = round((float) $score, 1);

        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }

    public static function formatBreakdown(array $breakdown, array $schema): string
    {
        $parts = [];
        $normalizedSchema = self::normalizeSchema($schema);
        foreach (self::activeCaIndices($normalizedSchema) as $index) {
            $score = self::formatScore($breakdown[$index] ?? 0);
            $max = (int) ($normalizedSchema['ca_maxes'][$index] ?? 0);
            $label = (string) ($normalizedSchema['ca_labels'][$index] ?? ('CA'.($index + 1)));
            $parts[] = $label.': '.$score.'/'.$max;
        }

        return implode(', ', $parts);
    }
}
