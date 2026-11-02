<?php

namespace RoosterLMS\UI;

defined( 'ABSPATH' ) || exit;

final class PageCaches {

	public const DOCKS = array( Dock::NAV, LessonDock::COURSE_KEY );

	public const OPTION = 'rooster_lms_page_cache_cookies';

	public function register(): void {
		add_filter( 'rocket_cache_dynamic_cookies', array( self::class, 'cookies' ) );
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'undelayed' ) );
		add_filter( 'rooster/used_css/safelist', array( self::class, 'used_css_safelist' ) );
		add_filter( 'rooster/performance/delay_keep', array( self::class, 'theme_undelayed' ) );
		add_action( 'admin_init', array( self::class, 'sync' ) );
	}

	public static function names(): array {
		return array_map( static fn( string $key ): string => 'rooster_lms_dock_' . $key, self::DOCKS );
	}

	public static function cookies( $cookies ): array {
		return array_values( array_unique( array_merge( is_array( $cookies ) ? $cookies : array(), self::names() ) ) );
	}

	public static function theme_undelayed( $roots ): array {
		$roots = array_values( array_map( 'strval', (array) $roots ) );
		foreach ( array( Assets::DOCK, \RoosterLMS\Display\View::HANDLE ) as $handle ) {
			if ( wp_script_is( $handle, 'enqueued' ) ) {
				$roots[] = $handle;
			}
		}
		return $roots;
	}

	public static function undelayed( $patterns ): array {
		$patterns   = is_array( $patterns ) ? array_values( $patterns ) : array();
		foreach ( array( 'dock.js', 'course-page.js' ) as $file ) {
			$patterns[] = (string) wp_parse_url( plugins_url( 'assets/ui/' . $file, ROOSTER_LMS_FILE ), PHP_URL_PATH );
		}
		$patterns[] = (string) wp_parse_url( plugins_url( 'build/blocks/course-grid/view.js', ROOSTER_LMS_FILE ), PHP_URL_PATH );
		$patterns[] = 'window.roosterLmsCoursePage';
		return $patterns;
	}

	public static function used_css_safelist( $patterns ): array {
		$patterns   = is_array( $patterns ) ? array_values( $patterns ) : array();
		$patterns[] = '/^is-(pinned|folded|collapsed|live|busy|bulk|below|disabled|sorting|summary-(start|open|dismissed))$/';
		$patterns[] = '/^rooster-lms-(dock--(floating|left|right|fixed)|table--compact|tip--pop)$/';
		return $patterns;
	}

	public static function sync(): void {
		if ( ! function_exists( 'rocket_generate_config_file' ) ) {
			return;
		}
		$want = implode( ',', self::names() );
		if ( get_option( self::OPTION ) === $want ) {
			return;
		}
		update_option( self::OPTION, $want, true );
		rocket_generate_config_file();
	}
}
