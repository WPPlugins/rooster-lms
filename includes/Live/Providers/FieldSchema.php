<?php

namespace RoosterLMS\Live\Providers;

use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Session;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class FieldSchema {

	public const TYPES = array( 'text', 'textarea', 'select', 'radio', 'checkbox', 'number', 'email', 'url' );

	public static function for_provider( Provider $provider, ?Session $s ): array {
		$fields = $provider instanceof DeclaresFields ? $provider->fields( $s ) : array();
		$keys   = array_column( array_filter( $fields, 'is_array' ), 'key' );
		if ( $provider instanceof ProviderAccount && ! in_array( ProviderAccount::ACCOUNT_OPTION, $keys, true ) ) {
			$fields = array_merge( array( self::account_field( $provider, $provider->key(), $s ) ), $fields );
		}
		$fields = apply_filters( 'rooster_lms_live_provider_field_schema', $fields, $provider->key(), $s );
		return self::normalise( is_array( $fields ) ? $fields : array() );
	}

	public static function normalise( array $fields ): array {
		$out  = array();
		$seen = array();
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$key   = is_string( $field['key'] ?? null ) ? $field['key'] : '';
			$type  = is_string( $field['type'] ?? null ) ? $field['type'] : '';
			$label = is_string( $field['label'] ?? null ) ? $field['label'] : '';
			if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $key ) || 'form' === $key || isset( $seen[ $key ] ) || ! in_array( $type, self::TYPES, true ) || '' === $label ) {
				continue;
			}
			$options = array();
			if ( in_array( $type, array( 'select', 'radio' ), true ) ) {
				foreach ( is_array( $field['options'] ?? null ) ? $field['options'] : array() as $value => $text ) {
					if ( is_scalar( $text ) ) {
						$options[ (string) $value ] = (string) $text;
					}
				}
				if ( array() === $options ) {
					continue;
				}
			}
			$seen[ $key ] = true;
			$out[]        = array(
				'key'         => $key,
				'type'        => $type,
				'label'       => $label,
				'options'     => $options,
				'help'        => is_string( $field['help'] ?? null ) ? $field['help'] : '',
				'default'     => is_scalar( $field['default'] ?? null ) ? $field['default'] : ( 'checkbox' === $type ? false : '' ),
				'value'       => array_key_exists( 'value', $field ) && is_scalar( $field['value'] ) ? $field['value'] : null,
				'placeholder' => is_string( $field['placeholder'] ?? null ) ? $field['placeholder'] : '',
				'min'         => is_int( $field['min'] ?? null ) ? $field['min'] : null,
				'max'         => is_int( $field['max'] ?? null ) ? $field['max'] : null,
				'maxlength'   => is_int( $field['maxlength'] ?? null ) && $field['maxlength'] > 0 ? $field['maxlength'] : null,
				'required'    => ! empty( $field['required'] ),
			);
		}
		return $out;
	}

	public static function render( $session = null, $slug = '' ): void {
		$provider = is_string( $slug ) ? Services::live_providers()->get( $slug ) : null;
		if ( null === $provider ) {
			return;
		}
		$session = $session instanceof Session ? $session : null;
		echo wp_kses( self::html( $provider->key(), self::for_provider( $provider, $session ), $session ), Kses::current() );
	}

	public static function html( string $slug, array $fields, ?Session $s ): string {
		if ( array() === $fields ) {
			return '';
		}
		$name = 'provider_input[' . $slug . ']';
		$rows = array();
		foreach ( $fields as $field ) {
			$rows[] = self::row( $slug, $name, $field, self::value( $field, $s, $slug ) );
		}
		return '<input type="hidden" name="' . esc_attr( $name . '[form]' ) . '" value="1" /><div class="rooster-lms-live-provider-fields" data-rl-live-fields="' . esc_attr( $slug ) . '">' . Card::rows_html( $rows ) . '</div>';
	}

	public static function value( array $field, ?Session $s, string $slug ) {
		if ( null !== $field['value'] ) {
			return $field['value'];
		}
		if ( null !== $s && $s->provider->slug() === $slug ) {
			$stored = $s->option( (string) $field['key'], $field['default'] );
			return is_scalar( $stored ) ? $stored : $field['default'];
		}
		return $field['default'];
	}

	private static function row( string $slug, string $name, array $field, $value ): string {
		$id    = 'rooster-lms-live-' . sanitize_key( str_replace( '_', '-', $slug . '-' . $field['key'] ) );
		$input = $name . '[' . $field['key'] . ']';
		$aria  = '' !== $field['help'] ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : '';
		$req   = $field['required'] ? ' required' : '';
		$text  = is_bool( $value ) ? ( $value ? '1' : '' ) : (string) $value;
		$for   = array( 'for' => $id );
		switch ( $field['type'] ) {
			case 'checkbox':
				return Field::row(
					'',
					'<label for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $input ) . '" value="1"' . checked( ! empty( $value ), true, false ) . $aria . ' /> ' . esc_html( $field['label'] ) . '</label>',
					$field['help'],
					$for
				);
			case 'select':
				$options = '';
				foreach ( $field['options'] as $option => $label ) {
					$options .= '<option value="' . esc_attr( (string) $option ) . '"' . selected( $text, (string) $option, false ) . '>' . esc_html( $label ) . '</option>';
				}
				return Field::row( $field['label'], '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $input ) . '"' . $aria . $req . '>' . $options . '</select>', $field['help'], $for );
			case 'radio':
				$options = '';
				foreach ( $field['options'] as $option => $label ) {
					$options .= '<label><input type="radio" name="' . esc_attr( $input ) . '" value="' . esc_attr( (string) $option ) . '"' . checked( $text, (string) $option, false ) . $req . $aria . ' /> ' . esc_html( $label ) . '</label><br />';
				}
				return Field::row(
					$field['label'],
					$options,
					$field['help'],
					array(
						'id'      => $id,
						'help_id' => $id . '-help',
					)
				);
			case 'textarea':
				return Field::row( $field['label'], '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $input ) . '" class="large-text" rows="4"' . self::attrs( $field ) . $aria . $req . '>' . esc_textarea( $text ) . '</textarea>', $field['help'], $for );
			default:
				$class = 'number' === $field['type'] ? 'small-text' : ( 'url' === $field['type'] ? 'large-text code' : 'regular-text' );
				return Field::row( $field['label'], '<input type="' . esc_attr( $field['type'] ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $input ) . '" class="' . esc_attr( $class ) . '" value="' . esc_attr( $text ) . '" autocomplete="off"' . self::attrs( $field ) . $aria . $req . ' />', $field['help'], $for );
		}
	}

	private static function attrs( array $field ): string {
		$out = '';
		if ( '' !== $field['placeholder'] ) {
			$out .= ' placeholder="' . esc_attr( $field['placeholder'] ) . '"';
		}
		foreach ( array( 'min', 'max', 'maxlength' ) as $attr ) {
			if ( null !== $field[ $attr ] ) {
				$out .= ' ' . $attr . '="' . esc_attr( (string) $field[ $attr ] ) . '"';
			}
		}
		return $out;
	}

	private static function account_field( ProviderAccount $provider, string $slug, ?Session $s ): array {
		$accounts = $provider->accounts( get_current_user_id() );
		$options  = array();
		foreach ( $accounts as $id => $label ) {
			$options[ (string) (int) $id ] = (string) $label;
		}
		$field = array(
			'key'     => ProviderAccount::ACCOUNT_OPTION,
			'type'    => 'select',
			'label'   => __( 'Account', 'rooster-lms' ),
			'options' => array() === $options ? array( '0' => __( 'No account connected', 'rooster-lms' ) ) : $options,
			'help'    => array() === $options
				? __( 'Connect an account first (Live sessions → Settings, or Account → Connected accounts for your own).', 'rooster-lms' )
				: __( 'The account the meeting is created in. Learners never sign in to it: they join through Rooster.', 'rooster-lms' ),
			'default' => (string) (int) array_key_first( $accounts ),
		);
		if ( null !== $s && $s->provider->slug() === $slug ) {
			$field['value'] = (string) $provider->account_id( $s );
		}
		return $field;
	}
}
