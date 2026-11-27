<?php

namespace RoosterLMS\Blocks;

use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\AttemptRule;
use RoosterLMS\Assessment\AttemptService;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuestionView;
use RoosterLMS\Assessment\QuizSettings;
use RoosterLMS\Assessment\QuizView;
use RoosterLMS\Domain\Services;
use RoosterLMS\H5P\Engine;
use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class QuizMarkup {

	public static function gap_uuids( QuizView $view, array $versions ): array {
		$wanted = array();
		$out    = array();
		foreach ( $view->questions as $q ) {
			if ( QuestionType::GAPS !== $q->type ) {
				continue;
			}
			if ( array() !== $q->gaps ) {
				$out[ $q->uuid ] = array_values( array_map( 'strval', $q->gaps ) );
			} elseif ( isset( $versions[ $q->id ] ) ) {
				$wanted[ $q->uuid ] = (int) $versions[ $q->id ];
			}
		}
		if ( array() === $wanted ) {
			return $out;
		}
		$rows = Services::quiz_repo()->versions( array_values( $wanted ) );
		foreach ( $wanted as $uuid => $version_id ) {
			$key = $rows[ $version_id ]['key'] ?? null;
			if ( null !== $key ) {
				$out[ $uuid ] = array_map( static fn( array $gap ): string => (string) $gap['uuid'], $key->gaps );
			}
		}
		return $out;
	}

	public static function intro( QuizSettings $s, int $questions, int $used = -1, int $left = -1, ?float $best = null, ?AttemptRule $rule = null, int|null|false $max = false ): string {
		$rule  = $rule ?? $s->rule();
		$max   = false === $max ? $s->max_attempts : $max;
		$items = array();
		/* translators: %s: number of questions. */
		$items['questions'] = sprintf( _n( '%s question', '%s questions', $questions, 'rooster-lms' ), Format::number( $questions ) );
		if ( QuizMode::PRACTICE === $rule->mode ) {
			$items['mode'] = __( 'Practice quiz: no pass mark; your score is shown after each attempt.', 'rooster-lms' );
		} elseif ( QuizMode::SURVEY === $rule->mode ) {
			$items['mode'] = __( 'Survey: your answers are recorded, nothing is marked.', 'rooster-lms' );
			$best          = null;
		} else {
			$items['pass'] = null === $rule->pass_percent
				? __( 'Every submitted attempt passes.', 'rooster-lms' )
				/* translators: %s: pass mark in percent, e.g. 70%. */
				: sprintf( __( 'Pass mark: %s', 'rooster-lms' ), Format::percent( $rule->pass_percent ) );
		}
		if ( null !== $s->time_limit_sec ) {
			$minutes       = (int) max( 1, (int) ceil( $s->time_limit_sec / 60 ) );
			$items['time'] = sprintf(
				/* translators: %s: time limit in minutes. */
				_n( 'Time limit: %s minute', 'Time limit: %s minutes', $minutes, 'rooster-lms' ),
				Format::number( $minutes )
			);
		}
		if ( $used >= 0 ) {
			if ( null === $max ) {
				/* translators: %s: number of attempts used. */
				$items['attempts'] = sprintf( _n( '%s attempt used; no limit.', '%s attempts used; no limit.', $used, 'rooster-lms' ), Format::number( $used ) );
			} else {
				$items['attempts'] = sprintf(
					/* translators: 1: attempts used, 2: attempts allowed. */
					_n( '%1$s of %2$s attempt used.', '%1$s of %2$s attempts used.', $max, 'rooster-lms' ),
					Format::number( $used ),
					Format::number( $max )
				);
				/* translators: %s: number of attempts left. */
				$items['left'] = sprintf( _n( '%s attempt left.', '%s attempts left.', max( 0, $left ), 'rooster-lms' ), Format::number( max( 0, $left ) ) );
			}
		} elseif ( null !== $max ) {
			/* translators: %s: number of attempts allowed. */
			$items['attempts'] = sprintf( _n( '%s attempt allowed.', '%s attempts allowed.', $max, 'rooster-lms' ), Format::number( $max ) );
		}
		if ( null !== $best ) {
			/* translators: %s: a score in percent, e.g. 80%. */
			$items['best'] = sprintf( __( 'Best score: %s', 'rooster-lms' ), Format::percent( (int) round( $best ) ) );
		}
		$html = '';
		foreach ( $items as $key => $text ) {
			$html .= '<li class="rooster-lms-quiz__intro-item" data-intro="' . esc_attr( $key ) . '">' . esc_html( $text ) . '</li>';
		}
		return '<ul class="rooster-lms-quiz__intro">' . $html . '</ul>';
	}

	public static function form( QuizView $view, array $gaps, bool $read_only = false, array $opts = array() ): array {
		$html      = '';
		$order     = array();
		$widgets   = ! $read_only && ! empty( $opts['widgets'] );
		$libraries = array();
		$count     = (int) ( $opts['total'] ?? count( $view->questions ) );
		$first     = (int) ( $opts['seq'] ?? 1 );
		$values    = is_array( $opts['values'] ?? null ) ? $opts['values'] : array();
		$heading   = ! empty( $opts['heading'] );
		$show      = ! array_key_exists( 'points', $opts ) || false !== $opts['points'];
		$prefix    = (string) ( $opts['prefix'] ?? '' );
		$stimulus  = null;
		$likert    = self::likert_runs( array_values( $view->questions ) );
		$survey    = 'survey' === $view->mode;
		foreach ( array_values( $view->questions ) as $i => $q ) {
			$name   = 'q[' . $q->uuid . ']';
			$legend = isset( $opts['legend'] ) ? (string) $opts['legend'] : sprintf(
				/* translators: 1: question number, 2: number of questions. */
				__( 'Question %1$s of %2$s', 'rooster-lms' ),
				Format::number( $first + $i ),
				Format::number( $count )
			);
			$points = QuestionType::RATING === $q->type || ! $show ? '' : self::points_text( $q->points );
			$value  = is_array( $values[ $q->uuid ] ?? null ) ? $values[ $q->uuid ] : array();
			$case = is_array( $q->meta['stimulus'] ?? null ) ? $q->meta['stimulus'] : null;
			if ( null !== $case && (string) ( $case['id'] ?? '' ) !== $stimulus ) {
				$html    .= self::stimulus( $case );
				$stimulus = (string) ( $case['id'] ?? '' );
			}
			$widget = ! $read_only && Engine::question_widgets_wanted( $q, $widgets ) ? Engine::question_widget( $q, $name, $value ) : null;
			if ( null !== $widget ) {
				$unused                          = array();
				$body                            = $widget['html'] . '<div class="rooster-lms-quiz__print" hidden>' . self::native_body( $q, $name, true, $value, $gaps[ $q->uuid ] ?? array(), $prefix, $unused ) . '</div>';
				$libraries[ $widget['library'] ] = true;
			} else {
				$body = self::native_body( $q, $name, $read_only, $value, $gaps[ $q->uuid ] ?? array(), $prefix, $order, $survey );
			}
			$body = self::image( (int) ( $q->meta['image'] ?? 0 ), 'question' ) . self::media( (int) ( $q->meta['media'] ?? 0 ) ) . $body;
			if ( isset( $q->meta['hint'] ) && '' !== (string) $q->meta['hint'] ) {
				$body .= '<details class="rooster-lms-quiz__hint-box"><summary class="rooster-lms-quiz__hint-toggle">' . esc_html__( 'Hint', 'rooster-lms' ) . '</summary><div class="rooster-lms-quiz__hint-text">' . wp_kses_post( (string) $q->meta['hint'] ) . '</div></details>';
			}
			$required = ! empty( $q->meta['required'] ) ? ' <span class="rooster-lms-quiz__required">' . esc_html__( '(required)', 'rooster-lms' ) . '</span>' : '';
			$caption  = $heading
				? '<h2 class="rooster-lms-quiz__heading" tabindex="-1">' . esc_html( $legend ) . '</h2>'
				: esc_html( $legend );
			$run = $likert[ $i ] ?? null;
			if ( null !== $run && $run['first'] ) {
				$html .= '<div class="rooster-lms-likert" style="--rl-likert-n:' . esc_attr( (string) ( $run['max'] - $run['min'] + 1 ) ) . '">' . self::likert_head( $q, $run['min'], $run['max'] );
			}
			$html .= '<fieldset class="rooster-lms-quiz__question' . ( null !== $run ? ' is-likert-row' : '' ) . '" data-question="' . esc_attr( $q->uuid ) . '" data-type="' . esc_attr( $q->type->slug() ) . '"' . ( null !== $widget ? ' data-widget="' . esc_attr( $widget['library'] ) . '"' : '' ) . ( '' !== $required ? ' data-required="1"' : '' ) . '>'
				. '<legend class="rooster-lms-quiz__legend">' . $caption . ( '' !== $points ? ' <span class="rooster-lms-quiz__points">' . esc_html( $points ) . '</span>' : '' ) . $required . '</legend>'
				. $body . '</fieldset>';
			if ( null !== $run && $run['last'] ) {
				$html .= '</div>';
			}
		}
		if ( array() !== $libraries ) {
			Engine::enqueue_question_widgets( array_keys( $libraries ) );
		}
		return array(
			'html'  => $html,
			'order' => $order,
		);
	}

	private static function native_body( QuestionView $q, string $name, bool $read_only, array $value, array $gap_uuids, string $prefix, array &$order, bool $survey = false ): string {
		$chosen = array_map( 'strval', (array) ( $value['o'] ?? array() ) );
		$body   = '';
		switch ( $q->type ) {
			case QuestionType::SINGLE:
			case QuestionType::TRUE_FALSE:
			case QuestionType::MULTIPLE:
				$multi = QuestionType::MULTIPLE === $q->type;
				$body .= '<div class="rooster-lms-quiz__text">' . $q->text . '</div><ul class="rooster-lms-quiz__options">';
				foreach ( $q->options as $o ) {
					$body .= '<li class="rooster-lms-quiz__option"><label class="rooster-lms-quiz__choice"><input class="rooster-lms-quiz__check" type="' . ( $multi ? 'checkbox' : 'radio' ) . '" name="' . esc_attr( $multi ? $name . '[]' : $name ) . '" value="' . esc_attr( $o->uuid ) . '"' . checked( in_array( $o->uuid, $chosen, true ), true, false ) . disabled( $read_only, true, false ) . '> '
						. self::image( $o->image, 'option' ) . '<span class="rooster-lms-quiz__label">' . $o->label . '</span></label></li>';
				}
				$body .= '</ul>';
				break;
			case QuestionType::GAPS:
				$body .= '<div class="rooster-lms-quiz__text rooster-lms-quiz__gaps">' . self::gap_text( $q, $gap_uuids, $name, $read_only, is_array( $value['g'] ?? null ) ? $value['g'] : array() ) . '</div>';
				break;
			case QuestionType::SHORT:
				$body .= '<div class="rooster-lms-quiz__text">' . $q->text . '</div>';
				if ( ! empty( $q->meta['numeric'] ) ) {
					$body .= self::numeric( $q, $name, $read_only, is_string( $value['t'] ?? null ) ? $value['t'] : '', $prefix );
				} else {
					$body .= '<p class="rooster-lms-quiz__answer"><label class="rooster-lms-quiz__answer-label"><span class="screen-reader-text">' . esc_html__( 'Your answer', 'rooster-lms' ) . '</span>'
						. '<input type="text" class="rooster-lms-quiz__short" name="' . esc_attr( $name . '[t]' ) . '" maxlength="' . esc_attr( (string) AttemptService::TEXT_MAX ) . '" autocomplete="off"' . ( is_string( $value['t'] ?? null ) ? ' value="' . esc_attr( $value['t'] ) . '"' : '' ) . disabled( $read_only, true, false ) . '></label></p>';
				}
				break;
			case QuestionType::ESSAY:
				$body .= '<div class="rooster-lms-quiz__text">' . $q->text . '</div>'
					. '<p class="rooster-lms-quiz__answer"><label class="rooster-lms-quiz__answer-label"><span class="screen-reader-text">' . esc_html__( 'Your answer', 'rooster-lms' ) . '</span>'
					. '<textarea class="rooster-lms-quiz__essay" name="' . esc_attr( $name . '[t]' ) . '" rows="8" maxlength="' . esc_attr( (string) AttemptService::ESSAY_MAX ) . '"' . disabled( $read_only, true, false ) . '>' . ( is_string( $value['t'] ?? null ) ? esc_textarea( $value['t'] ) : '' ) . '</textarea></label></p>';
				break;
			case QuestionType::RATING:
				$body .= '<div class="rooster-lms-quiz__text">' . $q->text . '</div>' . self::rating( $q, $name, $read_only, isset( $value['r'] ) && is_numeric( $value['r'] ) ? (int) $value['r'] : null );
				break;
			case QuestionType::ORDER:
				$entries = array();
				foreach ( $q->options as $o ) {
					$entries[] = array(
						'q'     => $q->uuid,
						'uuid'  => $o->uuid,
						'label' => trim( wp_strip_all_tags( $o->label ) ),
					);
				}
				if ( array() !== $chosen ) {
					usort(
						$entries,
						static function ( array $a, array $b ) use ( $chosen ): int {
							$x = array_search( $a['uuid'], $chosen, true );
							$y = array_search( $b['uuid'], $chosen, true );
							return ( false === $x ? PHP_INT_MAX : $x ) <=> ( false === $y ? PHP_INT_MAX : $y );
						}
					);
				}
				$body .= '<div class="rooster-lms-quiz__text">' . $q->text . '</div>'
					. '<p class="rooster-lms-quiz__hint">' . esc_html( $survey ? __( 'Rank the items: put the one you prefer most first.', 'rooster-lms' ) : __( 'Put the items in the right order.', 'rooster-lms' ) ) . '</p>';
				if ( $read_only ) {
					$body .= '<ol class="rooster-lms-quiz__order">';
					foreach ( $entries as $entry ) {
						$body .= '<li class="rooster-lms-quiz__order-entry">' . esc_html( $entry['label'] ) . '</li>';
					}
					$body .= '</ol>';
				} else {
					$order[ $q->uuid ] = $entries;
					$body             .= self::order_list( $q->uuid, $name );
				}
				break;
			case QuestionType::MATCH:
				$body .= '<div class="rooster-lms-quiz__text">' . $q->text . '</div>'
					. ( ! empty( $q->meta['many'] ) ? '<p class="rooster-lms-quiz__hint">' . esc_html__( 'Sort each item into its group; a group may take several items.', 'rooster-lms' ) . '</p>' : '' )
					. '<dl class="rooster-lms-quiz__match">';
				$pairs = is_array( $value['m'] ?? null ) ? $value['m'] : array();
				$names   = array();
				$gallery = '';
				foreach ( array_values( $q->targets ) as $n => $t ) {
					$plain             = trim( wp_strip_all_tags( $t->label ) );
					$names[ $t->uuid ] = '' !== $plain ? $plain : sprintf(
						/* translators: %s: number of a picture in a matching question. */
						__( 'Picture %s', 'rooster-lms' ),
						Format::number( $n + 1 )
					);
					if ( $t->image > 0 ) {
						$gallery .= '<li class="rooster-lms-quiz__target">' . self::image( $t->image, 'target' ) . '<span class="rooster-lms-quiz__label">' . esc_html( $names[ $t->uuid ] ) . '</span></li>';
					}
				}
				foreach ( $q->options as $o ) {
					$id      = 'rooster-lms-m-' . substr( md5( $prefix . $q->uuid . $o->uuid ), 0, 12 );
					$picked  = isset( $pairs[ $o->uuid ] ) ? (string) $pairs[ $o->uuid ] : '';
					$choices = '<option value="">' . esc_html__( 'Choose…', 'rooster-lms' ) . '</option>';
					foreach ( $q->targets as $t ) {
						$choices .= '<option value="' . esc_attr( $t->uuid ) . '"' . selected( $picked, $t->uuid, false ) . '>' . esc_html( $names[ $t->uuid ] ) . '</option>';
					}
					$body .= '<dt class="rooster-lms-quiz__match-item"><label class="rooster-lms-quiz__match-label" for="' . esc_attr( $id ) . '">' . self::image( $o->image, 'option' ) . $o->label . '</label></dt>'
						. '<dd class="rooster-lms-quiz__match-choice"><select class="rooster-lms-select" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name . '[m][' . $o->uuid . ']' ) . '"' . disabled( $read_only, true, false ) . '>' . $choices . '</select></dd>';
				}
				$body .= '</dl>' . ( '' !== $gallery ? '<ol class="rooster-lms-quiz__targets">' . $gallery . '</ol>' : '' );
				break;
			case QuestionType::H5P:
				$h5p   = is_array( $q->meta['h5p'] ?? null ) ? $q->meta['h5p'] : array();
				$body .= ( '' !== trim( wp_strip_all_tags( $q->text ) ) ? '<div class="rooster-lms-quiz__text">' . $q->text . '</div>' : '' )
					. '<div class="rooster-lms-quiz__h5p" data-h5p-question="' . esc_attr( (string) (int) ( $h5p['content_id'] ?? 0 ) ) . '" data-library="' . esc_attr( (string) ( $h5p['library'] ?? '' ) ) . '">'
					. self::h5p_player( (int) ( $h5p['content_id'] ?? 0 ), $read_only ? '' : $name . '[h]', is_string( $value['hs'] ?? null ) ? $value['hs'] : '', (int) ( $h5p['version'] ?? 0 ) ) . '</div>'
					. '<input type="hidden" name="' . esc_attr( $name . '[h]' ) . '" value="' . esc_attr( is_array( $value['h'] ?? null ) ? (string) wp_json_encode( $value['h'] + ( is_string( $value['hs'] ?? null ) ? array( 'state' => $value['hs'] ) : array() ) ) : '' ) . '"' . disabled( $read_only, true, false ) . '>';
				break;
			case QuestionType::HOTSPOT:
				$body .= ZoneMarkup::hotspot( $q, $name, $read_only, $value, $prefix );
				break;
			case QuestionType::LABEL:
				$body .= ZoneMarkup::label( $q, $name, $read_only, $value, $prefix );
				break;
			case QuestionType::MARK:
				$body .= ZoneMarkup::mark( $q, $name, $read_only, $value );
				break;
		}
		return $body;
	}

	private static function h5p_player( int $content_id, string $field, string $state, int $version_id = 0 ): string {
		$html = $content_id > 0 ? Engine::question_player( $content_id, $field, $state, 'question', Engine::question_version( $version_id ) ) : '';
		return '' !== $html ? $html : '<p class="rooster-lms-notice">' . esc_html__( 'Interactive question', 'rooster-lms' ) . '</p>';
	}

	private static function numeric( QuestionView $q, string $name, bool $read_only, string $saved, string $prefix ): string {
		$unit   = (string) ( $q->meta['unit'] ?? '' );
		$slider = is_array( $q->meta['slider'] ?? null ) ? $q->meta['slider'] : null;
		$id     = 'rooster-lms-n-' . substr( md5( $prefix . $q->uuid ), 0, 12 );
		$range  = null === $slider ? '' : ' min="' . esc_attr( (string) $slider['min'] ) . '" max="' . esc_attr( (string) $slider['max'] ) . '" step="' . esc_attr( (string) $slider['step'] ) . '"';
		$html   = '<p class="rooster-lms-quiz__numeric"><label for="' . esc_attr( $id ) . '" class="screen-reader-text">' . esc_html__( 'Your answer', 'rooster-lms' ) . '</label>'
			. '<input type="number" id="' . esc_attr( $id ) . '" class="rooster-lms-input rooster-lms-quiz__number" name="' . esc_attr( $name . '[t]' ) . '" inputmode="decimal"' . ( '' === $range ? ' step="any"' : $range ) . ( '' !== $saved ? ' value="' . esc_attr( $saved ) . '"' : '' ) . disabled( $read_only, true, false ) . '>'
			. ( '' !== $unit ? ' <span class="rooster-lms-quiz__unit">' . esc_html( $unit ) . '</span>' : '' ) . '</p>';
		if ( null !== $slider ) {
			$html .= '<p class="rooster-lms-quiz__slider"><input class="rooster-lms-quiz__range" type="range" aria-label="' . esc_attr__( 'Choose a value', 'rooster-lms' ) . '"' . $range . ' value="' . esc_attr( '' !== $saved ? $saved : (string) $slider['min'] ) . '" data-rl-for="' . esc_attr( $id ) . '" data-wp-on--input="actions.slide"' . disabled( $read_only, true, false ) . '>'
				. '<span class="rooster-lms-quiz__slider-range" aria-hidden="true">' . esc_html( (string) $slider['min'] ) . ' – ' . esc_html( (string) $slider['max'] ) . ( '' !== $unit ? ' ' . esc_html( $unit ) : '' ) . '</span></p>';
		}
		return $html;
	}

	public static function media( int $attachment_id ): string {
		if ( $attachment_id <= 0 ) {
			return '';
		}
		$url  = wp_get_attachment_url( $attachment_id );
		$mime = (string) get_post_mime_type( $attachment_id );
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}
		if ( str_starts_with( $mime, 'audio/' ) ) {
			return '<div class="rooster-lms-quiz__media is-audio"><audio controls preload="none" src="' . esc_url( $url ) . '"></audio></div>';
		}
		if ( str_starts_with( $mime, 'video/' ) ) {
			return '<div class="rooster-lms-quiz__media is-video"><video controls preload="metadata" playsinline src="' . esc_url( $url ) . '"></video></div>';
		}
		if ( str_starts_with( $mime, 'image/' ) ) {
			return self::image( $attachment_id, 'question' );
		}
		return '';
	}

	public static function stimulus( array $stimulus ): string {
		$text  = wp_kses_post( (string) ( $stimulus['text'] ?? '' ) );
		$media = self::media( (int) ( $stimulus['media'] ?? 0 ) );
		if ( '' === trim( wp_strip_all_tags( $text ) ) && '' === $media ) {
			return '';
		}
		return '<div class="rooster-lms-quiz__stimulus" data-stimulus="' . esc_attr( (string) ( $stimulus['id'] ?? '' ) ) . '">' . $media . ( '' !== trim( wp_strip_all_tags( $text ) ) ? '<div class="rooster-lms-quiz__stimulus-text">' . $text . '</div>' : '' ) . '</div>';
	}

	public static function image( int $attachment_id, string $role ): string {
		if ( $attachment_id <= 0 ) {
			return '';
		}
		$html = wp_get_attachment_image( $attachment_id, 'question' === $role ? 'medium_large' : 'medium', false, array( 'class' => 'rooster-lms-quiz__image is-' . sanitize_html_class( $role ) ) );
		return '' === $html ? '' : '<span class="rooster-lms-quiz__figure is-' . esc_attr( sanitize_html_class( $role ) ) . '">' . $html . '</span>';
	}

	public static function timer( int $remaining ): string {
		return '<p class="rooster-lms-quiz__timer" role="timer" aria-live="off">'
			. '<span class="rooster-lms-quiz__timer-label">' . esc_html__( 'Time left:', 'rooster-lms' ) . '</span> '
			. '<span class="rooster-lms-quiz__clock" data-wp-text="context.timeText">' . esc_html( self::clock( $remaining ) ) . '</span></p>';
	}

	public static function clock( int $seconds ): string {
		$seconds = max( 0, $seconds );
		$h       = intdiv( $seconds, 3600 );
		$m       = intdiv( $seconds % 3600, 60 );
		$s       = $seconds % 60;
		return $h > 0 ? sprintf( '%d:%02d:%02d', $h, $m, $s ) : sprintf( '%d:%02d', $m, $s );
	}

	public static function result( Attempt $a, string $review ): string {
		$title = sprintf(
			/* translators: %s: attempt number. */
			__( 'Attempt %s', 'rooster-lms' ),
			Format::number( $a->attempt_no )
		);
		$date = Format::date( $a->submitted_at );
		$note = QuizMode::SURVEY === $a->mode
			? '<p class="rooster-lms-quiz__recorded">' . esc_html__( 'Thank you: your answers have been recorded.', 'rooster-lms' ) . '</p>'
			: '';
		return '<section class="rooster-lms-quiz__result" data-attempt="' . esc_attr( (string) $a->id ) . '" data-status="' . esc_attr( \RoosterLMS\UI\States::word( $a->status->slug() ) ) . '" data-result="' . esc_attr( $a->result->slug() ) . '" data-mode="' . esc_attr( $a->mode->slug() ) . '"' . Markup::ui_attr( 'quiz/result' ) . '>'
			. '<h3 class="rooster-lms-quiz__result-title">' . esc_html( $title ) . ( '' !== $date ? ' <span class="rooster-lms-quiz__date">' . esc_html( $date ) . '</span>' : '' ) . '</h3>'
			. $note . $review . '</section>';
	}

	public static function points_text( float $points ): string {
		$shown = number_format_i18n( $points, floor( $points ) === $points ? 0 : 2 );
		/* translators: %s: points of a question. */
		return sprintf( _n( '%s point', '%s points', (int) ceil( $points ), 'rooster-lms' ), $shown );
	}

	private static function gap_text( QuestionView $q, array $uuids, string $name, bool $read_only, array $values = array() ): string {
		$parts   = preg_split( '/(\[\[\d{1,3}\]\])/', $q->text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$choices = is_array( $q->meta['choices'] ?? null ) ? array_values( array_filter( $q->meta['choices'], 'is_string' ) ) : array();
		$inputs  = is_array( $q->meta['gap_inputs'] ?? null ) ? $q->meta['gap_inputs'] : array();
		$html    = '';
		foreach ( false === $parts ? array( $q->text ) : $parts as $part ) {
			if ( 1 !== preg_match( '/^\[\[(\d{1,3})\]\]$/', $part, $m ) ) {
				$html .= $part;
				continue;
			}
			$n    = (int) $m[1];
			$uuid = $uuids[ $n - 1 ] ?? '';
			if ( '' === $uuid ) {
				$html .= '<span class="rooster-lms-gap-input is-missing">&#8230;</span>';
				continue;
			}
			/* translators: %s: gap number. */
			$label = esc_attr( sprintf( __( 'Gap %s', 'rooster-lms' ), Format::number( $n ) ) );
			$saved = is_string( $values[ $uuid ] ?? null ) ? $values[ $uuid ] : '';
			if ( count( $choices ) >= 2 && ! in_array( $uuid, $inputs, true ) ) {
				$html .= '<select class="rooster-lms-gap-input rooster-lms-gap-select" name="' . esc_attr( $name . '[g][' . $uuid . ']' ) . '" aria-label="' . $label . '"' . disabled( $read_only, true, false ) . '>';
				$html .= '<option value="">' . esc_html__( 'Select your choice', 'rooster-lms' ) . '</option>';
				foreach ( '' !== $saved && ! in_array( $saved, $choices, true ) ? array_merge( $choices, array( $saved ) ) : $choices as $word ) {
					$html .= '<option value="' . esc_attr( $word ) . '"' . selected( $saved, $word, false ) . '>' . esc_html( $word ) . '</option>';
				}
				$html .= '</select>';
				continue;
			}
			$html .= '<input type="text" class="rooster-lms-gap-input" name="' . esc_attr( $name . '[g][' . $uuid . ']' ) . '" size="12" maxlength="' . esc_attr( (string) AttemptService::TEXT_MAX ) . '" autocomplete="off" aria-label="'
				. $label . '"' . ( '' !== $saved ? ' value="' . esc_attr( $saved ) . '"' : '' ) . disabled( $read_only, true, false ) . '>';
		}
		return $html;
	}

	public static function likert_runs( array $questions ): array {
		$keys = array();
		foreach ( $questions as $i => $q ) {
			$keys[ $i ] = QuestionType::RATING === $q->type && empty( $q->meta['self'] ) && empty( $q->meta['nps'] )
				? (int) ( $q->meta['min'] ?? 1 ) . '-' . (int) ( $q->meta['max'] ?? 5 ) . '|' . (string) ( $q->meta['stimulus']['id'] ?? '' )
				: null;
		}
		$out   = array();
		$count = count( $questions );
		for ( $i = 0; $i < $count; ) {
			$j = $i;
			while ( null !== $keys[ $i ] && $j + 1 < $count && $keys[ $j + 1 ] === $keys[ $i ] ) {
				++$j;
			}
			if ( $j > $i ) {
				for ( $k = $i; $k <= $j; $k++ ) {
					$out[ $k ] = array(
						'first' => $k === $i,
						'last'  => $k === $j,
						'min'   => max( 1, (int) ( $questions[ $k ]->meta['min'] ?? 1 ) ),
						'max'   => min( 10, (int) ( $questions[ $k ]->meta['max'] ?? 5 ) ),
					);
				}
			}
			$i = $j + 1;
		}
		return $out;
	}

	private static function likert_head( QuestionView $q, int $min, int $max ): string {
		$points = '';
		for ( $n = $min; $n <= $max; $n++ ) {
			$points .= '<span class="rooster-lms-likert__point">' . esc_html( Format::number( $n ) ) . '</span>';
		}
		$low  = (string) ( $q->meta['low'] ?? '' );
		$high = (string) ( $q->meta['high'] ?? '' );
		return '<div class="rooster-lms-likert__head" aria-hidden="true"><span class="rooster-lms-likert__corner"></span>'
			. '<span class="rooster-lms-likert__scale"><span class="rooster-lms-likert__points">' . $points . '</span>'
			. ( '' !== $low || '' !== $high ? '<span class="rooster-lms-likert__ends"><span class="rooster-lms-likert__end is-low">' . $low . '</span><span class="rooster-lms-likert__end is-high">' . $high . '</span></span>' : '' )
			. '</span></div>';
	}

	public static function rating( QuestionView $q, string $name, bool $read_only, ?int $value = null ): string {
		$min  = ! empty( $q->meta['nps'] ) ? 0 : max( 1, (int) ( $q->meta['min'] ?? 1 ) );
		$max  = min( 10, max( $min + 1, (int) ( $q->meta['max'] ?? 5 ) ) );
		$low  = (string) ( $q->meta['low'] ?? '' );
		$high = (string) ( $q->meta['high'] ?? '' );
		$html = '<div class="rooster-lms-rating" data-min="' . esc_attr( (string) $min ) . '" data-max="' . esc_attr( (string) $max ) . '">';
		if ( '' !== $low ) {
			$html .= '<span class="rooster-lms-rating__end is-low" aria-hidden="true">' . $low . '</span>';
		}
		$html .= '<ul class="rooster-lms-rating__scale">';
		for ( $n = $min; $n <= $max; $n++ ) {
			$end = '';
			if ( $n === $min && '' !== $low ) {
				$end = '<span class="screen-reader-text">: ' . $low . '</span>';
			} elseif ( $n === $max && '' !== $high ) {
				$end = '<span class="screen-reader-text">: ' . $high . '</span>';
			}
			$html .= '<li class="rooster-lms-rating__item"><label class="rooster-lms-rating__point"><input class="rooster-lms-rating__radio" type="radio" name="' . esc_attr( $name . '[r]' ) . '" value="' . esc_attr( (string) $n ) . '"' . checked( $value, $n, false ) . disabled( $read_only, true, false ) . '>'
				. '<span class="rooster-lms-rating__number">' . esc_html( Format::number( $n ) ) . '</span>' . $end . '</label></li>';
		}
		$html .= '</ul>';
		if ( '' !== $high ) {
			$html .= '<span class="rooster-lms-rating__end is-high" aria-hidden="true">' . $high . '</span>';
		}
		return $html . '</div>';
	}

	private static function order_list( string $uuid, string $name ): string {
		return '<ol class="rooster-lms-quiz__order" data-question="' . esc_attr( $uuid ) . '">'
			. '<template data-wp-each--entry="' . esc_attr( 'context.order.' . $uuid ) . '" data-wp-each-key="context.entry.uuid">'
			. '<li class="rooster-lms-quiz__order-item" data-wp-on--pointerdown="actions.dragStart">'
			. '<span class="rooster-lms-quiz__order-handle" aria-hidden="true"></span>'
			. '<span class="rooster-lms-quiz__order-label" data-wp-text="context.entry.label"></span>'
			. '<input type="hidden" name="' . esc_attr( $name . '[o][]' ) . '" data-wp-bind--value="context.entry.uuid">'
			. '<span class="rooster-lms-quiz__order-buttons">'
			. '<button type="button" class="rooster-lms-button" data-wp-on--click="actions.moveUp" aria-label="' . esc_attr__( 'Move up', 'rooster-lms' ) . '"><svg class="rooster-lms-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m18 15-6-6-6 6"/></svg></button> '
			. '<button type="button" class="rooster-lms-button" data-wp-on--click="actions.moveDown" aria-label="' . esc_attr__( 'Move down', 'rooster-lms' ) . '"><svg class="rooster-lms-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m6 9 6 6 6-6"/></svg></button>'
			. '</span></li></template></ol>';
	}
}
