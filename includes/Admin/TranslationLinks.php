<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Translations;

defined( 'ABSPATH' ) || exit;

final class TranslationLinks {

	public const ACTION = 'rooster_lms_translation';

	public const MODES = array( 'copy', 'plugin' );

	private static array $can_create = array();

	private static array $links = array();

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	public static function mode(): string {
		return 'plugin' === Settings::get( 'translation_create' ) ? 'plugin' : 'copy';
	}

	public static function url( int $post_id, string $lang ): string {
		$lang = Language::normalize( $lang );
		$key                   = get_current_user_id() . ':' . wp_get_session_token() . ':' . wp_nonce_tick( self::ACTION );
		self::$links[ $key ] ??= array( admin_url( 'admin-post.php' ), wp_create_nonce( self::ACTION ) );
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'post'     => $post_id,
				'lang'     => $lang,
				'_wpnonce' => self::$links[ $key ][1],
			),
			self::$links[ $key ][0]
		);
	}

	public static function can( int $post_id ): bool {
		return self::can_create( (string) get_post_type( $post_id ) ) && current_user_can( 'edit_post', $post_id );
	}

	public static function can_create( string $post_type ): bool {
		$key = Providers::current()->id() . ':' . get_current_user_id() . ':' . $post_type;
		if ( ! isset( self::$can_create[ $key ] ) ) {
			$type                     = in_array( $post_type, Translations::POST_TYPES, true ) ? get_post_type_object( $post_type ) : null;
			self::$can_create[ $key ] = 'none' !== Providers::current()->id() && null !== $type && current_user_can( (string) $type->cap->create_posts ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the post type's own create capability.
		}
		return self::$can_create[ $key ];
	}

	public static function label( string $lang ): string {
		$name   = Names::native_name( Language::normalize( $lang ) );
		$plugin = self::plugin_name();
		if ( 'plugin' === self::mode() && '' !== $plugin ) {
			/* translators: 1: language name, e.g. "English"; 2: the translation plugin, "WPML" or "Polylang". */
			return sprintf( __( 'Translate into %1$s in %2$s…', 'rooster-lms' ), $name, $plugin );
		}
		/* translators: %s: language name, e.g. "English". */
		return sprintf( __( 'Create the %s version', 'rooster-lms' ), $name );
	}

	public static function chip( int $post_id, string $lang, string $css_class ): string {
		$lang  = Language::normalize( $lang );
		$label = self::label( $lang );
		return '<a class="' . esc_attr( $css_class . ' rooster-lms-lang-new is-missing' ) . '" href="' . esc_url( self::url( $post_id, $lang ) ) . '" title="' . esc_attr( $label ) . '" aria-label="' . esc_attr( $label ) . '" data-lang="' . esc_attr( $lang ) . '">+ ' . esc_html( strtoupper( Language::primary( $lang ) ) ) . '</a>';
	}

	public static function designer_links( int $post_id, string $surface = 'admin' ): array {
		$langs = Names::languages();
		if ( 'admin' !== $surface || $post_id <= 0 || count( $langs ) < 2 || ! self::can( $post_id ) ) {
			return array();
		}
		$have = array();
		foreach ( Providers::current()->post_translations( $post_id ) as $code => $other ) {
			if ( (int) $other > 0 && 'trash' !== get_post_status( (int) $other ) ) {
				$have[ Language::normalize( (string) $code ) ] = true;
			}
		}
		$out = array();
		foreach ( $langs as $lang ) {
			if ( ! isset( $have[ $lang ] ) ) {
				$out[] = array(
					'code'  => $lang,
					'label' => self::label( $lang ),
					'url'   => self::url( $post_id, $lang ),
				);
			}
		}
		return $out;
	}

	public static function open_url( int $post_id ): string {
		$post = get_post( $post_id );
		$user = get_current_user_id();
		if ( ! $post instanceof \WP_Post ) {
			return admin_url( 'post.php?post=' . $post_id . '&action=edit' );
		}
		list( $block, $designer ) = \RoosterLMS\CourseBuilder\EditorPreference::post_urls( $post, $user );
		$url                      = \RoosterLMS\CourseBuilder\EditorPreference::url( $user, $block, $designer );
		if ( '' !== $url && $url === $designer ) {
			$lang = \RoosterLMS\I18n\Providers::current()->post_language( $post_id );
			$url  = '' !== $lang ? add_query_arg( 'lang', $lang, $url ) : $url;
		}
		return '' !== $url ? $url : admin_url( 'post.php?post=' . $post_id . '&action=edit' );
	}

	public static function plugin_url( int $post_id, string $lang ): string {
		$type = (string) get_post_type( $post_id );
		if ( '' === $type ) {
			return '';
		}
		$provider = Providers::current();
		$code     = $provider->plugin_code( Language::normalize( $lang ) );
		if ( 'wpml' === $provider->id() ) {
			$trid = apply_filters( 'wpml_element_trid', null, $post_id, 'post_' . $type ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own filter.
			return $trid ? add_query_arg(
				array(
					'post_type'   => $type,
					'trid'        => (int) $trid,
					'lang'        => $code,
					'source_lang' => $provider->plugin_code( Language::normalize( $provider->post_language( $post_id ) ) ),
				),
				admin_url( 'post-new.php' )
			) : '';
		}
		if ( 'polylang' === $provider->id() ) {
			return add_query_arg(
				array(
					'post_type' => $type,
					'from_post' => $post_id,
					'new_lang'  => $code,
					'_wpnonce'  => wp_create_nonce( 'new-post-translation' ),
				),
				admin_url( 'post-new.php' )
			);
		}
		return '';
	}

	public static function handle(): void {
		Request::check_referer( self::ACTION );
		$post_id = Request::posted_int( 'post' );
		$lang    = Language::normalize( Request::posted_key( 'lang' ) );
		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$existing = Translations::version( $post_id, $lang );
		if ( $existing > 0 && 'trash' !== get_post_status( $existing ) ) {
			self::go( current_user_can( 'edit_post', $existing ) ? self::open_url( $existing ) : self::back() );
		}
		if ( 'plugin' === self::mode() && $existing <= 0 ) {
			$target = self::plugin_url( $post_id, $lang );
			if ( '' !== $target ) {
				self::go( $target );
			}
		}
		try {
			$new = Translations::create( $post_id, $lang, Actor::admin( get_current_user_id() ) );
		} catch ( DomainError $e ) {
			Notices::set_detail( $e->error->value, array( 'message' => self::why( $e, $lang ) ) );
			self::go( Notices::url( self::back(), $e->error->value ) );
		}
		self::go( self::open_url( $new ) );
	}

	public static function why( DomainError $e, string $lang ): string {
		$reason = (string) ( $e->data['reason'] ?? '' );
		return match ( true ) {
			/* translators: %s: language name, e.g. "English". */
			'trashed' === $reason => sprintf( __( 'The %s version is in the Trash: restore it there to work on it again.', 'rooster-lms' ), Names::native_name( $lang ) ),
			'no_plugin' === $reason => __( 'Language versions need WPML or Polylang.', 'rooster-lms' ),
			'language' === $reason => __( 'That language is not one of the site\'s languages.', 'rooster-lms' ),
			'no_language' === $reason => __( 'The translation plugin has not given this post a language yet. Save it once, then try again.', 'rooster-lms' ),
			'not_linked' === $reason => __( 'The translation plugin did not link the new version, so it was not kept.', 'rooster-lms' ),
			'post' === $reason => __( 'WordPress did not save the new version.', 'rooster-lms' ),
			ErrorCode::FORBIDDEN === $e->error => __( 'You may not add posts of this kind.', 'rooster-lms' ),
			default => '',
		};
	}

	public static function plugin_name(): string {
		return match ( Providers::current()->id() ) {
			'wpml' => 'WPML',
			'polylang' => 'Polylang',
			default => '',
		};
	}

	private static function back(): string {
		$back = wp_validate_redirect( (string) wp_get_referer(), admin_url() );
		return remove_query_arg( array_merge( array( Notices::ARG ), Request::COUNT_ARGS ), $back );
	}

	private static function go( string $url ): never {
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( $url ), 302 );
		exit;
	}
}
