<?php

namespace RoosterLMS\Admin\Questions;

use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\MA\BanksPage;
use RoosterLMS\Admin\Request;
use RoosterLMS\I18n\Format;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class ImportScreen {

	public const IMPORT = 'rooster_lms_questions_import';
	public const APPLY  = 'rooster_lms_questions_import_apply';
	public const UNDO   = 'rooster_lms_questions_import_undo';

	public const ACTIONS = array(
		self::IMPORT => 'import',
		self::APPLY  => 'apply',
		self::UNDO   => 'undo',
	);

	public const ARG = 'import';

	public const MAX_FILE = 10485760;

	private const PLAN = 'rooster_lms_qimport_';

	public static function preview(): ?array {
		$token = Request::key( self::ARG );
		$plan  = '' !== $token ? get_transient( self::PLAN . get_current_user_id() . '_' . $token ) : false;
		return is_array( $plan ) ? $plan + array( 'token' => $token ) : null;
	}

	public static function card( ?array $plan ): void {
		Card::open( BanksPage::PAGE, 'all_import' );
		list( $body, $actions ) = null !== $plan ? self::preview_html( $plan ) : self::form_html();
		echo wp_kses( $body, Kses::admin() );
		Card::footer();
		echo wp_kses( $actions, Kses::admin() );
		Card::note( __( 'Export with "Excel: a sheet per quiz", change the file, then import it here. Nothing changes before you confirm the preview. A spelling or wording change is made in place; a change of the right answers, the points or the number of answers makes a new version of the question (still one question: past attempts keep the version they answered). A row without a Question ID becomes a new question. Nothing is deleted. Single and multiple choice, true/false and short answer questions change here; the other types in the question editor.', 'rooster-lms' ) );
		Card::close();
	}

	private static function form_html(): array {
		$html    = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" enctype="multipart/form-data" class="rooster-lms-question-import" id="rooster-lms-question-import-form">'
			. AdminPost::fields( self::IMPORT )
			. Ui::row_field(
				__( 'The changed file (.xlsx)', 'rooster-lms' ),
				'rooster-lms-question-import-file',
				'<input type="file" id="rooster-lms-question-import-file" name="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required />'
			)
			. '</form>';
		$actions = Ui::button(
			__( 'Preview the import', 'rooster-lms' ),
			'primary',
			array(
				'type' => 'submit',
				'form' => 'rooster-lms-question-import-form',
			)
		);
		$last    = QuestionImport::last();
		if ( null === $last ) {
			return array( $html, $actions );
		}
		$who     = get_userdata( $last['user'] );
		$quizzes = (int) $last['quizzes'];
		/* translators: %s: number of quizzes or banks. */
		$where = sprintf( _n( 'in %s quiz or bank', 'in %s quizzes or banks', $quizzes, 'rooster-lms' ), Format::number( $quizzes ) );
		/* translators: 1: date and time, 2: a person's name, 3: questions changed, 4: questions added, 5: in how many quizzes. */
		$what  = sprintf( __( 'The last import, on %1$s by %2$s: %3$s changed and %4$s added %5$s.', 'rooster-lms' ), Format::datetime( gmdate( 'Y-m-d H:i:s', $last['time'] ) ), $who instanceof \WP_User ? $who->display_name : '#' . $last['user'], Format::number( $last['changed'] ), Format::number( $last['added'] ), $where );
		$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-question-import__undo" id="rooster-lms-question-import-undo-form">' . AdminPost::fields( self::UNDO )
			. self::said( $what ) . self::outcome_html( $last['outcome'] ) . '</form>';

		$actions .= Ui::button(
			/* translators: 1: questions changed, 2: questions added. */
			sprintf( __( 'Undo it: %1$s back as they were, %2$s removed', 'rooster-lms' ), Format::number( $last['changed'] ), Format::number( $last['added'] ) ),
			'secondary',
			array(
				'type' => 'submit',
				'form' => 'rooster-lms-question-import-undo-form',
			)
		);
		return array( $html, $actions );
	}

	private static function outcome_html( array $o ): string {
		$lines = array();
		if ( ( $o['aligned'] ?? 0 ) > 0 ) {
			/* translators: 1: past attempts re-aligned, 2: with a new score, 3: now passed, 4: no longer passed. */
			$lines[] = sprintf( __( 'Past attempts re-aligned to the new rules: %1$s (%2$s with a new score, %3$s now passed, %4$s no longer passed); the points of the learners follow.', 'rooster-lms' ), Format::number( $o['aligned'] ), Format::number( $o['recalculated'] ?? 0 ), Format::number( $o['now_pass'] ?? 0 ), Format::number( $o['no_longer_pass'] ?? 0 ) );
		}
		if ( ( $o['queued'] ?? 0 ) > 0 ) {
			/* translators: %s: number of quizzes. */
			$lines[] = sprintf( _n( 'The past attempts of %s quiz are re-aligned in the background: Regrade shows the progress.', 'The past attempts of %s quizzes are re-aligned in the background: Regrade shows the progress.', $o['queued'], 'rooster-lms' ), Format::number( $o['queued'] ) );
		}
		if ( ( $o['failed'] ?? 0 ) > 0 ) {
			/* translators: %s: number of quizzes. */
			$lines[] = sprintf( _n( 'The past attempts of %s quiz could not be re-aligned here: open Regrade for it.', 'The past attempts of %s quizzes could not be re-aligned here: open Regrade for them.', $o['failed'], 'rooster-lms' ), Format::number( $o['failed'] ) );
		}
		if ( ( $o['stale'] ?? 0 ) > 0 ) {
			/* translators: %s: number of questions. */
			$lines[] = sprintf( _n( '%s question was left out: it changed between the preview and the apply.', '%s questions were left out: they changed between the preview and the apply.', $o['stale'], 'rooster-lms' ), Format::number( $o['stale'] ) );
		}
		$html = '';
		foreach ( $lines as $line ) {
			$html .= self::said( $line );
		}
		return $html;
	}

	private static function preview_html( array $plan ): array {
		$units   = (array) $plan['units'];
		$changed = (int) array_sum( array_map( static fn( array $u ): int => count( $u['changed'] ), $units ) );
		$added   = (int) array_sum( array_map( static fn( array $u ): int => count( $u['added'] ), $units ) );
		$same    = (int) array_sum( array_column( $units, 'unchanged' ) );
		$refused = (int) array_sum( array_map( static fn( array $u ): int => count( $u['refused'] ), $units ) ) + count( (array) $plan['refused'] );
		/* translators: 1: changed, 2: new, 3: unchanged, 4: refused. */
		$total = sprintf( __( '%1$s changed, %2$s new, %3$s unchanged, %4$s refused.', 'rooster-lms' ), Format::number( $changed ), Format::number( $added ), Format::number( $same ), Format::number( $refused ) );
		$html  = '<p class="rooster-lms-question-import__total"><strong>' . esc_html( (string) ( $plan['file'] ?? '' ) ) . '</strong>: ' . esc_html( $total ) . '</p>';
		$past  = 0;
		$warns = 0;
		foreach ( $units as $u ) {
			foreach ( $u['changed'] as $c ) {
				$past  += (int) ( $c['recalc'] ?? 0 );
				$warns += count( (array) ( $c['warnings'] ?? array() ) );
			}
		}
		if ( $past > 0 ) {
			/* translators: %s: number of past attempts. */
			$html .= self::said( sprintf( _n( 'Applying re-aligns %s past attempt to the new right answers and points: its score, its result and the learner\'s points follow.', 'Applying re-aligns %s past attempts to the new right answers and points: their scores, their results and the learners\' points follow.', $past, 'rooster-lms' ), Format::number( $past ) ) );
		}
		if ( $warns > 0 ) {
			/* translators: %s: number of warnings. */
			$html .= Ui::notice( sprintf( _n( '%s warning: an answer past attempts chose is removed. Read it below before applying.', '%s warnings: answers past attempts chose are removed. Read them below before applying.', $warns, 'rooster-lms' ), Format::number( $warns ) ), 'warning' );
		}
		if ( (int) ( $plan['ignored'] ?? 0 ) > 0 ) {
			/* translators: %s: number of rows. */
			$html .= self::said( sprintf( _n( '%s row of an H5P content is left as it is: its text comes from the content.', '%s rows of H5P contents are left as they are: their texts come from the contents.', (int) $plan['ignored'], 'rooster-lms' ), Format::number( (int) $plan['ignored'] ) ) );
		}
		$html .= '<table class="widefat striped rooster-lms-question-import__table" data-ra-legacy-table="an import preview\'s summary: a line of four counts per quiz, nothing to sort or filter"><thead><tr><th scope="col">' . esc_html__( 'Quiz or bank', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'Changed', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'New', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'Unchanged', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'Refused', 'rooster-lms' ) . '</th></tr></thead><tbody>';
		foreach ( $units as $u ) {
			$html .= '<tr><th scope="row">' . esc_html( (string) $u['title'] ) . '</th><td>' . esc_html( Format::number( count( $u['changed'] ) ) ) . '</td><td>' . esc_html( Format::number( count( $u['added'] ) ) ) . '</td><td>' . esc_html( Format::number( (int) $u['unchanged'] ) ) . '</td><td>' . esc_html( Format::number( count( $u['refused'] ) ) ) . '</td></tr>';
		}
		$html .= '</tbody></table>';
		$words = array(
			'question'    => __( 'the question', 'rooster-lms' ),
			'answers'     => __( 'the answers', 'rooster-lms' ),
			'right'       => __( 'the right answers', 'rooster-lms' ),
			'points'      => __( 'the points', 'rooster-lms' ),
			'category'    => __( 'the category', 'rooster-lms' ),
			'explanation' => __( 'the explanation', 'rooster-lms' ),
		);
		foreach ( $units as $u ) {
			if ( array() === $u['changed'] && array() === $u['added'] && array() === $u['refused'] ) {
				continue;
			}
			$items = '';
			foreach ( $u['changed'] as $c ) {
				/* translators: 1: what changes, e.g. "the question, the points". */
				$what   = sprintf( __( 'changes %s', 'rooster-lms' ), implode( ', ', array_map( static fn( string $f ): string => $words[ $f ] ?? $f, $c['fields'] ) ) );
				$recalc = (int) ( $c['recalc'] ?? 0 );
				if ( $recalc > 0 ) {
					/* translators: %s: number of past attempts. */
					$what .= ' · ' . sprintf( _n( '%s past attempt will be recalculated', '%s past attempts will be recalculated', $recalc, 'rooster-lms' ), Format::number( $recalc ) );
				}
				$items .= self::item( $c, $what, 'changed', (array) ( $c['warnings'] ?? array() ) );
			}
			foreach ( $u['added'] as $a ) {
				$items .= self::item( $a, __( 'a new question', 'rooster-lms' ), 'new' );
			}
			foreach ( $u['refused'] as $r ) {
				$items .= self::item( $r, (string) $r['reason'], 'refused' );
			}
			$html .= '<h3>' . esc_html( (string) $u['title'] ) . '</h3><ul class="rooster-lms-question-import__rows">' . $items . '</ul>';
		}
		if ( array() !== (array) $plan['refused'] ) {
			$items = '';
			foreach ( (array) $plan['refused'] as $r ) {
				$items .= self::item( $r, (string) $r['reason'], 'refused' );
			}
			$html .= '<h3>' . esc_html__( 'Rows of no quiz', 'rooster-lms' ) . '</h3><ul class="rooster-lms-question-import__rows">' . $items . '</ul>';
		}
		$html   .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-question-import__apply" id="rooster-lms-question-import-apply-form">' . AdminPost::fields( self::APPLY, 0, array( 'plan' => (string) $plan['token'] ) ) . '</form>';
		$actions = '';
		if ( $changed + $added > 0 ) {
			$actions = Ui::button(
				/* translators: 1: questions changed, 2: questions added. */
				sprintf( __( 'Apply: %1$s changed, %2$s new', 'rooster-lms' ), Format::number( $changed ), Format::number( $added ) ),
				'primary',
				array(
					'type' => 'submit',
					'form' => 'rooster-lms-question-import-apply-form',
				)
			);
		} else {
			$html .= self::said( __( 'Nothing to apply: the file changes no question this import may change.', 'rooster-lms' ) );
		}
		return array( $html, $actions . Ui::button( __( 'Cancel', 'rooster-lms' ), 'ghost', array( 'href' => BanksPage::url( array( 'tab' => AllQuestions::TAB ) ) ) ) );
	}

	private static function said( string $text ): string {
		if ( Ui::kit_markup() && class_exists( '\Rooster\Admin\Guidance' ) ) {
			return \Rooster\Admin\Guidance::text( $text, 'essential' );
		}
		return '<p>' . esc_html( $text ) . '</p>';
	}

	private static function item( array $row, string $what, string $state, array $warnings = array() ): string {
		/* translators: 1: sheet name, 2: row number. */
		$where = sprintf( __( '%1$s, row %2$s', 'rooster-lms' ), (string) $row['sheet'], Format::number( (int) $row['line'] ) );
		$warn = '';
		foreach ( $warnings as $warning ) {
			$warn .= '<li class="rooster-lms-question-import__warning" data-state="warning">' . esc_html( (string) $warning ) . '</li>';
		}
		return '<li data-state="' . esc_attr( $state ) . '"><span class="rooster-lms-question-import__where">' . esc_html( $where ) . '</span> · <span class="rooster-lms-question-import__text">' . esc_html( wp_html_excerpt( (string) $row['question'], 120, '…' ) ) . '</span> · <strong>' . esc_html( $what ) . '</strong>'
			. ( '' !== $warn ? '<ul>' . $warn . '</ul>' : '' ) . '</li>';
	}

	public function import(): void {
		AdminPost::verify( self::IMPORT, BanksPage::CAP );
		$back = BanksPage::url( array( 'tab' => AllQuestions::TAB ) );
		$file = Request::posted_upload( 'file' );
		$tmp  = (string) ( $file['tmp_name'] ?? '' );
		$name = (string) ( $file['name'] ?? '' );
		if ( '' === $tmp || (int) ( $file['size'] ?? 0 ) > self::MAX_FILE || ! str_ends_with( strtolower( $name ), '.xlsx' ) ) {
			AdminPost::redirect( $back, 'qx_import_bad_file' );
		}
		try {
			$read = QuestionImport::read( $tmp );
		} catch ( \Throwable $e ) {
			unset( $e );
			AdminPost::redirect( $back, 'qx_import_bad_file' );
		}
		if ( 0 === $read['sheets'] ) {
			AdminPost::redirect( $back, 'qx_import_empty' );
		}
		$plan  = QuestionImport::plan( $read['rows'], AdminPost::actor() ) + array( 'file' => $name );
		$token = str_replace( '-', '', wp_generate_uuid4() );
		set_transient( self::PLAN . get_current_user_id() . '_' . $token, $plan, HOUR_IN_SECONDS );
		wp_safe_redirect(
			\RoosterLMS\Admin\View::sign(
				BanksPage::url(
					array(
						'tab'     => AllQuestions::TAB,
						self::ARG => $token,
					)
				)
			)
		);
		exit;
	}

	public function apply(): void {
		AdminPost::verify( self::APPLY, BanksPage::CAP );
		$back = BanksPage::url( array( 'tab' => AllQuestions::TAB ) );
		$key  = self::PLAN . get_current_user_id() . '_' . Request::posted_key( 'plan' );
		$plan = get_transient( $key );
		if ( ! is_array( $plan ) ) {
			AdminPost::redirect( $back, 'qx_import_expired' );
		}
		delete_transient( $key );
		$result = AdminPost::attempt(
			static function () use ( $plan ): array {
				$done = QuestionImport::apply( $plan, AdminPost::actor(), get_current_user_id() );
				return array( 'qx_import_done', array( $done['changed'], $done['added'], $done['quizzes'] ) );
			}
		);
		AdminPost::redirect( $back, $result[0], $result[1] );
	}

	public function undo(): void {
		AdminPost::verify( self::UNDO, BanksPage::CAP );
		$result = AdminPost::attempt(
			static function (): array {
				$done = QuestionImport::undo( AdminPost::actor() );
				return null === $done ? array( 'qx_import_nothing', array() ) : array( 'qx_import_undone', array( $done['restored'], $done['removed'], $done['kept'] ) );
			}
		);
		AdminPost::redirect( BanksPage::url( array( 'tab' => AllQuestions::TAB ) ), $result[0], $result[1] );
	}
}
