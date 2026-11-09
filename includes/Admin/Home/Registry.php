<?php

namespace RoosterLMS\Admin\Home;

use RoosterLMS\Admin\AdminMenuSections;
use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\GradingPage;
use RoosterLMS\UI\Admin\Records;

defined( 'ABSPATH' ) || exit;

final class Registry {

	public const FREE = 'rooster-lms';

	public const PRO = 'rooster-lms-pro';

	public const LTI = 'rooster-lti';

	public const PRO_ANCHOR = 'rooster-lms-pro-adds';

	public const MAX = 1000;

	public const CREATE = 'create';

	public const CREATE_GROUPS = array( 'material', 'catalogue', 'live', 'structure', 'enrolment', 'sales', 'persons', 'assessment', 'packages', 'messages' );

	public const STACKS = array(
		self::CREATE => array( array( 'material', 'catalogue', 'live' ), array( 'structure' ), array( 'enrolment', 'sales', 'persons' ), array( 'assessment', 'packages', 'messages' ) ),
		'content'    => array( array( 'material' ), array( 'catalogue' ), array( 'live' ) ),
		'assessment' => array( array( 'quizzes' ), array( 'grading' ), array( 'results' ), array( 'feedback', 'adaptive' ) ),
		'orgs'       => array( array( 'structure' ), array( 'enrolment' ), array( 'sales', 'persons' ) ),
		'packages'   => array( array( 'scorm', 'xapi' ), array( 'agents' ), array( 'credits' ) ),
		'tools'      => array( array( 'settings' ), array( 'access', 'messages' ), array( 'import' ) ),
	);

	public const PAGE = 'page';

	public const CARD = 'card';

	public const TAB = 'tab';

	public const KINDS = array( self::PAGE, self::CARD, self::TAB );

	private const ADOPT = 'adopt';

	private const KEY_PATTERN = '/^[a-z0-9_]{1,40}$/';

	private const ARG_PATTERN = '/^[a-z_]{1,20}$/';

	private const DOCS_PATTERN = '/^[a-z0-9\/-]{1,80}$/';

	private const TAB_ARG = 'tab';

	private static ?array $entries = null;

	private static array $by_kinds = array();

	private static array $visible = array();

	private static array $adopted = array();

	private static array $problems = array();

	private static ?bool $grading = null;

	private static ?array $docs_map = null;

	public static function groups(): array {
		return array(
			'material'   => _x( 'Courses and lessons', 'menu group', 'rooster-lms' ),
			'catalogue'  => _x( 'Categories and levels', 'menu group', 'rooster-lms' ),
			'live'       => _x( 'Live sessions and events', 'menu group', 'rooster-lms' ),
			'structure'  => _x( 'Organisations and structure', 'menu group', 'rooster-lms' ),
			'enrolment'  => _x( 'Enrolment and admissions', 'menu group', 'rooster-lms' ),
			'sales'      => _x( 'Plans and sales', 'menu group', 'rooster-lms' ),
			'persons'    => _x( 'Persons and committees', 'menu group', 'rooster-lms' ),
			'assessment' => _x( 'Assessment and feedback', 'menu group', 'rooster-lms' ),
			'packages'   => _x( 'Packages and AI', 'menu group', 'rooster-lms' ),
			'messages'   => _x( 'Messages', 'menu group', 'rooster-lms' ),
			'quizzes'    => _x( 'Quizzes and assignments', 'menu group', 'rooster-lms' ),
			'grading'    => _x( 'Grading and corrections', 'menu group', 'rooster-lms' ),
			'results'    => _x( 'Results', 'menu group', 'rooster-lms' ),
			'feedback'   => _x( 'Feedback', 'menu group', 'rooster-lms' ),
			'adaptive'   => _x( 'Adaptive learning', 'menu group', 'rooster-lms' ),
			'scorm'      => _x( 'SCORM and cmi5', 'menu group', 'rooster-lms' ),
			'xapi'       => _x( 'xAPI', 'menu group', 'rooster-lms' ),
			'agents'     => _x( 'AI agents (LTI)', 'menu group', 'rooster-lms' ),
			'credits'    => _x( 'Credits', 'menu group', 'rooster-lms' ),
			'settings'   => _x( 'General', 'menu group', 'rooster-lms' ),
			'access'     => _x( 'Access and security', 'menu group', 'rooster-lms' ),
			'import'     => _x( 'Import', 'menu group', 'rooster-lms' ),
		);
	}

	public static function group_keys( string $section ): array {
		return isset( self::STACKS[ $section ] ) ? array_merge( ...self::STACKS[ $section ] ) : array();
	}

	public static function last_group( string $section ): string {
		$keys = self::group_keys( $section );
		return array() === $keys ? '' : (string) end( $keys );
	}

	private static bool $building = false;

	public static function building(): bool {
		return self::$building;
	}

	public static function entries( array $kinds = array( self::PAGE ) ): array {
		$kinds = self::kinds( $kinds );
		$memo  = implode( ',', $kinds );
		if ( isset( self::$by_kinds[ $memo ] ) ) {
			return self::$by_kinds[ $memo ];
		}
		$out = array();
		foreach ( self::all() as $id => $entry ) {
			if ( in_array( $entry['kind'], $kinds, true ) ) {
				$out[ $id ] = $entry;
			}
		}
		self::$by_kinds[ $memo ] = $out;
		return $out;
	}

	public static function get( string $id ): ?array {
		return self::all()[ $id ] ?? null;
	}

	public static function card_id( string $page, string $card ): string {
		self::all();
		return self::$adopted[ self::CARD ][ self::slot( $page, '', $card ) ] ?? self::row_id( 'c', $page, $card );
	}

	public static function tab_id( string $page, string $tab, string $parent_tab = '' ): string {
		$entry = self::tab_entry( $page, $parent_tab, $tab, self::all() );
		return null !== $entry ? (string) $entry['id'] : '';
	}

	public static function card_dom_id( string $page, string $card ): string {
		$entry = self::get( self::card_id( $page, $card ) );
		if ( null !== $entry && '' !== (string) $entry['anchor'] && in_array( $entry['kind'], array( self::CARD, self::PAGE ), true ) ) {
			return (string) $entry['anchor'];
		}
		return self::default_dom_id( $page, $card );
	}

	public static function default_dom_id( string $page, string $card ): string {
		return 'rooster-lms-card-' . self::dashed( $page ) . '-' . self::dashed( $card );
	}

	public static function dashed( string $key ): string {
		return str_replace( '_', '-', $key );
	}

	public static function row_id( string $prefix, string $page, string $key ): string {
		$id = $prefix . '_' . $page . '_' . $key;
		return strlen( $id ) > 40 ? substr( $id, 0, 33 ) . '_' . substr( md5( $id ), 0, 6 ) : $id;
	}

	public static function rows_dir( string $dir ): array {
		$files = is_dir( $dir ) ? glob( rtrim( $dir, '/\\' ) . '/*.php' ) : array();
		if ( ! is_array( $files ) ) {
			return array();
		}
		sort( $files, SORT_STRING );
		$out = array();
		foreach ( $files as $file ) {
			$name = basename( $file, '.php' );
			if ( 1 !== preg_match( self::KEY_PATTERN, $name ) ) {
				self::$problems[ 'file:' . $name ] = 'bad file name';
				continue;
			}
			$rows = self::load_rows( $file );
			if ( ! is_array( $rows ) ) {
				self::$problems[ 'file:' . $name ] = 'the file returns no array';
				continue;
			}
			$out[ $name ] = $rows;
		}
		return $out;
	}

	public static function expand( array $data, array $pages, string $plugin ): array {
		foreach ( $pages as $page => $rows ) {
			$page = (string) $page;
			if ( 1 !== preg_match( self::KEY_PATTERN, $page ) || ! is_array( $rows ) ) {
				self::$problems[ 'file:' . $page ] = 'bad file name';
				continue;
			}
			foreach ( array(
				'tabs'  => self::TAB,
				'cards' => self::CARD,
			) as $group => $kind ) {
				foreach ( is_array( $rows[ $group ] ?? null ) ? $rows[ $group ] : array() as $name => $row ) {
					$entry = self::expand_row( $page, (string) $name, $kind, $row, $plugin );
					if ( null === $entry ) {
						continue;
					}
					if ( array_key_exists( $entry[0], $data ) ) {
						self::$problems[ $entry[0] ] = 'duplicate id';
						continue;
					}
					$data[ $entry[0] ] = $entry[1];
				}
			}
		}
		return $data;
	}

	public static function problems(): array {
		self::all();
		return self::$problems;
	}

	public static function adoptions( string $kind, string $page ): array {
		self::all();
		$out = array();
		foreach ( self::$adopted[ $kind ] ?? array() as $slot => $id ) {
			list( $slot_page, $parent_tab, $key ) = explode( '|', $slot );
			if ( $slot_page === $page ) {
				$out[ ( '' !== $parent_tab ? $parent_tab . '.' : '' ) . $key ] = $id;
			}
		}
		return $out;
	}

	public static function by_group( string $section, array $entries ): array {
		$keys = self::group_keys( $section );
		if ( array() === $keys ) {
			return array();
		}
		$out = array_fill_keys( $keys, array() );
		foreach ( $entries as $entry ) {
			if ( $section === (string) $entry['section'] && isset( $out[ (string) $entry['group'] ] ) ) {
				$out[ (string) $entry['group'] ][] = $entry;
			}
		}
		return array_filter( $out );
	}

	public static function stacks( string $section, array $entries ): array {
		$by  = self::by_group( $section, $entries );
		$out = array();
		foreach ( self::STACKS[ $section ] ?? array() as $column ) {
			$stack = array();
			foreach ( $column as $group ) {
				if ( isset( $by[ $group ] ) ) {
					$stack[ $group ] = $by[ $group ];
				}
			}
			if ( array() !== $stack ) {
				$out[] = $stack;
			}
		}
		return $out;
	}

	public static function menu_slug( array $entry ): string {
		$slug = (string) $entry['slug'];
		if ( 1 !== preg_match( '/^[a-z0-9_-]+\.php(\?|$)/i', $slug ) ) {
			$slug = AdminModule::PARENT . '&amp;page=' . $slug;
		}
		foreach ( (array) $entry['args'] as $name => $value ) {
			$slug .= ( str_contains( $slug, '?' ) ? '&amp;' : '?' ) . $name . '=' . $value;
		}
		return $slug;
	}

	public static function any_create(): bool {
		foreach ( self::entries() as $entry ) {
			if ( self::CREATE === $entry['section'] && self::plugin_active( (string) $entry['plugin'] ) && self::can( $entry ) ) {
				return true;
			}
		}
		return false;
	}

	public static function plugin_active( string $plugin ): bool {
		return match ( $plugin ) {
			self::PRO => class_exists( '\RoosterLMSPro\Admin\AdminModule' ),
			self::LTI => class_exists( '\RoosterLTI\Admin\AdminModule' ),
			default => true,
		};
	}

	public static function lti_under_us(): bool {
		$class = '\RoosterLTI\Admin\AdminModule';
		return class_exists( $class ) && is_callable( array( $class, 'under_rooster_lms' ) ) && (bool) call_user_func( array( $class, 'under_rooster_lms' ) );
	}

	public static function can( array $entry ): bool {
		foreach ( (array) $entry['caps'] as $spec ) {
			if ( ! self::can_spec( (string) $spec ) ) {
				return false;
			}
		}
		return true;
	}

	private static function can_spec( string $spec ): bool {
		if ( str_contains( $spec, '|' ) ) {
			foreach ( explode( '|', $spec ) as $one ) {
				if ( '' !== $one && self::can_spec( $one ) ) {
					return true;
				}
			}
			return false;
		}
		if ( 'grading' === $spec ) {
			if ( null === self::$grading ) {
				self::$grading = did_action( 'admin_menu' ) && function_exists( 'get_plugin_page_hookname' )
					? isset( $GLOBALS['_registered_pages'][ get_plugin_page_hookname( AdminModule::GRADING_SLUG, AdminModule::PARENT ) ] )
					: is_user_logged_in() && GradingPage::visible();
			}
			return self::$grading;
		}
		$parts = explode( ':', $spec );
		if ( 3 === count( $parts ) && 'post_type' === $parts[0] ) {
			$object = get_post_type_object( $parts[1] );
			$cap    = null !== $object && $object->show_ui ? (string) ( $object->cap->{$parts[2]} ?? '' ) : '';
			return '' !== $cap && current_user_can( $cap ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the post type's own capability.
		}
		if ( 3 === count( $parts ) && 'taxonomy' === $parts[0] ) {
			$object = get_taxonomy( $parts[1] );
			$cap    = false !== $object && $object->show_ui ? (string) ( $object->cap->{$parts[2]} ?? '' ) : '';
			return '' !== $cap && current_user_can( $cap ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the taxonomy's own capability.
		}
		return current_user_can( $spec ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- a capability named by the registry.
	}

	public static function page_url( array $entry ): string {
		$slug = str_replace( '&amp;', '&', (string) $entry['slug'] );
		if ( 1 === preg_match( '/^[a-z0-9_-]+\.php(\?|$)/i', $slug ) ) {
			$url = array() !== (array) $entry['args'] ? \RoosterLMS\Admin\View::url( add_query_arg( (array) $entry['args'], admin_url( $slug ) ) ) : admin_url( $slug );
		} elseif ( self::LTI === $entry['plugin'] && ! self::lti_under_us() ) {
			$url = \RoosterLMS\Admin\View::link( add_query_arg( array_merge( array( 'page' => $slug ), (array) $entry['args'] ), admin_url( 'admin.php' ) ) );
		} else {
			$url = AdminModule::page_url( $slug, (array) $entry['args'] );
		}
		return $url . ( '' !== $entry['anchor'] ? '#' . $entry['anchor'] : '' );
	}

	public static function visible( array $kinds = array( self::PAGE ) ): array {
		$kinds = self::kinds( $kinds );
		$memo = doing_action( 'admin_menu' ) ? '' : get_current_user_id() . '|' . ( did_action( 'admin_menu' ) ? 1 : 0 ) . '|' . implode( ',', $kinds );
		if ( '' !== $memo && isset( self::$visible[ $memo ] ) ) {
			return self::$visible[ $memo ];
		}
		$out = array();
		foreach ( self::entries( $kinds ) as $id => $entry ) {
			if ( ! $entry['listed'] ) {
				continue;
			}
			$available = self::plugin_active( (string) $entry['plugin'] );
			if ( $available && ( ! self::can( $entry ) || ! self::registered( $entry ) ) ) {
				continue;
			}
			if ( self::PAGE !== $entry['kind'] && ( ! $available || ! $entry['pin'] ) ) {
				continue;
			}
			if ( ! $available && self::CREATE === $entry['section'] && ! current_user_can( 'activate_plugins' ) ) {
				continue;
			}
			$entry['available'] = $available;
			$entry['pro']       = 'pro' === $entry['tier'];
			$entry['addon']     = 'addon' === $entry['tier'];
			$entry['url']       = $available ? self::page_url( $entry ) : HomePage::url() . '#' . self::PRO_ANCHOR;
			$out[ $id ]         = $entry;
		}
		if ( '' !== $memo ) {
			self::$visible[ $memo ] = $out;
		}
		return $out;
	}

	public static function registered( array $entry ): bool {
		$slug = (string) $entry['slug'];
		if ( ! did_action( 'admin_menu' ) || ! function_exists( 'get_plugin_page_hookname' ) || 1 === preg_match( '/^[a-z0-9_-]+\.php(\?|$)/i', $slug ) ) {
			return true;
		}
		$parent = self::LTI === $entry['plugin'] && ! self::lti_under_us() ? 'rooster-lti-tools' : AdminModule::PARENT;
		$hook   = get_plugin_page_hookname( $slug, 'rooster-lti-tools' === $slug && 'rooster-lti-tools' === $parent ? '' : $parent );
		return isset( $GLOBALS['_registered_pages'][ $hook ] ) || ( in_array( $slug, Chrome::HIDDEN_PAGES, true ) && isset( $GLOBALS['_registered_pages'][ get_plugin_page_hookname( $slug, '' ) ] ) );
	}

	public static function any_available(): bool {
		foreach ( self::entries() as $entry ) {
			if ( self::plugin_active( (string) $entry['plugin'] ) && 'grading' !== $entry['caps'][0] && self::can( $entry ) ) {
				return true;
			}
		}
		return false;
	}

	public static function by_section( array $visible ): array {
		$out = array_fill_keys( AdminMenuSections::KEYS, array() );
		foreach ( $visible as $entry ) {
			$out[ (string) $entry['section'] ][] = $entry;
		}
		return array_filter( $out );
	}

	public static function page_count( array $entries ): int {
		return count( array_unique( array_map( static fn( array $e ): string => (string) $e['slug'], $entries ) ) );
	}

	public static function forget(): void {
		self::$entries  = null;
		self::$by_kinds = array();
		self::$visible  = array();
		self::$adopted  = array();
		self::$problems = array();
		self::$grading  = null;
		self::$docs_map = null;
		AdminMenuSections::forget();
		if ( class_exists( '\Rooster\Admin\Library', false ) ) {
			\Rooster\Admin\Library::rebuild();
		}
	}

	private static function all(): array {
		if ( null !== self::$entries ) {
			return self::$entries;
		}
		self::$entries  = array();
		self::$building = true;
		$data           = require __DIR__ . '/data/capabilities.php';
		$create         = require __DIR__ . '/data/create.php';
		$data           = array_merge( is_array( $data ) ? $data : array(), is_array( $create ) ? $create : array() );
		$data           = self::expand( $data, self::rows_dir( __DIR__ . '/data/cards' ), self::FREE );
		$data  = apply_filters( 'rooster_lms_capabilities', $data );
		$parts = array(
			self::PAGE  => array(),
			self::ADOPT => array(),
			self::TAB   => array(),
			self::CARD  => array(),
		);
		foreach ( is_array( $data ) ? $data : array() as $id => $entry ) {
			$kind = is_array( $entry ) ? (string) ( $entry['kind'] ?? self::PAGE ) : self::PAGE;
			if ( ! is_string( $id ) || ! isset( $parts[ $kind ] ) ) {
				self::$problems[ (string) $id ] = is_string( $id ) ? 'unknown kind' : 'bad id';
				continue;
			}
			$parts[ $kind ][ $id ] = $entry;
		}
		$out = array();
		foreach ( $parts[ self::PAGE ] as $id => $entry ) {
			$page = self::page_entry( (string) $id, $entry, count( $out ) );
			if ( null !== $page ) {
				$out[ (string) $id ] = $page;
			}
		}
		$out = self::mains( self::order( $out ) );
		foreach ( $parts[ self::ADOPT ] as $id => $entry ) {
			self::adopt( (string) $id, $entry, $out );
		}
		$tabs = array_merge(
			array_filter( $parts[ self::TAB ], static fn( array $e ): bool => '' === (string) ( $e['parent'] ?? '' ) ),
			array_filter( $parts[ self::TAB ], static fn( array $e ): bool => '' !== (string) ( $e['parent'] ?? '' ) )
		);
		$doms = array();
		foreach ( array( $tabs, $parts[ self::CARD ] ) as $rows ) {
			foreach ( $rows as $id => $entry ) {
				$id = (string) $id;
				if ( count( $out ) >= self::MAX ) {
					self::$problems[ $id ] = 'beyond MAX';
					continue;
				}
				$row = self::row_entry( $id, $entry, $out, $doms );
				if ( null !== $row ) {
					$out[ $id ] = $row;
					if ( self::CARD === $row['kind'] ) {
						$doms[ $row['page'] . '|' . $row['anchor'] ] = true;
					}
				}
			}
		}
		self::$entries  = $out;
		self::$building = false;
		self::$by_kinds = array();
		self::$visible  = array();
		AdminMenuSections::forget();
		return $out;
	}

	private static function order( array $pages ): array {
		$blocks = array();
		foreach ( $pages as $id => $entry ) {
			if ( isset( self::STACKS[ $entry['section'] ] ) ) {
				$blocks[ $entry['section'] ][ $entry['group'] ][] = $id;
			}
		}
		$ordered = array();
		foreach ( $pages as $id => $entry ) {
			$section = (string) $entry['section'];
			if ( ! isset( $blocks[ $section ] ) ) {
				if ( ! isset( self::STACKS[ $section ] ) ) {
					$ordered[ $id ] = $entry;
				}
				continue;
			}
			foreach ( self::group_keys( $section ) as $group ) {
				foreach ( $blocks[ $section ][ $group ] ?? array() as $member ) {
					$ordered[ $member ] = $pages[ $member ];
				}
			}
			unset( $blocks[ $section ] );
		}
		$tail = array();
		foreach ( $pages as $id => $entry ) {
			$after = (string) $entry['after'];
			if ( '' === $after ) {
				continue;
			}
			$anchor = $ordered[ $after ] ?? null;
			$valid  = null !== $anchor && $after !== $id && $anchor['section'] === $entry['section'] && $anchor['group'] === $entry['group'];
			if ( ! $valid ) {
				self::$problems[ $id ] = 'unknown after';
			}
			$moved = $ordered[ $id ];
			unset( $ordered[ $id ] );
			$behind = $after;
			if ( $valid && isset( $tail[ $after ], $ordered[ $tail[ $after ] ] ) ) {
				$behind = $tail[ $after ];
			}
			$ordered = self::insert( $ordered, $id, $moved, $valid ? $behind : self::last_of( $ordered, $entry ) );
			if ( $valid ) {
				$tail[ $after ] = $id;
			}
		}
		return $ordered;
	}

	private static function last_of( array $ordered, array $entry ): string {
		$last = '';
		foreach ( $ordered as $id => $other ) {
			if ( $other['section'] === $entry['section'] && $other['group'] === $entry['group'] ) {
				$last = (string) $id;
			}
		}
		return $last;
	}

	private static function insert( array $ordered, string $id, array $entry, string $behind ): array {
		if ( '' === $behind || ! isset( $ordered[ $behind ] ) ) {
			$ordered[ $id ] = $entry;
			return $ordered;
		}
		$out = array();
		foreach ( $ordered as $other_id => $other ) {
			$out[ $other_id ] = $other;
			if ( $other_id === $behind ) {
				$out[ $id ] = $entry;
			}
		}
		return $out;
	}

	private static function load_rows( string $file ) {
		return require $file;
	}

	private static function expand_row( string $page, string $name, string $kind, $row, string $plugin ): ?array {
		$parent = '';
		$key    = $name;
		if ( self::TAB === $kind && str_contains( $name, '.' ) ) {
			list( $parent, $key ) = explode( '.', $name, 2 );
		}
		if ( 1 !== preg_match( self::KEY_PATTERN, $key ) || ( '' !== $parent && 1 !== preg_match( self::KEY_PATTERN, $parent ) ) || ! is_array( $row ) ) {
			self::$problems[ $page . '.' . $name ] = 'bad key';
			return null;
		}
		$prefix = self::TAB === $kind ? 't' : 'c';
		$tail   = ( '' !== $parent ? $parent . '_' : '' ) . $key;
		$base   = array(
			'kind'   => $kind,
			'page'   => $page,
			'key'    => $key,
			'parent' => $parent,
			'plugin' => $plugin,
		);
		if ( ! array_key_exists( 'use', $row ) ) {
			return array( self::row_id( $prefix, $page, $tail ), array_merge( $row, $base ) );
		}
		if ( 1 !== count( $row ) || ! is_string( $row['use'] ) ) {
			self::$problems[ $page . '.' . $name ] = '"use" combined with other keys';
			return null;
		}
		$base['kind'] = self::ADOPT;
		$base['of']   = $kind;
		$base['use']  = $row['use'];
		return array( 'a_' . $prefix . '_' . $page . '_' . $tail, $base );
	}

	private static function page_entry( string $id, $entry, int $count ): ?array {
		if ( $count >= self::MAX || 1 !== preg_match( self::KEY_PATTERN, $id ) || ! is_array( $entry ) || str_starts_with( $id, 'c_' ) || str_starts_with( $id, 't_' ) ) {
			self::$problems[ $id ] = $count >= self::MAX ? 'beyond MAX' : ( is_array( $entry ) && 1 === preg_match( self::KEY_PATTERN, $id ) ? 'reserved prefix on a page entry' : 'bad id' );
			return null;
		}
		$slug    = is_string( $entry['slug'] ?? null ) ? $entry['slug'] : '';
		$section = is_string( $entry['section'] ?? null ) ? $entry['section'] : '';
		$title   = is_string( $entry['title'] ?? null ) ? $entry['title'] : '';
		$group   = isset( self::STACKS[ $section ] ) && is_string( $entry['group'] ?? null ) ? $entry['group'] : '';
		$caps    = self::caps( $entry['cap'] ?? array() );
		if ( '' === $slug || '' === $title || ! in_array( $section, AdminMenuSections::KEYS, true ) || ( self::CREATE === $section && ! in_array( $group, self::CREATE_GROUPS, true ) ) || array() === $caps ) {
			self::$problems[ $id ] = 'missing slug, title, section, create group or capability';
			return null;
		}
		if ( isset( self::STACKS[ $section ] ) && ! in_array( $group, self::group_keys( $section ), true ) ) {
			self::$problems[ $id ] = 'no menu group';
			$group                 = self::last_group( $section );
		}
		$after = is_string( $entry['after'] ?? null ) && 1 === preg_match( self::KEY_PATTERN, $entry['after'] ) ? $entry['after'] : '';
		return array(
			'id'        => $id,
			'title'     => $title,
			'desc'      => is_string( $entry['desc'] ?? null ) ? $entry['desc'] : '',
			'slug'      => $slug,
			'args'      => self::args( $entry['args'] ?? array() ),
			'anchor'    => is_string( $entry['anchor'] ?? null ) ? sanitize_html_class( $entry['anchor'] ) : '',
			'current'   => self::CREATE !== $section && false !== ( $entry['current'] ?? true ),
			'caps'      => $caps,
			'tier'      => in_array( $entry['tier'] ?? '', array( 'pro', 'addon' ), true ) ? (string) $entry['tier'] : 'free',
			'plugin'    => self::plugin_of( $entry ),
			'section'   => $section,
			'audiences' => self::audiences( $entry['audiences'] ?? array() ),
			'keywords'  => is_string( $entry['keywords'] ?? null ) ? $entry['keywords'] : '',
			'icon'      => self::icon( $entry['icon'] ?? '' ),
			'group'     => $group,
			'after'     => $after,
			'menu'      => ! empty( $entry['menu'] ) && array() !== self::args( $entry['args'] ?? array() ),
			'kind'      => self::PAGE,
			'page'      => '',
			'key'       => '',
			'parent'    => '',
			'tab'       => '',
			'arg'       => '',
			'record'    => '',
			'optional'  => false,
			'pin'       => true,
			'listed'    => false !== ( $entry['listed'] ?? true ),
			'docs'      => self::docs_for( $id, $entry['docs'] ?? '', array() ),
			'context'   => '',
			'side'      => self::CREATE === $section || ! array_key_exists( 'side', $entry ) || ( false !== $entry['side'] && ! is_string( $entry['side'] ) ),
			'main'      => self::CREATE !== $section && is_string( $entry['side'] ?? null ) ? $entry['side'] : '',
		);
	}

	private static function mains( array $pages ): array {
		$last = array();
		foreach ( $pages as $id => $entry ) {
			$section = (string) $entry['section'];
			if ( $entry['side'] ) {
				if ( $entry['listed'] ) {
					$last[ $section ] = (string) $id;
				}
				continue;
			}
			$named = (string) $entry['main'];
			$main  = $pages[ $named ] ?? null;
			if ( null !== $main && $main['side'] && $main['listed'] && self::CREATE !== $main['section'] ) {
				continue;
			}
			if ( '' !== $named ) {
				self::$problems[ (string) $id ] = 'unknown side';
			}
			if ( isset( $last[ $section ] ) ) {
				$pages[ $id ]['main'] = $last[ $section ];
				continue;
			}
			self::$problems[ (string) $id ] = 'no main page';
			$pages[ $id ]['side']           = true;
			$pages[ $id ]['main']           = '';
		}
		return $pages;
	}

	private static function adopt( string $id, $entry, array $out ): void {
		$entry = is_array( $entry ) ? $entry : array();
		$page  = (string) ( $entry['page'] ?? '' );
		$use   = (string) ( $entry['use'] ?? '' );
		$of    = self::TAB === ( $entry['of'] ?? '' ) ? self::TAB : self::CARD;
		$slot  = self::slot( $page, self::TAB === $of ? (string) ( $entry['parent'] ?? '' ) : '', (string) ( $entry['key'] ?? '' ) );
		if ( ! isset( $out[ $page ] ) ) {
			self::$problems[ $id ] = 'unknown page';
		} elseif ( ! isset( $out[ $use ] ) ) {
			self::$problems[ $id ] = '"use" names an unknown entry';
		} elseif ( isset( self::$adopted[ $of ][ $slot ] ) ) {
			self::$problems[ $id ] = 'duplicate id';
		} else {
			self::$adopted[ $of ][ $slot ] = $use;
		}
	}

	private static function row_entry( string $id, $entry, array $out, array $doms ): ?array {
		$entry  = is_array( $entry ) ? $entry : array();
		$reason = self::row_problem( $id, $entry, $out );
		if ( '' !== $reason ) {
			self::$problems[ $id ] = $reason;
			return null;
		}
		$kind   = (string) $entry['kind'];
		$page   = (string) $entry['page'];
		$key    = (string) $entry['key'];
		$parent = self::TAB === $kind ? (string) ( $entry['parent'] ?? '' ) : '';
		$host   = $out[ $page ];
		$plugin = self::plugin_of( $entry );
		$record = '';
		$arg    = '';
		$tab    = '';
		$anchor = '';
		$base   = null;
		$in     = null;
		if ( self::TAB === $kind ) {
			$arg    = (string) ( $entry['arg'] ?? self::TAB_ARG );
			$base   = '' !== $parent ? self::tab_entry( $page, '', $parent, $out ) : null;
			$record = (string) ( $entry['record'] ?? ( null !== $base ? $base['record'] : '' ) );
			$args   = array_merge( (array) ( null !== $base ? $base['args'] : $host['args'] ), array( $arg => $key ) );
			if ( '' !== $record ) {
				$args[ Records::LAST_ARG ] = Records::LAST;
			}
		} else {
			$tab = (string) ( $entry['tab'] ?? '' );
			if ( '' !== $tab ) {
				list( $tab_parent, $tab_key ) = self::split_tab( $tab );
				$in                           = self::tab_entry( $page, $tab_parent, $tab_key, $out );
				$record                       = null !== $in ? (string) $in['record'] : '';
			}
			$args   = array_merge( (array) ( null !== $in ? $in['args'] : $host['args'] ), self::args( $entry['args'] ?? array() ) );
			$anchor = is_string( $entry['anchor'] ?? null ) ? sanitize_html_class( $entry['anchor'] ) : '';
			$anchor = '' !== $anchor ? $anchor : self::default_dom_id( $page, $key );
			if ( isset( $doms[ $page . '|' . $anchor ] ) ) {
				self::$problems[ $id ] = 'duplicate card DOM id on the page';
				return null;
			}
		}
		$within = self::TAB === $kind ? $base : $in;
		$caps   = array_key_exists( 'cap', $entry ) ? self::caps( $entry['cap'] ) : (array) ( null !== $within ? $within['caps'] : $host['caps'] );
		if ( array() === $caps ) {
			self::$problems[ $id ] = 'missing capability';
			return null;
		}
		if ( in_array( $entry['tier'] ?? '', array( 'free', 'pro', 'addon' ), true ) ) {
			$tier = (string) $entry['tier'];
		} elseif ( $plugin === $host['plugin'] ) {
			$tier = (string) $host['tier'];
		} else {
			$tier = self::PRO === $plugin ? 'pro' : ( self::LTI === $plugin ? 'addon' : 'free' );
		}
		$audiences = array_key_exists( 'audiences', $entry ) ? self::audiences( $entry['audiences'] ) : array();
		$icon      = self::icon( $entry['icon'] ?? '' );
		return array(
			'id'        => $id,
			'title'     => (string) $entry['title'],
			'desc'      => (string) $entry['desc'],
			'slug'      => (string) $host['slug'],
			'args'      => $args,
			'anchor'    => $anchor,
			'current'   => false,
			'caps'      => $caps,
			'tier'      => $tier,
			'plugin'    => $plugin,
			'section'   => (string) $host['section'],
			'audiences' => array() !== $audiences ? $audiences : (array) $host['audiences'],
			'keywords'  => is_string( $entry['keywords'] ?? null ) ? $entry['keywords'] : '',
			'icon'      => '' !== $icon ? $icon : (string) $host['icon'],
			'group'     => '',
			'after'     => '',
			'menu'      => false,
			'kind'      => $kind,
			'page'      => $page,
			'key'       => $key,
			'parent'    => $parent,
			'tab'       => $tab,
			'arg'       => $arg,
			'record'    => $record,
			'optional'  => ! empty( $entry['optional'] ),
			'pin'       => false !== ( $entry['pin'] ?? true ),
			'listed'    => (bool) $host['listed'] && false !== ( $entry['listed'] ?? true ),
			'docs'      => self::docs_for( $id, $entry['docs'] ?? '', array( $within, $host ) ),
			'context'   => (string) $host['title'],
			'side'      => true,
			'main'      => '',
		);
	}

	private static function row_problem( string $id, array $entry, array $out ): string {
		$kind   = (string) ( $entry['kind'] ?? '' );
		$page   = (string) ( $entry['page'] ?? '' );
		$key    = (string) ( $entry['key'] ?? '' );
		$parent = self::TAB === $kind ? (string) ( $entry['parent'] ?? '' ) : '';
		if ( 1 !== preg_match( self::KEY_PATTERN, $page ) || 1 !== preg_match( self::KEY_PATTERN, $key ) || ( '' !== $parent && 1 !== preg_match( self::KEY_PATTERN, $parent ) ) || self::row_id( self::TAB === $kind ? 't' : 'c', $page, ( '' !== $parent ? $parent . '_' : '' ) . $key ) !== $id ) {
			return 'bad id or key';
		}
		if ( ! isset( $out[ $page ] ) ) {
			return 'unknown page';
		}
		if ( self::PAGE !== $out[ $page ]['kind'] ) {
			return 'parent not a page or create entry';
		}
		if ( ! is_string( $entry['title'] ?? null ) || '' === $entry['title'] || ! is_string( $entry['desc'] ?? null ) || '' === $entry['desc'] ) {
			return 'missing title or desc';
		}
		if ( isset( self::$adopted[ $kind ][ self::slot( $page, $parent, $key ) ] ) ) {
			return 'duplicate id';
		}
		if ( self::CARD === $kind ) {
			$tab = (string) ( $entry['tab'] ?? '' );
			if ( '' === $tab ) {
				return '';
			}
			list( $tab_parent, $tab_key ) = self::split_tab( $tab );
			return null === self::tab_entry( $page, $tab_parent, $tab_key, $out ) ? '"tab" names no declared or adopted tab' : '';
		}
		if ( '' !== $parent && null === self::tab_entry( $page, '', $parent, $out ) ) {
			return 'second-level row without its parent';
		}
		if ( 1 !== preg_match( self::ARG_PATTERN, (string) ( $entry['arg'] ?? self::TAB_ARG ) ) || ( isset( $entry['record'] ) && 1 !== preg_match( self::ARG_PATTERN, (string) $entry['record'] ) ) ) {
			return 'bad key';
		}
		return '';
	}

	private static function split_tab( string $tab ): array {
		if ( ! str_contains( $tab, '.' ) ) {
			return array( '', $tab );
		}
		list( $parent, $key ) = explode( '.', $tab, 2 );
		return array( $parent, $key );
	}

	private static function tab_entry( string $page, string $parent_tab, string $key, array $entries ): ?array {
		$adopted = self::$adopted[ self::TAB ][ self::slot( $page, $parent_tab, $key ) ] ?? '';
		if ( '' !== $adopted ) {
			return $entries[ $adopted ] ?? null;
		}
		$id = self::row_id( 't', $page, ( '' !== $parent_tab ? $parent_tab . '_' : '' ) . $key );
		return isset( $entries[ $id ] ) && self::TAB === $entries[ $id ]['kind'] ? $entries[ $id ] : null;
	}

	private static function slot( string $page, string $parent_tab, string $key ): string {
		return $page . '|' . $parent_tab . '|' . $key;
	}

	private static function kinds( array $kinds ): array {
		$out = array_values( array_intersect( self::KINDS, $kinds ) );
		return array() === $out ? array( self::PAGE ) : $out;
	}

	private static function plugin_of( array $entry ): string {
		return in_array( $entry['plugin'] ?? '', array( self::FREE, self::PRO, self::LTI ), true ) ? (string) $entry['plugin'] : self::FREE;
	}

	private static function caps( $caps ): array {
		return array_values( array_filter( array_map( 'strval', (array) $caps ) ) );
	}

	private static function args( $raw ): array {
		$args = array();
		foreach ( (array) $raw as $name => $value ) {
			if ( is_string( $name ) && 1 === preg_match( '/^[a-z_]+$/', $name ) && is_scalar( $value ) ) {
				$args[ $name ] = (string) $value;
			}
		}
		return $args;
	}

	private static function audiences( $raw ): array {
		return array_values( array_intersect( array_keys( Personas::all() ), array_map( 'strval', (array) $raw ) ) );
	}

	private static function icon( $raw ): string {
		return is_string( $raw ) && 1 === preg_match( '/^[a-z0-9_-]{1,60}$/', $raw ) ? $raw : '';
	}

	private static function docs( $raw ): string {
		return is_string( $raw ) && 1 === preg_match( self::DOCS_PATTERN, $raw ) ? $raw : '';
	}

	private static function docs_for( string $id, $raw, array $inherit ): string {
		$own = self::docs( $raw );
		if ( '' !== $own ) {
			return $own;
		}
		$map    = self::docs_map();
		$mapped = self::docs( $map[ $id ] ?? '' );
		if ( '' !== $mapped ) {
			return $mapped;
		}
		foreach ( $inherit as $entry ) {
			if ( null !== $entry && '' !== (string) ( $entry['docs'] ?? '' ) ) {
				return (string) $entry['docs'];
			}
		}
		return '';
	}

	public static function docs_map(): array {
		if ( null === self::$docs_map ) {
			$map            = require __DIR__ . '/data/docs.php';
			self::$docs_map = array();
			foreach ( is_array( $map ) ? $map : array() as $id => $key ) {
				if ( is_string( $id ) && is_string( $key ) ) {
					self::$docs_map[ $id ] = $key;
				}
			}
		}
		return self::$docs_map;
	}
}
