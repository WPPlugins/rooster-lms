<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Assessment\QuestionParser;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuestionView;
use RoosterLMS\Blocks\QuizMarkup;
use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class QuestionWidgets {

	public const MULTI_CHOICE    = 'H5P.MultiChoice';
	public const TRUE_FALSE      = 'H5P.TrueFalse';
	public const BLANKS          = 'H5P.Blanks';
	public const DRAG_TEXT       = 'H5P.DragText';
	public const SORT_PARAGRAPHS = 'H5P.SortParagraphs';
	public const DRAG_QUESTION   = 'H5P.DragQuestion';
	public const ADVANCED_TEXT   = 'H5P.AdvancedText';

	public const LIBRARIES = array( self::MULTI_CHOICE, self::TRUE_FALSE, self::BLANKS, self::DRAG_TEXT, self::SORT_PARAGRAPHS, self::DRAG_QUESTION, self::ADVANCED_TEXT );

	public const FILTER = 'rooster_lms_question_widgets';

	public const FIELDS = 'rooster-lms-quiz__widget-fields';

	public const OPTION        = 'rooster_lms_h5p_widgets';
	public const CACHE_VERSION = 3;

	private static ?array $cache = null;

	public static function reset(): void {
		self::$cache = null;
	}

	public static function forget(): void {
		self::$cache = null;
		delete_option( self::OPTION );
	}

	public static function warm(): void {
		self::cache();
	}

	public static function enabled(): bool {
		if ( ! Engine::available() ) {
			return false;
		}
		return (bool) apply_filters( 'rooster_lms_question_widgets', true );
	}

	public static function library_for( QuestionView $q ): ?string {
		switch ( $q->type ) {
			case QuestionType::SINGLE:
			case QuestionType::MULTIPLE:
				return array() !== $q->options ? self::MULTI_CHOICE : null;
			case QuestionType::TRUE_FALSE:
				return 2 === count( $q->options ) ? self::TRUE_FALSE : null;
			case QuestionType::GAPS:
				if ( array() === $q->gaps || array() === QuestionParser::markers( $q->text ) || str_contains( $q->text, '*' ) ) {
					return null;
				}
				$choices = is_array( $q->meta['choices'] ?? null ) ? array_values( array_filter( $q->meta['choices'], 'is_string' ) ) : array();
				if ( count( $choices ) < 2 ) {
					return self::BLANKS;
				}
				if ( ! empty( $q->meta['gap_inputs'] ) || ! empty( $q->meta['gap_reuse'] ) ) {
					return null;
				}
				foreach ( $choices as $word ) {
					if ( 1 === preg_match( '/[*:]/', $word ) ) {
						return null;
					}
				}
				return self::DRAG_TEXT;
			case QuestionType::ORDER:
				return count( $q->options ) >= 2 ? self::SORT_PARAGRAPHS : null;
			case QuestionType::MATCH:
				return array() !== $q->options && array() !== $q->targets ? self::DRAG_QUESTION : null;
		}
		return null;
	}

	public static function wanted( QuestionView $q, bool $quiz_default ): bool {
		$own = (string) ( $q->meta['interactive'] ?? '' );
		if ( 'off' === $own ) {
			return false;
		}
		return $quiz_default || 'on' === $own;
	}

	public static function libraries_for_types( array $types ): array {
		if ( ! self::enabled() ) {
			return array();
		}
		$out = array();
		foreach ( $types as $slug ) {
			$names = match ( (string) $slug ) {
				'single', 'multiple' => array( self::MULTI_CHOICE ),
				'truefalse' => array( self::TRUE_FALSE ),
				'gaps' => array( self::BLANKS, self::DRAG_TEXT ),
				'order' => array( self::SORT_PARAGRAPHS ),
				'match' => array( self::DRAG_QUESTION, self::ADVANCED_TEXT ),
				default => array(),
			};
			foreach ( $names as $name ) {
				if ( null !== self::installed( $name ) && ! in_array( $name, $out, true ) ) {
					$out[] = $name;
				}
			}
		}
		return $out;
	}

	public static function installed( string $name ): ?array {
		$row = self::cache()['libraries'][ $name ] ?? null;
		return is_array( $row ) && 4 === count( $row ) ? array_values( array_map( 'intval', $row ) ) : null;
	}

	public static function markup( QuestionView $q, string $field, array $value ): ?array {
		if ( ! self::enabled() ) {
			return null;
		}
		$library = self::library_for( $q );
		$version = null === $library ? null : self::installed( $library );
		if ( null === $library || null === $version ) {
			return null;
		}
		$built = match ( $library ) {
			self::MULTI_CHOICE => self::multi_choice( $q ),
			self::TRUE_FALSE => self::true_false( $q ),
			self::BLANKS => self::blanks( $q ),
			self::DRAG_TEXT => self::drag_text( $q ),
			self::SORT_PARAGRAPHS => self::sort_paragraphs( $q ),
			self::DRAG_QUESTION => self::drag_question( $q ),
		};
		$spec = array(
			'id'      => 'q-' . $q->uuid,
			'widget'  => match ( $library ) {
				self::MULTI_CHOICE => 'choice',
				self::TRUE_FALSE => 'truefalse',
				self::BLANKS => 'blanks',
				self::DRAG_TEXT => 'dragtext',
				self::SORT_PARAGRAPHS => 'sortparagraphs',
				self::DRAG_QUESTION => 'dragquestion',
			},
			'library' => $library . ' ' . $version[0] . '.' . $version[1],
			'params'  => $built['params'],
			'map'     => $built['map'],
		);
		$html = '<div class="rooster-lms-quiz__widget" data-rl-widget="' . esc_attr( (string) wp_json_encode( $spec, Text::JSON_FLAGS ) ) . '"' . Stage::attributes( $spec['id'] ) . '>'
			. '<div class="h5p-content" data-content-id="' . esc_attr( $spec['id'] ) . '"></div>'
			. '<div class="' . self::FIELDS . '" hidden>' . self::fields( $field, $value, $built['map'] ) . '</div>'
			. '</div>';
		return array(
			'html'    => $html,
			'library' => $library,
		);
	}

	private static function multi_choice( QuestionView $q ): array {
		$multi   = QuestionType::MULTIPLE === $q->type;
		$answers = array();
		$uuids   = array();
		foreach ( $q->options as $o ) {
			$answers[] = array(
				'text'            => QuizMarkup::image( $o->image, 'option' ) . $o->label,
				'correct'         => false,
				'tipsAndFeedback' => array(
					'tip'               => '',
					'chosenFeedback'    => '',
					'notChosenFeedback' => '',
				),
			);
			$uuids[]   = $o->uuid;
		}
		return array(
			'params' => array(
				'question'        => $q->text,
				'answers'         => $answers,
				'overallFeedback' => array( 'overallFeedback' => array() ),
				'behaviour'       => array(
					'enableRetry'                => false,
					'enableSolutionsButton'      => false,
					'enableCheckButton'          => false,
					'type'                       => $multi ? 'multi' : 'single',
					'singlePoint'                => false,
					'randomAnswers'              => false,
					'showSolutionsRequiresInput' => false,
					'confirmCheckDialog'         => false,
					'confirmRetryDialog'         => false,
					'autoCheck'                  => false,
					'passPercentage'             => 100,
					'showScorePoints'            => false,
				),
			),
			'map'    => array(
				'kind'    => 'choice',
				'multi'   => $multi,
				'options' => $uuids,
			),
		);
	}

	private static function true_false( QuestionView $q ): array {
		$first  = $q->options[0];
		$second = $q->options[1];
		return array(
			'params' => array(
				'question'  => $q->text,
				'correct'   => 'true',
				'l10n'      => array(
					'trueText'  => trim( wp_strip_all_tags( $first->label ) ),
					'falseText' => trim( wp_strip_all_tags( $second->label ) ),
				),
				'behaviour' => array(
					'enableRetry'           => false,
					'enableSolutionsButton' => false,
					'enableCheckButton'     => false,
					'confirmCheckDialog'    => false,
					'confirmRetryDialog'    => false,
					'autoCheck'             => false,
					'feedbackOnCorrect'     => '',
					'feedbackOnWrong'       => '',
				),
			),
			'map'    => array(
				'kind'    => 'true-false',
				'options' => array( $first->uuid, $second->uuid ),
			),
		);
	}

	private static function blanks( QuestionView $q ): array {
		$gaps = array();
		$text = self::replace_markers(
			$q,
			$gaps,
			static fn(): string => '*?*'
		);
		return array(
			'params' => array(
				'text'            => '',
				'questions'       => array( $text ),
				'overallFeedback' => array( 'overallFeedback' => array() ),
				'behaviour'       => array(
					'enableRetry'                => false,
					'allowRetryIfCorrect'        => false,
					'enableSolutionsButton'      => false,
					'enableCheckButton'          => false,
					'autoCheck'                  => false,
					'caseSensitive'              => false,
					'showSolutionsRequiresInput' => false,
					'separateLines'              => false,
					'confirmCheckDialog'         => false,
					'confirmRetryDialog'         => false,
					'acceptSpellingErrors'       => false,
				),
				/* translators: @num and @total are replaced by the library: the number of the blank and the number of blanks. */
				'inputLabel'      => __( 'Blank input @num of @total', 'rooster-lms' ),
			),
			'map'    => array(
				'kind' => 'fill-in',
				'gaps' => $gaps,
			),
		);
	}

	private static function drag_text( QuestionView $q ): array {
		$choices = array_values( array_filter( (array) $q->meta['choices'], 'is_string' ) );
		$count   = count( $choices );
		$gaps    = array();
		$words   = array();
		$text    = self::replace_markers(
			$q,
			$gaps,
			static function ( int $i ) use ( $choices, $count, &$words ): string {
				$word    = $choices[ $i % $count ];
				$words[] = $word;
				return '*' . $word . '*';
			}
		);
		$rest    = count( $words ) >= $count ? array() : array_slice( $choices, count( $words ) );
		$words   = array_merge( $words, $rest );
		$text = (string) preg_replace( '#<p\b[^>]*>#i', '', $text );
		$text = (string) preg_replace( '#</p>#i', "\n", $text );
		$text = (string) preg_replace( '#<br\s*/?>#i', "\n", $text );
		$text = trim( $text );
		return array(
			'params' => array(
				'taskDescription'      => '',
				'textField'            => $text,
				'distractors'          => implode( ' ', array_map( static fn( string $w ): string => '*' . $w . '*', $rest ) ),
				'overallFeedback'      => array( 'overallFeedback' => array() ),
				'behaviour'            => array(
					'enableRetry'           => false,
					'enableSolutionsButton' => false,
					'enableCheckButton'     => false,
					'instantFeedback'       => false,
				),
				/* translators: @index is replaced by the library: the number of the drop zone. */
				'dropZoneIndex'        => __( 'Drop Zone @index.', 'rooster-lms' ),
				/* translators: @index is replaced by the library: the number of the drop zone. */
				'empty'                => __( 'Drop Zone @index is empty.', 'rooster-lms' ),
				/* translators: @index and @draggable are replaced by the library: the number of the drop zone and the word in it. */
				'contains'             => __( 'Drop Zone @index contains draggable @draggable.', 'rooster-lms' ),
				/* translators: @index and @count are replaced by the library: the number of the word and the number of words. */
				'ariaDraggableIndex'   => __( '@index of @count draggables.', 'rooster-lms' ),
				'grabbed'              => __( 'Draggable is grabbed.', 'rooster-lms' ),
				'cancelledDragging'    => __( 'Cancelled dragging.', 'rooster-lms' ),
				'resetDropTitle'       => __( 'Reset drop', 'rooster-lms' ),
				'resetDropDescription' => __( 'Are you sure you want to reset this drop zone?', 'rooster-lms' ),
			),
			'map'    => array(
				'kind'  => 'fill-in',
				'gaps'  => $gaps,
				'words' => $words,
			),
		);
	}

	private static function sort_paragraphs( QuestionView $q ): array {
		$paragraphs = array();
		$uuids      = array();
		foreach ( $q->options as $o ) {
			$paragraphs[] = QuizMarkup::image( $o->image, 'option' ) . $o->label;
			$uuids[]      = $o->uuid;
		}
		return array(
			'params' => array(
				'taskDescription' => $q->text,
				'paragraphs'      => $paragraphs,
				'overallFeedback' => array( 'overallFeedback' => array() ),
				'behaviour'       => array(
					'scoringMode'               => 'positions',
					'applyPenalties'            => false,
					'duplicatesInterchangeable' => false,
					'addButtonsForMovement'     => true,
					'enableRetry'               => false,
					'enableSolutionsButton'     => false,
					'enableCheckButton'         => false,
				),
				'l10n'            => array(
					'up'       => __( 'Up', 'rooster-lms' ),
					'down'     => __( 'Down', 'rooster-lms' ),
					'disabled' => __( 'Disabled', 'rooster-lms' ),
				),
				'a11y'            => array(
					'listDescription'      => __( 'Sortable list of items.', 'rooster-lms' ),
					'paragraph'            => __( 'Item', 'rooster-lms' ),
					/* translators: @current and @total are replaced by the library: the item's position and the number of items. */
					'sevenOfNine'          => __( '@current of @total', 'rooster-lms' ),
					'currentPosition'      => __( 'Current position in the list', 'rooster-lms' ),
					'instructionsSelected' => __( 'Press the space bar to reorder', 'rooster-lms' ),
					'instructionsGrabbed'  => __( 'Press the up and down arrow keys to change the position, the space bar to drop, Escape to cancel', 'rooster-lms' ),
					'grabbed'              => __( 'Grabbed', 'rooster-lms' ),
					'moved'                => __( 'Moved', 'rooster-lms' ),
					'dropped'              => __( 'Dropped', 'rooster-lms' ),
					'reorderCancelled'     => __( 'Reorder cancelled', 'rooster-lms' ),
					'finalPosition'        => __( 'Final position', 'rooster-lms' ),
					'nextParagraph'        => __( 'Next item', 'rooster-lms' ),
				),
			),
			'map'    => array(
				'kind'    => 'sequencing',
				'options' => $uuids,
			),
		);
	}

	private static function drag_question( QuestionView $q ): array {
		$rows     = max( count( $q->options ), count( $q->targets ) );
		$label_px = 24;
		$row_px   = 64 + $label_px;
		$height   = $rows * $row_px + 8;
		$per_zone = max( 1, intdiv( $rows, max( 1, count( $q->targets ) ) ) );
		$zone_ids = array_map( 'strval', array_keys( $q->targets ) );
		$elements = array();
		$lefts    = array();
		foreach ( array_values( $q->options ) as $i => $o ) {
			$elements[] = array(
				'type'              => array(
					'library'      => 'H5P.AdvancedText 1.1',
					'params'       => array( 'text' => '<div>' . QuizMarkup::image( $o->image, 'option' ) . $o->label . '</div>' ),
					'subContentId' => $o->uuid,
				),
				'x'                 => 1,
				'y'                 => round( ( $i * $row_px + $label_px + 4 ) / $height * 100, 3 ),
				'width'             => 16.875,
				'height'            => 3.5,
				'dropZones'         => $zone_ids,
				'backgroundOpacity' => 100,
				'multiple'          => false,
			);
			$lefts[]    = $o->uuid;
		}
		$zones  = array();
		$rights = array();
		$geo    = array();
		foreach ( array_values( $q->targets ) as $i => $t ) {
			$y        = round( ( $i * $per_zone * $row_px + $label_px + 4 ) / $height * 100, 3 );
			$zones[]  = array(
				'label'             => '<div>' . QuizMarkup::image( $t->image, 'target' ) . $t->label . '</div>',
				'showLabel'         => true,
				'x'                 => 52,
				'y'                 => $y,
				'width'             => 18.125,
				'height'            => round( ( $per_zone * $row_px - $label_px - 8 ) / 16, 3 ),
				'correctElements'   => array(),
				'backgroundOpacity' => 100,
				'tipsAndFeedback'   => array(
					'tip'                 => '',
					'feedbackOnCorrect'   => '',
					'feedbackOnIncorrect' => '',
				),
				'single'            => false,
				'autoAlign'         => true,
			);
			$rights[] = $t->uuid;
			$geo[]    = array(
				'x' => 53,
				'y' => round( $y + 1, 3 ),
			);
		}
		return array(
			'params' => array(
				'question'        => array(
					'settings' => array(
						'questionTitle' => $q->text,
						'size'          => array(
							'width'  => 620,
							'height' => $height,
						),
					),
					'task'     => array(
						'elements'  => $elements,
						'dropZones' => $zones,
					),
				),
				'overallFeedback' => array( 'overallFeedback' => array() ),
				'behaviour'       => array(
					'enableRetry'            => false,
					'enableCheckButton'      => false,
					'singlePoint'            => false,
					'applyPenalties'         => false,
					'enableScoreExplanation' => false,
					'dropZoneHighlighting'   => 'always',
					'autoAlignSpacing'       => 2,
					'enableFullScreen'       => false,
					'showScorePoints'        => false,
					'showTitle'              => true,
					'dragHandleVisibility'   => true,
				),
				/* translators: {num} and {total} are replaced by the library: the item's number and the number of items. */
				'grabbablePrefix' => __( 'Item {num} of {total}.', 'rooster-lms' ),
				/* translators: {num} is replaced by the library: the number of the drop zone. */
				'grabbableSuffix' => __( 'Placed in drop zone {num}.', 'rooster-lms' ),
				/* translators: {num} and {total} are replaced by the library: the drop zone's number and the number of drop zones. */
				'dropzonePrefix'  => __( 'Drop zone {num} of {total}.', 'rooster-lms' ),
				'noDropzone'      => __( 'No drop zone.', 'rooster-lms' ),
			),
			'map'    => array(
				'kind'    => 'matching',
				'swap'    => true,
				'options' => $lefts,
				'targets' => $rights,
				'zones'   => $geo,
			),
		);
	}

	private static function replace_markers( QuestionView $q, array &$gaps, callable $marker ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/\[\[(\d{1,3})\]\]/',
			static function ( array $m ) use ( $q, &$gaps, &$i, $marker ): string {
				$uuid = $q->gaps[ (int) $m[1] - 1 ] ?? '';
				if ( '' === $uuid ) {
					return '…';
				}
				$gaps[] = (string) $uuid;
				return $marker( $i++ );
			},
			$q->text
		);
	}

	private static function fields( string $name, array $value, array $map ): string {
		$html = '';
		if ( 'sequencing' === $map['kind'] ) {
			$stored = array_values( array_filter( array_map( 'strval', (array) ( $value['o'] ?? array() ) ), static fn( string $u ): bool => in_array( $u, $map['options'], true ) ) );
			$order  = array_merge( $stored, array_values( array_diff( $map['options'], $stored ) ) );
			foreach ( $order as $uuid ) {
				$html .= '<input type="hidden" name="' . esc_attr( $name . '[o][]' ) . '" value="' . esc_attr( $uuid ) . '">';
			}
			return $html;
		}
		if ( 'matching' === $map['kind'] ) {
			$given = is_array( $value['m'] ?? null ) ? $value['m'] : array();
			foreach ( $map['options'] as $uuid ) {
				$saved = is_string( $given[ $uuid ] ?? null ) && in_array( $given[ $uuid ], $map['targets'], true ) ? $given[ $uuid ] : '';
				$html .= '<input type="hidden" name="' . esc_attr( $name . '[m][' . $uuid . ']' ) . '" value="' . esc_attr( $saved ) . '">';
			}
			return $html;
		}
		if ( 'fill-in' === $map['kind'] ) {
			$given = is_array( $value['g'] ?? null ) ? $value['g'] : array();
			foreach ( $map['gaps'] as $uuid ) {
				$saved = is_string( $given[ $uuid ] ?? null ) ? $given[ $uuid ] : '';
				$html .= '<input type="hidden" name="' . esc_attr( $name . '[g][' . $uuid . ']' ) . '" value="' . esc_attr( $saved ) . '">';
			}
			return $html;
		}
		$multi  = ! empty( $map['multi'] );
		$chosen = array_map( 'strval', (array) ( $value['o'] ?? array() ) );
		foreach ( $map['options'] as $uuid ) {
			$html .= '<input type="' . ( $multi ? 'checkbox' : 'radio' ) . '" name="' . esc_attr( $multi ? $name . '[]' : $name ) . '" value="' . esc_attr( $uuid ) . '"' . checked( in_array( $uuid, $chosen, true ), true, false ) . ' tabindex="-1">';
		}
		return $html;
	}

	public static function enqueue( array $names ): void {
		if ( in_array( self::DRAG_QUESTION, $names, true ) ) {
			$names[] = self::ADVANCED_TEXT;
		}
		$deps = array();
		foreach ( array_unique( $names ) as $name ) {
			foreach ( self::dependencies( (string) $name ) as $dep ) {
				$deps[ $dep['folder'] ] = $dep;
			}
		}
		if ( array() !== $deps ) {
			Player::enqueue_libraries( array_values( $deps ), true );
		}
	}

	public static function dependencies( string $name ): array {
		$list = self::cache()['deps'][ $name ] ?? array();
		return is_array( $list ) ? $list : array();
	}

	private static function cache(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$stored = get_option( self::OPTION );
		if ( is_array( $stored ) && self::CACHE_VERSION === ( $stored['v'] ?? 0 ) && is_array( $stored['libraries'] ?? null ) && is_array( $stored['deps'] ?? null ) ) {
			self::$cache = $stored;
			return self::$cache;
		}
		self::$cache = self::build();
		update_option( self::OPTION, self::$cache, true );
		return self::$cache;
	}

	private static function build(): array {
		$rows     = array();
		$requires = array();
		foreach ( Db::rows( 'SELECT id, name, major_version, minor_version, patch_version, preloaded_js, preloaded_css FROM %i', Db::table( 'h5p_libraries' ) ) as $row ) {
			$rows[ (int) $row['id'] ] = $row;
		}
		foreach ( Db::rows( "SELECT library_id, required_library_id FROM %i WHERE dependency_type = 'preloaded' ORDER BY library_id, required_library_id", Db::table( 'h5p_libraries_libraries' ) ) as $row ) {
			$requires[ (int) $row['library_id'] ][] = (int) $row['required_library_id'];
		}
		$libraries = array();
		$deps      = array();
		foreach ( self::LIBRARIES as $name ) {
			$newest = null;
			foreach ( $rows as $id => $row ) {
				if ( (string) $row['name'] !== $name ) {
					continue;
				}
				$version = array( (int) $row['major_version'], (int) $row['minor_version'], (int) $row['patch_version'], (int) $id );
				if ( null === $newest || array_slice( $version, 0, 3 ) > array_slice( $newest, 0, 3 ) ) {
					$newest = $version;
				}
			}
			if ( null === $newest ) {
				continue;
			}
			$libraries[ $name ] = $newest;
			$order              = array();
			$seen               = array();
			self::visit( $newest[3], $rows, $requires, $order, $seen );
			$list = array();
			foreach ( $order as $id ) {
				$row    = $rows[ $id ];
				$list[] = array(
					'folder' => Paths::library_folder( (string) $row['name'], (int) $row['major_version'], (int) $row['minor_version'] ),
					'name'   => (string) $row['name'],
					'js'     => Player::files( (string) $row['preloaded_js'] ),
					'css'    => Player::files( (string) $row['preloaded_css'] ),
				);
			}
			$deps[ $name ] = $list;
		}
		return array(
			'v'         => self::CACHE_VERSION,
			'libraries' => $libraries,
			'deps'      => $deps,
		);
	}

	private static function visit( int $id, array $rows, array $requires, array &$order, array &$seen ): void {
		if ( isset( $seen[ $id ] ) || ! isset( $rows[ $id ] ) ) {
			return;
		}
		$seen[ $id ] = true;
		foreach ( $requires[ $id ] ?? array() as $required ) {
			self::visit( $required, $rows, $requires, $order, $seen );
		}
		$order[] = $id;
	}
}
