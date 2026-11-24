<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Content\ItemState;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class CertificatePreview {

	public const NAME = 'certificate-preview';

	public static function attributes( array $attributes ): array {
		return array(
			'coursePost' => isset( $attributes['coursePost'] ) ? max( 0, (int) $attributes['coursePost'] ) : 0,
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a         = self::attributes( $attributes );
		$course_id = Context::course_id( $a, $block );
		$course    = $course_id > 0 ? Services::course_repo()->get( $course_id ) : null;
		if ( null === $course || null === $course->certificate_tpl_id || ! Services::gate()->can_view_course( get_current_user_id(), $course_id )->allowed ) {
			return \RoosterLMS\Display\View::editor_empty( self::NAME, $block, __( 'Choose a course that gives a certificate: its certificate shows here as a sample.', 'rooster-lms' ) );
		}
		$lang  = Switcher::current();
		$title = (string) ( Services::posts()->titles( ObjectType::COURSE, array( $course_id ), $lang )[ $course_id ]['title'] ?? '' );
		$facts = self::facts( $course_id, $course->duration_label, (int) ( $course->length_minutes ?? 0 ), $lang );
		$site  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		return '<div ' . Markup::wrapper( self::NAME, $block ) . '>'
			/* translators: %s: the course's title. */
			. '<p class="screen-reader-text">' . esc_html( sprintf( __( 'A sample of the certificate of completion of the course %s.', 'rooster-lms' ), $title ) ) . '</p>'
			. '<div class="rooster-lms-certificate-preview__sheet" aria-hidden="true">'
			. ( '' !== $site ? '<p class="rooster-lms-certificate-preview__academy">' . esc_html( $site ) . '</p>' : '' )
			. '<p class="rooster-lms-certificate-preview__title">' . esc_html__( 'Certificate of completion', 'rooster-lms' ) . '</p>'
			. '<span class="rooster-lms-certificate-preview__rule"></span>'
			. '<p class="rooster-lms-certificate-preview__course">' . esc_html( implode( ' · ', array_merge( array( $title ), $facts ) ) ) . '</p>'
			. '<p class="rooster-lms-certificate-preview__name">' . esc_html__( 'Your name here', 'rooster-lms' ) . '</p>'
			. '</div></div>';
	}

	public static function facts( int $course_id, string $duration, int $minutes, string $lang ): array {
		$row      = Db::row(
			'SELECT ( SELECT COUNT(*) FROM %i s WHERE s.course_id = %d ) AS sections, ( SELECT COUNT(lu.id) FROM %i li JOIN %i lu ON lu.id = li.unit_id AND lu.unit_type = %d AND lu.state = %d WHERE li.course_id = %d AND li.state = %d ) AS lessons',
			Db::table( 'sections' ),
			$course_id,
			Db::table( 'items' ),
			Db::table( 'units' ),
			UnitType::LESSON->value,
			ObjectState::ACTIVE->value,
			$course_id,
			ItemState::ACTIVE->value
		);
		$sections = (int) ( $row['sections'] ?? 0 );
		$lessons  = (int) ( $row['lessons'] ?? 0 );
		$out      = array();
		if ( $sections > 0 ) {
			/* translators: %s: number of sections. */
			$out[] = sprintf( _n( '%s section', '%s sections', $sections, 'rooster-lms' ), Format::number( $sections ) );
		}
		if ( $lessons > 0 ) {
			/* translators: %s: number of lessons. */
			$out[] = sprintf( _n( '%s lesson', '%s lessons', $lessons, 'rooster-lms' ), Format::number( $lessons ) );
		}
		$duration = trim( $duration );
		if ( '' !== $duration ) {
			$duration = (string) ( Services::strings()->translate_fields( TextObject::COURSE, $course_id, array( 'duration_label' => $duration ), $lang )['duration_label'] ?? $duration );
		} elseif ( $minutes > 0 ) {
			$duration = \RoosterLMS\Certificates\CertificateRenderer::duration_text( $minutes );
		}
		if ( '' !== trim( $duration ) ) {
			$out[] = trim( $duration );
		}
		return $out;
	}
}
