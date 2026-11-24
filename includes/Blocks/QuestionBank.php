<?php

namespace RoosterLMS\Blocks;

use RoosterLMS\Assessment\AttemptService;
use RoosterLMS\Assessment\Practice;
use RoosterLMS\Assessment\QuestionBlock;
use RoosterLMS\Assessment\QuestionView;
use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class QuestionBank {

	public const STORE = 'rooster-lms/question';

	public const STYLE = 'rooster-lms-question-bank';

	private const BLANK = "\u{2003}\u{2003}\u{2003}";

	private const BLANK_SHORT = "\u{2003}\u{2003}";

	public static function bank( QuestionView $view, QuestionBlock $question, array $words, array $attrs, string $kicker, int $post_id, ?\WP_Block $block ): string {
		$numeric = array();
		$short   = array();
		foreach ( $question->key->gaps as $gap ) {
			$uuid = (string) $gap['uuid'];
			if ( null !== $gap['number'] ) {
				$numeric[ $uuid ] = true;
				continue;
			}
			$lengths        = array_map( static fn( $a ): int => mb_strlen( trim( (string) $a ) ), $gap['answers'] );
			$short[ $uuid ] = array() !== $lengths && max( $lengths ) <= 3;
		}
		$uuids    = array_values( array_map( 'strval', $view->gaps ) );
		$name     = 'q[' . $view->uuid . ']';
		$slots    = array();
		$sentence = '';
		$parts    = preg_split( '/(\[\[\d{1,3}\]\])/', $view->text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$parts    = false === $parts ? array( $view->text ) : $parts;
		/* translators: %s: gap number. */
		$empty = __( 'Gap %s, empty', 'rooster-lms' );
		for ( $i = 0, $count = count( $parts ); $i < $count; $i++ ) {
			$part = $parts[ $i ];
			if ( 1 !== preg_match( '/^\[\[(\d{1,3})\]\]$/', $part, $m ) ) {
				$sentence .= $part;
				continue;
			}
			$n    = (int) $m[1];
			$uuid = $uuids[ $n - 1 ] ?? '';
			if ( '' === $uuid ) {
				$sentence .= '<span class="rooster-lms-gap-input is-missing">&#8230;</span>';
				continue;
			}
			if ( isset( $numeric[ $uuid ] ) ) {
				/* translators: %s: gap number. */
				$label = sprintf( __( 'Gap %s', 'rooster-lms' ), Format::number( $n ) );
				$gap   = '<input type="text" class="rooster-lms-gap-input rooster-lms-bank__input" name="' . esc_attr( $name . '[g][' . $uuid . ']' ) . '" size="6" maxlength="' . esc_attr( (string) AttemptService::TEXT_MAX ) . '" inputmode="decimal" autocomplete="off" aria-label="' . esc_attr( $label ) . '">';
			} else {
				$blank   = empty( $short[ $uuid ] ) ? self::BLANK : self::BLANK_SHORT;
				$slots[] = array(
					'uuid'  => $uuid,
					'n'     => Format::number( $n ),
					'blank' => $blank,
					'word'  => '',
					'w'     => -1,
				);
				$gap     = '<button type="button" class="rooster-lms-bank__gap" ' . wp_interactivity_data_wp_context( array( 'i' => count( $slots ) - 1 ) )
					. ' data-wp-on--click="actions.clear" data-wp-text="state.gapText" data-wp-bind--aria-label="state.gapLabel" data-wp-bind--aria-disabled="state.gapOff"'
					. ' aria-label="' . esc_attr( sprintf( $empty, Format::number( $n ) ) ) . '" aria-disabled="true">' . esc_html( $blank ) . '</button>';
			}
			$before = '';
			$after  = '';
			if ( 1 === preg_match( '/[(\[«“‘¿¡]+$/u', $sentence, $open ) ) {
				$before   = $open[0];
				$sentence = substr( $sentence, 0, -strlen( $before ) );
			}
			if ( isset( $parts[ $i + 1 ] ) && 1 === preg_match( '/^[.,;:!?…)\]»”’]+/u', $parts[ $i + 1 ], $close ) ) {
				$after           = $close[0];
				$parts[ $i + 1 ] = substr( $parts[ $i + 1 ], strlen( $after ) );
			}
			$sentence .= '' === $before && '' === $after ? $gap : '<span class="rooster-lms-bank__slot">' . $before . $gap . $after . '</span>';
		}
		$first = $slots[0]['n'] ?? '';
		/* translators: 1: a word of the word bank, 2: gap number. */
		$put  = __( 'Put “%1$s” in gap %2$s', 'rooster-lms' );
		$list = '';
		foreach ( array_values( $words ) as $w => $word ) {
			$list .= '<button type="button" class="rooster-lms-bank__word" ' . wp_interactivity_data_wp_context( array( 'w' => $w ) )
				. ' data-wp-on--click="actions.pick" data-wp-bind--disabled="state.wordLocked" data-wp-class--is-used="state.wordHeld" data-wp-bind--aria-disabled="state.wordOff" data-wp-bind--aria-label="state.wordLabel"'
				. ' aria-label="' . esc_attr( sprintf( $put, $word, $first ) ) . '" aria-disabled="false">' . esc_html( $word ) . '</button>';
		}
		$tries = Practice::tries( $attrs );
		$help  = wp_unique_id( 'rooster-lms-bank-help-' );
		$hint  = '';
		if ( isset( $view->meta['hint'] ) && '' !== (string) $view->meta['hint'] ) {
			$hint = '<details class="rooster-lms-quiz__hint-box"><summary>' . esc_html__( 'Hint', 'rooster-lms' ) . '</summary><div class="rooster-lms-quiz__hint-text">' . wp_kses_post( (string) $view->meta['hint'] ) . '</div></details>';
		}
		$legend = '' !== $kicker
			? '<legend class="rooster-lms-bank__kicker">' . esc_html( $kicker ) . '</legend>'
			: '<legend class="screen-reader-text">' . esc_html__( 'Practice question', 'rooster-lms' ) . '</legend>';
		$body   = '<form class="rooster-lms-bank" method="post" action="" novalidate data-wp-on--submit="actions.check">'
			. '<fieldset class="rooster-lms-bank__question" data-question="' . esc_attr( $view->uuid ) . '" data-type="gaps">' . $legend
			. QuizMarkup::image( (int) ( $view->meta['image'] ?? 0 ), 'question' ) . QuizMarkup::media( (int) ( $view->meta['media'] ?? 0 ) )
			. '<div class="rooster-lms-bank__sentence">' . $sentence . '</div>'
			. '<div class="rooster-lms-bank__words" role="group" aria-label="' . esc_attr_x( 'Words', 'the word bank of a fill-the-gaps question', 'rooster-lms' ) . '" aria-describedby="' . esc_attr( $help ) . '">' . $list . '</div>'
			. $hint . '</fieldset>'
			. '<div class="rooster-lms-bank__row">' . self::check_button()
			. '<p class="rooster-lms-bank__status" role="status" aria-live="polite" data-wp-text="context.status">' . esc_html( Practice::tries_text( $tries ) ) . '</p></div>'
			. '<p class="rooster-lms-bank__help" id="' . esc_attr( $help ) . '">' . esc_html__( 'Pick the words in order. Tap a filled gap to clear it.', 'rooster-lms' ) . '</p>'
			. '</form>';
		self::enqueue( true );
		return self::root( 'is-bank', $view, $block, self::context( $view, $tries, count( $uuids ), $post_id, $slots, $words ), $body );
	}

	public static function tries( QuestionView $view, string $form, array $attrs, int $post_id, ?\WP_Block $block ): string {
		$tries = Practice::tries( $attrs );
		$body  = '<form class="rooster-lms-quiz__form" method="post" action="" novalidate data-wp-on--submit="actions.check">'
			. $form
			. '<p class="rooster-lms-quiz__actions">' . self::check_button() . '</p>'
			. '<p class="rooster-lms-message rooster-lms-quiz__notice" role="status" aria-live="polite" data-wp-text="context.status">' . esc_html( Practice::tries_text( $tries ) ) . '</p>'
			. '</form>';
		self::enqueue( false );
		return self::root( 'is-tries', $view, $block, self::context( $view, $tries, count( $view->gaps ), $post_id, array(), array() ), $body );
	}

	private static function context( QuestionView $view, int $tries, int $gaps, int $post_id, array $slots, array $words ): array {
		return array(
			'postId'   => $post_id,
			'question' => $view->uuid,
			'tries'    => $tries,
			'try'      => 1,
			'busy'     => false,
			'done'     => false,
			'status'   => Practice::tries_text( $tries ),
			'gaps'     => $slots,
			'words'    => array_values( $words ),
			'messages' => array_merge(
				Interactivity::messages(),
				array(
					'checking' => __( 'Checking your answer…', 'rooster-lms' ),
					'fill'     => Practice::fill_message( $gaps ),
					/* translators: 1: a word of the word bank, 2: gap number. */
					'put'      => __( 'Put “%1$s” in gap %2$s', 'rooster-lms' ),
					/* translators: %s: a word of the word bank (no gap is empty). */
					'putNone'  => __( 'Put “%s” in a gap', 'rooster-lms' ),
					/* translators: 1: a word of the word bank, 2: the number of the gap it fills. */
					'used'     => __( '“%1$s”, in gap %2$s', 'rooster-lms' ),
					/* translators: %s: gap number. */
					'empty'    => __( 'Gap %s, empty', 'rooster-lms' ),
					/* translators: 1: gap number, 2: the word in the gap. */
					'clear'    => __( 'Clear gap %1$s: %2$s', 'rooster-lms' ),
					/* translators: 1: gap number, 2: the word in the gap (the question is answered: nothing to change). */
					'filled'   => __( 'Gap %1$s: %2$s', 'rooster-lms' ),
				)
			),
		);
	}

	private static function check_button(): string {
		return '<button type="submit" class="rooster-lms-button wp-element-button" data-wp-bind--aria-busy="context.busy" data-wp-bind--aria-disabled="context.done">' . esc_html__( 'Check', 'rooster-lms' ) . '</button>';
	}

	private static function root( string $variant, QuestionView $view, ?\WP_Block $block, array $context, string $body ): string {
		$wrapper = array(
			'class'               => 'rooster-lms-quiz rooster-lms-practice ' . $variant,
			'data-question'       => $view->uuid,
			'data-state'          => 'practice',
			'data-wp-interactive' => self::STORE,
		);
		return '<div ' . Markup::wrapper( 'question', $block, $wrapper ) . ' ' . wp_interactivity_data_wp_context( $context ) . '>' . $body . '</div>';
	}

	private static function enqueue( bool $bank ): void {
		Interactivity::quiz_config( true );
		BlockRegistry::enqueue_view_module( 'question' );
		Render\Question::styles();
		if ( ! $bank ) {
			return;
		}
		if ( ! wp_style_is( self::STYLE, 'registered' ) ) {
			$file = BlockRegistry::build_dir() . 'question/style-index.css';
			$dir  = wp_normalize_path( ROOSTER_LMS_DIR );
			$path = wp_normalize_path( $file );
			if ( ! is_file( $file ) || ! str_starts_with( $path, $dir ) ) {
				return;
			}
			$mtime = filemtime( $file );
			wp_register_style( self::STYLE, plugins_url( substr( $path, strlen( $dir ) ), ROOSTER_LMS_FILE ), array( \RoosterLMS\UI\Assets::UI_BASE, \RoosterLMS\UI\Assets::UI_BUTTON ), ROOSTER_LMS_VERSION . ( false === $mtime ? '' : '.' . $mtime ) );
			wp_style_add_data( self::STYLE, 'path', $file );
			wp_style_add_data( self::STYLE, 'rtl', 'replace' );
		}
		wp_enqueue_style( self::STYLE );
	}
}
