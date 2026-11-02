<?php

namespace RoosterLMS\Learn;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Learner;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Media\Media;
use RoosterLMS\Media\MediaKind;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaProgressService;
use RoosterLMS\Media\MediaRole;
use RoosterLMS\Media\MediaSettings;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class CompletionGuard {

	public static function filter( $html, $parsed = array(), $instance = null ) {
		if ( ! is_string( $html ) || '' === $html || str_contains( $html, 'data-state="closed"' ) || ! MediaSettings::required_in_use() || ! MediaSettings::block_manual() ) {
			return $html;
		}
		$user = get_current_user_id();
		if ( $user <= 0 ) {
			return $html;
		}
		$attrs   = is_array( $parsed ) && is_array( $parsed['attrs'] ?? null ) ? $parsed['attrs'] : array();
		$block   = $instance instanceof \WP_Block ? $instance : null;
		$item_id = Context::item_id( $attrs, $block );
		$why     = self::reason( $user, $item_id );
		if ( '' === $why ) {
			return $html;
		}
		$label = isset( $attrs['label'] ) && is_string( $attrs['label'] ) && '' !== trim( $attrs['label'] ) ? sanitize_text_field( $attrs['label'] ) : __( 'Mark as complete', 'rooster-lms' );
		return '<div ' . Markup::wrapper(
			'mark-complete',
			$block,
			array(
				'data-state'          => 'media',
				'data-item'           => $item_id,
				'data-rl-media-guard' => $item_id,
			)
		) . '><button type="button" class="rooster-lms-button wp-element-button" disabled aria-describedby="rl-media-guard-' . esc_attr( (string) $item_id ) . '">' . esc_html( $label ) . '</button>'
			. '<p class="rooster-lms-message rooster-lms-mark-complete__why" id="rl-media-guard-' . esc_attr( (string) $item_id ) . '" aria-live="polite">' . esc_html( $why ) . '</p></div>';
	}

	public static function reason( int $user_id, int $item_id ): string {
		$item = $item_id > 0 ? ( Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null ) : null;
		if ( null === $item ) {
			return '';
		}
		$media = Services::media_repo()->for_owner( MediaOwner::UNIT, $item->unit_id, MediaRole::PRIMARY );
		if ( null === $media || ! $media->completes() || ! MediaProgressService::trackable( $media ) || null === Services::media_progress()->measure( $media ) ) {
			return '';
		}
		if ( ProgressStatus::COMPLETED === ( Learner::item_statuses( $user_id, $item->course_id )[ $item->id ] ?? ProgressStatus::NOT_STARTED ) ) {
			return '';
		}
		$e     = Learner::enrolment( $user_id, $item->course_id );
		$cycle = max( 1, (int) ( $e?->cycle ?? 1 ) );
		if ( MediaProgressService::max_percent( $user_id, $item->id, $cycle ) >= (int) $media->required_percent ) {
			return '';
		}
		return self::message( $media );
	}

	public static function message( Media $media ): string {
		$p = Format::percent( (int) $media->required_percent );
		if ( MediaKind::PDF === $media->kind ) {
			return 100 <= (int) $media->required_percent
				? __( 'Open every page of the document to complete this lesson.', 'rooster-lms' )
				/* translators: %s: a percentage. */
				: sprintf( __( 'Read at least %s of the pages to complete this lesson.', 'rooster-lms' ), $p );
		}
		return MediaKind::AUDIO === $media->kind
			/* translators: %s: a percentage. */
			? sprintf( __( 'Listen to at least %s of the audio to complete this lesson.', 'rooster-lms' ), $p )
			/* translators: %s: a percentage. */
			: sprintf( __( 'Watch at least %s of the video to complete this lesson.', 'rooster-lms' ), $p );
	}
}
