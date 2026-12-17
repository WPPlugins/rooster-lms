<?php

namespace Rooster\Blocks\Elementor;

defined( 'ABSPATH' ) || exit;

if ( class_exists( '\Elementor\Widget_Base' ) && ! class_exists( Widget::class, false ) ) {

class Widget extends \Elementor\Widget_Base {

	public const ARG = 'rooster_blocks_block';

	public function rooster_block(): string {
		$block = $this->get_default_args( self::ARG );
		if ( is_string( $block ) && '' !== $block ) {
			return $block;
		}
		$type = $this->get_data( 'widgetType' );
		return is_string( $type ) ? Factory::instance()->block_of( $type ) : '';
	}

	public function rooster_markup(): string {
		return Factory::instance()->markup( $this->rooster_block(), (array) $this->get_settings_for_display() );
	}

	public function get_name() {
		return Factory::widget_name( $this->rooster_block() );
	}

	public function get_title() {
		return Factory::instance()->title( $this->rooster_block() );
	}

	public function get_icon() {
		return Factory::instance()->icon( $this->rooster_block() );
	}

	public function get_categories() {
		return array( Factory::instance()->category( $this->rooster_block() ) );
	}

	public function get_keywords() {
		return Factory::instance()->keywords( $this->rooster_block() );
	}

	public function show_in_panel() {
		return Factory::registered( $this->rooster_block() );
	}

	protected function is_dynamic_content(): bool {
		return true;
	}

	public function has_widget_inner_wrapper(): bool {
		return false;
	}

	public function get_style_depends() {
		return Factory::instance()->styles( $this->rooster_block() );
	}

	public function get_script_depends() {
		return Factory::instance()->scripts( $this->rooster_block() );
	}

	protected function register_controls() {
		$factory = Factory::instance();
		$block   = $this->rooster_block();
		$id      = $factory->id( $block );
		$strings = $factory->strings( $block );
		$options = static fn( array $control ): ?array => $factory->options( $block, $control );
		Controls::add( $this, ControlMap::sections( $factory->controls( $block ), $factory->sections( $block ) ), $id, $options, $strings );
		$style = $factory->arg( $block, 'style' );
		$style = is_callable( $style ) ? (array) call_user_func( $style, $block ) : array();
		if ( array() !== $style ) {
			Controls::style_section( $this, $id . '_style', $strings['style'], $style );
		}
		$more = $factory->arg( $block, 'controls' );
		if ( is_callable( $more ) ) {
			call_user_func( $more, $this, $block );
		}
	}

	protected function render() {
		$factory  = Factory::instance();
		$block    = $this->rooster_block();
		$settings = (array) $this->get_settings_for_display();
		$markup   = static fn(): string => $factory->markup( $block, $settings );
		$print    = $factory->arg( $block, 'print' );
		if ( is_callable( $print ) ) {
			call_user_func( $print, $markup );
			return;
		}
		\Rooster\Blocks\Kses::print( $markup() );
	}
}
}
