<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Commerce\OfferState;
use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Plans\Plan;
use RoosterLMS\Plans\PlanCta;
use RoosterLMS\Plans\PlanKind;
use RoosterLMS\Plans\PlanPeriod;
use RoosterLMS\Plans\PlanStatus;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class LearningPath {

	public const NAME = 'learning-path';

	public const MAX_STEPS = 12;

	public static function attributes( array $attributes ): array {
		return array(
			'plan'         => max( 0, isset( $attributes['plan'] ) && is_numeric( $attributes['plan'] ) ? (int) $attributes['plan'] : 0 ),
			'headingLevel' => max( 2, min( 4, isset( $attributes['headingLevel'] ) && is_numeric( $attributes['headingLevel'] ) ? (int) $attributes['headingLevel'] : 2 ) ),
			'buttonLabel'  => isset( $attributes['buttonLabel'] ) && is_string( $attributes['buttonLabel'] ) ? trim( sanitize_text_field( $attributes['buttonLabel'] ) ) : '',
			'showImage'    => ! isset( $attributes['showImage'] ) || (bool) $attributes['showImage'],
			'showVerify'   => ! isset( $attributes['showVerify'] ) || (bool) $attributes['showVerify'],
		);
	}

	public static function is_path( Plan $plan ): bool {
		return PlanStatus::ACTIVE === $plan->status && PlanKind::INDIVIDUAL === $plan->kind && PlanPeriod::ONE_OFF === $plan->period
			&& count( Services::plan_repo()->courses( $plan->id )['courses'] ) >= 2;
	}

	public static function plan( int $id ): ?Plan {
		if ( $id > 0 ) {
			$plan = Services::plan_repo()->get( $id );
			return null !== $plan && self::is_path( $plan ) ? $plan : null;
		}
		foreach ( Services::plan_repo()->list( array( PlanStatus::ACTIVE ), PlanKind::INDIVIDUAL ) as $plan ) {
			if ( self::is_path( $plan ) ) {
				return $plan;
			}
		}
		return null;
	}

	public static function render( array $attributes = array(), string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a    = self::attributes( $attributes );
		$plan = self::plan( $a['plan'] );
		$lang = Switcher::current();
		$card = null !== $plan ? ( PlansData::cards( 'individual', array( $plan->id ), $lang )[0] ?? null ) : null;
		$data = null !== $plan && null !== $card ? self::steps( $plan, $lang ) : null;
		if ( null === $plan || null === $card || null === $data || count( $data['steps'] ) < 2 ) {
			return current_user_can( 'edit_posts' )
				? '<div ' . Markup::wrapper( self::NAME, $block ) . '>' . Markup::notice( __( 'No learning path to show yet. A path is a one-off plan for individuals with two or more courses (Rooster LMS → Plans).', 'rooster-lms' ) ) . '</div>'
				: '';
		}
		$level = $a['headingLevel'];
		$id    = 'rooster-lms-path-' . $plan->id;
		$html  = '<section ' . Markup::wrapper( self::NAME, $block, array( 'data-plan' => (string) $plan->id ) ) . ' aria-labelledby="' . esc_attr( $id ) . '">';
		$image = $a['showImage'] ? self::image( $plan, $lang ) : '';
		$html .= $image;
		$html .= '<div class="rooster-lms-learning-path__body">'
			. '<h' . $level . ' class="rooster-lms-learning-path__title" id="' . esc_attr( $id ) . '">' . esc_html( (string) $card['title'] ) . '</h' . $level . '>';
		if ( '' !== (string) $card['short'] ) {
			$html .= '<p class="rooster-lms-learning-path__lead">' . esc_html( (string) $card['short'] ) . '</p>';
		}
		$html .= '<ol class="rooster-lms-learning-path__steps">';
		foreach ( $data['steps'] as $i => $step ) {
			$html .= self::step( $step, $i + 1, min( 6, $level + 1 ) );
		}
		$html .= '</ol>' . self::notes( (array) $card['features'], $a['showVerify'] );
		$html .= '<div class="rooster-lms-learning-path__buy">' . ( $data['enrolled_all'] ? self::progress( $data ) : self::offer( $plan, $card, $data, $a['buttonLabel'] ) ) . '</div>';
		return $html . '</div></section>';
	}

	public static function steps( Plan $plan, string $lang ): ?array {
		$ids = array_slice( Services::plan_repo()->courses( $plan->id )['courses'], 0, self::MAX_STEPS * 2 );
		if ( count( $ids ) < 2 ) {
			return null;
		}
		$courses = array_filter(
			Services::course_repo()->get_many( $ids ),
			static fn( $c ): bool => $c instanceof \RoosterLMS\Content\Course && ObjectState::ACTIVE === $c->state && null === $c->archived_at
		);
		if ( count( $courses ) < 2 ) {
			return null;
		}
		$lessons = array();
		foreach ( Db::rows(
			'SELECT li.course_id, COUNT(lu.id) AS n FROM %i li JOIN %i lu ON lu.id = li.unit_id AND lu.unit_type = %d AND lu.state = %d
			WHERE li.course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') AND li.state = %d GROUP BY li.course_id',
			...array_merge(
				array( Db::table( 'items' ), Db::table( 'units' ), \RoosterLMS\Content\UnitType::LESSON->value, ObjectState::ACTIVE->value ),
				array_keys( $courses ),
				array( \RoosterLMS\Content\ItemState::ACTIVE->value )
			)
		) as $row ) {
			$lessons[ (int) $row['course_id'] ] = (int) $row['n'];
		}
		$posts = Services::posts()->for_objects( ObjectType::COURSE, array_keys( $courses ), $lang );
		if ( array() !== $posts ) {
			_prime_post_caches( array_values( array_map( 'intval', $posts ) ), false, false );
		}
		$levels = Services::course_levels()->active();
		$rank   = array();
		foreach ( array_values( $levels ) as $i => $item ) {
			$rank[ $item->id ] = $i;
		}
		$labels = array() === $levels ? array() : Services::course_levels()->labels( $levels );
		$steps  = array();
		$coded  = true;
		foreach ( $courses as $course_id => $course ) {
			$post = (int) ( $posts[ $course_id ] ?? 0 );
			if ( $post <= 0 || 'publish' !== get_post_status( $post ) ) {
				continue;
			}
			$code    = property_exists( $course, 'code' ) ? trim( (string) $course->code ) : '';
			$minutes = property_exists( $course, 'length_minutes' ) ? (int) $course->length_minutes : 0;
			$coded   = $coded && '' !== $code;
			$steps[] = array(
				'course'  => (int) $course_id,
				'title'   => Services::posts()->title( $post ),
				'url'     => Services::posts()->permalink( $post ),
				'code'    => $code,
				'level'   => $labels[ $course->level_id ] ?? '',
				'rank'    => $rank[ $course->level_id ] ?? PHP_INT_MAX,
				'length'  => '' !== trim( $course->duration_label ) ? trim( $course->duration_label ) : self::length( $minutes ),
				'lessons' => $lessons[ (int) $course_id ] ?? 0,
				'policy'  => $course->enrol_policy->value,
			);
		}
		usort(
			$steps,
			static fn( array $x, array $y ): int => $coded
				? strnatcasecmp( (string) $x['code'], (string) $y['code'] )
				: ( $x['rank'] === $y['rank'] ? strcoll( (string) $x['title'], (string) $y['title'] ) : $x['rank'] <=> $y['rank'] )
		);
		$steps  = array_slice( $steps, 0, self::MAX_STEPS );
		$ids    = array_map( static fn( array $s ): int => (int) $s['course'], $steps );
		$prices = self::prices( $plan, $ids );
		$user   = get_current_user_id();
		$enrols = $user > 0 ? Services::enrolment_repo()->for_user( $user, $ids ) : array();
		$states = $user > 0 && array() !== $enrols ? Services::progress_repo()->for_user( $user, $ids ) : array();
		$sum    = 0.0;
		$priced = true;
		$all    = array() !== $steps;
		$done   = 0;
		foreach ( $steps as $i => $step ) {
			$course = (int) $step['course'];
			$active = isset( $enrols[ $course ] ) && EnrolmentStatus::ACTIVE === $enrols[ $course ]->status;
			$state  = $active && isset( $states[ $course ] ) ? $states[ $course ] : null;
			if ( ! $active ) {
				$all = false;
			}
			if ( null !== $state && ProgressStatus::COMPLETED === $state->status ) {
				++$done;
			}
			$free = EnrolPolicy::OPEN->value === $step['policy'];
			if ( isset( $prices['courses'][ $course ] ) ) {
				$sum += $prices['courses'][ $course ]['amount'];
			} elseif ( ! $free ) {
				$priced = false;
			}
			$steps[ $i ] += array(
				'price'    => $prices['courses'][ $course ]['html'] ?? '',
				'free'     => $free,
				'enrolled' => $active,
				'status'   => null !== $state ? $state->status : null,
				'percent'  => null !== $state ? (int) $state->percent : 0,
			);
		}
		return array(
			'steps'        => $steps,
			'sum'          => $priced ? $sum : null,
			'price'        => $prices['plan'],
			'enrolled_all' => $all,
			'done'         => $done,
		);
	}

	private static function prices( Plan $plan, array $course_ids ): array {
		$out = array(
			'courses' => array(),
			'plan'    => null === $plan->display_price_minor ? null : $plan->display_price_minor / 100,
		);
		if ( array() === $course_ids || ! function_exists( 'wc_get_product' ) || ! function_exists( 'wc_get_price_to_display' ) ) {
			return $out;
		}
		$sold  = array();
		$owned = 0;
		foreach ( Db::rows(
			'SELECT target_type, target_id, IF( variation_id > 0, variation_id, product_id ) AS product FROM %i
			WHERE state = %d AND ( ( target_type = %d AND target_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') ) OR ( target_type = %d AND target_id = %d ) ) ORDER BY id',
			...array_merge( array( Db::table( 'offers' ), OfferState::ACTIVE->value, OfferTarget::COURSE->value ), $course_ids, array( OfferTarget::PLAN->value, $plan->id ) )
		) as $row ) {
			if ( OfferTarget::PLAN->value === (int) $row['target_type'] ) {
				$owned = $owned > 0 ? $owned : (int) $row['product'];
			} elseif ( ! isset( $sold[ (int) $row['target_id'] ] ) ) {
				$sold[ (int) $row['target_id'] ] = (int) $row['product'];
			}
		}
		$html = apply_filters( 'rooster_lms_catalogue_prices', array(), $sold );
		$html = is_array( $html ) ? $html : array();
		foreach ( $sold as $course_id => $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product instanceof \WC_Product || '' === (string) $product->get_price() || ! isset( $html[ $course_id ] ) || ! is_string( $html[ $course_id ] ) ) {
				continue;
			}
			$out['courses'][ $course_id ] = array(
				'html'   => $html[ $course_id ],
				'amount' => (float) wc_get_price_to_display( $product ),
			);
		}
		$product = $owned > 0 ? wc_get_product( $owned ) : null;
		if ( $product instanceof \WC_Product && '' !== (string) $product->get_price() ) {
			$out['plan'] = (float) wc_get_price_to_display( $product );
		}
		return $out;
	}

	public static function length( int $minutes ): string {
		if ( $minutes <= 0 ) {
			return '';
		}
		$h = intdiv( $minutes, 60 );
		$m = $minutes % 60;
		if ( 0 === $h ) {
			/* translators: %s: minutes. */
			return sprintf( __( '%s min', 'rooster-lms' ), Format::number( $m ) );
		}
		return 0 === $m
			/* translators: %s: hours. */
			? sprintf( __( '%s h', 'rooster-lms' ), Format::number( $h ) )
			/* translators: 1: hours, 2: minutes. */
			: sprintf( __( '%1$s h %2$s min', 'rooster-lms' ), Format::number( $h ), Format::number( $m ) );
	}

	private static function step( array $step, int $number, int $level ): string {
		$meta = array_filter( array( (string) $step['code'], (string) $step['level'] ) );
		$size = array();
		if ( $step['lessons'] > 0 ) {
			/* translators: %s: number of lessons. */
			$size[] = sprintf( _n( '%s lesson', '%s lessons', (int) $step['lessons'], 'rooster-lms' ), Format::number( (int) $step['lessons'] ) );
		}
		if ( '' !== (string) $step['length'] ) {
			$size[] = (string) $step['length'];
		}
		if ( array() !== $size ) {
			$meta[] = implode( ', ', $size );
		}
		if ( $step['enrolled'] && ProgressStatus::COMPLETED === $step['status'] ) {
			$state = '<span class="rooster-lms-learning-path__done">' . self::check() . esc_html__( 'Completed', 'rooster-lms' ) . '</span>';
			$kind  = 'done';
		} elseif ( $step['enrolled'] ) {
			/* translators: %s: how much of the course is complete, e.g. 45%. */
			$state = esc_html( sprintf( __( '%s complete', 'rooster-lms' ), Format::percent( (int) $step['percent'] ) ) );
			$kind  = 'progress';
		} elseif ( '' !== (string) $step['price'] ) {
			$state = wp_kses_post( Plans::without_tax_note( (string) $step['price'] ) );
			$kind  = 'price';
		} else {
			$state = $step['free'] ? esc_html__( 'Free', 'rooster-lms' ) : '';
			$kind  = $step['free'] ? 'free' : 'none';
		}
		return '<li class="rooster-lms-learning-path__step" data-course="' . esc_attr( (string) $step['course'] ) . '" data-state="' . esc_attr( $kind ) . '"' . \RoosterLMS\UI\States::state_beside( $kind ) . '>'
			. '<span class="rooster-lms-learning-path__number" aria-hidden="true">' . esc_html( Format::number( $number ) ) . '</span>'
			. '<div class="rooster-lms-learning-path__course">'
			. '<h' . $level . ' class="rooster-lms-learning-path__name"><a class="rooster-lms-learning-path__link" href="' . esc_url( (string) $step['url'] ) . '">' . esc_html( (string) $step['title'] ) . '</a></h' . $level . '>'
			. ( array() !== $meta ? '<p class="rooster-lms-learning-path__meta">' . esc_html( implode( ' · ', $meta ) ) . '</p>' : '' )
			. '</div>'
			. '<p class="rooster-lms-learning-path__state">' . $state . '</p>'
			. '</li>';
	}

	private static function notes( array $lines, bool $verify ): string {
		$page  = $verify ? (int) Settings::get( 'certificate_verify_page_id' ) : 0;
		$link  = $page > 0 && 'publish' === get_post_status( $page ) ? ' <a href="' . esc_url( (string) get_permalink( $page ) ) . '">' . esc_html__( 'Verify a certificate', 'rooster-lms' ) . '</a>' : '';
		$lines = array_values( array_filter( array_map( 'strval', $lines ), static fn( string $l ): bool => '' !== trim( $l ) ) );
		if ( array() === $lines && '' === $link ) {
			return '';
		}
		$html = '<div class="rooster-lms-learning-path__notes">';
		if ( array() === $lines ) {
			return $html . '<p>' . ltrim( $link ) . '</p></div>';
		}
		$last = count( $lines ) - 1;
		foreach ( $lines as $i => $line ) {
			$html .= '<p>' . esc_html( $line ) . ( $i === $last ? $link : '' ) . '</p>';
		}
		return $html . '</div>';
	}

	private static function offer( Plan $plan, array $card, array $data, string $label ): string {
		$html  = '<div class="rooster-lms-learning-path__price">';
		$price = Plans::without_tax_note( (string) $card['price_html'] );
		$sum   = $data['sum'];
		$own   = $data['price'];
		if ( '' !== $price ) {
			$html .= '<p class="rooster-lms-learning-path__amount">' . wp_kses_post( $price );
			$save  = null !== $sum && null !== $own && $sum - $own >= 0.01 && function_exists( 'wc_price' );
			if ( $save ) {
				$html .= ' <s class="rooster-lms-learning-path__was"><span class="screen-reader-text">' . esc_html__( 'Bought one by one:', 'rooster-lms' ) . ' </span>' . wp_kses_post( wc_price( $sum ) ) . '</s>';
			}
			$html .= '</p>';
			if ( $save ) {
				$count = count( $data['steps'] );
				$html .= '<p class="rooster-lms-learning-path__saving">' . wp_kses_post(
					sprintf(
						/* translators: 1: the amount saved, 2: the number of courses. */
						_n( '%1$s less than the %2$s course bought one by one', '%1$s less than the %2$s courses bought one by one', $count, 'rooster-lms' ),
						wc_price( $sum - $own ),
						Format::number( $count )
					)
				) . '</p>';
			}
		}
		$html .= '</div>';
		if ( '' !== (string) $card['cta_url'] ) {
			$words = '' !== $label ? $label : ( PlanCta::BUY === $plan->cta ? __( 'Start the path', 'rooster-lms' ) : (string) $card['cta_label'] );
			$html .= Ui::button(
				$words,
				'primary',
				array(
					'href'      => (string) $card['cta_url'],
					'class'     => 'wp-element-button rooster-lms-learning-path__cta',
					'data-plan' => (string) $plan->id,
				)
			);
		}
		return $html;
	}

	private static function progress( array $data ): string {
		$count = count( $data['steps'] );
		$done  = (int) $data['done'];
		$html  = '<div class="rooster-lms-learning-path__progress">'
			. Markup::bar( (int) floor( 100 * $done / max( 1, $count ) ) )
			. '<p class="rooster-lms-learning-path__count">' . esc_html(
				sprintf(
					/* translators: 1: courses complete, 2: courses in the path. */
					_n( '%1$s of %2$s course complete', '%1$s of %2$s courses complete', $count, 'rooster-lms' ),
					Format::number( $done ),
					Format::number( $count )
				)
			) . '</p></div>';
		foreach ( $data['steps'] as $i => $step ) {
			if ( ProgressStatus::COMPLETED !== $step['status'] ) {
				return $html . Ui::button(
					/* translators: %s: the step's number in the path. */
					sprintf( __( 'Continue with course %s', 'rooster-lms' ), Format::number( $i + 1 ) ),
					'primary',
					array(
						'href'  => (string) $step['url'],
						'class' => 'wp-element-button rooster-lms-learning-path__cta',
					)
				);
			}
		}
		return $html;
	}

	private static function image( Plan $plan, string $lang ): string {
		$post  = (int) ( Services::plan_repo()->posts( array( $plan->id ), $lang )[ $plan->id ] ?? 0 );
		$image = $post > 0 ? (int) get_post_thumbnail_id( $post ) : 0;
		if ( $image <= 0 && $plan->home_post_id > 0 ) {
			$image = (int) get_post_thumbnail_id( $plan->home_post_id );
		}
		if ( $image <= 0 ) {
			return '';
		}
		$img = wp_get_attachment_image(
			$image,
			'large',
			false,
			array(
				'class'    => 'rooster-lms-learning-path__photo',
				'alt'      => trim( (string) get_post_meta( $image, '_wp_attachment_image_alt', true ) ),
				'sizes'    => '(min-width: 1024px) 45vw, 92vw',
				'loading'  => 'lazy',
				'decoding' => 'async',
			)
		);
		return '' === $img ? '' : '<figure class="rooster-lms-learning-path__image">' . $img . '</figure>';
	}

	private static function check(): string {
		if ( function_exists( 'rooster_icon' ) && \RoosterLMS\UI\Theme::declares( 'C11' ) ) {
			$icon = (string) rooster_icon(
				'check',
				array(
					'width'  => 16,
					'height' => 16,
				)
			);
			if ( '' !== $icon ) {
				return '<span class="rooster-lms-learning-path__icon" aria-hidden="true">' . $icon . '</span>';
			}
		}
		return '<span class="rooster-lms-learning-path__icon" aria-hidden="true"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg></span>';
	}
}
