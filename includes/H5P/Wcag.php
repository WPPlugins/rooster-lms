<?php

namespace RoosterLMS\H5P;

defined( 'ABSPATH' ) || exit;

final class Wcag {

	public const UNKNOWN = 0;
	public const PASSES  = 1;
	public const PARTIAL = 2;
	public const FAILS   = 3;

	private const TABLE = array(
		'H5P.Accordion'                    => self::PASSES,
		'H5P.ArithmeticQuiz'               => self::PASSES,
		'H5P.AudioRecorder'                => self::PASSES,
		'H5P.Blanks'                       => self::PASSES,
		'H5P.BranchingScenario'            => self::PASSES,
		'H5P.Collage'                      => self::PASSES,
		'H5P.Column'                       => self::PASSES,
		'H5P.CornellNotes'                 => self::PASSES,
		'H5P.Crossword'                    => self::PASSES,
		'H5P.Dialogcards'                  => self::PASSES,
		'H5P.Dictation'                    => self::PASSES,
		'H5P.DocumentationTool'            => self::PASSES,
		'H5P.GameMap'                      => self::PASSES,
		'H5P.GuessTheAnswer'               => self::PASSES,
		'H5P.ImageHotspots'                => self::PASSES,
		'H5P.ImageSlider'                  => self::PASSES,
		'H5P.InteractiveBook'              => self::PASSES,
		'H5P.InteractiveVideo'             => self::PASSES,
		'H5P.KewArCode'                    => self::PASSES,
		'H5P.MultiMediaChoice'             => self::PASSES,
		'H5P.SingleChoiceSet'              => self::PASSES,
		'H5P.SortParagraphs'               => self::PASSES,
		'H5P.StructureStrip'               => self::PASSES,
		'H5P.Summary'                      => self::PASSES,
		'H5P.ThreeImage'                   => self::PASSES,
		'H5P.Audio'                        => self::PARTIAL,
		'H5P.Chart'                        => self::PARTIAL,
		'H5P.CoursePresentation'           => self::PARTIAL,
		'H5P.DragQuestion'                 => self::PARTIAL,
		'H5P.DragText'                     => self::PARTIAL,
		'H5P.Essay'                        => self::PARTIAL,
		'H5P.Flashcards'                   => self::PARTIAL,
		'H5P.MarkTheWords'                 => self::PARTIAL,
		'H5P.MemoryGame'                   => self::PARTIAL,
		'H5P.MultiChoice'                  => self::PARTIAL,
		'H5P.QuestionSet'                  => self::PARTIAL,
		'H5P.TrueFalse'                    => self::PARTIAL,
		'H5P.AdvancedBlanks'               => self::FAILS,
		'H5P.AdventCalendar'               => self::FAILS,
		'H5P.Agamotto'                     => self::FAILS,
		'H5P.ARScavenger'                  => self::FAILS,
		'H5P.ImageHotspotQuestion'         => self::FAILS,
		'H5P.ImageJuxtaposition'           => self::FAILS,
		'H5P.ImageMultipleHotspotQuestion' => self::FAILS,
		'H5P.ImageSequencing'              => self::FAILS,
		'H5P.InfoWall'                     => self::FAILS,
		'H5P.PersonalityQuiz'              => self::FAILS,
		'H5P.Questionnaire'                => self::FAILS,
		'H5P.SpeakTheWords'                => self::FAILS,
		'H5P.SpeakTheWordsSet'             => self::FAILS,
		'H5P.Timeline'                     => self::FAILS,
		'H5P.TwitterUserFeed'              => self::FAILS,
	);

	public static function status( string $machine_name ): int {
		return self::TABLE[ $machine_name ] ?? self::UNKNOWN;
	}

	public static function label( int $status ): string {
		return match ( $status ) {
			self::PASSES => __( 'Accessible', 'rooster-lms' ),
			self::PARTIAL => __( 'Partly accessible', 'rooster-lms' ),
			self::FAILS => __( 'Not accessible', 'rooster-lms' ),
			default => __( 'Not checked', 'rooster-lms' ),
		};
	}

	public static function variant( int $status ): string {
		return match ( $status ) {
			self::PASSES => 'success',
			self::PARTIAL => 'warning',
			self::FAILS => 'destructive',
			default => 'mono',
		};
	}

	public static function table(): array {
		return self::TABLE;
	}
}
