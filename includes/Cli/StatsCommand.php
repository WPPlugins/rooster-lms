<?php

namespace RoosterLMS\Cli;

use RoosterLMS\Data\Db;
use RoosterLMS\Ledger\UnitStats;
use RoosterLMS\Orgs\OrgDeletion;
use RoosterLMS\Orgs\OrgStatus;

defined( 'ABSPATH' ) || exit;

final class StatsCommand {

	public function __construct( private readonly Output $out = new WpCliOutput() ) {}

	/**
	 * Compares the stored statistics with a recount from the sources; with --repair, applies the difference. Exit code
	 * 1 when a difference was found and not repaired.
	 *
	 * ## OPTIONS
	 *
	 * [--org=<id>]
	 * : One organisation (default: every organisation that is not deleted).
	 *
	 * [--repair]
	 * : Repair the rows that differ (in the writers' own way: as deltas, so concurrent writes are kept).
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function verify( array $args, array $assoc_args ): void {
		unset( $args );
		$repair = isset( $assoc_args['repair'] );
		$rows   = array();
		$left   = 0;
		$busy   = 0;
		foreach ( $this->orgs( $assoc_args ) as $org_id ) {
			$result = UnitStats::check( $org_id, $repair );
			$rows[] = array(
				'org'        => $org_id,
				'rows'       => $result['rows'],
				'mismatches' => $result['mismatches'],
				'repaired'   => $result['repaired'],
				'units'      => $result['busy'] ? 'busy' : implode( ',', array_slice( $result['units'], 0, 20 ) ),
			);
			$left  += $repair ? 0 : $result['mismatches'];
			$busy  += $result['busy'] ? 1 : 0;
		}
		$this->out->rows( $rows, array( 'org', 'rows', 'mismatches', 'repaired', 'units' ), (string) ( $assoc_args['format'] ?? 'table' ) );
		if ( $left > 0 ) {
			$this->out->warning( sprintf( '%d rows differ; run again with --repair.', $left ) );
			$this->out->halt( 1 );
		}
		if ( $busy > 0 ) {
			$this->out->warning( sprintf( '%d organisations were being repaired by another process; run again later.', $busy ) );
			$this->out->halt( 1 );
		}
		$this->out->success( 'Done.' );
	}

	/**
	 * Fills (or refills) the statistics of an organisation: recount, repair until clean, mark it filled so reports read
	 * the stored rows.
	 *
	 * ## OPTIONS
	 *
	 * [--org=<id>]
	 * : One organisation.
	 *
	 * [--all]
	 * : Every organisation that is not deleted.
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function rebuild( array $args, array $assoc_args ): void {
		unset( $args );
		if ( ! isset( $assoc_args['org'] ) && ! isset( $assoc_args['all'] ) ) {
			$this->out->error( 'Give --org=<id> or --all.' );
		}
		$rows   = array();
		$unfill = 0;
		$differ = 0;
		foreach ( $this->orgs( $assoc_args ) as $org_id ) {
			$t      = microtime( true );
			$result = UnitStats::fill( $org_id );
			$rows[] = array(
				'org'     => $org_id,
				'rows'    => $result['rows'],
				'written' => $result['repaired'],
				'passes'  => $result['passes'],
				'left'    => $result['busy'] ? 'busy' : $result['left'],
				'filled'  => $result['filled'] ? 'yes' : 'no',
				'seconds' => round( microtime( true ) - $t, 2 ),
			);
			if ( ! $result['filled'] ) {
				++$unfill;
				$differ += $result['left'];
			}
		}
		$this->out->rows( $rows, array( 'org', 'rows', 'written', 'passes', 'left', 'filled', 'seconds' ), (string) ( $assoc_args['format'] ?? 'table' ) );
		if ( $unfill > 0 ) {
			$this->out->warning( sprintf( 'Not filled: %d organisations (%d rows still differ, or another repair was running); they are read live until a fill ends clean. Run again later.', $unfill, $differ ) );
			$this->out->halt( 1 );
		}
		$this->out->success( 'Done.' );
	}

	/**
	 * Lists the fill and check state of the organisations' statistics.
	 *
	 * ## OPTIONS
	 *
	 * [--org=<id>]
	 * : One organisation.
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( array $args, array $assoc_args ): void {
		unset( $args );
		$rows = array();
		foreach ( $this->orgs( $assoc_args ) as $org_id ) {
			$status = UnitStats::status( $org_id );
			$rows[] = array(
				'org'         => $org_id,
				'filled'      => null !== $status && 1 === $status['state'] ? 'yes' : 'no',
				'filled_at'   => $status['filled_at'] ?? '',
				'verified_at' => $status['verified_at'] ?? '',
				'mismatches'  => $status['mismatches'] ?? 0,
			);
		}
		$this->out->rows( $rows, array( 'org', 'filled', 'filled_at', 'verified_at', 'mismatches' ), (string) ( $assoc_args['format'] ?? 'table' ) );
	}

	private function orgs( array $assoc_args ): array {
		if ( isset( $assoc_args['org'] ) ) {
			$org_id = absint( $assoc_args['org'] );
			$status = $org_id > 0 ? Db::value( 'SELECT status FROM %i WHERE id = %d /* outside-tx */', Db::table( 'orgs' ), $org_id ) : null;
			if ( null === $status || OrgStatus::DELETED->value === (int) $status ) {
				$this->out->error( 'Unknown organisation.' );
			}
			if ( OrgDeletion::in_progress( $org_id ) ) {
				$this->out->error( 'The organisation is being deleted.' );
			}
			return array( $org_id );
		}
		$ids = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE status <> %d ORDER BY id /* outside-tx */', Db::table( 'orgs' ), OrgStatus::DELETED->value ) );
		return array_values( array_filter( $ids, static fn( int $id ): bool => ! OrgDeletion::in_progress( $id ) ) );
	}
}
