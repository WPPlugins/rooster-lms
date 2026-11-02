<?php

namespace RoosterLMS\Chat;

use RoosterLMS\Content\Delivery;
use RoosterLMS\Content\LessonKind;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\Clock;
use RoosterLMS\CourseInfo\CoursePointKind;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class LearningFacts {

	public const OUTLINE_MAX = 60;

	private const POINTS_MAX = 8;

	public static function chat_post_types( $types ): array {
		$types = array_values( array_filter( array_map( 'strval', (array) $types ), static fn( string $t ): bool => PostTypes::QUIZ !== $t ) );
		foreach ( array( PostTypes::COURSE, PostTypes::LESSON ) as $type ) {
			if ( post_type_exists( $type ) && ! in_array( $type, $types, true ) ) {
				$types[] = $type;
			}
		}
		return $types;
	}

	public static function facts( $facts, $post_ids = array() ): array {
		$facts    = is_array( $facts ) ? $facts : array();
		$post_ids = self::ids( $post_ids );
		if ( array() === $post_ids ) {
			return $facts;
		}
		try {
			foreach ( self::course_facts( $post_ids ) + self::lesson_facts( $post_ids ) as $post_id => $list ) {
				if ( array() !== $list ) {
					$facts[ $post_id ] = array_merge( (array) ( $facts[ $post_id ] ?? array() ), $list );
				}
			}
		} catch ( DomainError | DbError $e ) {
			unset( $e );
		}
		return $facts;
	}

	public static function outline( $outline, $post_ids = array() ): array {
		$outline  = is_array( $outline ) ? $outline : array();
		$post_ids = self::ids( $post_ids );
		if ( array() === $post_ids ) {
			return $outline;
		}
		try {
			$courses = Services::course_repo()->ids_for_posts( $post_ids );
			foreach ( $courses as $post_id => $course_id ) {
				$lines = self::outline_lines( $course_id, Services::posts()->language_of( $post_id ) );
				if ( array() !== $lines ) {
					$outline[ $post_id ] = $lines;
				}
			}
		} catch ( DomainError | DbError $e ) {
			unset( $e );
		}
		return $outline;
	}

	public static function course_of( $map, $post_ids = array() ): array {
		$map      = is_array( $map ) ? $map : array();
		$post_ids = self::ids( $post_ids );
		if ( array() === $post_ids ) {
			return $map;
		}
		try {
			$units      = Services::unit_repo()->ids_for_posts( $post_ids );
			$placements = Services::curriculum_repo()->placements_for_units( array_values( $units ) );
			$by_lang    = array();
			foreach ( $units as $post_id => $unit_id ) {
				$items = $placements[ $unit_id ] ?? array();
				if ( array() === $items ) {
					continue;
				}
				$lang                         = Services::posts()->language_of( $post_id );
				$by_lang[ $lang ][ $post_id ] = $items[0]->course_id;
			}
			foreach ( $by_lang as $lang => $pairs ) {
				$posts = Services::posts()->for_objects( ObjectType::COURSE, array_values( $pairs ), (string) $lang );
				foreach ( $pairs as $post_id => $course_id ) {
					if ( ( $posts[ $course_id ] ?? 0 ) > 0 ) {
						$map[ $post_id ] = (int) $posts[ $course_id ];
					}
				}
			}
		} catch ( DomainError | DbError $e ) {
			unset( $e );
		}
		return $map;
	}

	public static function outline_lines( int $course_id, string $lang ): array {
		$outline = Services::curriculum_repo()->outline( $course_id );
		if ( array() === $outline->items ) {
			return array();
		}
		$unit_ids = array_map( static fn( $item ): int => $item->unit_id, $outline->items );
		$posts    = Services::posts()->for_objects( ObjectType::UNIT, $unit_ids, $lang );
		$units    = Services::unit_repo()->get_many( $unit_ids );
		$sections = array();
		foreach ( $outline->sections as $section ) {
			$sections[ $section->id ] = $section->title;
		}
		if ( array() !== $sections ) {
			$sections = Services::strings()->translate_many( TextObject::SECTION, $sections, $lang );
		}
		$lines = array();
		foreach ( $outline->items as $item ) {
			$post_id = (int) ( $posts[ $item->unit_id ] ?? 0 );
			$title   = $post_id > 0 ? Services::posts()->title( $post_id ) : '';
			if ( '' === trim( $title ) ) {
				continue;
			}
			$unit = $units[ $item->unit_id ] ?? null;
			$type = null === $unit ? UnitType::LESSON : $unit->type;
			if ( UnitType::QUIZ === $type ) {
				/* translators: %s: quiz title. */
				$title = sprintf( __( 'Quiz: %s', 'rooster-lms' ), $title );
			} elseif ( UnitType::LIVE === $type ) {
				/* translators: %s: live lesson title. */
				$title = sprintf( __( 'Live session: %s', 'rooster-lms' ), $title );
			} elseif ( UnitType::ASSIGNMENT === $type ) {
				/* translators: %s: assignment title. */
				$title = sprintf( __( 'Assignment: %s', 'rooster-lms' ), $title );
			}
			$section = null === $item->section_id ? '' : trim( (string) ( $sections[ $item->section_id ] ?? '' ) );
			$lines[] = '' !== $section ? $section . ': ' . $title : $title;
			if ( count( $lines ) >= self::OUTLINE_MAX ) {
				break;
			}
		}
		return $lines;
	}

	private static function course_facts( array $post_ids ): array {
		$map = Services::course_repo()->ids_for_posts( $post_ids );
		if ( array() === $map ) {
			return array();
		}
		$courses     = Services::course_repo()->get_many( array_values( $map ) );
		$instructors = Services::course_staff()->instructors( array_keys( $courses ) );
		$details     = Services::course_details();
		$out         = array();
		foreach ( $map as $post_id => $course_id ) {
			$course = $courses[ $course_id ] ?? null;
			if ( null === $course ) {
				continue;
			}
			$lang  = Services::posts()->language_of( $post_id );
			$facts = array();
			if ( $course->level_id > 0 ) {
				$level = Services::course_levels()->get( $course->level_id );
				if ( null !== $level ) {
					$facts[ __( 'Level', 'rooster-lms' ) ] = Services::course_levels()->label( $level, $lang );
				}
			}
			$labels = array();
			foreach ( array( 'duration_label', 'video_duration_label' ) as $key ) {
				if ( '' !== $course->$key ) {
					$labels[ $key ] = $course->$key;
				}
			}
			if ( array() !== $labels ) {
				$labels = Services::strings()->translate_fields( TextObject::COURSE, $course_id, $labels, $lang );
			}
			if ( '' !== ( $labels['duration_label'] ?? '' ) ) {
				$facts[ __( 'Duration', 'rooster-lms' ) ] = $labels['duration_label'];
			}
			if ( '' !== ( $labels['video_duration_label'] ?? '' ) ) {
				$facts[ __( 'Video', 'rooster-lms' ) ] = $labels['video_duration_label'];
			}
			$facts[ __( 'Format', 'rooster-lms' ) ] = self::delivery_label( $course->delivery );
			$language                               = self::language_name( $lang );
			if ( '' !== $language ) {
				$facts[ __( 'Language', 'rooster-lms' ) ] = $language;
			}
			$points = $details->points_in( $course_id, $lang );
			$kinds  = array(
				CoursePointKind::LEARN->slug()       => __( 'What you will learn', 'rooster-lms' ),
				CoursePointKind::REQUIREMENT->slug() => __( 'Prerequisites', 'rooster-lms' ),
				CoursePointKind::AUDIENCE->slug()    => __( 'Who it is for', 'rooster-lms' ),
				CoursePointKind::INCLUDES->slug()    => __( 'Includes', 'rooster-lms' ),
			);
			foreach ( $kinds as $slug => $label ) {
				$list = array_values( array_filter( array_map( static fn( $t ): string => trim( wp_strip_all_tags( (string) $t ) ), (array) ( $points[ $slug ] ?? array() ) ), 'strlen' ) );
				if ( array() !== $list ) {
					$facts[ $label ] = implode( '; ', array_slice( $list, 0, self::POINTS_MAX ) );
				}
			}
			$names = array();
			foreach ( array_slice( (array) ( $instructors[ $course_id ] ?? array() ), 0, 5 ) as $user_id ) {
				$user = get_userdata( (int) $user_id );
				if ( $user instanceof \WP_User && '' !== trim( $user->display_name ) ) {
					$names[] = trim( $user->display_name );
				}
			}
			if ( array() !== $names ) {
				$facts[ _n( 'Instructor', 'Instructors', count( $names ), 'rooster-lms' ) ] = implode( ', ', $names );
			}
			if ( null !== $course->certificate_tpl_id ) {
				$facts[ __( 'Certificate', 'rooster-lms' ) ] = __( 'A certificate on completion', 'rooster-lms' );
			}
			if ( $course->is_coming_soon( Clock::now() ) && null !== $course->available_from ) {
				$facts[ __( 'Opens', 'rooster-lms' ) ] = \RoosterLMS\I18n\Format::date( $course->available_from );
			}
			$out[ $post_id ] = $facts;
		}
		return $out;
	}

	private static function lesson_facts( array $post_ids ): array {
		$map = Services::unit_repo()->ids_for_posts( $post_ids );
		if ( array() === $map ) {
			return array();
		}
		$units = Services::unit_repo()->lesson_fields( array_values( $map ) );
		$out   = array();
		foreach ( $map as $post_id => $unit_id ) {
			$unit = $units[ $unit_id ] ?? null;
			if ( null === $unit ) {
				continue;
			}
			$facts = array();
			$kind  = self::unit_kind_label( $unit->type, $unit->lesson_kind );
			if ( '' !== $kind ) {
				$facts[ __( 'Format', 'rooster-lms' ) ] = $kind;
			}
			if ( '' !== $unit->duration_label ) {
				$facts[ __( 'Duration', 'rooster-lms' ) ] = $unit->duration_label;
			} elseif ( null !== $unit->duration_sec && $unit->duration_sec > 0 ) {
				$facts[ __( 'Duration', 'rooster-lms' ) ] = self::duration( $unit->duration_sec );
			}
			$out[ $post_id ] = $facts;
		}
		return $out;
	}

	public static function delivery_label( Delivery $delivery ): string {
		return match ( $delivery ) {
			Delivery::SELF_PACED => __( 'Self-paced', 'rooster-lms' ),
			Delivery::ONLINE     => __( 'Live online', 'rooster-lms' ),
			Delivery::IN_PERSON  => __( 'In person', 'rooster-lms' ),
			Delivery::HYBRID     => __( 'Hybrid (online and in person)', 'rooster-lms' ),
		};
	}

	public static function unit_kind_label( UnitType $type, ?LessonKind $kind ): string {
		return match ( $type ) {
			UnitType::LESSON     => match ( $kind ) {
				LessonKind::VIDEO => __( 'Video lesson', 'rooster-lms' ),
				LessonKind::AUDIO => __( 'Audio lesson', 'rooster-lms' ),
				LessonKind::PDF   => __( 'PDF lesson', 'rooster-lms' ),
				default           => '',
			},
			UnitType::QUIZ       => __( 'Quiz', 'rooster-lms' ),
			UnitType::PACKAGE    => __( 'Interactive package (SCORM or cmi5)', 'rooster-lms' ),
			UnitType::ASSIGNMENT => __( 'Assignment', 'rooster-lms' ),
			UnitType::LIVE       => __( 'Live session', 'rooster-lms' ),
			UnitType::EXTERNAL   => __( 'External tool', 'rooster-lms' ),
			UnitType::H5P        => __( 'Interactive content', 'rooster-lms' ),
		};
	}

	public static function duration( int $seconds ): string {
		$minutes = (int) round( $seconds / 60 );
		if ( $minutes < 60 ) {
			/* translators: %d: minutes. */
			return sprintf( __( '%d min', 'rooster-lms' ), max( 1, $minutes ) );
		}
		$hours = intdiv( $minutes, 60 );
		$rest  = $minutes % 60;
		/* translators: 1: hours, 2: minutes. */
		return 0 === $rest ? sprintf( __( '%d h', 'rooster-lms' ), $hours ) : sprintf( __( '%1$d h %2$d min', 'rooster-lms' ), $hours, $rest );
	}

	private static function language_name( string $lang ): string {
		if ( '' === $lang || count( \RoosterLMS\I18n\Names::languages() ) < 2 ) {
			return '';
		}
		return \RoosterLMS\I18n\Names::native_name( $lang );
	}

	public static function ids( $ids ): array {
		$out = array();
		foreach ( (array) $ids as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$out[ (int) $id ] = true;
			}
		}
		return array_keys( $out );
	}
}
