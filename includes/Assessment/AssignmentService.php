<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\AccessReason;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Progress\CompletedBy;

defined( 'ABSPATH' ) || exit;

final class AssignmentService {

	public const BODY_MAX = 50000;

	public const FEEDBACK_MAX = 5000;

	public const KIND_FILE = 1;

	public const KIND_AUDIO = 2;

	public const KIND_VIDEO = 3;

	public function settings( int $unit_id ): array {
		$row  = Db::row( 'SELECT max_attempts, time_limit_sec, pass_percent, settings FROM %i WHERE id = %d', Db::table( 'units' ), $unit_id );
		$json = is_array( $row ) && is_string( $row['settings'] ) ? json_decode( $row['settings'], true ) : null;
		return array(
			'tries'          => isset( $row['max_attempts'] ) ? (int) $row['max_attempts'] : null,
			'time_limit_sec' => isset( $row['time_limit_sec'] ) ? (int) $row['time_limit_sec'] : null,
			'pass_percent'   => isset( $row['pass_percent'] ) ? (int) $row['pass_percent'] : null,
			'retake_reset'   => is_array( $json ) && ! empty( $json['retake_reset'] ),
		);
	}

	public function save_settings( int $unit_id, ?int $tries, ?int $time_limit_sec, ?int $pass_percent, bool $retake_reset, Actor $actor ): void {
		$unit = $this->unit( $unit_id );
		Authorize::edit_post( $actor, (int) $unit->home_post_id );
		if ( null !== $tries && ( $tries < 1 || $tries > 65535 ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'tries' ) );
		}
		if ( null !== $time_limit_sec && ( $time_limit_sec < 1 || $time_limit_sec > 30 * DAY_IN_SECONDS ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'time_limit' ) );
		}
		if ( null !== $pass_percent && ( $pass_percent < 0 || $pass_percent > 100 ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'pass_percent' ) );
		}
		$sql  = 'UPDATE %i SET settings = ' . ( $retake_reset ? '%s' : 'NULL' ) . ', updated_at = %s'
			. ( null === $tries ? ', max_attempts = NULL' : ', max_attempts = %d' )
			. ( null === $time_limit_sec ? ', time_limit_sec = NULL' : ', time_limit_sec = %d' )
			. ( null === $pass_percent ? ', pass_percent = NULL' : ', pass_percent = %d' )
			. ' WHERE id = %d';
		$args = array( Db::table( 'units' ) );
		if ( $retake_reset ) {
			$args[] = '{"retake_reset":true}';
		}
		$args[] = Transaction::now();
		foreach ( array( $tries, $time_limit_sec, $pass_percent ) as $value ) {
			if ( null !== $value ) {
				$args[] = $value;
			}
		}
		$args[] = $unit_id;
		Db::query( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholders only; every value is a replacement.
		Services::unit_repo()->forget( array( $unit_id ) );
	}

	public function state( int $user_id, int $item_id ): array {
		$item  = $this->item( $item_id );
		$cycle = $this->cycle( $user_id, $item->course_id );
		$rows  = $this->tries( $user_id, $item_id, $cycle );
		$max   = $this->settings( $item->unit_id )['tries'];
		$used  = count( array_filter( $rows, static fn( array $r ): bool => SubmissionStatus::DRAFT->value !== (int) $r['status'] ) );
		return array(
			'tries' => array_map( array( self::class, 'shape' ), $rows ),
			'left'  => null === $max ? -1 : max( 0, $max - $used ),
			'cycle' => $cycle,
		);
	}

	public function start( int $user_id, int $item_id, Actor $actor ): array {
		if ( ! $actor->is_learner() || $actor->user_id !== $user_id || $user_id <= 0 ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$item     = $this->item( $item_id );
		$decision = Services::gate()->can_complete_item( $user_id, $item_id );
		if ( $decision->allowed || AccessReason::CONTENT_CONTROLLED !== $decision->reason ) {
			$reason = $decision->allowed ? AccessReason::NOT_ENROLLED : $decision->reason;
			DomainError::raise( $reason->error_code(), array( 'reason' => $reason->value ) );
		}
		$settings = $this->settings( $item->unit_id );
		$row      = Transaction::run(
			function () use ( $user_id, $item, $settings ): array {
				global $wpdb;
				Services::people()->lock( $user_id );
				$cycle = $this->cycle( $user_id, $item->course_id );
				$rows  = $this->tries( $user_id, $item->id, $cycle, true );
				$used  = 0;
				$first = null;
				foreach ( $rows as $r ) {
					$status = (int) $r['status'];
					if ( SubmissionStatus::DRAFT->value === $status || SubmissionStatus::SUBMITTED->value === $status ) {
						return $r;
					}
					if ( SubmissionStatus::PASSED->value === $status ) {
						DomainError::raise( ErrorCode::ALREADY_PASSED );
					}
					++$used;
					$first = $first ?? $r;
				}
				if ( null !== $settings['tries'] && $used >= $settings['tries'] ) {
					DomainError::raise( ErrorCode::ATTEMPTS_EXHAUSTED );
				}
				$now      = Transaction::now();
				$deadline = null;
				if ( null !== $settings['time_limit_sec'] ) {
					$deadline = null === $first || $settings['retake_reset'] || null === $first['deadline_at']
						? gmdate( 'Y-m-d H:i:s', (int) strtotime( $now . ' UTC' ) + $settings['time_limit_sec'] )
						: (string) $first['deadline_at'];
				}
				$try = count( $rows ) + 1;
				Db::query(
					null === $deadline
						? SqlPart::of( 'INSERT INTO %i (user_id, item_id, unit_id, course_id, cycle, try_no, status, started_at, updated_at) VALUES (%d, %d, %d, %d, %d, %d, %d, %s, %s)', Db::table( 'submissions' ), $user_id, $item->id, $item->unit_id, $item->course_id, $cycle, $try, SubmissionStatus::DRAFT->value, $now, $now )
						: SqlPart::of( 'INSERT INTO %i (user_id, item_id, unit_id, course_id, cycle, try_no, status, started_at, deadline_at, updated_at) VALUES (%d, %d, %d, %d, %d, %d, %d, %s, %s, %s)', Db::table( 'submissions' ), $user_id, $item->id, $item->unit_id, $item->course_id, $cycle, $try, SubmissionStatus::DRAFT->value, $now, $deadline, $now )
				);
				return $this->get_row( Db::insert_id() ) ?? array();
			}
		);
		return self::shape( $row );
	}

	public function save( int $submission_id, string $body, array $files, bool $submit, Actor $actor ): array {
		$row = $this->get_row( $submission_id );
		if ( null === $row ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $actor->is_learner() || $actor->user_id !== (int) $row['user_id'] ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$body = wp_kses_post( $body );
		if ( mb_strlen( $body ) > self::BODY_MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'body' ) );
		}
		$files = self::check_files( $files, (int) $row['user_id'], 0, self::files_of( $row['files'] ?? null ) );
		if ( $submit && '' === trim( wp_strip_all_tags( $body ) ) && array() === $files ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'empty' ) );
		}
		$fresh = Transaction::run(
			function () use ( $row, $body, $files, $submit ): array {
			Services::people()->lock( (int) $row['user_id'] );
				$locked = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'submissions' ), (int) $row['id'] );
				if ( null === $locked || SubmissionStatus::DRAFT->value !== (int) $locked['status'] ) {
					DomainError::raise( ErrorCode::ATTEMPT_CLOSED );
				}
				$now = Transaction::now();
				if ( $submit && null !== $locked['deadline_at'] && (int) strtotime( $now . ' UTC' ) > (int) strtotime( $locked['deadline_at'] . ' UTC' ) + AttemptService::grace( (int) $locked['unit_id'] ) ) {
					DomainError::raise( ErrorCode::WINDOW_CLOSED, array( 'reason' => 'deadline' ) );
				}
				$json = array() === $files ? null : (string) wp_json_encode( $files );
				$sql  = 'UPDATE %i SET body = %s, status = %d, updated_at = %s'
					. ( null === $json ? ', files = NULL' : ', files = %s' )
					. ( $submit ? ', submitted_at = %s' : '' )
					. ' WHERE id = %d';
				$args = array( Db::table( 'submissions' ), $body, $submit ? SubmissionStatus::SUBMITTED->value : SubmissionStatus::DRAFT->value, $now );
				if ( null !== $json ) {
					$args[] = $json;
				}
				if ( $submit ) {
					$args[] = $now;
				}
				$args[] = (int) $locked['id'];
				Db::query( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholders only; every value is a replacement.
				return $this->get_row( (int) $locked['id'] ) ?? array();
			}
		);
		if ( $submit ) {
			Transaction::after_commit(
				static function () use ( $fresh ): void {
					do_action( 'rooster_lms_assignment_submitted', (int) $fresh['id'], (int) $fresh['user_id'], (int) $fresh['item_id'], (int) $fresh['course_id'] );
				}
			);
		}
		return self::shape( $fresh );
	}

	public function grade( int $submission_id, ?bool $passed, ?float $score, string $feedback, array $staff_files, Actor $grader ): array {
		$row = $this->get_row( $submission_id );
		if ( null === $row ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $grader->is_trusted() && ( $grader->is_learner() || ! $this->can_grade( $grader->user_id, $row ) ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( null !== $score && ( $score < 0 || $score > 100 ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'score' ) );
		}
		$feedback = sanitize_textarea_field( $feedback );
		if ( mb_strlen( $feedback ) > self::FEEDBACK_MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'feedback' ) );
		}
		$staff_files = self::check_files( $staff_files, 0, $grader->is_trusted() ? 0 : $grader->user_id, self::files_of( $row['staff_files'] ?? null ) );
		$pass_mark   = $this->settings( (int) $row['unit_id'] )['pass_percent'];
		if ( null === $passed ) {
			if ( null === $score || null === $pass_mark ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'passed' ) );
			}
			$passed = $score + 0.005 >= $pass_mark;
		}
		$fresh = Transaction::run(
			function () use ( $row, $passed, $score, $feedback, $staff_files, $grader ): array {
			Services::people()->lock( (int) $row['user_id'] );
				$locked = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'submissions' ), (int) $row['id'] );
				$status = null === $locked ? null : SubmissionStatus::tryFrom( (int) $locked['status'] );
				if ( null === $status || SubmissionStatus::DRAFT === $status ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_submitted' ) );
				}
				$now  = Transaction::now();
				$json = array() === $staff_files ? null : (string) wp_json_encode( $staff_files );
				$sql  = 'UPDATE %i SET status = %d, feedback = %s, grader_id = %d, graded_at = %s, updated_at = %s'
					. ( null === $score ? ', score = NULL' : ', score = %f' )
					. ( null === $json ? ', staff_files = NULL' : ', staff_files = %s' )
					. ' WHERE id = %d';
				$args = array( Db::table( 'submissions' ), $passed ? SubmissionStatus::PASSED->value : SubmissionStatus::FAILED->value, $feedback, $grader->user_id, $now, $now );
				if ( null !== $score ) {
					$args[] = round( $score, 2 );
				}
				if ( null !== $json ) {
					$args[] = $json;
				}
				$args[] = (int) $locked['id'];
				Db::query( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholders only; every value is a replacement.
				if ( $passed && SubmissionStatus::PASSED !== $status ) {
					Services::progress()->complete_item( (int) $locked['user_id'], (int) $locked['item_id'], Actor::system(), CompletedBy::CONTENT, null === $locked['submitted_at'] ? null : (string) $locked['submitted_at'] );
				}
				return $this->get_row( (int) $locked['id'] ) ?? array();
			}
		);
		Transaction::after_commit(
			static function () use ( $fresh ): void {
				do_action( 'rooster_lms_assignment_graded', (int) $fresh['id'], (int) $fresh['user_id'], (int) $fresh['item_id'], SubmissionStatus::PASSED->value === (int) $fresh['status'] ? 'passed' : 'failed' );
			}
		);
		return self::shape( $fresh );
	}

	public function queue( int $grader_id, int $course_id, bool $all, int $page, int $per_page ): array {
		global $wpdb;
		$none     = array(
			'items'    => array(),
			'has_more' => false,
		);
		$per_page = max( 1, min( 100, $per_page ) );
		$offset   = max( 0, $page - 1 ) * $per_page;
		$scope    = Services::grade_access()->scope_for( $grader_id );
		if ( $scope->is_empty() ) {
			return $none;
		}
		$where = $all ? SqlPart::of( 's.status <> %d', SubmissionStatus::DRAFT->value ) : SqlPart::of( 's.status = %d', SubmissionStatus::SUBMITTED->value );
		if ( $course_id > 0 ) {
			$where = $where->add( SqlPart::of( ' AND s.course_id = %d', $course_id ) );
		}
		if ( ! $scope->site ) {
			$parts   = array();
			$courses = CourseRepository::ids( $scope->course_ids );
			if ( $course_id > 0 ) {
				$courses = in_array( $course_id, $courses, true ) ? array( $course_id ) : array();
			}
			if ( array() !== $courses ) {
				$parts[] = SqlPart::of( 's.course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')', $courses );
			}
			$orgs = $scope->orgs_sql( 'm' );
			if ( ! $orgs->is_empty() ) {
				$parts[] = SqlPart::of( 'EXISTS ( SELECT 1 FROM %i m JOIN %i g ON g.org_id = m.org_id AND g.user_id = m.user_id AND g.course_id = s.course_id AND g.revoked_at IS NULL WHERE m.user_id = s.user_id AND m.left_at IS NULL AND ', Db::table( 'org_members' ), Db::table( 'grants' ) )->add( $orgs )->add( ' )' );
			}
			if ( array() === $parts ) {
				return $none;
			}
			$where = $where->add( SqlPart::of( ' AND ( ' )->add( SqlPart::join( ' OR ', $parts ) )->add( ' )' )->add( SqlPart::of( ' AND s.user_id <> %d', $grader_id ) ) );
		}
		$rows = Db::rows( SqlPart::of( 'SELECT s.* FROM %i s WHERE ', Db::table( 'submissions' ) )->add( $where )->add( SqlPart::of( ' ORDER BY s.submitted_at, s.id LIMIT %d OFFSET %d', $per_page + 1, $offset ) ) );
		return array(
			'items'    => array_map( static fn( array $row ): array => self::shape( $row, true ), array_slice( $rows, 0, $per_page ) ),
			'has_more' => count( $rows ) > $per_page,
		);
	}

	public function view( int $submission_id, int $viewer_id ): array {
		$row = $this->get_row( $submission_id );
		if ( null === $row ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$own = (int) $row['user_id'] === $viewer_id;
		if ( ! $own && ! $this->can_grade( $viewer_id, $row ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		return self::shape( $row, ! $own );
	}

	public function can_grade( int $grader_id, array $row ): bool {
		if ( $grader_id <= 0 ) {
			return false;
		}
		$stand_in = Attempt::from_row(
			array(
				'id'         => - (int) $row['id'],
				'user_id'    => (int) $row['user_id'],
				'item_id'    => (int) $row['item_id'],
				'unit_id'    => (int) $row['unit_id'],
				'course_id'  => (int) $row['course_id'],
				'cycle'      => (int) $row['cycle'],
				'attempt_no' => (int) $row['try_no'],
				'token'      => '',
				'lang'       => (string) $row['lang'],
				'status'     => AttemptStatus::NEEDS_REVIEW->value,
				'started_at' => (string) $row['started_at'],
				'result'     => 0,
			)
		);
		return Services::grade_access()->can_grade( $grader_id, $stand_in );
	}

	public function upload( int $submission_id, string $tmp, string $name, Actor $actor ): array {
		$row = $this->get_row( $submission_id );
		if ( null === $row ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$own = $actor->user_id > 0 && $actor->user_id === (int) $row['user_id'];
		if ( $own ) {
			if ( SubmissionStatus::DRAFT->value !== (int) $row['status'] ) {
				DomainError::raise( ErrorCode::ATTEMPT_CLOSED );
			}
		} elseif ( $actor->is_learner() || ! $this->can_grade( $actor->user_id, $row ) || SubmissionStatus::DRAFT->value === (int) $row['status'] ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$id = \RoosterLMS\Live\Lesson\ProtectedFiles::store_material( $tmp, $name, $actor->user_id, 'submissions' );
		try {
			$checked = self::check_files( array( $id ), $own ? $actor->user_id : 0, $own ? 0 : $actor->user_id );
		} catch ( DomainError $e ) {
			wp_delete_attachment( $id, true );
			throw $e;
		}
		return $checked[0];
	}

	public static function upload_extensions( bool $learner ): array {
		$site = array();
		foreach ( array_keys( get_allowed_mime_types() ) as $exts ) {
			foreach ( explode( '|', (string) $exts ) as $ext ) {
				$site[] = strtolower( $ext );
			}
		}
		if ( ! $learner ) {
			return array_values( array_unique( $site ) );
		}
		$out = array_map( 'strtolower', (array) Settings::get( 'assignment_file_types' ) );
		foreach ( array(
			'assignment_audio' => 'audio/',
			'assignment_video' => 'video/',
		) as $key => $prefix ) {
			if ( (bool) Settings::get( $key ) ) {
				foreach ( get_allowed_mime_types() as $exts => $mime ) {
					if ( str_starts_with( (string) $mime, $prefix ) ) {
						array_push( $out, ...explode( '|', (string) $exts ) );
					}
				}
			}
		}
		return array_values( array_intersect( array_unique( $out ), $site ) );
	}

	public static function check_files( array $files, int $owner, int $grader = 0, array $kept = array() ): array {
		$out  = array();
		$seen = array();
		$max  = (int) Settings::get( 'assignment_max_files' );
		$kept = array_flip( array_column( $kept, 'id' ) );
		foreach ( $files as $file ) {
			$id = (int) ( is_array( $file ) ? ( $file['id'] ?? 0 ) : $file );
			if ( $id <= 0 || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$post        = get_post( $id );
			if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'files' ) );
			}
			$mime = (string) get_post_mime_type( $id );
			$kind = str_starts_with( $mime, 'audio/' ) ? self::KIND_AUDIO : ( str_starts_with( $mime, 'video/' ) ? self::KIND_VIDEO : self::KIND_FILE );
			if ( $owner > 0 ) {
				$path = (string) get_attached_file( $id );
				$ext  = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
				$size = '' !== $path && file_exists( $path ) ? (int) filesize( $path ) : 0;
				$ok   = (int) $post->post_author === $owner && ( isset( $kept[ $id ] ) || SubmissionFiles::is_submission_file( $id ) );
				if ( self::KIND_FILE === $kind ) {
					$ok = $ok && in_array( $ext, (array) Settings::get( 'assignment_file_types' ), true ) && $size <= (int) Settings::get( 'assignment_max_file_mb' ) * MB_IN_BYTES;
				} else {
					$ok = $ok && (bool) Settings::get( self::KIND_AUDIO === $kind ? 'assignment_audio' : 'assignment_video' ) && $size <= (int) Settings::get( 'assignment_media_max_mb' ) * MB_IN_BYTES;
				}
				if ( ! $ok ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'files' ) );
				}
			} elseif ( $grader > 0 && ! isset( $kept[ $id ] ) && ! ( (int) $post->post_author === $grader && SubmissionFiles::is_submission_file( $id ) ) && ! \RoosterLMS\Domain\Users::can( $grader, 'edit_post', $id ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'files' ) );
			}
			$out[] = array(
				'id'   => $id,
				'kind' => $kind,
			);
		}
		if ( $owner > 0 && count( $out ) > $max ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'files' ) );
		}
		return $out;
	}

	public static function shape( array $row, bool $staff = false ): array {
		if ( array() === $row ) {
			return array();
		}
		$status = SubmissionStatus::tryFrom( (int) $row['status'] ) ?? SubmissionStatus::DRAFT;
		$out    = array(
			'id'           => (int) $row['id'],
			'item_id'      => (int) $row['item_id'],
			'course_id'    => (int) $row['course_id'],
			'try_no'       => (int) $row['try_no'],
			'status'       => $status->slug(),
			'body'         => (string) ( $row['body'] ?? '' ),
			'files'        => self::files_of( $row['files'] ?? null ),
			'feedback'     => (string) ( $row['feedback'] ?? '' ),
			'staff_files'  => self::files_of( $row['staff_files'] ?? null ),
			'score'        => null === ( $row['score'] ?? null ) ? null : (float) $row['score'],
			'started_at'   => (string) $row['started_at'],
			'deadline_at'  => $row['deadline_at'] ?? null,
			'submitted_at' => $row['submitted_at'] ?? null,
			'graded_at'    => $row['graded_at'] ?? null,
		);
		if ( $staff ) {
			$out['user_id'] = (int) $row['user_id'];
		}
		return $out;
	}

	public static function files_of( $json ): array {
		$list = is_string( $json ) ? json_decode( $json, true ) : null;
		$out  = array();
		foreach ( is_array( $list ) ? $list : array() as $file ) {
			if ( is_array( $file ) && (int) ( $file['id'] ?? 0 ) > 0 ) {
				$out[] = array(
					'id'   => (int) $file['id'],
					'kind' => (int) ( $file['kind'] ?? self::KIND_FILE ),
				);
			}
		}
		return $out;
	}

	public function get_row( int $id ): ?array {
		return $id > 0 ? Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'submissions' ), $id ) : null;
	}

	private function tries( int $user_id, int $item_id, int $cycle, bool $lock = false ): array {
		global $wpdb;
		return Db::rows( SqlPart::of( 'SELECT * FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d ORDER BY try_no', Db::table( 'submissions' ), $user_id, $item_id, $cycle )->add( ( $lock ? ' FOR UPDATE' : '' ) ) );
	}

	private function cycle( int $user_id, int $course_id ): int {
		$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $course_id ) )[ $course_id ] ?? null;
		if ( null === $enrolment || EnrolmentStatus::ACTIVE !== $enrolment->status ) {
			DomainError::raise( ErrorCode::NOT_ENROLLED, array( 'reason' => AccessReason::NOT_ENROLLED->value ) );
		}
		return max( 1, (int) $enrolment->cycle );
	}

	private function item( int $item_id ) {
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'reason' => AccessReason::ITEM_NOT_FOUND->value ) );
		}
		$this->unit( $item->unit_id );
		return $item;
	}

	private function unit( int $unit_id ) {
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		if ( null === $unit ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( UnitType::ASSIGNMENT !== $unit->type ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_an_assignment' ) );
		}
		return $unit;
	}
}
