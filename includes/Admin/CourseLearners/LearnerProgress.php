<?php

namespace RoosterLMS\Admin\CourseLearners;

use RoosterLMS\Admin\MA\Screen;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\CourseBuilder\Lessons\Kinds;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\KindIcon;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class LearnerProgress {

	public static function items( int $course_id, int $user_id, int $cycle ): array {
		$rows     = Db::rows(

				'SELECT i.id, i.unit_id, i.section_id, i.is_required, u.unit_type, u.lesson_kind, s.title AS s_title,
					ip.status, ip.score, ip.attempts, ip.time_spent_sec, ip.completed_at,
					(SELECT MAX(ls.provider) FROM %i ls WHERE ls.unit_id = u.id AND ls.placement = %d AND ls.state <> %d) AS provider
				FROM %i i
				JOIN %i u ON u.id = i.unit_id
				LEFT JOIN %i s ON s.id = i.section_id
				LEFT JOIN %i ip ON ip.user_id = %d AND ip.item_id = i.id AND ip.cycle = %d
				WHERE i.course_id = %d AND i.state = 1
				ORDER BY i.section_id IS NOT NULL, COALESCE(s.position, 0), i.position, i.id',
				Db::table( 'live_sessions' ),
				Placement::LESSON->value,
				SessionState::TRASHED->value,
				Db::table( 'items' ),
				Db::table( 'units' ),
				Db::table( 'sections' ),
				Db::table( 'item_progress' ),
				$user_id,
				$cycle,
				$course_id

		);
		$titles   = Screen::unit_titles( array_map( static fn( array $r ): int => (int) $r['unit_id'], $rows ) );
		$sections = array();
		foreach ( $rows as $row ) {
			if ( null !== $row['section_id'] ) {
				$sections[ (int) $row['section_id'] ] = (string) $row['s_title'];
			}
		}
		$lang = Switcher::current();
		if ( array() !== $sections && ! Strings::writes_stored( $lang ) ) {
			$sections = array_replace( $sections, array_filter( Services::strings()->translate_many( TextObject::SECTION, $sections, Strings::edit_language( $lang ) ), 'strlen' ) );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'item'      => (int) $row['id'],
				'title'     => (string) ( $titles[ (int) $row['unit_id'] ] ?? '#' . (int) $row['unit_id'] ),
				'kind'      => Kinds::of_row( (int) $row['unit_type'], null === $row['lesson_kind'] ? null : (int) $row['lesson_kind'], null === $row['provider'] ? null : (int) $row['provider'] ),
				'section'   => null === $row['section_id'] ? '' : (string) ( $sections[ (int) $row['section_id'] ] ?? '' ),
				'required'  => 1 === (int) $row['is_required'],
				'status'    => ProgressStatus::tryFrom( (int) ( $row['status'] ?? 0 ) ) ?? ProgressStatus::NOT_STARTED,
				'completed' => null === $row['completed_at'] ? null : (string) $row['completed_at'],
				'score'     => null === $row['score'] ? null : (float) $row['score'],
				'attempts'  => (int) ( $row['attempts'] ?? 0 ),
				'seconds'   => (int) ( $row['time_spent_sec'] ?? 0 ),
			);
		}
		return $out;
	}

	public static function html( int $course_id, int $user_id ): string {
		return self::view( $course_id, $user_id )['body'];
	}

	public static function view( int $course_id, int $user_id ): array {
		$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $course_id ) )[ $course_id ] ?? null;
		if ( null === $enrolment ) {
			return array(
				'body' => Ui::empty_state( __( 'Not a learner of this course', 'rooster-lms' ), __( 'This person has never been enrolled in the course.', 'rooster-lms' ) ),
				'menu' => '',
			);
		}
		$snap   = Services::progress_repo()->for_user( $user_id, array( $course_id ) )[ $course_id ] ?? null;
		$status = null === $snap ? ProgressStatus::NOT_STARTED : $snap->status;
		$html   = '<dl class="rooster-lms-course-learners__facts">'
			. self::fact( __( 'Enrolment', 'rooster-lms' ), esc_html( $enrolment->status->label() ) . ' · ' . esc_html( Format::date( $enrolment->enrolled_at ) ) )
			. self::fact( __( 'Status', 'rooster-lms' ), Ui::badge( $status->label(), self::tone( $status ) . ' sm' ) )
			. self::fact( __( 'Progress', 'rooster-lms' ), \RoosterLMS\Blocks\Markup::bar( null === $snap ? 0 : $snap->percent ) . ( null !== $snap && $snap->items_total > 0 ? ' <span class="rooster-lms-muted">' . esc_html( sprintf( /* translators: 1: items done, 2: required items. */ __( '%1$s of %2$s required', 'rooster-lms' ), Format::number( $snap->items_done ), Format::number( $snap->items_total ) ) ) . '</span>' : '' ) )
			. self::fact( __( 'Last activity', 'rooster-lms' ), esc_html( self::when( null === $snap ? null : $snap->last_activity_at ) ) )
			. ( null !== $snap && null !== $snap->completed_at ? self::fact( __( 'Completed', 'rooster-lms' ), esc_html( Format::date( $snap->completed_at ) ) ) : '' )
			. ( $enrolment->cycle > 1 ? self::fact( __( 'Cycle', 'rooster-lms' ), esc_html( Format::number( $enrolment->cycle ) ) ) : '' )
			. '</dl>';
		$items  = self::items( $course_id, $user_id, $enrolment->cycle );
		if ( array() === $items ) {
			return array(
				'body' => $html . Ui::empty_state( __( 'The course has no lessons yet', 'rooster-lms' ) ),
				'menu' => '',
			);
		}
		$attempts = self::attempts( $course_id, $user_id, $enrolment->cycle );
		$may      = EnrolmentStatus::ACTIVE === $enrolment->status && LearnerActions::may_act( $course_id );
		$left     = count( array_filter( $items, static fn( array $i ): bool => $i['required'] && ProgressStatus::COMPLETED !== $i['status'] ) );
		$done     = ProgressStatus::COMPLETED === $status;
		$menu     = '';
		if ( $may ) {
			$user = get_userdata( $user_id );
			$name = $user instanceof \WP_User ? (string) $user->display_name : '';
			$menu = RowActions::menu( LearnerActions::learner_items( $course_id, $user_id, $name, $status, $left ), $name );
		}
		$body = '';
		foreach ( $items as $item ) {
			$label = Kinds::label( $item['kind'] );
			$last  = $item['required'] && 1 === $left && ProgressStatus::COMPLETED !== $item['status'];
			$body .= '<tr data-item="' . esc_attr( (string) $item['item'] ) . '" data-status="' . esc_attr( $item['status']->slug() ) . '">'
				. '<td><span class="rooster-lms-course-learners__item">' . KindIcon::labelled( $item['kind'], $label ) . ' <span>' . esc_html( $item['title'] ) . '</span></span>'
				. ( '' !== $item['section'] ? '<br /><span class="rooster-lms-muted">' . esc_html( $item['section'] ) . '</span>' : '' )
				. self::attempts_html( $attempts[ $item['item'] ] ?? array() ) . '</td>'
				. '<td>' . ( $item['required'] ? esc_html__( 'Required', 'rooster-lms' ) : '<span class="rooster-lms-muted">' . esc_html__( 'Optional', 'rooster-lms' ) . '</span>' ) . '</td>'
				. '<td>' . Ui::badge( $item['status']->label(), self::tone( $item['status'] ) . ' sm' ) . '</td>'
				. '<td>' . esc_html( self::when( $item['completed'] ) ) . '</td>'
				. '<td>' . esc_html( null === $item['score'] ? '—' : Screen::percent( $item['score'] ) ) . '</td>'
				. '<td>' . esc_html( $item['attempts'] > 0 ? Format::number( $item['attempts'] ) : '—' ) . '</td>'
				. '<td>' . esc_html( $item['seconds'] > 0 ? self::duration( $item['seconds'] ) : '—' ) . '</td>'
				. ( $may ? '<td class="rooster-lms-course-learners__actions">' . RowActions::menu( LearnerActions::item_items( $course_id, $user_id, $item['item'], $item['status'], $last, $done ), $item['title'] ) . '</td>' : '' )
				. '</tr>';
		}
		$head = array(
			__( 'Lesson', 'rooster-lms' ),
			__( 'Required', 'rooster-lms' ),
			__( 'Status', 'rooster-lms' ),
			__( 'Completed', 'rooster-lms' ),
			new Column( 'score', __( 'Score', 'rooster-lms' ), false, 'end' ),
			new Column( 'attempts', __( 'Attempts', 'rooster-lms' ), false, 'end' ),
			new Column( 'time', __( 'Time spent', 'rooster-lms' ), false, 'end' ),
		);
		if ( $may ) {
			$head[] = new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'end', false, true, false, true );
		}
		return array(
			'body' => $html . DataTable::bare( $head, $body, 'rooster-lms-course-learners__progress', __( 'The learner\'s progress in each lesson', 'rooster-lms' ) ),
			'menu' => $menu,
		);
	}

	public static function attempts( int $course_id, int $user_id, int $cycle ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d ORDER BY item_id, attempt_no /* outside-tx */', Db::table( 'attempts' ), $user_id, $course_id, $cycle ) as $row ) {
			$out[ (int) $row['item_id'] ][] = \RoosterLMS\Assessment\Attempt::from_row( $row );
		}
		return $out;
	}

	private static function attempts_html( array $attempts ): string {
		if ( array() === $attempts ) {
			return '';
		}
		$h = '<ul class="rooster-lms-course-learners__attempts">';
		foreach ( $attempts as $a ) {
			/* translators: 1: attempt number, 2: score, 3: result or status. */
			$text = sprintf( __( 'Attempt %1$s · %2$s · %3$s', 'rooster-lms' ), Format::number( $a->attempt_no ), null === $a->score_pct ? '—' : Screen::percent( (float) $a->score_pct ), \RoosterLMS\Assessment\AttemptStatus::GRADED === $a->status && $a->mode->decides_result() ? $a->result->label() : $a->status->label() );
			$h   .= '<li data-attempt="' . esc_attr( (string) $a->id ) . '">' . esc_html( $text ) . \RoosterLMS\Admin\RowActions::html( \RoosterLMS\Admin\Reports\AttemptActions::items( $a ) ) . '</li>';
		}
		return $h . '</ul>';
	}

	private static function fact( string $term, string $value_html ): string {
		return '<div><dt>' . esc_html( $term ) . '</dt><dd>' . $value_html . '</dd></div>';
	}

	private static function when( ?string $utc ): string {
		$text = Format::datetime( $utc );
		return '' !== $text ? $text : '—';
	}

	public static function tone( ProgressStatus $status ): string {
		return match ( $status ) {
			ProgressStatus::COMPLETED => 'success',
			ProgressStatus::IN_PROGRESS => 'info',
			default => 'secondary',
		};
	}

	public static function duration( int $seconds ): string {
		if ( $seconds < 60 ) {
			/* translators: %s: seconds. */
			return sprintf( __( '%s s', 'rooster-lms' ), Format::number( $seconds ) );
		}
		$minutes = intdiv( $seconds, 60 );
		if ( $minutes < 60 ) {
			/* translators: %s: minutes. */
			return sprintf( __( '%s min', 'rooster-lms' ), Format::number( $minutes ) );
		}
		/* translators: 1: hours, 2: minutes (two digits). */
		return sprintf( __( '%1$s h %2$s min', 'rooster-lms' ), Format::number( intdiv( $minutes, 60 ) ), str_pad( (string) ( $minutes % 60 ), 2, '0', STR_PAD_LEFT ) );
	}
}
