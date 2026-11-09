<?php

namespace RoosterLMS\Content;

use RoosterLMS\Core\Clock;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Orgs\MemberRole;

defined( 'ABSPATH' ) || exit;

final class CatalogueVisibility {

	public const VISIBILITY_GROUP = 'rooster_lms_visibility';

	public const ACCESS_GROUP = 'rooster_lms_access';

	public const LISTING_TIME_BUCKET = 300;

	private array $viewers = array();

	public function viewer( int $user_id ): Viewer {
		$user_id = max( 0, $user_id );
		if ( isset( $this->viewers[ $user_id ] ) ) {
			return $this->viewers[ $user_id ];
		}
		$org_wide = (bool) Settings::get( 'org_catalogue_listing' );
		if ( 0 === $user_id || null === Users::get( $user_id ) ) {
			$this->viewers[ $user_id ] = new Viewer( 0, false, false, false, array(), (bool) Settings::get( 'private_catalogue' ), array(), $org_wide, self::listing_now() );
			return $this->viewers[ $user_id ];
		}
		$own = array();
		foreach ( array(
			PostTypes::COURSE => 'edit_rooster_courses',
			PostTypes::LESSON => 'edit_rooster_lessons',
			PostTypes::QUIZ   => 'edit_rooster_quizzes',
		) as $type => $cap ) {
			if ( Users::can( $user_id, $cap ) ) {
				$own[] = $type;
			}
		}
		$org_ids = Services::member_repo()->catalogue_org_ids( $user_id );
		$listed  = null;
		if ( 1 === count( $org_ids ) ) {
			$settings = Services::member_repo()->org_settings_seen( $org_ids[0] ) ?? Services::org_repo()->get( $org_ids[0] )?->settings;
			$override = $settings?->catalogue_listing;
			$org_wide = null === $override ? $org_wide : $override;
		} elseif ( count( $org_ids ) > 1 ) {
			$site   = $org_wide;
			$listed = array();
			foreach ( $org_ids as $id ) {
				$settings = Services::member_repo()->org_settings_seen( $id ) ?? Services::org_repo()->get( $id )?->settings;
				$override = $settings?->catalogue_listing;
				if ( null === $override ? $site : $override ) {
					$listed[] = $id;
				}
			}
			$org_wide = array() !== $listed;
		}
		$course_staff              = Users::can( $user_id, 'edit_others_rooster_courses' );
		$this->viewers[ $user_id ] = new Viewer(
			$user_id,
			$course_staff,
			Users::can( $user_id, 'edit_others_rooster_lessons' ),
			Users::can( $user_id, 'edit_others_rooster_quizzes' ),
			$own,
			false,
			$org_ids,
			$org_wide,
			self::listing_now(),
			! $course_staff && array() === $own && (bool) Settings::get( 'learner_own_courses' ) && ! self::leads_an_org( $user_id ),
			$listed
		);
		return $this->viewers[ $user_id ];
	}

	private static function leads_an_org( int $user_id ): bool {
		foreach ( Services::member_repo()->current_for_users( array( $user_id ) )[ $user_id ] ?? array() as $membership ) {
			if ( $membership->has( MemberRole::MANAGER ) || $membership->has( MemberRole::INSTRUCTOR ) ) {
				return true;
			}
		}
		return false;
	}

	public static function listing_now(): string {
		$time = Clock::timestamp();
		return gmdate( 'Y-m-d H:i:s', $time - ( $time % self::LISTING_TIME_BUCKET ) );
	}

	public function course_sql( Viewer $viewer, string $alias, bool $opened ): SqlPart {
		global $wpdb;
		$a = SqlPart::of( '%i', $alias );
		if ( $viewer->is_guest() ) {
			if ( $opened ) {
				return SqlPart::of( '%i.visibility IN ( %d, %d )', $alias, CourseVisibility::PUBLIC->value, CourseVisibility::LINK_ONLY->value );
			}
			return $viewer->guest_hidden ? SqlPart::of( '1 = 0' ) : SqlPart::of( '%i.visibility = %d', $alias, CourseVisibility::PUBLIC->value );
		}
		$parts = array();
		if ( $opened ) {
			$parts[] = SqlPart::of( '%i.visibility IN ( %d, %d )', $alias, CourseVisibility::PUBLIC->value, CourseVisibility::LINK_ONLY->value );
		} elseif ( ! $viewer->own_only ) {
			$parts[] = SqlPart::of( '%i.visibility = %d', $alias, CourseVisibility::PUBLIC->value );
		}
		$parts[] = $this->enrolled_sql( $viewer, $a );
		if ( ( $opened || $viewer->org_wide ) && array() !== $viewer->org_ids ) {
			$parts[] = $this->catalogue_sql( $viewer, $a, ! $opened );
		}
		return SqlPart::of( '( ' )->add( SqlPart::join( ' OR ', $parts ) )->add( ' )' );
	}

	public function extra_listed_sql( Viewer $viewer, string $alias ): SqlPart {
		if ( $viewer->is_guest() ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		$a     = SqlPart::of( '%i', $alias );
		$parts = array( $this->enrolled_sql( $viewer, $a ) );
		if ( $viewer->org_wide && array() !== $viewer->org_ids ) {
			$parts[] = $this->catalogue_sql( $viewer, $a, true );
		}
		return SqlPart::of( '( ' )->add( SqlPart::join( ' OR ', $parts ) )->add( ' )' );
	}

	public function enrolled_sql( Viewer $viewer, SqlPart $quoted_alias ): SqlPart {
		global $wpdb;
		return $quoted_alias->add( SqlPart::of(
			'.id IN ( SELECT rle.course_id FROM %i rle WHERE rle.user_id = %d AND rle.status = %d AND ( rle.access_until IS NULL OR rle.access_until > %s ) )',
			Db::table( 'enrolments' ),
			$viewer->user_id,
			EnrolmentStatus::ACTIVE->value,
			$viewer->now
		) );
	}

	public function posts_where( Viewer $viewer, string $posts, bool $singular ): SqlPart {
		global $wpdb;
		$p     = SqlPart::of( '%i', $posts );
		$parts = array();
		if ( ! $viewer->course_staff ) {
			$own = in_array( PostTypes::COURSE, $viewer->own_types, true ) ? SqlPart::of( ' OR ' )->add( $p )->add( SqlPart::of( '.post_author = %d', $viewer->user_id ) ) : SqlPart::of( '' );
			if ( $viewer->guest_hidden && ! $singular ) {
				$parts[] = SqlPart::of( '( ' )->add( $p )->add( SqlPart::of( '.post_type <> %s', PostTypes::COURSE ) )->add( $own )->add( ' )' );
			} elseif ( $singular && ! $viewer->is_guest() ) {
				$parts[] = SqlPart::of( '( ' )->add( $p )->add( SqlPart::of( '.post_type <> %s', PostTypes::COURSE ) )->add( $own )->add( SqlPart::of( ' OR EXISTS ( SELECT 1 FROM %i rlop JOIN %i rlc ON rlc.id = rlop.object_id WHERE rlop.post_id = ', Db::table( 'object_posts' ), Db::table( 'courses' ) ) )->add( $p )->add( SqlPart::of( '.ID AND rlop.object_type = %d AND ( ( rlc.state = %d AND ', ObjectType::COURSE->value, ObjectState::ACTIVE->value ) )->add( $this->course_sql( $viewer, 'rlc', $singular ) )->add( SqlPart::of( ' ) OR ( rlc.state = %d AND rlc.id IN ( SELECT rlea.course_id FROM %i rlea WHERE rlea.user_id = %d ) ) ) ) )', ObjectState::ARCHIVED->value, Db::table( 'enrolments' ), $viewer->user_id ) );
			} else {
				$parts[] = SqlPart::of( '( ' )->add( $p )->add( SqlPart::of( '.post_type <> %s', PostTypes::COURSE ) )->add( $own )->add( SqlPart::of( ' OR EXISTS ( SELECT 1 FROM %i rlop JOIN %i rlc ON rlc.id = rlop.object_id AND rlc.state = %d WHERE rlop.post_id = ', Db::table( 'object_posts' ), Db::table( 'courses' ), ObjectState::ACTIVE->value ) )->add( $p )->add( SqlPart::of( '.ID AND rlop.object_type = %d AND ', ObjectType::COURSE->value ) )->add( $this->course_sql( $viewer, 'rlc', $singular ) )->add( ' ) )' );
			}
		}
		if ( ! $singular ) {
			$restricted = array();
			if ( ! $viewer->lesson_staff ) {
				$restricted[] = PostTypes::LESSON;
			}
			if ( ! $viewer->quiz_staff ) {
				$restricted[] = PostTypes::QUIZ;
			}
			if ( array() !== $restricted ) {
				$in    = SqlPart::of( implode( ', ', array_fill( 0, count( $restricted ), '%s' ) ), $restricted );
				$mine  = array_values( array_intersect( $restricted, $viewer->own_types ) );
				$own   = array() === $mine ? SqlPart::of( '' ) : SqlPart::of( ' OR ( ' )->add( $p )->add( SqlPart::of( '.post_author = %d AND ', $viewer->user_id ) )->add( $p )->add( '.post_type IN ( ' )->add( SqlPart::of( implode( ', ', array_fill( 0, count( $mine ), '%s' ) ), $mine ) )->add( ' ) )' );
				$guard = SqlPart::of( '( ' )->add( $p )->add( '.post_type NOT IN ( ' )->add( $in )->add( ' )' )->add( $own );
				if ( ! $viewer->guest_hidden ) {
					$guard = $guard->add( SqlPart::of(
						' OR EXISTS ( SELECT 1 FROM %i rlop2 JOIN %i rli ON rli.unit_id = rlop2.object_id AND rli.state = 1 JOIN %i rlc2 ON rlc2.id = rli.course_id AND rlc2.state = %d WHERE rlop2.post_id = ',
						Db::table( 'object_posts' ),
						Db::table( 'items' ),
						Db::table( 'courses' ),
						ObjectState::ACTIVE->value
					)->add( $p )->add( SqlPart::of( '.ID AND rlop2.object_type = %d AND ', ObjectType::UNIT->value ) )->add( $this->course_sql( $viewer, 'rlc2', false ) )->add( ' )' ) );
				}
				$parts[] = $guard->add( ' )' );
			}
		}
		if ( array() === $parts ) {
			return SqlPart::of( '' );
		}
		return SqlPart::of( ' AND ( ' )->add( SqlPart::join( ' AND ', $parts ) )->add( ' )' )->add( SqlPart::of( ' AND %s <> \'\'', $this->generation( $viewer ) ) );
	}

	public function generation( Viewer $viewer ): string {
		if ( $viewer->course_staff && $viewer->lesson_staff && $viewer->quiz_staff ) {
			return '';
		}
		$out = 'v' . wp_cache_get_last_changed( self::VISIBILITY_GROUP );
		if ( ! $viewer->is_guest() ) {
			$out .= ':a' . wp_cache_get_last_changed( self::ACCESS_GROUP );
		}
		return $out;
	}

	public function bump( bool $members = false ): void {
		Transaction::after_commit(
			static function () use ( $members ): void {
				wp_cache_set_last_changed( self::VISIBILITY_GROUP );
				if ( $members ) {
					wp_cache_set_last_changed( self::ACCESS_GROUP );
				}
			}
		);
	}

	public function can_open_course_post( Viewer $viewer, int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || PostTypes::COURSE !== $post->post_type ) {
			return false;
		}
		if ( $viewer->course_staff || ( ! $viewer->is_guest() && in_array( PostTypes::COURSE, $viewer->own_types, true ) && (int) $post->post_author === $viewer->user_id ) ) {
			return true;
		}
		$course_id = Services::course_repo()->id_for_post( $post_id );
		$course    = $course_id > 0 ? Services::course_repo()->get( $course_id ) : null;
		if ( null !== $course && $course->is_archived() ) {
			return ! $viewer->is_guest() && null !== ( Services::enrolment_repo()->for_user( $viewer->user_id, array( $course->id ) )[ $course->id ] ?? null );
		}
		if ( null === $course || ! $course->is_active() ) {
			return false;
		}
		if ( CourseVisibility::ORG_ONLY !== $course->visibility ) {
			return true;
		}
		return $this->enrolled( $viewer, $course->id ) || $this->in_catalogue( $viewer, $course->id );
	}

	public function can_list_course( Viewer $viewer, Course $course ): bool {
		if ( ! $course->is_active() || $viewer->guest_hidden ) {
			return false;
		}
		if ( CourseVisibility::PUBLIC === $course->visibility && ! $viewer->own_only ) {
			return true;
		}
		if ( $viewer->is_guest() ) {
			return false;
		}
		if ( $this->enrolled( $viewer, $course->id ) ) {
			return true;
		}
		return $viewer->org_wide && CourseVisibility::ORG_ONLY === $course->visibility && $this->in_catalogue( $viewer, $course->id, true );
	}

	public function forget( int $user_id = 0 ): void {
		if ( $user_id <= 0 ) {
			$this->viewers = array();
			return;
		}
		unset( $this->viewers[ $user_id ] );
	}

	private function catalogue_sql( Viewer $viewer, SqlPart $quoted_alias, bool $listing = false ): SqlPart {
		global $wpdb;
		$ids = $listing ? $viewer->listed_org_ids() : $viewer->org_ids;
		if ( array() === $ids ) {
			return SqlPart::of( '1 = 0' );
		}
		return SqlPart::of( '( ' )->add( $quoted_alias )->add( SqlPart::of( '.visibility = %d AND ', CourseVisibility::ORG_ONLY->value ) )->add( $quoted_alias )->add( SqlPart::of(
				'.id IN ( SELECT rloc.course_id FROM %i rloc WHERE rloc.org_id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) ) )',
				array_merge( array( Db::table( 'org_catalogue' ) ), $ids )
			) );
	}

	private function enrolled( Viewer $viewer, int $course_id ): bool {
		if ( $viewer->is_guest() ) {
			return false;
		}
		$enrolment = Services::enrolment_repo()->for_user( $viewer->user_id, array( $course_id ) )[ $course_id ] ?? null;
		return null !== $enrolment && $enrolment->is_active();
	}

	private function in_catalogue( Viewer $viewer, int $course_id, bool $listing = false ): bool {
		foreach ( ( $listing ? $viewer->listed_org_ids() : $viewer->org_ids ) as $org_id ) {
			if ( Services::catalogue_repo()->contains( $org_id, array( $course_id ) )[ $course_id ] ?? false ) {
				return true;
			}
		}
		return false;
	}
}
