<?php

namespace RoosterLMS\Account;

use RoosterLMS\Core\Clock;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Jobs\CallbackHandler;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Notify\NotificationKey;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class AnnouncementService {

	public const RUN_KIND = 'announce';

	public const BATCH = 500;

	public const TITLE_MAX = 190;

	public const BODY_MAX = 20000;

	public static function may_announce( int $user_id, int $scope_type, int $scope_id, int $course_id = 0 ): bool {
		if ( $user_id <= 0 || $scope_id <= 0 ) {
			return false;
		}
		$scope = OrgScope::for_user( $user_id );
		if ( Announcement::SCOPE_COURSE === $scope_type ) {
			if ( null === Services::course_repo()->get( $scope_id ) ) {
				return false;
			}
			return $scope->is_site_wide() || in_array( $scope_id, Services::course_staff()->course_ids_of( $user_id ), true );
		}
		if ( Announcement::SCOPE_ORG !== $scope_type || null === Services::org_repo()->get( $scope_id ) || ! $scope->can_manage( $scope_id ) ) {
			return false;
		}
		return $course_id <= 0 || ! empty( Services::catalogue_repo()->contains( $scope_id, array( $course_id ) )[ $course_id ] );
	}

	public static function may_edit( int $user_id, Announcement $a ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( OrgScope::for_user( $user_id )->is_site_wide() ) {
			return true;
		}
		if ( Announcement::SCOPE_ORG === $a->scope_type && OrgScope::for_user( $user_id )->can_manage( $a->scope_id ) ) {
			return true;
		}
		return $a->author_id === $user_id && self::may_announce( $user_id, $a->scope_type, $a->scope_id, $a->course_id );
	}

	public static function publish( int $user_id, int $scope_type, int $scope_id, int $course_id, string $title, string $body, bool $notify ): Announcement {
		if ( Announcement::SCOPE_COURSE === $scope_type ) {
			$course_id = 0;
		}
		if ( ! self::may_announce( $user_id, $scope_type, $scope_id, $course_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		list( $title, $body ) = self::clean( $title, $body );
		$notify               = $notify && true === Settings::get( 'notify_announcements' );
		$now = Clock::now();
		Db::query(

				'INSERT INTO %i (scope_type, scope_id, course_id, author_id, title, body, lang, status, notify, published_at, updated_at) VALUES (%d, %d, %d, %d, %s, %s, %s, %d, %d, %s, %s)',
				Db::table( 'announcements' ),
				$scope_type,
				$scope_id,
				max( 0, $course_id ),
				$user_id,
				$title,
				$body,
				Language::normalize( Switcher::current() ),
				Announcement::PUBLISHED,
				$notify ? 1 : 0,
				$now,
				$now

		);
		$id = Db::insert_id();
		if ( $notify ) {
			$run = Services::runs()->create( self::RUN_KIND, array( 'announcement' => $id ), Actor::staff( $user_id ) );
			Services::runs()->enqueue( $run->id );
		}
		do_action( 'rooster_lms_announcement_published', $id );
		return AnnouncementRepository::get( $id ) ?? DomainError::raise( ErrorCode::DB );
	}

	public static function update( int $user_id, int $id, string $title, string $body ): Announcement {
		$a                    = self::editable( $user_id, $id );
		list( $title, $body ) = self::clean( $title, $body );
		Db::query( 'UPDATE %i SET title = %s, body = %s, updated_at = %s WHERE id = %d', Db::table( 'announcements' ), $title, $body, Clock::now(), $a->id );
		return AnnouncementRepository::get( $a->id ) ?? DomainError::raise( ErrorCode::DB );
	}

	public static function withdraw( int $user_id, int $id ): Announcement {
		$a = self::editable( $user_id, $id );
		Db::query( 'UPDATE %i SET status = %d, updated_at = %s WHERE id = %d', Db::table( 'announcements' ), Announcement::WITHDRAWN, Clock::now(), $a->id );
		return AnnouncementRepository::get( $a->id ) ?? DomainError::raise( ErrorCode::DB );
	}

	private static function editable( int $user_id, int $id ): Announcement {
		$a = AnnouncementRepository::get( $id );
		if ( null === $a ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! self::may_edit( $user_id, $a ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		return $a;
	}

	private static function clean( string $title, string $body ): array {
		$title = trim( sanitize_text_field( $title ) );
		$title = mb_substr( $title, 0, self::TITLE_MAX );
		$body  = trim( wp_kses( mb_substr( $body, 0, self::BODY_MAX ), Announcement::allowed_html() ) );
		if ( '' === $title || '' === trim( wp_strip_all_tags( $body ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'announcement_empty' ) );
		}
		if ( ! str_contains( $body, '<p' ) && ! str_contains( $body, '<ul' ) && ! str_contains( $body, '<ol' ) ) {
			$body = wpautop( $body );
		}
		return array( $title, $body );
	}

	public static function handler(): CallbackHandler {
		return new CallbackHandler(
			self::RUN_KIND,
			static function ( Run $run, array $cursor, float $deadline ): ?array {
				unset( $deadline );
				$a = AnnouncementRepository::get( (int) ( $run->options['announcement'] ?? 0 ) );
				if ( null === $a || Announcement::PUBLISHED !== $a->status ) {
					return null;
				}
				$after = (int) ( $cursor['after'] ?? 0 );
				$users = self::recipients( $a, $after, self::BATCH );
				$org   = Announcement::SCOPE_ORG === $a->scope_type ? $a->scope_id : 0;
				foreach ( $users as $user_id ) {
					Services::notifier()->queue( NotificationKey::ANNOUNCEMENT, $user_id, $org, array( 'announcement_ids' => array( $a->id ) ), $run->actor() );
				}
				Services::runs()->add_totals( $run->id, array( 'queued' => count( $users ) ) );
				return count( $users ) < self::BATCH ? null : array( 'after' => (int) end( $users ) );
			}
		);
	}

	public static function recipients( Announcement $a, int $after, int $limit ): array {
		global $wpdb;
		if ( Announcement::SCOPE_COURSE === $a->scope_type ) {
			$sql = SqlPart::of( 'SELECT user_id FROM %i WHERE course_id = %d AND status = %d AND user_id > %d ORDER BY user_id LIMIT %d /* outside-tx */', Db::table( 'enrolments' ), $a->scope_id, EnrolmentStatus::ACTIVE->value, $after, $limit );
		} elseif ( $a->course_id > 0 ) {
			$sql = SqlPart::of( 'SELECT m.user_id FROM %i m JOIN %i g ON g.org_id = m.org_id AND g.user_id = m.user_id AND g.course_id = %d AND g.revoked_at IS NULL WHERE m.org_id = %d AND m.left_at IS NULL AND ( m.roles & %d ) <> 0 AND m.user_id > %d GROUP BY m.user_id ORDER BY m.user_id LIMIT %d /* outside-tx */', Db::table( 'org_members' ), Db::table( 'grants' ), $a->course_id, $a->scope_id, MemberRole::LEARNER->value, $after, $limit );
		} else {
			$sql = SqlPart::of( 'SELECT user_id FROM %i WHERE org_id = %d AND left_at IS NULL AND ( roles & %d ) <> 0 AND user_id > %d ORDER BY user_id LIMIT %d /* outside-tx */', Db::table( 'org_members' ), $a->scope_id, MemberRole::LEARNER->value, $after, $limit );
		}
		return array_map( 'intval', Db::col( $sql ) );
	}

	public static function forget_author( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		Db::query( 'UPDATE %i SET author_id = 0 WHERE author_id = %d', Db::table( 'announcements' ), $user_id );
	}
}
