<?php

namespace Rooster\Blocks\Elementor;

use Rooster\Blocks\Tokens;

defined( 'ABSPATH' ) || exit;

final class Factory {

	public const BLOCK_NAME = '/^[a-z][a-z0-9-]*\/[a-z][a-z0-9-]*$/';

	public const DASHICONS = array(
		'list-view'       => 'eicon-bullet-list',
		'slides'          => 'eicon-slider-push',
		'format-image'    => 'eicon-image',
		'grid-view'       => 'eicon-gallery-grid',
		'star-filled'     => 'eicon-rating',
		'cart'            => 'eicon-cart',
		'table-col-after' => 'eicon-table',
		'admin-links'     => 'eicon-link',
		'heading'         => 'eicon-heading',
		'feedback'        => 'eicon-form-horizontal',
	);

	private static ?Factory $instance = null;

	private array $registrations = array();

	private array $blocks = array();

	private array $widgets = array();

	private bool $hooked = false;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function register( string $category, string $label, array $blocks, array $args = array() ): array {
		if ( 1 !== preg_match( '/^[a-z0-9-]+$/', $category ) ) {
			return array();
		}
		$index                 = count( $this->registrations );
		$this->registrations[] = array(
			'category' => $category,
			'label'    => $label,
			'args'     => $args,
			'labels'   => null,
		);
		$names = array();
		foreach ( $blocks as $key => $value ) {
			$block   = is_string( $key ) ? $key : ( is_string( $value ) ? $value : '' );
			$options = is_string( $key ) && is_array( $value ) ? $value : array();
			if ( 1 !== preg_match( self::BLOCK_NAME, $block ) || isset( $this->blocks[ $block ] ) ) {
				continue;
			}
			$this->blocks[ $block ]                       = array(
				'registration' => $index,
				'eicon'        => is_string( $options['eicon'] ?? null ) ? $options['eicon'] : '',
				'tokens'       => ! empty( $options['tokens'] ),
			);
			$this->widgets[ self::widget_name( $block ) ] = $block;
			$names[]                                      = self::widget_name( $block );
		}
		if ( ! $this->hooked && did_action( 'elementor/loaded' ) ) {
			$this->hooked = true;
			add_action( 'elementor/elements/categories_registered', array( $this, 'categories' ) );
			add_action( 'elementor/widgets/register', array( $this, 'widgets' ), 20 );
		}
		return $names;
	}

	public static function widget_name( string $block ): string {
		return str_replace( '/', '-', $block );
	}

	public function block_of( string $widget ): string {
		return $this->widgets[ $widget ] ?? '';
	}

	public function blocks(): array {
		$out = array();
		foreach ( array_keys( $this->blocks ) as $block ) {
			$out[ $block ] = self::widget_name( $block );
		}
		return $out;
	}

	public function hooked(): bool {
		return $this->hooked;
	}

	public function reset(): void {
		if ( $this->hooked ) {
			remove_action( 'elementor/elements/categories_registered', array( $this, 'categories' ) );
			remove_action( 'elementor/widgets/register', array( $this, 'widgets' ), 20 );
		}
		$this->registrations = array();
		$this->blocks        = array();
		$this->widgets       = array();
		$this->hooked        = false;
	}

	public function categories( $manager ): void {
		if ( ! is_object( $manager ) || ! method_exists( $manager, 'add_category' ) ) {
			return;
		}
		$have = method_exists( $manager, 'get_categories' ) ? (array) $manager->get_categories() : array();
		foreach ( $this->registrations as $registration ) {
			if ( isset( $have[ $registration['category'] ] ) ) {
				continue;
			}
			$manager->add_category(
				$registration['category'],
				array(
					'title' => $registration['label'],
					'icon'  => 'eicon-folder',
				)
			);
			$have[ $registration['category'] ] = true;
		}
	}

	public function widgets( $manager ): void {
		if ( ! is_object( $manager ) || ! method_exists( $manager, 'register' ) || ! self::elementor() ) {
			return;
		}
		foreach ( array_keys( $this->blocks ) as $block ) {
			$name = self::widget_name( $block );
			if ( ! $this->exists( $block ) || ( method_exists( $manager, 'get_widget_types' ) && null !== $manager->get_widget_types( $name ) ) ) {
				continue;
			}
			$manager->register( new Widget( array(), array( Widget::ARG => $block ) ) );
		}
	}

	public static function elementor(): bool {
		if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
			return false;
		}
		require_once __DIR__ . '/Controls.php';
		require_once __DIR__ . '/Widget.php';
		return class_exists( Widget::class, false );
	}

	public function has( string $block ): bool {
		return isset( $this->blocks[ $block ] );
	}

	public function exists( string $block ): bool {
		return self::registered( $block ) || '' !== $this->json( $block );
	}

	public static function registered( string $block ): bool {
		return \WP_Block_Type_Registry::get_instance()->is_registered( $block );
	}

	private function json( string $block ): string {
		$json = $this->arg( $block, 'json' );
		$file = is_callable( $json ) ? (string) call_user_func( $json, $block ) : '';
		return '' !== $file && is_file( $file ) ? $file : '';
	}

	public function arg( string $block, string $name ) {
		$index = $this->blocks[ $block ]['registration'] ?? null;
		return null === $index ? null : ( $this->registrations[ $index ]['args'][ $name ] ?? null );
	}

	public function category( string $block ): string {
		$index = $this->blocks[ $block ]['registration'] ?? null;
		return null === $index ? '' : $this->registrations[ $index ]['category'];
	}

	public function id( string $block ): string {
		$id = $this->arg( $block, 'id' );
		return is_string( $id ) && '' !== $id ? $id : str_replace( '-', '_', $this->category( $block ) );
	}

	public function meta( string $block ): array {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $block );
		if ( $type instanceof \WP_Block_Type ) {
			return array(
				'title'      => (string) $type->title,
				'keywords'   => array_values( array_map( 'strval', (array) $type->keywords ) ),
				'icon'       => is_string( $type->icon ) ? $type->icon : '',
				'attributes' => is_array( $type->attributes ) ? $type->attributes : array(),
				'styles'     => array_values( array_map( 'strval', array_merge( (array) $type->style_handles, (array) $type->view_style_handles ) ) ),
				'scripts'    => array_values( array_map( 'strval', (array) $type->view_script_handles ) ),
			);
		}
		$file = $this->json( $block );
		$json = '' !== $file ? wp_json_file_decode( $file, array( 'associative' => true ) ) : null;
		$json = is_array( $json ) ? $json : array();
		$domain = $this->arg( $block, 'domain' );
		if ( is_string( $domain ) && '' !== $domain && array() !== $json ) {
			$json = (array) translate_settings_using_i18n_schema( get_block_metadata_i18n_schema(), $json, $domain );
		}
		return array(
			'title'      => isset( $json['title'] ) ? (string) $json['title'] : '',
			'keywords'   => array_values( array_map( 'strval', (array) ( $json['keywords'] ?? array() ) ) ),
			'icon'       => is_string( $json['icon'] ?? null ) ? $json['icon'] : '',
			'attributes' => is_array( $json['attributes'] ?? null ) ? $json['attributes'] : array(),
			'styles'     => array(),
			'scripts'    => array(),
		);
	}

	public function title( string $block ): string {
		$title = $this->meta( $block )['title'];
		return '' !== $title ? $title : ControlMap::short( $block );
	}

	public function icon( string $block ): string {
		$own = $this->blocks[ $block ]['eicon'] ?? '';
		if ( '' !== $own ) {
			return $own;
		}
		$dash = $this->meta( $block )['icon'];
		if ( isset( self::DASHICONS[ $dash ] ) ) {
			return self::DASHICONS[ $dash ];
		}
		$icon = $this->arg( $block, 'eicon' );
		return is_string( $icon ) && '' !== $icon ? $icon : 'eicon-apps';
	}

	public function keywords( string $block ): array {
		return array_values( array_unique( array_merge( array_map( 'strval', (array) $this->arg( $block, 'keywords' ) ), $this->meta( $block )['keywords'] ) ) );
	}

	public function styles( string $block ): array {
		$handles = $this->meta( $block )['styles'];
		if ( ! empty( $this->blocks[ $block ]['tokens'] ) && Tokens::register() ) {
			array_unshift( $handles, Tokens::HANDLE );
		}
		$styles = $this->arg( $block, 'styles' );
		if ( is_callable( $styles ) ) {
			$handles = (array) call_user_func( $styles, $block, $handles );
		}
		return array_values( array_unique( array_map( 'strval', $handles ) ) );
	}

	public function scripts( string $block ): array {
		$handles = $this->meta( $block )['scripts'];
		$scripts = $this->arg( $block, 'scripts' );
		if ( is_callable( $scripts ) ) {
			$handles = (array) call_user_func( $scripts, $block, $handles );
		}
		return array_values( array_unique( array_map( 'strval', $handles ) ) );
	}

	public function rules( string $block ): array {
		$index = $this->blocks[ $block ]['registration'] ?? null;
		if ( null === $index ) {
			return array();
		}
		$args = $this->registrations[ $index ]['args'];
		if ( null === $this->registrations[ $index ]['labels'] ) {
			$labels                                   = $args['labels'] ?? array();
			$labels                                   = is_callable( $labels ) ? call_user_func( $labels ) : $labels;
			$this->registrations[ $index ]['labels'] = is_array( $labels ) ? $labels : array();
		}
		return array(
			'labels'   => $this->registrations[ $index ]['labels'],
			'groups'   => (array) ( $args['groups'] ?? array() ),
			'skip'     => (array) ( $args['skip'] ?? array() ),
			'describe' => $args['describe'] ?? null,
		);
	}

	public function controls( string $block ): array {
		return ControlMap::controls( $block, $this->meta( $block )['attributes'], $this->rules( $block ) );
	}

	public function sections( string $block ): array {
		$sections = $this->arg( $block, 'sections' );
		if ( is_callable( $sections ) ) {
			$sections = call_user_func( $sections, $block );
		}
		$sections = is_array( $sections ) ? array_map( 'strval', $sections ) : array();
		return array() !== $sections ? $sections : array( 'settings' => $this->strings( $block )['settings'] );
	}

	public function strings( string $block ): array {
		$own = $this->arg( $block, 'strings' );
		$own = is_callable( $own ) ? call_user_func( $own ) : $own;
		return array_merge(
			array(
				'settings'  => __( 'Settings', 'rooster-lms' ),
				'style'     => __( 'Style', 'rooster-lms' ),
				'note'      => __( 'This widget has no settings: it shows what the page and the viewer call for.', 'rooster-lms' ),
				'ids'       => __( 'IDs, comma-separated.', 'rooster-lms' ),
				'current'   => __( 'The current one', 'rooster-lms' ),
				'from_page' => __( 'From the page', 'rooster-lms' ),
				/* translators: %d: post ID */
				'untitled'  => __( '(no title) #%d', 'rooster-lms' ),
			),
			is_array( $own ) ? array_map( 'strval', $own ) : array()
		);
	}

	public function options( string $block, array $control ): ?array {
		if ( ! self::editing() && ! isset( $control['options'] ) ) {
			return array();
		}
		$max = $this->arg( $block, 'max' );
		return Options::for_control( $control, (array) ( $this->arg( $block, 'sources' ) ?? array() ), is_int( $max ) && $max > 0 ? $max : ControlMap::MAX_ITEMS, $this->strings( $block ) );
	}

	public static function editing(): bool {
		return is_admin() || wp_doing_ajax();
	}

	public function attrs( string $block, array $settings ): array {
		return ControlMap::attrs( $block, $this->meta( $block )['attributes'], $settings, $this->rules( $block ) );
	}

	public function markup( string $block, array $settings ): string {
		$attrs = $this->attrs( $block, $settings );
		if ( self::registered( $block ) ) {
			$wp_block = new \WP_Block(
				array(
					'blockName'    => $block,
					'attrs'        => $attrs,
					'innerHTML'    => '',
					'innerContent' => array(),
					'innerBlocks'  => array(),
				),
				array(
					'postId'   => (int) get_the_ID(),
					'postType' => (string) get_post_type(),
				)
			);
			$html     = (string) $wp_block->render();
		} else {
			$fallback = $this->arg( $block, 'fallback' );
			$html     = is_callable( $fallback ) ? (string) call_user_func( $fallback, $block, $attrs ) : '';
		}
		if ( '' !== $html && ! empty( $this->blocks[ $block ]['tokens'] ) ) {
			Tokens::enqueue();
		}
		return $html;
	}

	public static function post_has( $post, array $blocks ): bool {
		$post = get_post( $post );
		if ( ! $post instanceof \WP_Post || 'builder' !== get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
			return false;
		}
		$data = get_post_meta( $post->ID, '_elementor_data', true );
		if ( ! is_string( $data ) || '' === $data ) {
			return false;
		}
		foreach ( $blocks as $block ) {
			if ( str_contains( $data, '"widgetType":"' . self::widget_name( (string) $block ) . '"' ) ) {
				return true;
			}
		}
		return false;
	}
}
