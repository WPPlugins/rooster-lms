<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class Practice {

	public const RATE_LIMIT = 120;

	public const RATE_SUBJECT = 'practice';

	public const TRIES_MAX = 20;

	public const REVIEW = 'review';

	public const TRIES = 'tries';

	public const BANK = 'bank';

	public static function shows_in( ?\WP_Post $post ): bool {
		return ! ( $post instanceof \WP_Post && PostTypes::QUIZ === $post->post_type );
	}

	public static function from_attributes( array $attrs ): ?QuestionBlock {
		$markup = serialize_block(
			array(
				'blockName'    => QuestionParser::BLOCK,
				'attrs'        => $attrs,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
		$survey = 'rating' === (string) ( $attrs['qtype'] ?? '' );
		return Services::question_parser()->parse( $markup, $survey )['blocks'][0] ?? null;
	}

	public static function in_post( int $post_id, string $uuid ): ?QuestionBlock {
		$item = self::item( $post_id, $uuid );
		return null === $item ? null : $item['question'];
	}

	public static function item( int $post_id, string $uuid ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! self::shows_in( $post ) || ! ( is_post_publicly_viewable( $post ) || current_user_can( 'read_post', (int) $post->ID ) ) ) {
			return null;
		}
		$uuid = QuestionParser::uuid( $uuid );
		if ( '' === $uuid ) {
			return null;
		}
		$content = (string) $post->post_content;
		$blocks  = self::question_blocks( parse_blocks( $content ) );
		foreach ( Services::question_parser()->parse( $content )['blocks'] as $block ) {
			if ( $block->uuid !== $uuid ) {
				continue;
			}
			foreach ( $blocks as $attrs ) {
				if ( QuestionParser::uuid( $attrs['uuid'] ?? null ) === $uuid ) {
					return array(
						'question' => $block,
						'attrs'    => $attrs,
					);
				}
			}
			return array(
				'question' => $block,
				'attrs'    => array(),
			);
		}
		foreach ( $blocks as $attrs ) {
			$ref = self::quiz_ref( $attrs );
			if ( null !== $ref && $ref['question'] === $uuid ) {
				$quiz = self::from_quiz( $ref['post'], $ref['question'] );
				return null === $quiz ? null : array(
					'question' => $quiz['question'],
					'attrs'    => $attrs,
				);
			}
		}
		return null;
	}

	public static function quiz_ref( array $attrs ): ?array {
		$post = is_numeric( $attrs['quizPost'] ?? null ) ? (int) $attrs['quizPost'] : 0;
		$uuid = QuestionParser::uuid( $attrs['quizQuestion'] ?? null );
		return $post > 0 && '' !== $uuid ? array(
			'post'     => $post,
			'question' => $uuid,
		) : null;
	}

	public static function from_quiz( int $quiz_post, string $uuid ): ?array {
		$uuid = QuestionParser::uuid( $uuid );
		$post = $quiz_post > 0 ? get_post( $quiz_post ) : null;
		if ( '' === $uuid || ! $post instanceof \WP_Post || PostTypes::QUIZ !== $post->post_type || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return null;
		}
		$unit_id = Services::unit_repo()->id_for_post( (int) $post->ID );
		$unit    = $unit_id > 0 ? ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null ) : null;
		if ( null === $unit || UnitType::QUIZ !== $unit->type ) {
			return null;
		}
		$list  = Services::quiz_repo()->questions( $unit_id );
		$found = null;
		foreach ( $list as $i => $row ) {
			if ( $row['uuid'] === $uuid ) {
				$found = $row + array( 'n' => $i + 1 );
				break;
			}
		}
		if ( null === $found ) {
			return null;
		}
		$display = Services::quiz_repo()->displays( $unit_id, array( $found['id'] => $found['version_id'] ), '' )[ $found['id'] ] ?? null;
		$version = Services::quiz_repo()->versions( array( $found['version_id'] ) )[ $found['version_id'] ] ?? null;
		if ( null === $display || null === $version || $display->type !== $version['key']->type ) {
			return null;
		}
		$course = '';
		foreach ( Services::curriculum_repo()->placements_for_units( array( $unit_id ) )[ $unit_id ] ?? array() as $item ) {
			$title = Services::posts()->titles( ObjectType::COURSE, array( $item->course_id ) )[ $item->course_id ] ?? null;
			if ( null !== $title && $title['post_id'] > 0 ) {
				$course = (string) $title['title'];
				break;
			}
		}
		return array(
			'question' => new QuestionBlock( $uuid, $display->type, (float) $version['points'], $version['key'], $display->options, $display->text, $display->explanation, 0, null, $display->meta ),
			'course'   => $course,
			'position' => (int) $found['n'],
			'total'    => count( $list ),
		);
	}

	public static function kicker( array $quiz ): string {
		if ( '' === $quiz['course'] ) {
			/* translators: 1: question number, 2: number of questions. */
			return sprintf( __( 'Question %1$s of %2$s', 'rooster-lms' ), Format::number( $quiz['position'] ), Format::number( $quiz['total'] ) );
		}
		/* translators: 1: a course's title, 2: the question's number in its quiz, 3: the quiz's number of questions. */
		return sprintf( __( '%1$s · Question %2$s of %3$s', 'rooster-lms' ), $quiz['course'], Format::number( $quiz['position'] ), Format::number( $quiz['total'] ) );
	}

	public static function presentation( array $attrs, QuestionBlock $block ): string {
		if ( QuestionType::GAPS !== $block->type || ! self::checkable( $block ) ) {
			return self::REVIEW;
		}
		if ( 'bank' === ( $attrs['gapWords'] ?? '' ) && array() !== self::bank_words( $attrs, $block ) ) {
			return self::BANK;
		}
		return self::tries( $attrs ) > 0 ? self::TRIES : self::REVIEW;
	}

	public static function tries( array $attrs ): int {
		return max( 0, min( self::TRIES_MAX, is_numeric( $attrs['tries'] ?? null ) ? (int) $attrs['tries'] : 0 ) );
	}

	public static function bank_words( array $attrs, QuestionBlock $block ): array {
		$answers = array();
		foreach ( $block->key->gaps as $gap ) {
			if ( null === $gap['number'] && array() !== $gap['answers'] ) {
				$answers[] = trim( (string) $gap['answers'][0] );
			}
		}
		if ( array() === $answers ) {
			return array();
		}
		$given = array();
		foreach ( array_slice( array_values( (array) ( $attrs['bankWords'] ?? array() ) ), 0, 50 ) as $word ) {
			if ( is_string( $word ) && '' !== trim( $word ) ) {
				$given[] = mb_substr( trim( $word ), 0, 200 );
			}
		}
		if ( array() === $given ) {
			$words = array_values( array_filter( (array) ( $block->meta['choices'] ?? array() ), static fn( $w ): bool => is_string( $w ) && '' !== trim( $w ) ) );
			return count( $words ) >= 2 ? $words : array();
		}
		$fold  = static fn( string $w ): string => Normaliser::fold( $w, true, true );
		$have  = array_count_values( array_map( $fold, $given ) );
		$added = array();
		foreach ( $answers as $answer ) {
			$key = $fold( $answer );
			if ( ( $have[ $key ] ?? 0 ) > 0 ) {
				--$have[ $key ];
				continue;
			}
			$added[] = array( $key, $answer );
		}
		usort( $added, static fn( array $a, array $b ): int => strcmp( $a[0], $b[0] ) );
		$words = array_merge( $given, array_column( $added, 1 ) );
		return count( $words ) >= 2 ? $words : array();
	}

	public static function key_words( QuestionKey $key ): array {
		$out = array();
		foreach ( $key->gaps as $gap ) {
			if ( array() !== $gap['answers'] ) {
				$out[ (string) $gap['uuid'] ] = trim( (string) $gap['answers'][0] );
			} elseif ( null !== $gap['number'] ) {
				$value                        = (float) $gap['number']['value'];
				$out[ (string) $gap['uuid'] ] = number_format_i18n( $value, floor( $value ) === $value ? 0 : 2 );
			}
		}
		return $out;
	}

	public static function fill_message( int $gaps ): string {
		if ( $gaps <= 1 ) {
			return __( 'Fill the gap first.', 'rooster-lms' );
		}
		return 2 === $gaps ? __( 'Fill both gaps first.', 'rooster-lms' ) : __( 'Fill every gap first.', 'rooster-lms' );
	}

	public static function tries_text( int $tries ): string {
		/* translators: %s: how many tries the visitor has (before the first check). */
		return $tries > 0 ? sprintf( _n( '%s try left', '%s tries left', $tries, 'rooster-lms' ), Format::number( $tries ) ) : '';
	}

	public static function check_tries( QuestionBlock $block, $answer, int $tries, int $nth ): array {
		if ( QuestionType::GAPS !== $block->type || ! self::checkable( $block ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_checkable' ) );
		}
		$tries    = max( 0, min( self::TRIES_MAX, $tries ) );
		$nth      = max( 1, $nth );
		$response = ResponseValidator::response( $block->key, $answer, array(), array() );
		$given    = is_array( $response['g'] ?? null ) ? $response['g'] : array();
		foreach ( $block->key->gaps as $gap ) {
			if ( '' === trim( (string) ( $given[ (string) $gap['uuid'] ] ?? '' ) ) ) {
				return array(
					'verdict' => 'empty',
					'status'  => self::fill_message( count( $block->key->gaps ) ),
					'done'    => false,
					'left'    => $tries > 0 ? max( 0, $tries - $nth + 1 ) : null,
				);
			}
		}
		$graded = Services::grader()->grade( $block->key, $block->points, $response );
		if ( AnswerVerdict::CORRECT === $graded->verdict ) {
			return array(
				'verdict' => 'correct',
				'status'  => __( 'Correct.', 'rooster-lms' ),
				'done'    => true,
				'left'    => $tries > 0 ? max( 0, $tries - $nth ) : null,
			);
		}
		$verdict = $graded->verdict->slug();
		if ( 0 === $tries ) {
			return array(
				'verdict' => $verdict,
				'status'  => __( 'Not quite. Try again.', 'rooster-lms' ),
				'done'    => false,
				'left'    => null,
			);
		}
		$left = max( 0, $tries - $nth );
		if ( $left > 0 ) {
			return array(
				'verdict' => $verdict,
				/* translators: %s: how many tries are left after a wrong answer. */
				'status'  => sprintf( _n( 'Not quite. %s try left.', 'Not quite. %s tries left.', $left, 'rooster-lms' ), Format::number( $left ) ),
				'done'    => false,
				'left'    => $left,
			);
		}
		$key = self::key_words( $block->key );
		return array(
			'verdict' => $verdict,
			/* translators: %s: the words that fill the gaps, in order, separated by commas. */
			'status'  => sprintf( __( 'The answer: %s.', 'rooster-lms' ), implode( _x( ', ', 'between the words of a revealed answer', 'rooster-lms' ), array_values( $key ) ) ),
			'done'    => true,
			'left'    => 0,
			'key'     => $key,
		);
	}

	public static function checkable( QuestionBlock $block ): bool {
		return ! in_array( $block->type, array( QuestionType::ESSAY, QuestionType::RATING, QuestionType::H5P ), true ) && $block->key->is_gradable();
	}

	public static function view( QuestionBlock $block ): QuestionView {
		$d       = $block->display();
		$type    = $d->type;
		$seed    = wp_generate_password( 16, false );
		$options = array();
		$targets = array();
		foreach ( $d->options as $option ) {
			$view = new OptionView( (string) $option['uuid'], wp_kses_post( (string) $option['label'] ), (int) ( $option['image'] ?? 0 ) );
			if ( 1 === (int) $option['side'] ) {
				$targets[] = $view;
			} else {
				$options[] = $view;
			}
		}
		if ( QuestionType::ORDER === $type || QuestionType::HOTSPOT === $type ) {
			$options = Seeded::shuffle( $options, $seed . '|' . $block->uuid );
		}
		if ( QuestionType::MATCH === $type || QuestionType::LABEL === $type ) {
			$targets = Seeded::shuffle( $targets, $seed . '|t|' . $block->uuid );
		}
		$meta = QuizRepository::view_meta( $d, $block->key );
		unset( $meta['stimulus'], $meta['required'] );
		return new QuestionView( 0, $block->uuid, $type, $block->points, wp_kses_post( $d->text ), $options, $targets, count( QuestionParser::markers( $d->text ) ), QuestionType::GAPS === $type ? array_values( $d->gaps ) : array(), $meta );
	}

	public static function check( QuestionBlock $block, $answer ): array {
		if ( ! self::checkable( $block ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_checkable' ) );
		}
		$display = $block->display();
		$sides   = array( array(), array() );
		foreach ( $display->options as $option ) {
			$sides[ 1 === (int) $option['side'] ? 1 : 0 ][ (string) $option['uuid'] ] = true;
		}
		$response = ResponseValidator::response( $block->key, $answer, $sides[0], $sides[1] );
		$graded   = Services::grader()->grade( $block->key, $block->points, $response );
		$label    = QuizTry::verdict_label( $graded->verdict );
		$review   = Services::review()->question(
			self::view( $block ),
			array(
				'response'      => $response,
				'explanation'   => $display->explanation,
				'verdict_label' => $label,
			),
			$graded,
			ReviewMode::FULL,
			$block->key
		);
		return array(
			'html'     => '<div class="rooster-lms-review rooster-lms-quiz__try-review" data-status="practice">'
				. '<h3 class="rooster-lms-quiz__try-heading" tabindex="-1">' . esc_html__( 'Your answer', 'rooster-lms' ) . '</h3>'
				. $review . '<p class="rooster-lms-quiz__try-note">' . esc_html__( 'Nothing was saved.', 'rooster-lms' ) . '</p>'
				. '<p class="rooster-lms-quiz__actions"><button type="button" class="rooster-lms-button wp-element-button" data-rl-try-again>' . esc_html__( 'Try again', 'rooster-lms' ) . '</button></p></div>',
			'verdicts' => array(
				$block->uuid => array(
					'verdict' => $graded->verdict->slug(),
					'label'   => $label,
				),
			),
		);
	}

	private static function question_blocks( array $blocks ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( QuestionParser::BLOCK === ( $block['blockName'] ?? null ) ) {
				$out[] = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$out = array_merge( $out, self::question_blocks( $block['innerBlocks'] ) );
			}
		}
		return $out;
	}

	public static function rate_limit(): int {
		return max( 1, (int) apply_filters( 'rooster_lms_practice_rate_limit', self::RATE_LIMIT ) );
	}
}
