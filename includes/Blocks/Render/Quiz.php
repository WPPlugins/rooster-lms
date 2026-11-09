<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\AttemptRepository;
use RoosterLMS\Assessment\AttemptRule;
use RoosterLMS\Assessment\Reports\AttemptAllowances as AllowanceReader;
use RoosterLMS\Assessment\AttemptService;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\Delivery;
use RoosterLMS\Assessment\EffectivePolicy;
use RoosterLMS\Assessment\PolicyRepository;
use RoosterLMS\Assessment\QuizResult;
use RoosterLMS\Assessment\QuizSettings;
use RoosterLMS\Assessment\QuizTry;
use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Learner;
use RoosterLMS\Blocks\Locks;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\PathMarkup;
use RoosterLMS\Blocks\QuizMarkup;
use RoosterLMS\Blocks\QuizStep;
use RoosterLMS\Content\Item;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\AccessReason;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Routing\RouteContext;

defined( 'ABSPATH' ) || exit;

final class Quiz {

	private const RESULT_FOCUS = '(function(){var s;try{s=window.sessionStorage;if(s.getItem("rooster-lms-quiz:focus")!=="1"){return;}s.removeItem("rooster-lms-quiz:focus");}catch(e){return;}var n=document.querySelector(".rooster-lms-quiz .rooster-lms-notice, .rooster-lms-quiz .rooster-lms-quiz__result");if(n){n.setAttribute("tabindex","-1");n.focus();}})();';

	public static function attributes( array $attributes ): array {
		return array(
			'quizPost'   => isset( $attributes['quizPost'] ) ? max( 0, (int) $attributes['quizPost'] ) : 0,
			'coursePost' => isset( $attributes['coursePost'] ) ? max( 0, (int) $attributes['coursePost'] ) : 0,
		);
	}

	public static function placement( array $attributes, ?\WP_Block $block ): ?Item {
		$unit_id = 0;
		if ( $attributes['quizPost'] > 0 ) {
			$unit_id = Services::courses()->resolve_unit_post( $attributes['quizPost'] );
		} elseif ( RouteContext::unit_id() > 0 ) {
			$unit_id = RouteContext::unit_id();
		} else {
			$post_id = null !== $block && isset( $block->context['postId'] ) ? absint( $block->context['postId'] ) : (int) get_the_ID();
			if ( $post_id > 0 && PostTypes::QUIZ === get_post_type( $post_id ) ) {
				$unit_id = Services::courses()->resolve_unit_post( $post_id );
			}
		}
		if ( $unit_id <= 0 ) {
			return null;
		}
		$course_id = $attributes['coursePost'] > 0 ? Services::courses()->resolve_post( $attributes['coursePost'] ) : RouteContext::course_id();
		if ( $attributes['coursePost'] > 0 && $course_id <= 0 ) {
			return null;
		}
		$placements = Services::curriculum_repo()->placements_for_units( array( $unit_id ) )[ $unit_id ] ?? array();
		if ( $course_id > 0 ) {
			foreach ( $placements as $item ) {
				if ( $item->course_id === $course_id ) {
					return $item;
				}
			}
			return null;
		}
		return 1 === count( $placements ) ? $placements[0] : null;
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$html = self::render_quiz( $attributes, $block );
		if ( str_contains( $html, 'rooster-lms-review' ) ) {
			\RoosterLMS\UI\Assets::enqueue_review();
		}
		return $html;
	}

	private static function render_quiz( array $attributes, ?\WP_Block $block ): string {
		$attributes = self::attributes( $attributes );
		$online = \RoosterLMS\OnlineTests\OnlineTestView::intercept( $attributes, $block );
		if ( null !== $online ) {
			return $online;
		}
		$item = self::placement( $attributes, $block );
		if ( null === $item ) {
			return '';
		}
		$unit = Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null;
		if ( null === $unit || UnitType::QUIZ !== $unit->type ) {
			return '';
		}
		$user_id = get_current_user_id();
		if ( ! Services::gate()->can_view_course( $user_id, $item->course_id )->allowed ) {
			return '';
		}
		$settings  = Services::quizzes()->settings( $item->unit_id );
		$questions = count( Services::quiz_repo()->questions( $item->unit_id ) );
		if ( $user_id <= 0 ) {
			if ( $questions > 0 && QuizTry::allowed( 0, $item ) ) {
				return self::try_it( $item, $block, $settings, $questions, false );
			}
			return self::wrap( $item, $block, 'guest', QuizMarkup::intro( $settings, $questions ) . Markup::login_prompt( __( 'Log in to take this quiz.', 'rooster-lms' ) ) );
		}
		Interactivity::no_page_cache();
		$complete = Services::gate()->can_complete_item( $user_id, $item->id );
		if ( ! $complete->allowed && AccessReason::CONTENT_CONTROLLED === $complete->reason ) {
			return self::learner( $item, $block, $user_id, $settings, $questions );
		}
		$open = Services::gate()->can_open_item( $user_id, $item->id );
		if ( $open->allowed && $open->reason->is_staff() ) {
			return self::preview( $item, $block, $settings, $questions );
		}
		if ( AccessReason::NOT_LAUNCHED === $complete->reason ) {
			return self::wrap( $item, $block, 'locked', '<p class="rooster-lms-notice rooster-lms-quiz__locked" data-reason="' . esc_attr( $complete->reason->value ) . '">' . esc_html( Locks::launch_reason( $item->course_id ) ) . '</p>' );
		}
		if ( Locks::is_lock( $complete->reason ) ) {
			$text = AccessReason::LOCKED_PREREQUISITE === $complete->reason
				? Locks::prerequisites_html( $user_id, $item->course_id, Switcher::current() )
				: '';
			$text = '' !== $text ? $text : esc_html( Locks::item_reason( $complete->reason, $item, $user_id ) );
			$why = PathMarkup::item_rendered( $item->id ) ? '' : PathMarkup::item_full( Services::prerequisite_paths()->for_item( $user_id, $item->id, Switcher::current() ), Switcher::current() );
			return self::wrap( $item, $block, 'locked', QuizMarkup::intro( $settings, $questions ) . '<p class="rooster-lms-notice rooster-lms-quiz__locked" data-reason="' . esc_attr( $complete->reason->value ) . '">' . $text . '</p>' . $why );
		}
		if ( AccessReason::NOT_IN_PROGRAMME === $complete->reason ) {
			return self::wrap( $item, $block, 'unavailable', Markup::notice( __( 'This quiz is not part of your programme.', 'rooster-lms' ) ) );
		}
		if ( \RoosterLMS\Enrolment\AccessGate::read_only_reason( $complete->reason ) ) {
			if ( self::open_in_time( $user_id, $item ) ) {
				return self::learner( $item, $block, $user_id, $settings, $questions );
			}
			$text = AccessReason::COURSE_ARCHIVED === $complete->reason ? __( 'This course is archived: the quiz cannot be taken any more.', 'rooster-lms' ) : __( 'This run of the course has ended: the quiz cannot be taken any more.', 'rooster-lms' );
			return self::wrap( $item, $block, 'closed', QuizMarkup::intro( $settings, $questions ) . Markup::notice( $text ) );
		}
		if ( $questions > 0 && QuizTry::allowed( $user_id, $item ) ) {
			return self::try_it( $item, $block, $settings, $questions, true );
		}
		return self::wrap( $item, $block, 'not-enrolled', QuizMarkup::intro( $settings, $questions ) . Markup::notice( __( 'Enrol in the course to take this quiz.', 'rooster-lms' ) ) );
	}

	private static function open_in_time( int $user_id, Item $item ): bool {
		$enrolment = Learner::enrolment( $user_id, $item->course_id );
		$grace     = AttemptService::grace( $item->unit_id );
		foreach ( Services::attempt_repo()->for_learner( $user_id, $item->id, null === $enrolment ? 1 : $enrolment->cycle ) as $a ) {
			$deadline = null === $a->deadline_at ? null : strtotime( $a->deadline_at . ' UTC' );
			if ( AttemptStatus::OPEN === $a->status && ( null === $deadline || false === $deadline || $deadline + $grace >= Clock::timestamp() ) ) {
				return true;
			}
		}
		return false;
	}

	private static function learner( Item $item, ?\WP_Block $block, int $user_id, QuizSettings $settings, int $questions ): string {
		\RoosterLMS\UI\Assets::enqueue_quiz_report();
		$enrolment = Learner::enrolment( $user_id, $item->course_id );
		$cycle     = null === $enrolment ? 1 : $enrolment->cycle;
		$attempts  = Services::attempt_repo()->for_learner( $user_id, $item->id, $cycle );
		$grace     = AttemptService::grace( $item->unit_id );
		$now       = Clock::timestamp();
		$open      = null;
		$latest    = null;
		$used      = 0;
		$passed    = false;
		$best      = null;
		foreach ( $attempts as $a ) {
			if ( AttemptStatus::OPEN === $a->status ) {
				$deadline = null === $a->deadline_at ? null : strtotime( $a->deadline_at . ' UTC' );
				if ( null === $deadline || false === $deadline || $deadline + $grace >= $now ) {
					$open = $a;
				} else {
					++$used;
				}
				continue;
			}
			++$used;
			$latest = $a;
			if ( Services::learner_view()->hides( $a, $user_id ) ) {
				continue;
			}
			$passed = $passed || QuizResult::PASSED === $a->result;
			if ( AttemptStatus::GRADED === $a->status && null !== $a->score_pct ) {
				$best = null === $best ? $a->score_pct : max( $best, $a->score_pct );
			}
		}
		$policy = null === $open ? self::policy( $user_id, $item, $settings ) : Services::policy_resolver()->for_scope( $item->id, $open->org_id, $open->cohort_id );
		$max    = $policy->max_attempts;
		$left   = null === $max ? -1 : max( 0, $max - $used );
		$allowed = null === $open && ( 0 === $left || ( $passed && ! $settings->retake_after_pass ) ) && AllowanceReader::read( $user_id, $item->id, $cycle, $used );
		$left    = $allowed && 0 === $left ? 1 : $left;
		$intro   = QuizMarkup::intro( $settings, $questions, $used, $left, $best, null === $open ? null : AttemptRule::of( $open ), $max );
		if ( null !== $open ) {
			return Delivery::SEQUENTIAL === $open->delivery
				? self::sequential( $item, $block, $open, $intro, self::attempt_facts( $used, $max ) )
				: self::open_attempt( $item, $block, $open, $intro, self::attempt_facts( $used, $max ) );
		}
		$lang     = Switcher::current();
		$withheld = null !== $latest && Services::learner_view()->hides( $latest, $user_id );
		if ( null === $latest ) {
			$result = '';
		} elseif ( $withheld ) {
			$result = QuizStep::withheld( $latest );
		} else {
			$result = QuizStep::released_notice( $latest ) . QuizStep::last_feedback( $latest, $lang )
				. QuizMarkup::result( $latest, Services::review()->attempt( $latest, $lang, Services::review()->mode_for( $latest, $user_id ), false ) );
		}
		$result = \RoosterLMS\Blocks\Said::completion( $user_id, $item->course_id ) . $result;
		if ( '' !== $result ) {
			$result .= \RoosterLMS\UI\EarlyScripts::after( '', self::RESULT_FOCUS );
		}
		if ( $passed && ! $settings->retake_after_pass && ! $withheld && ! $allowed ) {
			return self::wrap( $item, $block, 'passed', $intro . Markup::notice( __( 'You have passed this quiz.', 'rooster-lms' ), 'success' ) . $result );
		}
		if ( null !== $latest && ! $withheld && AttemptStatus::NEEDS_REVIEW === $latest->status ) {
			return self::wrap( $item, $block, 'needs-review', $intro . Markup::notice( __( 'Your answers are waiting for grading.', 'rooster-lms' ) ) . $result );
		}
		if ( 0 === $left ) {
			return self::wrap( $item, $block, $withheld ? 'withheld' : 'exhausted', $intro . ( $withheld ? '' : Markup::notice( __( 'You have no attempts left.', 'rooster-lms' ) ) ) . $result );
		}
		if ( 0 === $questions ) {
			return self::wrap( $item, $block, 'unavailable', $intro . Markup::notice( __( 'This quiz has no questions yet.', 'rooster-lms' ) ) . $result );
		}
		$rules  = QuizStep::rules( $policy, $item->unit_id );
		$window = $policy->in_window( Clock::now() );
		if ( null !== $window ) {
			return self::wrap( $item, $block, $withheld ? 'withheld' : 'window', $intro . $rules . QuizStep::window_notice( $window, $policy ) . $result );
		}
		$label = 0 === $used ? __( 'Start quiz', 'rooster-lms' ) : __( 'Try again', 'rooster-lms' );
		$body  = $intro . $rules . ( $allowed ? Markup::notice( __( 'You may take this quiz once more.', 'rooster-lms' ) ) : '' )
			. '<p class="rooster-lms-quiz__actions"><button type="button" class="rooster-lms-button wp-element-button" data-wp-on--click="actions.start"'
			. ' data-wp-bind--disabled="context.busy" data-wp-bind--aria-busy="context.busy">' . esc_html( $label ) . '</button></p>'
			. '<p class="rooster-lms-message" role="alert" data-wp-text="context.error"></p>'
			. $result;
		return self::interactive(
			$item,
			$block,
			$withheld ? 'withheld' : 'ready',
			$body,
			array(
				'itemId' => $item->id,
			)
		);
	}

	private static function policy( int $user_id, Item $item, QuizSettings $settings ): EffectivePolicy {
		if ( PolicyRepository::any() || ! $settings->policy->is_empty() ) {
			return Services::policy_resolver()->for_learner( $user_id, $item->id );
		}
		return Services::policy_resolver()->for_scope( $item->id, 0, 0 );
	}

	private static function sequential( Item $item, ?\WP_Block $block, Attempt $attempt, string $intro, array $facts = array() ): string {
		$step = QuizStep::step( $attempt, Services::sequential()->step_for( $attempt, Switcher::current() ), Switcher::current() );
		$body = $intro . $step['html']
			. '<p class="rooster-lms-message rooster-lms-quiz__notice" role="status" aria-live="polite" data-wp-text="context.notice"></p>'
			. '<p class="rooster-lms-message" role="alert" data-wp-text="context.error"></p>';
		return self::interactive(
			$item,
			$block,
			'open',
			$body,
			array_merge(
				array(
					'itemId'    => $item->id,
					'attemptId' => $attempt->id,
					'token'     => $attempt->token,
					'submitted' => false,
				),
				$facts,
				$step['context']
			),
			array(
				'data-delivery'         => 'sequential',
				'data-step'             => $step['key'],
				'data-wp-key'           => 'rooster-lms-quiz-' . $step['key'],
				'data-wp-router-region' => 'rooster-lms-quiz-' . $item->id,
			)
		);
	}

	private static function open_attempt( Item $item, ?\WP_Block $block, Attempt $attempt, string $intro, array $facts = array() ): string {
		$versions  = AttemptRepository::pinned_order( $attempt->unit_id, Services::attempt_repo()->answers( $attempt->id ) );
		$lang      = '' !== $attempt->lang ? $attempt->lang : Switcher::current();
		$view      = Services::quiz_repo()->view( $attempt->unit_id, $lang, $attempt->token, array_keys( $versions ), $versions );
		$form      = QuizMarkup::form( $view, QuizMarkup::gap_uuids( $view, $versions ), false, array( 'widgets' => Services::quizzes()->settings( $attempt->unit_id )->widgets ) );
		$remaining = -1;
		$timer     = '';
		if ( null !== $attempt->deadline_at ) {
			$deadline  = strtotime( $attempt->deadline_at . ' UTC' );
			$remaining = false === $deadline ? 0 : max( 0, $deadline - Clock::timestamp() );
			$timer     = QuizMarkup::timer( $remaining );
		}
		$body = $intro . $timer
			. '<form class="rooster-lms-quiz__form" method="post" action="" novalidate data-wp-on--submit="actions.submit" data-wp-on--change="actions.saveDraft" data-wp-on--input="actions.saveDraft" data-wp-init="callbacks.init">'
			. $form['html']
			. '<p class="rooster-lms-quiz__actions"><button type="submit" class="rooster-lms-button wp-element-button" data-wp-bind--disabled="context.busy" data-wp-bind--aria-busy="context.busy">' . esc_html__( 'Submit answers', 'rooster-lms' ) . '</button></p>'
			. '<p class="rooster-lms-message rooster-lms-quiz__notice" role="status" aria-live="polite" data-wp-text="context.notice"></p>'
			. '<p class="rooster-lms-message" role="alert" data-wp-text="context.error"></p>'
			. '</form>';
		return self::interactive(
			$item,
			$block,
			'open',
			$body,
			array(
				'itemId'    => $item->id,
				'attemptId' => $attempt->id,
				'token'     => $attempt->token,
				'remaining' => $remaining,
				'timeText'  => $remaining >= 0 ? QuizMarkup::clock( $remaining ) : '',
				'submitted' => false,
				'order'     => (object) $form['order'],
			) + $facts
		);
	}

	private static function attempt_facts( int $used, ?int $max ): array {
		return array(
			'attemptNo'   => $used + 1,
			'attemptsMax' => null === $max ? 0 : max( 0, $max ),
		);
	}

	private static function preview( Item $item, ?\WP_Block $block, QuizSettings $settings, int $questions ): string {
		$versions = array();
		foreach ( Services::quiz_repo()->questions( $item->unit_id ) as $q ) {
			$versions[ (int) $q['id'] ] = (int) $q['version_id'];
		}
		$view = Services::quiz_repo()->view( $item->unit_id, Switcher::current(), 'preview:' . $item->unit_id );
		$form = QuizMarkup::form( $view, QuizMarkup::gap_uuids( $view, $versions ), true );
		return self::wrap(
			$item,
			$block,
			'preview',
			QuizMarkup::intro( $settings, $questions )
				. Markup::notice( __( 'Preview: this is what learners answer. Nothing is saved here.', 'rooster-lms' ) )
				. '<div class="rooster-lms-quiz__form is-preview">' . $form['html'] . '</div>'
		);
	}

	private static function try_it( Item $item, ?\WP_Block $block, QuizSettings $settings, int $questions, bool $member ): string {
		$view   = QuizTry::view( $item->unit_id, Switcher::current() );
		$form   = QuizMarkup::form( $view, QuizMarkup::gap_uuids( $view, QuizTry::versions( $item->unit_id ) ), false, array( 'widgets' => $settings->widgets ) );
		$notice = $member
			? Markup::notice( __( 'Try this quiz: your answers are checked, nothing is saved. Enrol in the course to take it for real.', 'rooster-lms' ) )
			: Markup::notice( __( 'Try this quiz: your answers are checked, nothing is saved. Log in and enrol to take it for real.', 'rooster-lms' ) )
				. Markup::login_prompt( __( 'Already enrolled?', 'rooster-lms' ) );
		$body   = QuizMarkup::intro( $settings, $questions ) . $notice
			. '<form class="rooster-lms-quiz__form" method="post" action="" novalidate data-wp-on--submit="actions.submit">'
			. $form['html']
			. '<p class="rooster-lms-quiz__actions"><button type="submit" class="rooster-lms-button wp-element-button" data-wp-bind--disabled="context.busy" data-wp-bind--aria-busy="context.busy">' . esc_html__( 'Check my answers', 'rooster-lms' ) . '</button></p>'
			. '<p class="rooster-lms-message rooster-lms-quiz__notice" role="status" aria-live="polite" data-wp-text="context.notice"></p>'
			. '<p class="rooster-lms-message" role="alert" data-wp-text="context.error"></p>'
			. '</form>'
			. '<div class="rooster-lms-quiz__try-result" data-rl-try-result aria-live="polite" hidden></div>';
		return self::interactive(
			$item,
			$block,
			'try',
			$body,
			array(
				'itemId'    => $item->id,
				'submitted' => false,
				'order'     => (object) $form['order'],
			)
		);
	}

	private static function interactive( Item $item, ?\WP_Block $block, string $state, string $body, array $context, array $extra = array() ): string {
		Interactivity::quiz_config( 'try' === $state );
		BlockRegistry::enqueue_view_module( 'quiz' );
		$context = array_merge(
			array(
				'state'    => $state,
				'busy'     => false,
				'error'    => '',
				'notice'   => '',
				'messages' => self::messages(),
			),
			$context
		);
		$wrapper = Markup::wrapper(
			'quiz',
			$block,
			array_merge(
				array(
					'data-wp-interactive' => Interactivity::QUIZ_STORE,
					'data-item'           => $item->id,
					'data-state'          => $state,
					'data-mode'           => Services::quizzes()->settings( $item->unit_id )->mode->slug(),
				),
				$extra
			)
		);
		return '<div ' . $wrapper . ' ' . wp_interactivity_data_wp_context( $context ) . '>' . $body . '</div>';
	}

	private static function wrap( Item $item, ?\WP_Block $block, string $state, string $body ): string {
		return '<div ' . Markup::wrapper(
			'quiz',
			$block,
			array(
				'data-item'  => $item->id,
				'data-state' => $state,
				'data-mode'  => Services::quizzes()->settings( $item->unit_id )->mode->slug(),
			)
		) . '>' . $body . '</div>';
	}

	public static function messages(): array {
		return array_merge(
			Interactivity::messages(),
			array(
				'confirm'      => __( 'Submit your answers?', 'rooster-lms' ),
				/* translators: 1: questions answered, 2: questions in the quiz */
				'answeredOf'   => __( 'You have answered %1$d of %2$d questions.', 'rooster-lms' ),
				/* translators: 1: this attempt's number, 2: the attempts allowed */
				'attemptOf'    => __( 'This is attempt %1$d of %2$d.', 'rooster-lms' ),
				'final'        => __( 'You cannot change your answers afterwards.', 'rooster-lms' ),
				'submitLabel'  => __( 'Submit answers', 'rooster-lms' ),
				'keepGoing'    => __( 'Keep answering', 'rooster-lms' ),
				'skipLabel'    => __( 'Go on without an answer', 'rooster-lms' ),
				'timeUp'       => __( 'Time is up: your answers are being submitted.', 'rooster-lms' ),
				'submitting'   => __( 'Submitting…', 'rooster-lms' ),
				'starting'     => __( 'Starting…', 'rooster-lms' ),
				'confirmEmpty' => __( 'You have not answered this question. Go on without an answer?', 'rooster-lms' ),
				'unanswered'   => __( 'Some questions have no answer. Finish the quiz anyway?', 'rooster-lms' ),
				'questionUp'   => __( 'Time is up for this question.', 'rooster-lms' ),
				'sending'      => __( 'Saving your answer…', 'rooster-lms' ),
				'warn60'       => __( 'One minute left for this question.', 'rooster-lms' ),
				'warn20'       => __( '20 seconds left for this question.', 'rooster-lms' ),
				'warn10'       => __( '10 seconds left for this question.', 'rooster-lms' ),
				'requiredQuiz' => __( 'Answer the questions marked as required before you go on.', 'rooster-lms' ),
				'checking'     => __( 'Checking your answers…', 'rooster-lms' ),
				'hint'         => __( 'Hint', 'rooster-lms' ),
			)
		);
	}
}
