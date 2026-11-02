<?php

namespace RoosterLMS\Import\Amelia;

use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\Ledger;
use RoosterLMS\Import\LedgerMode;

defined( 'ABSPATH' ) || exit;

final class Config {

	public const DEFAULTS = array(
		'group_months'   => true,
		'extra_months'   => '',
		'min_series'     => 2,
		'instalments'    => true,
		'lesson_mode'    => 'per_period',
		'skip_tags'      => 'test',
		'skip_statuses'  => 'rejected,canceled',
		'match_email'    => false,
		'timezone'       => '',
		'no_meeting_url' => '',
		'dedupe_blocks'  => true,
		'overrides'      => array(),
	);

	public const TYPE = 'config';

	public const SAVED = 'saved';

	public static function normalize( array $in ): array {
		$out = self::DEFAULTS;
		foreach ( array( 'group_months', 'instalments', 'match_email', 'dedupe_blocks' ) as $flag ) {
			if ( array_key_exists( $flag, $in ) ) {
				$out[ $flag ] = (bool) $in[ $flag ];
			}
		}
		if ( isset( $in['min_series'] ) && is_numeric( $in['min_series'] ) ) {
			$out['min_series'] = max( 2, min( 50, (int) $in['min_series'] ) );
		}
		if ( isset( $in['lesson_mode'] ) && in_array( $in['lesson_mode'], array( 'per_period', 'per_event' ), true ) ) {
			$out['lesson_mode'] = $in['lesson_mode'];
		}
		foreach ( array( 'extra_months', 'skip_tags', 'skip_statuses' ) as $list ) {
			if ( isset( $in[ $list ] ) && is_string( $in[ $list ] ) ) {
				$out[ $list ] = implode( ',', self::list( $in[ $list ] ) );
			}
		}
		if ( isset( $in['timezone'] ) && is_string( $in['timezone'] ) ) {
			$tz              = trim( $in['timezone'] );
			$out['timezone'] = '' === $tz || \RoosterLMS\Live\Schedule::is_zone( $tz ) ? $tz : '';
		}
		if ( isset( $in['no_meeting_url'] ) && is_string( $in['no_meeting_url'] ) ) {
			$out['no_meeting_url'] = \RoosterLMS\Live\Providers\LinkProvider::clean_url( $in['no_meeting_url'] );
		}
		if ( isset( $in['overrides'] ) && is_array( $in['overrides'] ) ) {
			$overrides = array();
			foreach ( $in['overrides'] as $event => $choice ) {
				$choice = is_string( $choice ) ? trim( $choice ) : '';
				if ( (int) $event > 0 && '' !== $choice && 'auto' !== $choice && preg_match( '/^(skip|own|[sie]:[0-9a-f]{1,40}|e:\d+)$/', $choice ) ) {
					$overrides[ (int) $event ] = $choice;
				}
			}
			ksort( $overrides );
			$out['overrides'] = $overrides;
		}
		return $out;
	}

	public static function list( string $text ): array {
		$items = array_map( 'trim', explode( ',', $text ) );
		return array_values( array_unique( array_filter( $items, static fn( string $s ): bool => '' !== $s ) ) );
	}

	public static function saved(): array {
		$entry = self::ledger()->get_many( self::TYPE, array( self::SAVED ) )[ self::SAVED ] ?? null;
		return self::normalize( is_array( $entry?->prev ) ? $entry->prev : array() );
	}

	public static function save( array $choices ): array {
		$choices = self::normalize( $choices );
		$ledger  = self::ledger();
		$ledger->put( self::TYPE, self::SAVED, ImportObject::SETTING, 0, sha1( (string) wp_json_encode( $choices ) ), LedgerMode::EXTERNAL, $choices, 0 );
		$ledger->refresh_prev( self::TYPE, self::SAVED, $choices, 0 );
		return $choices;
	}

	public static function for_context( ImportContext $c ): array {
		if ( is_array( $c->options['amelia'] ?? null ) ) {
			return self::normalize( $c->options['amelia'] );
		}
		if ( $c->run->id > 0 ) {
			$key   = 'run:' . $c->run->id;
			$entry = self::ledger()->get_many( self::TYPE, array( $key ) )[ $key ] ?? null;
			if ( null !== $entry && is_array( $entry->prev ) ) {
				return self::normalize( $entry->prev );
			}
		}
		return self::saved();
	}

	public static function snapshot( ImportContext $c ): void {
		if ( $c->dry_run || $c->run->id <= 0 || is_array( $c->options['amelia'] ?? null ) ) {
			return;
		}
		$choices = self::for_context( $c );
		$c->ledger->put( self::TYPE, 'run:' . $c->run->id, ImportObject::SETTING, 0, sha1( (string) wp_json_encode( $choices ) ), LedgerMode::EXTERNAL, $choices, $c->run->id );
	}

	private static function ledger(): Ledger {
		return new Ledger( AmeliaSource::ID );
	}
}
