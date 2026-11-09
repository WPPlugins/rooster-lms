<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Account\Announcement;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Lock;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Uses;
use RoosterLMS\Enrolment\BulkEnroller;
use RoosterLMS\Enrolment\Programme;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Jobs\CallbackHandler;
use RoosterLMS\Jobs\ClaimLost;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\UnitStats;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Plans\AssignmentSource;

defined( 'ABSPATH' ) || exit;

final class OrgDeletion {

	public const RUN_KIND = 'org_delete';

	public const IN_PROGRESS = 'deletion_in_progress';

	public const MAX = 20;

	private const BATCH = 25;

	private const ROWS = 1000;

	private const STATEMENTS = 20;

	private const ACTIVE = array( RunStatus::QUEUED, RunStatus::RUNNING, RunStatus::PAUSED );

	public static $before_rows = null;

	public static function options_like( int $org_id ): string {
		return '{"org":' . max( 0, $org_id ) . ',%';
	}

	public static function in_progress( int $org_id ): bool {
		if ( $org_id <= 0 ) {
			return false;
		}
		return null !== Db::value( 'SELECT id FROM %i WHERE kind = %s AND status IN (%d, %d, %d) AND options_json LIKE %s LIMIT 1', Db::table( 'runs' ), self::RUN_KIND, RunStatus::QUEUED->value, RunStatus::RUNNING->value, RunStatus::PAUSED->value, self::options_like( $org_id ) );
	}

	public static function latest_sql(): array {
		global $wpdb;
		$runs = Db::table( 'runs' );
		return array(
			'select' => SqlPart::of( 'rl_lr.status AS rl_delete_status, CASE WHEN rl_lr.status = %d THEN rl_lr.totals_json END AS rl_delete_totals', RunStatus::FAILED->value ),
			'join'   => SqlPart::of( ' LEFT JOIN ( SELECT CAST( SUBSTRING_INDEX( options_json, %s, 1 ) AS CHAR(40) ) AS rl_key, MAX( id ) AS rl_id FROM %i WHERE kind = %s GROUP BY rl_key ) rl_ld ON rl_ld.rl_key = CONCAT( %s, o.id ) LEFT JOIN %i rl_lr ON rl_lr.id = rl_ld.rl_id', ',', $runs, self::RUN_KIND, '{"org":', $runs ),
		);
	}

	private const COUNTED = array( 'members_ended', 'accounts_deleted', 'grants_revoked', 'plans_cancelled' );

	public static function removed( ?string $totals_json ): array {
		$totals = is_string( $totals_json ) ? json_decode( $totals_json, true ) : null;
		$totals = is_array( $totals ) ? $totals : array();
		$out    = array_fill_keys( self::COUNTED, 0 ) + array( 'rows' => array() );
		foreach ( array( $totals, is_array( $totals['earlier'] ?? null ) ? $totals['earlier'] : array() ) as $part ) {
			foreach ( self::COUNTED as $key ) {
				$out[ $key ] += is_numeric( $part[ $key ] ?? null ) ? max( 0, (int) $part[ $key ] ) : 0;
			}
			foreach ( is_array( $part['rows'] ?? null ) ? $part['rows'] : array() as $table => $n ) {
				if ( is_string( $table ) && is_numeric( $n ) && (int) $n > 0 ) {
					$out['rows'][ $table ] = ( $out['rows'][ $table ] ?? 0 ) + (int) $n;
				}
			}
		}
		return $out;
	}

	private static function earlier( int $org_id ): array {
		$json    = Db::value( 'SELECT totals_json FROM %i WHERE kind = %s AND options_json LIKE %s ORDER BY id DESC LIMIT 1', Db::table( 'runs' ), self::RUN_KIND, self::options_like( $org_id ) );
		$removed = null === $json ? array() : self::removed( (string) $json );
		$removed = array_filter( $removed );
		return $removed;
	}

	public static function removed_text( array $removed ): string {
		$rows             = is_array( $removed['rows'] ?? null ) ? $removed['rows'] : array();
		$n                = static fn( string $key ): int => max( 0, (int) ( str_starts_with( $key, 'rows.' ) ? ( $rows[ substr( $key, 5 ) ] ?? 0 ) : ( $removed[ $key ] ?? 0 ) ) );
		$members_ended    = $n( 'members_ended' );
		$accounts_deleted = $n( 'accounts_deleted' );
		$grants_revoked   = $n( 'grants_revoked' );
		$plans_cancelled  = $n( 'plans_cancelled' );
		$access_templates = $n( 'rows.access_templates' );
		$cohorts          = $n( 'rows.cohorts' );
		$offerings        = $n( 'rows.offerings' );
		$org_catalogue    = $n( 'rows.org_catalogue' );
		$org_units        = $n( 'rows.org_units' );
		$parts            = array(
			/* translators: %s: number of memberships. */
			'members_ended'         => sprintf( _n( '%s membership ended', '%s memberships ended', $members_ended, 'rooster-lms' ), number_format_i18n( $members_ended ) ),
			/* translators: %s: number of accounts. */
			'accounts_deleted'      => sprintf( _n( '%s account deleted', '%s accounts deleted', $accounts_deleted, 'rooster-lms' ), number_format_i18n( $accounts_deleted ) ),
			/* translators: %s: number of course assignments. */
			'grants_revoked'        => sprintf( _n( '%s course assignment taken back', '%s course assignments taken back', $grants_revoked, 'rooster-lms' ), number_format_i18n( $grants_revoked ) ),
			/* translators: %s: number of plans. */
			'plans_cancelled'       => sprintf( _n( '%s open plan cancelled', '%s open plans cancelled', $plans_cancelled, 'rooster-lms' ), number_format_i18n( $plans_cancelled ) ),
			/* translators: %s: number of access templates. */
			'rows.access_templates' => sprintf( _n( '%s access template', '%s access templates', $access_templates, 'rooster-lms' ), number_format_i18n( $access_templates ) ),
			/* translators: %s: number of cohorts. */
			'rows.cohorts'          => sprintf( _n( '%s cohort', '%s cohorts', $cohorts, 'rooster-lms' ), number_format_i18n( $cohorts ) ),
			/* translators: %s: number of offerings. */
			'rows.offerings'        => sprintf( _n( '%s offering', '%s offerings', $offerings, 'rooster-lms' ), number_format_i18n( $offerings ) ),
			/* translators: %s: number of courses. */
			'rows.org_catalogue'    => sprintf( _n( '%s course of its catalogue', '%s courses of its catalogue', $org_catalogue, 'rooster-lms' ), number_format_i18n( $org_catalogue ) ),
			/* translators: %s: number of units. */
			'rows.org_units'        => sprintf( _n( '%s unit of its structure', '%s units of its structure', $org_units, 'rooster-lms' ), number_format_i18n( $org_units ) ),
		);
		$list             = array();
		foreach ( $parts as $key => $text ) {
			if ( $n( $key ) > 0 ) {
				$list[] = $text;
			}
		}
		$other = 0;
		foreach ( $rows as $table => $count ) {
			if ( ! isset( $parts[ 'rows.' . $table ] ) && ! in_array( $table, array( 'orgs', 'venues', 'invitation_targets' ), true ) ) {
				$other += max( 0, (int) $count );
			}
		}
		if ( $other > 0 ) {
			/* translators: %s: number of records. */
			$list[] = sprintf( _n( '%s other record', '%s other records', $other, 'rooster-lms' ), number_format_i18n( $other ) );
		}
		return array() === $list ? '' : wp_sprintf_l( '%l', $list );
	}

	public static function restore_question( string $name, array $removed ): string {
		$list = self::removed_text( $removed );
		if ( '' === $list ) {
			/* translators: %s: organisation name. */
			return sprintf( __( 'Restore “%s”? An earlier attempt to delete it failed; it may already have ended memberships or removed some of the organisation\'s data, which restoring does not bring back.', 'rooster-lms' ), $name );
		}
		/* translators: 1: organisation name, 2: what was removed, e.g. "12 memberships ended and 2 cohorts". */
		return sprintf( __( 'Restore “%1$s”? An earlier attempt to delete it had already removed at least %2$s before it failed. Restoring brings the organisation back without them.', 'rooster-lms' ), $name, $list );
	}

	public static function is_active_status( ?int $status ): bool {
		return null !== $status && in_array( RunStatus::tryFrom( $status ), self::ACTIVE, true );
	}

	public static function last_failure( int $org_id ): ?string {
		$totals = self::failed_totals( $org_id );
		return null === $totals ? null : self::failure_text( '' === $totals ? null : $totals );
	}

	public static function partly_deleted( int $org_id ): ?array {
		$totals = self::failed_totals( $org_id );
		return null === $totals ? null : self::removed( '' === $totals ? null : $totals );
	}

	public static function partly_deleted_ids( array $org_ids ): array {
		$ids = \RoosterLMS\Content\CourseRepository::ids( $org_ids );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$late = self::latest_sql();
		$rows = Db::col(
			SqlPart::of( 'SELECT o.id FROM %i o', Db::table( 'orgs' ) )->add( $late['join'] )->add( SqlPart::of(
				' WHERE o.status = %d AND rl_lr.status = %d AND o.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY o.id',
				array_merge( array( OrgStatus::ARCHIVED->value, RunStatus::FAILED->value ), $ids )
			) )
		);
		return array_map( 'intval', $rows );
	}

	private static function failed_totals( int $org_id ): ?string {
		if ( $org_id <= 0 ) {
			return null;
		}
		$row = Db::row( 'SELECT r.status, r.totals_json FROM %i r JOIN %i o ON o.id = %d AND o.status = %d WHERE r.kind = %s AND r.options_json LIKE %s ORDER BY r.id DESC LIMIT 1', Db::table( 'runs' ), Db::table( 'orgs' ), $org_id, OrgStatus::ARCHIVED->value, self::RUN_KIND, self::options_like( $org_id ) );
		if ( null === $row || RunStatus::FAILED->value !== (int) $row['status'] ) {
			return null;
		}
		return isset( $row['totals_json'] ) ? (string) $row['totals_json'] : '';
	}

	public static function failure_text( ?string $totals_json ): string {
		$totals = is_string( $totals_json ) ? json_decode( $totals_json, true ) : null;
		$error  = is_array( $totals ) && is_array( $totals['error'] ?? null ) ? $totals['error'] : array();
		$code   = (string) ( $error['code'] ?? '' );
		$detail = (string) ( $error['detail'] ?? '' );
		if ( '' === $code ) {
			return __( 'No reason was recorded.', 'rooster-lms' );
		}
		$known = ErrorCode::tryFrom( $code );
		$text  = null !== $known ? $known->message() : $detail;
		if ( null !== $known && '' !== $detail ) {
			/* translators: 1: an error message without its final full stop, 2: its detail (a code or a short technical text). */
			$text = sprintf( __( '%1$s (%2$s).', 'rooster-lms' ), rtrim( $text, '.' ), $detail );
		}
		$text = mb_substr( '' !== $text ? $text : $code, 0, 200 );
		return 1 === preg_match( '/[.!?;]$/u', $text ) ? $text : $text . '.';
	}

	private static function record_failure( Run $run, \Throwable $e ): void {
		if ( $e instanceof DomainError ) {
			$error = array(
				'code'   => $e->error->value,
				'detail' => is_string( $e->data['reason'] ?? null ) ? (string) $e->data['reason'] : '',
			);
		} elseif ( $e instanceof \RoosterLMS\Data\DbError ) {
			$error = array(
				'code'   => ErrorCode::DB->value,
				'detail' => $e->errno > 0 ? (string) $e->errno : '',
			);
		} else {
			$error = array(
				'code'   => 'exception',
				'detail' => mb_substr( sanitize_text_field( $e->getMessage() ), 0, 120 ),
			);
		}
		try {
			Services::runs()->add_totals( $run->id, array( 'error' => $error ) );
		} catch ( \Throwable $ignored ) {
			unset( $ignored );
		}
	}

	public static function active_runs( int $org_id ): array {
		if ( $org_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$like = static fn( string $fragment ): string => '%' . $wpdb->esc_like( $fragment ) . '%';
		$rows = Db::rows(

				'SELECT r.id, r.kind, r.options_json FROM %i r WHERE r.status IN (%d, %d, %d) AND ('
				. ' ( r.kind IN (%s, %s, %s) AND r.options_json LIKE %s )'
				. ' OR ( r.kind = %s AND r.options_json LIKE %s )'
				. ' OR ( ( r.kind IN (%s, %s) OR r.kind LIKE %s ) AND ( r.options_json LIKE %s OR r.options_json LIKE %s ) )'
				. ' OR ( r.kind = %s AND EXISTS ( SELECT 1 FROM %i f WHERE f.org_id = %d AND r.options_json LIKE CONCAT( %s, f.id, %s ) ) )'
				. ' ) ORDER BY r.id LIMIT 500',
				Db::table( 'runs' ),
				RunStatus::QUEUED->value,
				RunStatus::RUNNING->value,
				RunStatus::PAUSED->value,
				self::RUN_KIND,
				OrgDissolution::RUN_KIND,
				StaffImport::RUN_KIND,
				self::options_like( $org_id ),
				Programme::RUN_KIND,
				$like( '[' . $org_id . ',' ),
				BulkEnroller::ENROL_KIND,
				BulkEnroller::UNENROL_KIND,
				$wpdb->esc_like( 'release:' ) . '%',
				$like( '"org_id":' . $org_id . ',' ),
				$like( '"org_id":' . $org_id . '}' ),
				OfferingRoster::RUN_KIND,
				Db::table( 'offerings' ),
				$org_id,
				'{"offering":',
				',%'

		);
		$out  = array();
		foreach ( $rows as $row ) {
			$options = json_decode( (string) ( $row['options_json'] ?? '' ), true );
			$options = is_array( $options ) ? $options : array();
			$kind    = (string) $row['kind'];
			$hit = OfferingRoster::RUN_KIND === $kind
				|| (int) ( $options['org'] ?? 0 ) === $org_id
				|| (int) ( $options['org_id'] ?? 0 ) === $org_id
				|| (int) ( $options['selection']['org_id'] ?? 0 ) === $org_id;
			if ( ! $hit && Programme::RUN_KIND === $kind ) {
				foreach ( (array) ( $options['pairs'] ?? array() ) as $pair ) {
					if ( is_array( $pair ) && (int) ( $pair[0] ?? 0 ) === $org_id ) {
						$hit = true;
						break;
					}
				}
			}
			if ( $hit ) {
				$out[ (int) $row['id'] ] = $kind;
			}
		}
		ksort( $out );
		return $out;
	}

	public function summary( int $org_id, Actor $actor ): array {
		Authorize::site_admin( $actor );
		self::org( $org_id );
		global $wpdb;
		$n = Db::row(
			SqlPart::of(
				'SELECT'
				. ' ( SELECT COUNT(*) FROM %i WHERE org_id = %d AND left_at IS NULL ) AS members,'
				. ' ( SELECT COUNT(*) FROM %i WHERE org_id = %d AND revoked_at IS NULL ) AS grants,'
				. ' ( SELECT COUNT(*) FROM %i WHERE org_id = %d AND depth > 0 ) AS units,'
				. ' ( SELECT COUNT(*) FROM %i WHERE org_id = %d AND open_slot = 1 ) AS roles,'
				. ' ( SELECT COUNT(*) FROM %i WHERE org_id = %d ) AS cohorts,'
				. ' ( SELECT COUNT(*) FROM %i WHERE org_id = %d ) AS offerings,'
				. ' ( SELECT COUNT(*) FROM %i WHERE org_id = %d ) AS templates,'
				. ' ( SELECT COUNT(*) FROM %i WHERE org_id = %d ) AS catalogue,'
				. ' ( SELECT COUNT(*) FROM %i WHERE org_id = %d AND open_slot = 1 ) AS plans,'
				. ' ( SELECT COUNT(*) FROM %i WHERE org_id = %d ) AS forms,'
				. ' ( SELECT COUNT(*) FROM %i WHERE scope_type = %d AND scope_id = %d ) AS announcements',
				Db::table( 'org_members' ),
				$org_id,
				Db::table( 'grants' ),
				$org_id,
				Db::table( 'org_units' ),
				$org_id,
				Db::table( 'role_assignments' ),
				$org_id,
				Db::table( 'cohorts' ),
				$org_id,
				Db::table( 'offerings' ),
				$org_id,
				Db::table( 'access_templates' ),
				$org_id,
				Db::table( 'org_catalogue' ),
				$org_id,
				Db::table( 'plan_assignments' ),
				$org_id,
				Db::table( 'feedback_forms' ),
				$org_id,
				Db::table( 'announcements' ),
				Announcement::SCOPE_ORG,
				$org_id
			)->add( \RoosterLMS\Core\Migrator::placements_ready() ? SqlPart::of( ', ( SELECT COUNT(*) FROM %i WHERE org_id = %d AND open_slot = 1 ) AS placements', Db::table( 'member_placements' ), $org_id ) : SqlPart::of( '' ) )
		) ?? array();
		$count         = static fn( string $key ): int => (int) ( $n[ $key ] ?? 0 );
		$members       = $count( 'members' );
		$grants        = $count( 'grants' );
		$units         = $count( 'units' );
		$roles         = $count( 'roles' );
		$cohorts       = $count( 'cohorts' );
		$offerings     = $count( 'offerings' );
		$templates     = $count( 'templates' );
		$catalogue     = $count( 'catalogue' );
		$plans         = $count( 'plans' );
		$forms         = $count( 'forms' );
		$announcements = $count( 'announcements' );
		$placements    = $count( 'placements' );
		$lines         = array(
			/* translators: %s: number of members. */
			self::line( 'members', sprintf( _n( '%s current membership ends.', '%s current memberships end.', $members, 'rooster-lms' ), number_format_i18n( $members ) ), $members ),
			/* translators: %s: number of placements of members at further units. */
			self::line( 'placements', sprintf( _n( '%s placement at a further unit ends.', '%s placements at further units end.', $placements, 'rooster-lms' ), number_format_i18n( $placements ) ), $placements ),
			/* translators: %s: number of course assignments. */
			self::line( 'grants', sprintf( _n( '%s course assignment is taken back (progress and certificates are kept).', '%s course assignments are taken back (progress and certificates are kept).', $grants, 'rooster-lms' ), number_format_i18n( $grants ) ), $grants ),
			/* translators: %s: number of units. */
			self::line( 'units', sprintf( _n( '%s unit of its structure is deleted.', '%s units of its structure are deleted.', $units, 'rooster-lms' ), number_format_i18n( $units ) ), $units ),
			/* translators: %s: number of roles. */
			self::line( 'roles', sprintf( _n( '%s role in its units ends.', '%s roles in its units end.', $roles, 'rooster-lms' ), number_format_i18n( $roles ) ), $roles ),
			/* translators: %s: number of cohorts. */
			self::line( 'cohorts', sprintf( _n( '%s cohort is deleted.', '%s cohorts are deleted.', $cohorts, 'rooster-lms' ), number_format_i18n( $cohorts ) ), $cohorts ),
			/* translators: %s: number of offerings. */
			self::line( 'offerings', sprintf( _n( '%s offering is deleted.', '%s offerings are deleted.', $offerings, 'rooster-lms' ), number_format_i18n( $offerings ) ), $offerings ),
			/* translators: %s: number of access templates. */
			self::line( 'templates', sprintf( _n( '%s access template of its own is deleted.', '%s access templates of its own are deleted.', $templates, 'rooster-lms' ), number_format_i18n( $templates ) ), $templates ),
			/* translators: %s: number of courses. */
			self::line( 'catalogue', sprintf( _n( '%s course leaves its catalogue.', '%s courses leave its catalogue.', $catalogue, 'rooster-lms' ), number_format_i18n( $catalogue ) ), $catalogue ),
			/* translators: %s: number of plans. */
			self::line( 'plans', sprintf( _n( '%s open plan is cancelled (its history is kept).', '%s open plans are cancelled (their history is kept).', $plans, 'rooster-lms' ), number_format_i18n( $plans ) ), $plans ),
			/* translators: %s: number of feedback forms. */
			self::line( 'forms', sprintf( _n( '%s feedback form of its own is deleted with its answers.', '%s feedback forms of its own are deleted with their answers.', $forms, 'rooster-lms' ), number_format_i18n( $forms ) ), $forms ),
			/* translators: %s: number of announcements. */
			self::line( 'announcements', sprintf( _n( '%s announcement is deleted.', '%s announcements are deleted.', $announcements, 'rooster-lms' ), number_format_i18n( $announcements ) ), $announcements ),
		);
		$lines         = array_values( array_filter( $lines, static fn( array $l ): bool => $l['count'] > 0 ) );
		return self::clean_lines( apply_filters( 'rooster_lms_org_delete_summary', $lines, $org_id ), $lines );
	}

	public function blockers( int $org_id, Actor $actor ): array {
		Authorize::site_admin( $actor );
		$org = self::org( $org_id );
		return self::blockers_of( $org );
	}

	public function warnings( int $org_id, Actor $actor ): array {
		Authorize::site_admin( $actor );
		$org = self::org( $org_id );
		$n        = Db::row(

				'SELECT'
				. ' ( SELECT COUNT(*) FROM %i oc JOIN %i c ON c.id = oc.course_id WHERE oc.org_id = %d AND c.visibility = %d AND NOT EXISTS ( SELECT 1 FROM %i o2 JOIN %i og ON og.id = o2.org_id AND og.status <> %d WHERE o2.course_id = oc.course_id AND o2.org_id <> oc.org_id ) ) AS courses,'
				. ' ( SELECT COUNT(*) FROM %i lo JOIN %i s ON s.id = lo.session_id WHERE lo.org_id = %d AND s.orgs_only = 1 AND NOT EXISTS ( SELECT 1 FROM %i l2 WHERE l2.session_id = lo.session_id AND l2.org_id <> lo.org_id ) ) AS sessions,'
				. ' ( SELECT COUNT(*) FROM %i WHERE org_id = %d ) AS certificates',
				Db::table( 'org_catalogue' ),
				Db::table( 'courses' ),
				$org_id,
				CourseVisibility::ORG_ONLY->value,
				Db::table( 'org_catalogue' ),
				Db::table( 'orgs' ),
				OrgStatus::DELETED->value,
				Db::table( 'live_session_orgs' ),
				Db::table( 'live_sessions' ),
				$org_id,
				Db::table( 'live_session_orgs' ),
				Db::table( 'certificates' ),
				$org_id

		) ?? array();
		$courses  = (int) ( $n['courses'] ?? 0 );
		$sessions = (int) ( $n['sessions'] ?? 0 );
		$certs    = (int) ( $n['certificates'] ?? 0 );
		$logo     = null !== $org->logo_id ? 1 : 0;
		$lines    = array(
			/* translators: %s: number of courses. */
			self::line( 'org_only_courses', sprintf( _n( '%s course is shown only to organisations and only this one has it in its catalogue: nobody will see it any more.', '%s courses are shown only to organisations and only this one has them in its catalogue: nobody will see them any more.', $courses, 'rooster-lms' ), number_format_i18n( $courses ) ), $courses ),
			/* translators: %s: number of live sessions. */
			self::line( 'org_only_sessions', sprintf( _n( '%s live session is limited to this organisation alone: nobody will be able to join it.', '%s live sessions are limited to this organisation alone: nobody will be able to join them.', $sessions, 'rooster-lms' ), number_format_i18n( $sessions ) ), $sessions ),
			/* translators: %s: number of certificates. */
			self::line( 'certificates', sprintf( _n( '%s certificate names it: shown again, it keeps the organisation\'s name and loses its logo.', '%s certificates name it: shown again, they keep the organisation\'s name and lose its logo.', $certs, 'rooster-lms' ), number_format_i18n( $certs ) ), $logo * $certs ),
			self::line( 'logo', __( 'Its logo stays in the media library.', 'rooster-lms' ), $logo ),
			self::pages_line( $org_id ),
		);
		return array_values( array_filter( $lines, static fn( array $l ): bool => $l['count'] > 0 ) );
	}

	private static function pages_line( int $org_id ): array {
		$id     = (string) max( 0, $org_id );
		$block  = 'wp:rooster-lms/[a-z0-9-]+ [{][^>]*"orgId":"?' . $id . '([^0-9]|$)';
		$short  = '[[]rooster_lms_[a-z_]+([[:space:]][^]]*)?[[:space:]]org[[:space:]]*=[[:space:]]*["\']?' . $id . '([^0-9]|$)';
		$found  = Uses::posts_containing(
			array( '"orgId":', '[rooster_lms_' ),
			Uses::TITLES_MAX,
			$block . '|' . $short,
			Uses::widget( '*', array( '"orgId":' ), '"orgId":"?' . $id . '([^0-9]|$)' )
		);
		$count  = (int) $found['count'];
		$titles = array_map( array( Uses::class, 'quote' ), $found['titles'] );
		$list   = wp_sprintf_l( '%l', $titles );
		if ( $count > count( $titles ) ) {
			/* translators: %s: the titles shown, e.g. "“Home”, “Prices” and “Shop”". */
			$list = sprintf( __( '%s and others', 'rooster-lms' ), $list );
		}
		/* translators: 1: number of pages or posts, 2: their titles. */
		return self::line( 'org_pages', sprintf( _n( 'Shown on %1$s page or post (%2$s): it shows nothing for the organisation once it is deleted.', 'Shown on %1$s pages or posts (%2$s): they show nothing for the organisation once it is deleted.', $count, 'rooster-lms' ), number_format_i18n( $count ), $list ), $count );
	}

	public function accounts( int $org_id, Actor $actor ): array {
		Authorize::site_admin( $actor );
		self::org( $org_id );
		return DeletableAccounts::count( $org_id );
	}

	public function start( array $org_ids, bool $delete_accounts, Actor $actor ): array {
		Authorize::site_admin( $actor );
		$ids = \RoosterLMS\Content\CourseRepository::ids( $org_ids );
		sort( $ids );
		if ( array() === $ids || count( $ids ) > self::MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'orgs' ) );
		}
		if ( $delete_accounts && ! DeletableAccounts::allowed( $actor ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$runs = Transaction::run(
			static function () use ( $ids, $delete_accounts, $actor ): array {
			foreach ( $ids as $org_id ) {
					$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'orgs' ), $org_id );
					if ( null === $row || OrgStatus::DELETED->value === (int) $row['status'] ) {
						DomainError::raise( ErrorCode::NOT_FOUND );
					}
				}
				$runs = array();
				foreach ( $ids as $org_id ) {
					Services::org_repo()->forget( $org_id );
					$org = self::org( $org_id );
					if ( self::in_progress( $org_id ) ) {
						DomainError::raise(
							ErrorCode::INVALID,
							array(
								'reason' => self::IN_PROGRESS,
								'org_id' => $org_id,
							)
						);
					}
					if ( OrgStatus::ARCHIVED !== $org->status ) {
						DomainError::raise(
							ErrorCode::INVALID,
							array(
								'reason' => 'not_archived',
								'org_id' => $org_id,
							)
						);
					}
					$blockers = self::blockers_of( $org );
					if ( array() !== $blockers ) {
						DomainError::raise(
							ErrorCode::INVALID,
							array(
								'reason'   => 'blocked',
								'org_id'   => $org_id,
								'blockers' => array_map( static fn( array $b ): string => $b['key'], $blockers ),
							)
						);
					}
					$earlier = self::earlier( $org_id );
					$run = Services::runs()->create(
						self::RUN_KIND,
						array(
							'org'             => $org_id,
							'delete_accounts' => $delete_accounts,
						),
						$actor
					);
					if ( array() !== $earlier ) {
						Services::runs()->add_totals( $run->id, array( 'earlier' => $earlier ) );
					}
					$runs[] = $run;
				}
				return $runs;
			}
		);
		foreach ( $runs as $run ) {
			Services::runs()->enqueue( $run->id );
		}
		return $runs;
	}

	public function handler(): CallbackHandler {
		return new CallbackHandler(
			self::RUN_KIND,
			function ( Run $run, array $cursor, float $deadline ): ?array {
				try {
					return $this->batch( $run, $cursor, $deadline );
				} catch ( ClaimLost $e ) {
					throw $e;
				} catch ( \Throwable $e ) {
					self::record_failure( $run, $e );
					throw $e;
				}
			},
			static function ( Run $run, RunStatus $status ): void {
				unset( $run, $status );
				OrgScope::forget();
			}
		);
	}

	private function batch( Run $run, array $cursor, float $deadline ): ?array {
		$org_id = (int) ( $run->options['org'] ?? 0 );
		if ( $org_id <= 0 ) {
			return null;
		}
		$actor  = Actor::staff( $run->actor_id );
		$delete = ! empty( $run->options['delete_accounts'] ) && DeletableAccounts::allowed( $run->actor() );
		$phase  = (string) ( $cursor['phase'] ?? 'members' );
		$cursor = array(
			'phase'   => $phase,
			'after'   => (int) ( $cursor['after'] ?? 0 ),
			'step'    => (int) ( $cursor['step'] ?? 0 ),
			'deleted' => (int) ( $cursor['deleted'] ?? 0 ),
		);
		if ( in_array( $phase, array( 'rows', 'tombstone' ), true ) ) {
			return Transaction::run(
				function () use ( $run, $org_id, $actor, $cursor, $deadline ): ?array {
					$state = self::guard( $org_id );
					if ( OrgStatus::ARCHIVED !== $state ) {
						return self::stop( $run, $state );
					}
					return 'rows' === $cursor['phase'] ? $this->rows( $run, $org_id, $cursor, $deadline ) : $this->tombstone( $run, $org_id, $actor );
				}
			);
		}
		$state = Transaction::run( static fn(): ?OrgStatus => self::guard( $org_id ) );
		if ( OrgStatus::ARCHIVED !== $state ) {
			return self::stop( $run, $state );
		}
		return match ( $phase ) {
			'former' => $this->former( $run, $org_id, $actor, $delete, $cursor ),
			'grants' => $this->grants( $run, $org_id, $actor, $cursor ),
			'plans' => $this->plans( $run, $org_id, $actor, $cursor ),
			'addons' => $this->addons( $run, $org_id, $actor, $cursor ),
			default => $this->members( $run, $org_id, $actor, $delete, $cursor ),
		};
	}

	private function members( Run $run, int $org_id, Actor $actor, bool $delete, array $cursor ): array {
		$ids = array_map( 'intval', Db::col( 'SELECT user_id FROM %i WHERE org_id = %d AND left_at IS NULL ORDER BY user_id LIMIT %d', Db::table( 'org_members' ), $org_id, self::BATCH ) );
		if ( array() === $ids ) {
			return self::next( $cursor, $delete ? 'former' : 'grants' );
		}
		$doomed  = $delete ? DeletableAccounts::filter( $org_id, $ids ) : array();
		$revoked = 0;
		foreach ( array_diff( $ids, $doomed ) as $user_id ) {
			$revoked += Services::members()->remove( $org_id, (int) $user_id, $actor )->revoked_grants;
		}
		$deleted = self::delete_accounts( $org_id, $doomed, $actor );
		Services::runs()->add_totals(
			$run->id,
			array(
				'members_ended'    => count( $ids ),
				'accounts_deleted' => $deleted,
				'grants_revoked'   => $revoked,
			)
		);
		$cursor['deleted'] += $deleted;
		return $cursor;
	}

	private function former( Run $run, int $org_id, Actor $actor, bool $delete, array $cursor ): array {
		$ids = $delete ? DeletableAccounts::candidates( $org_id, (int) $cursor['after'], self::BATCH, false ) : array();
		if ( array() === $ids ) {
			return self::next( $cursor, 'grants' );
		}
		$deleted = self::delete_accounts( $org_id, DeletableAccounts::filter( $org_id, $ids ), $actor );
		Services::runs()->add_totals( $run->id, array( 'accounts_deleted' => $deleted ) );
		$cursor['deleted'] += $deleted;
		$cursor['after']    = (int) end( $ids );
		return $cursor;
	}

	private function grants( Run $run, int $org_id, Actor $actor, array $cursor ): array {
		$users = array_map( 'intval', Db::col( 'SELECT DISTINCT user_id FROM %i WHERE org_id = %d AND revoked_at IS NULL ORDER BY user_id LIMIT %d', Db::table( 'grants' ), $org_id, self::BATCH ) );
		if ( array() === $users ) {
			return self::next( $cursor, 'plans' );
		}
		$revoked = 0;
		foreach ( $users as $user_id ) {
			$revoked += Services::grants()->revoke_all_in_org( $org_id, $user_id, $actor );
		}
		Services::runs()->add_totals( $run->id, array( 'grants_revoked' => $revoked ) );
		return $cursor;
	}

	private function plans( Run $run, int $org_id, Actor $actor, array $cursor ): array {
		$ids = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE org_id = %d AND open_slot = 1 ORDER BY id LIMIT %d', Db::table( 'plan_assignments' ), $org_id, self::BATCH ) );
		if ( array() === $ids ) {
			return self::next( $cursor, 'addons' );
		}
		foreach ( $ids as $id ) {
			Services::plan_assignments()->cancel( $id, $actor );
		}
		Services::runs()->add_totals( $run->id, array( 'plans_cancelled' => count( $ids ) ) );
		return $cursor;
	}

	private function addons( Run $run, int $org_id, Actor $actor, array $cursor ): array {
		self::deleting( $org_id, self::context( $org_id, $run->id ), $actor->user_id );
		return self::next( $cursor, 'rows' );
	}

	public static function deleting( int $org_id, array $context, int $actor_id ): void {
		do_action( 'rooster_lms_org_deleting', $org_id, $context, $actor_id );
	}

	public static function deleted( int $org_id, array $totals, int $accounts_deleted, int $actor_id ): void {
		do_action( 'rooster_lms_org_deleted', $org_id, $totals, $accounts_deleted, $actor_id );
	}

	public static function context( int $org_id, int $run_id ): array {
		global $wpdb;
		$ids = static fn( SqlPart $sql ): array => array_map( 'intval', Db::col( $sql ) );
		return array(
			'unit_ids'       => $ids( SqlPart::of( 'SELECT id FROM %i WHERE org_id = %d ORDER BY id', Db::table( 'org_units' ), $org_id ) ),
			'cohort_ids'     => $ids( SqlPart::of( 'SELECT id FROM %i WHERE org_id = %d ORDER BY id', Db::table( 'cohorts' ), $org_id ) ),
			'offering_ids'   => $ids( SqlPart::of( 'SELECT id FROM %i WHERE org_id = %d ORDER BY id', Db::table( 'offerings' ), $org_id ) ),
			'invitation_ids' => $ids( SqlPart::of( 'SELECT i.id FROM %i i JOIN %i c ON c.id = i.target_cohort_id WHERE c.org_id = %d AND i.course_id = 0 ORDER BY i.id', Db::table( 'invitations' ), Db::table( 'cohorts' ), $org_id ) ),
			'run_id'         => $run_id,
		);
	}

	private function rows( Run $run, int $org_id, array $cursor, float $deadline ): array {
		if ( null !== self::$before_rows ) {
			( self::$before_rows )( $cursor );
		}
		$steps = self::steps( $org_id );
		$rows  = array();
		$step  = (int) $cursor['step'];
		for ( $i = 0; $i < self::STATEMENTS && isset( $steps[ $step ] ); $i++ ) {
			list( $table, $statement ) = $steps[ $step ];
			$n                         = (int) $statement();
			$rows[ $table ]            = ( $rows[ $table ] ?? 0 ) + $n;
			if ( $n < self::ROWS ) {
				++$step;
			}
			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}
		$rows = array_filter( $rows );
		if ( array() !== $rows ) {
			Services::runs()->add_totals( $run->id, array( 'rows' => $rows ) );
		}
		$cursor['step'] = $step;
		return isset( $steps[ $step ] ) ? $cursor : self::next( $cursor, 'tombstone' );
	}

	private static function steps( int $org_id ): array {
		if ( $org_id <= 0 ) {
			throw new \LogicException( 'An organisation delete without an organisation' );
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- every statement is constant SQL with placeholders plus the subqueries below (SqlPart values on the organisation's ID), prepared once by Db.
		$t         = static fn( string $short ): string => Db::table( $short );
		$limit     = self::ROWS;
		$plain     = static fn( string $table, string|SqlPart $sql, array $args = array() ): array => array(
			$table,
			static fn(): int => Db::query( ( $sql instanceof SqlPart ? $sql : SqlPart::of( $sql, ...$args ) )->add( ' LIMIT %d', $limit ) ),
		);
		$units     = SqlPart::of( 'SELECT id FROM %i WHERE org_id = %d', $t( 'org_units' ), $org_id );
		$templates = SqlPart::of( 'SELECT id FROM %i WHERE org_id = %d', $t( 'access_templates' ), $org_id );
		$grants    = SqlPart::of( 'SELECT id FROM %i WHERE org_id = %d', $t( 'grants' ), $org_id );
		$cohorts   = SqlPart::of( 'SELECT id FROM %i WHERE org_id = %d', $t( 'cohorts' ), $org_id );
		$offerings = SqlPart::of( 'SELECT id FROM %i WHERE org_id = %d', $t( 'offerings' ), $org_id );
		$forms     = SqlPart::of( 'SELECT id FROM %i WHERE org_id = %d', $t( 'feedback_forms' ), $org_id );
		$invites   = SqlPart::of( 'SELECT id FROM %i WHERE course_id = 0 AND target_cohort_id IN ( ', $t( 'invitations' ) )->add( $cohorts )->add( ' )' );
		$named = static fn( string $table, TextObject $type ): array => array(
			$table,
			static function () use ( $table, $type, $org_id, $wpdb, $limit ): int {
				$ids = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE org_id = %d ORDER BY id LIMIT %d FOR UPDATE', Db::table( $table ), $org_id, $limit ) );
				if ( array() === $ids ) {
					return 0;
				}
				Services::strings()->delete_objects( $type, $ids );
				return Db::query( 'DELETE FROM %i WHERE org_id = %d ORDER BY id LIMIT %d', Db::table( $table ), $org_id, $limit );
			},
		);
		return array(
			$plain( 'venues', SqlPart::of( 'UPDATE %i SET org_location_id = NULL WHERE org_location_id IN ( ', $t( 'venues' ) )->add( $units )->add( ' )' ) ),
			array( 'orgs', static fn(): int => Db::query( 'UPDATE %i SET access_tpl_id = NULL WHERE id = %d AND access_tpl_id IS NOT NULL', $t( 'orgs' ), $org_id ) ),
			$plain( 'access_rules', SqlPart::of( 'DELETE FROM %i WHERE template_id IN ( ', $t( 'access_rules' ) )->add( $templates )->add( ' )' ) ),
			$named( 'access_templates', TextObject::TEMPLATE ),
			$plain( 'role_assignments', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'role_assignments' ), $org_id ) ),

			$plain( 'member_placements', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'member_placements' ), $org_id ) ),
			$plain( 'org_members', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'org_members' ), $org_id ) ),
			$plain( 'offering_enrolments', SqlPart::of( 'DELETE FROM %i WHERE offering_id IN ( ', $t( 'offering_enrolments' ) )->add( $offerings )->add( ' )' ) ),
			$plain( 'offerings', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'offerings' ), $org_id ) ),
			$plain( 'cohort_members', SqlPart::of( 'DELETE FROM %i WHERE cohort_id IN ( ', $t( 'cohort_members' ) )->add( $cohorts )->add( ' )' ) ),
			array(
				'invitees',
				static function () use ( $wpdb, $t, $invites, $limit ): int {
					\RoosterLMS\Attendance\GuestCheckins::delete_where( SqlPart::of( 'i.invitation_id IN ( ' )->add( $invites )->add( ' )' ) );
					return Db::query( SqlPart::of( 'DELETE FROM %i WHERE invitation_id IN ( ', $t( 'invitees' ) )->add( $invites )->add( ' ) LIMIT %d', $limit ) );
				},
			),
			$plain( 'invitations', SqlPart::of( 'DELETE FROM %i WHERE course_id = 0 AND target_cohort_id IN ( ', $t( 'invitations' ) )->add( $cohorts )->add( ' )' ) ),
			$plain( 'invitation_targets', SqlPart::of( 'UPDATE %i SET target_cohort_id = 0 WHERE target_cohort_id IN ( ', $t( 'invitations' ) )->add( $cohorts )->add( ' )' ) ),
			$plain( 'assessment_policies', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'assessment_policies' ), $org_id ) ),
			$plain( 'cohorts', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'cohorts' ), $org_id ) ),
			$plain( 'grant_scope', SqlPart::of( 'DELETE FROM %i WHERE grant_id IN ( ', $t( 'grant_scope' ) )->add( $grants )->add( ' )' ) ),
			$plain( 'plan_suspensions', SqlPart::of( 'DELETE FROM %i WHERE grant_id IN ( ', $t( 'plan_suspensions' ) )->add( $grants )->add( ' )' ) ),
			$plain( 'grants', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'grants' ), $org_id ) ),
			$plain( 'org_job_roles', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'org_job_roles' ), $org_id ) ),
			$plain( 'org_catalogue', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'org_catalogue' ), $org_id ) ),
			$plain( 'org_course_stats', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'org_course_stats' ), $org_id ) ),
			array( 'unit_stats', static fn(): int => UnitStats::delete_org( $org_id, $limit ) ),
			$plain( 'feedback_answers', SqlPart::of( 'DELETE FROM %i WHERE response_id IN ( SELECT r.id FROM %i r WHERE r.form_id IN ( ', $t( 'feedback_answers' ), $t( 'feedback_responses' ) )->add( $forms )->add( ' ) )' ) ),
			$plain( 'feedback_responses', SqlPart::of( 'DELETE FROM %i WHERE form_id IN ( ', $t( 'feedback_responses' ) )->add( $forms )->add( ' )' ) ),
			$plain( 'feedback_forms', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'feedback_forms' ), $org_id ) ),
			$plain( 'announcements', 'DELETE FROM %i WHERE scope_type = %d AND scope_id = %d', array( $t( 'announcements' ), Announcement::SCOPE_ORG, $org_id ) ),
			$plain( 'live_session_orgs', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'live_session_orgs' ), $org_id ) ),
			$plain( 'notifications', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'notifications' ), $org_id ) ),
			array( \RoosterLMS\Orgs\Registration\FieldValues::TABLE, static fn(): int => \RoosterLMS\Orgs\Registration\FieldValues::delete_org_chunk( $org_id, $limit ) ),
			array(
				'org_signatures',
				static function () use ( $t, $org_id ): int {
					if ( ! OrgSignatures::ready() ) {
						return 0;
					}
					$rows = Db::query( 'DELETE FROM %i WHERE org_id = %d', $t( 'org_signatures' ), $org_id );
					OrgSignatures::forget( $org_id );
					return $rows;
				},
			),
			$plain( 'enrol_requests', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'enrol_requests' ), $org_id ) ),
			$plain( 'org_unit_settings', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'org_unit_settings' ), $org_id ) ),
			$plain( 'structure_ops', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'structure_ops' ), $org_id ) ),
			$plain( 'org_unit_paths', SqlPart::of( 'DELETE FROM %i WHERE descendant_id IN ( ', $t( 'org_unit_paths' ) )->add( $units )->add( ' )' ) ),
			$plain( 'org_unit_catalogue', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'org_unit_catalogue' ), $org_id ) ),
			$named( 'org_units', TextObject::LOCATION ),
			$plain( 'org_locations', 'DELETE FROM %i WHERE org_id = %d', array( $t( 'org_locations' ), $org_id ) ),
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
	}

	private function tombstone( Run $run, int $org_id, Actor $actor ): ?array {
		$slug   = 'deleted-' . $org_id;
		$holder = (int) Db::value( 'SELECT id FROM %i WHERE slug = %s FOR UPDATE', Db::table( 'orgs' ), $slug );
		if ( $holder > 0 && $holder !== $org_id ) {
			$slug .= '-' . $run->id;
		}
		$stored = OrgSettings::from_json( (string) Db::value( 'SELECT settings FROM %i WHERE id = %d FOR UPDATE', Db::table( 'orgs' ), $org_id ) );
		$texts  = $stored->type_texts() + $stored->reg_texts();
		$fields = array_values( array_unique( array_merge( array_keys( $texts ), array( 'unit_word_singular', 'unit_word_plural', 'cohort_word_singular', 'cohort_word_plural', 'manager_word_singular', 'manager_word_plural', 'top_word_singular', 'top_word_plural' ) ) ) );
		Services::strings()->unregister_fields( TextObject::ORG, $org_id, $fields );
		Db::query( "UPDATE %i SET status = %d, slug = %s, external_id = NULL, parent_id = 0, access_tpl_id = NULL, logo_id = 0, settings = '{}', updated_at = %s WHERE id = %d", Db::table( 'orgs' ), OrgStatus::DELETED->value, $slug, Transaction::now(), $org_id );
		Uses::deleted( Uses::ORG, $org_id );
		Db::query( 'DELETE FROM %i WHERE name = %s', Db::table( 'locks' ), Lock::ORG_TREE . $org_id );
		$fresh = Services::runs()->get( $run->id );
		$all    = self::removed( null === $fresh ? null : (string) wp_json_encode( $fresh->totals ) );
		$totals = $all['rows'];
		( new EventWriter() )->record( new Event( Verb::ORG_DELETED, $actor, 0, 0, 0, 0, 0, (float) array_sum( $totals ), $org_id ) );
		$accounts = $all['accounts_deleted'];
		$actor_id = $actor->user_id;
		self::forget( $org_id );
		Transaction::after_commit(
			static function () use ( $org_id, $totals, $accounts, $actor_id ): void {
				self::deleted( $org_id, $totals, $accounts, $actor_id );
			}
		);
		return null;
	}

	public static function forget( int $org_id ): void {
		Services::org_repo()->forget( $org_id );
		OrgUnitRepository::bump( $org_id );
		Services::org_unit_repo()->forget();
		Services::location_repo()->forget();
		Services::member_repo()->forget_org( $org_id );
		Services::feedback_repo()->forget();
		Services::visibility()->forget();
		Services::visibility()->bump( true );
		Transaction::after_commit(
			static function (): void {
				OrgScope::forget();
				OrgSizes::forget();
			}
		);
	}

	private static function guard( int $org_id ): ?OrgStatus {
		Lock::exclusive( Lock::ORG_TREE . $org_id );
		$status = Db::value( 'SELECT status FROM %i WHERE id = %d FOR UPDATE', Db::table( 'orgs' ), $org_id );
		return null === $status ? null : OrgStatus::tryFrom( (int) $status );
	}

	private static function stop( Run $run, ?OrgStatus $state ): ?array {
		if ( OrgStatus::DELETED !== $state ) {
			Services::runs()->add_totals( $run->id, array( 'stopped' => null === $state ? 'missing' : $state->slug() ) );
		}
		return null;
	}

	private static function next( array $cursor, string $phase ): array {
		$cursor['phase'] = $phase;
		$cursor['after'] = 0;
		$cursor['step']  = 0;
		return $cursor;
	}

	private static function delete_accounts( int $org_id, array $ids, Actor $actor ): int {
		if ( array() === $ids ) {
			return 0;
		}
		$deleted = 0;
		foreach ( $ids as $user_id ) {
			if ( ! function_exists( 'wp_delete_user' ) ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
			}
			if ( wp_delete_user( $user_id ) ) {
				++$deleted;
			}
			$current = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND user_id = %d AND left_at IS NULL', Db::table( 'org_members' ), $org_id, $user_id );
			if ( $current > 0 ) {
				Services::members()->remove( $org_id, $user_id, $actor );
			}
		}
		return $deleted;
	}

	private static function blockers_of( Org $org ): array {
		$out = array();
		if ( OrgStatus::ARCHIVED !== $org->status ) {
			$out[] = self::blocker( 'not_archived', __( 'It is not archived. Archive it first; only archived organisations can be deleted.', 'rooster-lms' ), 1 );
		}
		$runs = count( self::active_runs( $org->id ) );
		/* translators: %s: number of background jobs. */
		$out[]    = self::blocker( 'runs', sprintf( _n( '%s background job is still working on it (a dissolution, a staff import, an enrolment …). Wait until it has finished.', '%s background jobs are still working on it (a dissolution, a staff import, an enrolment …). Wait until they have finished.', $runs, 'rooster-lms' ), number_format_i18n( $runs ) ), $runs );
		$n        = Db::row(

				'SELECT ( SELECT COUNT(*) FROM %i WHERE parent_id = %d AND status <> %d ) AS children, ( SELECT COUNT(*) FROM %i WHERE org_id = %d AND open_slot = 1 AND source = %d ) AS subscriptions',
				Db::table( 'orgs' ),
				$org->id,
				OrgStatus::DELETED->value,
				Db::table( 'plan_assignments' ),
				$org->id,
				AssignmentSource::SUBSCRIPTION->value

		) ?? array();
		$children = (int) ( $n['children'] ?? 0 );
		$subs     = (int) ( $n['subscriptions'] ?? 0 );
		/* translators: %s: number of organisations. */
		$out[] = self::blocker( 'children', sprintf( _n( '%s organisation has it as its parent. Delete that organisation first (a parent cannot be changed).', '%s organisations have it as their parent. Delete those organisations first (a parent cannot be changed).', $children, 'rooster-lms' ), number_format_i18n( $children ) ), $children );
		$out[] = self::blocker(
			'subscription',
			/* translators: %s: number of plans. */
			sprintf( _n( '%s plan is held through a WooCommerce subscription, whose renewal would bring the organisation back. Cancel the subscription first.', '%s plans are held through WooCommerce subscriptions, whose renewals would bring the organisation back. Cancel the subscriptions first.', $subs, 'rooster-lms' ), number_format_i18n( $subs ) ),
			$subs,
			\RoosterLMS\Admin\Plans\OrgPlanTab::url( $org->id )
		);
		return self::filtered_blockers( array_values( array_filter( $out, static fn( array $b ): bool => $b['count'] > 0 ) ), $org->id );
	}

	private static function filtered_blockers( array $out, int $org_id ): array {
		$filtered = apply_filters( 'rooster_lms_org_delete_blockers', $out, $org_id );
		$clean    = array();
		foreach ( is_array( $filtered ) ? $filtered : $out as $b ) {
			if ( is_array( $b ) && '' !== (string) ( $b['text'] ?? '' ) ) {
				$clean[] = self::blocker( (string) ( $b['key'] ?? '' ), (string) $b['text'], max( 1, (int) ( $b['count'] ?? 1 ) ), (string) ( $b['url'] ?? '' ) );
			}
		}
		return $clean;
	}

	public static function addon_blockers( int $org_id ): array {
		if ( $org_id <= 0 ) {
			return array();
		}
		return self::filtered_blockers( array(), $org_id );
	}

	private static function org( int $org_id ): Org {
		$org = $org_id > 0 ? Services::org_repo()->get( $org_id ) : null;
		if ( null === $org ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $org;
	}

	private static function line( string $key, string $text, int $count ): array {
		return array(
			'key'   => $key,
			'text'  => $text,
			'count' => $count,
		);
	}

	private static function blocker( string $key, string $text, int $count, string $url = '' ): array {
		return array(
			'key'   => $key,
			'text'  => $text,
			'count' => $count,
			'url'   => $url,
		);
	}

	private static function clean_lines( mixed $filtered, array $fallback ): array {
		$out = array();
		foreach ( is_array( $filtered ) ? $filtered : $fallback as $line ) {
			if ( is_array( $line ) && '' !== (string) ( $line['text'] ?? '' ) ) {
				$out[] = self::line( (string) ( $line['key'] ?? '' ), (string) $line['text'], (int) ( $line['count'] ?? 0 ) );
			}
		}
		return $out;
	}
}
