<?php

namespace RoosterLMS\Assessment\Reports;

use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\AttemptRepository;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class QuizReports {

	public const MESSAGE_MAX = 1000;

	public const REPLY_MAX = 2000;

	public const DAILY_MAX = 10;

	private array $open = array();

	public function create( int $user_id, int $attempt_id, int $question_id, ReportReason $reason, string $message ): array {
		$attempt = Services::attempt_repo()->get( $attempt_id );
		if ( null === $attempt ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $user_id <= 0 || $user_id !== $attempt->user_id ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( AttemptStatus::OPEN === $attempt->status ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_submitted' ) );
		}
		if ( ! mb_check_encoding( $message, 'UTF-8' ) || mb_strlen( $message ) > self::MESSAGE_MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'too_long' ) );
		}
		$message = trim( sanitize_textarea_field( $message ) );
		$version = 0;
		if ( $question_id > 0 ) {
			$answer = Services::attempt_repo()->answers( $attempt->id )[ $question_id ] ?? null;
			if ( null === $answer ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unknown_question' ) );
			}
			$version = AttemptRepository::shown( $answer );
		}
		$question_id = max( 0, $question_id );
		$id          = Transaction::run(
			static function () use ( $attempt, $user_id, $question_id, $version, $reason, $message ): int {
			$now = Transaction::now();
				Services::people()->lock( $user_id );
				$since = gmdate( 'Y-m-d H:i:s', (int) strtotime( $now . ' UTC' ) - DAY_IN_SECONDS );
				$today = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND created_at >= %s', Db::table( 'quiz_reports' ), $user_id, $since );
				if ( $today >= self::DAILY_MAX ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'rate_limit' ) );
				}
				$open = Db::value( 'SELECT id FROM %i WHERE attempt_id = %d AND user_id = %d AND question_id = %d AND status = %d LIMIT 1 FOR UPDATE', Db::table( 'quiz_reports' ), $attempt->id, $user_id, $question_id, ReportStatus::OPEN->value );
				if ( null !== $open ) {
					DomainError::raise( ErrorCode::DUPLICATE, array( 'report_id' => (int) $open ) );
				}
				Db::query( 'INSERT INTO %i (attempt_id, unit_id, question_id, version_id, user_id, reason, message, status, replied_by, created_at, updated_at) VALUES (%d, %d, %d, %d, %d, %d, %s, %d, 0, %s, %s)', Db::table( 'quiz_reports' ), $attempt->id, $attempt->unit_id, $question_id, $version, $user_id, $reason->value, $message, ReportStatus::OPEN->value, $now, $now );
				$id = Db::insert_id();
				Transaction::after_commit(
					static function () use ( $id ): void {
						do_action( 'rooster_lms_quiz_report_created', $id );
					}
				);
				return $id;
			}
		);
		$this->open = array();
		return (array) $this->get( (int) $id );
	}

	public function get( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		return Db::row( 'SELECT * FROM %i WHERE id = %d /* outside-tx */', Db::table( 'quiz_reports' ), $id );
	}

	public function get_many( array $ids ): array {
		$ids = CourseRepository::ids( $ids );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id /* outside-tx */', array_merge( array( Db::table( 'quiz_reports' ) ), $ids ) ) as $row ) {
			$out[ (int) $row['id'] ] = $row;
		}
		return $out;
	}

	public function for_attempt( int $attempt_id, int $user_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE attempt_id = %d AND user_id = %d ORDER BY id /* outside-tx */', Db::table( 'quiz_reports' ), $attempt_id, $user_id ) as $row ) {
			$out[ (int) $row['question_id'] ] = $row;
		}
		return $out;
	}

	public function can_view( int $user_id, Attempt $a ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$scope = Services::grade_access()->scope_for( $user_id );
		if ( $scope->site ) {
			return true;
		}
		return $user_id !== $a->user_id && in_array( $a->course_id, $scope->course_ids, true );
	}

	public function scope_sql( int $user_id ): ?SqlPart {
		if ( $user_id <= 0 ) {
			return null;
		}
		$scope = Services::grade_access()->scope_for( $user_id );
		if ( $scope->site ) {
			return SqlPart::of( '' );
		}
		$courses = CourseRepository::ids( $scope->course_ids );
		if ( array() === $courses ) {
			return null;
		}
		global $wpdb;
		return SqlPart::of( 'a.course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') AND r.user_id <> %d', array_merge( $courses, array( $user_id ) ) );
	}

	public function visible( int $user_id ): bool {
		return null !== $this->scope_sql( $user_id );
	}

	public function open_count( int $user_id ): int {
		if ( isset( $this->open[ $user_id ] ) ) {
			return $this->open[ $user_id ];
		}
		$where = $this->scope_sql( $user_id );
		if ( null === $where ) {
			$this->open[ $user_id ] = 0;
			return 0;
		}
		global $wpdb;
		$sql                    = SqlPart::of( 'SELECT COUNT(*) FROM %i r JOIN %i a ON a.id = r.attempt_id WHERE r.status = %d', Db::table( 'quiz_reports' ), Db::table( 'attempts' ), ReportStatus::OPEN->value )->add( $where->is_empty() ? SqlPart::of( '' ) : SqlPart::of( ' AND ' )->add( $where ) )->add( ' /* outside-tx */' );
		$this->open[ $user_id ] = (int) Db::value( $sql );
		return $this->open[ $user_id ];
	}

	private function handled( ?array $row, Actor $actor ): Attempt {
		if ( null === $row ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$attempt = Services::attempt_repo()->get( (int) $row['attempt_id'] );
		if ( null === $attempt ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $actor->is_trusted() && ! $this->can_view( $actor->user_id, $attempt ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		return $attempt;
	}

	public function reply( int $id, string $reply, Actor $actor ): array {
		$row = $this->get( $id );
		$this->handled( $row, $actor );
		if ( ! mb_check_encoding( $reply, 'UTF-8' ) || mb_strlen( $reply ) > self::REPLY_MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'reply' ) );
		}
		$reply = trim( sanitize_textarea_field( $reply ) );
		if ( '' === $reply ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'reply' ) );
		}
		$this->answer( $id, $reply, $actor->user_id, true );
		return (array) $this->get( $id );
	}

	public function answer( int $id, string $reply, int $by, bool $notify ): void {
		$now = Clock::now();
		Db::query( 'UPDATE %i SET reply = %s, replied_by = %d, replied_at = %s, status = %d, updated_at = %s WHERE id = %d', Db::table( 'quiz_reports' ), $reply, $by, $now, ReportStatus::ANSWERED->value, $now, $id );
		$this->open = array();
		if ( ! $notify ) {
			return;
		}
		$send = static function () use ( $id ): void {
			do_action( 'rooster_lms_quiz_report_answered', $id );
		};
		if ( Transaction::in_transaction() ) {
			Transaction::after_commit( $send );
		} else {
			$send();
		}
	}

	public function set_status( int $id, ReportStatus $status, Actor $actor ): array {
		$row = $this->get( $id );
		$this->handled( $row, $actor );
		if ( ReportStatus::ANSWERED === $status ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'status' ) );
		}
		Db::query( 'UPDATE %i SET status = %d, updated_at = %s WHERE id = %d', Db::table( 'quiz_reports' ), $status->value, Clock::now(), $id );
		$this->open = array();
		return (array) $this->get( $id );
	}

	public function forget(): void {
		$this->open = array();
	}
}
