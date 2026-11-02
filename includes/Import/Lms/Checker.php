<?php

namespace RoosterLMS\Import\Lms;

defined( 'ABSPATH' ) || exit;

final class Checker {

	public function __construct( private readonly LmsSource $source ) {}

	public function run(): array {
		$checks  = array_merge( $this->source->checker_rows(), ( new Inventory( $this->source ) )->rows(), $this->untouched(), $this->engines() );
		$problem = array();
		foreach ( $checks as $check ) {
			if ( 'no' === $check['ok'] ) {
				$problem[] = $check['check'];
			}
		}
		return array(
			'checks'   => $checks,
			'problems' => $problem,
		);
	}

	private function untouched(): array {
		$changed = Snapshot::changed( $this->source );
		if ( null === $changed ) {
			return array(
				array(
					'check'    => 'source_untouched',
					'expected' => 0,
					'actual'   => 0,
					'ok'       => 'warn',
				),
			);
		}
		$out = array( self::row( 'source_untouched', 0, count( $changed ) ) );
		foreach ( $changed as $part ) {
			$out[] = self::row( 'source_changed:' . $part, 0, 1 );
		}
		return $out;
	}

	private function engines(): array {
		$out = array();
		foreach ( $this->source->detect()->signals as $signal => $value ) {
			if ( str_starts_with( (string) $signal, 'engine:' ) ) {
				$out[] = array(
					'check'    => 'source_engine:' . substr( (string) $signal, 7 ) . ':' . strtolower( (string) $value ),
					'expected' => 0,
					'actual'   => 1,
					'ok'       => 'warn',
				);
			}
		}
		return $out;
	}

	public static function row( string $check, int $expected, int $actual ): array {
		return array(
			'check'    => $check,
			'expected' => $expected,
			'actual'   => $actual,
			'ok'       => $expected === $actual ? 'yes' : 'no',
		);
	}
}
