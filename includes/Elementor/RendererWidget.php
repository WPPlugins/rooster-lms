<?php

namespace RoosterLMS\Elementor;

defined( 'ABSPATH' ) || exit;

class RendererWidget extends \Elementor\Widget_Base {

	public const KINDS = array(
		'course-field'  => array( CourseField::class, 'eicon-post-info' ),
		'course-search' => array( CourseSearch::class, 'eicon-search' ),
		'account-links' => array( AccountLinks::class, 'eicon-lock-user' ),
		'menu'          => array( NavMenu::class, 'eicon-nav-menu' ),
	);

	public function kind(): string {
		$kind = $this->get_default_args( 'rooster_widget' );
		if ( ! is_string( $kind ) || ! isset( self::KINDS[ $kind ] ) ) {
			$type = $this->get_data( 'widgetType' );
			$kind = is_string( $type ) && str_starts_with( $type, 'rooster-lms-' ) ? substr( $type, strlen( 'rooster-lms-' ) ) : '';
		}
		return isset( self::KINDS[ $kind ] ) ? $kind : 'course-field';
	}

	public static function titles(): array {
		return array(
			'course-field'  => __( 'Course field', 'rooster-lms' ),
			'course-search' => __( 'Course search', 'rooster-lms' ),
			'account-links' => __( 'Account links', 'rooster-lms' ),
			'menu'          => __( 'Menu', 'rooster-lms' ),
		);
	}

	public function get_name(): string {
		return 'rooster-lms-' . $this->kind();
	}

	public function get_title(): string {
		return self::titles()[ $this->kind() ];
	}

	public function get_icon(): string {
		return self::KINDS[ $this->kind() ][1];
	}

	public function get_categories(): array {
		return array( 'rooster-lms' );
	}

	public function get_keywords(): array {
		return array( 'rooster', 'lms', 'course', $this->kind() );
	}

	public function is_dynamic_content(): bool {
		return true;
	}

	public function has_widget_inner_wrapper(): bool {
		return in_array( $this->kind(), array( 'account-links', 'menu' ), true );
	}

	public function get_style_depends(): array {
		$parts = array(
			'course-search' => \RoosterLMS\UI\Assets::FRONT_SEARCH,
			'account-links' => \RoosterLMS\UI\Assets::FRONT_ACCOUNT_OPEN,
			'menu'          => \RoosterLMS\UI\Assets::FRONT_MENU,
		);
		return isset( $parts[ $this->kind() ] ) ? array( \RoosterLMS\UI\Assets::UI_BASE, $parts[ $this->kind() ] ) : array( \RoosterLMS\UI\Assets::UI_BASE, \RoosterLMS\UI\Assets::UI_BUTTON, \RoosterLMS\UI\Assets::UI_BADGE );
	}

	public function get_script_depends(): array {
		return 'course-field' === $this->kind() ? array() : array( \RoosterLMS\UI\Assets::FRONT );
	}

	protected function register_controls(): void {
		if ( ! function_exists( 'rooster_blocks_load' ) || '' === rooster_blocks_load() || ! \Rooster\Blocks\Elementor\Factory::elementor() ) {
			return;
		}
		$strings  = array(
			'note'      => __( 'This widget has no settings: it shows what the viewer may see.', 'rooster-lms' ),
			'ids'       => __( 'IDs, comma-separated.', 'rooster-lms' ),
			'current'   => __( 'The current one', 'rooster-lms' ),
			'from_page' => __( 'From the page', 'rooster-lms' ),
			/* translators: %d: post ID */
			'untitled'  => __( '(no title) #%d', 'rooster-lms' ),
		);
		$options  = static fn( array $control ): ?array => \Rooster\Blocks\Elementor\Factory::editing() ? \Rooster\Blocks\Elementor\Options::for_control( $control, ControlMap::sources(), ControlMap::MAX_POSTS, $strings ) : array();
		$sections = \Rooster\Blocks\Elementor\ControlMap::sections( ControlMap::widget_controls( $this->kind() ), array( 'settings' => __( 'Settings', 'rooster-lms' ) ) );
		\Rooster\Blocks\Elementor\Controls::add( $this, $sections, 'rooster_lms', $options, $strings );
		$style = ControlMap::style_controls( $this->kind() );
		if ( array() !== $style ) {
			\Rooster\Blocks\Elementor\Controls::style_section( $this, 'rooster_lms_style', __( 'Style', 'rooster-lms' ), $style );
		}
	}

	protected function render(): void {
		\RoosterLMS\UI\EarlyScripts::print_escaped( fn(): string => $this->markup() );
	}

	public function markup(): string {
		foreach ( $this->get_style_depends() as $handle ) {
			\RoosterLMS\UI\Assets::enqueue_part( $handle );
		}
		if ( 'course-field' !== $this->kind() ) {
			$editor = class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->editor ) && \Elementor\Plugin::$instance->editor->is_edit_mode();
			\RoosterLMS\UI\Assets::enqueue_front( $editor );
			\RoosterLMS\UI\Assets::enqueue_front_part( str_replace( array( 'course-search', 'account-links' ), array( 'search', 'account' ), $this->kind() ) );
		}
		$class = self::KINDS[ $this->kind() ][0];
		$html = (string) $class::render( (array) $this->get_settings_for_display() );
		if ( \RoosterLMS\UI\ComboShell::front() ) {
			$html = \RoosterLMS\UI\FilterPanel::early( \RoosterLMS\UI\TabStrip::early( \RoosterLMS\UI\DataTable::early_prefs( \RoosterLMS\UI\ComboShell::upgrade( $html ) ) ) );
		}
		return \RoosterLMS\Blocks\Markup::ui_mark( $html, 'account-links' === $this->kind() ? 'account-menu' : $this->kind() );
	}
}
