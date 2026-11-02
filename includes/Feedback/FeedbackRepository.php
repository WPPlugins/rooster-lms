<?php

namespace RoosterLMS\Feedback;

use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class FeedbackRepository {

	private array $forms = array();

	private array $by_id = array();

	private array $responses = array();

	private array $attempts = array();

	private FeedbackForm|null|false $quiz_end = false;

	public static function any(): bool {
		return false !== Settings::get( 'feedback_in_use' );
	}

	public function forms_for( int $org_id, int $course_id ): array {
		$org_id = max( 0, $org_id );
		$key    = $org_id . ':' . $course_id;
		if ( isset( $this->forms[ $key ] ) ) {
			return $this->forms[ $key ];
		}
		if ( $course_id <= 0 ) {
			return array();
		}
		$rows = Db::rows(
			'SELECT f.*, u.unit_type AS u_type, u.home_post_id AS u_home, u.state AS u_state, u.quiz_mode AS u_mode FROM %i f JOIN %i u ON u.id = f.unit_id AND u.state = %d AND u.unit_type = %d AND u.quiz_mode = %d WHERE f.state = %d AND (f.scope & %d) = 0 AND f.org_id IN (0, %d) AND f.course_id IN (0, %d) AND ( f.category_id = 0 OR EXISTS ( SELECT 1 FROM %i o JOIN %i k ON k.id = o.category_id AND k.state = 1 JOIN %i p ON p.descendant_id = o.category_id WHERE o.object_type = %d AND o.object_id = %d AND p.ancestor_id = f.category_id ) ) ORDER BY f.position, f.id',
			Db::table( 'feedback_forms' ),
			Db::table( 'units' ),
			ObjectState::ACTIVE->value,
			UnitType::QUIZ->value,
			QuizMode::SURVEY->value,
			FeedbackForm::ACTIVE,
			FeedbackScope::QUIZ_END,
			$org_id,
			$course_id,
			Db::table( 'category_objects' ),
			Db::table( 'categories' ),
			Db::table( 'category_paths' ),
			\RoosterLMS\Content\ObjectType::COURSE->value,
			$course_id
		);
		$list = array();
		foreach ( $rows as $row ) {
			$form                     = FeedbackForm::from_row( $row );
			$list[]                   = $form;
			$this->by_id[ $form->id ] = $form;
			Services::unit_repo()->remember( $form->unit_id, $row['u_type'], $row['u_home'], $row['u_state'], $row['u_mode'] );
		}
		$this->forms[ $key ] = $list;
		return $list;
	}

	public function form( int $id ): ?FeedbackForm {
		if ( $id <= 0 ) {
			return null;
		}
		if ( ! array_key_exists( $id, $this->by_id ) ) {
			$row                = Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'feedback_forms' ), $id );
			$this->by_id[ $id ] = null === $row ? null : FeedbackForm::from_row( $row );
		}
		return $this->by_id[ $id ];
	}

	public function all( bool $archived = false, int $limit = 500 ): array {
		global $wpdb;
		$sql = SqlPart::of( 'SELECT * FROM %i', Db::table( 'feedback_forms' ) );
		if ( ! $archived ) {
			$sql = $sql->add( SqlPart::of( ' WHERE state = %d', FeedbackForm::ACTIVE ) );
		}
		$out = array();
		foreach ( Db::rows( $sql->add( ' ORDER BY position, id' )->add( $limit > 0 ? SqlPart::of( ' LIMIT %d', $limit ) : SqlPart::of( '' ) ) ) as $row ) {
			$form                     = FeedbackForm::from_row( $row );
			$this->by_id[ $form->id ] = $form;
			$out[]                    = $form;
		}
		return $out;
	}

	public function for_unit( int $unit_id ): array {
		if ( $unit_id <= 0 ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE unit_id = %d ORDER BY state, position, id LIMIT %d', Db::table( 'feedback_forms' ), $unit_id, 500 ) as $row ) {
			$form                     = FeedbackForm::from_row( $row );
			$this->by_id[ $form->id ] = $form;
			$out[]                    = $form;
		}
		return $out;
	}

	public function responses_for( int $user_id, int $course_id, int $cycle ): array {
		$key = $user_id . ':' . $course_id . ':' . $cycle;
		if ( isset( $this->responses[ $key ] ) ) {
			return $this->responses[ $key ];
		}
		if ( $user_id <= 0 || $course_id < 0 ) {
			return array();
		}
		$rows = Db::rows(
			'SELECT r.id, r.form_id, r.unit_id, r.section_id, r.category_id, r.org_id, r.cohort_id, r.lang, r.submitted_at, r.updated_at, a.question_id, a.version_id, a.response FROM %i r LEFT JOIN %i a ON a.response_id = r.id WHERE r.user_id = %d AND r.course_id = %d AND r.cycle = %d AND r.attempt_id = 0 ORDER BY r.id, a.question_id',
			Db::table( 'feedback_responses' ),
			Db::table( 'feedback_answers' ),
			$user_id,
			$course_id,
			$cycle
		);
		$out  = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['id'];
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array(
					'id'           => $id,
					'form_id'      => (int) $row['form_id'],
					'unit_id'      => (int) $row['unit_id'],
					'section_id'   => (int) $row['section_id'],
					'category_id'  => (int) $row['category_id'],
					'org_id'       => (int) $row['org_id'],
					'cohort_id'    => (int) $row['cohort_id'],
					'lang'         => (string) $row['lang'],
					'submitted_at' => (string) $row['submitted_at'],
					'updated_at'   => (string) $row['updated_at'],
					'answers'      => array(),
				);
			}
			if ( null !== $row['question_id'] ) {
				$response = json_decode( (string) $row['response'], true );
				$out[ $id ]['answers'][ (int) $row['question_id'] ] = array(
					'version_id' => (int) $row['version_id'],
					'response'   => is_array( $response ) ? $response : array(),
				);
			}
		}
		$this->responses[ $key ] = array_values( $out );
		return $this->responses[ $key ];
	}

	public function quiz_end_form(): ?FeedbackForm {
		if ( false !== $this->quiz_end ) {
			return $this->quiz_end;
		}
		$row = Db::row( 'SELECT f.*, u.id AS u_id, u.unit_type AS u_type, u.home_post_id AS u_home, u.state AS u_state, u.quiz_mode AS u_mode FROM %i f LEFT JOIN %i u ON u.id = f.unit_id WHERE f.scope = %d ORDER BY f.state, f.id LIMIT 1', Db::table( 'feedback_forms' ), Db::table( 'units' ), FeedbackScope::QUIZ_END );
		if ( null === $row ) {
			$this->quiz_end = null;
			return null;
		}
		$form                     = FeedbackForm::from_row( $row );
		$this->by_id[ $form->id ] = $form;
		if ( null !== $row['u_id'] ) {
			Services::unit_repo()->remember( $form->unit_id, $row['u_type'], $row['u_home'], $row['u_state'], $row['u_mode'] );
		}
		$this->quiz_end = $form;
		return $form;
	}

	public function for_attempt( int $attempt_id ): array {
		if ( $attempt_id <= 0 ) {
			return array();
		}
		if ( isset( $this->attempts[ $attempt_id ] ) ) {
			return $this->attempts[ $attempt_id ];
		}
		$out = array();
		foreach ( Db::rows( 'SELECT r.id, r.form_id, r.unit_id, r.user_id, r.phase, r.lang, r.submitted_at, a.question_id, a.version_id, a.response FROM %i r LEFT JOIN %i a ON a.response_id = r.id WHERE r.attempt_id = %d ORDER BY r.phase, r.id, a.question_id', Db::table( 'feedback_responses' ), Db::table( 'feedback_answers' ), $attempt_id ) as $row ) {
			$id = (int) $row['id'];
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array(
					'id'           => $id,
					'form_id'      => (int) $row['form_id'],
					'unit_id'      => (int) $row['unit_id'],
					'user_id'      => (int) $row['user_id'],
					'phase'        => (int) $row['phase'],
					'lang'         => (string) $row['lang'],
					'submitted_at' => (string) $row['submitted_at'],
					'answers'      => array(),
				);
			}
			if ( null !== $row['question_id'] ) {
				$response = json_decode( (string) $row['response'], true );
				$out[ $id ]['answers'][ (int) $row['question_id'] ] = array(
					'version_id' => (int) $row['version_id'],
					'response'   => is_array( $response ) ? $response : array(),
				);
			}
		}
		$this->attempts[ $attempt_id ] = array_values( $out );
		return $this->attempts[ $attempt_id ];
	}

	public function for_categories( array $category_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $category_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE category_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY position, id', array_merge( array( Db::table( 'feedback_forms' ) ), $ids ) ) as $row ) {
			$form                        = FeedbackForm::from_row( $row );
			$out[ $form->category_id ][] = $form;
			$this->by_id[ $form->id ]    = $form;
		}
		return $out;
	}

	public function forget( ?int $user_id = null ): void {
		$this->attempts = array();
		if ( null === $user_id ) {
			$this->forms     = array();
			$this->by_id     = array();
			$this->responses = array();
			$this->quiz_end  = false;
			return;
		}
		foreach ( array_keys( $this->responses ) as $key ) {
			if ( str_starts_with( $key, $user_id . ':' ) ) {
				unset( $this->responses[ $key ] );
			}
		}
	}
}
