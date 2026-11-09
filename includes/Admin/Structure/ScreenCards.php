<?php

namespace RoosterLMS\Admin\Structure;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class ScreenCards {

	public static function buttons_html( array $items ): string {
		$html = '';
		foreach ( $items as $item ) {
			$button = self::button( $item, '' );
			$html  .= '' !== $button ? $button . ' ' : '';
		}
		return '' === $html ? '' : '<p class="rooster-lms-object-actions">' . $html . '</p>';
	}

	public static function actions_html( array $items ): string {
		$html = '';
		foreach ( $items as $item ) {
			$html .= self::button( $item, 'sm' );
		}
		return $html;
	}

	private static function button( array $item, string $size ): string {
		$label = (string) ( $item['label'] ?? '' );
		$url   = (string) ( $item['url'] ?? '' );
		if ( '' === $label || '' === $url ) {
			return '';
		}
		$attrs = array( 'href' => $url );
		if ( '' !== $size ) {
			$attrs['size'] = $size;
		}
		$key = (string) ( $item['key'] ?? '' );
		if ( '' !== $key ) {
			$attrs['class'] = 'rooster-lms-object-action-' . sanitize_html_class( $key );
		}
		$confirm = (string) ( $item['confirm'] ?? '' );
		$asks    = '' !== $confirm ? Ui::confirm( $confirm, $label, ! empty( $item['destructive'] ) ) : null;
		$variant = ! empty( $item['destructive'] ) ? 'destructive' : ( '' !== $size ? 'outline' : 'secondary' );
		return Ui::button( $label, $variant, $attrs + ( null !== $asks ? $asks['attrs'] : array() ) ) . ( null !== $asks ? $asks['dialog'] : '' );
	}

	public static function link_html( string $label, string $url, string $css = '' ): string {
		$attrs = array(
			'href' => $url,
			'size' => 'sm',
		);
		if ( '' !== $css ) {
			$attrs['class'] = $css;
		}
		return Ui::button( $label, 'outline', $attrs );
	}

	public static function add_html( string $label, string $url ): string {
		return Ui::button(
			$label,
			'primary',
			array(
				'href' => $url,
				'size' => 'sm',
			)
		);
	}

	public static function builder_html( int $org_id, int $unit_id = 0 ): string {
		if ( ! BuilderLink::available( $org_id ) ) {
			return '';
		}
		return self::link_html( __( 'Open in the builder', 'rooster-lms' ), BuilderLink::url( $org_id, $unit_id ), 'rooster-lms-open-builder' );
	}

	public static function org_step( string $page, string $card, string $slug, array $args = array(), string $help = '', string $notice = '' ): void {
		$orgs = Pickers::org_options( true );
		Card::open( $page, $card, array( 'pin' => false ) );
		if ( '' !== $notice ) {
			echo wp_kses( $notice, Kses::admin() );
		}
		if ( array() === $orgs ) {
			// phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			$add = current_user_can( AdminModule::ORGS_CAP ) ? Ui::button(
				__( 'Add new organisation', 'rooster-lms' ),
				'secondary',
				array(
					'href' => AdminModule::page_url( AdminModule::ORGS_SLUG, array( 'action' => 'new' ) ),
					'size' => 'sm',
				)
			) : '';
			Card::empty_state( __( 'There is no active organisation to add it to.', 'rooster-lms' ), '', $add );
			Card::close();
			return;
		}
		$id      = 'rooster-lms-org-step-' . sanitize_html_class( $slug );
		$options = '';
		foreach ( $orgs as $org_id => $name ) {
			$options .= '<option value="' . esc_attr( (string) $org_id ) . '">' . esc_html( $name ) . '</option>';
		}
		$html = '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '" class="rooster-lms-org-step" id="' . esc_attr( $id . '-form' ) . '">'
			. AdminPost::hidden_get( $slug, array_merge( $args, array( 'action' => 'new' ) ) )
			. Card::rows_html(
				array(
					Field::row(
						__( 'Organisation', 'rooster-lms' ),
						'<select id="' . esc_attr( $id ) . '" name="org" required' . ( '' !== $help ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : '' ) . '>' . $options . '</select>',
						$help,
						array( 'for' => $id )
					),
				)
			)
			. '</form>';
		echo wp_kses( $html, Kses::admin() );
		Card::footer();
		echo wp_kses(
			Ui::button(
				__( 'Continue', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'form' => $id . '-form',
				)
			),
			Kses::admin()
		);
		Card::close();
	}

	public static function not_found( string $page, string $title, string $text, string $back, string $url, string $card = 'not_found' ): void {
		Page::open( $page, array( 'pin' => false ) );
		Card::open(
			$page,
			$card,
			array(
				'pin'   => false,
				'title' => $title,
			)
		);
		Card::empty_state(
			$text,
			'',
			Ui::button(
				$back,
				'secondary',
				array(
					'href' => $url,
					'size' => 'sm',
				)
			)
		);
		Card::close();
		Page::close();
	}
}
