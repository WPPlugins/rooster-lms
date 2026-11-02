<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Domain\Services;
use RoosterLMS\H5P\Engine;
use RoosterLMS\H5P\H5PProvider;
use RoosterLMS\H5P\Player;

defined( 'ABSPATH' ) || exit;

final class H5P {

	public static function attributes( array $attributes ): array {
		return array(
			'contentId'           => isset( $attributes['contentId'] ) ? max( 0, (int) $attributes['contentId'] ) : 0,
			'countsForCompletion' => ! empty( $attributes['countsForCompletion'] ),
			'lessonPost'          => isset( $attributes['lessonPost'] ) ? max( 0, (int) $attributes['lessonPost'] ) : 0,
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$attributes = self::attributes( $attributes );
		if ( ! Engine::available() ) {
			return current_user_can( 'edit_posts' ) ? '<div ' . Markup::wrapper( 'h5p', $block, array( 'data-state' => 'off' ) ) . '>' . Markup::notice( __( 'The Rooster H5P engine is off (Site Health says why).', 'rooster-lms' ) ) . '</div>' : '';
		}
		$item_id    = Context::item_id( $attributes, $block );
		$item       = $item_id > 0 ? ( Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null ) : null;
		$unit       = null === $item ? null : ( Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null );
		$mode       = 'block';
		$settings   = H5PProvider::DEFAULTS;
		$content_id = $attributes['contentId'];
		if ( null !== $unit && UnitType::H5P === $unit->type ) {
			$mode     = 'unit';
			$settings = ( new H5PProvider() )->settings( $unit->id );
			if ( $content_id <= 0 ) {
				$content_id = (int) $settings['content_id'];
			}
		} elseif ( ! $attributes['countsForCompletion'] ) {
			$item_id = 0;
		}
		if ( $content_id <= 0 ) {
			return current_user_can( 'edit_posts' ) ? '<div ' . Markup::wrapper( 'h5p', $block, array( 'data-state' => 'empty' ) ) . '>' . Markup::notice( __( 'Choose an interactive content for this block.', 'rooster-lms' ) ) . '</div>' : '';
		}
		$user_id = get_current_user_id();
		$options = H5PProvider::player_options( 'unit' === $mode ? $unit : null, $settings, $user_id, $item_id, $mode );
		if ( 'block' === $mode ) {
			$options['unit_id'] = null === $unit ? 0 : $unit->id;
		}
		if ( $options['post'] ) {
			Interactivity::no_page_cache();
		}
		$markup = Player::markup( $content_id, $options );
		if ( '' === $markup ) {
			return current_user_can( 'edit_posts' ) ? '<div ' . Markup::wrapper( 'h5p', $block, array( 'data-state' => 'missing' ) ) . '>' . Markup::notice( __( 'This interactive content no longer exists.', 'rooster-lms' ) ) . '</div>' : '';
		}
		return $markup;
	}
}
