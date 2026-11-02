<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Core\Clock;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Notify\NotificationKey;
use RoosterLMS\Notify\NotificationStatus;

defined( 'ABSPATH' ) || exit;

final class Seeder {

	public const OPTION = 'rooster_lms_messages_seeded';

	public const VERSION = 4;

	private const MIGRATE_MAX = 20000;

	public static function seed(): int {
		if ( ! self::tables_exist() ) {
			return 0;
		}
		$lang  = Names::default_language();
		$added = array();
		$sort  = 0;
		Catalog::forget();
		foreach ( Catalog::entries() as $key => $entry ) {
			foreach ( (array) $entry['sides'] as $side_value ) {
				$side = Side::from( (int) $side_value );
				++$sort;
				$text    = Catalog::default_text_in( (string) $key, $side, $lang );
				$nkey    = NotificationKey::tryFrom( (string) $key );
				$enabled = Side::STAFF === $side ? (bool) $entry['staff_on'] : ( null === $nkey || '' === $nkey->setting() || true === Settings::get( $nkey->setting() ) );
				$n       = Db::query(

						"INSERT IGNORE INTO %i (msg_key, side, channel, slot, parent_id, enabled, custom_name, subject, body, body_format, trigger_key, timing, offset_min, at_time, min_lead_min, scope_type, scope_ids, only_this, staff_roles, sort, updated_by, updated_at) VALUES (%s, %d, 1, '', 0, %d, '', %s, %s, %d, '', %d, %d, '', 0, 0, '[]', 0, %d, %d, 0, %s)",
						Db::table( 'message_templates' ),
						(string) $key,
						$side->value,
						$enabled ? 1 : 0,
						mb_substr( $text['subject'], 0, TemplateService::MAX_SUBJECT ),
						$text['body'],
						Template::HTML,
						(int) $entry['timing'],
						(int) $entry['offset_min'],
						Side::STAFF === $side ? (int) $entry['staff_roles'] : 0,
						$sort,
						Clock::now()

				);
				if ( $n > 0 ) {
					$added[] = Db::insert_id();
				}
			}
		}
		TemplateRepository::forget();
		foreach ( $added as $id ) {
			$t = TemplateRepository::full( $id );
			if ( null !== $t ) {
				TemplateService::register_texts( $t, '', '', '' );
			}
		}
		update_option( self::OPTION, self::VERSION, false );
		return count( $added );
	}

	private static function tables_exist(): bool {
		$missing = \RoosterLMS\Core\Schema::missing_tables();
		return ! in_array( 'message_templates', $missing, true ) && ! in_array( 'message_log', $missing, true );
	}

	public static function migrate_live_reminders(): int {
		if ( ! self::tables_exist() ) {
			return 0;
		}
		global $wpdb;
		$templates = array();
		foreach ( array( NotificationKey::LIVE_REMINDER_24H, NotificationKey::LIVE_REMINDER_1H ) as $key ) {
			$row = TemplateRepository::default_row( $key->value, Side::LEARNER );
			if ( null !== $row ) {
				$templates[ $key->value ] = $row->id;
			}
		}
		if ( array() === $templates ) {
			return 0;
		}
		$rows = Db::rows(

				'SELECT n.recipient_id, n.notif_key, n.payload, n.status, n.sent_at, u.user_email FROM %i n JOIN %i u ON u.ID = n.recipient_id WHERE n.notif_key IN (%s, %s) AND n.status IN (%d, %d) ORDER BY n.id LIMIT %d',
				Db::table( 'notifications' ),
				$wpdb->users,
				NotificationKey::LIVE_REMINDER_24H->value,
				NotificationKey::LIVE_REMINDER_1H->value,
				NotificationStatus::PENDING->value,
				NotificationStatus::SENT->value,
				self::MIGRATE_MAX

		);
		$n    = 0;
		foreach ( $rows as $row ) {
			$payload = json_decode( (string) $row['payload'], true );
			foreach ( (array) ( is_array( $payload ) ? ( $payload['live'] ?? array() ) : array() ) as $raw ) {
				$item = \RoosterLMS\Live\Notices\LiveNotices::clean_item( $raw );
				if ( null === $item || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $item['at'] ) ) {
					continue;
				}
				$id = MessageLog::claim( $templates[ (string) $row['notif_key'] ], (string) $row['notif_key'], (int) $row['recipient_id'], (string) $row['user_email'], LogObject::OCCURRENCE, $item['o'], $item['at'] );
				if ( $id > 0 && NotificationStatus::SENT->value === (int) $row['status'] ) {
					MessageLog::mark( $id, LogState::SENT, 'migrated' );
				}
				$n += $id > 0 ? 1 : 0;
			}
		}
		return $n;
	}

	public static function mirror_settings( $before, $after ): void {
		if ( TemplateService::$writing_setting || ! is_array( $after ) ) {
			return;
		}
		$before = is_array( $before ) ? $before : array();
		$new    = Settings::sanitize( $after );
		$old    = array() === $before ? array() : Settings::sanitize( $before );
		$changed = false;
		foreach ( NotificationKey::cases() as $key ) {
			$setting = $key->setting();
			if ( '' === $setting || ( array_key_exists( $setting, $old ) && $old[ $setting ] === $new[ $setting ] ) ) {
				continue;
			}
			$changed = Db::query(

					"UPDATE %i SET enabled = %d WHERE msg_key = %s AND side = %d AND channel = 1 AND slot = '' AND scope_type = 0 AND parent_id = 0",
					Db::table( 'message_templates' ),
					true === $new[ $setting ] ? 1 : 0,
					$key->value,
					Side::LEARNER->value

			) > 0 || $changed;
		}
		if ( $changed ) {
			TemplateRepository::forget();
		}
	}

	public static function mirror_added( $option, $value ): void {
		unset( $option );
		self::mirror_settings( array(), $value );
	}

	public static function strings(): array {
		$out = array();
		foreach ( TemplateRepository::full_all() as $t ) {
			$out[ $t->id ] = array_filter(
				array(
					'subject' => $t->subject,
					'html'    => $t->body,
					'name'    => $t->custom_name,
				),
				static fn( string $v ): bool => '' !== $v
			);
		}
		unset( $out[0] );
		return $out;
	}

	public static function unregister(): void {
		Services::strings()->unregister( TextObject::MESSAGE, array_keys( TemplateRepository::all() ) );
	}
}
