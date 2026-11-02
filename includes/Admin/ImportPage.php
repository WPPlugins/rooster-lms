<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Import\Detection;
use RoosterLMS\Import\ImportPreview;
use RoosterLMS\Import\OrgStructure;
use RoosterLMS\Import\PreviewLabels;
use RoosterLMS\Import\Source;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\Admin\Tables\FindingsTable;
use RoosterLMS\Admin\Tables\ImportRunsTable;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class ImportPage {

	public const ACTIONS = array(
		'rooster_lms_import_start' => 'start',
		'rooster_lms_import_undo'  => 'undo',
	);

	public const REPORT_PAGE = 100;

	public const PAGE = 'import';

	public const NOTICES_HOOK = 'rooster_lms_import_notices';

	public function render(): void {
		AdminPost::require_cap( AdminModule::IMPORT_CAP );
		$run_id = Request::int( 'run' );
		$run    = $run_id > 0 ? Services::runs()->get( $run_id ) : null;
		$back   = Ui::button(
			__( 'Back to the import', 'rooster-lms' ),
			'outline',
			array(
				'href' => AdminModule::page_url( AdminModule::IMPORT_SLUG ),
				'size' => 'sm',
			)
		);
		$view  = null !== $run && in_array( $run->handler_kind(), array( 'import', 'import_undo' ), true ) ? 'run' : ( Request::flag( 'preview' ) && '' !== Request::key( 'source' ) ? 'preview' : 'home' );
		$board = Ui::chrome() && method_exists( '\Rooster\Admin\Board', 'start' );
		Page::open(
			self::PAGE,
			array(
				'class' => 'rooster-lms-import',
				'board' => false,
			) + ( 'home' !== $view ? array( 'actions' => $back ) : array() )
		);
		do_action( self::NOTICES_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- rooster_lms_import_notices, documented at the constant.
		if ( $board ) {
			\Rooster\Admin\Board::start( 'rooster-lms/import' );
		}
		if ( 'run' === $view && null !== $run ) {
			$this->render_run( $run );
		} elseif ( 'preview' === $view ) {
			$this->render_sources();
		} else {
			$this->render_home();
		}
		if ( $board ) {
			\Rooster\Admin\Board::end();
		}
		Page::close();
	}

	private function render_home(): void {
		$imports = Services::imports();
		$sources = $imports->sources();
		Card::open( self::PAGE, 'migration' );
		if ( array() === $sources ) {
			Card::empty_state( __( 'No import source is available.', 'rooster-lms' ) );
			self::migration_note();
			Card::close();
			return;
		}
		$detections = $imports->detect_all();
		$states     = $imports->states( array_map( 'strval', array_keys( $sources ) ) );
		$found      = 0;
		$completed  = array();
		foreach ( $sources as $id => $source ) {
			$id     = (string) $id;
			$active = $states[ $id ]['active'];
			$done   = null === $active ? $states[ $id ]['completed'] : null;
			if ( null !== $done ) {
				$completed[ $id ] = $done;
			}
			if ( null === $active && null === $done && ! ( isset( $detections[ $id ] ) && $detections[ $id ]->found ) ) {
				continue;
			}
			++$found;
			echo wp_kses( null !== $active ? self::progress_card( $source, $active ) : ( null !== $done ? self::done_card( $source, $done ) : self::migrate_card( $id, $source, $states[ $id ]['undoable'] ) ), Kses::admin() );
		}
		if ( 0 === $found ) {
			Card::empty_state( __( 'No data of another LMS was found on this site, so there is nothing to migrate. Under "Advanced" you can still look at each source in detail.', 'rooster-lms' ) );
		}
		self::migration_note();
		Card::close();
		$this->render_advanced( $sources, $completed, $detections );
		$this->render_history( $sources, $states );
	}

	private static function migration_note(): void {
		Card::footer();
		Card::note( __( 'Bring your courses, lessons, quizzes, organisations, members, enrolments and progress over from another LMS in one step. It is meant to run once; back up the database first.', 'rooster-lms' ) );
		if ( current_user_can( \RoosterLMS\Admin\MA\BanksPage::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- our capability.
			Card::note_rich(
				sprintf(
					/* translators: %s: the link "Export questions". */
					esc_html__( 'To export questions with their answers to Excel, also those no course uses, and to import them back after changing them offline, open %s.', 'rooster-lms' ),
					'<a href="' . esc_url( \RoosterLMS\Admin\MA\BanksPage::url( array( 'tab' => \RoosterLMS\Admin\Questions\AllQuestions::TAB ) ) ) . '">' . esc_html__( 'Export questions', 'rooster-lms' ) . '</a>'
				)
			);
		}
	}

	public static function short_name( Source $source ): string {
		return match ( $source->id() ) {
			'masterstudy' => 'MasterStudy',
			'eroom' => 'eRoom',
			'learndash' => 'LearnDash',
			'learnpress' => 'LearnPress',
			'tutor' => 'Tutor LMS',
			default => $source->label(),
		};
	}

	private static function counted(): array {
		return array( 'courses', 'lessons', 'quizzes', 'packages', 'categories', 'live_sessions', 'orgs', 'members', 'grants', 'progress', 'certificate_codes', 'eroom_meetings' );
	}

	private static function say( string $key, int $n ): string {
		$num = Format::number( $n );
		return match ( $key ) {
			/* translators: %s: a number. */
			'courses' => sprintf( _n( '%s course', '%s courses', $n, 'rooster-lms' ), $num ),
			/* translators: %s: a number. */
			'lessons' => sprintf( _n( '%s lesson', '%s lessons', $n, 'rooster-lms' ), $num ),
			/* translators: %s: a number. */
			'quizzes' => sprintf( _n( '%s quiz', '%s quizzes', $n, 'rooster-lms' ), $num ),
			/* translators: %s: a number. */
			'packages' => sprintf( _n( '%s SCORM package', '%s SCORM packages', $n, 'rooster-lms' ), $num ),
			/* translators: %s: a number. */
			'categories' => sprintf( _n( '%s category', '%s categories', $n, 'rooster-lms' ), $num ),
			/* translators: %s: a number. */
			'live_sessions' => sprintf( _n( '%s live lesson', '%s live lessons', $n, 'rooster-lms' ), $num ),
			/* translators: %s: a number. */
			'orgs' => sprintf( _n( '%s organisation', '%s organisations', $n, 'rooster-lms' ), $num ),
			/* translators: %s: a number. */
			'members' => sprintf( _n( '%s member', '%s members', $n, 'rooster-lms' ), $num ),
			/* translators: %s: a number. */
			'grants' => sprintf( _n( '%s enrolment', '%s enrolments', $n, 'rooster-lms' ), $num ),
			/* translators: %s: a number. */
			'progress' => sprintf( _n( '%s progress record', '%s progress records', $n, 'rooster-lms' ), $num ),
			/* translators: %s: a number. */
			'certificate_codes' => sprintf( _n( '%s certificate', '%s certificates', $n, 'rooster-lms' ), $num ),
			/* translators: %s: a number. */
			'eroom_meetings' => sprintf( _n( '%s eRoom meeting', '%s eRoom meetings', $n, 'rooster-lms' ), $num ),
			default => $num . ' ' . $key,
		};
	}

	public static function preview_summary( ImportPreview $preview ): array {
		$out = array();
		foreach ( self::counted() as $key ) {
			$n = isset( $preview->steps[ $key ] ) ? $preview->steps[ $key ]->total : 0;
			if ( $n > 0 ) {
				$out[] = self::say( $key, $n );
			}
		}
		return $out;
	}

	public static function migrated_summary( array $totals ): array {
		$out = array();
		foreach ( self::counted() as $key ) {
			$step = is_array( $totals[ $key ] ?? null ) ? $totals[ $key ] : array();
			$n    = 0;
			foreach ( array( 'created', 'updated', 'adopted', 'converted', 'already', 'unchanged' ) as $outcome ) {
				$n += is_numeric( $step[ $outcome ] ?? null ) ? (int) $step[ $outcome ] : 0;
			}
			if ( $n > 0 ) {
				$out[] = self::say( $key, $n );
			}
		}
		return $out;
	}

	public static function percent( Run $run ): int {
		if ( RunStatus::DONE === $run->status || RunStatus::UNDONE === $run->status ) {
			return 100;
		}
		$source = Services::imports()->sources()[ $run->subject() ] ?? null;
		$count  = null === $source ? 0 : count( $source->steps() );
		if ( $count <= 0 || ! isset( $run->cursor['step'] ) ) {
			return 0;
		}
		$step = (int) $run->cursor['step'];
		$done = 'import_undo' === $run->handler_kind() ? $count - 1 - $step : $step;
		return max( 0, min( 99, (int) floor( 100 * $done / $count ) ) );
	}

	private static function bar( int $percent, string $label ): string {
		if ( Ui::kit_markup() ) {
			return '<p>' . \Rooster\Admin\Ui::progress(
				(float) $percent,
				100,
				array(
					'label'      => $label,
					'show_value' => true,
				)
			) . '</p>';
		}
		return '<div class="rooster-lms-progress rooster-lms-import__bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . esc_attr( (string) $percent ) . '" aria-label="' . esc_attr( $label ) . '"><span class="rooster-lms-progress__fill" style="width:' . esc_attr( (string) $percent ) . '%"></span></div>'
			/* translators: %d: percent. */
			. '<p class="rooster-lms-progress__label">' . esc_html( sprintf( __( '%d%%', 'rooster-lms' ), $percent ) ) . '</p>';
	}

	public static function done_sentence( Run $run ): string {
		$parts = self::migrated_summary( $run->totals );
		return array() === $parts
			? __( 'Done — the migration finished.', 'rooster-lms' )
			/* translators: %s: a list of counts, e.g. "184 courses, 1,234 lessons and 3 organisations". */
			: sprintf( __( 'Done — %s migrated.', 'rooster-lms' ), wp_sprintf( '%l', $parts ) );
	}

	private static function progress_card( Source $source, Run $run ): string {
		$undo = 'import_undo' === $run->handler_kind();
		/* translators: %s: source name, e.g. MasterStudy. */
		$title = $undo ? __( 'Undoing the migration', 'rooster-lms' ) : sprintf( __( 'Migrating everything from %s', 'rooster-lms' ), self::short_name( $source ) );
		$state = match ( $run->status ) {
			RunStatus::PAUSED => __( 'Paused.', 'rooster-lms' ),
			RunStatus::QUEUED => __( 'Waiting to start. It runs in the background: you can leave this page.', 'rooster-lms' ),
			default => __( 'Running in the background. You can leave this page; it updates itself.', 'rooster-lms' ),
		};
		$parts = $undo ? array() : self::migrated_summary( $run->totals );
		$html  = sprintf(
			'<div class="rooster-lms-import__card is-running" data-rooster-lms-run="%1$d" data-url="%2$s" data-nonce="%3$s" data-status="%4$s" data-totals="%5$s" data-final="0">',
			(int) $run->id,
			esc_url( rest_url( 'rooster-lms/v1/runs/' . $run->id ) ),
			esc_attr( wp_create_nonce( 'wp_rest' ) ),
			esc_attr( $run->status->slug() ),
			esc_attr( (string) wp_json_encode( $run->totals ) )
		);
		$html .= '<div class="rooster-lms-import__head"><h3 class="rooster-lms-import__title">' . esc_html( $title ) . '</h3></div><div class="rooster-lms-import__body">';
		$html .= self::bar( self::percent( $run ), $title );
		$html .= '<p>' . esc_html( $state ) . '</p>';
		if ( array() !== $parts ) {
			/* translators: %s: a list of counts. */
			$html .= '<p>' . esc_html( sprintf( __( 'So far: %s.', 'rooster-lms' ), wp_sprintf( '%l', $parts ) ) ) . '</p>';
		}
		$html .= '<p><a href="' . esc_url( AdminModule::page_url( AdminModule::IMPORT_SLUG, array( 'run' => $run->id ) ) ) . '">' . esc_html__( 'Details, pause or cancel', 'rooster-lms' ) . '</a></p>';
		return $html . '</div></div>';
	}

	private static function done_card( Source $source, Run $run ): string {
		$when = null === $run->finished_at ? '' : Format::datetime( $run->finished_at );
		/* translators: %s: source name, e.g. MasterStudy. */
		$title = sprintf( __( 'Migration from %s completed', 'rooster-lms' ), self::short_name( $source ) );
		$html  = '<div class="rooster-lms-import__card is-done"><div class="rooster-lms-import__head"><h3 class="rooster-lms-import__title">' . esc_html( $title ) . '</h3>'
			. Ui::badge( __( 'Done', 'rooster-lms' ), 'success' ) . '</div><div class="rooster-lms-import__body">';
		$html .= self::bar( 100, $title );
		$html .= '<p class="rooster-lms-import__done"><strong>' . esc_html( self::done_sentence( $run ) ) . '</strong></p>';
		$html .= OrgWizardLinks::after_import_html( $run->totals );
		/* translators: 1: date and time, 2: run number. */
		$html .= '<p class="description">' . esc_html( '' === $when ? __( 'There is nothing more to do here: the migration runs once.', 'rooster-lms' ) : sprintf( __( 'Finished on %1$s (run #%2$d). There is nothing more to do here: the migration runs once.', 'rooster-lms' ), $when, $run->id ) ) . '</p>';
		$html .= '<p>' . Ui::button( __( 'See the report', 'rooster-lms' ), 'outline', array( 'href' => AdminModule::page_url( AdminModule::IMPORT_SLUG, array( 'run' => $run->id ) ) ) ) . '</p>';
		return $html . '</div></div>';
	}

	private static function migrate_card( string $id, Source $source, ?Run $last ): string {
		$name = self::short_name( $source );
		/* translators: %s: source name, e.g. MasterStudy. */
		$label = sprintf( __( 'Migrate everything from %s', 'rooster-lms' ), $name );
		$html  = '<div class="rooster-lms-import__card is-ready"><div class="rooster-lms-import__head"><h3 class="rooster-lms-import__title">' . esc_html( $label ) . '</h3></div><div class="rooster-lms-import__body">';
		try {
			$preview = Services::imports()->preview( $id, array(), AdminPost::actor() );
		} catch ( DomainError $e ) {
			return $html . Notices::html( $e->error->value ) . '</div></div>';
		}
		$parts = self::preview_summary( $preview );
		$html .= '<p class="rooster-lms-import__what">' . esc_html(
			array() === $parts
				/* translators: %s: source name, e.g. MasterStudy. */
				? sprintf( __( 'Everything %s holds comes over: courses, lessons, quizzes, organisations, members, enrolments, progress and certificates.', 'rooster-lms' ), $name )
				/* translators: 1: source name, 2: a list of counts, e.g. "184 courses, 1,234 lessons and 3 organisations". */
				: sprintf( __( 'What comes over from %1$s: %2$s, with their settings and history.', 'rooster-lms' ), $name, wp_sprintf( '%l', $parts ) )
		) . '</p>';
		if ( null !== $last && RunStatus::DONE !== $last->status ) {
			/* translators: %s: the run's status, e.g. "Failed". */
			$html .= Ui::notice( sprintf( __( 'The last migration stopped before the end (%s). Migrating again continues it: what came over is kept and only what changed is brought over again.', 'rooster-lms' ), RunView::status_label( $last->status ) ), 'warning' );
		}
		$blocked = array();
		$active  = false;
		foreach ( $preview->blocking as $finding ) {
			if ( 'source_active' === ( $finding['check'] ?? '' ) ) {
				$active = true;
			} else {
				$blocked[] = self::check_sentence( $finding, $id, $name );
			}
		}
		if ( array() !== $blocked ) {
			$items = '';
			foreach ( array_unique( $blocked ) as $sentence ) {
				$items .= '<li>' . esc_html( $sentence ) . '</li>';
			}
			$html .= Ui::notice( __( 'The migration cannot start yet:', 'rooster-lms' ), 'destructive', array( 'detail' => '<ul>' . $items . '</ul>' ) );
		}
		$html .= AdminPost::form(
			'rooster_lms_import_start',
			0,
			array(
				'source' => $id,
				'from'   => 'home',
			),
			'rooster-lms-import__form'
		);
		if ( $active ) {
			$html .= Ui::notice(
				/* translators: %s: source name, e.g. MasterStudy. */
				sprintf( __( '%s is still active. Deactivating it first is recommended, so nothing changes in it while the migration runs.', 'rooster-lms' ), $name ),
				'warning',
				/* translators: %s: source name, e.g. MasterStudy. */
				array( 'detail' => '<p>' . Ui::check( '<input type="checkbox" name="allow_active_source" value="1" />', esc_html( sprintf( __( 'Migrate while %s is still active', 'rooster-lms' ), $name ) ) ) . '</p>' )
			);
		}
		$html .= '<details class="rooster-lms-import__options"><summary>' . esc_html__( 'Options', 'rooster-lms' ) . '</summary>'
			. '<p><input type="hidden" name="prerequisites_shown" value="1" /><label><input type="checkbox" name="apply_prerequisites" value="1" checked="checked" /> ' . esc_html__( 'Apply the course prerequisites of the source (the detailed preview shows how many learners they lock)', 'rooster-lms' ) . '</label></p>'
			. ( self::creates_orgs( $preview ) ? self::structure_field( 'rooster-lms-import-structure-' . $id ) : '' )
			. ( self::has_email_templates( $preview ) ? '<p>' . self::emails_check() . '</p>' : '' )
			. '<p><a href="' . esc_url(
				AdminModule::page_url(
					AdminModule::IMPORT_SLUG,
					array(
						'source'  => $id,
						'preview' => 1,
					)
				)
			) . '">' . esc_html__( 'See the detailed preview, step by step', 'rooster-lms' ) . '</a></p></details>';
		/* translators: %s: source name, e.g. MasterStudy. */
		$confirm = sprintf( __( 'Migrate everything from %s now? It runs in the background and you can leave the page. Make sure you have a database backup.', 'rooster-lms' ), $name );
		$html   .= '<p>' . Ui::button(
			$label,
			'primary',
			array(
				'type'                     => 'submit',
				'size'                     => 'lg',
				'data-rooster-lms-confirm' => $confirm,
				'disabled'                 => array() !== $blocked,
			)
		) . '</p></form>';
		return $html . '</div></div>';
	}

	private static function creates_orgs( ImportPreview $preview ): bool {
		foreach ( array( 'orgs', 'groups', 'person_committees' ) as $step ) {
			if ( isset( $preview->steps[ $step ] ) && $preview->steps[ $step ]->total > 0 ) {
				return true;
			}
		}
		return false;
	}

	private static function structure_select( string $id, string $help_id ): string {
		$html = '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( OrgStructure::OPTION ) . '" aria-describedby="' . esc_attr( $help_id ) . '">'
			. '<option value="' . esc_attr( OrgStructure::AUTO ) . '" selected="selected">' . esc_html__( 'Automatic: the organisation only, or organisation and locations when it has locations in the source', 'rooster-lms' ) . '</option>';
		foreach ( \RoosterLMS\Orgs\Levels::templates() as $key => $template ) {
			$html .= '<option value="' . esc_attr( (string) $key ) . '">' . esc_html( \RoosterLMS\Orgs\TemplateMapping::option_label( (string) $key, $template, \RoosterLMS\I18n\Names::display_language() ) ) . '</option>';
		}
		return $html . '</select>';
	}

	private static function structure_help(): string {
		return __( 'The structure template each organisation the migration creates gets; it can be changed later on the organisation\'s Structure tab. Running the migration again keeps what each organisation has unless another template is chosen here, and never replaces a structure changed since.', 'rooster-lms' );
	}

	private static function structure_field( string $id ): string {
		return '<p><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Structure of the imported organisations', 'rooster-lms' ) . '</label> '
			. self::structure_select( $id, $id . '-help' )
			. '<br /><span class="description" id="' . esc_attr( $id . '-help' ) . '">' . esc_html( self::structure_help() ) . '</span></p>';
	}

	private static function has_email_templates( ImportPreview $preview ): bool {
		$count = $preview->steps['email_templates'] ?? null;
		return null !== $count && (int) ( $count->breakdown['templates'] ?? 0 ) + (int) ( $count->breakdown['builtin'] ?? 0 ) > 0;
	}

	private static function emails_check(): string {
		return '<input type="hidden" name="email_templates_shown" value="1" />' . Ui::check(
			'<input type="checkbox" name="email_templates_enabled" value="1" checked="checked" />',
			esc_html__( 'Switch the imported e-mails on as they were in the source (each replaces our own e-mail for the same event; e-mails with details we cannot fill stay off)', 'rooster-lms' )
		);
	}

	private static function check_sentence( array $finding, string $source, string $name ): string {
		$id    = (int) ( $finding['object_id'] ?? 0 );
		$check = (string) ( $finding['check'] ?? '' );
		return match ( $check ) {
			'schema_outdated' => __( 'The Rooster LMS database is still being updated. Reload this page in a minute.', 'rooster-lms' ),
			/* translators: %d: organisation ID. */
			'org_id_taken' => sprintf( __( 'Organisation #%d already exists in Rooster LMS with an ID the migration needs.', 'rooster-lms' ), $id ),
			'eroom_not_imported' => __( 'Import the eRoom meetings first (Moving from eRoom).', 'rooster-lms' ),
			/* translators: %s: source name, e.g. Udemy. */
			'not_connected' => sprintf( __( 'Connect %s first: its connection is not set up yet.', 'rooster-lms' ), $name ),
			/* translators: 1: check code, 2: object ID. */
			default => (string) apply_filters( 'rooster_lms_import_check_sentence', sprintf( __( 'Check %1$s (#%2$d).', 'rooster-lms' ), $check, $id ), $check, $source, $id ),
		};
	}

	private function render_advanced( array $sources, array $completed, array $detections ): void {
		Card::open( self::PAGE, 'advanced' );
		echo '<details class="rooster-lms-import__section"><summary>' . esc_html__( 'Show the advanced tools', 'rooster-lms' ) . '</summary>';
		foreach ( $completed as $id => $run ) {
			$name = isset( $sources[ $id ] ) ? self::short_name( $sources[ $id ] ) : (string) $id;
			echo '<h3>' . esc_html__( 'Run the migration again', 'rooster-lms' ) . '</h3>';
			/* translators: %s: source name, e.g. MasterStudy. */
			echo wp_kses( Ui::notice( sprintf( __( 'Only for the rare case that the %s data changed after the migration (for example while both ran side by side). Running it again brings over what changed in the source since then; what did not change is skipped. Back up the database first.', 'rooster-lms' ), $name ), 'warning' ), Kses::admin() );
			$form = AdminPost::form(
				'rooster_lms_import_start',
				0,
				array(
					'source' => (string) $id,
					'from'   => 'home',
				),
				'rooster-lms-import-again'
			);
			echo wp_kses( $form, Kses::admin() );
			printf(
				'<p><label><input type="checkbox" name="allow_active_source" value="1" /> %1$s</label></p><p><input type="hidden" name="prerequisites_shown" value="1" /><label><input type="checkbox" name="apply_prerequisites" value="1" checked="checked" /> %2$s</label></p>',
				esc_html__( 'Import even though the source plugins are still active (not recommended: deactivate them first)', 'rooster-lms' ),
				esc_html__( 'Apply the course prerequisites of the source (the preview shows how many learners they lock)', 'rooster-lms' )
			);
			echo wp_kses( self::structure_field( 'rooster-lms-import-again-structure-' . $id ), Kses::admin() );
			/* translators: %d: run number of the completed migration. */
			$confirm = sprintf( __( 'Run the migration again? It completed already (run #%d). Make sure you have a database backup.', 'rooster-lms' ), $run->id );
			echo '<p>' . wp_kses(
				Ui::button(
					__( 'Run the migration again', 'rooster-lms' ),
					'secondary',
					array(
						'type'                     => 'submit',
						'data-rooster-lms-confirm' => $confirm,
					)
				),
				Kses::admin()
			) . '</p>';
			echo '</form>';
		}
		echo '<h3>' . esc_html__( 'Sources', 'rooster-lms' ) . '</h3>';
		echo '<p class="description">' . esc_html( self::sources_text() ) . '</p>';
		echo wp_kses( self::sources_html( $sources, $detections ), Kses::admin() );
		$report = ElementorReport::html();
		if ( '' !== $report ) {
			echo '<h3>' . esc_html__( 'Elementor pages', 'rooster-lms' ) . '</h3>';
			echo wp_kses( $report, Kses::admin() );
		}
		echo '</details>';
		Card::close();
	}

	private function render_history( array $sources, array $states ): void {
		Card::open( self::PAGE, 'history' );
		echo '<details class="rooster-lms-import__section"><summary>' . esc_html__( 'Show the runs and the undo', 'rooster-lms' ) . '</summary>';
		$this->render_runs();
		foreach ( array_keys( $sources ) as $id ) {
			$run = $states[ (string) $id ]['undoable'] ?? null;
			if ( null !== $run && null === ( $states[ (string) $id ]['active'] ?? null ) ) {
				$this->render_undo( $run, true );
			}
		}
		echo '</details>';
		Card::close();
	}

	private static function sources_text(): string {
		return __( 'Every import source with what was found on this site, and its detailed preview: the rows of each step and the checks. Back up the database first. An import can be run again (it refreshes what changed) and the newest one can be undone.', 'rooster-lms' );
	}

	private static function sources_html( array $sources, ?array $detections = null ): string {
		$detections ??= Services::imports()->detect_all();
		$body         = '';
		foreach ( $sources as $id => $source ) {
			$detection  = $detections[ $id ] ?? null;
			$components = array();
			foreach ( null === $detection ? array() : $detection->components as $name => $version ) {
				$components[] = $name . ' ' . $version;
			}
			$body .= sprintf(
				'<tr><td>%1$s <code>%2$s</code></td><td>%3$s</td><td>%4$s</td><td><a href="%5$s">%6$s</a></td></tr>',
				esc_html( $source->label() ),
				esc_html( (string) $id ),
				null !== $detection && $detection->found ? esc_html__( 'Yes', 'rooster-lms' ) : esc_html__( 'No', 'rooster-lms' ),
				esc_html( array() === $components ? '—' : implode( ', ', $components ) ),
				esc_url(
					AdminModule::page_url(
						AdminModule::IMPORT_SLUG,
						array(
							'source'  => $id,
							'preview' => 1,
						)
					)
				),
				esc_html__( 'Preview', 'rooster-lms' )
			);
		}
		return DataTable::bare(
			array(
				__( 'Source', 'rooster-lms' ),
				__( 'Found on this site', 'rooster-lms' ),
				__( 'Components', 'rooster-lms' ),
				new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'start', false, true, false, true ),
			),
			$body,
			'rooster-lms-import-sources'
		);
	}

	private function render_sources(): void {
		$imports = Services::imports();
		$sources = $imports->sources();
		Card::open( self::PAGE, 'sources' );
		if ( array() === $sources ) {
			Card::empty_state( __( 'No import source is available.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		echo wp_kses( self::sources_html( $sources ), Kses::admin() );
		Card::footer();
		Card::note( self::sources_text() );
		Card::close();

		$chosen = Request::key( 'source' );
		if ( ! isset( $sources[ $chosen ] ) ) {
			$report = ElementorReport::html();
			if ( '' !== $report ) {
				Card::open( self::PAGE, 'elementor' );
				echo wp_kses( $report, Kses::admin() );
				Card::close();
			}
			return;
		}
		$allow   = Request::flag( 'allow_active_source' );
		$options = $allow ? array( 'allow_active_source' => true ) : array();
		try {
			$preview = $imports->preview( $chosen, $options, AdminPost::actor() );
		} catch ( DomainError $e ) {
			echo wp_kses( Notices::html( $e->error->value ), Kses::admin() );
			return;
		}
		/* translators: %s: source name. */
		Card::open( self::PAGE, 'preview', array( 'title' => sprintf( __( 'Preview: %s', 'rooster-lms' ), $sources[ $chosen ]->label() ) ) );
		echo wp_kses( self::preview_html( $preview ), Kses::admin() );
		Card::close();

		Card::open( self::PAGE, 'start' );
		echo wp_kses( '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-import-start" id="rooster-lms-import-start">' . AdminPost::fields( 'rooster_lms_import_start', 0, array( 'source' => $chosen ) ), Kses::admin() );
		Card::rows(
			array_merge(
				array(
					Field::row(
						__( 'Source plugins', 'rooster-lms' ),
						Ui::check(
							'<input type="checkbox" name="allow_active_source" value="1"' . checked( $allow, true, false ) . ' />',
							esc_html__( 'Import even though the source plugins are still active (not recommended: deactivate them first)', 'rooster-lms' )
						),
						'',
						array(
							'id'     => 'rooster-lms-import-active-row',
							'layout' => 'check',
						)
					),
					Field::row(
						__( 'Prerequisites', 'rooster-lms' ),
						'<input type="hidden" name="prerequisites_shown" value="1" />' . Ui::check(
							'<input type="checkbox" name="apply_prerequisites" value="1" checked="checked" />',
							esc_html__( 'Apply the course prerequisites of the source (the preview shows how many learners they lock)', 'rooster-lms' )
						),
						'',
						array(
							'id'     => 'rooster-lms-import-prerequisites-row',
							'layout' => 'check',
						)
					),
				),
				( self::has_email_templates( $preview )
				? array(
					Field::row(
						__( 'E-mails', 'rooster-lms' ),
						self::emails_check(),
						'',
						array(
							'id'     => 'rooster-lms-import-emails-row',
							'layout' => 'check',
						)
					),
				)
				: array() ),
				( self::creates_orgs( $preview )
				? array(
					Field::row(
						__( 'Structure of the imported organisations', 'rooster-lms' ),
						self::structure_select( 'rooster-lms-import-structure', 'rooster-lms-import-structure-help' ),
						self::structure_help(),
						array( 'for' => 'rooster-lms-import-structure' )
					),
				)
				: array() )
			)
		);
		$total   = (int) array_sum( array_map( static fn( $count ): int => (int) $count->total, $preview->steps ) );
		$confirm = Ui::confirm(
			__( 'Start the import now? Make sure you have a database backup.', 'rooster-lms' ) . ' '
			/* translators: %s: the number of rows the preview counts. */
			. sprintf( _n( '%s row to bring over.', '%s rows to bring over.', $total, 'rooster-lms' ), Format::number( $total ) ),
			__( 'Start the import', 'rooster-lms' ),
			false
		);
		echo wp_kses( '</form>' . $confirm['dialog'], Kses::admin() );
		Card::footer();
		echo wp_kses(
			Ui::button(
				__( 'Start the import', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'form' => 'rooster-lms-import-start',
				) + $confirm['attrs']
			),
			Kses::admin()
		);
		if ( array() !== $preview->blocking ) {
			Card::note( __( 'The import cannot start while the checks above block it.', 'rooster-lms' ) );
		}
		Card::close();
	}

	public static function preview_html( ImportPreview $preview ): string {
		$body = '';
		foreach ( $preview->steps as $key => $count ) {
			$details = PreviewLabels::pairs( $count->breakdown );
			$body   .= '<tr><th scope="row" title="' . esc_attr( (string) $key ) . '">' . esc_html( PreviewLabels::step( (string) $key ) ) . '</th><td>' . esc_html( Format::number( $count->total ) ) . '</td><td>' . esc_html( '' === $details ? '—' : $details ) . '</td></tr>';
		}
		$html  = DataTable::bare(
			array(
				__( 'Step', 'rooster-lms' ),
				new Column( 'rows', __( 'Rows', 'rooster-lms' ), false, 'end' ),
				__( 'Details', 'rooster-lms' ),
			),
			$body,
			'rooster-lms-import-preview'
		);
		$html .= self::package_details_html( $preview->steps['packages'] ?? null );
		$html .= self::elementor_html( $preview->steps['elementor'] ?? null );
		if ( array() !== $preview->blocking ) {
			$html .= '<h3>' . esc_html__( 'Blocking checks', 'rooster-lms' ) . '</h3><ul class="rooster-lms-blocking">';
			foreach ( $preview->blocking as $finding ) {
				$html .= '<li><code>' . esc_html( (string) ( $finding['check'] ?? '' ) ) . '</code>' . ( ! empty( $finding['object_id'] ) ? ' #' . esc_html( (string) (int) $finding['object_id'] ) : '' ) . '</li>';
			}
			$html .= '</ul>';
		}
		return $html;
	}

	public static function package_details_html( ?StepCount $count ): string {
		if ( null === $count || array() === $count->details ) {
			return '';
		}
		$html  = '<h3>' . esc_html__( 'SCORM packages: missing files and original ZIPs', 'rooster-lms' ) . '</h3>';
		$html .= '<p class="description">' . esc_html__( 'Files the course data of the package refers to but its source lacks. A complete source shows 0; restore missing files before the cut-over (re-running the import later imports a changed source as a new package version).', 'rooster-lms' ) . '</p>';
		$body  = '';
		foreach ( $count->details as $row ) {
			$source = 'zip' === ( $row['source'] ?? '' ) ? __( 'original ZIP', 'rooster-lms' ) : __( 'folder', 'rooster-lms' );
			$body  .= '<tr><td>#' . esc_html( (string) (int) ( $row['course'] ?? 0 ) ) . '</td><td><code>' . esc_html( (string) ( $row['folder'] ?? '' ) ) . '</code></td><td>' . esc_html( $source ) . '</td><td>' . esc_html( Format::number( (int) ( $row['refs'] ?? 0 ) ) ) . '</td><td>' . esc_html( Format::number( (int) ( $row['missing'] ?? 0 ) ) ) . '</td><td>' . esc_html( '' === (string) ( $row['files'] ?? '' ) ? '—' : (string) $row['files'] ) . '</td></tr>';
		}
		return $html . DataTable::bare(
			array(
				__( 'Course post', 'rooster-lms' ),
				__( 'Folder', 'rooster-lms' ),
				__( 'Source', 'rooster-lms' ),
				new Column( 'refs', __( 'References', 'rooster-lms' ), false, 'end' ),
				new Column( 'missing', __( 'Missing', 'rooster-lms' ), false, 'end' ),
				__( 'First missing files', 'rooster-lms' ),
			),
			$body,
			'rooster-lms-import-assets'
		);
	}

	public static function elementor_html( ?StepCount $count ): string {
		if ( null === $count || 0 === $count->total || ! is_array( $count->details['types'] ?? null ) ) {
			return '';
		}
		return '<h3>' . esc_html__( 'Elementor pages: MasterStudy widgets', 'rooster-lms' ) . '</h3>'
			. '<p class="description">' . esc_html__( 'The MasterStudy widgets of Elementor pages, templates and headers/footers, and what the import makes of them. Dropped widgets leave an invisible note in the page; the import keeps the original page data and undo puts it back.', 'rooster-lms' ) . '</p>'
			. ElementorReport::html( $count->details );
	}

	private function render_runs(): void {
		echo '<h3>' . esc_html__( 'Runs', 'rooster-lms' ) . '</h3>';
		DataTable::display( new ImportRunsTable() );
	}

	public static function recent_runs( int $limit ): array {
		global $wpdb;
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE kind LIKE %s ORDER BY id DESC LIMIT %d', Db::table( 'runs' ), $wpdb->esc_like( 'import' ) . '%', max( 1, $limit ) ) as $row ) {
			$out[] = Run::from_row( $row );
		}
		return $out;
	}

	private function render_run( Run $run ): void {
		Card::open( self::PAGE, 'run' );
		if ( 'import' === $run->handler_kind() ) {
			echo '<div class="rooster-lms-import__summary">';
			echo wp_kses( self::bar( self::percent( $run ), __( 'Migration progress', 'rooster-lms' ) ), Kses::admin() );
			if ( RunStatus::DONE === $run->status ) {
				echo '<p class="rooster-lms-import__done"><strong>' . esc_html( self::done_sentence( $run ) ) . '</strong></p>';
				echo wp_kses( OrgWizardLinks::after_import_html( $run->totals ), Kses::admin() );
			}
			echo '</div>';
		}
		echo wp_kses( RunView::html( $run, AdminModule::IMPORT_SLUG ), Kses::admin() );
		Card::close();
		$report_run = 'import_undo' === $run->handler_kind() ? $run->parent_id : $run->id;
		$this->render_report( $report_run, $run->id );
		if ( 'import' === $run->handler_kind() && $run->status->is_final() && RunStatus::UNDONE !== $run->status ) {
			$this->render_undo( $run );
		}
	}

	private function render_report( int $import_run, int $shown_run ): void {
		if ( $import_run <= 0 ) {
			return;
		}
		$table  = new FindingsTable( $import_run, $shown_run );
		$counts = $table->counts();
		Card::open( self::PAGE, 'findings' );
		if ( array() === $counts ) {
			Card::empty_state( __( 'No findings.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		$body = '';
		foreach ( $counts as $check => $n ) {
			$body .= '<tr><th scope="row"><code>' . esc_html( $check ) . '</code></th><td>' . esc_html( Format::number( $n ) ) . '</td></tr>';
		}
		DataTable::display_bare( array( __( 'Check', 'rooster-lms' ), new Column( 'findings', __( 'Findings', 'rooster-lms' ), false, 'end' ) ), $body, 'rooster-lms-findings-counts' );
		echo '<h3>' . esc_html__( 'Details', 'rooster-lms' ) . '</h3>';
		DataTable::display( $table );
		Card::close();
	}

	public static function detail( array $detail ): string {
		$parts = array();
		foreach ( $detail as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$parts[] = PreviewLabels::pair( PreviewLabels::detail( (string) $key ), is_bool( $value ) ? ( $value ? '1' : '0' ) : (string) $value );
			} elseif ( is_array( $value ) ) {
				$parts[] = PreviewLabels::pair( PreviewLabels::detail( (string) $key ), implode( ',', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) );
			}
		}
		return mb_substr( implode( ', ', $parts ), 0, 300 );
	}

	private function render_undo( Run $run, bool $newest = false ): void {
		$text   = __( 'Undo removes what the import created and puts back what it changed (posts, categories, translations, settings). Only the newest import of a source can be undone. Back up the database first.', 'rooster-lms' );
		$typed  = 'rooster-lms-undo-typed-' . $run->id;
		$rows   = Card::rows_html(
			array(
				Field::row(
					/* translators: %d: run number. */
					sprintf( __( 'Type the run number (%d) to confirm', 'rooster-lms' ), $run->id ),
					'<input type="text" id="' . esc_attr( $typed ) . '" name="typed" class="small-text" autocomplete="off" required />',
					'',
					array(
						'for'      => $typed,
						'required' => true,
					)
				),
				Field::row(
					__( 'Later activity', 'rooster-lms' ),
					Ui::check( '<input type="checkbox" name="force" value="1" />', esc_html__( 'Undo even if learners, managers or administrators have worked with the imported data since', 'rooster-lms' ) ),
					'',
					array(
						'id'     => $typed . '-force-row',
						'layout' => 'check',
					)
				),
			)
		);
		$button = Ui::button( __( 'Undo the import', 'rooster-lms' ), 'destructive', array( 'type' => 'submit' ) );
		if ( $newest ) {
			/* translators: %d: run number. */
			echo '<h3>' . esc_html( sprintf( __( 'Undo the newest migration (run #%d)', 'rooster-lms' ), $run->id ) ) . '</h3>';
			echo '<p class="description">' . esc_html( $text ) . '</p>';
			echo wp_kses( AdminPost::form( 'rooster_lms_import_undo', $run->id, array(), 'rooster-lms-import-undo' ) . $rows . '<p>' . $button . '</p></form>', Kses::admin() );
			return;
		}
		echo wp_kses( AdminPost::form( 'rooster_lms_import_undo', $run->id, array(), 'rooster-lms-import-undo' ), Kses::admin() );
		Card::open( self::PAGE, 'undo' );
		echo wp_kses( $rows, Kses::admin() );
		Card::footer();
		echo wp_kses( $button, Kses::admin() );
		Card::note( $text );
		Card::close();
		echo '</form>';
	}

	public function start(): void {
		AdminPost::verify( 'rooster_lms_import_start', AdminModule::IMPORT_CAP );
		$source  = Request::posted_key( 'source' );
		$options = Request::posted_flag( 'allow_active_source' ) ? array( 'allow_active_source' => true ) : array();
		if ( Request::posted_flag( 'prerequisites_shown' ) && ! Request::posted_flag( 'apply_prerequisites' ) ) {
			$options['apply_prerequisites'] = false;
		}
		if ( Request::posted_flag( 'email_templates_shown' ) && ! Request::posted_flag( 'email_templates_enabled' ) ) {
			$options['email_templates_enabled'] = false;
		}
		$structure = OrgStructure::clean( Request::posted_key( OrgStructure::OPTION ) ) ?? OrgStructure::AUTO;
		if ( OrgStructure::AUTO !== $structure ) {
			$options[ OrgStructure::OPTION ] = $structure;
		}
		$run    = 0;
		$result = AdminPost::attempt(
			static function () use ( $source, $options, &$run ): string {
				$run = Services::imports()->start( $source, $options, AdminPost::actor() )->id;
				Services::runs()->enqueue( $run );
				return 'import_started';
			}
		);
		if ( 'home' === Request::posted_key( 'from' ) ) {
			AdminPost::redirect( AdminModule::page_url( AdminModule::IMPORT_SLUG ), $result[0] );
			return;
		}
		$args = $run > 0
			? array( 'run' => $run )
			: array(
				'source'  => $source,
				'preview' => 1,
			);
		AdminPost::redirect( AdminModule::page_url( AdminModule::IMPORT_SLUG, $args ), $result[0] );
	}

	public function undo(): void {
		$id     = AdminPost::verify( 'rooster_lms_import_undo', AdminModule::IMPORT_CAP );
		$typed  = Request::posted_text( 'typed', 20 );
		$force  = Request::posted_flag( 'force' );
		$target = AdminModule::page_url( AdminModule::IMPORT_SLUG, array( 'run' => $id ) );
		if ( trim( ltrim( $typed, '#' ) ) !== (string) $id ) {
			AdminPost::redirect( $target, 'undo_not_confirmed' );
			return;
		}
		$undo   = 0;
		$result = AdminPost::attempt(
			static function () use ( $id, $force, &$undo ): string {
				$undo = Services::imports()->undo( $id, AdminPost::actor(), $force )->id;
				Services::runs()->enqueue( $undo );
				return 'undo_started';
			}
		);
		AdminPost::redirect( $undo > 0 ? AdminModule::page_url( AdminModule::IMPORT_SLUG, array( 'run' => $undo ) ) : $target, $result[0] );
	}
}
