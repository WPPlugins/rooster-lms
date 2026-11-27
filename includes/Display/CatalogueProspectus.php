<?php

namespace RoosterLMS\Display;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\CatalogueRow;
use RoosterLMS\Content\Delivery;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\Live\SessionState;

defined( 'ABSPATH' ) || exit;

final class CatalogueProspectus {

	public const DENSITY_ARG = 'rl_density';

	public const DENSITIES = array( 'detailed', 'compact' );

	public const GROUPS_MAX = 6;

	public const FEW_SEATS = 5;

	public static function density( string $own ): string {
		$asked = Request::key( self::DENSITY_ARG );
		return in_array( $asked, self::DENSITIES, true ) ? $asked : ( in_array( $own, self::DENSITIES, true ) ? $own : 'detailed' );
	}

	public static function facts( array $rows ): array {
		$ids = array_values( array_unique( array_map( static fn( CatalogueRow $r ): int => $r->course_id, $rows ) ) );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$now     = \RoosterLMS\Data\Transaction::now();
		$list    = SqlPart::of(
			'SELECT c.id, c.delivery, c.capacity, c.length_minutes, v.city, cs.learners,
				( SELECT CONCAT( o.starts_at, %s, o.ends_at ) FROM %i o JOIN %i ls ON ls.id = o.session_id
					WHERE ls.course_id = c.id AND ls.state = %d AND o.state = 1 AND o.starts_at >= %s ORDER BY o.starts_at LIMIT 1 ) AS next_at,
				( SELECT GROUP_CONCAT( DISTINCT lp.lang ORDER BY lp.lang SEPARATOR %s ) FROM %i lp JOIN %i lpp ON lpp.ID = lp.post_id AND lpp.post_status = %s
					WHERE lp.object_type = %d AND lp.object_id = c.id AND lp.lang <> %s ) AS langs
			FROM %i c LEFT JOIN %i v ON v.id = c.venue_id LEFT JOIN %i cs ON cs.course_id = c.id
			WHERE c.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
			array_merge(
				array( '|', Db::table( 'live_occurrences' ), Db::table( 'live_sessions' ), SessionState::ACTIVE->value, $now ),
				array( ',', Db::table( 'object_posts' ), $wpdb->posts, 'publish', ObjectType::COURSE->value, '' ),
				array( Db::table( 'courses' ), Db::table( 'venues' ), Db::table( 'course_stats' ) ),
				$ids
			)
		);
		$default = \RoosterLMS\I18n\Providers::current()->default_language();
		$out     = array();
		foreach ( Db::rows( $list ) as $row ) {
			$langs = array_values( array_filter( explode( ',', (string) ( $row['langs'] ?? '' ) ) ) );
			usort( $langs, static fn( string $a, string $b ): int => array( $a !== $default, $a ) <=> array( $b !== $default, $b ) );
			$next                    = null === ( $row['next_at'] ?? null ) ? null : explode( '|', (string) $row['next_at'], 2 );
			$out[ (int) $row['id'] ] = array(
				'delivery' => Delivery::tryFrom( (int) $row['delivery'] ) ?? Delivery::SELF_PACED,
				'city'     => (string) ( $row['city'] ?? '' ),
				'capacity' => (int) $row['capacity'],
				'learners' => (int) ( $row['learners'] ?? 0 ),
				'next'     => null === $next || 2 !== count( $next ) ? null : array( $next[0], $next[1] ),
				'langs'    => $langs,
				'minutes'  => (int) $row['length_minutes'],
			);
		}
		return $out;
	}

	public static function teachers( array $rows ): array {
		$ids   = array_map( static fn( CatalogueRow $r ): int => $r->course_id, $rows );
		$staff = array() === $ids ? array() : Services::course_staff()->instructors( $ids );
		$users = array();
		foreach ( $staff as $course_id => $list ) {
			$staff[ $course_id ] = array_slice( array_map( 'intval', (array) $list ), 0, 2 );
			$users               = array_merge( $users, $staff[ $course_id ] );
		}
		if ( array() === $users ) {
			return array();
		}
		$users = array_values( array_unique( $users ) );
		cache_users( $users );
		$profiles = \RoosterLMS\Persons\Render\StaffLine::profiles( $users );
		$out      = array();
		foreach ( $staff as $course_id => $list ) {
			$names = array();
			foreach ( $list as $user_id ) {
				$user = get_userdata( $user_id );
				if ( $user instanceof \WP_User ) {
					$names[] = \RoosterLMS\Persons\Render\StaffLine::name( $user, $profiles );
				}
			}
			if ( array() !== $names ) {
				/* translators: 1: a teacher's name, 2: another teacher's name. */
				$out[ (int) $course_id ] = 2 === count( $names ) ? sprintf( __( '%1$s and %2$s', 'rooster-lms' ), $names[0], $names[1] ) : $names[0];
			}
		}
		return $out;
	}

	public static function departments( array $rows, string $lang ): array {
		$repo = Services::category_repo();
		$tree = $repo->tree( CategoryTaxonomy::COURSE );
		$rank = array();
		foreach ( $tree as $at => $category ) {
			$rank[ $category->id ] = $at;
		}
		$ids     = array_map( static fn( CatalogueRow $r ): int => $r->course_id, $rows );
		$filings = $repo->filings( ObjectType::COURSE, $ids );
		$roots   = array();
		foreach ( $filings as $course_id => $list ) {
			$best = 0;
			foreach ( (array) $list as $category_id ) {
				$root = self::root( (int) $category_id );
				if ( $root > 0 && ( 0 === $best || ( $rank[ $root ] ?? PHP_INT_MAX ) < ( $rank[ $best ] ?? PHP_INT_MAX ) ) ) {
					$best = $root;
				}
			}
			if ( $best > 0 ) {
				$roots[ (int) $course_id ] = $best;
			}
		}
		if ( array() === $roots ) {
			return array();
		}
		$nodes = Services::category_resolver()->nodes( array_values( array_unique( $roots ) ), $lang );
		$out   = array();
		foreach ( $roots as $course_id => $root ) {
			if ( isset( $nodes[ $root ] ) ) {
				$out[ $course_id ] = array(
					'id'   => $root,
					'name' => (string) $nodes[ $root ]->name,
					'lang' => (string) $nodes[ $root ]->lang,
				);
			}
		}
		return $out;
	}

	private static function root( int $category_id ): int {
		$repo = Services::category_repo();
		$seen = 0;
		while ( $category_id > 0 && $seen++ < 32 ) {
			$category = $repo->get( $category_id );
			if ( null === $category || ! $category->is_active() ) {
				return 0;
			}
			if ( $category->parent_id <= 0 ) {
				return $category->id;
			}
			$category_id = $category->parent_id;
		}
		return 0;
	}

	public static function department_row( array $department, string $code, string $lang ): string {
		$letter = 1 === preg_match( '/^([^\s\-\d]+)/u', $code, $m ) ? $m[1] : '';
		return '<li class="rooster-lms-index__dept" data-category="' . esc_attr( (string) $department['id'] ) . '">'
			. ( '' !== $letter ? '<span class="rooster-lms-index__letter" aria-hidden="true">' . esc_html( $letter ) . '</span>' : '' )
			. '<span class="rooster-lms-index__dept-name"' . Markup::lang_attr( $department['lang'], $lang ) . '>' . esc_html( $department['name'] ) . '</span></li>';
	}

	public static function columns(): string {
		$heads = array(
			__( 'Code', 'rooster-lms' ),
			__( 'Course and teacher', 'rooster-lms' ),
			__( 'Format', 'rooster-lms' ),
			__( 'Level', 'rooster-lms' ),
			_x( 'Length', 'the index column of a course’s length', 'rooster-lms' ),
			_x( 'Lang.', 'the index column of the languages a course is taught in', 'rooster-lms' ),
			__( 'Price', 'rooster-lms' ),
		);
		$html  = '';
		foreach ( $heads as $head ) {
			$html .= '<span>' . esc_html( $head ) . '</span>';
		}
		return '<div class="rooster-lms-index__cols" aria-hidden="true">' . $html . '<span></span></div>';
	}

	public static function format( Delivery $delivery, string $city ): string {
		return match ( $delivery ) {
			Delivery::ONLINE => __( 'Live online', 'rooster-lms' ),
			/* translators: %s: city. */
			Delivery::IN_PERSON => '' !== $city ? sprintf( __( 'In person, %s', 'rooster-lms' ), $city ) : __( 'In person', 'rooster-lms' ),
			/* translators: %s: city. */
			Delivery::HYBRID => '' !== $city ? sprintf( __( 'Hybrid, %s', 'rooster-lms' ), $city ) : __( 'Hybrid', 'rooster-lms' ),
			default => __( 'Self-paced', 'rooster-lms' ),
		};
	}

	public static function length( CatalogueRow $row, int $minutes ): string {
		if ( '' !== $row->duration ) {
			return $row->duration;
		}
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

	public static function when( array $facts ): array {
		$date = '';
		if ( Delivery::SELF_PACED !== $facts['delivery'] && null !== $facts['next'] ) {
			$start = strtotime( $facts['next'][0] . ' UTC' );
			$end   = strtotime( $facts['next'][1] . ' UTC' );
			if ( false !== $start ) {
				$day  = '<time datetime="' . esc_attr( gmdate( 'c', $start ) ) . '">' . esc_html( (string) wp_date( 'D j M', $start ) ) . '</time>';
				$date = Delivery::IN_PERSON === $facts['delivery'] && false !== $end && wp_date( 'Y-m-d', $start ) === wp_date( 'Y-m-d', $end )
					/* translators: 1: a day ("Sat 21 Nov"), 2: the start time, 3: the end time. */
					? sprintf( esc_html__( '%1$s, %2$s to %3$s', 'rooster-lms' ), $day, esc_html( (string) wp_date( (string) get_option( 'time_format', 'H:i' ), $start ) ), esc_html( (string) wp_date( (string) get_option( 'time_format', 'H:i' ), $end ) ) )
					/* translators: %s: a day ("Tue 24 Nov"). */
					: sprintf( esc_html__( 'Starts %s', 'rooster-lms' ), $day );
			}
		}
		$seats = '';
		if ( $facts['capacity'] > 0 ) {
			$left  = max( 0, $facts['capacity'] - $facts['learners'] );
			$seats = 0 === $left
				/* translators: 1: seats taken, 2: seats in all. */
				? '<span class="rooster-lms-card__full">' . esc_html( sprintf( __( 'Full, %1$s of %2$s seats', 'rooster-lms' ), Format::number( $facts['capacity'] ), Format::number( $facts['capacity'] ) ) ) . '</span>'
				/* translators: %s: seats left. */
				: '<span class="rooster-lms-card__seats' . ( $left <= self::FEW_SEATS ? ' is-few' : '' ) . '"' . ( $left <= self::FEW_SEATS ? ' data-status="few"' : '' ) . '>' . esc_html( sprintf( _n( '%s seat left', '%s seats left', $left, 'rooster-lms' ), Format::number( $left ) ) ) . '</span>';
		}
		return array( $date, $seats );
	}

	public static function languages( array $langs ): string {
		if ( array() === $langs ) {
			return '';
		}
		$codes = implode( ', ', array_map( static fn( string $l ): string => strtoupper( $l ), $langs ) );
		$names = implode( ', ', array_map( static fn( string $l ): string => Names::native_name( $l ), $langs ) );
		return '<span aria-hidden="true">' . esc_html( $codes ) . '</span><span class="screen-reader-text">' . esc_html( $names ) . '</span>';
	}

	public static function access( CatalogueRow $row, array $prices ): string {
		if ( isset( $prices[ $row->course_id ] ) ) {
			return '<p class="rooster-lms-access rooster-lms-access--price" data-access="price">' . wp_kses_post( $prices[ $row->course_id ] ) . '</p>';
		}
		$kind = match ( \RoosterLMS\Content\EnrolPolicy::tryFrom( $row->enrol_policy ) ) {
			\RoosterLMS\Content\EnrolPolicy::OPEN => array( 'free', __( 'Free', 'rooster-lms' ) ),
			\RoosterLMS\Content\EnrolPolicy::GRANTED => array( 'members', __( 'Members only', 'rooster-lms' ) ),
			\RoosterLMS\Content\EnrolPolicy::APPROVAL => array( 'approval', __( 'On request', 'rooster-lms' ) ),
			default => null,
		};
		if ( null === $kind ) {
			return '';
		}
		$icon = 'members' === $kind[0] ? self::icon( 'lock' ) : '';
		return '<p class="rooster-lms-access rooster-lms-access--' . esc_attr( $kind[0] ) . '" data-access="' . esc_attr( $kind[0] ) . '">' . $icon . esc_html( $kind[1] ) . '</p>';
	}

	private static function icon( string $slug ): string {
		if ( ! function_exists( 'rooster_icon' ) || ! \RoosterLMS\UI\Theme::declares( 'C11' ) ) {
			return '';
		}
		$icon = (string) rooster_icon(
			$slug,
			array(
				'width'  => 16,
				'height' => 16,
			)
		);
		return '' === $icon ? '' : '<span class="rooster-lms-access__icon" aria-hidden="true">' . $icon . '</span>';
	}

	public static function flags( CatalogueRow $row, array $labels, bool $badges ): string {
		$words = array();
		if ( $row->archived ) {
			$words[] = __( 'Archived', 'rooster-lms' );
		}
		if ( $badges && null !== $row->badge ) {
			$words[] = (string) ( $labels[ $row->badge['slug'] ] ?? $row->badge['slug'] );
		}
		$html = '';
		foreach ( $words as $word ) {
			$html .= '<b class="rooster-lms-card__flag">' . esc_html( $word ) . '</b>';
		}
		return $html;
	}

	public static function row( CatalogueRow $row, string $title, string $teacher, string $flags, array $facts, array $levels, string $access, string $bar, string $heart ): string {
		$when = array() === $facts ? array( '', '' ) : self::when( $facts );
		$when = implode( '. ', array_filter( $when ) );
		$by   = ( '' !== $teacher ? '<span class="rooster-lms-card__teacher">' . $teacher . '</span>' : '' ) . $flags . ( '' !== $when ? '<span class="rooster-lms-card__when">' . $when . '</span>' : '' );
		$cell = static fn( string $kind, string $name, string $html ): string => '' === $html
			? '<li class="rooster-lms-card__fact rooster-lms-card__fact--' . $kind . ' is-empty" data-state="empty"></li>'
			: '<li class="rooster-lms-card__fact rooster-lms-card__fact--' . $kind . '"><span class="screen-reader-text">' . esc_html( $name ) . ' </span>' . $html . '</li>';
		$list = '';
		if ( array() !== $facts ) {
			$list .= $cell( 'format', __( 'Format:', 'rooster-lms' ), esc_html( self::format( $facts['delivery'], $facts['city'] ) ) );
		}
		$list   .= $cell( 'level', __( 'Level:', 'rooster-lms' ), $row->level_id > 0 && isset( $levels[ $row->level_id ] ) ? esc_html( $levels[ $row->level_id ] ) : '' );
		$length  = self::length( $row, (int) ( $facts['minutes'] ?? 0 ) );
		$lessons = $row->lessons > 0
			/* translators: %s: number of lessons. */
			? '<small>' . esc_html( sprintf( _n( '%s lesson', '%s lessons', $row->lessons, 'rooster-lms' ), Format::number( $row->lessons ) ) ) . '</small>'
			: '';
		$list .= $cell( 'length', __( 'Length:', 'rooster-lms' ), esc_html( $length ) . $lessons );
		$list .= $cell( 'lang', __( 'Language:', 'rooster-lms' ), self::languages( (array) ( $facts['langs'] ?? array() ) ) );
		$price = '' !== $bar
			? $bar . '<a class="rooster-lms-card__continue" href="' . esc_url( $row->url ) . '">' . esc_html__( 'Continue', 'rooster-lms' ) . '<span class="screen-reader-text"> ' . esc_html( $row->title ) . '</span></a>'
			: $access;
		return '<p class="rooster-lms-card__code">' . ( '' !== $row->code ? '<span class="screen-reader-text">' . esc_html__( 'Code', 'rooster-lms' ) . ' </span>' . esc_html( $row->code ) : '' ) . '</p>'
			. '<div class="rooster-lms-card__main">' . $title . ( '' !== $by ? '<p class="rooster-lms-card__by">' . $by . '</p>' : '' ) . '</div>'
			. '<ul class="rooster-lms-card__facts">' . $list . '</ul>'
			. '<div class="rooster-lms-card__price">' . $price . '</div>'
			. ( '' !== $heart ? $heart : '<span class="rooster-lms-card__heart" aria-hidden="true"></span>' );
	}

	public static function sections( int $course_id ): array {
		$rows = Db::rows(
			'SELECT s.id, s.title, COUNT(lu.id) AS n FROM %i s
				JOIN %i li ON li.section_id = s.id AND li.course_id = s.course_id AND li.state = %d
				JOIN %i lu ON lu.id = li.unit_id AND lu.unit_type = %d AND lu.state = %d
				WHERE s.course_id = %d GROUP BY s.id, s.title, s.position ORDER BY s.position, s.id',
			Db::table( 'sections' ),
			Db::table( 'items' ),
			\RoosterLMS\Content\ItemState::ACTIVE->value,
			Db::table( 'units' ),
			\RoosterLMS\Content\UnitType::LESSON->value,
			\RoosterLMS\Content\ObjectState::ACTIVE->value,
			$course_id
		);
		if ( array() === $rows ) {
			return array();
		}
		$titles = array();
		foreach ( $rows as $row ) {
			$titles[ (int) $row['id'] ] = (string) $row['title'];
		}
		$titles = array_replace( $titles, array_filter( Services::strings()->translate_many( \RoosterLMS\I18n\TextObject::SECTION, $titles, Names::display_language() ), 'strlen' ) );
		$out    = array();
		$at     = 0;
		foreach ( $rows as $row ) {
			$n     = (int) $row['n'];
			$from  = $at + 1;
			$at   += $n;
			$out[] = array(
				1 === $n
					/* translators: %s: a lesson's number in the course. */
					? sprintf( __( 'Lesson %s', 'rooster-lms' ), Format::number( $from ) )
					/* translators: 1: the first lesson's number, 2: the last lesson's number. */
					: sprintf( __( 'Lessons %1$s to %2$s', 'rooster-lms' ), Format::number( $from ), Format::number( $at ) ),
				(string) ( $titles[ (int) $row['id'] ] ?? '' ),
			);
		}
		return array_slice( $out, 0, self::GROUPS_MAX );
	}

	public static function plate( CatalogueRow $row, string $title, string $image, string $teacher, array $facts, bool $lead, array $groups, string $access, string $bar, string $flags ): string {
		$meta = array();
		if ( '' !== $row->code ) {
			$meta[] = esc_html( $row->code );
		}
		if ( '' !== $teacher ) {
			$meta[] = $teacher;
		}
		if ( array() !== $facts ) {
			$meta[] = esc_html( self::format( $facts['delivery'], $facts['city'] ) );
		}
		if ( $lead ) {
			$length = self::length( $row, (int) ( $facts['minutes'] ?? 0 ) );
			/* translators: %s: number of lessons. */
			$lessons = $row->lessons > 0 ? sprintf( _n( '%s lesson', '%s lessons', $row->lessons, 'rooster-lms' ), Format::number( $row->lessons ) ) : '';
			$both    = implode( ', ', array_filter( array( $lessons, $length ) ) );
			if ( '' !== $both ) {
				$meta[] = esc_html( $both );
			}
		}
		$when  = array() === $facts ? array( '', '' ) : self::when( $facts );
		$when  = implode( ', ', array_filter( $when ) );
		$text  = trim( $row->excerpt );
		$para  = '' !== $text || '' !== $when ? '<p class="rooster-lms-plate__summary">' . esc_html( $text ) . ( '' !== $when ? ( '' !== $text ? ' ' : '' ) . '<span class="rooster-lms-card__when">' . $when . '.</span>' : '' ) . '</p>' : '';
		$parts = '';
		foreach ( $groups as $group ) {
			$parts .= '<li><span>' . esc_html( $group[0] ) . '</span>' . esc_html( $group[1] ) . '</li>';
		}
		$parts = '' !== $parts ? '<ul class="rooster-lms-plate__parts">' . $parts . '</ul>' : '';
		$live  = array() !== $facts && Delivery::SELF_PACED !== $facts['delivery'];
		$go    = '' !== $bar
			? '<a class="rooster-lms-plate__go" href="' . esc_url( $row->url ) . '">' . esc_html__( 'Continue', 'rooster-lms' ) . '<span class="screen-reader-text"> ' . esc_html( $row->title ) . '</span></a>'
			: '<a class="rooster-lms-plate__go" href="' . esc_url( $row->url ) . '">' . esc_html( $live ? __( 'See the dates', 'rooster-lms' ) : __( 'View the course', 'rooster-lms' ) ) . '<span class="screen-reader-text">: ' . esc_html( $row->title ) . '</span></a>';
		$foot  = '<div class="rooster-lms-plate__foot">' . ( '' !== $bar ? $bar : $access ) . $go . '</div>';
		$head  = $title . ( array() !== $meta ? '<p class="rooster-lms-plate__meta">' . implode( ' · ', $meta ) . '</p>' : '' ) . ( '' !== $flags ? '<p class="rooster-lms-plate__flags">' . $flags . '</p>' : '' ) . $para;
		$body  = $lead && '' !== $parts
			? '<div class="rooster-lms-plate__a">' . $head . '</div><div class="rooster-lms-plate__b">' . $parts . $foot . '</div>'
			: $head . $parts . $foot;
		return ( '' !== $image ? '<figure class="rooster-lms-plate__img">' . $image . '</figure>' : '' )
			. '<div class="rooster-lms-plate__txt">' . $body . '</div>';
	}

	public static function density_switch( string $density, string $own ): string {
		$id    = wp_unique_id( 'rooster-lms-density-' );
		$names = array(
			'detailed' => __( 'Detailed', 'rooster-lms' ),
			'compact'  => __( 'Compact', 'rooster-lms' ),
		);
		$html  = '';
		foreach ( $names as $value => $name ) {
			$url   = $value === $own ? Request::url( array(), array( self::DENSITY_ARG ) ) : Request::url( array( self::DENSITY_ARG => $value ) );
			$html .= '<a class="rooster-lms-density__btn" href="' . esc_url( $url ) . '" data-density="' . esc_attr( $value ) . '"' . ( $value === $density ? ' aria-current="true"' : '' ) . '>' . esc_html( $name ) . '</a>';
		}
		return '<div class="rooster-lms-view-switch rooster-lms-density" role="group" aria-labelledby="' . esc_attr( $id ) . '"><span class="rooster-lms-density__label" id="' . esc_attr( $id ) . '">' . esc_html__( 'View', 'rooster-lms' ) . '</span>' . $html . '</div>';
	}

	public static function count( int $total ): string {
		$text = 0 === $total
			? __( 'No courses', 'rooster-lms' )
			/* translators: %s: number of courses. */
			: sprintf( _n( '%s course', '%s courses', $total, 'rooster-lms' ), Format::number( $total ) );
		return '<p class="rooster-lms-catalogue-count" role="status">' . esc_html( $text ) . '</p>';
	}

	public static function empty_state( string $search, int $level ): string {
		$text = '' !== $search
			/* translators: %s: the words searched. */
			? sprintf( __( 'Nothing in the index matches "%s". Try fewer filters, or a broader word.', 'rooster-lms' ), $search )
			: __( 'Try fewer filters, or clear them.', 'rooster-lms' );
		$url = Request::url( array(), array_merge( CataloguePanel::ARGS, array( 'search', 'rl_page' ) ) );
		return '<div class="rooster-lms-index__empty">'
			. '<h' . $level . ' class="rooster-lms-index__empty-title">' . esc_html__( 'No course in the index matches', 'rooster-lms' ) . '</h' . $level . '>'
			. '<p>' . esc_html( $text ) . '</p>'
			. '<p class="rooster-lms-index__empty-acts rooster-lms-catalogue-reset"><a class="rooster-lms-button rooster-lms-button--outline" href="' . esc_url( $url ) . '">' . esc_html__( 'Clear the search and filters', 'rooster-lms' ) . '</a></p>'
			. '</div>';
	}

	public static function more( int $shown, int $total, int $page, int $pages ): string {
		if ( $pages <= 1 ) {
			return '';
		}
		/* translators: 1: courses shown, 2: courses found. */
		$text = sprintf( __( '%1$s of %2$s courses shown', 'rooster-lms' ), Format::number( $shown ), Format::number( $total ) );
		return '<div class="rooster-lms-index__more"><p>' . esc_html( $text ) . '</p>' . Markup::pager( $page, $pages ) . '</div>';
	}
}
