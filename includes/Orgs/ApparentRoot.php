<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlName;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class ApparentRoot {

	public const SETTING = 'apparent_root';

	public const HEADER = 'X-Rooster-Apparent-Root';

	public const WIDEN_ARG = 'rl_ar';

	public const WIDEN_COOKIE = 'rooster_lms_ar_all';

	public const FILTER = 'rooster_lms_apparent_root';

	private const MAX_ORG_DEPTH = 20;

	private static array $stack = array();

	private static array $facts = array();

	private static array $memo = array();

	private static array $names = array();

	private static bool $unfiltered = false;

	private static array $branches = array();

	public static function parse( $value ): ?array {
		if ( is_array( $value ) ) {
			$kind = is_string( $value['kind'] ?? null ) ? $value['kind'] : '';
			$id   = is_numeric( $value['id'] ?? null ) ? (int) $value['id'] : 0;
		} elseif ( is_string( $value ) && 1 === preg_match( '/^\s*(org|unit):(\d{1,19})\s*$/', $value, $m ) ) {
			$kind = $m[1];
			$id   = (int) $m[2];
		} else {
			return null;
		}
		return in_array( $kind, array( 'org', 'unit' ), true ) && $id > 0 ? array(
			'kind' => $kind,
			'id'   => $id,
		) : null;
	}

	public static function format( ?array $node ): string {
		return null === $node ? '' : $node['kind'] . ':' . (int) $node['id'];
	}

	public static function resolve( array $context = array() ): ?array {
		$override = null;
		$source   = 'site';
		if ( array_key_exists( 'block', $context ) ) {
			$override = self::parse( $context['block'] );
			$source   = 'block';
		} elseif ( array() !== self::$stack ) {
			$override = self::$stack[ count( self::$stack ) - 1 ];
			$source   = 'portal';
		} elseif ( self::is_rest() ) {
			$override = self::from_token( self::header() );
			$source   = 'header';
		}
		$key = $source . '|' . self::format( $override );
		if ( array_key_exists( $key, self::$memo ) ) {
			return self::$memo[ $key ];
		}
		$site = self::node( self::parse( Settings::get( self::SETTING ) ) );
		$node = $site;
		if ( null !== $override ) {
			$candidate = self::node( $override );
			if ( null !== $candidate && ( null === $site || self::within( $candidate, $site ) ) ) {
				$node = $candidate;
			}
		}
		if ( has_filter( self::FILTER ) ) {
			$filtered = apply_filters( 'rooster_lms_apparent_root', $node, $context );
			$node     = self::node( self::parse( $filtered ) );
		}
		self::$memo[ $key ] = $node;
		return $node;
	}

	public static function render( $override, callable $render ) {
		$node = self::parse( $override );
		if ( null === $node ) {
			return $render();
		}
		self::$stack[] = $node;
		try {
			return $render();
		} finally {
			array_pop( self::$stack );
		}
	}

	public static function hides(): bool {
		if ( null === self::resolve() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		if ( self::is_rest() ) {
			return '' !== self::header() || ! self::site_admin();
		}
		if ( is_admin() ) {
			return ! self::site_admin();
		}
		return true;
	}

	public static function filters(): bool {
		return null !== self::resolve() && ! self::widened();
	}

	public static function widened(): bool {
		if ( ! self::site_admin() ) {
			return false;
		}
		if ( self::is_rest() ) {
			return '' === self::header() && 'branch' !== \RoosterLMS\Blocks\Request::key( self::WIDEN_ARG );
		}
		if ( ! is_admin() ) {
			return false;
		}
		$arg = \RoosterLMS\Blocks\Request::key( self::WIDEN_ARG );
		if ( '' !== $arg ) {
			return 'all' === $arg;
		}
		return isset( $_COOKIE[ self::WIDEN_COOKIE ] ) && is_scalar( $_COOKIE[ self::WIDEN_COOKIE ] ) && '1' === sanitize_key( wp_unslash( (string) $_COOKIE[ self::WIDEN_COOKIE ] ) );
	}

	public static function remember_widening(): void {
		$arg = \RoosterLMS\Blocks\Request::key( self::WIDEN_ARG );
		if ( '' === $arg || ! self::site_admin() || headers_sent() ) {
			return;
		}
		$on = 'all' === $arg;
		setcookie( self::WIDEN_COOKIE, $on ? '1' : '', $on ? 0 : time() - HOUR_IN_SECONDS, ADMIN_COOKIE_PATH, (string) COOKIE_DOMAIN, is_ssl(), true );
		if ( $on ) {
			$_COOKIE[ self::WIDEN_COOKIE ] = '1';
		} else {
			unset( $_COOKIE[ self::WIDEN_COOKIE ] );
		}
	}

	public static function site_admin(): bool {
		return current_user_can( 'rooster_lms_manage_orgs' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
	}

	public static function unit_in( int $org_id ): int {
		$node = self::resolve();
		return null !== $node && 'unit' === $node['kind'] && $node['org_id'] === $org_id && $org_id > 0 ? $node['id'] : 0;
	}

	public static function units_above( int $org_id ): array {
		$unit = self::unit_in( $org_id );
		if ( $unit <= 0 ) {
			return array();
		}
		return self::facts( 'unit', $unit )['above_units'] ?? array();
	}

	public static function is_above( int $org_id, int $unit_id ): bool {
		return self::unit_in( $org_id ) > 0 && in_array( $unit_id, self::units_above( $org_id ), true ) && self::hides();
	}

	public static function orgs_above(): array {
		$node = self::resolve();
		return null === $node ? array() : ( self::facts( $node['kind'], $node['id'] )['above_orgs'] ?? array() );
	}

	public static function in_branch( int $org_id, int $unit_id ): bool {
		$root = self::unit_in( $org_id );
		if ( $root <= 0 ) {
			return true;
		}
		if ( $unit_id <= 0 ) {
			return false;
		}
		return $unit_id === $root || in_array( $root, Services::org_unit_repo()->ancestor_ids( $unit_id ), true );
	}

	public static function narrow( int $org_id, ?array $scope, bool $site_wide ): ?array {
		$root = self::unit_in( $org_id );
		unset( $site_wide );
		if ( $root <= 0 || ! self::filters() ) {
			return $scope;
		}
		if ( null === $scope ) {
			return array( $root );
		}
		$above = array_flip( self::units_above( $org_id ) );
		$out   = array();
		foreach ( $scope as $unit_id ) {
			$unit_id         = isset( $above[ (int) $unit_id ] ) ? $root : (int) $unit_id;
			$out[ $unit_id ] = $unit_id;
		}
		return array_values( $out );
	}

	public static function org_label( int $org_id, string $lang = '' ): ?string {
		return self::unit_in( $org_id ) > 0 && self::hides() ? self::name( $lang ) : null;
	}

	public static function labels( array $names, string $lang = '' ): array {
		$node = self::resolve();
		if ( null === $node || 'unit' !== $node['kind'] || ! isset( $names[ $node['org_id'] ] ) || ! self::hides() ) {
			return $names;
		}
		$names[ $node['org_id'] ] = self::name( $lang );
		return $names;
	}

	public static function name( string $lang = '' ): string {
		$node = self::resolve();
		if ( null === $node || 'unit' !== $node['kind'] ) {
			return '';
		}
		$key = $node['id'] . '|' . $lang;
		if ( ! isset( self::$names[ $key ] ) ) {
			$name_lang           = '' === $lang || \RoosterLMS\I18n\Strings::writes_stored( $lang ) ? '' : $lang;
			self::$names[ $key ] = (string) ( Services::org_unit_repo()->names( array( $node['id'] ), $name_lang )[ $node['id'] ] ?? '' );
		}
		return self::$names[ $key ];
	}

	public static function slug(): string {
		$name = self::name();
		return '' === $name ? '' : \RoosterLMS\I18n\Slug::from_name( $name, 190, '-' );
	}

	public static function passes_through( int $user_id, int $org_id ): bool {
		if ( self::unit_in( $org_id ) <= 0 || $user_id <= 0 ) {
			return true;
		}
		$unit = OrgScope::for_user( $user_id )->member_unit( $org_id );
		return $unit <= 0 || self::in_branch( $org_id, $unit );
	}

	public static function branding( Org $org ): array {
		$logo  = $org->logo_id;
		$color = $org->brand_color;
		$node  = self::resolve();
		if ( null !== $node && $node['org_id'] === $org->id && ( 'unit' === $node['kind'] || $node['id'] === $org->id ) ) {
			$own_logo  = (int) Settings::get( 'apparent_root_logo' );
			$own_color = (string) Settings::get( 'apparent_root_color' );
			$logo      = $own_logo > 0 && wp_attachment_is_image( $own_logo ) ? $own_logo : $logo;
			$color     = '' !== $own_color ? $own_color : $color;
		}
		return array(
			'logo_id' => $logo,
			'color'   => $color,
		);
	}

	public static function branch_org_ids(): ?array {
		$node = self::resolve();
		if ( null === $node || self::$unfiltered || ! self::filters() ) {
			return null;
		}
		if ( 'unit' === $node['kind'] ) {
			return array( $node['org_id'] );
		}
		if ( ! isset( self::$branches[ $node['id'] ] ) ) {
			$children = array();
			foreach ( Db::rows( 'SELECT id, parent_id FROM %i WHERE parent_id > 0 AND status <> %d', Db::table( 'orgs' ), OrgStatus::DELETED->value ) as $row ) {
				$children[ (int) $row['parent_id'] ][] = (int) $row['id'];
			}
			$out  = array( $node['id'] => $node['id'] );
			$todo = array( $node['id'] );
			while ( array() !== $todo ) {
				$id = (int) array_pop( $todo );
				foreach ( $children[ $id ] ?? array() as $child ) {
					if ( ! isset( $out[ $child ] ) ) {
						$out[ $child ] = $child;
						$todo[]        = $child;
					}
				}
			}
			self::$branches[ $node['id'] ] = array_values( $out );
		}
		return self::$branches[ $node['id'] ];
	}

	public static function branch_where( string $col ): SqlPart {
		$ids = self::branch_org_ids();
		if ( null === $ids ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		return SqlPart::of( ' AND ' . SqlName::column( $col ) )->add( SqlPart::of( ' IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) );
	}

	public static function in_branch_org( int $org_id ): bool {
		$ids = self::branch_org_ids();
		return null === $ids || in_array( $org_id, $ids, true );
	}

	public static function placement(): array {
		$node = self::resolve();
		if ( null === $node ) {
			return array(
				'parent_id' => 0,
				'unit_id'   => 0,
			);
		}
		return array(
			'parent_id' => $node['org_id'],
			'unit_id'   => 'unit' === $node['kind'] ? $node['id'] : 0,
		);
	}

	public static function token( ?array $node ): string {
		if ( null === $node ) {
			return '';
		}
		$raw = self::format( $node );
		return $raw . '.' . substr( wp_hash( 'rooster_lms_ar|' . $raw, 'nonce' ), 0, 20 );
	}

	public static function from_token( string $token ): ?array {
		if ( 1 !== preg_match( '/^((?:org|unit):\d{1,19})\.([0-9a-f]{20})$/', $token, $m ) ) {
			return null;
		}
		return hash_equals( substr( wp_hash( 'rooster_lms_ar|' . $m[1], 'nonce' ), 0, 20 ), $m[2] ) ? self::parse( $m[1] ) : null;
	}

	public static function current_token(): string {
		return self::token( self::resolve() );
	}

	public static function choices( string $lang = '' ): array {
		$repo             = Services::org_repo();
		self::$unfiltered = true;
		try {
			$names = $repo->names_page( 0, 500, '' );
		} finally {
			self::$unfiltered = false;
		}
		$names = '' === $lang ? $names : Services::strings()->translate_many( TextObject::ORG, $names, $lang );
		$names = \RoosterLMS\I18n\Collate::texts( $names );
		$out   = array();
		foreach ( $names as $org_id => $name ) {
			$out[ 'org:' . $org_id ] = (string) $name;
			$units                   = UnitLabels::units( (int) $org_id );
			foreach ( UnitLabels::options( (int) $org_id, $units, $lang ) as $unit_id => $label ) {
				$out[ 'unit:' . $unit_id ] = UnitLabels::INDENT . $label;
			}
		}
		return $out;
	}

	public static function reset(): void {
		self::$stack    = array();
		self::$facts    = array();
		self::$memo     = array();
		self::$names    = array();
		self::$branches = array();
	}

	public static function forget(): void {
		self::$facts    = array();
		self::$memo     = array();
		self::$names    = array();
		self::$branches = array();
	}

	private static function node( ?array $parsed ): ?array {
		if ( null === $parsed ) {
			return null;
		}
		$facts = self::facts( $parsed['kind'], $parsed['id'] );
		return null === $facts ? null : array(
			'kind'   => $facts['kind'],
			'id'     => $facts['id'],
			'org_id' => $facts['org_id'],
		);
	}

	private static function within( array $a, array $b ): bool {
		if ( 'org' === $b['kind'] ) {
			if ( $a['org_id'] === $b['id'] ) {
				return true;
			}
			return in_array( $b['id'], self::facts( 'org', $a['org_id'] )['above_orgs'] ?? array(), true );
		}
		if ( 'org' === $a['kind'] || $a['org_id'] !== $b['org_id'] ) {
			return false;
		}
		return $a['id'] === $b['id'] || in_array( $b['id'], self::facts( 'unit', $a['id'] )['above_units'] ?? array(), true );
	}

	private static function facts( string $kind, int $id ): ?array {
		$key = $kind . ':' . $id;
		if ( array_key_exists( $key, self::$facts ) ) {
			return self::$facts[ $key ];
		}
		self::$facts[ $key ] = null;
		if ( 'unit' === $kind ) {
			$rows = Db::rows(

					'SELECT u.org_id, u.state, u.depth, o.status AS rl_org_status, o.parent_id AS rl_org_parent, p.ancestor_id FROM %i u JOIN %i o ON o.id = u.org_id JOIN %i p ON p.descendant_id = u.id WHERE u.id = %d ORDER BY p.depth DESC',
					Db::table( 'org_units' ),
					Db::table( 'orgs' ),
					Db::table( 'org_unit_paths' ),
					$id

			);
			if ( array() === $rows || OrgUnit::ACTIVE !== (int) $rows[0]['state'] || OrgStatus::ACTIVE->value !== (int) $rows[0]['rl_org_status'] ) {
				return null;
			}
			$org_id = (int) $rows[0]['org_id'];
			if ( 0 === (int) $rows[0]['depth'] ) {
				self::$facts[ $key ] = self::facts( 'org', $org_id );
				return self::$facts[ $key ];
			}
			$org = (int) $rows[0]['rl_org_parent'] > 0 ? self::facts( 'org', $org_id ) : array( 'above_orgs' => array() );
			if ( null === $org ) {
				return null;
			}
			$above = array();
			foreach ( $rows as $row ) {
				if ( (int) $row['ancestor_id'] !== $id ) {
					$above[] = (int) $row['ancestor_id'];
				}
			}
			self::$facts[ $key ] = array(
				'kind'        => 'unit',
				'id'          => $id,
				'org_id'      => $org_id,
				'above_units' => $above,
				'above_orgs'  => $org['above_orgs'],
			);
			return self::$facts[ $key ];
		}
		$org = Services::org_repo()->get( $id );
		if ( null === $org || OrgStatus::ACTIVE !== $org->status ) {
			return null;
		}
		$above  = array();
		$parent = $org->parent_id;
		$levels = 0;
		while ( $parent > 0 && $levels < self::MAX_ORG_DEPTH && ! in_array( $parent, $above, true ) && $parent !== $id ) {
			++$levels;
			$above[] = $parent;
			$next    = Services::org_repo()->get( $parent );
			$parent  = null === $next ? 0 : $next->parent_id;
		}
		self::$facts[ $key ] = array(
			'kind'        => 'org',
			'id'          => $id,
			'org_id'      => $id,
			'above_units' => array(),
			'above_orgs'  => $above,
		);
		return self::$facts[ $key ];
	}

	private static function is_rest(): bool {
		return wp_is_rest_endpoint();
	}

	private static function header(): string {
		$raw = isset( $_SERVER['HTTP_X_ROOSTER_APPARENT_ROOT'] ) && is_scalar( $_SERVER['HTTP_X_ROOSTER_APPARENT_ROOT'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_X_ROOSTER_APPARENT_ROOT'] ) ) : '';
		return substr( trim( $raw ), 0, 64 );
	}
}
