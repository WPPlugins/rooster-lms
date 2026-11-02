<?php

namespace RoosterLMS\Live\MaterialQr;

use RoosterLMS\Attendance\AttendanceMethod;
use RoosterLMS\Attendance\AttendanceStatus;
use RoosterLMS\Content\Delivery;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Live\Lesson\Links;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Routing\Urls;

defined( 'ABSPATH' ) || exit;

final class MaterialQrService {

	public const CODE_CHARS = 'abcdefghjkmnpqrstuvwxyz23456789';

	public const CODE_LENGTH = 8;

	public const BASE = 'm';

	public const QUERY_VAR = 'rooster_lms_m';

	private array $memo = array();

	public function eligible( MaterialQrKind $kind, int $id ): bool {
		if ( $id <= 0 ) {
			return false;
		}
		return match ( $kind ) {
			MaterialQrKind::COURSE => Delivery::SELF_PACED !== ( Services::course_repo()->get( $id )?->delivery ?? Delivery::SELF_PACED ),
			MaterialQrKind::UNIT => array() !== Services::live_session_repo()->for_unit( $id ),
			MaterialQrKind::SESSION => null !== $this->session( $id ),
		};
	}

	public function can_manage( MaterialQrKind $kind, int $id, int $user_id ): bool {
		if ( $user_id <= 0 || $id <= 0 ) {
			return false;
		}
		$visibility = Services::live_visibility();
		if ( MaterialQrKind::COURSE === $kind ) {
			return $visibility->can_edit_course( $id, $user_id );
		}
		if ( MaterialQrKind::SESSION === $kind ) {
			$session = $this->session( $id );
			return null !== $session && $visibility->can_edit( $session, $user_id );
		}
		foreach ( Services::curriculum_repo()->course_ids_for_units( array( $id ) ) as $course_id ) {
			if ( $visibility->can_edit_course( (int) $course_id, $user_id ) ) {
				return true;
			}
		}
		foreach ( Services::live_session_repo()->for_unit( $id ) as $session ) {
			if ( $visibility->can_edit( $session, $user_id ) ) {
				return true;
			}
		}
		return false;
	}

	public function get( MaterialQrKind $kind, int $id ): ?array {
		$key = $kind->value . ':' . $id;
		if ( ! array_key_exists( $key, $this->memo ) ) {
			$row                = Db::row( 'SELECT id, kind, object_id, code, active, scan_day, scans FROM %i WHERE kind = %d AND object_id = %d', Db::table( 'material_qr' ), $kind->value, $id );
			$this->memo[ $key ] = null === $row ? null : self::typed( $row );
		}
		return $this->memo[ $key ];
	}

	public function by_code( string $code ): ?array {
		if ( ! self::valid_code( $code ) ) {
			return null;
		}
		$row = Db::row( 'SELECT id, kind, object_id, code, active, scan_day, scans FROM %i WHERE code = %s', Db::table( 'material_qr' ), $code );
		return null === $row ? null : self::typed( $row );
	}

	public function set( MaterialQrKind $kind, int $id, bool $on, Actor $actor ): array {
		if ( ! $actor->is_trusted() && ! $this->can_manage( $kind, $id, $actor->user_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( $on && ! $this->eligible( $kind, $id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_live' ) );
		}
		for ( $try = 0; ; $try++ ) {
			try {
				Transaction::run(
					static function () use ( $kind, $id, $on, $actor ): void {
					$table = Db::table( 'material_qr' );
						$now   = Transaction::now();
						$found = Db::row( 'SELECT id, active FROM %i WHERE kind = %d AND object_id = %d FOR UPDATE', $table, $kind->value, $id );
						if ( null === $found && $on ) {
							Db::query( 'INSERT INTO %i (kind, object_id, code, active, scans, changed_by, created_at, updated_at) VALUES (%d, %d, %s, 1, 0, %d, %s, %s)', $table, $kind->value, $id, self::new_code(), $actor->user_id, $now, $now );
						} elseif ( null !== $found && ( 1 === (int) $found['active'] ) !== $on ) {
							Db::query( 'UPDATE %i SET active = %d, changed_by = %d, updated_at = %s WHERE id = %d', $table, $on ? 1 : 0, $actor->user_id, $now, (int) $found['id'] );
						}
					}
				);
				break;
			} catch ( DbError $e ) {
				if ( 1062 !== $e->errno || $try >= 2 ) {
					throw $e;
				}
			}
		}
		unset( $this->memo[ $kind->value . ':' . $id ] );
		$stored = $this->get( $kind, $id );
		if ( null === $stored ) {
			return array(
				'id'        => 0,
				'kind'      => $kind->value,
				'object_id' => $id,
				'code'      => '',
				'active'    => false,
				'scan_day'  => '',
				'scans'     => 0,
			);
		}
		return $stored;
	}

	public static function url( string $code ): string {
		global $wp_rewrite;
		$pretty = $wp_rewrite instanceof \WP_Rewrite ? $wp_rewrite->using_permalinks() : '' !== (string) get_option( 'permalink_structure' );
		return $pretty ? home_url( '/' . self::BASE . '/' . $code ) : add_query_arg( self::QUERY_VAR, $code, home_url( '/' ) );
	}

	public static function valid_code( string $code ): bool {
		return 1 === preg_match( '/^[' . self::CODE_CHARS . ']{' . self::CODE_LENGTH . '}$/', $code );
	}

	public static function scans_today( array $row ): int {
		return self::today() === (string) $row['scan_day'] ? (int) $row['scans'] : 0;
	}

	public function scan( string $code, int $user_id, string $accept = '' ): array {
		$out  = array(
			'state'      => 'gone',
			'url'        => '',
			'status'     => null,
			'occurrence' => 0,
		);
		$row  = $this->by_code( $code );
		$kind = null === $row ? null : MaterialQrKind::tryFrom( $row['kind'] );
		if ( null === $row || null === $kind || ! $row['active'] || ! $this->eligible( $kind, $row['object_id'] ) ) {
			return $out;
		}
		$url = $this->target_url( $kind, $row['object_id'], self::scan_language( $accept ) );
		if ( '' === $url ) {
			return $out;
		}
		$this->count( $row['id'] );
		$out['url']   = $url;
		$out['state'] = $user_id > 0 ? 'ok' : 'guest';
		if ( $user_id <= 0 ) {
			return $out;
		}
		$attendance = Services::attendance();
		foreach ( $attendance->open_windows( $this->session_ids( $kind, $row['object_id'] ) ) as $occurrence_id ) {
			$status = $attendance->scan_attend( $occurrence_id, $user_id, AttendanceMethod::MATERIAL_QR );
			if ( null !== $status ) {
				$out['status']     = $status;
				$out['occurrence'] = $occurrence_id;
				break;
			}
		}
		return $out;
	}

	public function target_url( MaterialQrKind $kind, int $id, string $lang ): string {
		if ( MaterialQrKind::COURSE === $kind ) {
			return Urls::course_url( $id, $lang );
		}
		$session = MaterialQrKind::SESSION === $kind ? $this->session( $id ) : null;
		if ( MaterialQrKind::SESSION === $kind && null === $session ) {
			return '';
		}
		return (string) Switcher::with(
			$lang,
			static fn(): string => null !== $session ? Links::session( $session ) : Links::unit( $id ),
			false
		);
	}

	public static function scan_language( string $accept ): string {
		$languages = array_values( array_filter( array_map( static fn( $l ): string => Language::normalize( (string) $l ), Providers::current()->languages() ) ) );
		if ( count( $languages ) < 2 || '' === trim( $accept ) ) {
			return '';
		}
		$wanted = array();
		foreach ( array_slice( explode( ',', $accept ), 0, 12 ) as $i => $part ) {
			$bits = explode( ';', trim( $part ) );
			$tag  = Language::normalize( trim( $bits[0] ) );
			$q    = 1.0;
			if ( isset( $bits[1] ) && 1 === preg_match( '/^\s*q=([01](?:\.\d{1,3})?)\s*$/', $bits[1], $m ) ) {
				$q = (float) $m[1];
			}
			if ( '' !== $tag && $q > 0 ) {
				$wanted[] = array( $tag, $q, $i );
			}
		}
		usort( $wanted, static fn( array $a, array $b ): int => array( $b[1], $a[2] ) <=> array( $a[1], $b[2] ) );
		foreach ( $wanted as $w ) {
			foreach ( $languages as $lang ) {
				if ( strtolower( $lang ) === strtolower( $w[0] ) ) {
					return $lang;
				}
			}
			foreach ( $languages as $lang ) {
				if ( Language::primary( $lang ) === Language::primary( $w[0] ) ) {
					return $lang;
				}
			}
		}
		return '';
	}

	private function session_ids( MaterialQrKind $kind, int $id ): array {
		$sessions = match ( $kind ) {
			MaterialQrKind::COURSE => Services::live_session_repo()->for_course( $id ),
			MaterialQrKind::UNIT => Services::live_session_repo()->for_unit( $id ),
			MaterialQrKind::SESSION => array_filter( array( $this->session( $id ) ) ),
		};
		$out = array();
		foreach ( $sessions as $session ) {
			if ( SessionState::ACTIVE === $session->state ) {
				$out[] = $session->id;
			}
		}
		return $out;
	}

	private function session( int $id ): ?Session {
		$session = $id > 0 ? Services::live_session_repo()->get( $id ) : null;
		return null === $session || SessionState::TRASHED === $session->state ? null : $session;
	}

	private function count( int $id ): void {
		$today = self::today();
		Db::query( 'UPDATE %i SET scans = IF(scan_day = %s, scans + 1, 1), scan_day = %s WHERE id = %d', Db::table( 'material_qr' ), $today, $today, $id );
	}

	private static function today(): string {
		return (string) wp_date( 'Y-m-d', Clock::timestamp() );
	}

	private static function new_code(): string {
		$code = '';
		$max  = strlen( self::CODE_CHARS ) - 1;
		for ( $i = 0; $i < self::CODE_LENGTH; $i++ ) {
			$code .= self::CODE_CHARS[ random_int( 0, $max ) ];
		}
		return $code;
	}

	private static function typed( array $row ): array {
		return array(
			'id'        => (int) $row['id'],
			'kind'      => (int) $row['kind'],
			'object_id' => (int) $row['object_id'],
			'code'      => (string) $row['code'],
			'active'    => 1 === (int) $row['active'],
			'scan_day'  => (string) ( $row['scan_day'] ?? '' ),
			'scans'     => (int) $row['scans'],
		);
	}
}
