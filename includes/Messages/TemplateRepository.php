<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Data\Db;
use RoosterLMS\Notify\NotificationKey;

defined( 'ABSPATH' ) || exit;

final class TemplateRepository {

	public const INDEX_OPTION = 'rooster_lms_message_index';

	private const INDEX_COLUMNS = array( 'id', 'msg_key', 'side', 'channel', 'slot', 'parent_id', 'enabled', 'custom_name', 'body_format', 'trigger_key', 'timing', 'offset_min', 'at_time', 'min_lead_min', 'scope_type', 'scope_ids', 'only_this', 'staff_roles', 'sort', 'updated_by', 'updated_at' );

	private static ?array $index = null;

	private static array $full = array();

	public static function all(): array {
		if ( null !== self::$index ) {
			return self::$index;
		}
		$rows = get_option( self::INDEX_OPTION, null );
		if ( ! is_array( $rows ) ) {
			$rows = self::rebuild();
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) ) {
				$row          += array(
					'subject' => '',
					'body'    => '',
				);
				$t             = Template::from_row( $row );
				$out[ $t->id ] = $t;
			}
		}
		self::$index = $out;
		return $out;
	}

	public static function get( int $id ): ?Template {
		return self::all()[ $id ] ?? null;
	}

	public static function full( int $id ): ?Template {
		if ( $id <= 0 ) {
			return null;
		}
		if ( ! array_key_exists( $id, self::$full ) ) {
			$row               = Db::row( 'SELECT * FROM %i WHERE id = %d /* outside-tx */', Db::table( 'message_templates' ), $id );
			self::$full[ $id ] = null === $row ? null : Template::from_row( $row );
		}
		return self::$full[ $id ];
	}

	public static function fresh( Template $t ): ?Template {
		$full = self::full( $t->id );
		if ( null !== $full ) {
			return $full;
		}
		self::forget();
		foreach ( self::all() as $row ) {
			if ( $row->msg_key === $t->msg_key && $row->side === $t->side && $row->slot === $t->slot && $row->scope_type === $t->scope_type ) {
				return self::full( $row->id );
			}
		}
		return null;
	}

	public static function full_all(): array {
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i ORDER BY sort, id /* outside-tx */', Db::table( 'message_templates' ) ) as $row ) {
			$t                    = Template::from_row( $row );
			$out[ $t->id ]        = $t;
			self::$full[ $t->id ] = $t;
		}
		return $out;
	}

	public static function default_row( string $key, Side $side ): ?Template {
		foreach ( self::all() as $t ) {
			if ( $t->msg_key === $key && $t->side === $side && $t->is_default() && 1 === $t->channel ) {
				return $t;
			}
		}
		return null;
	}

	public static function key_enabled( NotificationKey $key ): bool {
		$row = self::default_row( $key->value, Side::LEARNER ) ?? self::default_row( $key->value, Side::STAFF );
		return null === $row || $row->enabled;
	}

	public static function overrides_of( int $id ): array {
		return array_values( array_filter( self::all(), static fn( Template $t ): bool => $t->parent_id === $id ) );
	}

	public static function rebuild(): array {
		try {
			$rows = Db::rows( 'SELECT * FROM %i ORDER BY sort, id /* outside-tx */', Db::table( 'message_templates' ) );
		} catch ( \RoosterLMS\Data\DbError $e ) {
			unset( $e );
			return array();
		}
		$index = array();
		foreach ( $rows as $row ) {
			$index[] = array_intersect_key( $row, array_flip( self::INDEX_COLUMNS ) );
		}
		update_option( self::INDEX_OPTION, $index, true );
		return $index;
	}

	public static function forget(): void {
		self::$index = null;
		self::$full  = array();
		self::rebuild();
	}

	public static function reset(): void {
		self::$index = null;
		self::$full  = array();
	}
}
