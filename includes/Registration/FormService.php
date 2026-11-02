<?php

namespace RoosterLMS\Registration;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Uses;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class FormService {

	public const FIELD_KEYS = array( 'first_name', 'last_name', 'email', 'password', 'phone', 'organisation', 'job_role', 'registration_type' );

	public const CONSENT_KEYS = array( 'privacy', 'terms', 'offers' );

	public static function default_definition(): array {
		$shown    = array(
			'first_name'        => array( true, true ),
			'last_name'         => array( true, true ),
			'email'             => array( true, true ),
			'password'          => array( true, false ),
			'phone'             => array( true, false ),
			'organisation'      => array( false, false ),
			'job_role'          => array( false, false ),
			'registration_type' => array( true, false ),
		);
		$fields   = array();
		$position = 0;
		foreach ( $shown as $key => $flags ) {
			$fields[] = array(
				'key'      => $key,
				'shown'    => $flags[0],
				'required' => $flags[1],
				'order'    => ++$position,
			);
		}
		return array(
			'fields'   => $fields,
			'consents' => array(
				'privacy' => array(
					'shown'    => true,
					'required' => true,
				),
				'terms'   => array(
					'shown'    => false,
					'required' => false,
				),
				'offers'  => array(
					'shown'    => true,
					'required' => false,
				),
			),
			'confirm'  => RegistrationForm::CONFIRM_EMAIL,
		);
	}

	public static function normalize_fields( array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || ! in_array( $field['key'] ?? null, self::FIELD_KEYS, true ) || isset( $out[ $field['key'] ] ) ) {
				continue;
			}
			$shown                = ! empty( $field['shown'] );
			$out[ $field['key'] ] = array(
				'key'      => (string) $field['key'],
				'shown'    => $shown,
				'required' => $shown && ! empty( $field['required'] ),
				'order'    => (int) ( $field['order'] ?? 0 ),
			);
		}
		$defaults = array_column( self::default_definition_fields(), null, 'key' );
		foreach ( self::FIELD_KEYS as $i => $key ) {
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array(
					'key'      => $key,
					'shown'    => array() === $fields ? $defaults[ $key ]['shown'] : false,
					'required' => array() === $fields ? $defaults[ $key ]['required'] : false,
					'order'    => 100 + $i,
				);
			}
		}
		$out['email']['shown']    = true;
		$out['email']['required'] = true;
		$list                     = array_values( $out );
		usort( $list, static fn( array $a, array $b ): int => array( $a['order'], array_search( $a['key'], self::FIELD_KEYS, true ) ) <=> array( $b['order'], array_search( $b['key'], self::FIELD_KEYS, true ) ) );
		foreach ( $list as $i => $field ) {
			$list[ $i ]['order'] = $i + 1;
		}
		return $list;
	}

	public static function normalize_consents( array $consents ): array {
		$defaults = self::default_definition()['consents'];
		$out      = array();
		foreach ( self::CONSENT_KEYS as $key ) {
			$raw         = $consents[ $key ] ?? $defaults[ $key ];
			$shown       = is_array( $raw ) && ! empty( $raw['shown'] );
			$out[ $key ] = array(
				'shown'    => $shown,
				'required' => 'offers' !== $key && $shown && ! empty( $raw['required'] ),
			);
		}
		return $out;
	}

	public function default_form(): RegistrationForm {
		$row = Db::row( 'SELECT * FROM %i WHERE is_default = 1 AND state = %d ORDER BY id LIMIT 1', Db::table( 'registration_forms' ), RegistrationForm::ACTIVE );
		if ( null !== $row ) {
			return RegistrationForm::from_row( $row );
		}
		return $this->get( self::ensure_default() );
	}

	public static function ensure_default(): int {
		$def = self::default_definition();
		$now = gmdate( 'Y-m-d H:i:s', \RoosterLMS\Core\Clock::timestamp() );
		Db::query( 'INSERT INTO %i (name, fields, confirm, consents, redirect, is_default, state, created_at, updated_at) SELECT %s, %s, %d, %s, %s, 1, %d, %s, %s FROM DUAL WHERE NOT EXISTS ( SELECT 1 FROM %i WHERE is_default = 1 )', Db::table( 'registration_forms' ), 'Registration', (string) wp_json_encode( $def['fields'] ), $def['confirm'], (string) wp_json_encode( $def['consents'] ), '', RegistrationForm::ACTIVE, $now, $now, Db::table( 'registration_forms' ) );
		return (int) Db::value( 'SELECT id FROM %i WHERE is_default = 1 ORDER BY id LIMIT 1', Db::table( 'registration_forms' ) );
	}

	public function get( int $id ): ?RegistrationForm {
		$row = Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'registration_forms' ), $id );
		return null === $row ? null : RegistrationForm::from_row( $row );
	}

	public function all(): array {
		return array_map( array( RegistrationForm::class, 'from_row' ), Db::rows( 'SELECT * FROM %i WHERE state = %d ORDER BY is_default DESC, id', Db::table( 'registration_forms' ), RegistrationForm::ACTIVE ) );
	}

	public function save( int $id, array $data, Actor $actor ): RegistrationForm {
		self::authorize( $actor );
		$old = $id > 0 ? $this->get( $id ) : null;
		if ( $id > 0 && null === $old ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$name = mb_substr( trim( sanitize_text_field( (string) ( $data['name'] ?? $old?->name ?? '' ) ) ), 0, 190 );
		if ( '' === $name ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
		}
		$fields   = self::normalize_fields( is_array( $data['fields'] ?? null ) ? $data['fields'] : ( $old?->fields ?? array() ) );
		$consents = self::normalize_consents( is_array( $data['consents'] ?? null ) ? $data['consents'] : ( $old?->consents ?? array() ) );
		$confirm  = (int) ( $data['confirm'] ?? $old?->confirm ?? RegistrationForm::CONFIRM_EMAIL );
		$confirm  = RegistrationForm::CONFIRM_NONE === $confirm ? RegistrationForm::CONFIRM_NONE : RegistrationForm::CONFIRM_EMAIL;
		$redirect = trim( (string) ( $data['redirect'] ?? $old?->redirect ?? '' ) );
		if ( '' !== $redirect ) {
			$checked = wp_validate_redirect( $redirect, '' );
			if ( '' === $checked || strlen( $checked ) > 500 ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'redirect' ) );
			}
			$redirect = $checked;
		}
		$saved = (int) Transaction::run(
			static function () use ( $id, $name, $fields, $consents, $confirm, $redirect ): int {
			$now = Transaction::now();
				if ( $id > 0 ) {
					Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'registration_forms' ), $id );
					Db::query( 'UPDATE %i SET name = %s, fields = %s, confirm = %d, consents = %s, redirect = %s, updated_at = %s WHERE id = %d', Db::table( 'registration_forms' ), $name, (string) wp_json_encode( $fields ), $confirm, (string) wp_json_encode( $consents ), $redirect, $now, $id );
					return $id;
				}
				Db::query( 'INSERT INTO %i (name, fields, confirm, consents, redirect, is_default, state, created_at, updated_at) VALUES (%s, %s, %d, %s, %s, 0, %d, %s, %s)', Db::table( 'registration_forms' ), $name, (string) wp_json_encode( $fields ), $confirm, (string) wp_json_encode( $consents ), $redirect, RegistrationForm::ACTIVE, $now, $now );
				return Db::insert_id();
			}
		);
		Services::strings()->register( TextObject::REGISTRATION_FORM, $saved, $name, '', null === $old ? '' : $old->name );
		return $this->get( $saved );
	}

	public function archive( int $id, Actor $actor ): void {
		self::authorize( $actor );
		$form = $this->get( $id );
		if ( null === $form ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $form->is_default ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'default' ) );
		}
		Transaction::run(
			static function () use ( $id ): void {
			Db::query( 'UPDATE %i SET state = %d, updated_at = %s WHERE id = %d', Db::table( 'registration_forms' ), RegistrationForm::ARCHIVED, Transaction::now(), $id );
			}
		);
	}

	public function all_states(): array {
		return array_map( array( RegistrationForm::class, 'from_row' ), Db::rows( 'SELECT * FROM %i ORDER BY is_default DESC, id', Db::table( 'registration_forms' ) ) );
	}

	public function restore( int $id, Actor $actor ): void {
		self::authorize( $actor );
		Transaction::run(
			static function () use ( $id ): void {
			$row = Db::row( 'SELECT id, state FROM %i WHERE id = %d FOR UPDATE', Db::table( 'registration_forms' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( RegistrationForm::ACTIVE !== (int) $row['state'] ) {
					Db::query( 'UPDATE %i SET state = %d, updated_at = %s WHERE id = %d', Db::table( 'registration_forms' ), RegistrationForm::ACTIVE, Transaction::now(), $id );
				}
			}
		);
	}

	public function delete( int $id, Actor $actor ): void {
		self::authorize( $actor );
		Transaction::run(
			static function () use ( $id ): void {
			$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'registration_forms' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$form = RegistrationForm::from_row( $row );
				if ( $form->is_default ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'default' ) );
				}
				$pending = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE form_id = %d AND expires_at > %s', Db::table( 'registration_pending' ), $id, Clock::now() );
				Uses::refuse(
					$form->name,
					Uses::of(
						Uses::REGISTRATION_FORM,
						$id,
						array(
							/* translators: %s: number of registrations waiting for their e-mail confirmation. */
							Uses::line( sprintf( _n( 'used by %s registration waiting for its confirmation', 'used by %s registrations waiting for their confirmation', $pending, 'rooster-lms' ), number_format_i18n( $pending ) ), $pending ),
							Uses::posts_line( self::posts_naming( $id ) ),
						)
					)
				);
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'registration_forms' ), $id );
				Uses::deleted( Uses::REGISTRATION_FORM, $id );
			}
		);
	}

	public static function posts_naming( int $id ): array {
		return Uses::posts_containing(
			array( 'wp:rooster-lms/' . Front\RegisterBlock::NAME, '[' . Front\RegisterBlock::SHORTCODE ),
			Uses::TITLES_MAX,
			Uses::block_regexp( Front\RegisterBlock::NAME, 'formId', $id ) . '|' . Uses::shortcode_regexp( Front\RegisterBlock::SHORTCODE, 'form', $id ),
			Uses::widget( Front\RegisterBlock::NAME, Uses::block_needles( 'formId', $id ) )
		);
	}

	private static function default_definition_fields(): array {
		return self::default_definition()['fields'];
	}

	private static function authorize( Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 || ! \RoosterLMS\Domain\Users::can( $actor->user_id, 'rooster_lms_manage_settings' ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}
}
