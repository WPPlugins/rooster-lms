<?php

namespace Rooster\Admin\Adapters;

use Rooster\Admin\Prefs;
use Rooster\Admin\Registry;

defined( 'ABSPATH' ) || exit;

final class RoosterLms {

	public const PRODUCT = 'rooster-lms';

	private const LMS_REGISTRY = '\RoosterLMS\Admin\Home\Registry';
	private const LMS_ICONS    = '\RoosterLMS\Admin\Home\Icons';
	private const LMS_PREFS    = '\RoosterLMS\Admin\Home\Prefs';
	private const LMS_SECTIONS = '\RoosterLMS\Admin\AdminMenuSections';
	private const LMS_CHROME   = '\RoosterLMS\Admin\Home\Chrome';
	private const LMS_ADMIN    = '\RoosterLMS\Admin\AdminModule';

	private const COLOUR = '#8fe03a';

	private const COLOURS = array(
		'create'     => '#1e63ce',
		'content'    => '#75beff',
		'assessment' => '#8fe03a',
		'orgs'       => '#ff4d4d',
		'progress'   => '#ffde00',
		'packages'   => '#b794f6',
		'tools'      => '#a1a1aa',
	);

	private const SLOT_ALIASES = array(
		'course-archive'     => 'course',
		'account'            => 'account_page',
		'org-portal'         => 'portal',
		'register'           => 'registration_form',
		'certificate-verify' => 'certificate_verification',
	);

	public static function present(): bool {
		return defined( 'ROOSTER_LMS_VERSION' ) && class_exists( self::LMS_ICONS ) && defined( self::LMS_ICONS . '::KEYS' );
	}

	public static function registry_present(): bool {
		return self::present() && class_exists( self::LMS_REGISTRY ) && class_exists( self::LMS_SECTIONS ) && class_exists( self::LMS_ADMIN );
	}

	public static function register(): void {
		if ( ! self::present() ) {
			return;
		}
		add_filter( 'rooster/admin/entity_icons', array( self::class, 'entity_icons' ) );
		add_filter( 'rooster/admin/capability', array( self::class, 'capability' ), 10, 2 );
	}

	public static function capability( $can, string $spec ) {
		if ( 'grading' === $spec && self::registry_present() ) {
			return (bool) call_user_func( array( self::LMS_REGISTRY, 'can' ), array( 'caps' => array( 'grading' ) ) );
		}
		return $can;
	}

	public static function entity_icons( array $icons, ?array $keys = null ): array {
		if ( null === $keys ) {
			if ( ! self::present() ) {
				return $icons;
			}
			$keys = (array) constant( self::LMS_ICONS . '::KEYS' );
		}
		foreach ( $keys as $entity => $name ) {
			if ( is_string( $entity ) && is_string( $name ) ) {
				$icons[ 'rooster-lms/' . str_replace( '_', '-', $entity ) ] = $name;
			}
		}
		foreach ( self::SLOT_ALIASES as $slot => $entity ) {
			if ( isset( $keys[ $entity ] ) ) {
				$icons[ 'rooster-lms/' . $slot ] = (string) $keys[ $entity ];
			}
		}
		return $icons;
	}

	public static function id_of( string $old ): string {
		$old = trim( $old );
		return '' === $old || 1 !== preg_match( '/^[a-z0-9_]{1,40}$/', $old ) ? '' : self::PRODUCT . '/' . $old;
	}

	public static function product(): array {
		$lms      = self::LMS_REGISTRY;
		$labels   = (array) call_user_func( array( self::LMS_SECTIONS, 'labels' ) );
		$groups   = (array) call_user_func( array( $lms, 'groups' ) );
		$stacks   = (array) constant( $lms . '::STACKS' );
		$icons    = (array) constant( self::LMS_ICONS . '::SECTIONS' );
		$sections = array();
		foreach ( (array) constant( self::LMS_SECTIONS . '::KEYS' ) as $key ) {
			$key   = (string) $key;
			$named = array();
			foreach ( (array) ( $stacks[ $key ] ?? array() ) as $stack ) {
				foreach ( (array) $stack as $group ) {
					$named[ (string) $group ] = (string) ( $groups[ $group ] ?? $group );
				}
			}
			$sections[ $key ] = array(
				'label'  => (string) ( $labels[ $key ] ?? $key ),
				'colour' => self::COLOURS[ $key ] ?? '#a1a1aa',
				'icon'   => (string) ( $icons[ $key ] ?? 'layout-grid' ),
				'groups' => $named,
				'stacks' => (array) ( $stacks[ $key ] ?? array() ),
			);
		}
		$personas  = include dirname( ( new \ReflectionClass( $lms ) )->getFileName() ) . '/data/personas.php';
		$audiences = array();
		foreach ( is_array( $personas ) ? $personas : array() as $key => $persona ) {
			$audiences[ (string) $key ] = array(
				'label'    => (string) ( $persona['label'] ?? $key ),
				'sentence' => (string) ( $persona['sentence'] ?? '' ),
				'all'      => ! empty( $persona['all'] ),
			);
		}
		$pro   = (bool) call_user_func( array( $lms, 'plugin_active' ), constant( $lms . '::PRO' ) );
		$links = class_exists( self::LMS_CHROME ) ? (array) call_user_func( array( self::LMS_CHROME, 'links' ) ) : array();
		return array(
			'slug'      => self::PRODUCT,
			'name'      => 'Rooster LMS',
			'words'     => array( 'Rooster', 'LMS' ),
			'colour'    => self::COLOUR,
			'version'   => defined( 'ROOSTER_LMS_VERSION' ) ? (string) ROOSTER_LMS_VERSION : '',
			'strapline' => __( 'Courses, live sessions, quizzes, organisations and certificates: the academy on one site.', 'rooster-lms' ),
			'links'     => $links,
			'welcome'   => class_exists( self::LMS_CHROME ) && method_exists( self::LMS_CHROME, 'welcome' ) ? (array) call_user_func( array( self::LMS_CHROME, 'welcome' ) ) : array(),
			'tier'      => array(
				'label'  => $pro ? _x( 'Pro', 'the tier pill', 'rooster-lms' ) : _x( 'Free', 'the tier pill', 'rooster-lms' ),
				'on'     => $pro,
				'detail' => '',
			),
			'home'      => array(
				'parent'     => (string) constant( self::LMS_ADMIN . '::PARENT' ),
				'slug'       => 'rooster-lms-home',
				'capability' => 'read',
			),
			'sections'  => $sections,
			'audiences' => $audiences,
			'screens'   => self::screens(),
		);
	}

	private static function screens(): array {
		$pages = array();
		$ids   = array();
		foreach ( self::rows() as $row ) {
			$slug = str_replace( '&amp;', '&', (string) $row['slug'] );
			if ( 1 === preg_match( '/^[a-z0-9_-]+\.php(\?|$)/i', $slug ) ) {
				$query = array();
				parse_str( (string) wp_parse_url( $slug, PHP_URL_QUERY ), $query );
				$file = (string) wp_parse_url( $slug, PHP_URL_PATH );
				if ( 'edit.php' === $file && is_string( $query['post_type'] ?? null ) ) {
					$ids[ 'edit-' . $query['post_type'] ] = true;
				} elseif ( 'edit-tags.php' === $file && is_string( $query['taxonomy'] ?? null ) ) {
					$ids[ 'edit-' . $query['taxonomy'] ] = true;
				}
			} else {
				$pages[ $slug ] = true;
			}
		}
		return array(
			'pages' => array_keys( $pages ),
			'ids'   => array_keys( $ids ),
		);
	}

	private static function rows(): array {
		if ( ! self::registry_present() ) {
			return array();
		}
		$lms = self::LMS_REGISTRY;
		return (array) call_user_func( array( $lms, 'entries' ), (array) constant( $lms . '::KINDS' ) );
	}

	public static function entries(): array {
		$lms   = self::LMS_REGISTRY;
		$icons = self::LMS_ICONS;
		$out   = array();
		foreach ( self::rows() as $id => $row ) {
			if ( ! self::offered( $row ) ) {
				continue;
			}
			$out[] = self::map_row(
				(string) $id,
				$row,
				(string) call_user_func( array( $lms, 'page_url' ), $row ),
				(string) call_user_func( array( $icons, 'of_entry' ), $row ),
				(bool) call_user_func( array( $lms, 'plugin_active' ), (string) ( $row['plugin'] ?? '' ) )
			);
		}
		return self::rooted( $out );
	}

	public static function offered( array $row ): bool {
		return 'page' === (string) ( $row['kind'] ?? 'page' ) || false !== ( $row['pin'] ?? true );
	}

	public static function rooted( array $rows ): array {
		$ids = array_fill_keys( array_column( $rows, 'id' ), true );
		foreach ( $rows as &$row ) {
			if ( '' !== $row['parent'] && ! isset( $ids[ $row['parent'] ] ) ) {
				$row['parent'] = '';
			}
		}
		return $rows;
	}

	public static function map_row( string $id, array $row, string $url, string $icon, bool $available ): array {
		$kind   = (string) ( $row['kind'] ?? 'page' );
		$parent = '';
		if ( 'page' !== $kind ) {
			$page   = (string) ( $row['page'] ?? '' );
			$parent = self::id_of( '' !== (string) ( $row['parent'] ?? '' ) ? 't_' . $page . '_' . (string) $row['parent'] : $page );
		}
		return array(
			'id'           => self::id_of( $id ),
			'kind'         => $kind,
			'product'      => self::PRODUCT,
			'section'      => (string) ( $row['section'] ?? '' ),
			'group'        => (string) ( $row['group'] ?? '' ),
			'title'        => (string) ( $row['title'] ?? $id ),
			'description'  => (string) ( $row['desc'] ?? '' ),
			'url'          => $url,
			'icon'         => $icon,
			'capabilities' => array_values( array_map( 'strval', (array) ( $row['caps'] ?? array() ) ) ),
			'audiences'    => array_values( array_map( 'strval', (array) ( $row['audiences'] ?? array() ) ) ),
			'keywords'     => array_values( array_filter( explode( ' ', (string) ( $row['keywords'] ?? '' ) ) ) ),
			'pin'          => ! empty( $row['pin'] ),
			'listed'       => ( ! isset( $row['listed'] ) || ! empty( $row['listed'] ) ) && ( 'card' !== $kind || '' === (string) ( $row['record'] ?? '' ) ),
			'current'      => ! isset( $row['current'] ) || ! empty( $row['current'] ),
			'available'    => $available,
			'badge'        => $available ? '' : ( 'rooster-lti' === (string) ( $row['plugin'] ?? '' ) ? 'LTI' : 'Pro' ),
			'parent'       => $parent,
		);
	}

	public static function migrate_pins( int $user_id ): array {
		if ( $user_id <= 0 || ! self::registry_present() || ! class_exists( self::LMS_PREFS ) ) {
			return array();
		}
		$old = call_user_func( array( self::LMS_PREFS, 'get' ), $user_id, 'pins', array() );
		if ( ! is_array( $old ) || array() === $old ) {
			return array();
		}
		$pins = Prefs::migrate( $user_id, self::PRODUCT, array_values( array_filter( $old, 'is_string' ) ), array( self::class, 'id_of' ) );
		call_user_func( array( self::LMS_PREFS, 'delete' ), $user_id, 'pins' );
		return $pins;
	}

	public static function migrate_prefs( int $user_id ): void {
		if ( $user_id <= 0 || ! self::registry_present() || ! class_exists( self::LMS_PREFS ) ) {
			return;
		}
		self::migrate_pins( $user_id );
		$audiences = call_user_func( array( self::LMS_PREFS, 'get' ), $user_id, 'audiences', array() );
		if ( is_array( $audiences ) && array() !== $audiences ) {
			$registry = \Rooster\Admin\Library::registry();
			$product  = null !== $registry ? $registry->product( self::PRODUCT ) : null;
			$clean    = null !== $product ? \Rooster\Admin\Personas::clean( $product, array_values( array_filter( $audiences, 'is_string' ) ) ) : array();
			if ( array() !== $clean && array() === (array) Prefs::get( $user_id, Prefs::AUDIENCES, self::PRODUCT, array() ) ) {
				Prefs::set( $user_id, Prefs::AUDIENCES, $clean, self::PRODUCT );
			}
			call_user_func( array( self::LMS_PREFS, 'delete' ), $user_id, 'audiences' );
		}
		if ( null !== call_user_func( array( self::LMS_PREFS, 'get' ), $user_id, 'home_layout', null ) ) {
			call_user_func( array( self::LMS_PREFS, 'delete' ), $user_id, 'home_layout' );
		}
	}

	public static function register_product( Registry $registry ): void {
		if ( ! self::registry_present() ) {
			return;
		}
		$registry->register_product( self::product() );
		$registry->register_entries( self::entries() );
		$registry->register_entity_icons( self::PRODUCT, (array) constant( self::LMS_ICONS . '::KEYS' ) );
	}
}
