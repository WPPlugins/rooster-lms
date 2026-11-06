<?php

namespace RoosterLMS\Admin;

use RoosterLMS\UI\Assets;

defined( 'ABSPATH' ) || exit;

final class RowActions {

	public static function html( array $items ): string {
		$parts = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || '' === (string) ( $item['label'] ?? '' ) || '' === (string) ( $item['url'] ?? '' ) ) {
				continue;
			}
			$parts[] = $item;
		}
		if ( array() === $parts ) {
			return '';
		}
		Assets::enqueue_row_actions();
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			$html = '';
			foreach ( $parts as $item ) {
				$confirm = (string) ( $item['confirm'] ?? '' );
				$asks    = '' !== $confirm ? \RoosterLMS\UI\Ui::confirm( $confirm, (string) $item['label'], ! empty( $item['destructive'] ) ) : null;
				$html   .= '<a href="' . esc_url( (string) $item['url'] ) . '" class="rooster-admin-table__action' . ( ! empty( $item['destructive'] ) ? ' is-destructive' : '' ) . '"'
					. ( null !== $asks ? \RoosterLMS\UI\Ui::attrs( $asks['attrs'] ) : '' ) . '>' . esc_html( (string) $item['label'] ) . '</a>' . ( null !== $asks ? $asks['dialog'] : '' );
			}
			return '<div class="rooster-admin-table__actions" data-rl-row-actions="">' . $html . '</div>';
		}
		$html = '';
		$last = count( $parts ) - 1;
		foreach ( $parts as $i => $item ) {
			$destructive = ! empty( $item['destructive'] );
			$confirm     = (string) ( $item['confirm'] ?? '' );
			$key         = sanitize_html_class( (string) ( $item['key'] ?? '' ) );
			$classes     = trim( $key . ( $destructive ? ' is-destructive' : '' ) );
			$html       .= '<span' . ( '' !== $classes ? ' class="' . esc_attr( $classes ) . '"' : '' ) . '>'
				. '<a href="' . esc_url( (string) $item['url'] ) . '" class="rooster-lms-row-action' . ( $destructive ? ' is-destructive' : '' ) . '"'
				. ( '' !== $confirm ? ' data-rooster-lms-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>'
				. esc_html( (string) $item['label'] ) . '</a>'
				. ( $i < $last ? ' | ' : '' ) . '</span>';
		}
		return '<div class="row-actions rooster-lms-row-actions">' . $html . '</div>';
	}

	public static function menu( array $items, string $name ): string {
		if ( ! \RoosterLMS\UI\Ui::kit_markup() ) {
			return self::html( $items );
		}
		$menu = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || '' === (string) ( $item['label'] ?? '' ) || '' === (string) ( $item['url'] ?? '' ) ) {
				continue;
			}
			$confirm = (string) ( $item['confirm'] ?? '' );
			$asks    = '' !== $confirm ? \RoosterLMS\UI\Ui::confirm( $confirm, (string) $item['label'], ! empty( $item['destructive'] ) ) : null;
			$menu[]  = array(
				'label'       => (string) $item['label'],
				'url'         => (string) $item['url'],
				'destructive' => ! empty( $item['destructive'] ),
				'attrs'       => null !== $asks ? $asks['attrs'] : array(),
				'dialog'      => null !== $asks ? $asks['dialog'] : '',
			);
		}
		return array() === $menu ? '' : \Rooster\Admin\Ui::row_menu( $menu, array( 'name' => $name ) );
	}

	public static function buttons( array $items ): string {
		$html = '';
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			$dialogs = '';
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) || '' === (string) ( $item['label'] ?? '' ) || '' === (string) ( $item['url'] ?? '' ) ) {
					continue;
				}
				$confirm  = (string) ( $item['confirm'] ?? '' );
				$asks     = '' !== $confirm ? \RoosterLMS\UI\Ui::confirm( $confirm, (string) $item['label'], ! empty( $item['destructive'] ) ) : null;
				$html    .= \Rooster\Admin\Ui::button(
					(string) $item['label'],
					array(
						'variant' => ! empty( $item['destructive'] ) ? 'destructive' : 'outline',
						'href'    => (string) $item['url'],
						'attrs'   => null !== $asks ? $asks['attrs'] : array(),
					)
				);
				$dialogs .= null !== $asks ? $asks['dialog'] : '';
			}
			return '' === $html ? '' : '<div class="rooster-admin-row rooster-lms-object-actions">' . $html . '</div>' . $dialogs;
		}
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || '' === (string) ( $item['label'] ?? '' ) || '' === (string) ( $item['url'] ?? '' ) ) {
				continue;
			}
			$confirm = (string) ( $item['confirm'] ?? '' );
			$html   .= '<a class="button' . ( ! empty( $item['destructive'] ) ? ' rooster-lms-is-destructive' : '' ) . '" href="' . esc_url( (string) $item['url'] ) . '"'
				. ( '' !== $confirm ? ' data-rooster-lms-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>' . esc_html( (string) $item['label'] ) . '</a> ';
		}
		if ( '' === $html ) {
			return '';
		}
		Assets::enqueue_row_actions();
		return '<p class="rooster-lms-object-actions">' . $html . '</p>';
	}

	public static function link( string $label, string $url, bool $destructive = false, string $key = '' ): array {
		return array(
			'key'         => $key,
			'label'       => $label,
			'url'         => $url,
			'confirm'     => '',
			'destructive' => $destructive,
		);
	}

	public static function action( string $label, string $action, int $id, array $args = array(), string $confirm = '', bool $destructive = false ): array {
		return array(
			'key'         => self::key_of( $action ),
			'label'       => $label,
			'url'         => self::url( $action, $id, $args ),
			'confirm'     => $confirm,
			'destructive' => $destructive,
		);
	}

	public static function url( string $action, int $id, array $args = array() ): string {
		$query = array_merge(
			array_map( static fn( $v ): string => rawurlencode( (string) $v ), $args ),
			array(
				'action'          => rawurlencode( $action ),
				Request::ID_FIELD => $id,
				'_wpnonce'        => wp_create_nonce( AdminPost::nonce_action( $action ) ),
			)
		);
		return add_query_arg( $query, admin_url( 'admin-post.php' ) );
	}

	public static function edit( string $url ): array {
		return self::link( __( 'Edit', 'rooster-lms' ), $url, false, 'edit' );
	}

	public static function archive( string $action, int $id, array $args = array() ): array {
		return array( 'key' => 'archive' ) + self::action( __( 'Archive', 'rooster-lms' ), $action, $id, $args );
	}

	public static function restore( string $action, int $id, array $args = array() ): array {
		return array( 'key' => 'restore' ) + self::action( __( 'Restore', 'rooster-lms' ), $action, $id, $args );
	}

	public static function delete( string $action, int $id, string $name, array $args = array() ): array {
		return array( 'key' => 'delete' ) + self::action( __( 'Delete', 'rooster-lms' ), $action, $id, $args, self::delete_question( $name ), true );
	}

	public static function trash( string $action, int $id, array $args = array() ): array {
		return array( 'key' => 'trash' ) + self::action( __( 'Trash', 'rooster-lms' ), $action, $id, $args, '', true );
	}

	public static function delete_permanently_link( string $url ): array {
		return self::link( __( 'Delete permanently…', 'rooster-lms' ), $url, true, 'delete' );
	}

	public static function delete_question( string $name ): string {
		if ( '' === $name ) {
			return __( 'Delete this item? This cannot be undone.', 'rooster-lms' );
		}
		/* translators: %s: the name of the item. */
		return sprintf( __( 'Delete “%s”? This cannot be undone.', 'rooster-lms' ), $name );
	}

	private static function key_of( string $action ): string {
		$pos = strrpos( $action, '_' );
		return false === $pos ? $action : substr( $action, $pos + 1 );
	}
}
