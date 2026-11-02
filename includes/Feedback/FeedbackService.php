<?php

namespace RoosterLMS\Feedback;

use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\QuestionKey;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\QuizView;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Domain\Uses;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Progress\ProgressRepository;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class FeedbackService {

	private array $completed = array();

	public function prompts( int $user_id, int $course_id ): array {
		if ( $user_id <= 0 || $course_id <= 0 || ! FeedbackRepository::any() ) {
			return array();
		}
		$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $course_id ) )[ $course_id ] ?? null;
		if ( null === $enrolment || EnrolmentStatus::ACTIVE !== $enrolment->status ) {
			return array();
		}
		$forms = Services::feedback_repo()->forms_for( self::org_of( $user_id, $course_id ), $course_id );
		if ( array() === $forms ) {
			return array();
		}
		$cycle    = $enrolment->cycle;
		$points   = $this->due_points( $user_id, $course_id, $cycle, $forms );
		$answered = array();
		foreach ( Services::feedback_repo()->responses_for( $user_id, $course_id, $cycle ) as $response ) {
			$answered[ $response['form_id'] . ':' . $response['section_id'] ] = $response['id'];
		}
		$out = array();
		foreach ( $points as $section_id ) {
			$scope = 0 === $section_id ? FeedbackScope::COURSE_END : FeedbackScope::CHAPTER;
			foreach ( $forms as $form ) {
				if ( ! $form->covers( $scope ) ) {
					continue;
				}
				$key   = $form->id . ':' . $section_id;
				$out[] = new FeedbackPrompt( $form, $course_id, $section_id, $answered[ $key ] ?? null );
				unset( $answered[ $key ] );
			}
		}
		foreach ( $answered as $key => $response_id ) {
			list( $form_id, $section_id ) = array_map( 'intval', explode( ':', (string) $key ) );
			foreach ( $forms as $form ) {
				if ( $form->id === $form_id ) {
					$out[] = new FeedbackPrompt( $form, $course_id, $section_id, (int) $response_id );
				}
			}
		}
		return array_merge( $out, $this->category_prompts( $user_id, $course_id, $forms ) );
	}

	private function category_prompts( int $user_id, int $course_id, array $forms ): array {
		$points = self::category_points( $course_id, $forms );
		if ( array() === $points ) {
			return array();
		}
		$answered = array();
		foreach ( Services::feedback_repo()->responses_for( $user_id, 0, 1 ) as $response ) {
			$answered[ $response['form_id'] . ':' . $response['category_id'] ] = $response['id'];
		}
		$done = $this->completed_categories( $user_id, array_map( static fn( array $p ): int => $p[0], $points ) );
		$out  = array();
		foreach ( $points as list( $category_id, $form ) ) {
			$response = $answered[ $form->id . ':' . $category_id ] ?? null;
			if ( null !== $response || ! empty( $done[ $category_id ] ) ) {
				$out[] = new FeedbackPrompt( $form, $course_id, 0, null === $response ? null : (int) $response, $category_id );
			}
		}
		return $out;
	}

	public static function category_points( int $course_id, array $forms ): array {
		$modules = array();
		$ends    = array();
		$parents = array();
		foreach ( $forms as $form ) {
			if ( $form->category_id <= 0 ) {
				continue;
			}
			if ( $form->covers( FeedbackScope::MODULE_END ) ) {
				$parents[] = $form;
			}
			if ( $form->covers( FeedbackScope::CATEGORY_END ) ) {
				$ends[] = array( $form->category_id, $form );
			}
		}
		if ( array() !== $parents ) {
			$filings = Services::category_repo()->filings( ObjectType::COURSE, array( $course_id ) )[ $course_id ] ?? array();
			$chains  = Services::category_repo()->ancestor_ids_many( $filings );
			foreach ( $parents as $form ) {
				$seen = array();
				foreach ( $chains as $chain ) {
					$at = array_search( $form->category_id, $chain, true );
					if ( false !== $at && isset( $chain[ $at + 1 ] ) && ! isset( $seen[ $chain[ $at + 1 ] ] ) ) {
						$seen[ $chain[ $at + 1 ] ] = true;
						$modules[]                 = array( (int) $chain[ $at + 1 ], $form );
					}
				}
			}
		}
		return array_merge( $modules, $ends );
	}

	public function completed_categories( int $user_id, array $category_ids, bool $lock = false ): array {
		$ids  = array_values( array_unique( array_filter( array_map( 'intval', $category_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$miss = array_values( array_filter( $ids, fn( int $id ): bool => ! isset( $this->completed[ $user_id . ':' . $id ] ) ) );
		if ( array() !== $miss && $user_id > 0 ) {
			foreach ( $miss as $id ) {
				$this->completed[ $user_id . ':' . $id ] = false;
			}
			$rows = Db::rows(
				SqlPart::of(
					'SELECT p.ancestor_id, COUNT(DISTINCT c.id) AS courses, COUNT(DISTINCT CASE WHEN pr.status = %d THEN c.id END) AS done FROM %i p JOIN %i k ON k.id = p.descendant_id AND k.state = 1 JOIN %i o ON o.category_id = p.descendant_id AND o.object_type = %d JOIN %i c ON c.id = o.object_id AND c.state = %d LEFT JOIN %i e ON e.user_id = %d AND e.course_id = c.id LEFT JOIN %i pr ON pr.user_id = e.user_id AND pr.course_id = c.id AND pr.cycle = e.cycle WHERE p.ancestor_id IN (',
					ProgressStatus::COMPLETED->value,
					Db::table( 'category_paths' ),
					Db::table( 'categories' ),
					Db::table( 'category_objects' ),
					ObjectType::COURSE->value,
					Db::table( 'courses' ),
					\RoosterLMS\Content\ObjectState::ACTIVE->value,
					Db::table( 'enrolments' ),
					$user_id,
					Db::table( 'progress' )
				)->add( SqlPart::in_list( $miss ) )->add( ') GROUP BY p.ancestor_id' )->add( $lock ? ' LOCK IN SHARE MODE' : ' /* outside-tx */' )
			);
			foreach ( $rows as $row ) {
				$this->completed[ $user_id . ':' . (int) $row['ancestor_id'] ] = (int) $row['courses'] > 0 && (int) $row['done'] === (int) $row['courses'];
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			$out[ $id ] = $this->completed[ $user_id . ':' . $id ] ?? false;
		}
		return $out;
	}

	public function response_of( int $user_id, int $course_id, int $form_id, int $section_id, int $category_id = 0 ): ?array {
		$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $course_id ) )[ $course_id ] ?? null;
		if ( null === $enrolment ) {
			return null;
		}
		$responses = $category_id > 0 ? Services::feedback_repo()->responses_for( $user_id, 0, 1 ) : Services::feedback_repo()->responses_for( $user_id, $course_id, $enrolment->cycle );
		foreach ( $responses as $response ) {
			if ( $response['form_id'] !== $form_id || $response['section_id'] !== $section_id || $response['category_id'] !== $category_id ) {
				continue;
			}
			$uuids = array();
			foreach ( Services::quiz_repo()->questions( $response['unit_id'], false ) as $q ) {
				$uuids[ $q['id'] ] = $q['uuid'];
			}
			$values = array();
			foreach ( $response['answers'] as $question_id => $answer ) {
				if ( isset( $uuids[ $question_id ] ) ) {
					$values[ $uuids[ $question_id ] ] = $answer['response'];
				}
			}
			return array(
				'id'           => $response['id'],
				'submitted_at' => $response['submitted_at'],
				'updated_at'   => $response['updated_at'],
				'lang'         => $response['lang'],
				'values'       => $values,
			);
		}
		return null;
	}

	public function view( int $form_id, string $lang ): QuizView {
		$form = Services::feedback_repo()->form( $form_id );
		if ( null === $form || ! $form->is_active() ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$lang = Language::normalize( '' !== $lang ? $lang : Switcher::current() );
		return Services::quiz_repo()->view( $form->unit_id, $lang, 'feedback|' . $form->id );
	}

	public function submit( int $user_id, int $course_id, int $section_id, int $form_id, array $answers, string $lang, Actor $actor, int $category_id = 0 ): int {
		if ( ! $actor->is_learner() || $actor->user_id !== $user_id || $user_id <= 0 ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( $section_id < 0 || $course_id <= 0 || ( $category_id > 0 && 0 !== $section_id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'section' ) );
		}
		if ( $category_id > 0 ) {
			return $this->submit_category( $user_id, $course_id, $category_id, $form_id, $answers, $lang, $actor );
		}
		$org_id = self::org_of( $user_id, $course_id );
		$form   = null;
		foreach ( Services::feedback_repo()->forms_for( $org_id, $course_id ) as $candidate ) {
			if ( $candidate->id === $form_id ) {
				$form = $candidate;
				break;
			}
		}
		if ( null === $form ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $form->covers( 0 === $section_id ? FeedbackScope::COURSE_END : FeedbackScope::CHAPTER ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'scope' ) );
		}
		$lang      = Language::normalize( '' !== $lang ? $lang : Switcher::current() );
		$pinned    = $this->pinned( $form->unit_id );
		$responses = self::validated( $pinned, $answers );
		$hidden    = 0 === $section_id ? array() : array_flip( Services::programme_gate()->hidden_items( $user_id, $course_id ) );
		$id        = Transaction::run(
			static function () use ( $user_id, $course_id, $section_id, $form, $org_id, $lang, $pinned, $responses, $hidden, $actor ): int {
				global $wpdb;
				$state = Db::value( 'SELECT state FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'feedback_forms' ), $form->id );
				if ( null === $state || FeedbackForm::ACTIVE !== (int) $state ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$now = Transaction::now();
				Services::people()->lock( $user_id );
				$facts = self::facts_locked( $user_id, $course_id, $section_id, $org_id );
				if ( null === $facts ) {
					DomainError::raise( ErrorCode::NOT_ENROLLED, array( 'reason' => 'not_enrolled' ) );
				}
				$due = 0 === $section_id ? $facts['completed'] : self::chapter_done( $facts['items'], $facts['statuses'], $facts['flags'], $hidden );
				if ( ! $due ) {
					DomainError::raise( ErrorCode::LOCKED, array( 'reason' => 'not_due' ) );
				}
				$existing = Db::row( 'SELECT id FROM %i WHERE form_id = %d AND user_id = %d AND course_id = %d AND section_id = %d AND cycle = %d FOR UPDATE', Db::table( 'feedback_responses' ), $form->id, $user_id, $course_id, $section_id, $facts['cycle'] );
				if ( null !== $existing ) {
					if ( ! $form->editable || $facts['completed'] ) {
						DomainError::raise( ErrorCode::DUPLICATE );
					}
					$response_id = (int) $existing['id'];
					Db::query( 'UPDATE %i SET lang = %s, updated_at = %s WHERE id = %d', Db::table( 'feedback_responses' ), $lang, $now, $response_id );
					Db::query( 'DELETE FROM %i WHERE response_id = %d', Db::table( 'feedback_answers' ), $response_id );
				} else {
					Db::query(

							'INSERT INTO %i (form_id, unit_id, user_id, org_id, cohort_id, course_id, section_id, cycle, lang, submitted_at, updated_at) VALUES (%d, %d, %d, %d, %d, %d, %d, %d, %s, %s, %s)',
							Db::table( 'feedback_responses' ),
							$form->id,
							$form->unit_id,
							$user_id,
							$facts['org_id'],
							$facts['cohort_id'],
							$course_id,
							$section_id,
							$facts['cycle'],
							$lang,
							$now,
							$now

					);
					$response_id = Db::insert_id();
				}
				$values = array();
				foreach ( $responses as $question_id => $response ) {
					$rating   = QuestionType::RATING === $pinned[ $question_id ]['key']->type && isset( $response['r'] ) ? (int) $response['r'] : null;
					$values[] = SqlPart::of( '(%d, %d, %d, %s, ', $response_id, $question_id, $pinned[ $question_id ]['version_id'], (string) wp_json_encode( $response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) )->add( null === $rating ? SqlPart::of( 'NULL)' ) : SqlPart::of( '%d)', $rating ) );
				}
				Db::query( SqlPart::of( 'INSERT INTO %i (response_id, question_id, version_id, response, rating) VALUES ', Db::table( 'feedback_answers' ) )->add( SqlPart::join( ', ', $values ) ) );
				( new EventWriter() )->record( new Event( Verb::FEEDBACK_SUBMITTED, $actor, $user_id, $course_id, 0, $facts['org_id'], $facts['cycle'], (float) $section_id, $response_id ) );
				$form_id = $form->id;
				Transaction::after_commit(
					static function () use ( $response_id, $user_id, $course_id, $section_id, $form_id ): void {
						do_action( 'rooster_lms_feedback_submitted', $response_id, $user_id, $course_id, $section_id, $form_id, 0, 0 );
					}
				);
				return $response_id;
			}
		);
		Services::feedback_repo()->forget( $user_id );
		return (int) $id;
	}

	private function submit_category( int $user_id, int $course_id, int $category_id, int $form_id, array $answers, string $lang, Actor $actor ): int {
		$org_id = self::org_of( $user_id, $course_id );
		$form   = null;
		foreach ( self::category_points( $course_id, Services::feedback_repo()->forms_for( $org_id, $course_id ) ) as list( $point, $candidate ) ) {
			if ( $candidate->id === $form_id && $point === $category_id ) {
				$form = $candidate;
				break;
			}
		}
		if ( null === $form ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$lang      = Language::normalize( '' !== $lang ? $lang : Switcher::current() );
		$pinned    = $this->pinned( $form->unit_id );
		$responses = self::validated( $pinned, $answers );
		$id        = Transaction::run(
			function () use ( $user_id, $course_id, $category_id, $form, $org_id, $lang, $pinned, $responses, $actor ): int {
				global $wpdb;
				$state = Db::value( 'SELECT state FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'feedback_forms' ), $form->id );
				if ( null === $state || FeedbackForm::ACTIVE !== (int) $state ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$now = Transaction::now();
				Services::people()->lock( $user_id );
				$facts = self::facts_locked( $user_id, $course_id, 0, $org_id );
				if ( null === $facts ) {
					DomainError::raise( ErrorCode::NOT_ENROLLED, array( 'reason' => 'not_enrolled' ) );
				}
				unset( $this->completed[ $user_id . ':' . $category_id ] );
				if ( empty( $this->completed_categories( $user_id, array( $category_id ), true )[ $category_id ] ) ) {
					DomainError::raise( ErrorCode::LOCKED, array( 'reason' => 'not_due' ) );
				}
				if ( null !== Db::row( 'SELECT id FROM %i WHERE form_id = %d AND user_id = %d AND course_id = 0 AND section_id = 0 AND cycle = 1 AND category_id = %d FOR UPDATE', Db::table( 'feedback_responses' ), $form->id, $user_id, $category_id ) ) {
					DomainError::raise( ErrorCode::DUPLICATE );
				}
				Db::query(

						'INSERT INTO %i (form_id, unit_id, user_id, org_id, cohort_id, course_id, section_id, cycle, category_id, lang, submitted_at, updated_at) VALUES (%d, %d, %d, %d, %d, 0, 0, 1, %d, %s, %s, %s)',
						Db::table( 'feedback_responses' ),
						$form->id,
						$form->unit_id,
						$user_id,
						$facts['org_id'],
						$facts['cohort_id'],
						$category_id,
						$lang,
						$now,
						$now

				);
				$response_id = Db::insert_id();
				$values      = array();
				foreach ( $responses as $question_id => $response ) {
					$rating   = QuestionType::RATING === $pinned[ $question_id ]['key']->type && isset( $response['r'] ) ? (int) $response['r'] : null;
					$values[] = SqlPart::of( '(%d, %d, %d, %s, ', $response_id, $question_id, $pinned[ $question_id ]['version_id'], (string) wp_json_encode( $response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) )->add( null === $rating ? SqlPart::of( 'NULL)' ) : SqlPart::of( '%d)', $rating ) );
				}
				Db::query( SqlPart::of( 'INSERT INTO %i (response_id, question_id, version_id, response, rating) VALUES ', Db::table( 'feedback_answers' ) )->add( SqlPart::join( ', ', $values ) ) );
				( new EventWriter() )->record( new Event( Verb::FEEDBACK_SUBMITTED, $actor, $user_id, $course_id, 0, $facts['org_id'], $facts['cycle'], 0.0, $response_id ) );
				$form_id = $form->id;
				Transaction::after_commit(
					static function () use ( $response_id, $user_id, $form_id, $category_id ): void {
						do_action( 'rooster_lms_feedback_submitted', $response_id, $user_id, 0, 0, $form_id, $category_id, 0 );
					}
				);
				return $response_id;
			}
		);
		Services::feedback_repo()->forget( $user_id );
		return (int) $id;
	}

	public function submit_attempt( int $attempt_id, string $phase, array $values, Actor $actor ): int {
		$phase_id = SelfAssessmentForm::PHASES[ $phase ] ?? 0;
		if ( 0 === $phase_id ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'phase' ) );
		}
		$attempt = $attempt_id > 0 ? Services::attempt_repo()->get( $attempt_id ) : null;
		if ( null === $attempt ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $actor->is_learner() || $actor->user_id !== $attempt->user_id || $attempt->user_id <= 0 ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( QuizMode::SURVEY === $attempt->mode ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'survey' ) );
		}
		$finished = in_array( $attempt->status, array( AttemptStatus::SUBMITTED, AttemptStatus::GRADED, AttemptStatus::NEEDS_REVIEW ), true );
		if ( AttemptStatus::ABANDONED === $attempt->status || ( SelfAssessmentForm::PHASE_AFTER === $phase_id && ! $finished ) ) {
			DomainError::raise( ErrorCode::LOCKED, array( 'reason' => 'not_finished' ) );
		}
		if ( SelfAssessmentForm::PHASE_AFTER === $phase_id && $attempt->withheld() ) {
			DomainError::raise( ErrorCode::LOCKED, array( 'reason' => 'withheld' ) );
		}
		$given = self::self_values( $values, $phase_id );
		$form  = SelfAssessmentForm::ensure();
		$unit  = Services::unit_repo()->get_many( array( $form->unit_id ) )[ $form->unit_id ] ?? null;
		if ( ! $form->is_active() || null === $unit || UnitType::QUIZ !== $unit->type || QuizMode::SURVEY->value !== $unit->quiz_mode || ! $unit->is_active() ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$facts   = Db::row( 'SELECT (SELECT COUNT(*) FROM %i aa WHERE aa.attempt_id = %d) AS total, (SELECT i.section_id FROM %i i WHERE i.id = %d) AS section_id /* outside-tx */', Db::table( 'attempt_answers' ), $attempt->id, Db::table( 'items' ), $attempt->item_id );
		$total   = (int) ( $facts['total'] ?? 0 );
		$section = (int) ( $facts['section_id'] ?? 0 );
		$pinned  = $this->pinned( $form->unit_id );
		$answers = self::self_answers( $pinned, $given, $total );
		if ( array() === $answers ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'no_questions' ) );
		}
		$lang = Language::normalize( Switcher::current() );
		$id   = Transaction::run(
			static function () use ( $attempt, $phase_id, $form, $section, $answers, $lang, $actor ): int {
				$state = Db::value( 'SELECT state FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'feedback_forms' ), $form->id );
				if ( null === $state || FeedbackForm::ACTIVE !== (int) $state ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$now = Transaction::now();
				Services::people()->lock( $attempt->user_id );
				if ( null !== Db::row( 'SELECT id FROM %i WHERE attempt_id = %d AND phase = %d FOR UPDATE', Db::table( 'feedback_responses' ), $attempt->id, $phase_id ) ) {
					DomainError::raise( ErrorCode::DUPLICATE );
				}
				Db::query(
					'INSERT INTO %i (form_id, unit_id, user_id, org_id, cohort_id, course_id, section_id, cycle, category_id, attempt_id, phase, lang, submitted_at, updated_at) VALUES (%d, %d, %d, %d, %d, %d, %d, %d, 0, %d, %d, %s, %s, %s)',
					Db::table( 'feedback_responses' ),
					$form->id,
					$form->unit_id,
					$attempt->user_id,
					$attempt->org_id,
					$attempt->cohort_id,
					$attempt->course_id,
					$section,
					$attempt->cycle,
					$attempt->id,
					$phase_id,
					$lang,
					$now,
					$now
				);
				$response_id = Db::insert_id();
				$rows        = array();
				foreach ( $answers as $question_id => $answer ) {
					$rows[] = SqlPart::of( '(%d, %d, %d, %s, %d)', $response_id, $question_id, $answer['version_id'], (string) wp_json_encode( $answer['response'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), $answer['response']['r'] );
				}
				Db::query( SqlPart::of( 'INSERT INTO %i (response_id, question_id, version_id, response, rating) VALUES ', Db::table( 'feedback_answers' ) )->add( SqlPart::join( ', ', $rows ) ) );
				( new EventWriter() )->record( new Event( Verb::FEEDBACK_SUBMITTED, $actor, $attempt->user_id, $attempt->course_id, 0, $attempt->org_id, $attempt->cycle, (float) $section, $response_id ) );
				$user_id    = $attempt->user_id;
				$course_id  = $attempt->course_id;
				$form_id    = $form->id;
				$attempt_id = $attempt->id;
				Transaction::after_commit(
					static function () use ( $response_id, $user_id, $course_id, $section, $form_id, $attempt_id ): void {
						do_action( 'rooster_lms_feedback_submitted', $response_id, $user_id, $course_id, $section, $form_id, 0, $attempt_id );
					}
				);
				return $response_id;
			}
		);
		Services::feedback_repo()->forget( $attempt->user_id );
		return (int) $id;
	}

	public function attempt_answers( int $attempt_id ): array {
		$out = array();
		foreach ( Services::feedback_repo()->for_attempt( $attempt_id ) as $response ) {
			$slug = SelfAssessmentForm::slug_of( $response['phase'] );
			if ( '' === $slug ) {
				continue;
			}
			$uuids = array();
			foreach ( Services::quiz_repo()->questions( $response['unit_id'], false ) as $q ) {
				$uuids[ $q['id'] ] = $q['uuid'];
			}
			$out[ $slug ] = array();
			foreach ( $response['answers'] as $question_id => $answer ) {
				$key = SelfAssessmentForm::key_of( (string) ( $uuids[ $question_id ] ?? '' ) );
				if ( '' === $key ) {
					continue;
				}
				$stored               = $answer['response'];
				$out[ $slug ][ $key ] = (int) ( SelfAssessmentForm::PREDICTED === $key && isset( $stored['n'] ) ? $stored['n'] : ( $stored['r'] ?? 0 ) );
			}
		}
		return $out;
	}

	public function delete_for_attempts( array $attempt_ids ): int {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $attempt_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return 0;
		}
		$gone = (int) Transaction::run(
			static function () use ( $ids ): int {
				$deleted = 0;
				foreach ( array_chunk( $ids, 500 ) as $chunk ) {
					$responses = array_map( 'intval', Db::col( SqlPart::of( 'SELECT id FROM %i WHERE attempt_id IN (', Db::table( 'feedback_responses' ) )->add( SqlPart::in_list( $chunk ) )->add( ') ORDER BY id FOR UPDATE' ) ) );
					if ( array() === $responses ) {
						continue;
					}
					Db::query( SqlPart::of( 'DELETE FROM %i WHERE response_id IN (', Db::table( 'feedback_answers' ) )->add( SqlPart::in_list( $responses ) )->add( ')' ) );
					$deleted += (int) Db::query( SqlPart::of( 'DELETE FROM %i WHERE id IN (', Db::table( 'feedback_responses' ) )->add( SqlPart::in_list( $responses ) )->add( ')' ) );
				}
				return $deleted;
			}
		);
		Services::feedback_repo()->forget();
		return $gone;
	}

	private static function self_values( array $values, int $phase_id ): array {
		if ( array() === $values ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'empty' ) );
		}
		$out = array();
		foreach ( $values as $key => $value ) {
			$key = (string) $key;
			if ( ( SelfAssessmentForm::KEYS[ $key ][0] ?? 0 ) !== $phase_id ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'key',
						'key'    => $key,
					)
				);
			}
			if ( is_string( $value ) && 1 === preg_match( '/^\d{1,4}$/', trim( $value ) ) ) {
				$value = (int) trim( $value );
			}
			if ( ! is_int( $value ) ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'value',
						'key'    => $key,
					)
				);
			}
			$out[ $key ] = $value;
		}
		return $out;
	}

	private static function self_answers( array $pinned, array $given, int $total ): array {
		$by_uuid = array();
		foreach ( $pinned as $question_id => $p ) {
			if ( QuestionType::RATING === $p['key']->type ) {
				$by_uuid[ $p['uuid'] ] = (int) $question_id;
			}
		}
		$out = array();
		foreach ( $given as $key => $value ) {
			$question_id = $by_uuid[ SelfAssessmentForm::KEYS[ $key ][1] ] ?? 0;
			if ( $question_id <= 0 ) {
				continue;
			}
			$scale = QuestionKey::scale( $pinned[ $question_id ]['key']->scale );
			if ( SelfAssessmentForm::PREDICTED === $key ) {
				if ( $total <= 0 || $value < 0 || $value > $total ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason' => 'range',
							'key'    => $key,
						)
					);
				}
				$response = array(
					'r'  => $scale['min'] + (int) round( ( $scale['max'] - $scale['min'] ) * $value / $total ),
					'n'  => $value,
					'of' => $total,
				);
			} else {
				if ( $value < $scale['min'] || $value > $scale['max'] ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason' => 'range',
							'key'    => $key,
						)
					);
				}
				$response = array( 'r' => $value );
			}
			$out[ $question_id ] = array(
				'version_id' => (int) $pinned[ $question_id ]['version_id'],
				'response'   => $response,
			);
		}
		return $out;
	}

	public function survey_view( int $unit_id, string $lang ): QuizView {
		self::assert_survey( $unit_id );
		$lang = Language::normalize( '' !== $lang ? $lang : Switcher::current() );
		return Services::quiz_repo()->view( $unit_id, $lang, 'survey|' . $unit_id );
	}

	public function survey_answers( int $unit_id, array $answers ): array {
		self::assert_survey( $unit_id );
		$pinned = $this->pinned( $unit_id );
		$out    = array();
		foreach ( self::validated( $pinned, $answers ) as $question_id => $response ) {
			$out[ $pinned[ $question_id ]['uuid'] ] = array(
				'question_id' => (int) $question_id,
				'version_id'  => (int) $pinned[ $question_id ]['version_id'],
				'response'    => $response,
			);
		}
		return $out;
	}

	private static function assert_survey( int $unit_id ): void {
		$unit = $unit_id > 0 ? ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null ) : null;
		if ( null === $unit || UnitType::QUIZ !== $unit->type || QuizMode::SURVEY->value !== $unit->quiz_mode || ! $unit->is_active() ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
	}

	private static function validated( array $pinned, array $answers ): array {
		if ( array() === $pinned ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'no_questions' ) );
		}
		$responses = array_filter( Services::response_validator()->responses( $answers, $pinned ), static fn( array $r ): bool => array() !== $r );
		foreach ( $pinned as $question_id => $p ) {
			if ( $p['required'] && ! isset( $responses[ $question_id ] ) ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason'   => 'required',
						'question' => $p['uuid'],
					)
				);
			}
		}
		if ( array() === $responses ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'empty' ) );
		}
		return $responses;
	}

	public function set_form( FeedbackForm $f, Actor $actor ): FeedbackForm {
		if ( ! $actor->is_trusted() && ( $actor->user_id <= 0 || ! Users::can( $actor->user_id, 'rooster_lms_manage_settings' ) ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$stored = $f->id > 0 ? Services::feedback_repo()->form( $f->id ) : null;
		if ( null !== $stored && $stored->is_quiz_end() ) {
			return $this->set_quiz_end_form( new FeedbackForm( $f->id, $stored->unit_id, 0, 0, FeedbackScope::QUIZ_END, $f->privacy, $f->editable, $f->position, $f->state ) );
		}
		if ( $f->scope < 1 || $f->scope > FeedbackScope::EVERY || ( 0 !== ( $f->scope & FeedbackScope::CATEGORY_POINTS ) && $f->category_id <= 0 ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'scope' ) );
		}
		if ( $f->category_id < 0 || ( $f->category_id > 0 && ( $f->course_id > 0 || \RoosterLMS\Categories\CategoryTaxonomy::COURSE !== Services::category_repo()->get( $f->category_id )?->taxonomy ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'category' ) );
		}
		if ( $f->position < 0 || $f->position > 65535 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'position' ) );
		}
		if ( FeedbackForm::ACTIVE !== $f->state && FeedbackForm::ARCHIVED !== $f->state ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'state' ) );
		}
		$unit = Services::unit_repo()->get_many( array( $f->unit_id ) )[ $f->unit_id ] ?? null;
		if ( null === $unit || UnitType::QUIZ !== $unit->type || QuizMode::SURVEY->value !== $unit->quiz_mode ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_a_survey' ) );
		}
		if ( $f->org_id < 0 || ( $f->org_id > 0 && null === Services::org_repo()->get( $f->org_id ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'org' ) );
		}
		if ( $f->course_id < 0 || ( $f->course_id > 0 && null === Services::course_repo()->get( $f->course_id ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'course' ) );
		}
		$id = Transaction::run(
			static function () use ( $f, $actor ): int {
			$now = Transaction::now();
				if ( $f->id <= 0 ) {
					Db::query(

							'INSERT INTO %i (unit_id, org_id, course_id, category_id, scope, privacy, editable, position, state, created_by, created_at, updated_at) VALUES (%d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %s, %s)',
							Db::table( 'feedback_forms' ),
							$f->unit_id,
							$f->org_id,
							$f->course_id,
							$f->category_id,
							$f->scope,
							$f->privacy->value,
							$f->editable ? 1 : 0,
							$f->position,
							$f->state,
							$actor->user_id,
							$now,
							$now

					);
					return Db::insert_id();
				}
				$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'feedback_forms' ), $f->id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$old      = FeedbackForm::from_row( $row );
				$disclose = FeedbackPrivacy::CONFIDENTIAL === $old->privacy && FeedbackPrivacy::ATTRIBUTED === $f->privacy;
				if ( $old->unit_id !== $f->unit_id || $disclose ) {
					$answered = null !== Db::value( 'SELECT id FROM %i WHERE form_id = %d LIMIT 1 FOR UPDATE', Db::table( 'feedback_responses' ), $f->id );
					if ( $answered ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => $disclose ? 'privacy_locked' : 'unit_locked' ) );
					}
				}
				Db::query(

						'UPDATE %i SET unit_id = %d, org_id = %d, course_id = %d, category_id = %d, scope = %d, privacy = %d, editable = %d, position = %d, state = %d, updated_at = %s WHERE id = %d',
						Db::table( 'feedback_forms' ),
						$f->unit_id,
						$f->org_id,
						$f->course_id,
						$f->category_id,
						$f->scope,
						$f->privacy->value,
						$f->editable ? 1 : 0,
						$f->position,
						$f->state,
						$now,
						$f->id

				);
				return $f->id;
			}
		);
		Services::feedback_repo()->forget();
		if ( false === Settings::get( 'feedback_in_use' ) ) {
			Settings::update( array( 'feedback_in_use' => true ) );
		}
		return new FeedbackForm( (int) $id, $f->unit_id, $f->org_id, $f->course_id, $f->scope, $f->privacy, $f->editable, $f->position, $f->state, $f->category_id );
	}

	private function set_quiz_end_form( FeedbackForm $f ): FeedbackForm {
		if ( $f->position < 0 || $f->position > 65535 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'position' ) );
		}
		if ( FeedbackForm::ACTIVE !== $f->state && FeedbackForm::ARCHIVED !== $f->state ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'state' ) );
		}
		Transaction::run(
			static function () use ( $f ): void {
				$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'feedback_forms' ), $f->id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$old = FeedbackForm::from_row( $row );
				if ( FeedbackPrivacy::CONFIDENTIAL === $old->privacy && FeedbackPrivacy::ATTRIBUTED === $f->privacy && null !== Db::value( 'SELECT id FROM %i WHERE form_id = %d LIMIT 1 FOR UPDATE', Db::table( 'feedback_responses' ), $f->id ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'privacy_locked' ) );
				}
				Db::query( 'UPDATE %i SET privacy = %d, editable = %d, position = %d, state = %d, updated_at = %s WHERE id = %d', Db::table( 'feedback_forms' ), $f->privacy->value, $f->editable ? 1 : 0, $f->position, $f->state, Transaction::now(), $f->id );
			}
		);
		Services::feedback_repo()->forget();
		return $f;
	}

	public function archive_form( int $id, Actor $actor ): FeedbackForm {
		return $this->form_state( $id, FeedbackForm::ARCHIVED, $actor );
	}

	public function restore_form( int $id, Actor $actor ): FeedbackForm {
		return $this->form_state( $id, FeedbackForm::ACTIVE, $actor );
	}

	public function delete_form( int $id, Actor $actor ): void {
		self::authorize_forms( $actor );
		if ( $id <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Transaction::run(
			static function () use ( $id ): void {
			$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'feedback_forms' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$form      = FeedbackForm::from_row( $row );
				$responses = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE form_id = %d LOCK IN SHARE MODE', Db::table( 'feedback_responses' ), $id );
				Uses::refuse(
					self::form_name( $form ),
					Uses::of(
						Uses::FEEDBACK_FORM,
						$id,
						array(
							/* translators: %s: number of feedback responses. */
							Uses::line( sprintf( _n( 'answered in %s response', 'answered in %s responses', $responses, 'rooster-lms' ), number_format_i18n( $responses ) ), $responses ),
						)
					)
				);
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'feedback_forms' ), $id );
				Uses::deleted( Uses::FEEDBACK_FORM, $id );
			}
		);
		Services::feedback_repo()->forget();
	}

	public static function form_name( FeedbackForm $form ): string {
		$title = (string) ( Services::posts()->titles( ObjectType::UNIT, array( $form->unit_id ), Names::display_language() )[ $form->unit_id ]['title'] ?? '' );
		return '' !== $title ? $title : '#' . $form->id;
	}

	private function form_state( int $id, int $state, Actor $actor ): FeedbackForm {
		self::authorize_forms( $actor );
		if ( $id <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$form = Transaction::run(
			static function () use ( $id, $state ): FeedbackForm {
			$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'feedback_forms' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$old = FeedbackForm::from_row( $row );
				if ( $old->state !== $state ) {
					Db::query( 'UPDATE %i SET state = %d, updated_at = %s WHERE id = %d', Db::table( 'feedback_forms' ), $state, Transaction::now(), $id );
				}
				return new FeedbackForm( $old->id, $old->unit_id, $old->org_id, $old->course_id, $old->scope, $old->privacy, $old->editable, $old->position, $state );
			}
		);
		Services::feedback_repo()->forget();
		return $form;
	}

	private static function authorize_forms( Actor $actor ): void {
		if ( ! $actor->is_trusted() && ( $actor->user_id <= 0 || ! Users::can( $actor->user_id, 'rooster_lms_manage_settings' ) ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	public static function chapter_done( array $items, array $statuses, array $flags, array $hidden ): bool {
		$any = false;
		foreach ( $items as $item ) {
			list( $item_id, $required ) = $item;
			if ( ! $required || isset( $hidden[ $item_id ] ) ) {
				continue;
			}
			$any    = true;
			$status = $statuses[ $item_id ] ?? null;
			$done   = $status instanceof ProgressStatus ? ProgressStatus::COMPLETED === $status : ProgressStatus::COMPLETED->value === (int) $status;
			if ( ! $done && ( ( $flags[ $item_id ] ?? 0 ) & ProgressRepository::AWAITING_RESULTS ) === 0 ) {
				return false;
			}
		}
		return $any;
	}

	private function due_points( int $user_id, int $course_id, int $cycle, array $forms ): array {
		$chapters = false;
		$end      = false;
		foreach ( $forms as $form ) {
			$chapters = $chapters || $form->covers( FeedbackScope::CHAPTER );
			$end      = $end || $form->covers( FeedbackScope::COURSE_END );
		}
		$points = array();
		if ( $chapters ) {
			$outline = Services::curriculum_repo()->outline( $course_id );
			if ( array() !== $outline->sections ) {
				$statuses = Services::progress_repo()->item_statuses( $user_id, $course_id, $cycle );
				$flags    = Services::progress_repo()->item_flags( $user_id, $course_id, $cycle );
				$hidden   = array_flip( Services::programme_gate()->hidden_items( $user_id, $course_id ) );
				foreach ( $outline->sections as $section ) {
					$items = array();
					foreach ( $outline->items_in( $section->id ) as $item ) {
						$items[] = array( $item->id, $item->is_required );
					}
					if ( self::chapter_done( $items, $statuses, $flags, $hidden ) ) {
						$points[] = $section->id;
					}
				}
			}
		}
		if ( $end ) {
			$snapshot = Services::progress_repo()->for_user( $user_id, array( $course_id ) )[ $course_id ] ?? null;
			if ( null !== $snapshot && ProgressStatus::COMPLETED === $snapshot->status ) {
				$points[] = 0;
			}
		}
		return $points;
	}

	private static function facts_locked( int $user_id, int $course_id, int $section_id, int $org_id ): ?array {
		global $wpdb;
		$sql  = SqlPart::of(
			'SELECT e.status AS e_status, e.cycle AS e_cycle, p.status AS p_status, g.org_id AS g_org, g.cohort_id AS g_cohort, i.id AS i_id, i.is_required AS i_required, ip.status AS ip_status, ip.flags AS ip_flags FROM %i e LEFT JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle LEFT JOIN %i g ON g.user_id = e.user_id AND g.course_id = e.course_id AND g.org_id = %d AND g.org_id > 0 AND g.revoked_at IS NULL LEFT JOIN (%i i JOIN %i u ON u.id = i.unit_id AND u.state = 1) ON i.course_id = e.course_id AND i.section_id = %d AND i.state = 1 LEFT JOIN %i ip ON ip.user_id = e.user_id AND ip.item_id = i.id AND ip.cycle = e.cycle WHERE e.user_id = %d AND e.course_id = %d LOCK IN SHARE MODE',
			Db::table( 'enrolments' ),
			Db::table( 'progress' ),
			Db::table( 'grants' ),
			$org_id,
			Db::table( 'items' ),
			Db::table( 'units' ),
			max( 0, $section_id ),
			Db::table( 'item_progress' ),
			$user_id,
			$course_id
		);
		$rows = Db::rows( $sql );
		if ( array() === $rows || EnrolmentStatus::ACTIVE->value !== (int) $rows[0]['e_status'] ) {
			return null;
		}
		$facts = array(
			'cycle'     => (int) $rows[0]['e_cycle'],
			'completed' => ProgressStatus::COMPLETED->value === (int) $rows[0]['p_status'],
			'org_id'    => null === $rows[0]['g_org'] ? 0 : (int) $rows[0]['g_org'],
			'cohort_id' => null === $rows[0]['g_cohort'] ? 0 : (int) $rows[0]['g_cohort'],
			'items'     => array(),
			'statuses'  => array(),
			'flags'     => array(),
		);
		foreach ( $rows as $row ) {
			if ( null === ( $row['i_id'] ?? null ) ) {
				continue;
			}
			$item_id                       = (int) $row['i_id'];
			$facts['items'][]              = array( $item_id, 1 === (int) $row['i_required'] );
			$facts['statuses'][ $item_id ] = (int) ( $row['ip_status'] ?? ProgressStatus::NOT_STARTED->value );
			$facts['flags'][ $item_id ]    = (int) ( $row['ip_flags'] ?? 0 );
		}
		return $facts;
	}

	private function pinned( int $unit_id ): array {
		$questions = Services::quiz_repo()->questions( $unit_id );
		$ids       = array_map( static fn( array $q ): int => $q['version_id'], $questions );
		$versions  = Services::quiz_repo()->versions( $ids );
		$displays  = Services::snapshots()->home( $ids );
		$out       = array();
		foreach ( $questions as $q ) {
			if ( ! isset( $versions[ $q['version_id'] ] ) ) {
				continue;
			}
			$out[ $q['id'] ] = array(
				'version_id' => $q['version_id'],
				'uuid'       => $q['uuid'],
				'key'        => $versions[ $q['version_id'] ]['key'],
				'required'   => ! empty( $displays[ $q['version_id'] ]->meta['required'] ?? false ),
			);
		}
		return $out;
	}

	private static function org_of( int $user_id, int $course_id ): int {
		$memberships = Services::member_repo()->memberships_of( $user_id );
		if ( count( $memberships ) > 1 ) {
			return Services::steering()->org_for( $user_id, $course_id );
		}
		return $memberships[0]->org_id ?? 0;
	}
}
