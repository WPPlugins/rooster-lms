<?php

namespace RoosterLMS\UI\Admin;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Home\Registry;
use RoosterLMS\Admin\Request;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class Tabs {

	public const ARG = 'tab';

	public static function strip( string $page, array $tabs, string $active, array $opts = array() ): void {
		echo wp_kses( self::strip_html( $page, $tabs, $active, $opts ), Kses::admin() );
	}

	public static function strip_html( string $page, array $tabs, string $active, array $opts = array() ): string {
		$tabs    = self::normalise( $tabs );
		$arg     = self::arg( $opts );
		$parent  = is_string( $opts['parent'] ?? null ) ? $opts['parent'] : '';
		$current = $active;
		$pinned  = false !== ( $opts['pin'] ?? true );
		if ( isset( $tabs[ $active ] ) && '' !== $tabs[ $active ]['of'] ) {
			$current = $tabs[ $active ]['of'];
			$pinned  = false;
		}
		$prefix = 'rooster-lms-tab-' . Registry::dashed( $page ) . ( '' !== $parent ? '-' . Registry::dashed( $parent ) : '' ) . '-';
		$label  = is_string( $opts['label'] ?? null ) && '' !== $opts['label'] ? $opts['label'] : self::page_title( $page );
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			$items = array();
			$drawn = false;
			foreach ( $tabs as $key => $tab ) {
				if ( '' !== $tab['of'] ) {
					continue;
				}
				$drawn   = $drawn || $key === $active;
				$items[] = array(
					'id'    => (string) $key,
					'label' => $tab['label'],
					'url'   => self::link( $page, (string) $key, $tab, $opts ),
					'count' => $tab['count'],
					'end'   => 'right' === $tab['align'],
					'attrs' => array(
						'id'          => $prefix . Registry::dashed( (string) $key ),
						'data-rl-tab' => (string) $key,
					),
				);
			}
			if ( $pinned && $drawn && false !== $tabs[ $active ]['pin'] && class_exists( '\Rooster\Admin\Adapters\RoosterLms' ) ) {
				$id = '' !== $tabs[ $active ]['entry'] ? $tabs[ $active ]['entry'] : Registry::tab_id( $page, $active, $parent );
				if ( '' !== $id ) {
					foreach ( $items as &$item ) {
						if ( $item['id'] === $current ) {
							$item['entry'] = \Rooster\Admin\Adapters\RoosterLms::id_of( $id );
						}
					}
					unset( $item );
				}
			}
			$attrs = array(
				'data-rl-tabs'    => $page,
				'data-rl-tab-arg' => $arg,
			);
			if ( '' !== $parent ) {
				$attrs['data-rl-tab-parent'] = $parent;
			}
			$strip = array(
				'sub'   => '' !== $parent,
				'attrs' => $attrs,
			);
			if ( '' !== $label ) {
				$strip['label'] = $label;
			}
			return \Rooster\Admin\Ui::tabs( $items, $current, $strip );
		}
		$left   = '';
		$right  = '';
		$drawn  = false;
		foreach ( $tabs as $key => $tab ) {
			if ( '' !== $tab['of'] ) {
				continue;
			}
			$is    = $key === $current;
			$drawn = $drawn || $key === $active;
			$link  = '<a class="rooster-lms-tabs__link" id="' . esc_attr( $prefix . Registry::dashed( $key ) ) . '" href="' . esc_url( self::link( $page, $key, $tab, $opts ) ) . '"' . ( $is ? ' aria-current="page"' : '' ) . ' data-rl-tab="' . esc_attr( $key ) . '">'
				. esc_html( $tab['label'] ) . ( null !== $tab['count'] ? '<span class="rooster-lms-tabs__count">' . esc_html( number_format_i18n( $tab['count'] ) ) . '</span>' : '' ) . '</a>';
			if ( 'right' === $tab['align'] ) {
				$right .= '<li class="rooster-lms-tabs__item' . ( '' === $right ? ' is-end' : '' ) . '">' . $link . '</li>';
			} else {
				$left .= '<li class="rooster-lms-tabs__item">' . $link . '</li>';
			}
		}
		$pin = '';
		if ( $pinned && $drawn && false !== $tabs[ $active ]['pin'] ) {
			$id     = '' !== $tabs[ $active ]['entry'] ? $tabs[ $active ]['entry'] : Registry::tab_id( $page, $active, $parent );
			$button = '' !== $id ? Pin::button_html( 'tab', $id, $prefix . Registry::dashed( $active ) ) : '';
			$pin    = '' !== $button ? '<li class="rooster-lms-tabs__pin">' . $button . '</li>' : '';
		}
		return '<nav class="rooster-lms-tabs' . ( '' !== $parent ? ' rooster-lms-tabs--sub' : '' ) . '"' . ( '' !== $label ? ' aria-label="' . esc_attr( $label ) . '"' : '' )
			. ' data-rl-tabs="' . esc_attr( $page ) . '" data-rl-tab-arg="' . esc_attr( $arg ) . '"' . ( '' !== $parent ? ' data-rl-tab-parent="' . esc_attr( $parent ) . '"' : '' ) . '>'
			. '<ul class="rooster-lms-tabs__list">' . $left . $pin . $right . '</ul></nav>';
	}

	public static function current( array $tabs, array $opts = array() ): string {
		$tabs    = self::normalise( $tabs );
		$request = Request::key( self::arg( $opts ) );
		$aliases = is_array( $opts['aliases'] ?? null ) ? $opts['aliases'] : array();
		if ( isset( $aliases[ $request ] ) && is_string( $aliases[ $request ] ) ) {
			$request = $aliases[ $request ];
		}
		if ( '' !== $request && isset( $tabs[ $request ] ) ) {
			return $request;
		}
		$default = is_string( $opts['default'] ?? null ) ? $opts['default'] : '';
		if ( '' !== $default && isset( $tabs[ $default ] ) ) {
			return $default;
		}
		foreach ( $tabs as $key => $tab ) {
			if ( '' === $tab['of'] ) {
				return (string) $key;
			}
		}
		return '';
	}

	public static function url( string $page, string $key, array $opts = array() ): string {
		$args = array_merge( is_array( $opts['base_args'] ?? null ) ? $opts['base_args'] : array(), array( self::arg( $opts ) => $key ) );
		$row  = Registry::get( $page );
		if ( null !== $row && Registry::PAGE === $row['kind'] ) {
			$row['args']   = array_merge( (array) $row['args'], $args );
			$row['anchor'] = '';
			return Registry::page_url( $row );
		}
		return AdminModule::page_url( (string) ( $GLOBALS['plugin_page'] ?? '' ), $args );
	}

	private static function link( string $page, string $key, array $tab, array $opts ): string {
		if ( '' !== $tab['url'] ) {
			return $tab['url'];
		}
		if ( isset( $opts['url'] ) && is_callable( $opts['url'] ) ) {
			return (string) call_user_func( $opts['url'], $key );
		}
		return self::url( $page, $key, $opts );
	}

	private static function normalise( array $tabs ): array {
		$out = array();
		foreach ( $tabs as $key => $tab ) {
			$tab   = is_array( $tab ) ? $tab : array( 'label' => $tab );
			$label = is_scalar( $tab['label'] ?? null ) ? (string) $tab['label'] : '';
			if ( '' === $label ) {
				continue;
			}
			$out[ (string) $key ] = array(
				'label' => $label,
				'count' => isset( $tab['count'] ) && is_numeric( $tab['count'] ) ? (int) $tab['count'] : null,
				'align' => 'right' === ( $tab['align'] ?? '' ) ? 'right' : '',
				'url'   => is_string( $tab['url'] ?? null ) ? $tab['url'] : '',
				'entry' => is_string( $tab['entry'] ?? null ) ? $tab['entry'] : '',
				'pin'   => false !== ( $tab['pin'] ?? true ),
				'of'    => is_string( $tab['of'] ?? null ) ? $tab['of'] : '',
			);
		}
		return $out;
	}

	private static function arg( array $opts ): string {
		return is_string( $opts['arg'] ?? null ) && '' !== $opts['arg'] ? $opts['arg'] : self::ARG;
	}

	private static function page_title( string $page ): string {
		$row = Registry::get( $page );
		if ( null !== $row && Registry::PAGE === $row['kind'] ) {
			return (string) $row['title'];
		}
		return function_exists( 'get_admin_page_title' ) && is_string( $GLOBALS['title'] ?? null ) ? (string) get_admin_page_title() : '';
	}
}
