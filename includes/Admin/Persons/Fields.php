<?php

namespace RoosterLMS\Admin\Persons;

use RoosterLMS\Admin\Request;
use RoosterLMS\Persons\LinkState;
use RoosterLMS\Persons\PersonLink;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class Fields {

	public static function select( string $name, string $id, array $options, int|string|array $selected, array $attrs = array() ): string {
		$chosen = array_map( 'strval', is_array( $selected ) ? $selected : array( $selected ) );
		$html   = '<select name="' . esc_attr( $name ) . '"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' );
		foreach ( $attrs as $attr => $value ) {
			$html .= ' ' . esc_attr( $attr ) . ( '' === $value ? '' : '="' . esc_attr( $value ) . '"' );
		}
		$html .= '>';
		foreach ( $options as $value => $label ) {
			if ( is_array( $label ) ) {
				$html .= '<optgroup label="' . esc_attr( (string) $value ) . '">';
				foreach ( $label as $v => $l ) {
					$html .= self::option( (string) $v, (string) $l, $chosen );
				}
				$html .= '</optgroup>';
				continue;
			}
			$html .= self::option( (string) $value, (string) $label, $chosen );
		}
		return $html . '</select>';
	}

	public static function field( string $label, string $id, string $control, string $help = '', array $attrs = array() ): string {
		$kit = Ui::kit_field(
			$label,
			Ui::kit_markup() ? (string) preg_replace( '/^<input type="text"(?![^>]*\sclass=)/', '<input type="text" class="rooster-admin-input"', $control ) : $control,
			array(
				'for'   => $id,
				'help'  => $help,
				'attrs' => $attrs,
			)
		);
		if ( null !== $kit ) {
			return Ui::kit_fields( $kit );
		}
		$html = '<p class="rooster-lms-field"';
		foreach ( $attrs as $attr => $value ) {
			$html .= ' ' . esc_attr( $attr ) . ( '' === $value ? '' : '="' . esc_attr( $value ) . '"' );
		}
		return $html . '><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>' . $control
			. ( '' !== $help ? '<span class="description" id="' . esc_attr( $id . '-help' ) . '">' . esc_html( $help ) . '</span>' : '' ) . '</p>';
	}

	private static function option( string $value, string $label, array $chosen ): string {
		return '<option value="' . esc_attr( $value ) . '"' . ( in_array( $value, $chosen, true ) ? ' selected' : '' ) . '>' . esc_html( $label ) . '</option>';
	}

	public static function row_buttons( string $label, bool $remove = true ): string {
		/* translators: %s: the name of a row (a person, a link). */
		$up = sprintf( __( 'Move %s up', 'rooster-lms' ), $label );
		/* translators: %s: the name of a row (a person, a link). */
		$down = sprintf( __( 'Move %s down', 'rooster-lms' ), $label );
		$html = '<span class="rooster-lms-row-buttons">'
			. Ui::button(
				'↑',
				'outline',
				array(
					'size'         => 'sm',
					'data-rl-move' => 'up',
					'aria-label'   => $up,
					'title'        => $up,
				)
			) . ' '
			. Ui::button(
				'↓',
				'outline',
				array(
					'size'         => 'sm',
					'data-rl-move' => 'down',
					'aria-label'   => $down,
					'title'        => $down,
				)
			);
		if ( $remove ) {
			/* translators: %s: the name of a row (a person, a link). */
			$text  = sprintf( __( 'Remove %s', 'rooster-lms' ), $label );
			$html .= ' ' . Ui::button(
				__( 'Remove', 'rooster-lms' ),
				'ghost',
				array(
					'size'           => 'sm',
					'class'          => 'rooster-lms-is-destructive',
					'data-rl-remove' => '',
					'aria-label'     => $text,
				)
			);
		}
		return $html . '</span>';
	}

	public static function link_cells( string $prefix, array $roles, int $role, string $label, ?string $from, ?string $until, LinkState $state, string $name ): string {
		/* translators: %s: the name of a row (a person, a committee). */
		$role_label = sprintf( __( 'Role of %s', 'rooster-lms' ), $name );
		/* translators: %s: the name of a row (a person, a committee). */
		$own_label = sprintf( __( 'Label of %s (replaces the role\'s name)', 'rooster-lms' ), $name );
		/* translators: %s: the name of a row (a person, a committee). */
		$from_label = sprintf( __( '%s from', 'rooster-lms' ), $name );
		/* translators: %s: the name of a row (a person, a committee). */
		$until_label = sprintf( __( '%s until', 'rooster-lms' ), $name );
		/* translators: %s: the name of a row (a person, a committee). */
		$state_label = sprintf( __( 'Status of %s', 'rooster-lms' ), $name );
		return '<td>' . self::select( $prefix . '[role_id]', '', array( 0 => __( 'No role', 'rooster-lms' ) ) + $roles, $role, array( 'aria-label' => $role_label ) ) . '</td>'
			. '<td><input type="text" name="' . esc_attr( $prefix . '[label]' ) . '" value="' . esc_attr( $label ) . '" maxlength="190" class="regular-text" aria-label="' . esc_attr( $own_label ) . '" /></td>'
			. '<td><input type="date" name="' . esc_attr( $prefix . '[starts_on]' ) . '" value="' . esc_attr( (string) $from ) . '" aria-label="' . esc_attr( $from_label ) . '" /></td>'
			. '<td><input type="date" name="' . esc_attr( $prefix . '[ends_on]' ) . '" value="' . esc_attr( (string) $until ) . '" aria-label="' . esc_attr( $until_label ) . '" /></td>'
			. '<td>' . self::select(
				$prefix . '[state]',
				'',
				array(
					'active'   => __( 'Active', 'rooster-lms' ),
					'archived' => __( 'Archived', 'rooster-lms' ),
				),
				$state->slug(),
				array( 'aria-label' => $state_label )
			) . '</td>';
	}

	public static function is_former( PersonLink $link, string $today ): bool {
		return $link->is_former( $today );
	}

	public static function posted_target_rows( string $field ): array {
		$out = array();
		foreach ( Request::posted_array( $field ) as $row ) {
			if ( ! is_array( $row ) || '1' === (string) ( $row['remove'] ?? '' ) ) {
				continue;
			}
			$person = absint( $row['person_id'] ?? 0 );
			if ( $person <= 0 ) {
				continue;
			}
			$out[] = self::link_values( $row ) + array( 'person_id' => $person );
		}
		$add    = Request::posted_array( $field . '_add' );
		$person = absint( $add['person_id'] ?? 0 );
		if ( $person > 0 ) {
			$out[] = self::link_values( $add ) + array( 'person_id' => $person );
		}
		return $out;
	}

	public static function posted_person_rows( string $field ): array {
		$out = array();
		foreach ( Request::posted_array( $field ) as $row ) {
			if ( ! is_array( $row ) || '1' === (string) ( $row['remove'] ?? '' ) ) {
				continue;
			}
			$type   = PersonTarget::from_slug( sanitize_key( (string) ( $row['target_type'] ?? '' ) ) );
			$target = absint( $row['target_id'] ?? 0 );
			if ( null === $type || $target <= 0 ) {
				continue;
			}
			$out[] = array(
				'target_type' => $type->slug(),
				'target_id'   => $target,
			) + self::link_values( $row );
		}
		$add  = Request::posted_array( $field . '_add' );
		$type = PersonTarget::from_slug( sanitize_key( (string) ( $add['target_type'] ?? '' ) ) );
		if ( null !== $type ) {
			$target = absint( $add[ $type->slug() ] ?? 0 );
			if ( $target > 0 ) {
				$out[] = array(
					'target_type' => $type->slug(),
					'target_id'   => $target,
				) + self::link_values( $add );
			}
		}
		return $out;
	}

	private static function link_values( array $row ): array {
		$state = sanitize_key( (string) ( $row['state'] ?? 'active' ) );
		return array(
			'role_id'   => absint( $row['role_id'] ?? 0 ),
			'label'     => mb_substr( trim( (string) ( $row['label'] ?? '' ) ), 0, 190 ),
			'starts_on' => PersonLink::date( $row['starts_on'] ?? null ),
			'ends_on'   => PersonLink::date( $row['ends_on'] ?? null ),
			'state'     => null === LinkState::from_slug( $state ) ? 'active' : $state,
		);
	}

	public static function same( array $posted, array $current, bool $by_target ): bool {
		if ( count( $posted ) !== count( $current ) ) {
			return false;
		}
		foreach ( array_values( $current ) as $i => $link ) {
			$row = $posted[ $i ];
			$who = $by_target
				? ( $link->target_type->slug() === (string) $row['target_type'] && $link->target_id === (int) $row['target_id'] )
				: $link->person_id === (int) $row['person_id'];
			if ( ! $who || $link->role_id !== (int) $row['role_id'] || $link->label !== (string) $row['label'] || $link->starts_on !== $row['starts_on'] || $link->ends_on !== $row['ends_on'] || $link->state->slug() !== (string) $row['state'] ) {
				return false;
			}
		}
		return true;
	}
}
