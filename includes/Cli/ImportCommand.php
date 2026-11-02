<?php

namespace RoosterLMS\Cli;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\MasterStudy\Checker;
use RoosterLMS\Import\MasterStudy\ElementorStep;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Snapshot;
use RoosterLMS\Import\OrgStructure;
use RoosterLMS\Jobs\Run;

defined( 'ABSPATH' ) || exit;

final class ImportCommand {

	public function __construct( private readonly Output $out = new WpCliOutput() ) {}

	/**
	 * Lists the import sources and what each detects on this site.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function detect( array $args, array $assoc_args ): void {
		unset( $args );
		$rows = array();
		foreach ( Services::imports()->detect_all() as $id => $detection ) {
			$signals = array();
			foreach ( $detection->signals as $key => $value ) {
				$signals[] = $key . '=' . ( is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : (string) (int) $value );
			}
			$components = array();
			foreach ( $detection->components as $name => $version ) {
				$components[] = $name . ( '' !== (string) $version ? '=' . $version : '' );
			}
			$rows[] = array(
				'source'     => $id,
				'found'      => $detection->found ? 'yes' : 'no',
				'components' => implode( ', ', $components ),
				'signals'    => implode( ', ', $signals ),
			);
		}
		$this->out->rows( $rows, array( 'source', 'found', 'components', 'signals' ), self::format( $assoc_args ) );
	}

	/**
	 * Shows what an import would do (writes nothing).
	 *
	 * ## OPTIONS
	 *
	 * --source=<id>
	 * : Source ID (masterstudy).
	 *
	 * [--allow-active-source]
	 * : Do not block on an active source plugin.
	 *
	 * [--skip-prerequisites]
	 * : Leave the source's course prerequisites out (they are applied by default; the preview shows learners_locked).
	 *
	 * [--org-structure=<key>]
	 * : Structure template of the organisations it creates: auto (the organisation only, or organisation and locations
	 * when the source has locations) or a template key.
	 * ---
	 * default: auto
	 * ---
	 *
	 * [--email-templates-off]
	 * : Import the source's e-mail templates switched off (by default they keep the source's on/off).
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function preview( array $args, array $assoc_args ): void {
		unset( $args );
		try {
			$preview = Services::imports()->preview( self::source( $assoc_args ), self::options( $assoc_args ), self::actor() );
		} catch ( DomainError $e ) {
			$this->fail( $e );
		}
		if ( 'json' === self::format( $assoc_args ) ) {
			$this->out->line( (string) wp_json_encode( $preview->to_array() ) );
			return;
		}
		$rows = array();
		foreach ( $preview->steps as $key => $count ) {
			$rows[] = array(
				'step'      => $key,
				'total'     => $count->total,
				'breakdown' => self::pairs( $count->breakdown ),
			);
		}
		$this->out->rows( $rows, array( 'step', 'total', 'breakdown' ), 'table' );
		$assets = isset( $preview->steps['packages'] ) ? $preview->steps['packages']->details : array();
		if ( array() !== $assets ) {
			$this->out->line( 'SCORM packages with missing files (Rise course data vs the source) or read from the original ZIP:' );
			$this->out->rows( $assets, array( 'course', 'folder', 'source', 'refs', 'missing', 'files' ), 'table' );
		}
		if ( array() !== $preview->blocking ) {
			$this->out->rows( $preview->blocking, array( 'check', 'object_id' ), 'table' );
			$this->out->warning( 'Blocking findings: start refuses until they are resolved.' );
		}
	}

	/**
	 * Creates an import run (prints its ID); run it with `run --run=<id> --until-done`, or pass --until-done here to
	 * run it at once in the same command (recommended: a run left QUEUED for ten minutes is handed to Action
	 * Scheduler by the hourly sweep).
	 *
	 * ## OPTIONS
	 *
	 * --source=<id>
	 * : Source ID (masterstudy).
	 *
	 * [--allow-active-source]
	 * : Do not block on an active source plugin.
	 *
	 * [--skip-prerequisites]
	 * : Leave the source's course prerequisites out (they are applied by default; the preview shows learners_locked).
	 *
	 * [--org-structure=<key>]
	 * : Structure template of the organisations it creates: auto (the organisation only, or organisation and locations
	 * when the source has locations) or a template key.
	 * ---
	 * default: auto
	 * ---
	 *
	 * [--email-templates-off]
	 * : Import the source's e-mail templates switched off (by default they keep the source's on/off).
	 *
	 * [--until-done]
	 * : Work the new run inline at once until it is final or paused (as `run --until-done`).
	 *
	 * [--budget=<seconds>]
	 * : Seconds per step with --until-done.
	 * ---
	 * default: 20
	 * ---
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function start( array $args, array $assoc_args ): void {
		unset( $args );
		try {
			$run = Services::imports()->start( self::source( $assoc_args ), self::options( $assoc_args ), self::actor() );
		} catch ( DomainError $e ) {
			$this->fail( $e );
		}
		$this->out->line( (string) $run->id );
		$this->out->success( sprintf( 'Run %d created (%s).', $run->id, $run->kind ) );
		$this->until_done( $run, $assoc_args );
	}

	/**
	 * Works an import or undo run inline (never through Action Scheduler).
	 *
	 * ## OPTIONS
	 *
	 * --run=<id>
	 * : Run ID.
	 *
	 * [--budget=<seconds>]
	 * : Seconds per step.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--until-done]
	 * : Keep stepping until the run is final or paused.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function run( array $args, array $assoc_args ): void {
		unset( $args );
		$id     = absint( $assoc_args['run'] ?? 0 );
		$budget = max( 1, absint( $assoc_args['budget'] ?? 20 ) );
		$run    = Services::runs()->get( $id );
		if ( null === $run || ! in_array( $run->handler_kind(), array( 'import', 'import_undo' ), true ) ) {
			$this->out->error( 'No import run ' . $id . '.' );
		}
		try {
			$run = ! empty( $assoc_args['until-done'] ) ? Services::runs()->run_until_done( $id, $budget ) : Services::runs()->step( $id, $budget );
		} catch ( DomainError $e ) {
			$this->fail( $e );
		}
		$this->show_run( $run );
	}

	/**
	 * Shows a run's status and totals.
	 *
	 * ## OPTIONS
	 *
	 * --run=<id>
	 * : Run ID.
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( array $args, array $assoc_args ): void {
		unset( $args );
		$run = Services::runs()->get( absint( $assoc_args['run'] ?? 0 ) );
		if ( null === $run ) {
			$this->out->error( 'No such run.' );
		}
		if ( 'json' === self::format( $assoc_args ) ) {
			$this->out->line( (string) wp_json_encode( $run->to_array() ) );
			return;
		}
		$this->show_run( $run );
	}

	/**
	 * Lists a run's findings (IDs and codes only).
	 *
	 * ## OPTIONS
	 *
	 * --run=<id>
	 * : Run ID.
	 *
	 * [--after=<id>]
	 * : Last finding ID of the previous page.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--limit=<n>]
	 * : Findings per page (≤ 500).
	 * ---
	 * default: 100
	 * ---
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function report( array $args, array $assoc_args ): void {
		unset( $args );
		$run  = absint( $assoc_args['run'] ?? 0 );
		$rows = array();
		foreach ( Services::imports()->report( $run, absint( $assoc_args['after'] ?? 0 ), max( 1, min( 500, absint( $assoc_args['limit'] ?? 100 ) ) ) ) as $finding ) {
			$rows[] = array(
				'id'          => $finding['id'],
				'check'       => $finding['check'],
				'object_type' => $finding['object_type'],
				'object_id'   => $finding['object_id'],
				'detail'      => (string) wp_json_encode( self::scalars( $finding['detail'] ) ),
			);
		}
		$this->out->rows( $rows, array( 'id', 'check', 'object_type', 'object_id', 'detail' ), self::format( $assoc_args ) );
		$counts = array();
		foreach ( ( new \RoosterLMS\Import\Findings() )->counts( $run ) as $check => $n ) {
			$counts[] = array(
				'check'    => $check,
				'findings' => $n,
			);
		}
		if ( 'table' === self::format( $assoc_args ) && array() !== $counts ) {
			$this->out->rows( $counts, array( 'check', 'findings' ), 'table' );
		}
	}

	/**
	 * Reports what the import would make of the MasterStudy widgets of Elementor pages, templates and headers/footers
	 * (A2-PLAN 7.4): per widget type its count, the target widget and the posts; dropped and unknown types; posts per
	 * post type. Read-only: writes nothing, needs no source plugin. Counts, types and post IDs only.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @subcommand elementor-report
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function elementor_report( array $args, array $assoc_args ): void {
		unset( $args );
		$report = ElementorStep::report();
		if ( 'json' === self::format( $assoc_args ) ) {
			$this->out->line( (string) wp_json_encode( $report ) );
			return;
		}
		$this->out->line( sprintf( 'Documents: %d, MasterStudy widgets: %d (dropped: %d, unknown: %d).', $report['posts'], $report['widgets'], array_sum( $report['dropped'] ), array_sum( $report['unknown'] ) ) );
		$rows = array();
		foreach ( $report['types'] as $type => $entry ) {
			$posts  = array_slice( $entry['posts'], 0, 10 );
			$rows[] = array(
				'type'   => $type,
				'count'  => $entry['count'],
				'target' => $entry['target'],
				'posts'  => implode( ',', $posts ) . ( count( $entry['posts'] ) > 10 ? ',…' : '' ),
				'notes'  => implode( ',', array_merge( isset( $report['dropped'][ $type ] ) ? array( 'dropped' ) : array(), isset( $report['unknown'][ $type ] ) ? array( 'unknown' ) : array(), $report['notes'][ $type ] ?? array() ) ),
			);
		}
		$this->out->rows( $rows, array( 'type', 'count', 'target', 'posts', 'notes' ), 'table' );
		$types = array();
		foreach ( $report['post_types'] as $post_type => $n ) {
			$types[] = array(
				'post_type' => $post_type,
				'documents' => $n,
			);
		}
		if ( array() !== $types ) {
			$this->out->rows( $types, array( 'post_type', 'documents' ), 'table' );
		}
	}

	/**
	 * Checks an import: every hotel's report against LMS RM 2.0.0's figures, placeholder learners, categories,
	 * courses, packages, a launch sample, pending notifications. Exits 1 on a difference that is not documented.
	 *
	 * ## OPTIONS
	 *
	 * [--source=<id>]
	 * : Source ID.
	 * ---
	 * default: masterstudy
	 * ---
	 *
	 * [--sample=<n>]
	 * : Package items to launch-check.
	 * ---
	 * default: 10
	 * ---
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function check( array $args, array $assoc_args ): void {
		unset( $args );
		$id = (string) ( $assoc_args['source'] ?? Schema::SOURCE );
		if ( Schema::SOURCE !== $id ) {
			$source = \RoosterLMS\Domain\Services::imports()->sources()[ $id ] ?? null;
			if ( ! $source instanceof \RoosterLMS\Import\Lms\LmsSource ) {
				$this->out->error( 'This source has no checks.' );
			}
			$result = $source->checker()->run() + array( 'hotels' => array() );
		} else {
			$result = ( new Checker() )->run( max( 0, absint( $assoc_args['sample'] ?? 10 ) ) );
		}
		if ( 'json' === self::format( $assoc_args ) ) {
			$this->out->line( (string) wp_json_encode( $result ) );
		} else {
			if ( array() !== $result['hotels'] ) {
				$this->out->rows( $result['hotels'], array_keys( $result['hotels'][0] ), 'table' );
			}
			$this->out->rows( $result['checks'], array( 'check', 'expected', 'actual', 'ok' ), 'table' );
		}
		if ( array() !== $result['problems'] ) {
			$this->out->warning( 'Differences: ' . implode( ', ', $result['problems'] ) );
			$this->out->halt( 1 );
		}
		$this->out->success( 'Every check passed.' );
	}

	/**
	 * Creates the undo run of an import run (the newest of its source only); run it with `run --run=<id>`.
	 *
	 * ## OPTIONS
	 *
	 * --run=<id>
	 * : Import run ID.
	 *
	 * [--force]
	 * : Undo even when learners, managers or admins acted on imported objects since.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * [--until-done]
	 * : Work the new undo run inline at once until it is final or paused (as `run --until-done`).
	 *
	 * [--budget=<seconds>]
	 * : Seconds per step with --until-done.
	 * ---
	 * default: 20
	 * ---
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function undo( array $args, array $assoc_args ): void {
		unset( $args );
		$id = absint( $assoc_args['run'] ?? 0 );
		if ( empty( $assoc_args['yes'] ) ) {
			$this->out->confirm( sprintf( 'Undo import run %d? Its organisations, courses, members, grants and progress are deleted and the adopted posts and terms restored.', $id ) );
		}
		try {
			$run = Services::imports()->undo( $id, self::actor(), ! empty( $assoc_args['force'] ) );
		} catch ( DomainError $e ) {
			$this->fail( $e );
		}
		$this->out->line( (string) $run->id );
		$this->out->success( sprintf( 'Undo run %d created for import run %d.', $run->id, $id ) );
		$this->until_done( $run, $assoc_args );
	}

	private function until_done( Run $run, array $assoc_args ): void {
		if ( empty( $assoc_args['until-done'] ) ) {
			return;
		}
		try {
			$run = Services::runs()->run_until_done( $run->id, max( 1, absint( $assoc_args['budget'] ?? 20 ) ) );
		} catch ( DomainError $e ) {
			$this->fail( $e );
		}
		$this->show_run( $run );
	}

	/**
	 * Writes a fingerprint (sha256 per row, IDs only) of the posts, WPML rows, terms and options an import touches.
	 *
	 * ## OPTIONS
	 *
	 * --out=<file>
	 * : JSON file to write.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function snapshot( array $args, array $assoc_args ): void {
		unset( $args );
		$file = (string) ( $assoc_args['out'] ?? '' );
		if ( '' === $file ) {
			$this->out->error( '--out is required.' );
		}
		$snapshot = Snapshot::take();
		$json     = (string) wp_json_encode( $snapshot );
		if ( ! \RoosterLMS\Core\Files::put( $file, $json ) ) {
			$this->out->error( 'Cannot write the file.' );
		}
		$rows = array();
		foreach ( $snapshot as $section => $hashes ) {
			$rows[] = array(
				'section' => $section,
				'rows'    => count( $hashes ),
			);
		}
		$this->out->rows( $rows, array( 'section', 'rows' ), 'table' );
		$this->out->success( 'Snapshot written (sha256 ' . hash( 'sha256', $json ) . ').' );
	}

	/**
	 * Compares two snapshots; exits 1 when they differ.
	 *
	 * ## OPTIONS
	 *
	 * <a>
	 * : Earlier snapshot file.
	 *
	 * <b>
	 * : Later snapshot file.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function compare( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		$a = self::read( (string) ( $args[0] ?? '' ) );
		$b = self::read( (string) ( $args[1] ?? '' ) );
		if ( null === $a || null === $b ) {
			$this->out->error( 'Cannot read both snapshots.' );
		}
		$diff = Snapshot::compare( $a, $b );
		if ( array() === $diff ) {
			$this->out->success( 'The snapshots are equal.' );
			return;
		}
		$rows = array();
		foreach ( $diff as $section => $d ) {
			$rows[] = array(
				'section' => $section,
				'added'   => count( $d['added'] ),
				'removed' => count( $d['removed'] ),
				'changed' => count( $d['changed'] ),
				'keys'    => implode( ' ', array_slice( array_merge( $d['added'], $d['removed'], $d['changed'] ), 0, 20 ) ),
			);
		}
		$this->out->rows( $rows, array( 'section', 'added', 'removed', 'changed', 'keys' ), 'table' );
		$this->out->error( 'The snapshots differ.' );
	}

	private function show_run( Run $run ): void {
		$this->out->line( sprintf( 'Run %d (%s): %s', $run->id, $run->kind, $run->status->slug() ) );
		$rows = array();
		foreach ( $run->totals as $step => $counters ) {
			foreach ( is_array( $counters ) ? $counters : array( 'value' => $counters ) as $key => $value ) {
				$rows[] = array(
					'step'    => (string) $step,
					'counter' => (string) $key,
					'value'   => is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ),
				);
			}
		}
		if ( array() !== $rows ) {
			$this->out->rows( $rows, array( 'step', 'counter', 'value' ), 'table' );
		}
	}

	private function fail( DomainError $e ): never {
		$detail = self::scalars( $e->data );
		$this->out->error( $e->error->value . ( array() !== $detail ? ' ' . (string) wp_json_encode( $detail ) : '' ) );
	}

	private static function actor(): Actor {
		$user = get_current_user_id();
		return $user > 0 && current_user_can( 'rooster_lms_import' ) ? Actor::admin( $user ) : Actor::system();
	}

	private static function source( array $assoc_args ): string {
		return sanitize_key( (string) ( $assoc_args['source'] ?? '' ) );
	}

	private static function options( array $assoc_args ): array {
		$structure = OrgStructure::clean( $assoc_args['org-structure'] ?? OrgStructure::AUTO );
		if ( null === $structure ) {
			DomainError::raise( \RoosterLMS\Domain\ErrorCode::INVALID, array( 'reason' => OrgStructure::OPTION ) );
		}
		return array(
			'allow_active_source'     => ! empty( $assoc_args['allow-active-source'] ),
			'apply_prerequisites'     => empty( $assoc_args['skip-prerequisites'] ),
			OrgStructure::OPTION      => $structure,
			'email_templates_enabled' => empty( $assoc_args['email-templates-off'] ),
		);
	}

	private static function format( array $assoc_args ): string {
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		return in_array( $format, array( 'table', 'json' ), true ) ? $format : 'table';
	}

	private static function pairs( array $counts ): string {
		$out = array();
		foreach ( $counts as $key => $value ) {
			$out[] = $key . '=' . (int) $value;
		}
		return implode( ', ', $out );
	}

	private static function scalars( array $data ): array {
		$out = array();
		foreach ( $data as $key => $value ) {
			if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) ) {
				$out[ $key ] = $value;
			} elseif ( is_string( $value ) && 1 === preg_match( '/^[a-z0-9_:\-]{0,64}$/', $value ) ) {
				$out[ $key ] = $value;
			} elseif ( is_array( $value ) ) {
				$out[ $key ] = self::scalars( $value );
			}
		}
		return $out;
	}

	private static function read( string $file ): ?array {
		if ( '' === $file || ! is_readable( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- WP-CLI reads the operator's file.
		return is_array( $data ) ? $data : null;
	}
}
