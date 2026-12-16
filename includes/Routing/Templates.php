<?php

namespace RoosterLMS\Routing;

use RoosterLMS\Blocks\Learner;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Slug;
use RoosterLMS\UI\EarlyScripts;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class Templates {

	public const NAMES = array(
		'single-rooster_course',
		'single-rooster_lesson',
		'single-rooster_quiz',
		'archive-rooster_course',
		'taxonomy-rooster_course_category',
		'taxonomy-rooster_lesson_category',
		'single-rooster_person',
	);

	public const CONTENT_MARKER = '<!-- rooster-lms:post-content -->';

	private static bool $registered = false;

	private static ?\WeakMap $decisions = null;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'init', array( $this, 'register_block_templates' ), 20 );
		add_filter( 'get_block_templates', array( $this, 'design_templates' ), 10, 3 );
		add_filter( 'template_include', array( $this, 'template_include' ), 20, 1 );
		add_filter( 'body_class', array( $this, 'body_class' ), 10, 1 );
		add_filter( 'posts_pre_query', array( $this, 'archive_pre_query' ), 10, 2 );
		add_action( 'parse_tax_query', array( $this, 'archive_tax_query' ), 10, 1 );
		add_action( 'pre_get_posts', array( $this, 'course_main_query' ), 10, 1 );
		add_filter( 'wp_speculation_rules_configuration', array( $this, 'speculation_configuration' ), 10, 1 );
	}

	public function speculation_configuration( $config ) {
		if ( ! is_array( $config ) || ! is_singular( array( PostTypes::LESSON, PostTypes::QUIZ ) ) ) {
			return $config;
		}
		return array(
			'mode'      => 'prefetch',
			'eagerness' => 'moderate',
		);
	}

	public function archive_tax_query( $query ): void {
		if ( ! $query instanceof \WP_Query || ! $query->is_main_query() || is_admin() || ! $query->is_tax ) {
			return;
		}
		if ( $query->is_feed() || $query->is_paged() || $query->is_search() || $query->is_embed() || ! $query->tax_query instanceof \WP_Tax_Query ) {
			return;
		}
		$index = null;
		foreach ( $query->tax_query->queries as $key => $clause ) {
			if ( 'relation' === $key ) {
				continue;
			}
			if ( null !== $index || ! is_array( $clause ) || ( $clause['taxonomy'] ?? '' ) !== Taxonomies::COURSE_CATEGORY
				|| ( $clause['field'] ?? '' ) !== 'slug' || ( $clause['operator'] ?? 'IN' ) !== 'IN' || 1 !== count( (array) ( $clause['terms'] ?? array() ) ) ) {
				return;
			}
			$index = $key;
		}
		if ( null === $index ) {
			return;
		}
		$clause = $query->tax_query->queries[ $index ];
		$term   = 'none' === \RoosterLMS\I18n\Providers::current()->id() ? self::term_by_slug( (string) reset( $clause['terms'] ) ) : null;
		if ( null !== $term ) {
			$query->queried_object    = $term;
			$query->queried_object_id = (int) $term->term_id;
			if ( ! $this->skips( $query, self::term_candidates( $term ) ) ) {
				return;
			}
			$clause['field'] = 'term_taxonomy_id';
			$clause['terms'] = array( (int) $term->term_taxonomy_id );
		} elseif ( ! $this->skips( $query, null ) ) {
			return;
		}
		$clause['include_children']          = false;
		$query->tax_query->queries[ $index ] = $clause;
	}

	public function course_main_query( $query ): void {
		if ( ! $query instanceof \WP_Query || ! $query->is_main_query() || is_admin() || ! $query->is_singular() || ! wp_is_block_theme() ) {
			return;
		}
		$type = $query->get( 'post_type' );
		if ( PostTypes::COURSE !== ( is_array( $type ) && 1 === count( $type ) ? reset( $type ) : $type ) ) {
			return;
		}
		$slug       = (string) $query->get( 'name' );
		$candidates = '' !== $slug ? array( 'single-' . PostTypes::COURSE . '-' . urldecode( $slug ), 'single-' . PostTypes::COURSE . '-' . $slug, 'single-' . PostTypes::COURSE ) : array( 'single-' . PostTypes::COURSE );
		if ( self::own_template( array_values( array_unique( $candidates ) ) ) ) {
			$query->set( 'update_post_term_cache', false );
		}
	}

	private static function term_by_slug( string $slug ): ?\WP_Term {
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return null;
		}
		global $wpdb;
		$rows = Db::rows(

				'SELECT t.term_id, t.name, t.slug, t.term_group, tt.term_taxonomy_id, tt.taxonomy, tt.description, tt.parent, tt.count
				FROM %i t JOIN %i tt ON tt.term_id = t.term_id
				WHERE tt.taxonomy = %s AND t.slug = %s LIMIT 2',
				$wpdb->terms,
				$wpdb->term_taxonomy,
				Taxonomies::COURSE_CATEGORY,
				$slug

		);
		if ( 1 !== count( $rows ) ) {
			return null;
		}
		$row = $rows[0];
		$id  = (int) $row['term_id'];
		if ( false === wp_cache_get( $id, 'terms' ) ) {
			$cached                   = new \stdClass();
			$cached->term_id          = $id;
			$cached->name             = (string) $row['name'];
			$cached->slug             = (string) $row['slug'];
			$cached->term_group       = (int) $row['term_group'];
			$cached->term_taxonomy_id = (int) $row['term_taxonomy_id'];
			$cached->taxonomy         = (string) $row['taxonomy'];
			$cached->description      = (string) $row['description'];
			$cached->parent           = (int) $row['parent'];
			$cached->count            = (int) $row['count'];
			$cached->filter           = 'raw';
			update_term_cache( array( $cached ) );
		}
		$term = get_term( $id, Taxonomies::COURSE_CATEGORY );
		return $term instanceof \WP_Term && Taxonomies::COURSE_CATEGORY === $term->taxonomy ? $term : null;
	}

	private function skips( \WP_Query $query, ?array $candidates ): bool {
		if ( null === self::$decisions ) {
			self::$decisions = new \WeakMap();
		}
		if ( isset( self::$decisions[ $query ] ) ) {
			return self::$decisions[ $query ];
		}
		if ( null === $candidates ) {
			if ( $query->is_post_type_archive( PostTypes::COURSE ) ) {
				$candidates = array( 'archive-rooster_course' );
			} else {
				$term = $query->get_queried_object();
				if ( ! $term instanceof \WP_Term ) {
					self::$decisions[ $query ] = false;
					return false;
				}
				$candidates = self::term_candidates( $term );
			}
		}
		self::$decisions[ $query ] = (bool) apply_filters( 'rooster_lms_skip_archive_query', self::own_template( $candidates ), $query );
		return self::$decisions[ $query ];
	}

	public function archive_pre_query( $posts, $query ) {
		if ( null !== $posts || ! $query instanceof \WP_Query || ! $query->is_main_query() || is_admin() ) {
			return $posts;
		}
		if ( $query->is_feed() || $query->is_paged() || $query->is_search() || $query->is_embed() ) {
			return $posts;
		}
		if ( ! $query->is_post_type_archive( PostTypes::COURSE ) && ! $query->is_tax( Taxonomies::COURSE_CATEGORY ) ) {
			return $posts;
		}
		if ( ! $this->skips( $query, null ) ) {
			return $posts;
		}
		$query->found_posts   = 0;
		$query->max_num_pages = 0;
		return array();
	}

	public static function term_candidates( \WP_Term $term ): array {
		$base = 'taxonomy-' . $term->taxonomy;
		return array_values(
			array_unique(
				array(
					$base . '-' . urldecode( $term->slug ),
					$base . '-' . $term->slug,
					$base . '-' . $term->term_id,
					$base,
				)
			)
		);
	}

	private static function own_template( array $candidates ): bool {
		$files = array();
		foreach ( $candidates as $name ) {
			$files[] = $name . '.php';
			$files[] = 'rooster-lms/' . $name . '.php';
		}
		if ( '' !== locate_template( $files ) ) {
			return false;
		}
		if ( ! wp_is_block_theme() ) {
			return true;
		}
		foreach ( get_block_templates( array( 'slug__in' => $candidates ), 'wp_template' ) as $template ) {
			if ( isset( $template->source ) && in_array( $template->source, array( 'theme', 'custom' ), true ) ) {
				return false;
			}
		}
		return true;
	}

	public function register_block_templates(): void {
		if ( ! wp_is_block_theme() ) {
			return;
		}
		$labels   = self::labels();
		$registry = \WP_Block_Templates_Registry::get_instance();
		foreach ( self::NAMES as $name ) {
			$id = 'rooster-lms//' . $name;
			if ( $registry->is_registered( $id ) ) {
				continue;
			}
			register_block_template(
				$id,
				array(
					'title'       => $labels[ $name ][0],
					'description' => $labels[ $name ][1],
					'content'     => self::read( $name ),
				)
			);
		}
	}

	public function design_templates( $templates, $query = array(), $type = 'wp_template' ) {
		if ( 'wp_template' !== $type || ! is_array( $templates ) ) {
			return $templates;
		}
		foreach ( $templates as $i => $template ) {
			$slug = $template instanceof \WP_Block_Template ? (string) $template->slug : '';
			if ( ! in_array( $slug, self::NAMES, true ) || 'custom' === $template->source ) {
				continue;
			}
			$design = \RoosterLMS\UI\Design::template( $slug );
			if ( '' === $design || ! is_file( ROOSTER_LMS_DIR . 'templates/block/' . $design . '/' . $slug . '.php' ) ) {
				continue;
			}
			$markup = self::read( $slug );
			if ( '' !== $markup && $markup !== $template->content ) {
				$copy            = clone $template;
				$copy->content   = $markup;
				$templates[ $i ] = $copy;
			}
		}
		return $templates;
	}

	public static function labels(): array {
		return array(
			'single-rooster_course'            => array( __( 'Single course', 'rooster-lms' ), __( 'Displays a course with its outline and enrol button.', 'rooster-lms' ) ),
			'single-rooster_lesson'            => array( __( 'Single lesson', 'rooster-lms' ), __( 'Displays a lesson inside its course.', 'rooster-lms' ) ),
			'single-rooster_quiz'              => array( __( 'Single quiz', 'rooster-lms' ), __( 'Displays a quiz inside its course.', 'rooster-lms' ) ),
			'archive-rooster_course'           => array( __( 'Course archive', 'rooster-lms' ), __( 'Displays the course catalogue.', 'rooster-lms' ) ),
			'taxonomy-rooster_course_category' => array( __( 'Course category', 'rooster-lms' ), __( 'Displays the courses and subcategories of a course category.', 'rooster-lms' ) ),
			'taxonomy-rooster_lesson_category' => array( __( 'Lesson category', 'rooster-lms' ), __( 'Displays the lessons and subcategories of a lesson category.', 'rooster-lms' ) ),
			'single-rooster_person'            => array( __( 'Single person', 'rooster-lms' ), __( 'Displays the profile of a person: photo, memberships, courses, biography and files.', 'rooster-lms' ) ),
		);
	}

	public function template_include( $template ) {
		if ( ! is_string( $template ) || wp_is_block_theme() ) {
			return $template;
		}
		$name = self::current_name();
		if ( '' === $name ) {
			return $template;
		}
		$object     = get_queried_object();
		$candidates = str_starts_with( $name, 'taxonomy-' ) && $object instanceof \WP_Term ? self::term_candidates( $object ) : array( $name );
		foreach ( $candidates as $candidate ) {
			if ( basename( $template ) === $candidate . '.php' ) {
				return $template;
			}
		}
		$theme = locate_template(
			array_map(
				static fn( string $candidate ): string => 'rooster-lms/' . $candidate . '.php',
				$candidates
			)
		);
		if ( '' !== $theme ) {
			return $theme;
		}
		$ours = ROOSTER_LMS_DIR . 'templates/classic/' . $name . '.php';
		return is_file( $ours ) ? $ours : $template;
	}

	public function body_class( $classes ) {
		if ( ! is_array( $classes ) ) {
			return $classes;
		}
		if ( is_tax( Taxonomies::COURSE_CATEGORY ) || is_tax( Taxonomies::LESSON_CATEGORY ) ) {
			$classes[] = 'rooster-lms-category-archive';
			$classes[] = 'rooster-lms-taxonomy-' . ( is_tax( Taxonomies::COURSE_CATEGORY ) ? 'course' : 'lesson' );
		}
		$course_id = RouteContext::course_id();
		$object    = get_queried_object();
		if ( 0 === $course_id && $object instanceof \WP_Post && PostTypes::COURSE === $object->post_type ) {
			$course_id = Services::courses()->resolve_post( (int) $object->ID );
		}
		if ( $course_id > 0 && Learner::is_enrolled( get_current_user_id(), $course_id ) ) {
			$classes[] = 'rooster-lms-enrolled';
		}
		if ( $object instanceof \WP_Post && is_singular( array( PostTypes::LESSON, PostTypes::QUIZ ) ) ) {
			$decision = ContentGuard::decision( $object );
			if ( null !== $decision && ! $decision->allowed ) {
				$classes[] = 'rooster-lms-locked';
			}
		}
		if ( $course_id > 0 && ( is_singular( PostTypes::COURSE ) || is_singular( array( PostTypes::LESSON, PostTypes::QUIZ ) ) ) ) {
			$classes = array_merge( $classes, self::category_classes( $course_id ) );
		}
		return $classes;
	}

	public static function category_classes( int $course_id ): array {
		$repo  = Services::category_repo();
		$filed = $repo->filings( ObjectType::COURSE, array( $course_id ) )[ $course_id ] ?? array();
		if ( array() === $filed ) {
			return array();
		}
		$ids = array();
		foreach ( $repo->ancestor_ids_many( $filed ) as $chain ) {
			foreach ( $chain as $id ) {
				$ids[ (int) $id ] = true;
			}
		}
		$ids      = array_keys( $ids );
		$default  = Names::match( Names::default_language() );
		$term_ids = array();
		foreach ( $repo->terms_of( $ids ) as $category_id => $by_lang ) {
			$term = 0;
			foreach ( $by_lang as $lang => $term_id ) {
				if ( 0 === $term || Names::match( (string) $lang ) === $default ) {
					$term = (int) $term_id;
				}
			}
			if ( $term > 0 ) {
				$term_ids[ $category_id ] = $term;
			}
		}
		if ( array() !== $term_ids ) {
			_prime_term_caches( array_values( $term_ids ), false );
		}
		$out = array( 'rooster-lms-has-category' );
		foreach ( $ids as $category_id ) {
			$out[] = 'rooster-lms-category-id-' . $category_id;
			$term  = isset( $term_ids[ $category_id ] ) ? get_term( $term_ids[ $category_id ] ) : null;
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$slug = sanitize_html_class( strtolower( Slug::transliterate( rawurldecode( (string) $term->slug ) ) ) );
			if ( '' !== $slug ) {
				$out[] = 'rooster-lms-category-' . $slug;
			}
		}
		return array_values( array_unique( $out ) );
	}

	public static function read( string $name ): string {
		if ( ! in_array( $name, self::NAMES, true ) ) {
			return '';
		}
		$design = \RoosterLMS\UI\Design::template( $name );
		$own    = '' !== $design ? ROOSTER_LMS_DIR . 'templates/block/' . $design . '/' . $name . '.php' : '';
		if ( '' !== $own && is_file( $own ) ) {
			$markup = include $own;
			if ( is_string( $markup ) && '' !== $markup ) {
				return self::crumbs_in_place( $markup );
			}
		}
		$file = ROOSTER_LMS_DIR . 'templates/block/' . $name . '.html';
		if ( ! is_file( $file ) ) {
			return '';
		}
		$markup = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
		return is_string( $markup ) ? self::crumbs_in_place( $markup ) : '';
	}

	public static function crumbs_in_place( string $markup ): string {
		if ( ! \WP_Block_Patterns_Registry::get_instance()->is_registered( 'rooster/hidden-crumbs' ) ) {
			return $markup;
		}
		return (string) preg_replace_callback(
			'#<!-- wp:rooster-lms/breadcrumbs(?: \{.*?\})? /-->#s',
			static fn( array $found ): string => '<!-- wp:group {"metadata":{"name":"Breadcrumbs"},"align":"wide","className":"rooster-crumbs","style":{"spacing":{"blockGap":"0"}},"layout":{"type":"default"}} -->' . "\n"
				. '<div class="wp-block-group alignwide rooster-crumbs">' . $found[0] . '</div>' . "\n"
				. '<!-- /wp:group -->',
			$markup,
			1
		);
	}

	public static function classic_markup( string $name ): string {
		$markup = self::read( $name );
		$markup = (string) preg_replace( '#<!--\s*wp:template-part\b[^>]*/-->\s*#', '', $markup );
		$markup = (string) preg_replace(
			'#<!-- wp:group \{"tagName":"main","align":"full",("className":"[^"]*"),"layout":\{"type":"constrained","contentSize":"[^"]*"\}\} -->#',
			'<!-- wp:group {"tagName":"main",$1,"layout":{"type":"default"}} -->',
			$markup
		);
		return str_replace( '<main class="wp-block-group alignfull rooster-lms-template', '<main class="wp-block-group rooster-lms-template', $markup );
	}

	public static function classic_wrapper( string $template = '' ): array {
		$theme = (string) get_template();
		if ( 'ms-lms-starter-theme' === $theme ) {
			$wrapper = array(
				'open'  => '<div id="wrapper" class="wrapper"><div class="container rooster-lms-shell">',
				'close' => '</div></div>',
			);
		} elseif ( 'astra' === $theme ) {
			$wrapper = array(
				'open'  => '',
				'close' => '',
			);
		} else {
			$max   = (int) \RoosterLMS\Core\Settings::get( 'ui_shell_max' );
			$style = '';
			$wide  = wp_get_global_settings( array( 'layout', 'wideSize' ) );
			if ( $max <= 0 && is_string( $wide ) && 1 === preg_match( '/^[0-9.]+(px|rem|em|vw|%)$/', $wide ) ) {
				$style = ' style="' . esc_attr( '--rl-shell-max:' . $wide ) . '"';
			}
			$wrapper = array(
				'open'  => '<div class="rooster-lms-shell"' . $style . '>',
				'close' => '</div>',
			);
		}
		$filtered = apply_filters( 'rooster_lms_classic_wrapper', $wrapper, $template );
		if ( ! is_array( $filtered ) || ! isset( $filtered['open'], $filtered['close'] ) || ! is_string( $filtered['open'] ) || ! is_string( $filtered['close'] ) ) {
			return $wrapper;
		}
		return array(
			'open'  => $filtered['open'],
			'close' => $filtered['close'],
		);
	}

	public static function classic_print( string $name ): void {
		self::shell_style();
		$wrapper = self::classic_wrapper( $name );
		$type    = \WP_Block_Type_Registry::get_instance()->get_registered( 'core/post-content' );
		$core    = null === $type ? null : $type->render_callback;
		$mark    = null !== $type && '' !== trim( (string) get_post_field( 'post_content' ) );
		if ( $mark ) {
			$type->render_callback = array( self::class, 'content_marker' );
		}
		EarlyScripts::hold();
		try {
			$html = $wrapper['open'] . do_blocks( self::classic_markup( $name ) ) . $wrapper['close'];
		} finally {
			if ( $mark ) {
				$type->render_callback = $core;
			}
			$scripts = EarlyScripts::release();
		}
		$parts = explode( self::CONTENT_MARKER, $html, 2 );
		Kses::out( $parts[0], Kses::front() );
		if ( isset( $parts[1] ) ) {
			the_content();
			if ( has_block( 'core/nextpage' ) ) {
				wp_link_pages();
			}
			Kses::out( $parts[1], Kses::front() );
		}
		foreach ( $scripts as $js ) {
			wp_print_inline_script_tag( $js );
		}
	}

	public static function content_marker( $attributes, $content = '', $block = null ): string {
		unset( $content );
		if ( ! $block instanceof \WP_Block || ! isset( $block->context['postId'] ) ) {
			return '';
		}
		$tag = is_array( $attributes ) && is_string( $attributes['tagName'] ?? null ) ? strtolower( $attributes['tagName'] ) : 'div';
		$tag = in_array( $tag, array( 'div', 'main', 'section', 'article' ), true ) ? $tag : 'div';
		return '<' . $tag . ' ' . get_block_wrapper_attributes( array( 'class' => 'entry-content' ) ) . '>' . self::CONTENT_MARKER . '</' . $tag . '>';
	}

	private static function shell_style(): void {
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::SHELL );
	}

	private static function current_name(): string {
		if ( is_singular( PostTypes::COURSE ) ) {
			return 'single-rooster_course';
		}
		if ( is_singular( PostTypes::LESSON ) ) {
			return 'single-rooster_lesson';
		}
		if ( is_singular( PostTypes::QUIZ ) ) {
			return 'single-rooster_quiz';
		}
		if ( is_post_type_archive( PostTypes::COURSE ) ) {
			return 'archive-rooster_course';
		}
		if ( is_tax( Taxonomies::COURSE_CATEGORY ) ) {
			return 'taxonomy-rooster_course_category';
		}
		if ( is_tax( Taxonomies::LESSON_CATEGORY ) ) {
			return 'taxonomy-rooster_lesson_category';
		}
		if ( is_singular( \RoosterLMS\Persons\PersonsModule::POST_TYPE ) ) {
			return 'single-rooster_person';
		}
		return '';
	}
}
