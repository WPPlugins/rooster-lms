<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Core\Migrator;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class OrgSignatures {

	public const SLOTS = array( 1, 2 );

	public const SCHEMA = 45;

	public const MAX_LENGTH = 190;

	private static array $memo = array();

	public static function field( int $slot, string $part ): string {
		return 'signature_' . $slot . '_' . $part;
	}

	public static function ready(): bool {
		return Migrator::installed_version() >= self::SCHEMA;
	}

	public static function stored( int $org_id ): array {
		if ( isset( self::$memo[ $org_id ] ) ) {
			return self::$memo[ $org_id ];
		}
		$out = array();
		foreach ( self::SLOTS as $slot ) {
			$out[ $slot ] = self::blank();
		}
		if ( $org_id > 0 && self::ready() ) {
			foreach ( Db::rows( 'SELECT slot, image_id, name, role FROM %i WHERE org_id = %d', Db::table( 'org_signatures' ), $org_id ) as $row ) {
				$slot = (int) $row['slot'];
				if ( isset( $out[ $slot ] ) ) {
					$out[ $slot ] = array(
						'image' => (int) $row['image_id'],
						'name'  => (string) $row['name'],
						'role'  => (string) $row['role'],
					);
				}
			}
		}
		self::$memo[ $org_id ] = $out;
		return $out;
	}

	public static function default_texts( int $org_id ): array {
		$out = array();
		foreach ( self::stored( $org_id ) as $slot => $row ) {
			foreach ( array( 'name', 'role' ) as $part ) {
				if ( '' !== $row[ $part ] ) {
					$out[ self::field( $slot, $part ) ] = $row[ $part ];
				}
			}
		}
		return $out;
	}

	public static function all_default_texts(): array {
		$out = array();
		if ( ! self::ready() ) {
			return $out;
		}
		foreach ( Db::rows( "SELECT org_id, slot, name, role FROM %i WHERE name <> '' OR role <> ''", Db::table( 'org_signatures' ) ) as $row ) {
			foreach ( array( 'name', 'role' ) as $part ) {
				if ( '' !== (string) $row[ $part ] ) {
					$out[ (int) $row['org_id'] ][ self::field( (int) $row['slot'], $part ) ] = (string) $row[ $part ];
				}
			}
		}
		return $out;
	}

	public static function set( int $org_id, int $slot, int $image_id, string $name, string $role, Actor $actor ): bool {
		Authorize::org_write( $actor, $org_id );
		if ( ! in_array( $slot, self::SLOTS, true ) || ! self::ready() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'signature' ) );
		}
		if ( $image_id < 0 || ( $image_id > 0 && ( 'attachment' !== get_post_type( $image_id ) || ! wp_attachment_is_image( $image_id ) ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'signature_image' ) );
		}
		$name = self::clean( $name );
		$role = self::clean( $role );
		$old  = self::stored( $org_id )[ $slot ];
		if ( $old['image'] === $image_id && $old['name'] === $name && $old['role'] === $role ) {
			return false;
		}
		Transaction::run(
			static function () use ( $org_id, $slot, $image_id, $name, $role, $actor ): void {
				if ( null === Db::value( 'SELECT id FROM %i WHERE id = %d AND status <> %d FOR UPDATE', Db::table( 'orgs' ), $org_id, OrgStatus::DELETED->value ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( 0 === $image_id && '' === $name && '' === $role ) {
					Db::query( 'DELETE FROM %i WHERE org_id = %d AND slot = %d', Db::table( 'org_signatures' ), $org_id, $slot );
				} else {
					Db::query(
						'INSERT INTO %i (org_id, slot, image_id, name, role, updated_at) VALUES (%d, %d, %d, %s, %s, %s) ON DUPLICATE KEY UPDATE image_id = VALUES(image_id), name = VALUES(name), role = VALUES(role), updated_at = VALUES(updated_at)',
						Db::table( 'org_signatures' ),
						$org_id,
						$slot,
						$image_id,
						$name,
						$role,
						Transaction::now()
					);
				}
				( new EventWriter() )->record( new Event( Verb::ORG_UPDATED, $actor, 0, 0, 0, $org_id ) );
			}
		);
		self::forget( $org_id );
		Transaction::after_commit(
			static function () use ( $org_id, $slot, $old, $name, $role ): void {
				foreach ( array(
					'name' => $name,
					'role' => $role,
				) as $part => $text ) {
					$field = self::field( $slot, $part );
					if ( '' === $text && '' !== $old[ $part ] ) {
						Services::strings()->unregister_fields( TextObject::ORG, $org_id, array( $field ) );
					} elseif ( '' !== $text && $text !== $old[ $part ] ) {
						Services::strings()->register( TextObject::ORG, $org_id, $text, $field, $old[ $part ] );
					}
				}
				do_action( 'rooster_lms_org_changed', $org_id );
			}
		);
		return true;
	}

	public static function set_in( int $org_id, int $slot, string $lang, int $image_id, string $name, string $role, Actor $actor ): bool {
		Authorize::org_write( $actor, $org_id );
		if ( ! in_array( $slot, self::SLOTS, true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'signature' ) );
		}
		$old    = self::stored( $org_id )[ $slot ];
		$posted = array(
			'name' => self::clean( $name ),
			'role' => self::clean( $role ),
		);
		$fill   = array();
		foreach ( $posted as $part => $text ) {
			if ( '' === $old[ $part ] && '' !== $text ) {
				$fill[ $part ] = $text;
			}
		}
		$changed = self::set( $org_id, $slot, $image_id, $fill['name'] ?? $old['name'], $fill['role'] ?? $old['role'], $actor );
		$shown   = Services::strings()->translate_fields(
			TextObject::ORG,
			$org_id,
			array(
				self::field( $slot, 'name' ) => $old['name'],
				self::field( $slot, 'role' ) => $old['role'],
			),
			$lang
		);
		foreach ( $posted as $part => $text ) {
			$field = self::field( $slot, $part );
			if ( isset( $fill[ $part ] ) ) {
				Services::strings()->created_in( TextObject::ORG, $org_id, $text, $lang, $actor, $field );
				$changed = true;
			} elseif ( '' !== $old[ $part ] && $text !== $shown[ $field ] ) {
				$changed = Services::strings()->save_translation( TextObject::ORG, $org_id, $old[ $part ], $lang, $text, $actor, $field ) || $changed;
			}
		}
		return $changed;
	}

	public static function forget( int $org_id = 0 ): void {
		if ( $org_id > 0 ) {
			unset( self::$memo[ $org_id ] );
			return;
		}
		self::$memo = array();
	}

	private static function blank(): array {
		return array(
			'image' => 0,
			'name'  => '',
			'role'  => '',
		);
	}

	private static function clean( string $text ): string {
		return mb_substr( trim( sanitize_text_field( $text ) ), 0, self::MAX_LENGTH );
	}
}
