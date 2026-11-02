<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class Catalogue {

	private const LIST_A = array(
		array( 'H5P.DragText', 'Drag the Words', 'text', true, 'fill-in' ),
		array( 'H5P.Blanks', 'Fill in the Blanks', 'text', true, 'fill-in' ),
		array( 'H5P.MarkTheWords', 'Mark the Words', 'text', true, 'choice' ),
		array( 'H5P.DragQuestion', 'Drag and Drop', 'image', true, 'matching' ),
		array( 'H5P.ImageHotspotQuestion', 'Find the Hotspot', 'image', true, 'other' ),
		array( 'H5P.ImageMultipleHotspotQuestion', 'Find Multiple Hotspots', 'image', true, 'other' ),
		array( 'H5P.ImageSequencing', 'Image Sequencing', 'order', true, 'sequencing' ),
		array( 'H5P.SortParagraphs', 'Sort the Paragraphs', 'order', true, 'sequencing' ),
		array( 'H5P.ImagePair', 'Image Pairing', 'image', false, 'matching' ),
		array( 'H5P.MultiMediaChoice', 'Image Choice', 'choice', true, 'choice' ),
		array( 'H5P.MultiChoice', 'Multiple Choice', 'choice', true, 'choice' ),
		array( 'H5P.SingleChoiceSet', 'Single Choice Set', 'choice', true, 'choice' ),
		array( 'H5P.TrueFalse', 'True / False', 'choice', true, 'true-false' ),
		array( 'H5P.Summary', 'Summary', 'text', false, 'choice' ),
		array( 'H5P.Dictation', 'Dictation', 'text', false, 'fill-in' ),
		array( 'H5P.Essay', 'Essay with keywords', 'text', false, 'long-fill-in' ),
		array( 'H5P.ArithmeticQuiz', 'Arithmetic Quiz', 'other', false, 'other' ),
	);

	private const LIST_B = array(
		array( 'H5P.BranchingScenario', 'Branching Scenario' ),
		array( 'H5P.InteractiveVideo', 'Interactive Video' ),
		array( 'H5P.CoursePresentation', 'Course Presentation' ),
		array( 'H5P.InteractiveBook', 'Interactive Book' ),
		array( 'H5P.Column', 'Column' ),
		array( 'H5P.Dialogcards', 'Dialog Cards' ),
		array( 'H5P.Flashcards', 'Flashcards' ),
		array( 'H5P.MemoryGame', 'Memory Game' ),
		array( 'H5P.Timeline', 'Timeline' ),
		array( 'H5P.Accordion', 'Accordion' ),
		array( 'H5P.ImageHotspots', 'Image Hotspots' ),
		array( 'H5P.Agamotto', 'Agamotto' ),
		array( 'H5P.Crossword', 'Crossword' ),
		array( 'H5P.FindTheWords', 'Find the Words' ),
		array( 'H5P.QuestionSet', 'Question Set' ),
		array( 'H5P.AudioRecorder', 'Audio Recorder' ),
		array( 'H5P.Chart', 'Chart' ),
	);

	public static function list_a(): array {
		$out = array();
		foreach ( self::LIST_A as $row ) {
			$out[] = self::entry( $row[0], $row[1], $row[2], $row[3], $row[4] );
		}
		return $out;
	}

	public static function list_b(): array {
		$out = array();
		foreach ( self::LIST_B as $row ) {
			$out[] = self::entry( $row[0], $row[1], 'content', false, '' );
		}
		return $out;
	}

	public static function more(): array {
		$known = array_merge( array_column( self::LIST_A, 0 ), array_column( self::LIST_B, 0 ) );
		$out   = array();
		foreach ( self::hub() as $name => $hub ) {
			if ( in_array( $name, $known, true ) ) {
				continue;
			}
			$out[] = self::entry( $name, (string) $hub['title'], 'hub', false, '' );
		}
		return $out;
	}

	public static function find( string $name ): ?array {
		foreach ( self::LIST_A as $row ) {
			if ( $row[0] === $name ) {
				return self::entry( $row[0], $row[1], $row[2], $row[3], $row[4] );
			}
		}
		return null;
	}

	public static function is_question_type( string $name ): bool {
		return in_array( $name, array_column( self::LIST_A, 0 ), true );
	}

	public static function title_of( string $name ): string {
		return self::title( $name ) ?? $name;
	}

	private static function title( string $name ): ?string {
		return match ( $name ) {
			'H5P.DragText'                      => __( 'Drag the Words', 'rooster-lms' ),
			'H5P.Blanks'                        => __( 'Fill in the Blanks', 'rooster-lms' ),
			'H5P.MarkTheWords'                  => __( 'Mark the Words', 'rooster-lms' ),
			'H5P.DragQuestion'                  => __( 'Drag and Drop', 'rooster-lms' ),
			'H5P.ImageHotspotQuestion'          => __( 'Find the Hotspot', 'rooster-lms' ),
			'H5P.ImageMultipleHotspotQuestion'  => __( 'Find Multiple Hotspots', 'rooster-lms' ),
			'H5P.ImageSequencing'               => __( 'Image Sequencing', 'rooster-lms' ),
			'H5P.SortParagraphs'                => __( 'Sort the Paragraphs', 'rooster-lms' ),
			'H5P.ImagePair'                     => __( 'Image Pairing', 'rooster-lms' ),
			'H5P.MultiMediaChoice'              => __( 'Image Choice', 'rooster-lms' ),
			'H5P.MultiChoice'                   => __( 'Multiple Choice', 'rooster-lms' ),
			'H5P.SingleChoiceSet'               => __( 'Single Choice Set', 'rooster-lms' ),
			'H5P.TrueFalse'                     => __( 'True / False', 'rooster-lms' ),
			'H5P.Summary'                       => __( 'Summary', 'rooster-lms' ),
			'H5P.Dictation'                     => __( 'Dictation', 'rooster-lms' ),
			'H5P.Essay'                         => __( 'Essay with keywords', 'rooster-lms' ),
			'H5P.ArithmeticQuiz'                => __( 'Arithmetic Quiz', 'rooster-lms' ),
			'H5P.BranchingScenario'             => __( 'Branching Scenario', 'rooster-lms' ),
			'H5P.InteractiveVideo'              => __( 'Interactive Video', 'rooster-lms' ),
			'H5P.CoursePresentation'            => __( 'Course Presentation', 'rooster-lms' ),
			'H5P.InteractiveBook'               => __( 'Interactive Book', 'rooster-lms' ),
			'H5P.Column'                        => __( 'Column', 'rooster-lms' ),
			'H5P.Dialogcards'                   => __( 'Dialog Cards', 'rooster-lms' ),
			'H5P.Flashcards'                    => __( 'Flashcards', 'rooster-lms' ),
			'H5P.MemoryGame'                    => __( 'Memory Game', 'rooster-lms' ),
			'H5P.Timeline'                      => __( 'Timeline', 'rooster-lms' ),
			'H5P.Accordion'                     => __( 'Accordion', 'rooster-lms' ),
			'H5P.ImageHotspots'                 => __( 'Image Hotspots', 'rooster-lms' ),
			'H5P.Agamotto'                      => __( 'Agamotto', 'rooster-lms' ),
			'H5P.Crossword'                     => __( 'Crossword', 'rooster-lms' ),
			'H5P.FindTheWords'                  => __( 'Find the Words', 'rooster-lms' ),
			'H5P.QuestionSet'                   => __( 'Question Set', 'rooster-lms' ),
			'H5P.AudioRecorder'                 => __( 'Audio Recorder', 'rooster-lms' ),
			'H5P.Chart'                         => __( 'Chart', 'rooster-lms' ),
			default                                 => null,
		};
	}

	private static function entry( string $name, string $title, string $category, bool $verify, string $xapi ): array {
		$installed = self::installed()[ $name ] ?? null;
		$hub       = self::hub()[ $name ] ?? null;
		return array(
			'name'         => $name,
			'title'        => self::title( $name ) ?? ( null !== $hub && '' !== (string) $hub['title'] ? (string) $hub['title'] : $title ),
			'category'     => $category,
			'verify'       => $verify && isset( Verify::LIBRARIES[ $name ] ),
			'xapi'         => $xapi,
			'installed'    => null === $installed ? null : $installed[0] . '.' . $installed[1] . '.' . $installed[2],
			'library'      => null === $installed ? '' : $name . ' ' . $installed[0] . '.' . $installed[1],
			'greek'        => null !== $installed && isset( self::greek()[ $installed[3] ] ),
			'wcag'         => Libraries::wcag( $name ),
			'icon'         => null === $hub ? '' : (string) $hub['icon'],
			'needs_engine' => null !== $hub && ! empty( $hub['needs_engine'] ),
			'source'       => isset( QuizSet::TYPES[ $name ] ) ? 'set' : ( isset( self::bundled()[ $name ] ) ? 'bundled' : 'hub' ),
			'get'          => null === $installed ? self::get_url( $name ) : '',
		);
	}

	public static function get_url( string $name ): string {
		if ( ! current_user_can( Admin\SettingsCards::CAP ) ) {
			return '';
		}
		$source = isset( QuizSet::TYPES[ $name ] ) ? 'set' : ( isset( self::bundled()[ $name ] ) ? 'bundled' : 'hub' );
		return Admin\SettingsCards::url() . '#' . Admin\SettingsCards::ANCHORS[ $source ];
	}

	private static ?array $versions = null;

	private static ?array $greek = null;

	private static ?array $hub = null;

	private static ?array $bundled = null;

	private static function installed(): array {
		if ( null === self::$versions ) {
			self::$versions = Engine::available() ? Libraries::installed_versions() : array();
		}
		return self::$versions;
	}

	private static function greek(): array {
		if ( null === self::$greek ) {
			self::$greek = array();
			if ( Engine::available() ) {
				foreach ( Db::col( 'SELECT library_id FROM %i WHERE language_code = %s', Db::table( 'h5p_libraries_languages' ), 'el' ) as $id ) {
					self::$greek[ (int) $id ] = true;
				}
			}
		}
		return self::$greek;
	}

	private static function hub(): array {
		if ( null === self::$hub ) {
			self::$hub = array();
			if ( Engine::available() ) {
				foreach ( Libraries::hub_types() as $row ) {
					self::$hub[ (string) $row['name'] ] = $row;
				}
			}
		}
		return self::$hub;
	}

	private static function bundled(): array {
		if ( null === self::$bundled ) {
			self::$bundled = array();
			foreach ( Libraries::bundled() as $library ) {
				self::$bundled[ (string) $library['name'] ] = true;
			}
		}
		return self::$bundled;
	}

	public static function reset(): void {
		self::$versions = null;
		self::$greek    = null;
		self::$hub      = null;
		self::$bundled  = null;
	}
}
