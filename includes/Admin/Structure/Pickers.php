<?php

namespace RoosterLMS\Admin\Structure;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgRepository;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\UnitLabels;

defined( 'ABSPATH' ) || exit;

final class Pickers {

	public const MAX_ORGS = 2000;

	private static array $orgs = array();

	public static function org_options( bool $active_only ): array {
		$lang = Names::display_language();
		$key  = ( $active_only ? '1' : '0' ) . ':' . $lang . ':' . get_current_user_id();
		if ( isset( self::$orgs[ $key ] ) ) {
			return self::$orgs[ $key ];
		}
		global $wpdb;
		$names = OrgRepository::name_sql( $lang );
		$where = $active_only
			? SqlPart::of( 'o.status = %d', OrgStatus::ACTIVE->value )
			: SqlPart::of( 'o.status NOT IN (%d, %d)', OrgStatus::DELETED->value, OrgStatus::PENDING->value );
		$from = SqlPart::of( '%i o', Db::table( 'orgs' ) )->add( $names['join'] );
		$rows = Db::rows( SqlPart::of( 'SELECT o.id, ' . $names['label'] . ' AS rl_name FROM ' )->add( $from )->add( ' WHERE ' )->add( $where )->add( ScreenScope::org_where( 'o.id' ) )->add( ' ORDER BY rl_name, o.id' )->add( SqlPart::of( ' LIMIT %d', self::MAX_ORGS ) ) );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = (string) $row['rl_name'];
		}
		self::$orgs[ $key ] = $out;
		return $out;
	}

	public static function forget(): void {
		self::$orgs = array();
	}

	public static function only_org(): int {
		$orgs = self::org_options( false );
		return 1 === count( $orgs ) ? (int) array_key_first( $orgs ) : 0;
	}

	public static function org_step( string $slug, array $args = array() ): string {
		$orgs = self::org_options( true );
		if ( array() === $orgs ) {
			// phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			$add = current_user_can( AdminModule::ORGS_CAP ) ? ' <a href="' . esc_url( AdminModule::page_url( AdminModule::ORGS_SLUG, array( 'action' => 'new' ) ) ) . '">' . esc_html__( 'Add new organisation', 'rooster-lms' ) . '</a>' : '';
			return '<p class="description">' . esc_html__( 'There is no active organisation to add it to.', 'rooster-lms' ) . $add . '</p>';
		}
		$id    = 'rooster-lms-org-step-' . sanitize_html_class( $slug );
		$html  = '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '" class="rooster-lms-org-step">';
		$html .= AdminPost::hidden_get( $slug, array_merge( $args, array( 'action' => 'new' ) ) );
		$html .= '<p><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Organisation', 'rooster-lms' ) . '</label><br /><select id="' . esc_attr( $id ) . '" name="org" required>';
		foreach ( $orgs as $org_id => $name ) {
			$html .= '<option value="' . esc_attr( (string) $org_id ) . '">' . esc_html( $name ) . '</option>';
		}
		$html .= '</select></p>';
		$html .= '<p><button type="submit" class="button button-primary">' . esc_html__( 'Continue', 'rooster-lms' ) . '</button></p></form>';
		return $html;
	}

	public static function unit_options( Org $org, ?callable $keep = null, string $root_label = '' ): array {
		$scope = ScreenScope::unit_scope( $org->id );
		$units = UnitLabels::units( $org->id, $scope, false, false );
		if ( null !== $keep ) {
			$units = array_values( array_filter( $units, $keep ) );
		}
		$out = array();
		if ( '' !== $root_label && null === $scope ) {
			$out[0] = $root_label;
		}
		return $out + UnitLabels::options( $org->id, $units, Names::display_language() );
	}
}
