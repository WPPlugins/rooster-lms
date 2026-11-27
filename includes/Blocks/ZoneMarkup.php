<?php

namespace RoosterLMS\Blocks;

use RoosterLMS\Assessment\GradeResult;
use RoosterLMS\Assessment\MarkWords;
use RoosterLMS\Assessment\QuestionKey;
use RoosterLMS\Assessment\QuestionView;
use RoosterLMS\Assessment\Zones;
use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class ZoneMarkup {

	public static function hotspot( QuestionView $q, string $name, bool $read_only, array $value, string $prefix ): string {
		$multi  = ! empty( $q->meta['multi'] );
		$points = Zones::points( $value['p'] ?? array() ) ?? array();
		$marks  = '';
		foreach ( $points as $p ) {
			$marks .= self::click_mark( $p );
		}
		$saved  = implode( ';', array_map( static fn( array $p ): string => $p['x'] . ',' . $p['y'], $points ) );
		$picked = array_map( 'strval', (array) ( $value['k'] ?? array() ) );
		$list   = '';
		foreach ( array_values( $q->options ) as $n => $o ) {
			$list .= '<li class="rooster-lms-quiz__option"><label class="rooster-lms-quiz__choice"><input class="rooster-lms-quiz__check" type="' . ( $multi ? 'checkbox' : 'radio' ) . '" name="' . esc_attr( $name . ( $multi ? '[k][]' : '[k]' ) ) . '" value="' . esc_attr( $o->uuid ) . '"' . checked( in_array( $o->uuid, $picked, true ), true, false ) . disabled( $read_only, true, false ) . '> <span class="rooster-lms-quiz__label">' . self::zone_name( $o->label, $n ) . '</span></label></li>';
		}
		$id    = 'rooster-lms-hs-' . substr( md5( $prefix . $q->uuid ), 0, 12 );
		$stage = self::stage(
			(int) ( $q->meta['stage'] ?? 0 ),
			'<span class="rooster-lms-zones__marks" aria-hidden="true">' . $marks . '</span>',
			$read_only ? '' : ' data-wp-on--click="actions.point"'
		);
		return '<div class="rooster-lms-quiz__text">' . $q->text . '</div>'
			. '<p class="rooster-lms-quiz__hint" id="' . esc_attr( $id ) . '">' . esc_html( $multi ? __( 'Click each right area of the image. Click a mark again to remove it.', 'rooster-lms' ) : __( 'Click the right area of the image.', 'rooster-lms' ) ) . '</p>'
			. '<div class="rooster-lms-zones is-hotspot"' . ( $read_only ? '' : ' data-wp-interactive="rooster-lms/quiz-zones" data-wp-init="callbacks.hotspot"' ) . ' data-multi="' . ( $multi ? '1' : '0' ) . '" data-max="' . esc_attr( (string) Zones::MAX_CLICKS ) . '" aria-describedby="' . esc_attr( $id ) . '">'
			. $stage
			. '<input type="hidden" class="rooster-lms-zones__points" name="' . esc_attr( $name . '[p]' ) . '" value="' . esc_attr( $saved ) . '"' . disabled( $read_only, true, false ) . '>'
			. ( $read_only ? '' : '<p class="rooster-lms-zones__status" aria-live="polite"><button type="button" class="rooster-lms-button is-small" data-wp-on--click="actions.clear">' . esc_html__( 'Remove the marks', 'rooster-lms' ) . '</button></p>' )
			. '<details class="rooster-lms-zones__list"' . ( array() !== $picked ? ' open' : '' ) . ( $read_only ? '' : ' data-wp-on--change="actions.pick"' ) . '><summary class="rooster-lms-zones__toggle">' . esc_html__( 'Choose the area from a list instead', 'rooster-lms' ) . '</summary><ul class="rooster-lms-quiz__options">' . $list . '</ul></details>'
			. '</div>';
	}

	public static function label( QuestionView $q, string $name, bool $read_only, array $value, string $prefix ): string {
		$given = is_array( $value['z'] ?? null ) ? $value['z'] : array();
		$rows  = '';
		foreach ( array_values( $q->options ) as $n => $o ) {
			$id      = 'rooster-lms-lz-' . substr( md5( $prefix . $q->uuid . $o->uuid ), 0, 12 );
			$picked  = isset( $given[ $o->uuid ] ) ? (string) $given[ $o->uuid ] : '';
			$choices = '<option value="">' . esc_html__( 'Choose…', 'rooster-lms' ) . '</option>';
			foreach ( $q->targets as $t ) {
				$choices .= '<option value="' . esc_attr( $t->uuid ) . '"' . selected( $picked, $t->uuid, false ) . '>' . esc_html( trim( wp_strip_all_tags( $t->label ) ) ) . '</option>';
			}
			$rows .= '<dt class="rooster-lms-quiz__match-item"><label class="rooster-lms-quiz__match-label" for="' . esc_attr( $id ) . '"><span class="rooster-lms-zones__number" aria-hidden="true">' . esc_html( Format::number( $n + 1 ) ) . '</span> ' . self::zone_name( $o->label, $n ) . '</label></dt>'
				. '<dd class="rooster-lms-quiz__match-choice"><select class="rooster-lms-zones__select" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name . '[z][' . $o->uuid . ']' ) . '"' . disabled( $read_only, true, false ) . '>' . $choices . '</select></dd>';
		}
		return '<div class="rooster-lms-quiz__text">' . $q->text . '</div>'
			. '<p class="rooster-lms-quiz__hint">' . esc_html__( 'Choose the label of each numbered area of the image.', 'rooster-lms' ) . '</p>'
			. '<div class="rooster-lms-zones is-label">' . self::stage( (int) ( $q->meta['stage'] ?? 0 ), self::numbered( $q ) ) . '<dl class="rooster-lms-quiz__match">' . $rows . '</dl></div>';
	}

	public static function mark( QuestionView $q, string $name, bool $read_only, array $value ): string {
		$parts  = MarkWords::clean_parts( $q->meta['words'] ?? null );
		$chosen = array_map( 'intval', (array) ( $value['w'] ?? array() ) );
		$html   = '';
		foreach ( $parts as $i => $part ) {
			if ( 0 === $i % 2 ) {
				$html .= nl2br( esc_html( $part ), false );
				continue;
			}
			$index = intdiv( $i, 2 );
			$html .= '<label class="rooster-lms-mark__word"><input type="checkbox" class="rooster-lms-mark__box" name="' . esc_attr( $name . '[w][]' ) . '" value="' . esc_attr( (string) $index ) . '"' . checked( in_array( $index, $chosen, true ), true, false ) . disabled( $read_only, true, false ) . '><span class="rooster-lms-mark__text">' . esc_html( $part ) . '</span></label>';
		}
		return '<div class="rooster-lms-quiz__text">' . $q->text . '</div>'
			. '<p class="rooster-lms-quiz__hint">' . esc_html__( 'Select the right words in the text.', 'rooster-lms' ) . '</p>'
			. '<p class="rooster-lms-mark">' . $html . '</p>';
	}

	public static function hotspot_review( QuestionView $q, array $response, ?QuestionKey $key, bool $full, bool $recorded = false ): string {
		$points = Zones::points( $response['p'] ?? array() ) ?? array();
		$picks  = array_map( 'strval', (array) ( $response['k'] ?? array() ) );
		$zones  = null !== $key ? Zones::list( $key->zones ) : array();
		$judge  = null !== $key && ! $recorded;
		$marks  = '';
		$right  = 0;
		foreach ( $points as $p ) {
			$verdict = '';
			if ( $judge ) {
				$ok      = in_array( Zones::hit( $zones, $p['x'], $p['y'] ), $key->correct, true );
				$verdict = $ok ? 'correct' : 'wrong';
				$right  += $ok ? 1 : 0;
			}
			$marks .= self::click_mark( $p, $verdict );
		}
		$svg = '';
		if ( $full ) {
			foreach ( $zones as $zone ) {
				$svg .= Zones::svg( $zone, ' data-key="' . ( in_array( $zone['uuid'], $key->correct, true ) ? '1' : '0' ) . '"' );
			}
		}
		$h = self::stage( (int) ( $q->meta['stage'] ?? 0 ), ( '' !== $svg ? '<svg class="rooster-lms-zones__svg" viewBox="0 0 1000 1000" preserveAspectRatio="none" aria-hidden="true" focusable="false">' . $svg . '</svg>' : '' ) . '<span class="rooster-lms-zones__marks" aria-hidden="true">' . $marks . '</span>' );
		$h = '<div class="rooster-lms-zones is-hotspot is-review">' . $h . '</div>';
		if ( array() === $points && array() === $picks ) {
			$said = __( 'No answer', 'rooster-lms' );
		} elseif ( array() === $points ) {
			$said = '';
		} elseif ( $judge ) {
			$said = sprintf(
				/* translators: 1: clicks on the image, 2: of them on a right area. */
				_n( '%1$s click, %2$s on a right area', '%1$s clicks, %2$s on a right area', count( $points ), 'rooster-lms' ),
				Format::number( count( $points ) ),
				Format::number( $right )
			);
		} else {
			$said = sprintf(
				/* translators: %s: clicks on the image. */
				_n( '%s click', '%s clicks', count( $points ), 'rooster-lms' ),
				Format::number( count( $points ) )
			);
		}
		if ( '' !== $said ) {
			$h .= '<p class="rooster-lms-review__answer"><span class="rooster-lms-review__mark">' . esc_html__( 'Your answer', 'rooster-lms' ) . ':</span> ' . esc_html( $said ) . '</p>';
		}
		if ( array() !== $picks ) {
			$h .= '<p class="rooster-lms-review__key-title">' . esc_html__( 'Chosen from the list', 'rooster-lms' ) . '</p><ul class="rooster-lms-review__options">';
			foreach ( array_values( $q->options ) as $n => $o ) {
				if ( ! in_array( $o->uuid, $picks, true ) ) {
					continue;
				}
				$verdict = $judge ? ' data-verdict="' . ( in_array( $o->uuid, $key->correct, true ) ? 'correct' : 'wrong' ) . '"' : '';
				$h      .= '<li data-chosen="1"' . $verdict . '><span class="rooster-lms-review__choice" aria-hidden="true"></span><span class="rooster-lms-review__label">' . self::zone_name( $o->label, $n ) . '</span> <span class="rooster-lms-review__mark rooster-lms-review__mark--yours">' . esc_html__( 'Your answer', 'rooster-lms' ) . '</span></li>';
			}
			$h .= '</ul>';
		}
		if ( $full ) {
			$names = array();
			foreach ( array_values( $q->options ) as $n => $o ) {
				if ( in_array( $o->uuid, $key->correct, true ) ) {
					$names[] = trim( wp_strip_all_tags( self::zone_name( $o->label, $n ) ) );
				}
			}
			$h .= '<p class="rooster-lms-review__key"><span class="rooster-lms-review__mark">' . esc_html__( 'Correct answer', 'rooster-lms' ) . ':</span> ' . esc_html( implode( ' · ', $names ) ) . '</p>';
		}
		return $h;
	}

	public static function label_review( QuestionView $q, array $response, GradeResult $g, ?QuestionKey $key, bool $full, bool $recorded = false ): string {
		$given   = is_array( $response['z'] ?? null ) ? $response['z'] : array();
		$targets = array();
		foreach ( $q->targets as $t ) {
			$targets[ $t->uuid ] = $t->label;
		}
		$h = '<div class="rooster-lms-zones is-label is-review">' . self::stage( (int) ( $q->meta['stage'] ?? 0 ), self::numbered( $q ) ) . '</div><dl class="rooster-lms-review__match">';
		foreach ( array_values( $q->options ) as $n => $o ) {
			$picked = isset( $given[ $o->uuid ] ) ? (string) $given[ $o->uuid ] : '';
			$h     .= '<dt><span class="rooster-lms-zones__number" aria-hidden="true">' . esc_html( Format::number( $n + 1 ) ) . '</span> ' . self::zone_name( $o->label, $n ) . '</dt><dd' . ( $recorded ? '' : ' data-verdict="' . ( ! empty( $g->option_verdicts[ $o->uuid ] ) ? 'correct' : 'wrong' ) . '"' ) . '>' . ( '' !== $picked ? ( $targets[ $picked ] ?? '' ) : esc_html__( 'No answer', 'rooster-lms' ) );
			if ( $full && isset( $key->pairs[ $o->uuid ] ) && $key->pairs[ $o->uuid ] !== $picked ) {
				$h .= ' <span class="rooster-lms-review__mark rooster-lms-review__mark--key">' . esc_html__( 'Correct answer', 'rooster-lms' ) . '</span> ' . ( $targets[ $key->pairs[ $o->uuid ] ] ?? '' );
			}
			$h .= '</dd>';
		}
		return $h . '</dl>';
	}

	public static function mark_review( QuestionView $q, array $response, GradeResult $g, ?QuestionKey $key, bool $full, bool $recorded = false ): string {
		$parts  = MarkWords::clean_parts( $q->meta['words'] ?? null );
		$chosen = array_map( 'intval', (array) ( $response['w'] ?? array() ) );
		$words  = $full ? (array) ( $key->mark['words'] ?? array() ) : array();
		$html   = '';
		$right  = array();
		foreach ( $parts as $i => $part ) {
			if ( 0 === $i % 2 ) {
				$html .= nl2br( esc_html( $part ), false );
				continue;
			}
			$index  = intdiv( $i, 2 );
			$picked = in_array( $index, $chosen, true );
			$is_key = in_array( $index, $words, true );
			if ( $is_key ) {
				$right[] = $part;
			}
			$html .= '<span class="rooster-lms-review__word" data-chosen="' . ( $picked ? '1' : '0' ) . '"' . ( $picked && ! $recorded ? ' data-verdict="' . ( ! empty( $g->option_verdicts[ $index ] ) ? 'correct' : 'wrong' ) . '"' : '' ) . ( $full ? ' data-key="' . ( $is_key ? '1' : '0' ) . '"' : '' ) . '>' . esc_html( $part ) . '</span>';
		}
		$said = array();
		foreach ( $chosen as $index ) {
			if ( isset( $parts[ 2 * $index + 1 ] ) ) {
				$said[] = $parts[ 2 * $index + 1 ];
			}
		}
		$h = '<p class="rooster-lms-review__passage">' . $html . '</p>'
			. '<p class="rooster-lms-review__answer"><span class="rooster-lms-review__mark">' . esc_html__( 'Your answer', 'rooster-lms' ) . ':</span> ' . esc_html( array() !== $said ? implode( ' · ', $said ) : __( 'No answer', 'rooster-lms' ) ) . '</p>';
		if ( $full ) {
			$h .= '<p class="rooster-lms-review__key"><span class="rooster-lms-review__mark">' . esc_html__( 'Correct answer', 'rooster-lms' ) . ':</span> ' . esc_html( implode( ' · ', $right ) ) . '</p>';
		}
		return $h;
	}

	private static function stage( int $attachment_id, string $layer, string $attrs = '' ): string {
		$image = $attachment_id > 0 ? wp_get_attachment_image( $attachment_id, 'large', false, array( 'class' => 'rooster-lms-zones__image' ) ) : '';
		if ( '' === $image ) {
			return '<p class="rooster-lms-notice">' . esc_html__( 'The image of this question is missing.', 'rooster-lms' ) . '</p>';
		}
		return '<div class="rooster-lms-zones__stage"' . $attrs . '>' . $image . $layer . '</div>';
	}

	private static function numbered( QuestionView $q ): string {
		$zones = array();
		foreach ( Zones::list( $q->meta['zones'] ?? null ) as $zone ) {
			$zones[ $zone['uuid'] ] = $zone;
		}
		$svg     = '';
		$numbers = '';
		foreach ( array_values( $q->options ) as $n => $o ) {
			$zone = $zones[ $o->uuid ] ?? null;
			if ( null === $zone ) {
				continue;
			}
			$svg     .= Zones::svg( $zone );
			$p        = Zones::inside_point( $zone );
			$numbers .= '<span class="rooster-lms-zones__number is-placed" style="left:' . esc_attr( (string) ( $p['x'] * 100 ) ) . '%;top:' . esc_attr( (string) ( $p['y'] * 100 ) ) . '%">' . esc_html( Format::number( $n + 1 ) ) . '</span>';
		}
		return '<svg class="rooster-lms-zones__svg" viewBox="0 0 1000 1000" preserveAspectRatio="none" aria-hidden="true" focusable="false">' . $svg . '</svg><span class="rooster-lms-zones__numbers" aria-hidden="true">' . $numbers . '</span>';
	}

	private static function click_mark( array $p, string $verdict = '' ): string {
		return '<span class="rooster-lms-zones__mark"' . ( '' !== $verdict ? ' data-verdict="' . esc_attr( $verdict ) . '"' : '' ) . ' style="left:' . esc_attr( (string) ( $p['x'] * 100 ) ) . '%;top:' . esc_attr( (string) ( $p['y'] * 100 ) ) . '%"></span>';
	}

	private static function zone_name( string $label, int $n ): string {
		if ( '' !== trim( wp_strip_all_tags( $label ) ) ) {
			return $label;
		}
		return esc_html(
			sprintf(
				/* translators: %s: number of an area of a question's image. */
				__( 'Area %s', 'rooster-lms' ),
				Format::number( $n + 1 )
			)
		);
	}
}
