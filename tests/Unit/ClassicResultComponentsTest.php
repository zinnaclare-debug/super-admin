<?php

namespace Tests\Unit;

use App\Support\AssessmentSchema;
use App\Support\ClassicResultComponents;
use App\Support\ResultPdfTemplate;
use PHPUnit\Framework\TestCase;

class ClassicResultComponentsTest extends TestCase
{
    private function classicSchema(): array
    {
        return [
            'layout' => 'classic',
            'psychomotor_maxes' => [2, 2, 2, 2, 2],
            'quiz_max' => 5,
            'note_copying_max' => 5,
        ];
    }

    public function test_blank_classic_components_receive_the_school_defaults(): void
    {
        $components = ClassicResultComponents::normalize(null, $this->classicSchema());

        $this->assertSame([2, 2, 2, 2, 2], $components['psychomotor']);
        $this->assertSame(5, $components['quiz']);
        $this->assertSame(5, $components['note_copying']);
        $this->assertFalse($components['_initialized']);
    }

    public function test_an_initialized_all_zero_entry_stays_zero(): void
    {
        $components = ClassicResultComponents::normalize([
            'psychomotor' => [0, 0, 0, 0, 0],
            'quiz' => 0,
            'note_copying' => 0,
            '_initialized' => true,
        ], $this->classicSchema());

        $this->assertSame([0, 0, 0, 0, 0], $components['psychomotor']);
        $this->assertSame(0, $components['quiz']);
        $this->assertSame(0, $components['note_copying']);
        $this->assertTrue($components['_initialized']);
    }

    public function test_classic_profile_preserves_custom_labels_and_allocations(): void
    {
        $profile = [
            'ca_maxes' => [10, 10, 10, 5, 5],
            'ca_labels' => ['Test 1', 'Test 2', 'Project', 'CA 4', 'CA 5'],
            'exam_max' => 40,
            'psychomotor_maxes' => [2, 2, 2, 2, 2],
            'psychomotor_labels' => ['Neatness', 'Speech', 'Reading', 'Punctuality', 'Teamwork'],
            'quiz_max' => 5,
            'quiz_label' => 'Reading Quiz',
            'note_copying_max' => 5,
            'note_copying_label' => 'Note Taking',
        ];

        $this->assertNull(ResultPdfTemplate::validateScoreProfile($profile, 'classic'));

        $normalized = ResultPdfTemplate::normalizeScoreProfile($profile, 'classic');
        $this->assertSame([2, 2, 2, 2, 2], $normalized['psychomotor_maxes']);
        $this->assertSame('Neatness', $normalized['psychomotor_labels'][0]);
        $this->assertSame('Reading Quiz', $normalized['quiz_label']);
        $this->assertSame('Note Taking', $normalized['note_copying_label']);
    }

    public function test_result_total_uses_the_saved_classic_profile_and_components(): void
    {
        $total = AssessmentSchema::totalForResult(
            [20, 20, 0, 0, 0],
            40,
            40,
            ['psychomotor' => [2, 2, 2, 2, 2], 'quiz' => 5, 'note_copying' => 5, '_initialized' => true],
            [
                'layout' => 'classic',
                'ca_maxes' => [20, 20, 0, 0, 0],
                'exam_max' => 40,
                'psychomotor_maxes' => [2, 2, 2, 2, 2],
                'quiz_max' => 5,
                'note_copying_max' => 5,
            ],
            ['layout' => 'compact', 'ca_maxes' => [30, 0, 0, 0, 0], 'exam_max' => 70]
        );

        $this->assertSame(100.0, $total);
    }

    public function test_saved_components_are_recognized_as_entered_scores(): void
    {
        $this->assertTrue(ClassicResultComponents::hasEnteredScores([
            'psychomotor' => [0, 0, 0, 0, 0],
            'quiz' => 0,
            'note_copying' => 0,
            '_initialized' => true,
        ]));

        $this->assertFalse(ClassicResultComponents::hasEnteredScores([
            'psychomotor' => [0, 0, 0, 0, 0],
            'quiz' => 0,
            'note_copying' => 0,
        ]));
    }

    public function test_scoring_profile_signature_ignores_labels_but_detects_limit_changes(): void
    {
        $schema = [
            'layout' => 'classic',
            'ca_maxes' => [10, 10, 10, 10, 0],
            'exam_max' => 40,
            'psychomotor_maxes' => [2, 2, 2, 2, 2],
            'quiz_max' => 5,
            'note_copying_max' => 5,
        ];
        $renamed = [
            ...$schema,
            'ca_labels' => ['Test 1', 'Test 2', 'Test 3', 'Test 4', 'Test 5'],
            'psychomotor_labels' => ['Neatness', 'Reading', 'Speech', 'Teamwork', 'Punctuality'],
            'quiz_label' => 'Reading Quiz',
            'note_copying_label' => 'Note Taking',
        ];
        $differentLimits = [...$schema, 'ca_maxes' => [40, 0, 0, 0, 0]];

        $this->assertSame(
            AssessmentSchema::scoringProfileSignature($schema),
            AssessmentSchema::scoringProfileSignature($renamed)
        );
        $this->assertNotSame(
            AssessmentSchema::scoringProfileSignature($schema),
            AssessmentSchema::scoringProfileSignature($differentLimits)
        );
    }

    public function test_old_ca_total_is_redistributed_into_the_current_school_layout(): void
    {
        $breakdown = AssessmentSchema::redistributeBreakdown(
            [6, 6, 6, 6, 6],
            [
                'layout' => 'classic',
                'ca_maxes' => [40, 0, 0, 0, 0],
                'exam_max' => 40,
                'psychomotor_maxes' => [2, 2, 2, 2, 2],
                'quiz_max' => 5,
                'note_copying_max' => 5,
            ],
            30
        );

        $this->assertSame([30.0, 0.0, 0.0, 0.0, 0.0], $breakdown);
    }
}
