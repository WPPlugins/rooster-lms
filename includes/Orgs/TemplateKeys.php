<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class TemplateKeys {

	private const KEY = '/^[a-z0-9_-]{1,64}$/';

	public static function retarget( string $from, string $to, string $source = '', ?string $to_source = null ): array {
		if ( $from === $to || 1 !== preg_match( self::KEY, $from ) || 1 !== preg_match( self::KEY, $to ) ) {
			return array();
		}
		return Transaction::run(
			static function () use ( $from, $to, $source, $to_source ): array {
				global $wpdb;
				$table = Db::table( 'orgs' );
				$moved = array();
				$rows  = Db::rows( 'SELECT id, settings FROM %i WHERE settings LIKE %s ORDER BY id FOR UPDATE', $table, '%' . $wpdb->esc_like( '"template":"' . $from . '"' ) . '%' );
				foreach ( $rows as $row ) {
					$settings = OrgSettings::from_json( (string) $row['settings'] );
					if ( $from !== $settings->template || ( '' !== $source && $source !== $settings->template_source ) ) {
						continue;
					}
					$patch = array(
						'template'        => $to,
						'template_source' => null === $to_source ? $settings->template_source : $to_source,
					);
					Db::query( 'UPDATE %i SET settings = %s WHERE id = %d', $table, $settings->with( $patch )->to_json(), (int) $row['id'] );
					Services::org_repo()->forget( (int) $row['id'] );
					$moved[] = (int) $row['id'];
				}
				return $moved;
			}
		);
	}
}
