<?php

namespace RoosterLMS\Assessment\Reports;

use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Assessment\AnswerVerdict;
use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\AttemptRepository;
use RoosterLMS\Assessment\GradeResult;
use RoosterLMS\Assessment\QuestionKey;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuestionView;

defined( 'ABSPATH' ) || exit;

final class ReviewExtras {

	public const CORRECT_ACTION = 'rooster_lms_correct_answer';

	public const EDIT_FORM = 'rooster-lms-edit-answers';

	public static function anchor( int $question_id ): string {
		return 'rooster-lms-q-' . $question_id;
	}

	public static function learner_box( Attempt $a, int $question_id, ?array $report ): string {
		$h    = '<div class="rooster-lms-report" data-rl-report-box="' . esc_attr( (string) $question_id ) . '">';
		$h   .= null === $report ? '' : self::status_html( $report );
		$open = null !== $report && ReportStatus::OPEN->value === (int) $report['status'];
		if ( ! $open ) {
			$label = 0 === $question_id ? __( 'Report a problem with this attempt', 'rooster-lms' ) : __( 'Report a problem', 'rooster-lms' );
			$h    .= '<button type="button" class="rooster-lms-report__open" data-rl-report-open="1" data-attempt="' . esc_attr( (string) $a->id ) . '" data-question="' . esc_attr( (string) $question_id ) . '" aria-haspopup="dialog">' . esc_html( $label ) . '</button>';
		}
		return $h . '</div>';
	}

	public static function status_html( array $report ): string {
		$status = ReportStatus::tryFrom( (int) $report['status'] ) ?? ReportStatus::OPEN;
		$reason = ReportReason::tryFrom( (int) $report['reason'] ) ?? ReportReason::OTHER;
		/* translators: 1: the reason picked, 2: the report's status (Open, Answered, Closed). */
		$h = '<p class="rooster-lms-report__status" role="status" data-status="' . esc_attr( \RoosterLMS\UI\States::word( $status->slug() ) ) . '">' . esc_html( sprintf( __( 'You reported: %1$s · %2$s', 'rooster-lms' ), $reason->label(), $status->label() ) ) . '</p>';
		if ( '' !== (string) ( $report['reply'] ?? '' ) ) {
			$h .= '<div class="rooster-lms-report__reply"><span class="rooster-lms-review__mark">' . esc_html__( 'Reply from staff:', 'rooster-lms' ) . '</span> ' . nl2br( esc_html( (string) $report['reply'] ) ) . '</div>';
		}
		return $h;
	}

	public static function corrected_note( ?array $correction ): string {
		$reason = null === $correction ? '' : (string) $correction['reason'];
		return '<p class="rooster-lms-review__corrected">' . ( \RoosterLMS\UI\Ui::kit_badge( __( 'Corrected by staff', 'rooster-lms' ), 'secondary' ) ?? '<span class="rooster-lms-badge">' . esc_html__( 'Corrected by staff', 'rooster-lms' ) . '</span>' )
			. ( '' !== $reason ? ' ' . esc_html( $reason ) : '' ) . '</p>';
	}

	public static function details( QuestionView $q, array $diag, GradeResult $g ): string {
		$stored   = is_array( $diag['stored'] ?? null ) ? $diag['stored'] : array();
		$flags    = (int) ( $diag['flags'] ?? 0 );
		$imported = 0 !== ( $flags & AttemptRepository::FLAG_IMPORTED ) || ! empty( $stored['imported'] );
		$shown    = (int) ( $diag['shown_no'] ?? 0 );
		$current  = $diag['current_no'] ?? null;
		$rows     = array();
		$rows[]   = array(
			__( 'Version answered', 'rooster-lms' ),
			null === $current
				/* translators: %s: version number. */
				? sprintf( __( 'Version %s', 'rooster-lms' ), number_format_i18n( $shown ) )
				/* translators: 1: the version the learner answered, 2: the question's current version. */
				: sprintf( __( 'Version %1$s (now version %2$s)', 'rooster-lms' ), number_format_i18n( $shown ), number_format_i18n( (int) $current ) ),
		);
		if ( (int) ( $diag['graded_no'] ?? 0 ) !== $shown ) {
			/* translators: %s: version number. */
			$rows[] = array( __( 'Graded on', 'rooster-lms' ), sprintf( __( 'Version %s', 'rooster-lms' ), number_format_i18n( (int) $diag['graded_no'] ) ) );
		}
		$rows[] = array( __( 'Verdict and points', 'rooster-lms' ), $g->verdict->label() . ' · ' . \RoosterLMS\Assessment\ReviewRenderer::points_label( $g ) );
		$rows[] = array( __( 'Imported', 'rooster-lms' ), $imported ? __( 'Yes', 'rooster-lms' ) : __( 'No', 'rooster-lms' ) );
		$words  = self::response_words( $q, $stored );
		$rows[] = array( __( 'Stored answer', 'rooster-lms' ), '' !== $words ? $words : __( 'Nothing stored', 'rooster-lms' ) );
		$marks  = array();
		if ( 0 !== ( $flags & AttemptRepository::FLAG_AWARDED ) ) {
			$marks[] = __( 'Full points awarded', 'rooster-lms' );
		}
		if ( 0 !== ( $flags & AttemptRepository::FLAG_TIMED_OUT ) ) {
			$marks[] = __( 'Timed out', 'rooster-lms' );
		}
		if ( 0 !== ( $flags & AttemptRepository::FLAG_CORRECTED ) ) {
			$marks[] = __( 'Corrected by staff', 'rooster-lms' );
		}
		$rows[] = array( __( 'Flags', 'rooster-lms' ), array() === $marks ? __( 'None', 'rooster-lms' ) : implode( ', ', $marks ) );
		$why    = self::why( $q, $stored, $flags, $imported, $shown, $current );
		$h      = '' !== $why ? '<p class="rooster-lms-answer-details__why">' . esc_html( $why ) . '</p>' : '';
		$h     .= '<dl class="rooster-lms-answer-details__list">';
		foreach ( $rows as $row ) {
			$h .= '<dt>' . esc_html( $row[0] ) . '</dt><dd>' . esc_html( $row[1] ) . '</dd>';
		}
		return \RoosterLMS\UI\Fold::html(
			__( 'Answer details', 'rooster-lms' ),
			$h . '</dl>',
			array(
				'class' => 'rooster-lms-answer-details',
				'attrs' => array( 'data-rl-answer-details' => (string) $q->id ),
			)
		);
	}

	private static function why( QuestionView $q, array $stored, int $flags, bool $imported, int $shown, ?int $current ): string {
		$parts = array();
		if ( $imported && RecordedAnswer::undecoded( $stored ) ) {
			$parts[] = '' === RecordedAnswer::text( (string) ( $stored['raw'] ?? '' ) )
				? __( 'Imported without a recorded answer: there is nothing to mark.', 'rooster-lms' )
				: __( 'Imported answer whose recorded text matches none of the options of the version answered, so no option is marked; the recorded text is shown instead and the imported verdict stands.', 'rooster-lms' );
		} elseif ( 0 !== ( $flags & AttemptRepository::FLAG_TIMED_OUT ) ) {
			$parts[] = __( 'The time for this question ran out before an answer was given.', 'rooster-lms' );
		} elseif ( '' === self::response_words( $q, $stored ) ) {
			$parts[] = __( 'The learner gave no answer.', 'rooster-lms' );
		}
		if ( null !== $current && $current !== $shown ) {
			$parts[] = __( 'The question has changed since this attempt: the review shows the version the learner answered.', 'rooster-lms' );
		}
		return implode( ' ', $parts );
	}

	public static function response_words( QuestionView $q, array $response ): string {
		$labels = array();
		foreach ( $q->options as $o ) {
			$labels[ $o->uuid ] = self::plain( $o->label );
		}
		$targets = array();
		foreach ( $q->targets as $o ) {
			$targets[ $o->uuid ] = self::plain( $o->label );
		}
		if ( isset( $response['o'] ) ) {
			$out = array();
			foreach ( (array) $response['o'] as $uuid ) {
				$out[] = $labels[ (string) $uuid ] ?? '?';
			}
			return implode( QuestionType::ORDER === $q->type ? ' → ' : ' · ', $out );
		}
		if ( isset( $response['m'] ) && is_array( $response['m'] ) ) {
			$out = array();
			foreach ( $response['m'] as $left => $right ) {
				$out[] = ( $labels[ (string) $left ] ?? '?' ) . ' → ' . ( $targets[ (string) $right ] ?? '?' );
			}
			return implode( ' · ', $out );
		}
		if ( isset( $response['g'] ) && is_array( $response['g'] ) ) {
			return implode( ' · ', array_map( 'strval', $response['g'] ) );
		}
		if ( isset( $response['t'] ) ) {
			return (string) $response['t'];
		}
		if ( isset( $response['r'] ) ) {
			return (string) (int) $response['r'];
		}
		if ( isset( $response['z'] ) && is_array( $response['z'] ) ) {
			$out = array();
			foreach ( $response['z'] as $zone => $label ) {
				$out[] = ( $labels[ (string) $zone ] ?? '?' ) . ' → ' . ( $targets[ (string) $label ] ?? '?' );
			}
			return implode( ' · ', $out );
		}
		if ( isset( $response['w'] ) && is_array( $response['w'] ) ) {
			$parts = \RoosterLMS\Assessment\MarkWords::clean_parts( $q->meta['words'] ?? null );
			return implode( ' · ', array_map( static fn( $i ): string => (string) ( $parts[ 2 * (int) $i + 1 ] ?? '?' ), $response['w'] ) );
		}
		if ( isset( $response['p'] ) || isset( $response['k'] ) ) {
			$out = array();
			if ( is_array( $response['p'] ?? null ) && array() !== $response['p'] ) {
				$out[] = sprintf(
					/* translators: %s: clicks on the image. */
					_n( '%s click', '%s clicks', count( $response['p'] ), 'rooster-lms' ),
					number_format_i18n( count( $response['p'] ) )
				);
			}
			foreach ( (array) ( $response['k'] ?? array() ) as $uuid ) {
				$out[] = $labels[ (string) $uuid ] ?? '?';
			}
			return implode( ' · ', $out );
		}
		if ( RecordedAnswer::undecoded( $response ) ) {
			return RecordedAnswer::text( (string) ( $response['raw'] ?? '' ) );
		}
		return '';
	}

	public static function correction_form( Attempt $a, QuestionView $q, array $stored, QuestionKey $key, float $max, int $report_id ): string {
		$base   = 'rl-correct-' . $q->id;
		$editor = ! in_array( $key->type, array( QuestionType::ESSAY, QuestionType::RATING ), true );
		$h      = AdminPost::form(
			self::CORRECT_ACTION,
			$a->id,
			array(
				'question' => $q->id,
				'report'   => $report_id,
			),
			'rooster-lms-correct__form'
		);
		if ( RecordedAnswer::undecoded( $stored ) ) {
			$raw = RecordedAnswer::text( (string) ( $stored['raw'] ?? '' ) );
			$h  .= '<p class="rooster-lms-correct__raw"><span class="rooster-lms-review__mark">' . esc_html__( 'Your answer as recorded:', 'rooster-lms' ) . '</span> ' . esc_html( '' !== $raw ? $raw : __( 'No answer', 'rooster-lms' ) ) . '</p>';
		}
		$choices = '<div class="rooster-lms-correct__choices">';
		if ( $editor ) {
			$choices .= '<label class="rooster-lms-correct__choice"><input type="radio" name="mode" value="response" checked="checked" /> <span>' . esc_html__( 'Change the answer and grade it again', 'rooster-lms' ) . '</span></label>';
		}
		$choices .= '<label class="rooster-lms-correct__choice"><input type="radio" name="mode" value="manual"' . ( $editor ? '' : ' checked="checked"' ) . ' /> <span>' . esc_html__( 'Set the verdict and points', 'rooster-lms' ) . '</span></label></div>';
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			$body = AdminPost::fields(
				self::CORRECT_ACTION,
				$a->id,
				array(
					'question' => $q->id,
					'report'   => $report_id,
				)
			);
			if ( RecordedAnswer::undecoded( $stored ) ) {
				$raw   = RecordedAnswer::text( (string) ( $stored['raw'] ?? '' ) );
				$body .= '<p class="rooster-lms-correct__raw"><span class="rooster-lms-review__mark">' . esc_html__( 'Your answer as recorded:', 'rooster-lms' ) . '</span> ' . esc_html( '' !== $raw ? $raw : __( 'No answer', 'rooster-lms' ) ) . '</p>';
			}
			$rows = \RoosterLMS\UI\Ui::field( __( 'How to correct it', 'rooster-lms' ), $choices, array( 'class' => 'rooster-lms-correct__mode' ) );
			if ( $editor ) {
				$rows .= \RoosterLMS\UI\Ui::field( __( 'The answer', 'rooster-lms' ), self::response_fields( $base, $q, $stored, $key ), array( 'class' => 'rooster-lms-correct__panel rooster-lms-correct__response' ) );
			}
			$rows  .= self::verdict_row( $base, __( 'Verdict and points', 'rooster-lms' ), 'verdict', 'points', '', $max, $max );
			$body  .= \RoosterLMS\UI\Ui::kit_fields( $rows );
			$body  .= self::closing_fields( $base . '-reason', __( 'Reason (required for a manual verdict; the learner sees it)', 'rooster-lms' ), __( 'The attempt\'s score and result are recomputed under the rules it was taken with. A newly passed quiz completes its lesson; nothing is ever uncompleted.', 'rooster-lms' ), '' );
			$dialog = $base . '-dialog';
			return '<div class="rooster-lms-correct-open" data-rl-correct="' . esc_attr( (string) $q->id ) . '">' . \RoosterLMS\UI\Ui::button(
				__( 'Correct this answer', 'rooster-lms' ),
				'outline',
				array(
					'size'           => 'sm',
					'data-ra-dialog' => $dialog,
					'aria-haspopup'  => 'dialog',
				)
			) . \Rooster\Admin\Ui::dialog(
				$dialog,
				__( 'Correct this answer', 'rooster-lms' ),
				'<div class="rooster-lms-correct__form">' . $body . '</div>',
				array(
					'confirm' => __( 'Save the correction', 'rooster-lms' ),
					'form'    => array(
						'method' => 'post',
						'action' => admin_url( 'admin-post.php' ),
					),
					'wide'    => true,
					'class'   => 'rooster-lms',
				)
			) . '</div>';
		}
		$h .= '<fieldset class="rooster-lms-correct__mode"><legend class="rooster-lms-field__label">' . esc_html__( 'How to correct it', 'rooster-lms' ) . '</legend>' . $choices . '</fieldset>';
		if ( $editor ) {
			$h .= '<fieldset class="rooster-lms-correct__panel rooster-lms-correct__response"><legend class="rooster-lms-field__label">' . esc_html__( 'The answer', 'rooster-lms' ) . '</legend>' . self::response_fields( $base, $q, $stored, $key ) . '</fieldset>';
		}
		$h .= '<fieldset class="rooster-lms-correct__panel rooster-lms-correct__manual"><legend class="rooster-lms-field__label">' . esc_html__( 'Verdict and points', 'rooster-lms' ) . '</legend>';
		$h .= self::verdict_fields( $base, 'verdict', 'points', '', $max, $max );
		$h .= '</fieldset>';
		$h .= self::closing_fields( $base . '-reason', __( 'Reason (required for a manual verdict; the learner sees it)', 'rooster-lms' ), __( 'The attempt\'s score and result are recomputed under the rules it was taken with. A newly passed quiz completes its lesson; nothing is ever uncompleted.', 'rooster-lms' ), __( 'Save the correction', 'rooster-lms' ) );
		return \RoosterLMS\UI\Fold::html(
			__( 'Correct this answer', 'rooster-lms' ),
			$h . '</form>',
			array(
				'class' => 'rooster-lms-correct',
				'attrs' => array( 'data-rl-correct' => (string) $q->id ),
			)
		);
	}

	private static function verdict_fields( string $base, string $verdict, string $points, string $blank, float $max, float $value ): string {
		/* translators: %s: the question's points. */
		$range = sprintf( __( '0 to %s', 'rooster-lms' ), number_format_i18n( $max, floor( $max ) === $max ? 0 : 2 ) );
		$h     = '<div class="rooster-lms-form-row rooster-lms-correct__verdict">';
		$h .= '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="' . esc_attr( $base . '-verdict' ) . '">' . esc_html__( 'Verdict', 'rooster-lms' ) . '</label><select class="rooster-lms-select" id="' . esc_attr( $base . '-verdict' ) . '" name="' . esc_attr( $verdict ) . '">';
		if ( '' !== $blank ) {
			$h .= '<option value="">' . esc_html( $blank ) . '</option>';
		}
		foreach ( array( AnswerVerdict::CORRECT, AnswerVerdict::PARTIAL, AnswerVerdict::WRONG ) as $choice ) {
			$h .= '<option value="' . esc_attr( $choice->slug() ) . '">' . esc_html( $choice->label() ) . '</option>';
		}
		$h .= '</select></p>';
		$h .= '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="' . esc_attr( $base . '-points' ) . '">' . esc_html__( 'Points', 'rooster-lms' ) . '</label><span class="rooster-lms-correct__points"><input type="number" class="rooster-lms-input" id="' . esc_attr( $base . '-points' ) . '" name="' . esc_attr( $points ) . '" min="0" max="' . esc_attr( (string) $max ) . '" step="0.01" value="' . esc_attr( (string) $value ) . '" />';
		$h .= '<span class="rooster-lms-field__help">' . esc_html( $range ) . '</span></span></p>';
		return $h . '</div>';
	}

	private static function verdict_row( string $base, string $label, string $verdict, string $points, string $blank, float $max, float $value ): string {
		/* translators: %s: the question's points. */
		$range   = sprintf( __( '0 to %s', 'rooster-lms' ), number_format_i18n( $max, floor( $max ) === $max ? 0 : 2 ) );
		$options = '' !== $blank ? '<option value="">' . esc_html( $blank ) . '</option>' : '';
		foreach ( array( AnswerVerdict::CORRECT, AnswerVerdict::PARTIAL, AnswerVerdict::WRONG ) as $choice ) {
			$options .= '<option value="' . esc_attr( $choice->slug() ) . '">' . esc_html( $choice->label() ) . '</option>';
		}
		return \Rooster\Admin\Ui::field_row(
			array(
				'id'    => $base . '-verdict-points',
				'label' => $label,
				'class' => 'rooster-lms-correct__panel rooster-lms-correct__manual',
				'help'  => $range,
				'parts' => array(
					array(
						'label'   => __( 'Verdict', 'rooster-lms' ),
						'id'      => $base . '-verdict',
						'control' => '<select class="' . esc_attr( \RoosterLMS\UI\Ui::select_class() ) . '" id="' . esc_attr( $base . '-verdict' ) . '" name="' . esc_attr( $verdict ) . '">' . $options . '</select>',
					),
					array(
						'label'   => __( 'Points', 'rooster-lms' ),
						'id'      => $base . '-points',
						'control' => '<input type="number" class="' . esc_attr( \RoosterLMS\UI\Ui::input_class( 'rooster-lms-input', array( 'short' => true ) ) ) . '" id="' . esc_attr( $base . '-points' ) . '" name="' . esc_attr( $points ) . '" min="0" max="' . esc_attr( (string) $max ) . '" step="0.01" value="' . esc_attr( (string) $value ) . '" />',
					),
				),
			)
		);
	}

	private static function closing_fields( string $id, string $label, string $help, string $button ): string {
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			return \RoosterLMS\UI\Ui::kit_fields( (string) \RoosterLMS\UI\Ui::kit_field( $label, '<textarea class="' . esc_attr( \RoosterLMS\UI\Ui::textarea_class() ) . '" id="' . esc_attr( $id ) . '" name="reason" rows="3" maxlength="' . esc_attr( (string) AnswerCorrections::REASON_MAX ) . '" dir="auto"></textarea>', array( 'for' => $id ) ) )
				. '<p class="rooster-lms-correct__notify">' . \RoosterLMS\UI\Ui::check( '<input type="checkbox" name="notify" value="1" />', esc_html__( 'Tell the learner', 'rooster-lms' ) ) . '</p>'
				. '<div class="rooster-lms-correct__actions"><p class="description">' . esc_html( $help ) . '</p>' . ( '' !== $button ? \RoosterLMS\UI\Ui::button( $button, 'primary', array( 'type' => 'submit' ) ) : '' ) . '</div>';
		}
		$h  = '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		$h .= '<textarea class="rooster-lms-textarea" id="' . esc_attr( $id ) . '" name="reason" rows="3" maxlength="' . esc_attr( (string) AnswerCorrections::REASON_MAX ) . '" dir="auto"></textarea></p>';
		$h .= '<p class="rooster-lms-correct__notify"><label><input type="checkbox" name="notify" value="1" /> <span>' . esc_html__( 'Tell the learner', 'rooster-lms' ) . '</span></label></p>';
		$h .= '<div class="rooster-lms-correct__actions"><p class="rooster-lms-field__help">' . esc_html( $help ) . '</p>';
		return $h . \RoosterLMS\UI\Ui::button( $button, 'primary', array( 'type' => 'submit' ) ) . '</div>';
	}

	public static function editable( QuestionKey $key ): bool {
		return ! in_array( $key->type, array( QuestionType::ESSAY, QuestionType::RATING ), true );
	}

	public static function edit_form( Attempt $a, array $rows, int $report ): string {
		$kit = \RoosterLMS\UI\Ui::kit_markup() && class_exists( '\Rooster\Admin\Ui' );
		$h = $kit
			? '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-edit-answers" id="' . esc_attr( self::EDIT_FORM ) . '">' . AdminPost::fields( \RoosterLMS\Admin\Reports\ReportsPage::EDIT_ACTION, $a->id, array( 'report' => $report ) )
			: AdminPost::form( \RoosterLMS\Admin\Reports\ReportsPage::EDIT_ACTION, $a->id, array( 'report' => $report ), 'rooster-lms-edit-answers' );
		$n = 0;
		foreach ( $rows as $row ) {
			$q      = $row['view'];
			$key    = $row['key'];
			$stored = is_array( $row['diag']['stored'] ?? null ) ? $row['diag']['stored'] : array();
			$max    = (float) $row['grade']->max_points;
			$base   = 'rl-edit-' . $q->id;
			$prefix = 'answers[' . $q->id . ']';
			++$n;
			/* translators: %s: question number. */
			$h .= '<fieldset class="rooster-lms-edit-answers__question rooster-lms-review__question" id="' . esc_attr( self::anchor( $q->id ) ) . '" data-question="' . esc_attr( (string) $q->id ) . '" data-verdict="' . esc_attr( $row['grade']->verdict->slug() ) . '"><legend>' . esc_html( sprintf( __( 'Question %s', 'rooster-lms' ), number_format_i18n( $n ) ) ) . '</legend>';
			$h .= '<div class="rooster-lms-review__text">' . wp_kses_post( $q->text ) . '</div>';
			$h .= '<p class="rooster-lms-review__points">' . esc_html( \RoosterLMS\Assessment\ReviewRenderer::points_label( $row['grade'] ) ) . ' <span class="rooster-lms-review__verdict">' . esc_html( $row['grade']->verdict->label() ) . '</span></p>';
			if ( RecordedAnswer::undecoded( $stored ) ) {
				$raw = RecordedAnswer::text( (string) ( $stored['raw'] ?? '' ) );
				$h  .= '<p class="rooster-lms-correct__raw"><span class="rooster-lms-review__mark">' . esc_html__( 'Your answer as recorded:', 'rooster-lms' ) . '</span> ' . esc_html( '' !== $raw ? $raw : __( 'No answer', 'rooster-lms' ) ) . '</p>';
			}
			if ( null !== $key && self::editable( $key ) ) {
				$h .= '<input type="hidden" name="' . esc_attr( $prefix . '[editable]' ) . '" value="1" />';
				$h .= '<div class="rooster-lms-correct__response">' . self::response_fields( $base, $q, $stored, $key, $prefix . '[response]' ) . '</div>';
			}
			$blank = null !== $key && self::editable( $key ) ? __( 'Grade the answer above', 'rooster-lms' ) : __( 'Keep it', 'rooster-lms' );
			if ( $kit ) {
				$h .= \RoosterLMS\UI\Ui::kit_fields( self::verdict_row( $base, __( 'Or set the verdict', 'rooster-lms' ), $prefix . '[verdict]', $prefix . '[points]', $blank, $max, (float) ( $row['grade']->points ?? 0 ) ) ) . '</fieldset>';
				continue;
			}
			$verdict = self::verdict_fields( $base, $prefix . '[verdict]', $prefix . '[points]', $blank, $max, (float) ( $row['grade']->points ?? 0 ) );
			$h      .= '<div class="rooster-lms-correct__panel rooster-lms-correct__manual"><p class="rooster-lms-field__label rooster-lms-correct__title">' . esc_html__( 'Or set the verdict', 'rooster-lms' ) . '</p>' . $verdict . '</div></fieldset>';
		}
		$h .= self::closing_fields( 'rl-edit-reason', __( 'Reason (required when you set a verdict; the learner sees it)', 'rooster-lms' ), __( 'Only the answers you change are corrected. The attempt\'s score and result are then recomputed once, under the rules it was taken with. A newly passed quiz completes its lesson; nothing is ever uncompleted.', 'rooster-lms' ), $kit ? '' : __( 'Save the answers', 'rooster-lms' ) );
		return $h . '</form>';
	}

	public static function edit_save_button(): string {
		return \RoosterLMS\UI\Ui::button(
			__( 'Save the answers', 'rooster-lms' ),
			'primary',
			array(
				'type' => 'submit',
				'form' => self::EDIT_FORM,
			)
		);
	}

	private static function response_fields( string $base, QuestionView $q, array $stored, QuestionKey $key, string $name = 'response' ): string {
		$h = '';
		switch ( $key->type ) {
			case QuestionType::SINGLE:
			case QuestionType::TRUE_FALSE:
			case QuestionType::MULTIPLE:
				$multi  = QuestionType::MULTIPLE === $key->type;
				$chosen = array_map( 'strval', (array) ( $stored['o'] ?? array() ) );
				foreach ( $q->options as $o ) {
					$h .= '<label class="rooster-lms-correct__option"><input type="' . ( $multi ? 'checkbox' : 'radio' ) . '" name="' . esc_attr( $name . ( $multi ? '[o][]' : '[o]' ) ) . '" value="' . esc_attr( $o->uuid ) . '"' . ( in_array( $o->uuid, $chosen, true ) ? ' checked="checked"' : '' ) . ' /> ' . esc_html( self::plain( $o->label ) ) . '</label>';
				}
				break;
			case QuestionType::ORDER:
				$order = array_map( 'strval', (array) ( $stored['o'] ?? array() ) );
				foreach ( array_values( $q->options ) as $i => $o ) {
					$id = $base . '-order-' . $i;
					/* translators: %s: a position in the order (1, 2, 3...). */
					$h   .= '<p><label for="' . esc_attr( $id ) . '">' . esc_html( sprintf( __( 'Position %s', 'rooster-lms' ), number_format_i18n( $i + 1 ) ) ) . '</label> <select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name . '[o][]' ) . '">';
					$pick = $order[ $i ] ?? '';
					foreach ( $q->options as $choice ) {
						$h .= '<option value="' . esc_attr( $choice->uuid ) . '"' . selected( $pick, $choice->uuid, false ) . '>' . esc_html( self::plain( $choice->label ) ) . '</option>';
					}
					$h .= '</select></p>';
				}
				break;
			case QuestionType::MATCH:
				$pairs = is_array( $stored['m'] ?? null ) ? $stored['m'] : array();
				foreach ( array_values( $q->options ) as $i => $o ) {
					$id = $base . '-match-' . $i;
					$h .= '<p><label for="' . esc_attr( $id ) . '">' . esc_html( self::plain( $o->label ) ) . '</label> <select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name . '[m][' . $o->uuid . ']' ) . '"><option value="">' . esc_html__( 'No answer', 'rooster-lms' ) . '</option>';
					foreach ( $q->targets as $t ) {
						$h .= '<option value="' . esc_attr( $t->uuid ) . '"' . selected( (string) ( $pairs[ $o->uuid ] ?? '' ), $t->uuid, false ) . '>' . esc_html( self::plain( $t->label ) ) . '</option>';
					}
					$h .= '</select></p>';
				}
				break;
			case QuestionType::GAPS:
				$texts = is_array( $stored['g'] ?? null ) ? $stored['g'] : array();
				$words = is_array( $q->meta['choices'] ?? null ) ? array_filter( $q->meta['choices'], 'is_string' ) : array();
				$list  = array() !== $words ? $base . '-words' : '';
				if ( '' !== $list ) {
					$h .= '<datalist id="' . esc_attr( $list ) . '">';
					foreach ( $words as $word ) {
						$h .= '<option value="' . esc_attr( $word ) . '"></option>';
					}
					$h .= '</datalist>';
				}
				foreach ( array_values( $key->gaps ) as $i => $gap ) {
					$uuid = (string) ( $gap['uuid'] ?? '' );
					$id   = $base . '-gap-' . $i;
					/* translators: %s: gap number. */
					$h .= '<p><label for="' . esc_attr( $id ) . '">' . esc_html( sprintf( __( 'Gap %s', 'rooster-lms' ), number_format_i18n( $i + 1 ) ) ) . '</label> <input type="text" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name . '[g][' . $uuid . ']' ) . '" value="' . esc_attr( (string) ( $texts[ $uuid ] ?? '' ) ) . '"' . ( '' !== $list && null === ( $gap['number'] ?? null ) ? ' list="' . esc_attr( $list ) . '"' : '' ) . ' dir="auto" /></p>';
				}
				break;
			case QuestionType::HOTSPOT:
				$points = \RoosterLMS\Assessment\Zones::points( $stored['p'] ?? array() ) ?? array();
				if ( array() !== $points ) {
					$h .= '<label class="rooster-lms-correct__option"><input type="checkbox" name="' . esc_attr( $name . '[p]' ) . '" value="' . esc_attr( implode( ';', array_map( static fn( array $p ): string => $p['x'] . ',' . $p['y'], $points ) ) ) . '" checked="checked" /> ' . esc_html(
						sprintf(
							/* translators: %s: clicks of the learner on the image. */
							_n( 'Keep the learner\'s %s click', 'Keep the learner\'s %s clicks', count( $points ), 'rooster-lms' ),
							number_format_i18n( count( $points ) )
						)
					) . '</label>';
				}
				$picked = array_map( 'strval', (array) ( $stored['k'] ?? array() ) );
				foreach ( array_values( $q->options ) as $i => $o ) {
					/* translators: %s: number of an area of a question's image. */
					$name_of = '' !== self::plain( $o->label ) ? self::plain( $o->label ) : sprintf( __( 'Area %s', 'rooster-lms' ), number_format_i18n( $i + 1 ) );
					$h      .= '<label class="rooster-lms-correct__option"><input type="checkbox" name="' . esc_attr( $name . '[k][]' ) . '" value="' . esc_attr( $o->uuid ) . '"' . ( in_array( $o->uuid, $picked, true ) ? ' checked="checked"' : '' ) . ' /> ' . esc_html( $name_of ) . '</label>';
				}
				break;
			case QuestionType::LABEL:
				$pairs = is_array( $stored['z'] ?? null ) ? $stored['z'] : array();
				foreach ( array_values( $q->options ) as $i => $o ) {
					$id = $base . '-zone-' . $i;
					/* translators: %s: number of an area of a question's image. */
					$h .= '<p><label for="' . esc_attr( $id ) . '">' . esc_html( '' !== self::plain( $o->label ) ? self::plain( $o->label ) : sprintf( __( 'Area %s', 'rooster-lms' ), number_format_i18n( $i + 1 ) ) ) . '</label> <select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name . '[z][' . $o->uuid . ']' ) . '"><option value="">' . esc_html__( 'No answer', 'rooster-lms' ) . '</option>';
					foreach ( $q->targets as $t ) {
						$h .= '<option value="' . esc_attr( $t->uuid ) . '"' . selected( (string) ( $pairs[ $o->uuid ] ?? '' ), $t->uuid, false ) . '>' . esc_html( self::plain( $t->label ) ) . '</option>';
					}
					$h .= '</select></p>';
				}
				break;
			case QuestionType::MARK:
				$chosen = array_map( 'intval', (array) ( $stored['w'] ?? array() ) );
				foreach ( \RoosterLMS\Assessment\MarkWords::clean_parts( $q->meta['words'] ?? null ) as $i => $part ) {
					if ( 1 === $i % 2 ) {
						$h .= '<label class="rooster-lms-correct__option"><input type="checkbox" name="' . esc_attr( $name . '[w][]' ) . '" value="' . esc_attr( (string) intdiv( $i, 2 ) ) . '"' . ( in_array( intdiv( $i, 2 ), $chosen, true ) ? ' checked="checked"' : '' ) . ' /> ' . esc_html( $part ) . '</label>';
					}
				}
				break;
			default:
				$id = $base . '-text';
				$h .= '<p><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Answer', 'rooster-lms' ) . '</label> <input type="text" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name . '[t]' ) . '" value="' . esc_attr( (string) ( $stored['t'] ?? '' ) ) . '" dir="auto" /></p>';
				break;
		}
		return $h;
	}

	private static function plain( string $html ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}
}
