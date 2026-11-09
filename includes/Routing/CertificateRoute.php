<?php

namespace RoosterLMS\Routing;

use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Render\CertificateVerify;
use RoosterLMS\Certificates\Certificate;
use RoosterLMS\Certificates\CertificateCode;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class CertificateRoute {

	public const VAR = 'rooster_lms_certificate';

	private static bool $registered = false;

	private static ?Certificate $certificate = null;

	private static bool $requested = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'init', array( self::class, 'add_rewrite_rules' ), 4 );
		add_filter( 'query_vars', array( $this, 'query_vars' ), 10, 1 );
		add_filter( 'request', array( $this, 'resolve' ), 10, 1 );
		add_filter( 'posts_pre_query', array( $this, 'skip_main_query' ), 10, 2 );
		add_filter( 'rooster_lms_listing_guard_applies', array( $this, 'guard_applies' ), 10, 2 );
		add_action( 'template_redirect', array( $this, 'serve' ), 0 );
		add_filter( 'wp_robots', array( $this, 'robots' ), 10, 1 );
	}

	public static function add_rewrite_rules(): void {
		$base = trim( Settings::base( 'certificate_base' ), '/' );
		if ( '' === $base ) {
			return;
		}
		add_rewrite_rule( '^' . preg_quote( $base, '#' ) . '/([^/]+)/?$', 'index.php?' . self::VAR . '=$matches[1]', 'top' );
	}

	public function query_vars( $vars ) {
		if ( is_array( $vars ) && ! in_array( self::VAR, $vars, true ) ) {
			$vars[] = self::VAR;
		}
		return $vars;
	}

	public function resolve( $query_vars ) {
		self::$certificate = null;
		self::$requested   = false;
		if ( ! is_array( $query_vars ) || ! isset( $query_vars[ self::VAR ] ) ) {
			return $query_vars;
		}
		self::$requested = true;
		$raw             = is_scalar( $query_vars[ self::VAR ] ) ? rawurldecode( (string) $query_vars[ self::VAR ] ) : '';
		$code            = CertificateCode::lookup( $raw );
		$certificate     = null === $code ? null : Services::certificate_repo()->by_code( $code );
		if ( null === $certificate ) {
			return array( 'error' => '404' );
		}
		self::$certificate = $certificate;
		return array( self::VAR => $certificate->code );
	}

	public function skip_main_query( $posts, $query ) {
		if ( null !== $posts || null === self::$certificate || ! $query instanceof \WP_Query || ! $query->is_main_query() ) {
			return $posts;
		}
		$query->found_posts   = 0;
		$query->max_num_pages = 0;
		return array();
	}

	public function guard_applies( $applies, $query ) {
		if ( null !== self::$certificate && $query instanceof \WP_Query && $query->is_main_query() ) {
			return false;
		}
		return $applies;
	}

	public function serve(): void {
		$page = self::response();
		if ( null === $page ) {
			return;
		}
		Interactivity::no_page_cache();
		if ( ! headers_sent() ) {
			status_header( 200 );
			nocache_headers();
			header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
			header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
			header( 'Referrer-Policy: no-referrer' );
		}
		self::output( $page['page'] );
		exit;
	}

	public function robots( $robots ) {
		if ( self::$requested && is_array( $robots ) ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}
		return $robots;
	}

	public static function response(): ?array {
		$certificate = self::$certificate;
		if ( null === $certificate ) {
			return null;
		}
		$viewer   = get_current_user_id();
		$lang     = Language::normalize( Switcher::current() );
		$renderer = Services::certificate_renderer();
		$print    = self::may_print( $viewer, $certificate );
		if ( $print ) {
			if ( $certificate->is_attendance() ) {
				/* translators: %s: live event title. */
				$title = sprintf( __( 'Certificate of attendance: %s', 'rooster-lms' ), $renderer->event_title( $certificate, $lang ) );
			} else {
				$course = (string) ( Services::posts()->titles( ObjectType::COURSE, array( $certificate->course_id ), $lang )[ $certificate->course_id ]['title'] ?? '' );
				/* translators: %s: course title. */
				$title = sprintf( __( 'Certificate: %s', 'rooster-lms' ), $course );
			}
			$design = $renderer->design( $certificate, $lang );
			$page   = array(
				'mode'     => 'print',
				'title'    => $title,
				'lang'     => $lang,
				'body'     => $renderer->render( $certificate, $lang ),
				'back'     => '',
				'design'   => $design,
				'elements' => $renderer->design_elements( $certificate, $lang, $design ),
			);
		} else {
			$page = array(
				'mode'  => 'card',
				'title' => __( 'Certificate verification', 'rooster-lms' ),
				'lang'  => $lang,
				'body'  => CertificateVerify::card( $renderer->verification( $certificate, $lang ) ),
				'back'  => '',
			);
		}
		return array(
			'mode'        => $page['mode'],
			'page'        => $page,
			'certificate' => $certificate,
		);
	}

	public static function may_print( int $viewer, Certificate $certificate ): bool {
		if ( $viewer <= 0 || 'revoked' === $certificate->status() ) {
			return false;
		}
		if ( $viewer === $certificate->user_id || user_can( $viewer, 'manage_options' ) ) {
			return true;
		}
		$scope = OrgScope::for_user( $viewer );
		return $scope->is_site_wide() || ( $certificate->org_id > 0 && $scope->can_manage( $certificate->org_id ) );
	}

	public static function output( array $rooster_lms_page ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- read by the included template.
		$file = locate_template( array( 'rooster-lms/certificate/page.php' ) );
		$file = '' !== $file ? $file : ROOSTER_LMS_DIR . 'templates/certificate/page.php';
		include $file;
	}

	public static function reset(): void {
		self::$certificate = null;
		self::$requested   = false;
	}
}
