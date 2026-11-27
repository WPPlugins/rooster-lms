<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Learner;
use RoosterLMS\Blocks\LiveData;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Blocks\Locks;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\PathMarkup;
use RoosterLMS\Content\CatalogueQuery;
use RoosterLMS\Content\CatalogueRow;
use RoosterLMS\Content\Item;
use RoosterLMS\Content\LessonKind;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Unit;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Content\UnlockCondition;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\AccessDecision;
use RoosterLMS\Enrolment\AccessReason;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Feedback\FeedbackRepository;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Schedule;
use RoosterLMS\Live\Session;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Progress\ProgressRepository;
use RoosterLMS\Progress\ProgressSnapshot;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\Routing\RouteContext;
use RoosterLMS\Routing\Urls;

defined( 'ABSPATH' ) || exit;

final class CourseOutline {

	public static function attributes( array $attributes ): array {
		return array(
			'coursePost'        => isset( $attributes['coursePost'] ) ? max( 0, (int) $attributes['coursePost'] ) : 0,
			'showProgress'      => ! isset( $attributes['showProgress'] ) || (bool) $attributes['showProgress'],
			'showInstructors'   => ! empty( $attributes['showInstructors'] ),
			'showMoreCourses'   => ! isset( $attributes['showMoreCourses'] ) || (bool) $attributes['showMoreCourses'],
			'moreCoursesCount'  => max( 1, min( 12, isset( $attributes['moreCoursesCount'] ) ? (int) $attributes['moreCoursesCount'] : 5 ) ),
			'numbered'          => ! empty( $attributes['numbered'] ),
			'showDurations'     => ! empty( $attributes['showDurations'] ),
			'showIcons'         => ! empty( $attributes['showIcons'] ),
			'showSectionCounts' => ! empty( $attributes['showSectionCounts'] ),
			'openFirst'         => isset( $attributes['openFirst'] ) && is_numeric( $attributes['openFirst'] ) ? max( -1, min( 99, (int) $attributes['openFirst'] ) ) : -1,
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$attributes = self::attributes( $attributes );
		$user_id    = get_current_user_id();
		$course_id  = Context::course_id( $attributes, $block );
		if ( $course_id <= 0 || ! Services::gate()->can_view_course( $user_id, $course_id )->allowed ) {
			return '';
		}
		if ( $user_id > 0 ) {
			Interactivity::no_page_cache();
		}
		$lang      = Switcher::current();
		$outline   = Learner::outline( $course_id );
		$unit_ids  = array_values( array_unique( array_map( static fn( Item $item ): int => $item->unit_id, $outline->items ) ) );
		$decisions = Services::gate()->open_items( $user_id, $outline );
		$statuses  = Learner::item_statuses( $user_id, $course_id );
		$posts     = array() === $unit_ids ? array() : Services::posts()->for_objects( ObjectType::UNIT, $unit_ids, $lang );
		$current   = RouteContext::course_id() === $course_id ? RouteContext::item_id() : 0;
		$lesson = is_singular( array( PostTypes::LESSON, PostTypes::QUIZ ) );
		$why    = self::prerequisite_head( $user_id, $course_id, $lang, $decisions, $lesson );
		$href = PathMarkup::rendered( $course_id ) ? '#rooster-lms-path-' . $course_id : ( '' !== $why ? '#rooster-lms-why-' . $course_id : '' );

		$releases = self::releases( $user_id, $course_id );
		$rate = self::rate_links( $user_id, $course_id, $lang );
		$live = self::live_flags( $user_id, $outline->items, $decisions );

		$rows   = self::row_facts( $attributes, $unit_ids );
		$number = 0;
		$lists  = '';
		$loose  = self::items( $user_id, $outline->items_in( null ), $course_id, $lang, $decisions, $statuses, $posts, $current, $href, $releases, $live, $rows, $number );
		if ( '' !== $loose ) {
			$lists .= '<ol class="rooster-lms-outline__items">' . $loose . '</ol>';
		}
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::UI_ACCORDION );
		$index = 0;
		foreach ( $outline->sections as $section ) {
			$in    = $outline->items_in( $section->id );
			$items = self::items( $user_id, $in, $course_id, $lang, $decisions, $statuses, $posts, $current, $href, $releases, $live, $rows, $number );
			$open   = -1 === $attributes['openFirst'] || $index < $attributes['openFirst'] || ( $current > 0 && in_array( $current, array_map( static fn( Item $item ): int => $item->id, $in ), true ) );
			$count  = $attributes['showSectionCounts'] ? self::section_count( $in, $posts, $rows ) : '';
			$lists .= '<details class="rooster-lms-outline__section rooster-lms-acc"' . ( $open ? ' open' : '' ) . '><summary class="rooster-lms-outline__toggle">' . esc_html( $section->title ) . $count . '</summary>'
				. ( '' !== $items ? '<ol class="rooster-lms-outline__items">' . $items . '</ol>' : '' )
				. ( $rate[ $section->id ] ?? '' )
				. '</details>';
			++$index;
		}
		if ( '' === $lists ) {
			$lists = Markup::notice( __( 'This course has no lessons yet.', 'rooster-lms' ) );
		}
		$head = '';
		if ( $attributes['showProgress'] && Learner::is_enrolled( $user_id, $course_id ) ) {
			$snapshot = Learner::snapshot( $user_id, $course_id );
			if ( null !== $snapshot ) {
				$scope = Services::progress_repo()->scoped()->one( $user_id, $course_id );
				$done  = null === $scope ? (int) $snapshot->items_done : $scope->items_done;
				$total = null === $scope ? (int) $snapshot->items_total : $scope->items_total;
				$key  = Interactivity::progress_state( $snapshot );
				$bind = 'state.progress.' . $key . ( null === $scope ? '' : '.scope' ) . '.items_label';
				if ( null !== $scope ) {
					wp_interactivity_state( Interactivity::STORE, array( 'progress' => array( $key => array( 'scope' => $scope->to_array() ) ) ) );
				}
				$head = null !== $scope && ! $scope->counts() ? '' : '<p class="rooster-lms-outline__summary"><span data-wp-interactive="' . esc_attr( Interactivity::STORE ) . '" data-wp-text="' . esc_attr( $bind ) . '">'
					. esc_html( ProgressSnapshot::items_label( $done, $total ) ) . '</span>' . ( null === $scope ? '' : ' <span class="rooster-lms-outline__scope">' . esc_html( \RoosterLMS\Progress\ScopedView::note() ) . '</span>' ) . '</p>';
			}
		}
		$head .= Locks::launch_notice( $user_id, $course_id, 'rooster-lms-outline__opens' ) . $why;
		if ( $current > 0 ) {
			$head = \RoosterLMS\Blocks\CourseLink::markup( 'rooster-lms-outline__course', $course_id ) . $head;
		}
		if ( 0 === $current && $attributes['showInstructors'] ) {
			$head = self::instructors( $course_id ) . $head;
		}
		$more  = $attributes['showMoreCourses'] && $lesson ? self::more_courses( $user_id, $course_id, $lang, $attributes['moreCoursesCount'] ) : '';
		$class = $attributes['showProgress'] ? 'has-progress' : '';
		return '<nav ' . Markup::wrapper(
			'course-outline',
			$block,
			array(
				'class'       => $class,
				'data-course' => $course_id,
				'aria-label'  => __( 'Course outline', 'rooster-lms' ),
			)
		) . '>' . $head . $lists . $more . '</nav>';
	}

	private static function more_courses( int $user_id, int $course_id, string $lang, int $count ): string {
		$trail = Services::category_resolver()->trail_for_object( ObjectType::COURSE, $course_id, $lang );
		$node  = array() === $trail ? null : $trail[ count( $trail ) - 1 ];
		if ( null === $node ) {
			return '';
		}
		$page = Services::course_catalogue()->page( $user_id, new CatalogueQuery( 1, $count + 1, 'category', false, $lang, $node->category->id, true, false ) );
		$rows = array_slice( array_values( array_filter( $page->rows, static fn( CatalogueRow $row ): bool => $row->course_id !== $course_id ) ), 0, $count );
		if ( array() === $rows ) {
			return '';
		}
		$locked = array();
		if ( $user_id > 0 ) {
			$with = array();
			foreach ( $rows as $row ) {
				if ( $row->prereq_count > 0 ) {
					$with[] = $row->course_id;
				}
			}
			foreach ( array() === $with ? array() : Services::prerequisite_paths()->for_courses( $user_id, $with, $lang ) as $id => $path ) {
				if ( $path->locked ) {
					$locked[ (int) $id ] = true;
				}
			}
		}
		$id    = 'rooster-lms-more-' . $course_id;
		$items = '';
		foreach ( $rows as $row ) {
			$enrolled = EnrolmentStatus::ACTIVE === $row->enrolment_status;
			if ( isset( $locked[ $row->course_id ] ) ) {
				list( $status, $label, $tone ) = array( 'locked', __( 'Locked', 'rooster-lms' ), 'mono' );
			} elseif ( $enrolled && ProgressStatus::COMPLETED === $row->progress_status ) {
				list( $status, $label, $tone ) = array( 'completed', __( 'Completed', 'rooster-lms' ), 'success' );
			} elseif ( $enrolled && ProgressStatus::IN_PROGRESS === $row->progress_status ) {
				list( $status, $label, $tone ) = array( 'in_progress', __( 'In progress', 'rooster-lms' ), 'warning' );
			} else {
				list( $status, $label, $tone ) = array( 'not_started', __( 'Not started', 'rooster-lms' ), 'secondary' );
			}
			$items .= '<li class="rooster-lms-more__item" data-course="' . esc_attr( (string) $row->course_id ) . '" data-status="' . esc_attr( \RoosterLMS\UI\States::word( $status ) ) . '">'
				. '<a class="rooster-lms-more__link" href="' . esc_url( $row->url ) . '">' . esc_html( $row->title ) . '</a> '
				. '<span class="rooster-lms-badge rooster-lms-badge--' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span></li>';
		}
		/* translators: %s: course category name. */
		$title = sprintf( __( 'More courses in %s', 'rooster-lms' ), $node->name );
		/* translators: %s: course category name. */
		$all = sprintf( __( 'All courses in %s', 'rooster-lms' ), $node->name );
		return '<section class="rooster-lms-more" aria-labelledby="' . esc_attr( $id ) . '" data-category="' . esc_attr( (string) $node->category->id ) . '">'
			. '<h2 class="rooster-lms-more__title" id="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</h2>'
			. '<ul class="rooster-lms-more__list">' . $items . '</ul>'
			. ( '' !== $node->url ? '<p class="rooster-lms-more__all"><a href="' . esc_url( $node->url ) . '">' . esc_html( $all ) . '</a></p>' : '' )
			. '</section>';
	}

	private static function items( int $user_id, array $items, int $course_id, string $lang, array $decisions, array $statuses, array $posts, int $current, string $href, array $releases = array(), array $live = array(), ?array $rows = null, int &$number = 0 ): string {
		$html  = '';
		$shown = array();
		foreach ( $items as $item ) {
			$post_id = $posts[ $item->unit_id ] ?? 0;
			if ( $post_id <= 0 ) {
				continue;
			}
			$allowed = isset( $decisions[ $item->id ] ) && $decisions[ $item->id ]->allowed;
			$done    = ProgressStatus::COMPLETED === ( $statuses[ $item->id ] ?? ProgressStatus::NOT_STARTED );
			if ( $allowed && $item->id === $current ) {
				$state = 'current';
			} elseif ( $done ) {
				$state = 'completed';
			} elseif ( $allowed ) {
				$state = 'available';
			} else {
				$state = 'locked';
			}
			$title    = esc_html( get_the_title( $post_id ) );
			$url      = $allowed ? Urls::item_url( $course_id, $item->id, $lang ) : '';
			$decision = $decisions[ $item->id ] ?? null;
			$why_id   = 'rooster-lms-why-' . $course_id . '-' . $item->id;
			$flags    = '';
			$describe = '';
			$glyph = null !== $rows && $rows['icons'] ? self::glyph( $done ? 'completed' : ( $allowed ? 'open' : 'locked' ), $rows['units'][ $item->unit_id ] ?? null ) : '';
			$free  = false;
			if ( $done ) {
				$flags .= '' !== $glyph ? '' : '<span class="rooster-lms-outline__flag is-completed" data-status="completed">' . esc_html__( 'Completed', 'rooster-lms' ) . '</span>';
			} elseif ( $allowed && ProgressStatus::IN_PROGRESS === ( $statuses[ $item->id ] ?? null ) ) {
				$flags .= '<span class="rooster-lms-outline__flag is-in-progress" data-status="in-progress">' . esc_html__( 'In progress', 'rooster-lms' ) . '</span>';
			} elseif ( ! $allowed ) {
				$reason = $decision->reason ?? null;
				if ( null !== $reason && Locks::is_lock( $reason ) ) {
					$flags   .= ( '' !== $glyph ? '' : '<span class="rooster-lms-outline__flag is-locked" data-status="locked" data-reason="' . esc_attr( $reason->value ) . '"><span class="rooster-lms-lock" aria-hidden="true"></span>' . esc_html__( 'Locked', 'rooster-lms' ) . '</span>' )
						. self::reason( $user_id, $item, $reason, $lang, $why_id, $href );
					$describe = $why_id;
				} elseif ( AccessReason::NOT_LAUNCHED === $reason ) {
					$flags .= '<span class="rooster-lms-outline__flag is-locked" data-status="locked" data-reason="' . esc_attr( $reason->value ) . '"><span class="rooster-lms-lock" aria-hidden="true"></span>' . esc_html( Locks::launch_reason( $course_id ) ) . '</span>';
				} elseif ( '' === $glyph ) {
					$flags .= '<span class="rooster-lms-outline__flag is-locked" data-status="locked">' . esc_html__( 'Locked', 'rooster-lms' ) . '</span>';
				}
				if ( AccessReason::NOT_IN_SCOPE === $reason ) {
					$flags .= self::buy_button( $course_id, $item, $user_id, $shown );
				}
			} elseif ( null !== $decision && AccessReason::PREVIEW === $decision->reason && null !== $decision->lock ) {
				$flags   .= '<span class="rooster-lms-outline__flag is-preview">' . esc_html__( 'Preview', 'rooster-lms' ) . '</span>'
					. self::reason( $user_id, $item, $decision->lock, $lang, $why_id, $href );
				$describe = $why_id;
			} elseif ( $item->is_preview && ! Learner::is_enrolled( $user_id, $course_id ) ) {
				$free   = null !== $rows && $rows['durations'];
				$flags .= $free ? '' : '<span class="rooster-lms-outline__flag is-preview">' . esc_html__( 'Preview', 'rooster-lms' ) . '</span>';
			}
			if ( isset( $releases[ $item->id ] ) ) {
				$flags .= '<span class="rooster-lms-outline__flag is-awaiting" data-status="withheld" data-release="' . esc_attr( $releases[ $item->id ] ) . '">' . esc_html(
					sprintf(
						/* translators: %s: date the quiz results are published. */
						__( 'Results on %s', 'rooster-lms' ),
						Format::date( $releases[ $item->id ] )
					)
				) . '</span>';
			}
			$flags    .= $live[ $item->id ] ?? '';
			$described = '' !== $describe ? ' aria-describedby="' . esc_attr( $describe ) . '"' : '';
			if ( '' !== $url ) {
				$label = '<a class="rooster-lms-outline__link" href="' . esc_url( $url ) . '"' . ( 'current' === $state ? ' aria-current="page"' : '' ) . $described . '>' . $title . '</a>';
			} elseif ( '' !== $described ) {
				$label = '<a class="rooster-lms-outline__title" role="link" aria-disabled="true" tabindex="0"' . $described . '>' . $title . '</a>';
			} else {
				$label = '<span class="rooster-lms-outline__title">' . $title . '</span>';
			}
			$meta = '';
			if ( null !== $rows ) {
				++$number;
				$meta = self::meta( $item, $rows, $number, $free, $glyph );
			}
			$html .= '<li class="rooster-lms-outline__item is-' . esc_attr( $state ) . ( $done ? ' is-done' : '' ) . '"'
				. ' data-item="' . esc_attr( (string) $item->id ) . '" data-state="' . esc_attr( $state ) . '"' . \RoosterLMS\UI\States::view_beside( $state ) . \RoosterLMS\UI\States::status_beside( $done ? 'completed' : $state ) . '>'
				. $label . $flags . $meta . '</li>';
		}
		return $html;
	}

	private static function row_facts( array $attributes, array $unit_ids ): ?array {
		if ( ! $attributes['numbered'] && ! $attributes['showDurations'] && ! $attributes['showIcons'] && ! $attributes['showSectionCounts'] ) {
			return null;
		}
		$lengths = $attributes['showDurations'] || $attributes['showSectionCounts'];
		$units   = array() !== $unit_ids && ( $lengths || $attributes['showIcons'] ) ? Services::unit_repo()->lesson_fields( $unit_ids ) : array();
		$seconds = array();
		if ( $lengths ) {
			$without = array();
			foreach ( $unit_ids as $unit_id ) {
				$own = isset( $units[ $unit_id ] ) ? (int) $units[ $unit_id ]->duration_sec : 0;
				if ( $own > 0 ) {
					$seconds[ $unit_id ] = $own;
				} else {
					$without[] = $unit_id;
				}
			}
			foreach ( array() === $without ? array() : Services::media_repo()->for_owners( MediaOwner::UNIT, $without, MediaRole::PRIMARY ) as $unit_id => $media ) {
				if ( (int) $media->duration_sec > 0 ) {
					$seconds[ (int) $unit_id ] = (int) $media->duration_sec;
				}
			}
		}
		return array(
			'numbered'  => $attributes['numbered'],
			'durations' => $attributes['showDurations'],
			'icons'     => $attributes['showIcons'],
			'units'     => $units,
			'seconds'   => $seconds,
		);
	}

	private static function meta( Item $item, array $rows, int $number, bool $free, string $glyph ): string {
		$parts = $rows['numbered'] ? '<span class="rooster-lms-outline__no" aria-hidden="true">' . esc_html( Format::number( $number ) ) . '</span>' : '';
		if ( $rows['durations'] ) {
			$seconds = (int) ( $rows['seconds'][ $item->unit_id ] ?? 0 );
			$length  = $seconds > 0 ? LiveMarkup::duration( max( 1, (int) round( $seconds / 60 ) ) ) : '';
			/* translators: 1: "Free" (a lesson open without the course), 2: the lesson's length, e.g. "34 min". */
			$text   = $free ? ( '' !== $length ? sprintf( __( '%1$s, %2$s', 'rooster-lms' ), __( 'Free', 'rooster-lms' ), $length ) : __( 'Free', 'rooster-lms' ) ) : $length;
			$parts .= '' !== $text ? '<span class="rooster-lms-outline__length' . ( $free ? ' is-free' : '' ) . '">' . esc_html( $text ) . '</span>' : '';
		}
		$parts .= $glyph;
		return '' === $parts ? '' : '<span class="rooster-lms-outline__meta">' . $parts . '</span>';
	}

	private static function glyph( string $state, ?Unit $unit ): string {
		if ( ! function_exists( 'rooster_icon' ) || ! \RoosterLMS\UI\Theme::declares( 'C11' ) ) {
			return '';
		}
		$label = '';
		if ( 'locked' === $state ) {
			list( $slug, $label ) = array( 'lock', __( 'Locked', 'rooster-lms' ) );
		} elseif ( 'completed' === $state ) {
			list( $slug, $label ) = array( 'circle-check', __( 'Completed', 'rooster-lms' ) );
		} else {
			$slug = match ( null === $unit ? UnitType::LESSON : $unit->type ) {
				UnitType::ASSIGNMENT => 'pen-tool',
				UnitType::QUIZ => 'list-checks',
				UnitType::H5P => 'puzzle',
				UnitType::PACKAGE => 'package',
				UnitType::LIVE => 'video',
				UnitType::EXTERNAL => 'external-link',
				default => match ( null === $unit ? null : $unit->lesson_kind ) {
					LessonKind::VIDEO => 'play',
					LessonKind::AUDIO => 'headphones',
					LessonKind::PDF => 'file-text',
					default => 'book-open',
				},
			};
		}
		$icon = (string) rooster_icon(
			$slug,
			array(
				'width'  => 20,
				'height' => 20,
			)
		);
		if ( '' === $icon ) {
			return '';
		}
		return '' !== $label
			? '<span class="rooster-lms-outline__icon is-' . esc_attr( $state ) . '"' . \RoosterLMS\UI\States::status_beside( $state ) . ' role="img" aria-label="' . esc_attr( $label ) . '">' . $icon . '</span>'
			: '<span class="rooster-lms-outline__icon" aria-hidden="true">' . $icon . '</span>';
	}

	private static function section_count( array $items, array $posts, ?array $rows ): string {
		$count   = 0;
		$seconds = 0;
		foreach ( $items as $item ) {
			if ( ( $posts[ $item->unit_id ] ?? 0 ) <= 0 ) {
				continue;
			}
			++$count;
			$seconds += (int) ( $rows['seconds'][ $item->unit_id ] ?? 0 );
		}
		if ( 0 === $count ) {
			return '';
		}
		/* translators: %s: number of lessons. */
		$text = sprintf( _n( '%s lesson', '%s lessons', $count, 'rooster-lms' ), Format::number( $count ) );
		if ( $seconds > 0 ) {
			/* translators: 1: a section's lessons, e.g. "3 lessons", 2: their length, e.g. "1 h 50 min". */
			$text = sprintf( __( '%1$s, %2$s', 'rooster-lms' ), $text, LiveMarkup::duration( max( 1, (int) round( $seconds / 60 ) ) ) );
		}
		return '<span class="rooster-lms-outline__count">' . esc_html( $text ) . '</span>';
	}

	private static function buy_button( int $course_id, Item $item, int $user_id, array &$shown ): string {
		$button = (string) apply_filters( 'rooster_lms_buy_button_html', '', $course_id, $item->unit_id, $user_id, 0, '' );
		if ( '' === trim( $button ) ) {
			return '';
		}
		$key = md5( $button );
		if ( isset( $shown[ $key ] ) ) {
			return '';
		}
		$shown[ $key ] = true;
		return '<div class="rooster-lms-outline__buy">' . wp_kses_post( $button ) . '</div>';
	}

	private static function live_flags( int $user_id, array $items, array $decisions ): array {
		$by_unit = array() === $items ? array() : LiveData::for_units( array_map( static fn( Item $item ): int => $item->unit_id, $items ) );
		if ( array() === $by_unit ) {
			return array();
		}
		$now    = LiveData::now();
		$chosen = array();
		$open   = array();
		foreach ( $by_unit as $unit_id => $sessions ) {
			$best = null;
			foreach ( $sessions as $session ) {
				$occurrence = self::computed_occurrence( $session, $now );
				$state      = LiveMarkup::state( $session, $occurrence, $now );
				$rank       = array( 'ended' === $state || LiveMarkup::CANCELLED === $state ? 1 : 0, null === $occurrence ? PHP_INT_MAX : $occurrence->start()->getTimestamp() );
				if ( null === $best || $rank < $best[2] ) {
					$best = array( $session, $occurrence, $rank, $state );
				}
			}
			$chosen[ $unit_id ] = $best;
			if ( in_array( $best[3], array( 'open', 'running' ), true ) ) {
				$open[] = $best[0];
			}
		}
		$read = array() === $open ? array() : LiveData::next_occurrences( $open );
		$out  = array();
		foreach ( $items as $item ) {
			if ( ! isset( $chosen[ $item->unit_id ] ) ) {
				continue;
			}
			list( $session, $occurrence ) = $chosen[ $item->unit_id ];
			$real                         = $read[ $session->id ] ?? null;
			$allowed                      = isset( $decisions[ $item->id ] ) && $decisions[ $item->id ]->allowed;
			$join                         = '';
			if ( null !== $real && $allowed && ( ! $session->orgs_only || LiveData::can_join( $session, $user_id ) ) ) {
				$join = LiveData::join_url( $session, $real->id );
			}
			$out[ $item->id ] = LiveMarkup::flag( $session, $real ?? $occurrence, $now, $join );
		}
		return $out;
	}

	private static function computed_occurrence( Session $session, \DateTimeImmutable $now ): ?Occurrence {
		if ( ! $session->is_scheduled() ) {
			return null;
		}
		try {
			$next = Schedule::occurrences( (string) $session->starts_local, $session->timezone, $session->duration_min, $session->rrule, $now, $now->modify( '+' . Schedule::HORIZON_MONTHS . ' months' ), 1 );
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
		if ( array() === $next ) {
			return null;
		}
		return new Occurrence( 0, $session->id, $next[0]['start']->format( 'Y-m-d H:i:s' ), $next[0]['end']->format( 'Y-m-d H:i:s' ), '', Occurrence::SCHEDULED );
	}

	private static function releases( int $user_id, int $course_id ): array {
		$snapshot = $user_id > 0 ? Learner::snapshot( $user_id, $course_id ) : null;
		if ( null === $snapshot ) {
			return array();
		}
		$awaiting = false;
		foreach ( Services::progress_repo()->item_flags( $user_id, $course_id, $snapshot->cycle ) as $flags ) {
			$awaiting = $awaiting || 0 !== ( $flags & ProgressRepository::AWAITING_RESULTS );
		}
		return $awaiting ? Learner::withheld_releases( $user_id, array( $course_id ), $snapshot->cycle ) : array();
	}

	private static function rate_links( int $user_id, int $course_id, string $lang ): array {
		if ( ! Learner::may_have_feedback( $user_id, $course_id ) ) {
			return array();
		}
		$out = array();
		$url = Urls::course_url( $course_id, $lang );
		foreach ( Services::feedback()->prompts( $user_id, $course_id ) as $prompt ) {
			if ( $prompt->section_id <= 0 || null !== $prompt->response_id || isset( $out[ $prompt->section_id ] ) ) {
				continue;
			}
			$out[ $prompt->section_id ] = '<p class="rooster-lms-outline__rate"><a href="' . esc_url( $url . '#rooster-lms-feedback-' . $prompt->section_id ) . '">' . esc_html__( 'Rate this chapter', 'rooster-lms' ) . '</a></p>';
		}
		return $out;
	}

	private static function prerequisite_head( int $user_id, int $course_id, string $lang, array $decisions, bool $copy ): string {
		$locked = false;
		foreach ( $decisions as $decision ) {
			if ( AccessReason::LOCKED_PREREQUISITE === ( $decision->allowed ? $decision->lock : $decision->reason ) ) {
				$locked = true;
				break;
			}
		}
		if ( ! $locked ) {
			return '';
		}
		$path = Services::prerequisite_paths()->for_course( $user_id, $course_id, $lang );
		if ( PathMarkup::has_full( $path ) ) {
			return PathMarkup::compact( $path, $lang, 'outline', 'rooster-lms-why-' . $course_id, '', $copy );
		}
		$missing = Locks::prerequisites_html( $user_id, $course_id, $lang );
		return '' === $missing ? '' : '<p class="rooster-lms-outline__prerequisites" data-reason="locked_prerequisite" id="' . esc_attr( 'rooster-lms-why-' . $course_id ) . '"><span class="rooster-lms-lock" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Locked:', 'rooster-lms' ) . ' </span>' . $missing . '</p>';
	}

	private static function reason( int $user_id, Item $item, AccessReason $reason, string $lang, string $id, string $href ): string {
		$explanation = Services::prerequisite_paths()->for_item( $user_id, $item->id, $lang );
		$short       = PathMarkup::item_short( $explanation, $lang, $href );
		if ( '' === $short ) {
			$short = esc_html( Locks::item_reason( $reason, $item, $user_id ) );
		}
		$html     = '<span class="rooster-lms-outline__reason" id="' . esc_attr( $id ) . '">' . $short . '</span>';
		$previous = $explanation->step( UnlockCondition::PREVIOUS );
		$more     = count( $explanation->steps ) > 1 || ( null !== $previous && null !== $previous->then );
		if ( $explanation->locked && $more ) {
			$html .= PathMarkup::item_rendered( $item->id )
				? ' <a class="rooster-lms-why__link" href="#' . esc_attr( 'rooster-lms-unlock-' . $item->id ) . '">' . esc_html__( 'How to unlock this lesson', 'rooster-lms' ) . '</a>'
				: '<details class="rooster-lms-why__more"><summary class="rooster-lms-why__toggle">' . esc_html__( 'How to unlock this lesson', 'rooster-lms' ) . '</summary>'
					. PathMarkup::item_full( $explanation, $lang, 0, '-outline', $href ) . '</details>';
		}
		return $html;
	}

	private static function instructors( int $course_id ): string {
		$list = Services::course_staff()->instructors( array( $course_id ) )[ $course_id ] ?? array();
		if ( array() === $list ) {
			return '';
		}
		cache_users( $list );
		$profiles = \RoosterLMS\Persons\Render\StaffLine::profiles( $list );
		$items    = '';
		foreach ( $list as $i => $user_id ) {
			$user = get_userdata( $user_id );
			if ( ! $user instanceof \WP_User ) {
				continue;
			}
			$items .= '<li class="rooster-lms-instructors-line__item">' . \RoosterLMS\Persons\Render\StaffLine::picture( $user->ID, 32, 'rooster-lms-instructors-line__avatar', $profiles )
				. '<span class="rooster-lms-instructors-line__name">' . \RoosterLMS\Persons\Render\StaffLine::name( $user, $profiles ) . '</span>'
				. ( 0 === $i ? ' <span class="rooster-lms-badge rooster-lms-badge--primary">' . esc_html__( 'Principal instructor', 'rooster-lms' ) . '</span>' : '' ) . '</li>';
		}
		return '' === $items ? '' : '<div class="rooster-lms-instructors-line"><h3 class="rooster-lms-instructors-line__title">' . esc_html( _n( 'Instructor', 'Instructors', count( $list ), 'rooster-lms' ) ) . '</h3><ul class="rooster-lms-instructors-line__list">' . $items . '</ul></div>';
	}
}
