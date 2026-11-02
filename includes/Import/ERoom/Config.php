<?php

namespace RoosterLMS\Import\ERoom;

use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\Ledger;
use RoosterLMS\Import\LedgerMode;

defined( 'ABSPATH' ) || exit;

final class Config {

	public const DEFAULTS = array(
		'place'     => 'standalone',
		'places'    => array(),
		'groups'    => array(),
		'elementor' => true,
	);

	public const TYPE = 'config';

	public const SAVED = 'saved';

	public const GROUPS_MAX = 50;

	public static function normalize( array $in ): array {
		$out = self::DEFAULTS;
		if ( isset( $in['place'] ) && in_array( $in['place'], array( 'standalone', 'own' ), true ) ) {
			$out['place'] = $in['place'];
		}
		if ( array_key_exists( 'elementor', $in ) ) {
			$out['elementor'] = (bool) $in['elementor'];
		}
		if ( isset( $in['places'] ) && is_array( $in['places'] ) ) {
			$places = array();
			foreach ( $in['places'] as $post => $choice ) {
				$choice = is_string( $choice ) ? trim( $choice ) : '';
				if ( (int) $post > 0 && self::valid( $choice ) && 'auto' !== $choice ) {
					$places[ (int) $post ] = $choice;
				}
			}
			ksort( $places );
			$out['places'] = $places;
		}
		if ( isset( $in['groups'] ) && is_array( $in['groups'] ) ) {
			$groups = array();
			foreach ( $in['groups'] as $n => $title ) {
				$title = is_string( $title ) ? trim( sanitize_text_field( $title ) ) : '';
				if ( (int) $n >= 1 && (int) $n <= self::GROUPS_MAX && '' !== $title ) {
					$groups[ (int) $n ] = mb_substr( $title, 0, 190 );
				}
			}
			ksort( $groups );
			$out['groups'] = $groups;
		}
		return $out;
	}

	public static function valid( string $choice ): bool {
		if ( in_array( $choice, array( 'auto', 'standalone', 'own', 'skip' ), true ) ) {
			return true;
		}
		if ( preg_match( '/^(course|unit):(\d{1,19})$/', $choice, $m ) ) {
			return (int) $m[2] > 0;
		}
		return 1 === preg_match( '/^group:(\d{1,2})$/', $choice, $m ) && (int) $m[1] >= 1 && (int) $m[1] <= self::GROUPS_MAX;
	}

	public static function place_of( array $config, int $post_id, bool $purchasable ): string {
		$own = (string) ( $config['places'][ $post_id ] ?? '' );
		if ( '' !== $own ) {
			return $own;
		}
		return $purchasable ? 'own' : (string) $config['place'];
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
		if ( is_array( $c->options['eroom'] ?? null ) ) {
			return self::normalize( $c->options['eroom'] );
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
		if ( $c->dry_run || $c->run->id <= 0 || is_array( $c->options['eroom'] ?? null ) ) {
			return;
		}
		$choices = self::for_context( $c );
		self::ledger()->put( self::TYPE, 'run:' . $c->run->id, ImportObject::SETTING, 0, sha1( (string) wp_json_encode( $choices ) ), LedgerMode::EXTERNAL, $choices, $c->run->id );
	}

	private static function ledger(): Ledger {
		return new Ledger( ERoomSource::ID );
	}
}
