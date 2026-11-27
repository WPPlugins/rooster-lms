<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Assessment\Reports\RecordedAnswer;
use RoosterLMS\Assessment\Reports\ReviewExtras;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class ReviewRenderer {

	private array $skills = array();

	public function mode_for( Attempt $a, int $viewer_id ): ReviewMode {
		if ( $a->withheld() && $viewer_id === $a->user_id ) {
			return ReviewMode::SCORE;
		}
		if ( $this->is_grader( $a, $viewer_id ) ) {
			return ReviewMode::FULL;
		}
		if ( $viewer_id !== $a->user_id ) {
			return ReviewMode::SCORE;
		}
		$mode = Services::policy_resolver()->for_scope( $a->item_id, $a->org_id, $a->cohort_id )->review;
		if ( AttemptStatus::OPEN === $a->status ) {
			return ReviewMode::SCORE === $mode ? ReviewMode::SCORE : ReviewMode::ANSWERS;
		}
		if ( ReviewMode::FULL_AFTER_PASS !== $mode ) {
			return $mode;
		}
		$passed = Services::attempt_repo()->passed( $a->user_id, $a->item_id, $a->cycle );
		return $passed || 0 === Services::attempts()->attempts_left( $a->user_id, $a->item_id, $a->cycle ) ? ReviewMode::FULL : ReviewMode::ANSWERS;
	}

	public function is_grader( Attempt $a, int $viewer_id ): bool {
		if ( $viewer_id <= 0 ) {
			return false;
		}
		$unit = Services::unit_repo()->get_many( array( $a->unit_id ) )[ $a->unit_id ] ?? null;
		if ( null !== $unit && (int) $unit->home_post_id > 0 && self::may_edit_quizzes( $viewer_id ) && Users::can( $viewer_id, 'edit_post', (int) $unit->home_post_id ) ) {
			return true;
		}
		return Services::grade_access()->can_grade( $viewer_id, $a );
	}

	private static function may_edit_quizzes( int $user_id ): bool {
		$type = get_post_type_object( PostTypes::QUIZ );
		if ( null === $type ) {
			return false;
		}
		foreach ( array( 'edit_posts', 'edit_others_posts', 'edit_published_posts', 'edit_private_posts' ) as $cap ) {
			if ( isset( $type->cap->$cap ) && Users::can( $user_id, (string) $type->cap->$cap ) ) {
				return true;
			}
		}
		return false;
	}

	public function attempt( Attempt $a, string $lang, ReviewMode $mode, bool $grader, array $staff = array() ): string {
		$mode = $this->resolve( $mode, $grader, $a );
		$lang = '' !== $lang ? $lang : $a->lang;
		return (string) Switcher::with(
			$lang,
			function () use ( $a, $lang, $mode, $grader, $staff ): string {
				if ( $a->withheld() && ! $grader ) {
					return '<div class="rooster-lms-review" data-attempt="' . esc_attr( (string) $a->id ) . '" data-status="withheld"><p class="rooster-lms-review__withheld">' . esc_html( self::withheld_text( $a ) ) . '</p></div>';
				}
				$h  = '<div class="rooster-lms-review" data-attempt="' . esc_attr( (string) $a->id ) . '" data-status="' . esc_attr( \RoosterLMS\UI\States::word( $a->status->slug() ) ) . '">';
				$h .= $this->summary( $a );
				if ( $a->withheld() ) {
					/* translators: %s: date and time the results are published. */
					$h .= '<p class="rooster-lms-review__not-released">' . ( \RoosterLMS\UI\Ui::kit_badge( __( 'Not released to the learner', 'rooster-lms' ), 'secondary' ) ?? '<span class="rooster-lms-badge">' . esc_html__( 'Not released to the learner', 'rooster-lms' ) . '</span>' ) . ' ' . esc_html( sprintf( __( 'Results are published on %s.', 'rooster-lms' ), self::when( (string) $a->release_at ) ) ) . '</p>';
				}
				$h .= self::result_after( $a );
				$learner = ! $grader && $a->user_id > 0 && get_current_user_id() === $a->user_id && AttemptStatus::OPEN !== $a->status;
				$reports = $learner ? Services::quiz_reports()->for_attempt( $a->id, $a->user_id ) : array();
				if ( $learner ) {
					\RoosterLMS\UI\Assets::enqueue_quiz_report();
				}
				if ( ! is_admin() ) {
					\RoosterLMS\UI\Assets::enqueue_review();
				}
				if ( ReviewMode::SCORE !== $mode ) {
					$rows        = $this->rows( $a, $lang );
					$h          .= $this->skills_html( $a->id, $this->skills( $a, $rows, $lang ) );
					$corrections = self::any_corrected( $rows ) ? Services::answer_corrections()->for_attempt( $a->id ) : array();
					$current     = $grader ? $this->current_versions( $a, $rows ) : array();
					$stimulus    = null;
					foreach ( $rows as $row ) {
						$case = is_array( $row['view']->meta['stimulus'] ?? null ) ? $row['view']->meta['stimulus'] : null;
						if ( null !== $case && (string) ( $case['id'] ?? '' ) !== $stimulus ) {
							$h       .= \RoosterLMS\Blocks\QuizMarkup::stimulus( $case );
							$stimulus = (string) ( $case['id'] ?? '' );
						}
						$answer               = $row['answer'];
						$answer['grader']     = $grader;
						$qid                  = $row['view']->id;
						$answer['correction'] = $corrections[ $qid ] ?? null;
						if ( $learner ) {
							$answer['report_box'] = ReviewExtras::learner_box( $a, $qid, $reports[ $qid ] ?? null );
						}
						if ( $grader ) {
							$answer['details'] = ReviewExtras::details( $row['view'], $row['diag'] + array( 'current_no' => $current[ $qid ] ?? null ), $row['grade'] );
							if ( ! empty( $staff['tools'] ) && null !== $row['key'] ) {
								$answer['correct_form'] = ReviewExtras::correction_form( $a, $row['view'], $row['diag']['stored'], $row['key'], (float) $row['grade']->max_points, (int) ( $staff['report'] ?? 0 ) );
							}
						}
						$h .= $this->question( $row['view'], $answer, $row['grade'], $mode, $row['key'] );
					}
				}
				if ( $learner ) {
					$h .= '<div class="rooster-lms-review__report">' . ReviewExtras::learner_box( $a, 0, $reports[0] ?? null ) . '</div>';
				}
				$h .= $this->history_html( $a );
				return $h . '</div>';
			}
		);
	}

	public function question( QuestionView $q, array $answer, GradeResult $g, ReviewMode $mode, ?QuestionKey $key ): string {
		$full      = ReviewMode::FULL === $mode && null !== $key;
		$response  = is_array( $answer['response'] ?? null ) ? $answer['response'] : array();
		$recorded  = AnswerVerdict::RECORDED === $g->verdict;
		$awarded   = 0 !== ( (int) ( $answer['flags'] ?? 0 ) & 2 );
		$corrected = 0 !== ( (int) ( $answer['flags'] ?? 0 ) & AttemptRepository::FLAG_CORRECTED );
		$h         = '<div class="rooster-lms-review__question" id="' . esc_attr( ReviewExtras::anchor( $q->id ) ) . '" data-question="' . esc_attr( $q->uuid ) . '" data-type="' . esc_attr( $q->type->slug() ) . '" data-verdict="' . esc_attr( $g->verdict->slug() ) . '"' . ( $awarded ? ' data-awarded="1"' : '' ) . ( $corrected ? ' data-corrected="1"' : '' ) . '>';
		if ( ! $recorded ) {
			$h .= '<p class="rooster-lms-review__points">' . esc_html( self::points_label( $g ) ) . ' <span class="rooster-lms-review__verdict">' . esc_html( isset( $answer['verdict_label'] ) ? (string) $answer['verdict_label'] : $g->verdict->label() ) . '</span></p>';
		}
		if ( $awarded ) {
			$h .= '<p class="rooster-lms-review__awarded">' . esc_html__( 'Full points awarded after the question was changed', 'rooster-lms' ) . '</p>';
		}
		if ( $corrected ) {
			$h .= ReviewExtras::corrected_note( is_array( $answer['correction'] ?? null ) ? $answer['correction'] : null );
		}
		if ( ! empty( $answer['grader'] ) && isset( $answer['exact'] ) && false === $answer['exact'] ) {
			$h .= '<p class="rooster-lms-review__inexact">' . esc_html__( 'Recorded before version snapshots were kept', 'rooster-lms' ) . '</p>';
		}
		if ( QuestionType::GAPS === $q->type ) {
			$h .= '<div class="rooster-lms-review__text">' . $this->gap_text( $q, $response, $g, $full ? $key : null ) . '</div>';
		} else {
			$h .= '<div class="rooster-lms-review__text">' . $q->text . '</div>';
		}
		$h     .= \RoosterLMS\Blocks\QuizMarkup::media( (int) ( $q->meta['media'] ?? 0 ) );
		$labels = array();
		foreach ( $q->options as $o ) {
			$labels[ $o->uuid ] = $o->label;
		}
		$targets = array();
		foreach ( $q->targets as $o ) {
			$targets[ $o->uuid ] = $o->label;
		}
		switch ( $q->type ) {
			case QuestionType::SINGLE:
			case QuestionType::TRUE_FALSE:
			case QuestionType::MULTIPLE:
				$chosen = array_map( 'strval', (array) ( $response['o'] ?? array() ) );
				$h     .= '<ul class="rooster-lms-review__options">';
				foreach ( $q->options as $o ) {
					$picked = in_array( $o->uuid, $chosen, true );
					$right  = $full && in_array( $o->uuid, $key->correct, true );
					$h .= '<li data-chosen="' . ( $picked ? '1' : '0' ) . '"' . ( $picked && ! $recorded ? ' data-verdict="' . ( ! empty( $g->option_verdicts[ $o->uuid ] ) ? 'correct' : 'wrong' ) . '"' : '' ) . ( $full ? ' data-key="' . ( $right ? '1' : '0' ) . '"' : '' ) . '>'
						. '<span class="rooster-lms-review__choice" aria-hidden="true"></span><span class="rooster-lms-review__label">' . $o->label . '</span>'
						. ( $picked ? ' <span class="rooster-lms-review__mark rooster-lms-review__mark--yours">' . esc_html__( 'Your answer', 'rooster-lms' ) . '</span>' : '' )
						. ( $right ? ' <span class="rooster-lms-review__mark rooster-lms-review__mark--key">' . esc_html__( 'Correct answer', 'rooster-lms' ) . '</span>' : '' )
						. ( $picked && '' !== $o->feedback ? '<div class="rooster-lms-review__option-feedback">' . $o->feedback . '</div>' : '' )
						. '</li>';
				}
				$h .= '</ul>';
				break;
			case QuestionType::ORDER:
				$chosen = array_map( 'strval', (array) ( $response['o'] ?? array() ) );
				$h     .= '<ol class="rooster-lms-review__order">';
				foreach ( $chosen as $uuid ) {
					$h .= '<li data-verdict="' . ( ! empty( $g->option_verdicts[ $uuid ] ) ? 'correct' : 'wrong' ) . '">' . ( $labels[ $uuid ] ?? '' ) . '</li>';
				}
				$h .= '</ol>';
				if ( $full ) {
					$h .= '<p class="rooster-lms-review__key-title">' . esc_html__( 'Correct order', 'rooster-lms' ) . '</p><ol class="rooster-lms-review__key">';
					foreach ( $key->order as $uuid ) {
						$h .= '<li>' . ( $labels[ $uuid ] ?? '' ) . '</li>';
					}
					$h .= '</ol>';
				}
				break;
			case QuestionType::MATCH:
				$given = is_array( $response['m'] ?? null ) ? $response['m'] : array();
				$h    .= '<dl class="rooster-lms-review__match">';
				foreach ( $q->options as $o ) {
					$picked = isset( $given[ $o->uuid ] ) ? (string) $given[ $o->uuid ] : '';
					$h     .= '<dt>' . $o->label . '</dt><dd data-verdict="' . ( ! empty( $g->option_verdicts[ $o->uuid ] ) ? 'correct' : 'wrong' ) . '">' . ( '' !== $picked ? ( $targets[ $picked ] ?? '' ) : esc_html__( 'No answer', 'rooster-lms' ) );
					if ( $full && isset( $key->pairs[ $o->uuid ] ) && $key->pairs[ $o->uuid ] !== $picked ) {
						$h .= ' <span class="rooster-lms-review__mark rooster-lms-review__mark--key">' . esc_html__( 'Correct answer', 'rooster-lms' ) . '</span> ' . ( $targets[ $key->pairs[ $o->uuid ] ] ?? '' );
					}
					$h .= '</dd>';
				}
				$h .= '</dl>';
				break;
			case QuestionType::SHORT:
				$text = is_string( $response['t'] ?? null ) ? (string) $response['t'] : '';
				$h   .= '<p class="rooster-lms-review__answer"><span class="rooster-lms-review__mark">' . esc_html__( 'Your answer', 'rooster-lms' ) . ':</span> ' . ( '' !== $text ? esc_html( $text ) : esc_html__( 'No answer', 'rooster-lms' ) ) . '</p>';
				if ( $full ) {
					$one      = QuestionType::GAPS === $key->type ? ( $key->gaps[0] ?? null ) : null;
					$accepted = null === $one ? $key->answers : $one['answers'];
					$number   = null === $one ? $key->number : $one['number'];
					if ( null !== $number ) {
						$accepted[] = self::number_label( $number );
					}
					$h .= '<p class="rooster-lms-review__key"><span class="rooster-lms-review__mark">' . esc_html__( 'Accepted answers', 'rooster-lms' ) . ':</span> ' . esc_html( implode( ' · ', $accepted ) ) . '</p>';
				}
				break;
			case QuestionType::ESSAY:
				$text = is_string( $response['t'] ?? null ) ? (string) $response['t'] : '';
				$h   .= '<div class="rooster-lms-review__essay">' . ( '' !== $text ? nl2br( esc_html( $text ) ) : esc_html__( 'No answer', 'rooster-lms' ) ) . '</div>';
				break;
			case QuestionType::RATING:
				$rating = isset( $response['r'] ) && is_numeric( $response['r'] ) ? (int) $response['r'] : null;
				$h     .= '<p class="rooster-lms-review__answer"><span class="rooster-lms-review__mark">' . esc_html__( 'Your rating', 'rooster-lms' ) . ':</span> ' . ( null !== $rating ? esc_html( sprintf( '%1$d / %2$d', $rating, (int) ( $q->meta['max'] ?? 5 ) ) ) : esc_html__( 'No answer', 'rooster-lms' ) ) . '</p>';
				break;
			case QuestionType::H5P:
				$ha   = is_array( $response['h'] ?? null ) ? $response['h'] : array();
				$said = array() === $ha ? '' : \RoosterLMS\H5P\Engine::describe_question_answer( $ha );
				$h   .= '<p class="rooster-lms-review__answer"><span class="rooster-lms-review__mark">' . esc_html__( 'Your answer', 'rooster-lms' ) . ':</span> ' . ( '' !== $said ? esc_html( $said ) : esc_html__( 'No answer', 'rooster-lms' ) ) . '</p>';
				if ( array() !== $ha && ! $recorded ) {
					$h .= '<p class="rooster-lms-review__origin" data-origin="' . ( ! empty( $ha['verified'] ) ? 'server' : 'client' ) . '">' . esc_html( ! empty( $ha['verified'] ) ? __( 'Score verified by the server', 'rooster-lms' ) : __( 'Score reported by the browser', 'rooster-lms' ) ) . ' ' . esc_html( sprintf( '%1$s / %2$s', (string) ( $ha['raw'] ?? 0 ), (string) ( $ha['max'] ?? 0 ) ) ) . '</p>';
				}
				$hs = is_string( $response['hs'] ?? null ) ? $response['hs'] : '';
				$id = (int) ( $q->meta['h5p']['content_id'] ?? 0 );
				if ( $full && '' !== $hs && $id > 0 ) {
					$replay = \RoosterLMS\H5P\Engine::question_player( $id, '', $hs, 'review', $key->h5p );
					if ( '' !== $replay ) {
						$h .= '<details class="rooster-lms-review__replay"><summary>' . esc_html__( 'Replay your answer', 'rooster-lms' ) . '</summary>' . $replay . '</details>';
					}
				}
				if ( $full && array() !== $ha ) {
					$pattern = \RoosterLMS\H5P\Engine::describe_question_pattern( $ha );
					if ( '' !== $pattern ) {
						$h .= '<p class="rooster-lms-review__key"><span class="rooster-lms-review__mark">' . esc_html__( 'Correct answer', 'rooster-lms' ) . ':</span> ' . esc_html( $pattern ) . '</p>';
					}
				}
				break;
			case QuestionType::HOTSPOT:
				$h .= \RoosterLMS\Blocks\ZoneMarkup::hotspot_review( $q, $response, $key, $full, $recorded );
				break;
			case QuestionType::LABEL:
				$h .= \RoosterLMS\Blocks\ZoneMarkup::label_review( $q, $response, $g, $key, $full, $recorded );
				break;
			case QuestionType::MARK:
				$h .= \RoosterLMS\Blocks\ZoneMarkup::mark_review( $q, $response, $g, $key, $full, $recorded );
				break;
		}
		if ( RecordedAnswer::undecoded( $response ) ) {
			$recorded_text = RecordedAnswer::text( is_scalar( $response['raw'] ?? null ) ? (string) $response['raw'] : '' );
			$h            .= '<p class="rooster-lms-review__answer rooster-lms-review__recorded"><span class="rooster-lms-review__mark">' . esc_html__( 'Your answer as recorded:', 'rooster-lms' ) . '</span> ' . esc_html( '' !== $recorded_text ? $recorded_text : __( 'No answer', 'rooster-lms' ) ) . '</p>';
		}
		if ( isset( $answer['feedback'] ) && is_string( $answer['feedback'] ) && '' !== $answer['feedback'] ) {
			$h .= '<div class="rooster-lms-review__feedback"><span class="rooster-lms-review__mark">' . esc_html__( 'Feedback', 'rooster-lms' ) . ':</span> ' . nl2br( esc_html( $answer['feedback'] ) ) . '</div>';
		}
		if ( $full && isset( $answer['explanation'] ) && '' !== (string) $answer['explanation'] ) {
			$h .= '<div class="rooster-lms-review__explanation">' . wp_kses_post( (string) $answer['explanation'] ) . '</div>';
		}
		foreach ( array( 'details', 'correct_form', 'report_box' ) as $extra ) {
			if ( isset( $answer[ $extra ] ) && is_string( $answer[ $extra ] ) ) {
				$h .= $answer[ $extra ];
			}
		}
		return $h . '</div>';
	}

	public function data( Attempt $a, string $lang, ReviewMode $mode, bool $grader ): array {
		if ( $a->withheld() && ! $grader ) {
			return array(
				'attempt'   => Services::learner_view()->withheld_array( $a ),
				'mode'      => 'withheld',
				'questions' => array(),
				'regrades'  => array(),
			);
		}
		$mode      = $this->resolve( $mode, $grader, $a );
		$lang      = '' !== $lang ? $lang : $a->lang;
		$questions = array();
		$skills    = array();
		if ( ReviewMode::SCORE !== $mode ) {
			$rows   = $this->rows( $a, $lang );
			$skills = $this->skills( $a, $rows, $lang );
			foreach ( $rows as $row ) {
				$q        = $row['view'];
				$g        = $row['grade'];
				$full     = ReviewMode::FULL === $mode;
				$response = $row['answer']['response'];
				$item     = array(
					'id'              => $q->id,
					'uuid'            => $q->uuid,
					'type'            => $q->type->slug(),
					'text'            => $q->text,
					'options'         => array_map( static fn( OptionView $o ): array => array( 'uuid' => $o->uuid, 'label' => $o->label ), $q->options ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- a compact map.
					'targets'         => array_map( static fn( OptionView $o ): array => array( 'uuid' => $o->uuid, 'label' => $o->label ), $q->targets ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- a compact map.
					'points'          => $g->points,
					'max_points'      => $g->max_points,
					'verdict'         => $g->verdict->slug(),
					'response'        => self::public_response( $response ),
					'gaps'            => array(),
					'h5p'             => QuestionType::H5P === $q->type && is_array( $response['h'] ?? null ) ? array_intersect_key( $response['h'], array_flip( array( 'raw', 'max', 'scaled', 'success', 'completion', 'type', 'verified' ) ) ) : null,
					'option_verdicts' => $g->option_verdicts,
					'feedback'        => (string) ( $row['answer']['feedback'] ?? '' ),
					'awarded'         => 0 !== ( (int) ( $row['answer']['flags'] ?? 0 ) & 2 ),
					'corrected'       => 0 !== ( (int) ( $row['answer']['flags'] ?? 0 ) & AttemptRepository::FLAG_CORRECTED ),
				);
				if ( RecordedAnswer::undecoded( (array) $response ) ) {
					$item['recorded'] = RecordedAnswer::text( is_scalar( $response['raw'] ?? null ) ? (string) $response['raw'] : '' );
				}
				if ( $grader && false === ( $row['answer']['exact'] ?? true ) ) {
					$item['inexact'] = true;
				}
				$i = 0;
				foreach ( self::gap_uuids( $q, $g, null ) as $uuid ) {
					$item['gaps'][] = array(
						'uuid'   => (string) $uuid,
						'marker' => ++$i,
						'text'   => is_string( $response['g'][ $uuid ] ?? null ) ? (string) $response['g'][ $uuid ] : '',
						'right'  => self::gap_right( $g, (string) $uuid, $q ),
					);
				}
				if ( $full && null !== $row['key'] ) {
					$item['key']         = self::public_key( $row['key'] );
					$item['explanation'] = wp_kses_post( (string) ( $row['answer']['explanation'] ?? '' ) );
				}
				$questions[] = $item;
			}
		}
		return array(
			'attempt'   => array_merge(
				$a->to_array(),
				array(
					'points'     => $a->points,
					'max_points' => $a->max_points,
					'cycle'      => $a->cycle,
					'item_id'    => $a->item_id,
					'unit_id'    => $a->unit_id,
					'course_id'  => $a->course_id,
					'graded_at'  => $a->graded_at,
				)
			),
			'mode'      => $mode->value,
			'questions' => $questions,
			'regrades'  => $this->history( $a ),
			'skills'    => $skills,
		);
	}

	public function skills( Attempt $a, array $rows, string $lang ): array {
		$key = $a->id . ':' . $lang;
		if ( isset( $this->skills[ $key ] ) ) {
			return $this->skills[ $key ];
		}
		$graded = array();
		foreach ( $rows as $row ) {
			$grade = $row['grade'];
			if ( null !== $grade->points && AnswerVerdict::RECORDED !== $grade->verdict && AnswerVerdict::PENDING !== $grade->verdict ) {
				$graded[ (int) $row['view']->id ] = $grade;
			}
		}
		$this->skills[ $key ] = array();
		if ( AttemptStatus::OPEN === $a->status || array() === $graded || true !== \RoosterLMS\Core\Settings::get( 'skills_in_use' ) ) {
			return array();
		}
		$of    = array();
		$names = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT q.id, q.eff_skill_id, s.name FROM %i q JOIN %i s ON s.id = q.eff_skill_id WHERE q.eff_skill_id > 0 AND q.id IN (', Db::table( 'questions' ), Db::table( 'skills' ) )->add( SqlPart::in_list( array_keys( $graded ) ) )->add( ')' ) ) as $row ) {
			$of[ (int) $row['id'] ]              = (int) $row['eff_skill_id'];
			$names[ (int) $row['eff_skill_id'] ] = (string) $row['name'];
		}
		if ( array() === $of ) {
			return array();
		}
		$names = Services::strings()->translate_many( \RoosterLMS\I18n\TextObject::SKILL, $names, $lang );
		$out   = array();
		foreach ( $graded as $question => $grade ) {
			$skill = $of[ $question ] ?? 0;
			if ( $skill <= 0 ) {
				continue;
			}
			if ( ! isset( $out[ $skill ] ) ) {
				$out[ $skill ] = array(
					'skill_id'   => $skill,
					'name'       => $names[ $skill ] ?? '',
					'points'     => 0.0,
					'max_points' => 0.0,
					'pct'        => 0.0,
					'questions'  => 0,
				);
			}
			$out[ $skill ]['points']     += (float) $grade->points;
			$out[ $skill ]['max_points'] += $grade->max_points;
			++$out[ $skill ]['questions'];
		}
		foreach ( $out as $skill => $line ) {
			$out[ $skill ]['pct'] = $line['max_points'] > 0 ? round( 100 * $line['points'] / $line['max_points'], 2 ) : 0.0;
		}
		$this->skills[ $key ] = array_values( $out );
		return $this->skills[ $key ];
	}

	private function skills_html( int $attempt_id, array $lines ): string {
		if ( array() === $lines ) {
			return '';
		}
		$title = 'rooster-lms-review-skills-' . $attempt_id;
		$h     = '<div class="rooster-lms-review__skills"><p class="rooster-lms-review__skills-title" id="' . esc_attr( $title ) . '">' . esc_html__( 'Result by skill', 'rooster-lms' ) . '</p><ul class="rooster-lms-review__skill-list" aria-labelledby="' . esc_attr( $title ) . '">';
		foreach ( $lines as $line ) {
			$h .= '<li class="rooster-lms-review__skill" data-skill="' . esc_attr( (string) $line['skill_id'] ) . '">'
				. '<span class="rooster-lms-review__skill-name">' . esc_html( $line['name'] ) . '</span>'
				. '<span class="rooster-lms-review__skill-score"><span class="rooster-lms-review__skill-pct">' . esc_html( Format::percent( (int) round( $line['pct'] ) ) ) . '</span> '
				. '<span class="rooster-lms-review__skill-points">' . esc_html( self::points_label( new GradeResult( AnswerVerdict::PARTIAL, $line['points'], $line['max_points'] ) ) ) . '</span></span></li>';
		}
		return $h . '</ul></div>';
	}

	public function history( Attempt $a ): array {
		$out = array();
		foreach ( Services::regrades()->for_attempt( $a->id ) as $run_id => $row ) {
			$out[] = array(
				'run_id'        => (int) $run_id,
				'kind'          => $row->run,
				'applied_at'    => $row->applied_at,
				'before_pct'    => $row->before_pct,
				'after_pct'     => $row->after_pct,
				'before_result' => $row->before_result->slug(),
				'after_result'  => $row->after_result->slug(),
				'pass_percent'  => $row->pass_percent,
			);
		}
		return $out;
	}

	private function rows( Attempt $a, string $lang ): array {
		$answers  = Services::attempt_repo()->answers( $a->id );
		$pinned   = AttemptRepository::pinned_order( $a->unit_id, $answers );
		$view     = Services::quiz_repo()->view( $a->unit_id, $lang, $a->token, array_keys( $pinned ), $pinned, true );
		$graded   = array_map( static fn( array $answer ): int => (int) $answer['version_id'], $answers );
		$versions = Services::quiz_repo()->versions( array_merge( array_values( $pinned ), array_values( $graded ) ) );
		$displays = Services::quiz_repo()->displays( $a->unit_id, $pinned, $lang );
		$texts    = count( $displays ) < count( $pinned ) ? $this->explanations( $a->unit_id, $lang ) : array();
		$grader   = Services::grader();
		$out      = array();
		foreach ( $view->questions as $q ) {
			$answer  = $answers[ $q->id ] ?? null;
			$version = null === $answer ? null : ( $versions[ $answer['version_id'] ] ?? null );
			if ( null === $answer || null === $version ) {
				continue;
			}
			$display               = $displays[ $q->id ] ?? null;
			$answer['explanation'] = null !== $display ? $display->explanation : ( $texts[ $q->uuid ] ?? '' );
			$answer['exact']       = null === $display || $display->exact;
			$imported              = ! empty( $answer['response']['imported'] );
			$flags                 = (int) ( $answer['flags'] ?? 0 );
			if ( AnswerVerdict::RECORDED === $answer['verdict'] ) {
				$grade = new GradeResult( AnswerVerdict::RECORDED, null, (float) $version['points'] );
			} elseif ( QuestionType::ESSAY === $version['key']->type || AttemptStatus::OPEN === $a->status ) {
				$grade = new GradeResult( $answer['verdict'], $answer['points'], (float) $version['points'] );
			} elseif ( $imported || 0 !== $flags ) {
				$marks = $grader->grade( $version['key'], (float) $version['points'], $answer['response'] );
				$grade = new GradeResult( $answer['verdict'], $answer['points'], (float) $version['points'], $marks->gap_verdicts, $marks->option_verdicts );
			} else {
				$grade = $grader->grade( $version['key'], (float) $version['points'], $answer['response'] );
			}
			$shown = AttemptRepository::shown( $answer );
			$diag = array(
				'stored'    => is_array( $answer['response'] ?? null ) ? $answer['response'] : array(),
				'shown_no'  => (int) ( $versions[ $shown ]['version_no'] ?? $version['version_no'] ),
				'graded_no' => (int) $version['version_no'],
				'flags'     => $flags,
			);
			if ( $shown !== (int) $answer['version_id'] && isset( $versions[ $shown ] ) ) {
				$homes = Services::snapshots()->home( array( (int) $answer['version_id'], $shown ) );
				if ( isset( $homes[ $answer['version_id'] ], $homes[ $shown ] ) ) {
					$answer['response'] = TypeConversion::map( $version['key'], $homes[ $answer['version_id'] ], $versions[ $shown ]['key'], $homes[ $shown ], (array) $answer['response'] ) ?? $answer['response'];
				}
			}
			$out[] = array(
				'view'   => $q,
				'answer' => $answer,
				'grade'  => $grade,
				'key'    => $version['key'],
				'diag'   => $diag,
			);
		}
		return $out;
	}

	public function staff_rows( Attempt $a, string $lang = '' ): array {
		$lang = '' !== $lang ? $lang : $a->lang;
		return (array) Switcher::with( $lang, fn(): array => $this->rows( $a, $lang ) );
	}

	private static function any_corrected( array $rows ): bool {
		foreach ( $rows as $row ) {
			if ( 0 !== ( (int) ( $row['answer']['flags'] ?? 0 ) & AttemptRepository::FLAG_CORRECTED ) ) {
				return true;
			}
		}
		return false;
	}

	private function current_versions( Attempt $a, array $rows ): array {
		$current = array();
		foreach ( Services::quiz_repo()->questions( $a->unit_id, false ) as $q ) {
			if ( $q['version_id'] > 0 ) {
				$current[ (int) $q['id'] ] = (int) $q['version_id'];
			}
		}
		$numbers = array() === $current ? array() : Services::quiz_repo()->versions( array_values( $current ) );
		$out     = array();
		foreach ( $rows as $row ) {
			$id = $row['view']->id;
			if ( isset( $current[ $id ], $numbers[ $current[ $id ] ] ) ) {
				$out[ $id ] = (int) $numbers[ $current[ $id ] ]['version_no'];
			}
		}
		return $out;
	}

	private function explanations( int $unit_id, string $lang ): array {
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		if ( null === $unit || (int) $unit->home_post_id <= 0 ) {
			return array();
		}
		$home = (int) $unit->home_post_id;
		$post = \RoosterLMS\I18n\Providers::current() instanceof \RoosterLMS\I18n\NoneProvider ? $home : ( Services::posts()->for_objects( \RoosterLMS\Content\ObjectType::UNIT, array( $unit_id ), $lang )[ $unit_id ] ?? $home );
		$out  = array();
		foreach ( Services::question_parser()->texts( $home ) as $uuid => $t ) {
			$out[ $uuid ] = $t['explanation'];
		}
		if ( $post !== $home ) {
			foreach ( Services::question_parser()->texts( $post ) as $uuid => $t ) {
				if ( '' !== $t['explanation'] ) {
					$out[ $uuid ] = $t['explanation'];
				}
			}
		}
		return $out;
	}

	private function gap_text( QuestionView $q, array $response, GradeResult $g, ?QuestionKey $key ): string {
		$uuids = self::gap_uuids( $q, $g, $key );
		$parts = preg_split( '/(\[\[\d{1,3}\]\])/', $q->text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$given = is_array( $response['g'] ?? null ) ? $response['g'] : array();
		$h     = '';
		foreach ( false === $parts ? array( $q->text ) : $parts as $part ) {
			if ( 1 !== preg_match( '/^\[\[(\d{1,3})\]\]$/', $part, $m ) ) {
				$h .= $part;
				continue;
			}
			$uuid  = $uuids[ (int) $m[1] - 1 ] ?? '';
			$text  = is_string( $given[ $uuid ] ?? null ) ? (string) $given[ $uuid ] : '';
			$right = self::gap_right( $g, $uuid, $q );
			$h    .= '<span class="rooster-lms-gap" data-gap="' . esc_attr( (string) $m[1] ) . '" data-verdict="' . ( $right ? 'correct' : 'wrong' ) . '">' . ( '' !== $text ? esc_html( $text ) : '&#8230;' ) . '</span>';
			if ( null !== $key && ! $right ) {
				$gap = QuestionType::SHORT === $key->type && 1 === count( $uuids ) ? array(
					'answers' => $key->answers,
					'number'  => $key->number,
				) : $key->gap( $uuid );
				if ( null !== $gap ) {
					$accepted = $gap['answers'];
					if ( null !== $gap['number'] ) {
						$accepted[] = self::number_label( $gap['number'] );
					}
					$h .= ' <span class="rooster-lms-gap__key">' . esc_html( implode( ' · ', $accepted ) ) . '</span>';
				}
			}
		}
		return $h;
	}

	private static function gap_uuids( QuestionView $q, GradeResult $g, ?QuestionKey $key ): array {
		if ( array() !== $q->gaps ) {
			return array_values( array_map( 'strval', $q->gaps ) );
		}
		$uuids = array_map( 'strval', array_keys( $g->gap_verdicts ) );
		if ( array() === $uuids && null !== $key ) {
			$uuids = array_map( static fn( array $gap ): string => (string) $gap['uuid'], $key->gaps );
		}
		return $uuids;
	}

	private static function gap_right( GradeResult $g, string $uuid, QuestionView $q ): bool {
		if ( array_key_exists( $uuid, $g->gap_verdicts ) ) {
			return (bool) $g->gap_verdicts[ $uuid ];
		}
		return array() === $g->gap_verdicts && count( $q->gaps ) <= 1 && AnswerVerdict::CORRECT === $g->verdict;
	}

	private function summary( Attempt $a ): string {
		$h = '<p class="rooster-lms-review__summary">';
		if ( null !== $a->score_pct && AttemptStatus::OPEN !== $a->status ) {
			/* translators: %s: a score in percent, e.g. 80%. */
			$h .= esc_html( sprintf( __( 'Score: %s', 'rooster-lms' ), \RoosterLMS\Grades\GradeScales::with_letter( Format::percent( (int) round( (float) $a->score_pct ) ), Services::grade_scales()->letter_for( $a->unit_id, $a->course_id, (float) $a->score_pct ) ) ) ) . ' ';
			$note = apply_filters( 'rooster_lms_review_score_note', '', $a );
			if ( is_string( $note ) && '' !== trim( $note ) ) {
				$h .= '<span class="rooster-lms-review__score-note">' . esc_html( trim( $note ) ) . '</span> ';
			}
		}
		$label = ( AttemptStatus::GRADED === $a->status || AttemptStatus::ABANDONED === $a->status ) && $a->mode->decides_result() ? $a->result->label() : $a->status->label();
		return $h . '<span class="rooster-lms-review__result" data-result="' . esc_attr( $a->result->slug() ) . '"' . \RoosterLMS\UI\States::status_beside( $a->result->slug() ) . '>' . esc_html( $label ) . '</span></p>';
	}

	private static function result_after( Attempt $a ): string {
		if ( $a->user_id <= 0 || get_current_user_id() !== $a->user_id || $a->withheld() || ! in_array( $a->status, array( AttemptStatus::SUBMITTED, AttemptStatus::GRADED, AttemptStatus::NEEDS_REVIEW ), true ) ) {
			return '';
		}
		$html = apply_filters( 'rooster_lms_quiz_result_after', '', $a );
		return is_string( $html ) ? $html : '';
	}

	private static function when( string $utc ): string {
		return Format::datetime( $utc );
	}

	public static function withheld_text( Attempt $a ): string {
		$submitted = null === $a->submitted_at ? '' : self::when( $a->submitted_at );
		$release   = self::when( (string) $a->release_at );
		return sprintf(
			/* translators: 1: date and time the answers were submitted, 2: date and time the results are published. */
			__( 'Your answers were submitted on %1$s. Results will be published on %2$s.', 'rooster-lms' ),
			$submitted,
			$release
		);
	}

	private function history_html( Attempt $a ): string {
		$lines = $this->history( $a );
		if ( array() === $lines ) {
			return '';
		}
		$h = '<div class="rooster-lms-review__regrades"><ul>';
		foreach ( $lines as $line ) {
			if ( 'reevaluation' === $line['kind'] ) {
				$text = null === $line['pass_percent']
					? sprintf(
						/* translators: 1: date, 2: result before (e.g. Not passed), 3: result after (e.g. Passed). */
						__( '%1$s: re-evaluated without a pass mark: %2$s → %3$s', 'rooster-lms' ),
						Format::date( $line['applied_at'] ),
						( QuizResult::tryFrom( self::result_value( $line['before_result'] ) ) ?? QuizResult::NONE )->label(),
						( QuizResult::tryFrom( self::result_value( $line['after_result'] ) ) ?? QuizResult::NONE )->label()
					)
					: sprintf(
						/* translators: 1: date, 2: the pass mark in percent (e.g. 60%), 3: result before (e.g. Not passed), 4: result after (e.g. Passed). */
						__( '%1$s: re-evaluated with the pass mark %2$s: %3$s → %4$s', 'rooster-lms' ),
						Format::date( $line['applied_at'] ),
						Format::percent( (int) $line['pass_percent'] ),
						( QuizResult::tryFrom( self::result_value( $line['before_result'] ) ) ?? QuizResult::NONE )->label(),
						( QuizResult::tryFrom( self::result_value( $line['after_result'] ) ) ?? QuizResult::NONE )->label()
					);
			} else {
				$text = sprintf(
					/* translators: 1: date, 2: score before, 3: score after. */
					__( '%1$s: regraded after a correction: %2$s → %3$s', 'rooster-lms' ),
					Format::date( $line['applied_at'] ),
					Format::percent( (int) round( $line['before_pct'] ) ),
					Format::percent( (int) round( $line['after_pct'] ) )
				);
			}
			$h .= '<li data-kind="' . esc_attr( $line['kind'] ) . '">' . esc_html( $text ) . '</li>';
		}
		return $h . '</ul></div>';
	}

	private static function result_value( string $slug ): int {
		foreach ( QuizResult::cases() as $result ) {
			if ( $result->slug() === $slug ) {
				return $result->value;
			}
		}
		return QuizResult::NONE->value;
	}

	private function resolve( ReviewMode $mode, bool $grader, Attempt $a ): ReviewMode {
		if ( $grader ) {
			return ReviewMode::FULL;
		}
		if ( ReviewMode::FULL_AFTER_PASS === $mode || ( ReviewMode::FULL === $mode && AttemptStatus::OPEN === $a->status ) ) {
			return ReviewMode::ANSWERS;
		}
		return $mode;
	}

	public static function points_label( GradeResult $g ): string {
		$max   = number_format_i18n( $g->max_points, floor( $g->max_points ) === $g->max_points ? 0 : 2 );
		$count = (int) ceil( $g->max_points );
		if ( null === $g->points ) {
			/* translators: %s: the question's points. */
			return sprintf( _n( '– / %s point', '– / %s points', $count, 'rooster-lms' ), $max );
		}
		$got = number_format_i18n( $g->points, floor( $g->points ) === $g->points ? 0 : 2 );
		/* translators: 1: points earned, 2: the question's points. */
		return sprintf( _n( '%1$s / %2$s point', '%1$s / %2$s points', $count, 'rooster-lms' ), $got, $max );
	}

	private static function number_label( array $n ): string {
		$value = number_format_i18n( (float) $n['value'], floor( (float) $n['value'] ) === (float) $n['value'] ? 0 : 2 );
		if ( (float) $n['tolerance'] <= 0.0 ) {
			return $value;
		}
		return $value . ' ± ' . number_format_i18n( (float) $n['tolerance'], floor( (float) $n['tolerance'] ) === (float) $n['tolerance'] ? 0 : 2 );
	}

	private static function public_response( array $response ): array {
		$out = array();
		foreach ( array( 'o', 'm', 'g', 't', 'raw', 'imported' ) as $field ) {
			if ( array_key_exists( $field, $response ) ) {
				$out[ $field ] = $response[ $field ];
			}
		}
		$out += array_intersect_key( $response, array_flip( array( 'p', 'k', 'z', 'w' ) ) );
		return $out;
	}

	public static function public_key( QuestionKey $key ): array {
		return array(
			'options' => $key->correct,
			'order'   => $key->order,
			'pairs'   => (object) $key->pairs,
			'gaps'    => $key->gaps,
			'answers' => $key->answers,
			'number'  => $key->number,
		) + ( QuestionType::HOTSPOT === $key->type ? array( 'zones' => Zones::list( $key->zones ) ) : array() ) + ( QuestionType::MARK === $key->type ? array( 'words' => (array) ( $key->mark['words'] ?? array() ) ) : array() );
	}
}
