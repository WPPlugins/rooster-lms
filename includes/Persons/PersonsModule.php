<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Admin\Request;
use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\I18n\Providers;

defined( 'ABSPATH' ) || exit;

final class PersonsModule {

	public const POST_TYPE = 'rooster_person';

	public const ADMIN_SLUG = 'rooster-lms-persons';

	public const BLOCKS = array(
		Render\Persons::NAME      => Render\Persons::class,
		Render\PersonGroups::NAME => Render\PersonGroups::class,
		Render\Person::NAME       => Render\Person::class,
	);

	public const CONTROLLERS = array(
		\RoosterLMS\Rest\PersonsController::class,
		\RoosterLMS\Rest\PersonGroupsController::class,
		\RoosterLMS\Rest\PersonLinksController::class,
		\RoosterLMS\Rest\PersonVocabulariesController::class,
	);

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'init', array( self::class, 'register_post_type' ), 5 );
		add_action( 'init', array( self::class, 'register_blocks' ), 20 );
		add_action( 'init', array( self::class, 'add_shortcodes' ) );
		add_filter( 'rooster_lms_elementor_blocks', array( self::class, 'elementor_blocks' ) );
		add_filter( 'map_meta_cap', array( PersonCaps::class, 'map' ), 10, 4 );
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editor_data' ) );
		add_filter( 'replace_editor', array( self::class, 'replace_editor' ), 10, 2 );
		add_action( 'load-post-new.php', array( self::class, 'redirect_editor' ) );
		( new ServerHooks() )->register();
		( new FrontHooks() )->register();
		( new \RoosterLMS\Admin\Persons\AdminHooks() )->register();
		( new \RoosterLMS\Import\Posts\ImportHooks() )->register();
		( new BuilderPanel() )->register();
	}

	public static function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => _x( 'Persons', 'post type general name', 'rooster-lms' ),
					'singular_name' => _x( 'Person', 'post type singular name', 'rooster-lms' ),
					'add_new'       => __( 'Add person', 'rooster-lms' ),
					'add_new_item'  => __( 'Add person', 'rooster-lms' ),
					'new_item'      => __( 'New person', 'rooster-lms' ),
					'edit_item'     => __( 'Edit person', 'rooster-lms' ),
					'view_item'     => __( 'View person', 'rooster-lms' ),
					'all_items'     => _x( 'Persons', 'post type general name', 'rooster-lms' ),
					'search_items'  => __( 'Search persons', 'rooster-lms' ),
					'not_found'     => __( 'No persons found.', 'rooster-lms' ),
				),
				'public'              => true,
				'publicly_queryable'  => true,
				'exclude_from_search' => false,
				'show_ui'             => true,
				'show_in_menu'        => false,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				'show_in_rest'        => true,
				'has_archive'         => false,
				'rewrite'             => array(
					'slug'       => Urls::base(),
					'with_front' => false,
				),
				'query_var'           => self::POST_TYPE,
				'supports'            => array( 'title', 'editor', 'excerpt', 'revisions', 'thumbnail' ),
				'capability_type'     => array( 'rooster_person', 'rooster_persons' ),
				'map_meta_cap'        => true,
				'delete_with_user'    => false,
			)
		);
	}

	public static function register_blocks(): void {
		foreach ( self::BLOCKS as $name => $class ) {
			$dir = BlockRegistry::build_dir() . $name;
			if ( ! is_file( $dir . '/block.json' ) || BlockRegistry::is_registered( $name ) ) {
				continue;
			}
			$type = register_block_type( $dir, array( 'render_callback' => array( $class, 'render' ) ) );
			if ( false === $type ) {
				continue;
			}
			$handle = generate_block_asset_handle( 'rooster-lms/' . $name, 'editorScript' );
			if ( wp_script_is( $handle, 'registered' ) ) {
				wp_set_script_translations( $handle, 'rooster-lms', ROOSTER_LMS_DIR . 'languages' );
			}
		}
	}

	public static function editor_data(): void {
		$node = function_exists( 'rooster_lms_apparent_root' ) ? rooster_lms_apparent_root() : null;
		$data = is_array( $node ) ? array(
			'kind'    => (string) $node['kind'],
			'id'      => (int) $node['id'],
			'org_id'  => (int) ( $node['org_id'] ?? 0 ),
			'filters' => \RoosterLMS\Orgs\ApparentRoot::filters() || ! \RoosterLMS\Orgs\ApparentRoot::site_admin(),
		) : null;
		$persons = array( 'nameOrder' => 'written' === \RoosterLMS\Core\Settings::get( 'person_name_order' ) ? 'written' : 'family' );
		foreach ( array_keys( self::BLOCKS ) as $name ) {
			$handle = generate_block_asset_handle( 'rooster-lms/' . $name, 'editorScript' );
			if ( wp_script_is( $handle, 'registered' ) ) {
				wp_add_inline_script( $handle, 'window.roosterLmsApparentRoot = ' . wp_json_encode( $data ) . '; window.roosterLmsPersons = ' . wp_json_encode( $persons ) . ';', 'before' );
			}
		}
	}

	public static function add_shortcodes(): void {
		foreach ( self::BLOCKS as $class ) {
			add_shortcode( $class::SHORTCODE, array( $class, 'shortcode' ) );
		}
	}

	public static function elementor_blocks( $blocks ) {
		if ( is_array( $blocks ) ) {
			foreach ( array_keys( self::BLOCKS ) as $name ) {
				$blocks[] = $name;
			}
		}
		return $blocks;
	}

	public static function register_routes(): void {
		foreach ( self::CONTROLLERS as $class ) {
			( new $class() )->register_routes();
		}
	}

	public static function redirect_editor(): void {
		if ( self::POST_TYPE !== Request::post_type() ) {
			return;
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( self::editor_redirect_url( 0 ) ) );
		exit;
	}

	public static function replace_editor( $replace, $post = null ) {
		if ( ! $post instanceof \WP_Post || self::POST_TYPE !== $post->post_type || 'post.php' !== ( $GLOBALS['pagenow'] ?? '' ) ) {
			return $replace;
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( self::editor_redirect_url( (int) $post->ID ) ) );
		exit;
	}

	public static function editor_redirect_url( int $post_id ): string {
		$person = $post_id > 0 ? \RoosterLMS\Domain\Services::person_repo()->person_for_post( $post_id ) : 0;
		if ( $person <= 0 ) {
			return self::admin_url( array( 'action' => 'new' ) );
		}
		$lang = (string) Providers::current()->post_language( $post_id );
		$args = array(
			'action' => 'edit',
			'person' => $person,
		);
		if ( '' !== $lang ) {
			$args['rl_lang'] = $lang;
		}
		return self::admin_url( $args );
	}

	public static function admin_url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::ADMIN_SLUG ), $args ), admin_url( 'admin.php' ) );
	}
}
