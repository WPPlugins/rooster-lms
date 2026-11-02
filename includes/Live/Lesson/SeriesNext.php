<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Blocks\LiveData;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Phase;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Routing\Urls;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class SeriesNext {

	public static function find( array $course_ids, ?\DateTimeImmutable $now = null ): ?array {
		$course_ids = array_values( array_unique( array_filter( array_map( 'intval', $course_ids ) ) ) );
		if ( array() === $course_ids ) {
			return null;
		}
		$now = $now ?? \RoosterLMS\Live\PhaseService::now();
		global $wpdb;
		$base = SqlPart::of( 'SELECT o.* FROM %i o JOIN %i s ON s.id = o.session_id JOIN %i c ON c.id = s.course_id WHERE s.state = %d AND s.placement IN (%d, %d) AND c.state = %d AND c.visibility = %d AND s.course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'live_occurrences' ), Db::table( 'live_sessions' ), Db::table( 'courses' ), SessionState::ACTIVE->value, Placement::LESSON->value, Placement::ACTIVITY->value, ObjectState::ACTIVE->value, CourseVisibility::PUBLIC->value ), $course_ids ) );
		$row  = Db::row( $base->add( SqlPart::of( ' AND o.state = %d AND o.ends_at > %s ORDER BY o.starts_at LIMIT 1', Occurrence::SCHEDULED, $now->format( 'Y-m-d H:i:s' ) ) ) );
		$rec  = false;
		if ( null === $row ) {
			$row = Db::row( $base->add( SqlPart::of( ' AND o.phase = %d ORDER BY o.starts_at DESC LIMIT 1', Phase::RECORDED->value ) ) );
			$rec = true;
		}
		if ( null === $row ) {
			return null;
		}
		$o = Occurrence::from_row( $row );
		$s = Services::live_session_repo()->get( $o->session_id );
		return null === $s ? null : array(
			'session'    => $s,
			'occurrence' => $o,
			'recorded'   => $rec,
		);
	}

	public static function courses( int $course_id, bool $editions, int $category_id ): array {
		$out = array();
		if ( $course_id > 0 ) {
			$out[] = $course_id;
			if ( $editions ) {
				$links = Services::course_links();
				$out   = array_merge( $out, $links->earlier_editions( $course_id ), $links->later_editions( $course_id ) );
			}
		}
		if ( $category_id > 0 ) {
			$cats = Services::category_repo()->subtree_ids( $category_id );
			if ( array() !== $cats ) {
				$out = array_merge( $out, array_map( 'intval', Db::col( 'SELECT DISTINCT object_id FROM %i WHERE object_type = %d AND category_id IN (' . implode( ',', array_fill( 0, count( $cats ), '%d' ) ) . ')', array_merge( array( Db::table( 'category_objects' ), ObjectType::COURSE->value ), $cats ) ) ) );
			}
		}
		return array_values( array_unique( $out ) );
	}

	public static function card( ?array $found ): string {
		if ( null === $found ) {
			return '';
		}
		LiveMarkup::enqueue();
		$s     = $found['session'];
		$o     = $found['occurrence'];
		$title = LiveData::titles( array( $s ) )[ $s->id ];
		$page  = Links::session( $s );
		$now   = \RoosterLMS\Live\PhaseService::now();
		$state = $found['recorded'] ? LiveMarkup::state( $s, null, $now ) : LiveMarkup::state( $s, $o, $now );
		$data  = $found['recorded'] ? array() : LiveMarkup::data( $s, $o, $state, $now );
		$badge = $found['recorded'] ? Ui::badge( __( 'Recording available', 'rooster-lms' ), 'success sm' ) : Ui::badge( __( 'Next live lesson', 'rooster-lms' ), 'info sm' );
		$url   = Urls::course_url( $s->course_id );
		$label = $found['recorded'] ? __( 'Watch the recording', 'rooster-lms' ) : __( 'Book your place', 'rooster-lms' );
		$buy    = (string) apply_filters( 'rooster_lms_buy_button_html', '', $s->course_id, $s->unit_id, get_current_user_id(), $o->id, $found['recorded'] ? 'recorded' : 'live' );
		$button = '' !== $buy ? $buy : ( '' !== $url ? Ui::button( $label, 'primary', array( 'href' => $url ) ) : '' );
		$name   = '' !== $page ? '<a href="' . esc_url( $page ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
		$status = $found['recorded'] ? '' : '<p class="rooster-lms-live__status" data-rl-live-status>' . esc_html( LiveMarkup::state_text( $state, $o->start()->getTimestamp() - $now->getTimestamp() ) ) . '</p>';
		return '<div class="rooster-lms rooster-lms-live rooster-lms-live-series"' . Ui::attrs( $data ) . '><div class="rooster-lms-card rooster-lms-live__card"><div class="rooster-lms-card__body">'
			. '<p class="rooster-lms-live__eyebrow">' . $badge . '</p>'
			. '<h3 class="rooster-lms-live__title">' . $name . '</h3>'
			. '<p class="rooster-lms-live__when"><time datetime="' . esc_attr( $o->start()->format( 'Y-m-d\TH:i:s\Z' ) ) . '">' . esc_html( LiveMarkup::when( $s, $o->start() ) ) . '</time></p>'
			. '<p class="rooster-lms-live__sub"><span class="rooster-lms-live__duration">' . esc_html( LiveMarkup::duration( $s->duration_min ) ) . '</span><span class="rooster-lms-live__local" data-rl-live-local></span></p>'
			. $status
			. '<div class="rooster-lms-live__actions">' . wp_kses_post( $button ) . '</div>'
			. '<span class="screen-reader-text" aria-live="polite" data-rl-live-say></span></div></div></div>';
	}
}
