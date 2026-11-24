<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Account\AccountUrls;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Learner;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Content\Item;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;
use RoosterLMS\Progress\ProgressSnapshot;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\Reports\MyCoursesQuery;
use RoosterLMS\Routing\Urls;

defined( 'ABSPATH' ) || exit;

final class ContinueLearning {

	private static int $n = 0;

	public static function attributes( array $attributes ): array {
		return array(
			'coursePost'    => isset( $attributes['coursePost'] ) ? max( 0, (int) $attributes['coursePost'] ) : 0,
			'showProgress'  => ! isset( $attributes['showProgress'] ) || (bool) $attributes['showProgress'],
			'showMyCourses' => ! isset( $attributes['showMyCourses'] ) || (bool) $attributes['showMyCourses'],
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$attributes = self::attributes( $attributes );
		$user_id    = get_current_user_id();
		if ( $user_id <= 0 ) {
			return '';
		}
		$lang      = Switcher::current();
		$course_id = self::course( $user_id, $attributes['coursePost'], $lang );
		$snapshot  = $course_id > 0 ? Learner::snapshot( $user_id, $course_id ) : null;
		if ( null === $snapshot || ProgressStatus::COMPLETED === $snapshot->status ) {
			return '';
		}
		$scope = Services::progress_repo()->scoped()->one( $user_id, $course_id );
		if ( null !== $scope && ! $scope->counts() ) {
			return '';
		}
		Interactivity::no_page_cache();

		$title  = (string) ( Services::posts()->titles( ObjectType::COURSE, array( $course_id ), $lang )[ $course_id ]['title'] ?? '' );
		$curl   = Urls::course_url( $course_id, $lang );
		$course = '' !== $curl ? '<a href="' . esc_url( $curl ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
		$next   = self::next( $user_id, $course_id, $lang );
		$html   = '<p class="rooster-lms-continue-learning__text">' . self::sentence( $user_id, $snapshot, $course, $next ) . '</p>';

		if ( $attributes['showProgress'] ) {
			$html .= self::progress( $snapshot, null === $scope ? null : $scope->percent() );
		}

		$actions = '';
		if ( null !== $next ) {
			$label = 0 === $snapshot->items_done
				/* translators: %s: the lesson's number in the course. */
				? sprintf( __( 'Start lesson %s', 'rooster-lms' ), Format::number( $next['number'] ) )
				/* translators: %s: the lesson's number in the course. */
				: sprintf( __( 'Resume lesson %s', 'rooster-lms' ), Format::number( $next['number'] ) );
			$actions .= '<a class="rooster-lms-button wp-element-button" href="' . esc_url( $next['url'] ) . '">' . esc_html( $label ) . '</a>';
		} elseif ( '' !== $curl ) {
			$actions .= '<a class="rooster-lms-button wp-element-button" href="' . esc_url( $curl ) . '">' . esc_html__( 'Open the course', 'rooster-lms' ) . '</a>';
		}
		if ( $attributes['showMyCourses'] && AccountUrls::has_page() ) {
			$actions .= '<a class="rooster-lms-continue-learning__link" href="' . esc_url( AccountUrls::url( 'courses' ) ) . '">' . esc_html__( 'My courses', 'rooster-lms' ) . '</a>';
		}
		if ( '' !== $actions ) {
			$html .= '<p class="rooster-lms-continue-learning__actions">' . $actions . '</p>';
		}

		$id = 'rooster-lms-continue-' . ( ++self::$n );
		return '<section ' . Markup::wrapper(
			'continue-learning',
			$block,
			array(
				'aria-labelledby' => $id,
				'data-course'     => $course_id,
				'data-percent'    => $snapshot->percent,
			)
		) . '><div class="rooster-lms-continue-learning__in">'
			. '<h2 class="screen-reader-text" id="' . esc_attr( $id ) . '">' . esc_html__( 'Continue learning', 'rooster-lms' ) . '</h2>'
			. $html . '</div></section>';
	}

	public static function where( int $user_id ): ?array {
		if ( $user_id <= 0 ) {
			return null;
		}
		$lang      = Switcher::current();
		$course_id = self::course( $user_id, 0, $lang );
		$snapshot  = $course_id > 0 ? Learner::snapshot( $user_id, $course_id ) : null;
		if ( null === $snapshot || ProgressStatus::COMPLETED === $snapshot->status ) {
			return null;
		}
		$scope = Services::progress_repo()->scoped()->one( $user_id, $course_id );
		if ( null !== $scope && ! $scope->counts() ) {
			return null;
		}
		$total = max( 0, $snapshot->items_total );
		return array(
			'course_id' => $course_id,
			'title'     => (string) ( Services::posts()->titles( ObjectType::COURSE, array( $course_id ), $lang )[ $course_id ]['title'] ?? '' ),
			'url'       => Urls::course_url( $course_id, $lang ),
			'next'      => self::next( $user_id, $course_id, $lang, false ),
			'done'      => min( $snapshot->items_done, $total ),
			'total'     => null === $scope ? $total : 0,
			'percent'   => null === $scope ? $snapshot->percent : $scope->percent(),
			'scoped'    => null !== $scope,
		);
	}

	private static function course( int $user_id, int $course_post, string $lang ): int {
		if ( $course_post > 0 ) {
			$course_id = Services::courses()->resolve_post( $course_post );
			if ( $course_id <= 0 || ! Services::gate()->can_view_course( $user_id, $course_id )->allowed || ! Learner::is_enrolled( $user_id, $course_id ) ) {
				return 0;
			}
			return $course_id;
		}
		foreach ( array( ProgressStatus::IN_PROGRESS, ProgressStatus::NOT_STARTED ) as $status ) {
			$rows = Services::my_courses()->page( $user_id, new MyCoursesQuery( $status, 1, 1, $lang ) )->rows;
			if ( array() !== $rows ) {
				return (int) $rows[0]->course_id;
			}
		}
		return 0;
	}

	private static function next( int $user_id, int $course_id, string $lang, bool $length = true ): ?array {
		$outline   = Learner::outline( $course_id );
		$decisions = Services::gate()->open_items( $user_id, $outline );
		$statuses  = Learner::item_statuses( $user_id, $course_id );
		$found     = null;
		$number    = 0;
		foreach ( $outline->items as $i => $item ) {
			$allowed = isset( $decisions[ $item->id ] ) && $decisions[ $item->id ]->allowed;
			$done    = ProgressStatus::COMPLETED === ( $statuses[ $item->id ] ?? ProgressStatus::NOT_STARTED );
			if ( $allowed && ! $done ) {
				$found  = $item;
				$number = (int) $i + 1;
				break;
			}
		}
		if ( ! $found instanceof Item ) {
			return null;
		}
		$url = Urls::item_url( $course_id, $found->id, $lang );
		if ( '' === $url ) {
			return null;
		}
		$post_id = (int) ( Services::posts()->for_objects( ObjectType::UNIT, array( $found->unit_id ), $lang )[ $found->unit_id ] ?? 0 );
		$unit    = $length ? Services::unit_repo()->lesson_fields( array( $found->unit_id ) )[ $found->unit_id ] ?? null : null;
		$seconds = null === $unit ? 0 : (int) $unit->duration_sec;
		if ( $length && $seconds <= 0 ) {
			$media   = Services::media_repo()->for_owner( MediaOwner::UNIT, $found->unit_id, MediaRole::PRIMARY );
			$seconds = null === $media ? 0 : (int) $media->duration_sec;
		}
		return array(
			'number'  => $number,
			'title'   => $post_id > 0 ? wp_strip_all_tags( Services::posts()->title( $post_id ) ) : '',
			'url'     => $url,
			'minutes' => $seconds > 0 ? max( 1, (int) round( $seconds / 60 ) ) : 0,
		);
	}

	private static function sentence( int $user_id, ProgressSnapshot $snapshot, string $course, ?array $next ): string {
		$user = get_userdata( $user_id );
		$name = $user instanceof \WP_User ? trim( (string) $user->first_name ) : '';
		if ( '' === $name && $user instanceof \WP_User ) {
			$name = trim( (string) $user->display_name );
		}
		$done = $snapshot->items_done;
		if ( 0 === $done ) {
			$first = '' !== $name
				/* translators: 1: the learner's first name, 2: the course's title (a link). */
				? sprintf( __( '%1$s, you are enrolled in %2$s.', 'rooster-lms' ), esc_html( $name ), $course )
				/* translators: %s: the course's title (a link). */
				: sprintf( __( 'You are enrolled in %s.', 'rooster-lms' ), $course );
		} else {
			$count = '<span class="rooster-lms-continue-learning__count">' . esc_html(
				/* translators: %s: a number of lessons. */
				sprintf( _n( '%s lesson', '%s lessons', $done, 'rooster-lms' ), Format::number( $done ) )
			) . '</span>';
			$first = '' !== $name
				/* translators: 1: the learner's first name, 2: a number of lessons ("8 lessons"), 3: the course's title (a link). */
				? sprintf( __( '%1$s, you are %2$s into %3$s.', 'rooster-lms' ), esc_html( $name ), $count, $course )
				/* translators: 1: a number of lessons ("8 lessons"), 2: the course's title (a link). */
				: sprintf( __( 'You are %1$s into %2$s.', 'rooster-lms' ), $count, $course );
		}
		if ( null === $next ) {
			return $first;
		}
		$number = esc_html( Format::number( $next['number'] ) );
		$title  = esc_html( $next['title'] );
		if ( $next['minutes'] > 0 ) {
			/* translators: %s: a number of minutes. */
			$minutes = '<span class="rooster-lms-continue-learning__minutes">' . esc_html( sprintf( __( '%s min', 'rooster-lms' ), Format::number( $next['minutes'] ) ) ) . '</span>';
			/* translators: 1: the lesson's number in the course, 2: its title, 3: its length ("14 min"). */
			$then = sprintf( __( 'Next is lesson %1$s, %2$s, %3$s.', 'rooster-lms' ), $number, $title, $minutes );
		} else {
			/* translators: 1: the lesson's number in the course, 2: its title. */
			$then = sprintf( __( 'Next is lesson %1$s, %2$s.', 'rooster-lms' ), $number, $title );
		}
		return $first . ' ' . $then;
	}

	private static function progress( ProgressSnapshot $snapshot, ?int $scoped ): string {
		$percent = null === $scoped ? $snapshot->percent : $scoped;
		$total   = max( 0, $snapshot->items_total );
		$done    = min( $snapshot->items_done, $total );
		/* translators: %s: a percentage ("44%"). */
		$share = sprintf( __( '%s%%', 'rooster-lms' ), Format::number( $percent ) );
		if ( null === $scoped && $total > 0 ) {
			/* translators: 1: lessons completed, 2: lessons in the course. */
			$count = sprintf( _n( '%1$s of %2$s lesson', '%1$s of %2$s lessons', $total, 'rooster-lms' ), Format::number( $done ), Format::number( $total ) );
			$bar   = '<progress class="rooster-lms-continue-learning__bar" value="' . esc_attr( (string) $done ) . '" max="' . esc_attr( (string) $total ) . '" aria-label="' . esc_attr(
				/* translators: %s: "8 of 18 lessons". */
				sprintf( __( 'Your progress: %s', 'rooster-lms' ), $count )
			) . '">' . esc_html( $share ) . '</progress>';
			$figures = '<b>' . esc_html( $count ) . '</b><span>' . esc_html( $share ) . '</span>';
		} else {
			$bar = '<progress class="rooster-lms-continue-learning__bar" value="' . esc_attr( (string) $percent ) . '" max="100" aria-label="' . esc_attr(
				/* translators: %s: a percentage ("44%"). */
				sprintf( __( 'Your progress: %s', 'rooster-lms' ), $share )
			) . '">' . esc_html( $share ) . '</progress>';
			$figures = '<span>' . esc_html( $share ) . '</span>';
		}
		return '<div class="rooster-lms-continue-learning__progress">' . $bar . '<p class="rooster-lms-continue-learning__figures">' . $figures . '</p></div>';
	}
}
