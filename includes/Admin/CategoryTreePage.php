<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Categories\CategoryAudit;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Tabs;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class CategoryTreePage {

	public const SCRIPT = 'rooster-lms-category-tree';

	public const REBUILD_ACTION = 'rooster_lms_categories_rebuild';

	public const REMIRROR_ACTION = 'rooster_lms_categories_remirror';

	public const CHECK_ACTION = 'rooster_lms_categories_check';

	public const COUNTS_ACTION = 'rooster_lms_categories_counts';

	public const REPAIR_ACTION = 'rooster_lms_categories_repair';

	private const REPAIR_SECONDS = 20;

	private const REPAIR_BATCH = 200;

	public const ROOT_ID = 'rooster-lms-category-tree';

	public const PAGE = 'category_tree';

	public function register(): void {
		add_action( 'admin_post_' . self::REBUILD_ACTION, array( $this, 'rebuild' ) );
		add_action( 'admin_post_' . self::REMIRROR_ACTION, array( $this, 'remirror' ) );
		add_action( 'admin_post_' . self::CHECK_ACTION, array( $this, 'check' ) );
		add_action( 'admin_post_' . self::COUNTS_ACTION, array( $this, 'check_counts' ) );
		add_action( 'admin_post_' . self::REPAIR_ACTION, array( $this, 'repair' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public static function nonce_action( string $action ): string {
		return $action;
	}

	public static function build_dir(): string {
		$dir = apply_filters( 'rooster_lms_admin_build_dir', ROOSTER_LMS_DIR . 'build/admin' );
		return untrailingslashit( wp_normalize_path( is_string( $dir ) ? $dir : '' ) );
	}

	public static function build(): ?array {
		$dir  = self::build_dir();
		$root = untrailingslashit( wp_normalize_path( ROOSTER_LMS_DIR ) );
		if ( '' === $dir || ! str_starts_with( $dir . '/', $root . '/' ) ) {
			return null;
		}
		$script = $dir . '/category-tree.js';
		$assets = $dir . '/category-tree.asset.php';
		if ( ! is_readable( $script ) || ! is_readable( $assets ) ) {
			return null;
		}
		$asset    = include $assets;
		$asset    = is_array( $asset ) ? $asset : array();
		$relative = ltrim( substr( $dir, strlen( $root ) ), '/' );
		$style    = '';
		$rtl      = false;
		foreach ( array( 'category-tree', 'style-category-tree' ) as $css ) {
			if ( '' === $style && is_readable( $dir . '/' . $css . '.css' ) ) {
				$style = plugins_url( $relative . '/' . $css . '.css', ROOSTER_LMS_FILE );
				$rtl   = is_readable( $dir . '/' . $css . '-rtl.css' );
			}
		}
		return array(
			'url'          => plugins_url( $relative . '/category-tree.js', ROOSTER_LMS_FILE ),
			'dependencies' => array_values( array_filter( (array) ( $asset['dependencies'] ?? array() ), 'is_string' ) ),
			'version'      => is_string( $asset['version'] ?? null ) ? $asset['version'] : ROOSTER_LMS_VERSION,
			'style'        => $style,
			'rtl'          => $rtl,
		);
	}

	public function enqueue( $hook_suffix ): void {
		if ( ! is_string( $hook_suffix ) || ! AdminModule::is_page( $hook_suffix, AdminModule::CATEGORIES_SLUG ) ) {
			return;
		}
		$build = self::build();
		if ( null === $build ) {
			return;
		}
		wp_enqueue_script( self::SCRIPT, $build['url'], $build['dependencies'], $build['version'], array( 'in_footer' => true ) );
		wp_set_script_translations( self::SCRIPT, 'rooster-lms', ROOSTER_LMS_DIR . 'languages' );
		if ( Ui::kit_markup() && class_exists( '\Rooster\Admin\Icons' ) ) {
			foreach ( array( 'grip-vertical', 'chevron-right', 'chevron-down' ) as $icon ) {
				\Rooster\Admin\Icons::svg( $icon );
			}
		}
		wp_enqueue_style( 'wp-components' );
		if ( '' !== $build['style'] ) {
			wp_enqueue_style( self::SCRIPT, $build['style'], array( 'wp-components' ), $build['version'] );
			if ( $build['rtl'] ) {
				wp_style_add_data( self::SCRIPT, 'rtl', 'replace' );
			}
			$taxonomy = CategoryTaxonomy::from_slug( Request::tab( Request::CATEGORY_TABS ) ) ?? CategoryTaxonomy::COURSE;
			wp_add_inline_style( self::SCRIPT, '#' . self::ROOT_ID . '{--rl-tree-rows:' . (int) self::row_count( $taxonomy ) . '}' );
		}
	}

	public function render(): void {
		if ( ! current_user_can( AdminModule::CATEGORIES_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			wp_die( esc_html__( 'Sorry, you are not allowed to manage categories.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$taxonomy = CategoryTaxonomy::from_slug( Request::tab( Request::CATEGORY_TABS ) ) ?? CategoryTaxonomy::COURSE;
		$object   = get_taxonomy( $taxonomy->taxonomy() );
		$actions  = '';
		if ( $object instanceof \WP_Taxonomy ) {
			$terms_url = add_query_arg(
				array(
					'taxonomy'  => $taxonomy->taxonomy(),
					'post_type' => $taxonomy->post_types()[0],
				),
				admin_url( 'edit-tags.php' )
			);
			$actions   = Ui::button(
				__( 'Add or rename categories', 'rooster-lms' ),
				'outline',
				array(
					'href' => $terms_url,
					'size' => 'sm',
				)
			);
		}
		$actions .= self::taxonomy_links();
		Page::open(
			self::PAGE,
			array(
				'actions' => $actions,
				'class'   => 'rooster-lms-categories',
				'board'   => false,
			)
		);
		$this->render_tabs( $taxonomy );

		Card::open( self::PAGE, CategoryTaxonomy::COURSE === $taxonomy ? 'course_tree' : 'lesson_tree', array( 'host' => true ) );
		$build = self::build();
		if ( null !== $build ) {
			printf(
				'<div id="%1$s" class="rooster-lms-category-tree" data-taxonomy="%2$s" data-lang="%3$s" data-course-order="%4$d" data-objects-panel="%4$d" data-focus="%5$d"></div>',
				esc_attr( self::ROOT_ID ),
				esc_attr( $taxonomy->slug() ),
				esc_attr( Switcher::current() ),
				CategoryTaxonomy::COURSE === $taxonomy ? 1 : 0,
				absint( max( 0, Request::int( 'category' ) ) )
			);
			echo '<noscript>';
			echo wp_kses( Notices::message_html( 'warning', __( 'The category tree needs JavaScript. The categories are listed below without editing.', 'rooster-lms' ) ), Kses::admin() );
			$this->render_list( $taxonomy );
			echo '</noscript>';
		} else {
			echo wp_kses( Notices::message_html( 'warning', __( 'The category tree script is missing from this installation, so the categories are listed below without editing. Reinstall the plugin to restore it.', 'rooster-lms' ) ), Kses::admin() );
			$this->render_list( $taxonomy );
		}
		Card::close();

		$this->render_tools( $taxonomy );
		Page::close();
	}

	public static function taxonomy_links(): string {
		$links = array();
		foreach ( array(
			array( \RoosterLMS\Content\Taxonomies::COURSE_CATEGORY, \RoosterLMS\Content\PostTypes::COURSE ),
			array( \RoosterLMS\Content\Taxonomies::COURSE_TAG, \RoosterLMS\Content\PostTypes::COURSE ),
			array( \RoosterLMS\Content\Taxonomies::LESSON_CATEGORY, \RoosterLMS\Content\PostTypes::LESSON ),
		) as $pair ) {
			$object = get_taxonomy( $pair[0] );
			if ( ! $object instanceof \WP_Taxonomy || ! current_user_can( (string) $object->cap->manage_terms ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the taxonomy's own capability.
				continue;
			}
			$url     = add_query_arg(
				array(
					'taxonomy'  => $pair[0],
					'post_type' => $pair[1],
				),
				admin_url( 'edit-tags.php' )
			);
			$links[] = '<a href="' . esc_url( $url ) . '" data-rl-taxonomy-screen="' . esc_attr( $pair[0] ) . '">' . esc_html( (string) $object->labels->name ) . '</a>';
		}
		if ( array() === $links ) {
			return '';
		}
		return '<span class="rooster-lms-categories__screens">' . esc_html__( 'WordPress screens:', 'rooster-lms' ) . ' ' . implode( ' · ', $links ) . '</span>';
	}

	private static function row_count( CategoryTaxonomy $taxonomy ): int {
		try {
			return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE taxonomy = %d AND state = %d', Db::table( 'categories' ), $taxonomy->value, \RoosterLMS\Categories\CategoryState::ACTIVE->value );
		} catch ( DbError $e ) {
			unset( $e );
			return 0;
		}
	}

	private function render_tabs( CategoryTaxonomy $current ): void {
		Tabs::strip(
			self::PAGE,
			array(
				CategoryTaxonomy::COURSE->slug() => array(
					'label' => __( 'Course categories', 'rooster-lms' ),
					'pin'   => false,
				),
				CategoryTaxonomy::LESSON->slug() => __( 'Lesson categories', 'rooster-lms' ),
			),
			$current->slug(),
			array( 'label' => __( 'Category taxonomies', 'rooster-lms' ) )
		);
	}

	private function render_list( CategoryTaxonomy $taxonomy ): void {
		$tree = Services::category_repo()->tree( $taxonomy );
		if ( array() === $tree ) {
			Card::empty_state( __( 'No categories yet.', 'rooster-lms' ) );
			return;
		}
		$nodes = Services::category_resolver()->nodes( array_map( static fn( $category ): int => $category->id, $tree ), Switcher::current() );
		echo '<div class="rooster-lms-category-list">';
		$depth = -1;
		foreach ( $tree as $category ) {
			if ( $category->depth > $depth ) {
				echo wp_kses( str_repeat( '<ul>', $category->depth - $depth ), Kses::admin() );
			} elseif ( $category->depth < $depth ) {
				echo wp_kses( str_repeat( '</li></ul>', $depth - $category->depth ) . '</li>', Kses::admin() );
			} else {
				echo '</li>';
			}
			$depth = $category->depth;
			$name  = isset( $nodes[ $category->id ] ) ? $nodes[ $category->id ]->name : '';
			$name  = '' !== $name ? $name : __( '(no name in any language)', 'rooster-lms' );
			printf(
				'<li data-category="%1$d"><span class="rooster-lms-category-name">%2$s</span> <span class="rooster-lms-muted">(%3$s)</span>',
				(int) $category->id,
				esc_html( $name ),
				esc_html(
					sprintf(
						/* translators: 1: courses or lessons filed directly in the category, 2: those filed in it or below. */
						__( '%1$s / %2$s', 'rooster-lms' ),
						Format::number( $category->direct_count ),
						Format::number( $category->subtree_count )
					)
				)
			);
		}
		echo wp_kses( str_repeat( '</li></ul>', $depth + 1 ), Kses::admin() );
		echo '</div>';
	}

	private function render_tools( CategoryTaxonomy $taxonomy ): void {
		Card::open( self::PAGE, 'rebuild', array( 'class' => 'rooster-lms-category-tool' ) );
		$this->render_form( self::REBUILD_ACTION, $taxonomy, __( 'Reads every category and every filing from WordPress again and recalculates the counts. It runs in the background and changes no post or term.', 'rooster-lms' ) );
		Card::footer();
		$this->render_submit( self::REBUILD_ACTION, $taxonomy, __( 'Rebuild the categories', 'rooster-lms' ) );
		Card::close();

		$stored = ( new CategoryAudit() )->stored_check( $taxonomy );
		$counts = array(
			'term_parents' => (int) ( $stored['term_parents'] ?? 0 ),
			'post_terms'   => (int) ( $stored['post_terms'] ?? 0 ),
			'split_groups' => (int) ( $stored['split_groups'] ?? 0 ),
		);
		$labels = array(
			/* translators: %s: number of terms. */
			'term_parents' => _n( '%s term has a parent that differs from the category tree.', '%s terms have a parent that differs from the category tree.', $counts['term_parents'], 'rooster-lms' ),
			/* translators: %s: number of posts. */
			'post_terms'   => _n( '%s post has categories that differ from its course or lesson.', '%s posts have categories that differ from their course or lesson.', $counts['post_terms'], 'rooster-lms' ),
			/* translators: %s: number of categories. */
			'split_groups' => _n( '%s category belongs to a translation group split across categories.', '%s categories belong to translation groups split across categories.', $counts['split_groups'], 'rooster-lms' ),
		);
		Card::open( self::PAGE, 'mirror_check', array( 'class' => 'rooster-lms-category-tool rooster-lms-mirror-check' ) );
		if ( null === $stored ) {
			echo '<p class="rooster-lms-muted" data-rooster-lms-mirror-checked="">' . esc_html__( 'Not checked yet.', 'rooster-lms' ) . '</p>';
		} else {
			$time = Format::datetime( (string) $stored['checked_at'] );
			/* translators: %s: date and time of the last check. */
			echo '<p class="rooster-lms-muted" data-rooster-lms-mirror-checked="' . esc_attr( $stored['checked_at'] ) . '">' . esc_html( sprintf( __( 'Last checked: %s.', 'rooster-lms' ), $time ) ) . '</p>';
			echo '<ul>';
			foreach ( $counts as $key => $count ) {
				printf(
					'<li data-rooster-lms-mirror="%1$s" data-count="%2$d">%3$s</li>',
					esc_attr( $key ),
					(int) $count,
					esc_html( sprintf( $labels[ $key ], Format::number( $count ) ) )
				);
			}
			echo '</ul>';
		}
		$this->render_form( self::CHECK_ACTION, $taxonomy );
		$differs  = array_sum( $counts ) > 0;
		$remirror = null === $stored || $differs;
		if ( $remirror ) {
			$this->render_form( self::REMIRROR_ACTION, $taxonomy, __( 'Re-mirroring writes the tree and the filings onto the terms and posts of every language. It runs in the background.', 'rooster-lms' ) );
		} else {
			echo '<p class="rooster-lms-muted">' . esc_html__( 'At the last check every language matched the category tree.', 'rooster-lms' ) . '</p>';
		}
		Card::footer();
		$this->render_submit( self::CHECK_ACTION, $taxonomy, __( 'Check now', 'rooster-lms' ) );
		if ( $remirror ) {
			$this->render_submit( self::REMIRROR_ACTION, $taxonomy, __( 'Re-mirror to translations', 'rooster-lms' ) );
		}
		Card::close();

		$this->render_counts_check( $taxonomy );
	}

	private function render_counts_check( CategoryTaxonomy $current ): void {
		$audit  = new CategoryAudit();
		$titles = array(
			CategoryTaxonomy::COURSE->value => __( 'Course categories', 'rooster-lms' ),
			CategoryTaxonomy::LESSON->value => __( 'Lesson categories', 'rooster-lms' ),
		);
		$repairs = array(
			CategoryTaxonomy::COURSE->value => __( 'Repair the course categories', 'rooster-lms' ),
			CategoryTaxonomy::LESSON->value => __( 'Repair the lesson categories', 'rooster-lms' ),
		);
		$repair  = array();
		Card::open( self::PAGE, 'counts_check', array( 'class' => 'rooster-lms-category-tool rooster-lms-counts-check' ) );
		$this->render_form( self::COUNTS_ACTION, $current, __( 'Recounts the courses and lessons of every course and lesson category from their filings and compares them with the stored counts. It changes nothing.', 'rooster-lms' ) );
		foreach ( CategoryTaxonomy::cases() as $taxonomy ) {
			$stored = $audit->stored_counts_check( $taxonomy );
			echo wp_kses( self::section_html( $titles[ $taxonomy->value ], 'rl-category-counts-' . $taxonomy->slug() . '-section' ), Kses::admin() );
			echo '<div class="rooster-lms-counts-result" data-rooster-lms-counts="' . esc_attr( $taxonomy->slug() ) . '">';
			if ( null === $stored ) {
				echo '<p class="rooster-lms-muted">' . esc_html__( 'Not checked yet.', 'rooster-lms' ) . '</p></div>';
				continue;
			}
			$time = Format::datetime( (string) $stored['checked_at'] );
			/* translators: %s: date and time of the last check. */
			echo '<p class="rooster-lms-muted" data-rooster-lms-counts-checked="' . esc_attr( $stored['checked_at'] ) . '">' . esc_html( sprintf( __( 'Last checked: %s.', 'rooster-lms' ), $time ) ) . '</p>';
			if ( 0 === $stored['total'] ) {
				echo '<p data-count="0">' . esc_html__( 'All counts are correct.', 'rooster-lms' ) . '</p></div>';
				continue;
			}
			echo '<p data-count="' . esc_attr( (string) $stored['total'] ) . '">' . esc_html(
				sprintf(
					/* translators: %s: number of categories. */
					_n( '%s category has stored counts that differ from the recount.', '%s categories have stored counts that differ from the recount.', $stored['total'], 'rooster-lms' ),
					Format::number( $stored['total'] )
				)
			) . '</p>';
			$this->render_mismatches( $stored['rows'] );
			if ( $stored['total'] > count( $stored['rows'] ) ) {
				echo '<p class="rooster-lms-muted">' . esc_html(
					sprintf(
						/* translators: 1: categories listed, 2: categories that differ. */
						__( 'The first %1$s of %2$s are listed.', 'rooster-lms' ),
						Format::number( count( $stored['rows'] ) ),
						Format::number( $stored['total'] )
					)
				) . '</p>';
			}
			$this->render_form( self::REPAIR_ACTION, $taxonomy, __( 'Repair rebuilds these categories from WordPress (as Rebuild does, without waiting for the background) and checks the counts again.', 'rooster-lms' ) );
			$repair[] = $taxonomy;
			echo '</div>';
		}
		Card::footer();
		$this->render_submit( self::COUNTS_ACTION, $current, __( 'Check counts', 'rooster-lms' ) );
		foreach ( $repair as $taxonomy ) {
			$this->render_submit( self::REPAIR_ACTION, $taxonomy, $repairs[ $taxonomy->value ] );
		}
		Card::close();
	}

	private function render_mismatches( array $rows ): void {
		$nodes = Services::category_resolver()->nodes( array_column( $rows, 'id' ), Switcher::current() );
		/* translators: 1: courses or lessons filed directly in the category, 2: those filed in it or below. */
		$pair  = __( '%1$s / %2$s', 'rooster-lms' );
		$tbody = '';
		foreach ( $rows as $row ) {
			$name   = isset( $nodes[ $row['id'] ] ) ? $nodes[ $row['id'] ]->name : '';
			$tbody .= sprintf(
				'<tr data-category="%1$d" data-stored="%2$d/%3$d" data-expected="%4$d/%5$d"><td>%1$d</td><td>%6$s</td><td>%7$s</td><td>%8$s</td></tr>',
				(int) $row['id'],
				(int) $row['direct'],
				(int) $row['subtree'],
				(int) $row['expected_direct'],
				(int) $row['expected_subtree'],
				esc_html( '' !== $name ? $name : __( '(no name in any language)', 'rooster-lms' ) ),
				esc_html( sprintf( $pair, Format::number( $row['direct'] ), Format::number( $row['subtree'] ) ) ),
				esc_html( sprintf( $pair, Format::number( $row['expected_direct'] ), Format::number( $row['expected_subtree'] ) ) )
			);
		}
		\RoosterLMS\UI\DataTable::display_bare(
			array(
				__( 'ID', 'rooster-lms' ),
				__( 'Category', 'rooster-lms' ),
				__( 'Stored (here / with subcategories)', 'rooster-lms' ),
				__( 'Recounted (here / with subcategories)', 'rooster-lms' ),
			),
			$tbody,
			'rooster-lms-counts-table'
		);
	}

	private function render_form( string $action, CategoryTaxonomy $taxonomy, string $help = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-category-form" id="' . esc_attr( self::form_id( $action, $taxonomy ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		echo '<input type="hidden" name="taxonomy" value="' . esc_attr( $taxonomy->slug() ) . '" />';
		wp_nonce_field( self::nonce_action( $action ) );
		if ( '' !== $help ) {
			echo wp_kses( Ui::guidance( $help, array( 'question' => __( 'What does it do?', 'rooster-lms' ) ) ), Kses::admin() );
		}
		echo '</form>';
	}

	private function render_submit( string $action, CategoryTaxonomy $taxonomy, string $label ): void {
		echo wp_kses(
			Ui::button(
				$label,
				'secondary',
				array(
					'type' => 'submit',
					'form' => self::form_id( $action, $taxonomy ),
				)
			),
			Kses::admin()
		);
	}

	private static function form_id( string $action, CategoryTaxonomy $taxonomy ): string {
		return 'rl-category-' . str_replace( 'rooster_lms_categories_', '', $action ) . '-' . $taxonomy->slug();
	}

	private static function section_html( string $title, string $id ): string {
		if ( Ui::kit_markup() && function_exists( 'rooster_admin_card_section_html' ) ) {
			return rooster_admin_card_section_html( $title, array( 'id' => $id ) );
		}
		return '<h3>' . esc_html( $title ) . '</h3>';
	}

	public function rebuild(): void {
		$this->handle( self::REBUILD_ACTION );
	}

	public function remirror(): void {
		$this->handle( self::REMIRROR_ACTION );
	}

	public function check(): void {
		$this->handle( self::CHECK_ACTION );
	}

	public function check_counts(): void {
		$this->handle( self::COUNTS_ACTION );
	}

	public function repair(): void {
		$this->handle( self::REPAIR_ACTION );
	}

	private static function rebuild_now( CategoryTaxonomy $taxonomy ): bool {
		$deadline = microtime( true ) + self::REPAIR_SECONDS;
		$cursor   = array();
		do {
			$cursor = Services::categories()->rebuild_batch( $taxonomy, $cursor, self::REPAIR_BATCH );
			Services::reset();
			if ( null === $cursor ) {
				return true;
			}
		} while ( microtime( true ) < $deadline );
		Services::categories()->schedule_rebuild( $taxonomy );
		return false;
	}

	private function handle( string $action ): void {
		if ( ! current_user_can( AdminModule::CATEGORIES_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			wp_die( esc_html__( 'Sorry, you are not allowed to manage categories.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		Request::check_referer( self::nonce_action( $action ) );
		$taxonomy = CategoryTaxonomy::from_slug( Request::posted_key( 'taxonomy' ) );
		if ( null === $taxonomy ) {
			wp_die( esc_html__( 'Unknown category taxonomy.', 'rooster-lms' ), '', array( 'response' => 400 ) );
		}
		try {
			if ( self::REBUILD_ACTION === $action ) {
				Services::categories()->schedule_rebuild( $taxonomy );
				$key = 'categories_rebuild_queued';
			} elseif ( self::CHECK_ACTION === $action ) {
				( new CategoryAudit() )->check_mirrors( $taxonomy );
				$key = 'categories_checked';
			} elseif ( self::COUNTS_ACTION === $action ) {
				foreach ( CategoryTaxonomy::cases() as $each ) {
					( new CategoryAudit() )->check_counts( $each );
				}
				$key = 'categories_counts_checked';
			} elseif ( self::REPAIR_ACTION === $action ) {
				$done  = self::rebuild_now( $taxonomy );
				$after = ( new CategoryAudit() )->check_counts( $taxonomy );
				$key   = ! $done ? 'categories_repair_queued' : ( 0 === $after['total'] ? 'categories_repaired' : 'categories_repair_differs' );
			} else {
				Services::categories()->schedule_remirror( $taxonomy );
				$key = 'categories_remirror_queued';
			}
		} catch ( DbError $e ) {
			$key = ErrorCode::DB->value;
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( Notices::url( AdminModule::page_url( AdminModule::CATEGORIES_SLUG, array( 'tab' => $taxonomy->slug() ) ), $key ) ) );
		exit;
	}
}
