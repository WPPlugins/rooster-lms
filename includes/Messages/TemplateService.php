<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Core\Clock;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Domain\Uses;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Notify\NotificationKey;

defined( 'ABSPATH' ) || exit;

final class TemplateService {

	public const CAP = 'rooster_lms_manage_notifications';

	public const MAX_SUBJECT = 255;

	public const MAX_BODY = 20000;

	public const MAX_SCOPE = 200;

	public const KEY_EVENTS = array(
		'live_changed'        => 'live_changed',
		'live_cancelled'      => 'live_cancelled',
		'recording_available' => 'live_recorded',
		'plan_status'         => 'plan_lapsed',
		'plan_expiring'       => 'plan_assigned',
		'staff_enrolled'      => 'course_enrolled',
		'enrolled_bulk'       => 'course_enrolled',
		'staff_completed'     => 'course_completed',
		'results_released'    => 'quiz_passed',
		'earlier_learners'    => 'live_scheduled',
	);

	public static bool $writing_setting = false;

	public static function authorize( Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->user_id <= 0 || ! Users::can( $actor->user_id, self::CAP ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	public static function authorize_scope( Actor $actor, ScopeType $type, int $id ): void {
		if ( $actor->is_trusted() || ( $actor->user_id > 0 && Users::can( $actor->user_id, self::CAP ) ) ) {
			return;
		}
		$post = 0;
		if ( ScopeType::COURSE === $type ) {
			$post = (int) ( Services::course_repo()->get( $id )?->home_post_id ?? 0 );
		} elseif ( ScopeType::LESSON === $type ) {
			$post = (int) ( Services::unit_repo()->get_many( array( $id ) )[ $id ]->home_post_id ?? 0 );
		}
		if ( $post <= 0 || $actor->user_id <= 0 || ! Users::can( $actor->user_id, 'edit_post', $post ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	public function create( array $data, Actor $actor ): Template {
		$scope = ScopeType::from_slug( (string) ( $data['scope_type'] ?? 'site' ) ) ?? ScopeType::SITE;
		$ids   = self::ids( $data['scope_ids'] ?? array() );
		if ( in_array( $scope, array( ScopeType::COURSE, ScopeType::LESSON ), true ) && 1 === count( $ids ) && ! empty( $data['scope_owner'] ) ) {
			self::authorize_scope( $actor, $scope, $ids[0] );
		} else {
			self::authorize( $actor );
		}
		$parent = (int) ( $data['parent_id'] ?? 0 );
		$base   = $parent > 0 ? TemplateRepository::full( $parent ) : null;
		if ( $parent > 0 && ( null === $base || ! $base->is_timed() || $base->is_override() ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'parent' ) );
		}
		if ( null !== $base ) {
			$data += array(
				'msg_key'     => $base->msg_key,
				'side'        => $base->side->slug(),
				'trigger_key' => $base->trigger_key,
				'timing'      => $base->timing->slug(),
				'offset_min'  => $base->offset_min,
				'at_time'     => $base->at_time,
				'staff_roles' => StaffRoles::slugs( $base->staff_roles ),
				'subject'     => $base->subject,
				'body'        => $base->body,
				'body_format' => Template::HTML === $base->body_format ? 'html' : 'text',
				'custom_name' => $base->custom_name,
			);
		}
		$data += array(
			'msg_key' => Template::CUSTOM,
			'enabled' => true,
		);
		$row   = self::validate( $data );
		$slot  = substr( bin2hex( random_bytes( 8 ) ), 0, 16 );
		Db::query(

				'INSERT INTO %i (msg_key, side, channel, slot, parent_id, enabled, custom_name, subject, body, body_format, trigger_key, timing, offset_min, at_time, min_lead_min, scope_type, scope_ids, only_this, staff_roles, sort, updated_by, updated_at) VALUES (%s, %d, 1, %s, %d, %d, %s, %s, %s, %d, %s, %d, %d, %s, %d, %d, %s, %d, %d, %d, %d, %s)',
				Db::table( 'message_templates' ),
				$row['msg_key'],
				$row['side'],
				$slot,
				null === $base ? 0 : $base->id,
				$row['enabled'],
				$row['custom_name'],
				$row['subject'],
				$row['body'],
				$row['body_format'],
				$row['trigger_key'],
				$row['timing'],
				$row['offset_min'],
				$row['at_time'],
				$row['min_lead_min'],
				$row['scope_type'],
				$row['scope_ids'],
				$row['only_this'],
				$row['staff_roles'],
				(int) ( $data['sort'] ?? 100 ),
				$actor->user_id,
				Clock::now()

		);
		$id = Db::insert_id();
		TemplateRepository::forget();
		$t = TemplateRepository::full( $id );
		if ( null === $t ) {
			DomainError::raise( ErrorCode::DB );
		}
		self::register_texts( $t, '', '', '' );
		self::changed( $t->id, 'created' );
		return $t;
	}

	public function update( int $id, array $data, Actor $actor, string $lang = '' ): Template {
		$t = TemplateRepository::full( $id );
		if ( null === $t ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		self::authorize_row( $t, $actor );
		$texts = array_intersect_key( $data, array_flip( array( 'subject', 'body', 'custom_name' ) ) );
		if ( array() !== $texts && ! Strings::writes_stored( $lang ) ) {
			$data = array_diff_key( $data, $texts );
			foreach ( array(
				'subject'     => array( 'subject', $t->subject ),
				'body'        => array( 'html', $t->body ),
				'custom_name' => array( 'name', $t->custom_name ),
			) as $field => $def ) {
				if ( array_key_exists( $field, $texts ) && '' !== trim( $def[1] ) ) {
					Services::strings()->save_translation( TextObject::MESSAGE, $t->id, $def[1], $lang, self::clean_text( $field, (string) $texts[ $field ], $t->body_format ), Actor::system(), $def[0] );
				}
			}
		}
		$merged = array_merge( $t->to_array(), $data );
		if ( $t->is_default() ) {
			$merged['msg_key']    = $t->msg_key;
			$merged['side']       = $t->side->slug();
			$merged['scope_type'] = 'site';
			$merged['scope_ids']  = array();
			$merged['only_this']  = false;
		}
		$row = self::validate( $merged );
		Db::query(

				'UPDATE %i SET enabled = %d, custom_name = %s, subject = %s, body = %s, body_format = %d, trigger_key = %s, timing = %d, offset_min = %d, at_time = %s, min_lead_min = %d, scope_type = %d, scope_ids = %s, only_this = %d, staff_roles = %d, updated_by = %d, updated_at = %s WHERE id = %d',
				Db::table( 'message_templates' ),
				$row['enabled'],
				$row['custom_name'],
				$row['subject'],
				$row['body'],
				$row['body_format'],
				$row['trigger_key'],
				$row['timing'],
				$row['offset_min'],
				$row['at_time'],
				$row['min_lead_min'],
				$row['scope_type'],
				$row['scope_ids'],
				$row['only_this'],
				$row['staff_roles'],
				$actor->user_id,
				Clock::now(),
				$t->id

		);
		TemplateRepository::forget();
		$new = TemplateRepository::full( $t->id ) ?? $t;
		self::register_texts( $new, $t->subject, $t->body, $t->custom_name );
		if ( $new->enabled !== $t->enabled ) {
			self::sync_setting( $new );
		}
		self::changed( $new->id, 'updated' );
		return $new;
	}

	public function set_enabled( int $id, bool $on, Actor $actor ): Template {
		return $this->update( $id, array( 'enabled' => $on ), $actor );
	}

	public function reset_text( int $id, Actor $actor ): Template {
		$t = TemplateRepository::get( $id );
		if ( null === $t || $t->is_custom() ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$text = Catalog::default_text_in( $t->msg_key, $t->side, \RoosterLMS\I18n\Names::default_language() );
		return $this->update(
			$id,
			array(
				'subject'     => $text['subject'],
				'body'        => $text['body'],
				'body_format' => 'html',
			),
			$actor
		);
	}

	public function duplicate( int $id, Actor $actor ): Template {
		$t = TemplateRepository::full( $id );
		if ( null === $t ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		self::authorize( $actor );
		$data                = $t->to_array();
		$name                = '' !== $t->custom_name ? $t->custom_name : Catalog::label( $t->msg_key, $t->side );
		$data['msg_key']     = Template::CUSTOM;
		$data['trigger_key'] = $t->is_custom() ? $t->trigger_key : ( $t->on_live_lesson() ? Template::LIVE_LESSON : ( self::KEY_EVENTS[ $t->msg_key ] ?? 'course_enrolled' ) );
		$data['enabled']     = false;
		/* translators: %s: a notification's name. */
		$data['custom_name'] = mb_substr( sprintf( __( '%s (copy)', 'rooster-lms' ), $name ), 0, 190 );
		unset( $data['id'], $data['parent_id'] );
		return $this->create( $data, $actor );
	}

	public function delete( int $id, Actor $actor ): bool {
		$t = TemplateRepository::get( $id );
		if ( null === $t ) {
			return false;
		}
		self::authorize_row( $t, $actor );
		if ( $t->is_default() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'default' ) );
		}
		$ids = array_values( array_unique( array_filter( array_merge( array( $t->id ), array_map( static fn( Template $o ): int => $o->id, TemplateRepository::overrides_of( $t->id ) ) ), static fn( int $i ): bool => $i > 0 ) ) );
		if ( $t->id <= 0 || ! in_array( $t->id, $ids, true ) ) {
			return false;
		}
		$name = '' !== $t->custom_name ? $t->custom_name : Catalog::label( $t->msg_key, $t->side );
		Transaction::run(
			static function () use ( $t, $ids, $name ): void {
				global $wpdb;
				$in = SqlPart::and_in( 'id', $ids );
				Db::col( SqlPart::of( 'SELECT id FROM %i WHERE 1 = 1', Db::table( 'message_templates' ) )->add( $in->add( ' FOR UPDATE' ) ) );
				$invitations = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE 1 = 1', Db::table( 'invitations' ) )->add( SqlPart::and_in( 'template_id', $ids ) ) );
				Uses::refuse(
					$name,
					Uses::of(
						Uses::MESSAGE_TEMPLATE,
						$t->id,
						array(
							/* translators: %s: number of invitations. */
							Uses::line( sprintf( _n( 'used by %s invitation', 'used by %s invitations', $invitations, 'rooster-lms' ), number_format_i18n( $invitations ) ), $invitations ),
						)
					)
				);
				Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'message_templates' ) )->add( $in ) );
				foreach ( $ids as $gone ) {
					Uses::deleted( Uses::MESSAGE_TEMPLATE, $gone );
				}
			}
		);
		TemplateRepository::forget();
		foreach ( $ids as $gone ) {
			self::changed( $gone, 'deleted' );
		}
		return true;
	}

	private static function authorize_row( Template $t, Actor $actor ): void {
		if ( in_array( $t->scope_type, array( ScopeType::COURSE, ScopeType::LESSON ), true ) && 1 === count( $t->scope_ids ) && ( $t->is_override() || $t->is_timed() ) ) {
			self::authorize_scope( $actor, $t->scope_type, $t->scope_ids[0] );
			return;
		}
		self::authorize( $actor );
	}

	public static function validate( array $data ): array {
		$key = (string) ( $data['msg_key'] ?? Template::CUSTOM );
		if ( Template::CUSTOM !== $key && null === Catalog::entry( $key ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'key' ) );
		}
		$side = is_int( $data['side'] ?? null ) ? Side::tryFrom( (int) $data['side'] ) : Side::from_slug( (string) ( $data['side'] ?? 'learner' ) );
		if ( null === $side || ( Template::CUSTOM !== $key && ! in_array( $side->value, (array) Catalog::entry( $key )['sides'], true ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'side' ) );
		}
		$format = 'text' === ( $data['body_format'] ?? 'html' ) || Template::TEXT === ( $data['body_format'] ?? null ) ? Template::TEXT : Template::HTML;
		$name   = self::clean_text( 'custom_name', (string) ( $data['custom_name'] ?? '' ), $format );
		if ( Template::CUSTOM === $key && '' === $name ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
		}
		$subject = self::clean_text( 'subject', (string) ( $data['subject'] ?? '' ), $format );
		$body    = self::clean_text( 'body', (string) ( $data['body'] ?? '' ), $format );
		if ( '' === $subject ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'subject' ) );
		}
		if ( '' === trim( wp_strip_all_tags( $body ) ) && ! str_contains( $body, '{{' ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'body' ) );
		}
		$timing = is_int( $data['timing'] ?? null ) ? Timing::tryFrom( (int) $data['timing'] ) : Timing::from_slug( (string) ( $data['timing'] ?? 'on_event' ) );
		if ( null === $timing ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'timing' ) );
		}
		$entry = Template::CUSTOM === $key ? null : Catalog::entry( $key );
		if ( null !== $entry && ( Timing::ON_EVENT->value === (int) $entry['timing'] ) !== ( Timing::ON_EVENT === $timing ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'timing' ) );
		}
		$trigger = Template::CUSTOM === $key ? (string) ( $data['trigger_key'] ?? '' ) : '';
		if ( Template::CUSTOM === $key ) {
			if ( '' !== $trigger && Template::LIVE_LESSON !== $trigger && ! isset( Catalog::events()[ $trigger ] ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'trigger' ) );
			}
			$on_lesson = '' === $trigger || Template::LIVE_LESSON === $trigger;
			if ( ( Timing::ON_EVENT === $timing && $on_lesson ) || ( Timing::BEFORE === $timing && ! $on_lesson ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => Timing::ON_EVENT === $timing ? 'trigger' : 'timing' ) );
			}
			if ( $on_lesson ) {
				$trigger = Template::LIVE_LESSON;
			}
		}
		$offset = (int) ( $data['offset_min'] ?? 0 );
		if ( Timing::AT_TIME === $timing ) {
			if ( abs( $offset ) > 365 * 1440 ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'offset' ) );
			}
			$offset = intdiv( $offset, 1440 ) * 1440;
		} elseif ( $timing->is_timed() && ( $offset < 0 || $offset > 365 * 1440 ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'offset' ) );
		} elseif ( ! $timing->is_timed() ) {
			$offset = 0;
		}
		$at = (string) ( $data['at_time'] ?? '' );
		if ( Timing::AT_TIME === $timing && 1 !== preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $at ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'at_time' ) );
		}
		$lead = (int) ( $data['min_lead_min'] ?? 0 );
		if ( $lead < 0 || $lead > 10080 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'lead' ) );
		}
		$scope = is_int( $data['scope_type'] ?? null ) ? ScopeType::tryFrom( (int) $data['scope_type'] ) : ScopeType::from_slug( (string) ( $data['scope_type'] ?? 'site' ) );
		$ids   = self::ids( $data['scope_ids'] ?? array() );
		if ( null === $scope || ( ScopeType::SITE !== $scope && array() === $ids ) || count( $ids ) > self::MAX_SCOPE ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'scope' ) );
		}
		$roles = is_int( $data['staff_roles'] ?? null ) ? (int) $data['staff_roles'] : StaffRoles::mask( (array) ( $data['staff_roles'] ?? array() ) );
		$roles &= StaffRoles::allowed( $key );
		if ( Side::STAFF === $side && 0 === $roles ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'roles' ) );
		}
		return array(
			'msg_key'      => $key,
			'side'         => $side->value,
			'enabled'      => ! empty( $data['enabled'] ) && 'false' !== $data['enabled'] ? 1 : 0,
			'custom_name'  => $name,
			'subject'      => $subject,
			'body'         => $body,
			'body_format'  => $format,
			'trigger_key'  => $trigger,
			'timing'       => $timing->value,
			'offset_min'   => $offset,
			'at_time'      => Timing::AT_TIME === $timing ? $at : '',
			'min_lead_min' => $timing->is_timed() ? $lead : 0,
			'scope_type'   => $scope->value,
			'scope_ids'    => (string) wp_json_encode( ScopeType::SITE === $scope ? array() : $ids ),
			'only_this'    => Template::CUSTOM === $key && ScopeType::SITE !== $scope && ! empty( $data['only_this'] ) ? 1 : 0,
			'staff_roles'  => Side::STAFF === $side ? $roles : 0,
		);
	}

	public static function clean_text( string $field, string $text, int $format ): string {
		if ( 'body' === $field ) {
			$text = Template::HTML === $format ? wp_kses_post( $text ) : sanitize_textarea_field( $text );
			return mb_substr( trim( $text ), 0, self::MAX_BODY );
		}
		return mb_substr( trim( sanitize_text_field( $text ) ), 0, 'subject' === $field ? self::MAX_SUBJECT : 190 );
	}

	private static function ids( $ids ): array {
		if ( is_string( $ids ) ) {
			$ids = json_decode( $ids, true );
		}
		return array_values( array_unique( array_filter( array_map( 'intval', is_array( $ids ) ? $ids : array() ), static fn( int $id ): bool => $id > 0 ) ) );
	}

	public static function register_texts( Template $t, string $old_subject, string $old_body, string $old_name ): void {
		$strings = Services::strings();
		$strings->register( TextObject::MESSAGE, $t->id, $t->subject, 'subject', $old_subject );
		$strings->register( TextObject::MESSAGE, $t->id, $t->body, 'html', $old_body );
		if ( '' !== $t->custom_name ) {
			$strings->register( TextObject::MESSAGE, $t->id, $t->custom_name, 'name', $old_name );
		}
	}

	private static function sync_setting( Template $t ): void {
		$key = $t->key();
		if ( null === $key || ! $t->is_default() || Side::LEARNER !== $t->side || '' === $key->setting() ) {
			return;
		}
		$on = $t->enabled;
		if ( ! $on ) {
			foreach ( NotificationKey::cases() as $other ) {
				if ( $other !== $key && $other->setting() === $key->setting() && ( TemplateRepository::default_row( $other->value, Side::LEARNER )?->enabled ?? false ) ) {
					$on = true;
				}
			}
		}
		if ( (bool) Settings::get( $key->setting() ) !== $on ) {
			self::$writing_setting = true;
			try {
				Settings::update( array( $key->setting() => $on ) );
			} finally {
				self::$writing_setting = false;
			}
		}
	}

	private static function changed( int $id, string $what ): void {
		do_action( 'rooster_lms_message_template_changed', $id, $what );
	}
}
