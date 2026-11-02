<?php

namespace RoosterLMS\Import;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\Levels;
use RoosterLMS\Orgs\OrgSettings;
use RoosterLMS\Orgs\Templates;

defined( 'ABSPATH' ) || exit;

final class OrgStructure {

	public const OPTION = 'org_structure';

	public const AUTO = 'auto';

	public const SOURCE_TYPE = 'org_structure';

	public const UNITS_KEY = 'org_location';

	public static function clean( $raw ): ?string {
		if ( null === $raw || '' === $raw || self::AUTO === $raw ) {
			return self::AUTO;
		}
		return is_string( $raw ) && isset( Templates::all()[ $raw ] ) ? $raw : null;
	}

	public static function option( array $options ): string {
		return self::clean( $options[ self::OPTION ] ?? null ) ?? self::AUTO;
	}

	public static function choose( array $options, bool $has_units ): string {
		$key = self::option( $options );
		if ( self::AUTO !== $key ) {
			return $key;
		}
		return $has_units ? self::UNITS_KEY : Templates::default_key();
	}

	public static function base( bool $has_units ): ?string {
		return $has_units ? self::UNITS_KEY : null;
	}

	public static function settle( ImportContext $c, int $org_id, bool $has_units, int $org_run, bool $before_units = false ): string {
		if ( $c->dry_run || $org_id <= 0 ) {
			return 'skipped';
		}
		Services::org_repo()->forget( $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			return 'skipped';
		}
		if ( $before_units && ( ! $has_units || $org->settings->type_mode() || $org->settings->max_depth() > 0 ) ) {
			return 'later';
		}
		$auto = self::AUTO === self::option( $c->options );
		$want = self::choose( $c->options, $has_units );
		$key  = (string) $org_id;
		$row  = $c->ledger->get_many( self::SOURCE_TYPE, array( $key ) )[ $key ] ?? null;
		$had  = null === $row ? '' : (string) ( $row->prev['key'] ?? '' );
		if ( $auto && '' !== $had && empty( $row->prev['auto'] ) ) {
			$want = $had;
		}
		if ( $has_units && ! self::holds_units( $want ) ) {
			self::finding( $c, 'org_structure_needs_units', $org_id, array( 'template' => $want ) );
			$want = self::UNITS_KEY;
		}
		if ( $before_units && 2 === (int) ( Templates::all()[ $want ]['version'] ?? 1 ) ) {
			$want = self::UNITS_KEY;
		}
		if ( null !== $row ) {
			if ( (string) ( $row->prev['fp'] ?? '' ) !== self::fingerprint( $org->settings ) ) {
				if ( $had !== $want ) {
					self::finding( $c, 'org_structure_kept', $org_id, array( 'template' => $want ) );
				}
				return 'kept';
			}
			if ( $had === $want ) {
				return 'unchanged';
			}
		} elseif ( ! self::pristine( $org->settings ) ) {
			self::finding( $c, 'org_structure_kept', $org_id, array( 'template' => $want ) );
			return 'kept';
		}
		try {
			self::apply( $org_id, $want, $c->actor );
		} catch ( DomainError $e ) {
			self::finding(
				$c,
				'org_structure_refused',
				$org_id,
				array(
					'template' => $want,
					'reason'   => (string) ( is_scalar( $e->data['reason'] ?? null ) ? $e->data['reason'] : $e->error->value ),
				)
			);
			return 'refused';
		}
		Services::org_repo()->forget( $org_id );
		$after = Services::org_repo()->get( $org_id );
		$prev  = array(
			'key'  => $want,
			'fp'   => null === $after ? '' : self::fingerprint( $after->settings ),
			'auto' => $auto && self::choose( array(), $has_units ) === $want,
		);
		$c->ledger->put( self::SOURCE_TYPE, $key, ImportObject::ORG, $org_id, sha1( $want ), LedgerMode::COPIED, $prev, $org_run );
		if ( null !== $row ) {
			$c->ledger->refresh_prev( self::SOURCE_TYPE, $key, $prev, $row->run_id );
		}
		return 'applied';
	}

	public static function holds_units( string $key ): bool {
		$entry = Levels::templates()[ $key ] ?? null;
		if ( null === $entry ) {
			return false;
		}
		return 2 === (int) ( $entry['version'] ?? 1 ) || count( (array) ( $entry['levels'] ?? array() ) ) > 1;
	}

	private static function apply( int $org_id, string $key, Actor $actor ): void {
		$listed = Templates::all()[ $key ] ?? null;
		if ( null === $listed ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'template' ) );
		}
		$org = Services::org_repo()->get( $org_id );
		$map = null;
		if ( 2 === (int) $listed['version'] || ( null !== $org && $org->settings->type_mode() ) ) {
			$proposal = Templates::preview( $org_id, $key, $actor )['proposal'];
			$map      = is_array( $proposal ) ? $proposal : null;
		}
		Templates::apply( $org_id, $key, $actor, $map );
	}

	public static function fingerprint( OrgSettings $settings ): string {
		$all = $settings->to_array();
		return sha1( (string) wp_json_encode( array( $all['levels'] ?? null, $all['types'] ?? null, $all['template'] ?? null ) ) );
	}

	private static function pristine( OrgSettings $settings ): bool {
		if ( $settings->type_mode() || '' !== $settings->template ) {
			return false;
		}
		if ( null === $settings->levels ) {
			return true;
		}
		$levels = Templates::creation_levels( Templates::default_key() );
		return null !== $levels && ( new OrgSettings() )->with( array( 'levels' => $levels ) )->to_array()['levels'] === $settings->to_array()['levels'];
	}

	private static function finding( ImportContext $c, string $check, int $org_id, array $detail ): void {
		if ( ! $c->dry_run && $c->run->id > 0 ) {
			$c->findings->add( $c->run->id, $check, ImportObject::ORG, $org_id, $detail );
		}
	}
}
