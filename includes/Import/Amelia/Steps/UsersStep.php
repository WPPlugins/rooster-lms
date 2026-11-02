<?php

namespace RoosterLMS\Import\Amelia\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\Import\Amelia\Bookings;
use RoosterLMS\Import\Amelia\Claim;
use RoosterLMS\Import\Amelia\Config;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Orgs\NameUtils;

defined( 'ABSPATH' ) || exit;

final class UsersStep extends AmeliaStep {

	public function key(): string {
		return 'amelia_users';
	}

	public function count( ImportContext $c ): StepCount {
		$set              = Bookings::of( $this->plan( $c ) );
		$out              = array(
			'customers'     => count( \RoosterLMS\Import\Amelia\Tables::customers() ),
			'with_bookings' => count( $set->customers ),
			'imported'      => 0,
			'external'      => 0,
			'order'         => 0,
			'email'         => 0,
			'email_taken'   => 0,
			'create'        => 0,
			'no_email'      => 0,
		);
		$entries          = $c->ledger->get_many( 'customer', array_map( 'strval', array_keys( $set->customers ) ) );
		$out['unchanged'] = 0;
		foreach ( $set->customers as $cid => $customer ) {
			++$out[ (string) $customer['resolution'] ];
			if ( isset( $entries[ (string) $cid ] ) ) {
				++$out['unchanged'];
			}
		}
		$out['email_matches'] = $out['email'] + $out['email_taken'];
		return new StepCount( count( $set->customers ), $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		if ( '' === $after ) {
			Config::snapshot( $c );
		}
		$set = Bookings::of( $this->plan( $c ) );
		$ids = array_keys( $set->customers );
		sort( $ids );
		$ids  = array_values( array_filter( $ids, static fn( int $id ): bool => $id > (int) $after ) );
		$page = array_slice( $ids, 0, max( 1, min( $limit, 50 ) ) );
		if ( array() === $page ) {
			return null;
		}
		$sum  = array();
		$last = null;
		foreach ( $page as $cid ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last            = $cid;
			$outcome         = $this->one( $c, $set->customers[ $cid ] );
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function one( ImportContext $c, array $customer ): string {
		$key   = (string) $customer['id'];
		$entry = self::entry( $c, 'customer', $key );
		if ( null !== $entry && get_userdata( $entry->object_id ) instanceof \WP_User ) {
			return 'unchanged';
		}
		$resolution = (string) $customer['resolution'];
		$user_id    = (int) $customer['user'];
		$mode       = LedgerMode::EXTERNAL;
		if ( in_array( $resolution, array( 'no_email', 'email_taken' ), true ) ) {
			$this->finding( $c, 'customer_' . $resolution, ImportObject::USER, (int) $customer['id'] );
			return 'skipped';
		}
		if ( 'create' === $resolution ) {
			$existing = email_exists( (string) $customer['email'] );
			if ( false !== $existing ) {
				$user_id = (int) $existing;
				if ( ! $this->created_by_import( $c, $user_id ) && empty( Config::for_context( $c )['match_email'] ) ) {
					$this->finding( $c, 'customer_email_taken', ImportObject::USER, (int) $customer['id'] );
					return 'skipped';
				}
			} else {
				$user_id = self::create( $customer );
				if ( $user_id <= 0 ) {
					$this->finding( $c, 'user_not_created', ImportObject::USER, (int) $customer['id'] );
					return 'skipped';
				}
				$mode = LedgerMode::COPIED;
				Claim::flag( $user_id, $c->run->id );
			}
		}
		$c->ledger->put( 'customer', $key, ImportObject::USER, $user_id, self::checksum( array( $resolution, $user_id ) ), $mode, null, $c->run->id );
		return LedgerMode::COPIED === $mode ? 'created' : 'matched_' . $resolution;
	}

	private function created_by_import( ImportContext $c, int $user_id ): bool {
		return null !== Db::value( 'SELECT source_key FROM %i WHERE source_lms = %s AND source_type = %s AND object_type = %d AND object_id = %d AND mode = %d LIMIT 1', Db::table( 'import_map' ), $c->ledger->source(), 'customer', ImportObject::USER->value, $user_id, LedgerMode::COPIED->value );
	}

	public static function create( array $customer ): int {
		$email   = (string) $customer['email'];
		$first   = (string) $customer['first_name'];
		$last    = (string) $customer['last_name'];
		$display = trim( $first . ' ' . $last );
		$login   = NameUtils::username( $email, $first, $last );
		$hold    = static fn() => false;
		add_filter( 'pre_wp_mail', $hold, PHP_INT_MAX );
		try {
			$user_id = wp_insert_user(
				array(
					'user_login'   => $login,
					'user_email'   => $email,
					'user_pass'    => wp_generate_password( 32, true, true ),
					'first_name'   => $first,
					'last_name'    => $last,
					'display_name' => '' !== $display ? $display : $login,
					'role'         => (string) get_option( 'default_role', 'subscriber' ),
				)
			);
		} finally {
			remove_filter( 'pre_wp_mail', $hold, PHP_INT_MAX );
		}
		if ( is_wp_error( $user_id ) || (int) $user_id <= 0 ) {
			return 0;
		}
		$user_id = (int) $user_id;
		Services::people()->sync( $user_id );
		$lang = Language::normalize( (string) ( $customer['locale'] ?? '' ) );
		if ( '' !== $lang ) {
			Db::query( "UPDATE %i SET lang = %s WHERE user_id = %d AND (lang IS NULL OR lang = '')", Db::table( 'people' ), $lang, $user_id );
		}
		return $user_id;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::USER,
					$cur,
					$deadline,
					function ( array $entries ) use ( $c ): array {
						$done = array();
						foreach ( $entries as $entry ) {
							$done[] = $entry->object_id;
							if ( 'customer' !== $entry->source_type || LedgerMode::COPIED !== $entry->mode ) {
								continue;
							}
							if ( self::has_own( $entry->object_id ) ) {
								$this->finding( $c, 'user_kept', ImportObject::USER, (int) $entry->source_key );
								continue;
							}
							if ( ! function_exists( 'wp_delete_user' ) ) {
								require_once ABSPATH . 'wp-admin/includes/user.php';
							}
							if ( wp_delete_user( $entry->object_id ) ) {
							Db::query( 'DELETE FROM %i WHERE verb = %d AND user_id = 0 AND course_id = 0 AND ref_id = %d', Db::table( 'events' ), \RoosterLMS\Ledger\Verb::USER_PURGED->value, $entry->object_id );
							}
						}
						return array_values( array_unique( $done ) );
					},
					50
				),
				static function () use ( $c ): ?array {
					$c->ledger->forget_type( $c->run->id, Config::TYPE );
					return null;
				},
			)
		);
	}

	private static function has_own( int $user_id ): bool {
		if ( null !== Db::value( 'SELECT id FROM %i WHERE user_id = %d LIMIT 1', Db::table( 'grants' ), $user_id ) ) {
			return true;
		}
		if ( null !== Db::value( 'SELECT id FROM %i WHERE user_id = %d LIMIT 1', Db::table( 'sales' ), $user_id ) ) {
			return true;
		}
		if ( \RoosterLMS\Import\Amelia\Tables::exists( 'wc_orders' ) && null !== Db::value( 'SELECT id FROM %i WHERE customer_id = %d LIMIT 1', \RoosterLMS\Import\Amelia\Tables::table( 'wc_orders' ), $user_id ) ) {
			return true;
		}
		return false;
	}
}
