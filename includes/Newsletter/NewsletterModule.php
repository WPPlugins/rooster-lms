<?php

namespace RoosterLMS\Newsletter;

defined( 'ABSPATH' ) || exit;

final class NewsletterModule {

	private static bool $registered = false;

	private static bool $hooked = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		if ( did_action( 'plugins_loaded' ) ) {
			self::hook();
			return;
		}
		add_action( 'plugins_loaded', array( self::class, 'hook' ), 20 );
	}

	public static function loaded(): bool {
		return class_exists( '\Newsletter', false ) && defined( 'NEWSLETTER_VERSION' );
	}

	public static function active(): bool {
		return self::$hooked;
	}

	public static function hook(): void {
		if ( self::$hooked || ! self::loaded() ) {
			return;
		}
		self::$hooked = true;
		add_filter( 'newsletter_blocks_dir', array( self::class, 'blocks_dir' ) );
		add_action( 'newsletter_register_blocks', array( self::class, 'register_block' ) );
		add_filter( 'newsletter_message', array( RsvpTags::class, 'message' ), 20, 3 );
		add_filter( 'newsletter_view_message', array( RsvpTags::class, 'view' ), 20 );
	}

	public static function blocks_dir_path(): string {
		return ROOSTER_LMS_DIR . 'includes/Newsletter/blocks';
	}

	public static function block_dir(): string {
		return self::blocks_dir_path() . '/' . EventsBlock::ID;
	}

	public static function blocks_dir( $dirs ) {
		if ( ! is_array( $dirs ) || function_exists( 'tnp_register_block' ) ) {
			return $dirs;
		}
		$dirs[] = self::blocks_dir_path();
		return $dirs;
	}

	public static function register_block(): void {
		if ( function_exists( 'tnp_register_block' ) ) {
			tnp_register_block( self::block_dir() );
		}
	}

	public static function panel_note(): string {
		if ( ! self::loaded() ) {
			return '';
		}
		return __( 'In a newsletter: add the block "Rooster LMS events" in The Newsletter Plugin\'s composer and choose this invitation; every subscriber then gets personal answer buttons.', 'rooster-lms' );
	}

	public static function reset(): void {
		self::$registered = false;
		self::$hooked     = false;
	}
}
