<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Admin\Request;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\UI\Output;

defined( 'ABSPATH' ) || exit;

final class Editor {

	public const NONCE_ACTION = 'rooster_lms_h5p_editor';

	public const SCRIPT = 'rooster-lms-h5p-editor';
	public const STYLE  = 'rooster-lms-h5p-editor';

	private static ?\H5peditor $editor = null;

	private static bool $hooked = false;

	private static bool $enqueued = false;

	public static function instance(): \H5peditor {
		Runtime::ensure();
		if ( ! Loader::load_editor() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'engine_unavailable' ) );
		}
		if ( null === self::$editor ) {
			self::$editor = new \H5peditor( Runtime::core(), new EditorStorage(), new EditorAjax() );
		}
		return self::$editor;
	}

	public static function reset(): void {
		self::$editor = null;
	}

	public static function hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;
		add_action( 'admin_enqueue_scripts', array( self::class, 'maybe_enqueue' ), 30 );
		add_action( 'admin_print_footer_scripts', array( self::class, 'print_integration' ), 1 );
	}

	public static function maybe_enqueue(): void {
		if ( ! Engine::available() ) {
			return;
		}
		$builder  = wp_script_is( \RoosterLMS\CourseBuilder\Script::HANDLE, 'enqueued' );
		$screen   = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$quiz     = null !== $screen && \RoosterLMS\Content\PostTypes::QUIZ === (string) $screen->post_type && $screen->is_block_editor();
		$designer = null !== $screen && str_contains( (string) $screen->id, 'rooster-lms-question-banks' );
		if ( $builder || $quiz || $designer ) {
			self::enqueue();
		}
	}

	public static function enqueue(): void {
		$asset_file = ROOSTER_LMS_DIR . 'build/h5p/editor.asset.php';
		$asset      = file_exists( $asset_file ) ? (array) include $asset_file : array();
		$version    = (string) ( $asset['version'] ?? ROOSTER_LMS_VERSION );
		if ( ! wp_script_is( self::SCRIPT, 'registered' ) ) {
			wp_register_script( self::SCRIPT, plugins_url( 'build/h5p/editor.js', ROOSTER_LMS_FILE ), array_values( array_unique( array_merge( (array) ( $asset['dependencies'] ?? array() ), array( 'jquery' ), Player::JQUERY_UI ) ) ), $version, true );
			wp_register_style( self::STYLE, plugins_url( 'assets/css/h5p-editor.css', ROOSTER_LMS_FILE ), array(), \RoosterLMS\UI\Assets::ver( '../css/h5p-editor.css' ) );
		}
		wp_enqueue_script( self::SCRIPT );
		wp_enqueue_style( self::STYLE );
		self::$enqueued = true;
	}

	public static function prints(): bool {
		return self::$enqueued && Engine::available();
	}

	public static function print_integration(): void {
		if ( ! self::prints() ) {
			return;
		}
		self::$enqueued = false;
		$lang           = \RoosterLMS\I18n\Switcher::current();
		try {
			$integration           = Player::integration();
			$integration['editor'] = self::integration( null, $lang );
		} catch ( DomainError $e ) {
			unset( $e );
			return;
		}
		wp_print_inline_script_tag( 'window.H5PIntegration = ' . wp_json_encode( $integration, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', array( 'id' => 'rooster-lms-h5p-integration' ) );
	}

	public static function assets( string $lang ): array {
		Runtime::ensure();
		Loader::load_editor();
		$core    = Player::core_assets();
		$url     = Loader::url( 'editor' );
		$ver     = '?ver=' . rawurlencode( Loader::PLUGIN_VERSION );
		$scripts = $core['scripts'];
		$styles  = $core['styles'];
		foreach ( \H5peditor::$styles as $style ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- the vendored editor's property.
			$styles[] = $url . $style . $ver;
		}
		foreach ( \H5peditor::$scripts as $script ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- the vendored editor's property.
			$scripts[] = $url . $script . $ver;
		}
		$code      = strtolower( substr( preg_replace( '/[^A-Za-z-]/', '', $lang ), 0, 10 ) );
		$language  = is_readable( Loader::dir( 'editor' ) . 'language/' . $code . '.js' ) ? $code : 'en';
		$scripts[] = $url . 'language/' . $language . '.js' . $ver;
		return array(
			'scripts' => $scripts,
			'styles'  => $styles,
		);
	}

	public static function integration( ?int $content_id, string $lang ): array {
		Runtime::ensure();
		Loader::load_editor();
		$validator = new \H5PContentValidator( Runtime::framework(), Runtime::core() );
		$assets    = self::assets( $lang );
		$out       = array(
			'filesPath'          => Paths::url( 'editor' ),
			'fileIcon'           => array(
				'path'   => Loader::url( 'editor' ) . 'images/binary-file.png',
				'width'  => 50,
				'height' => 50,
			),
			'ajaxPath'           => rest_url( 'rooster-lms/v1/h5p/editor/' ),
			'libraryUrl'         => Loader::url( 'editor' ),
			'copyrightSemantics' => $validator->getCopyrightSemantics(),
			'metadataSemantics'  => $validator->getMetadataSemantics(),
			'assets'             => array(
				'css' => $assets['styles'],
				'js'  => $assets['scripts'],
			),
			'deleteMessage'      => __( 'Are you sure you wish to delete this content?', 'rooster-lms' ),
			'apiVersion'         => \H5PCore::$coreApi, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- the vendored core's property.
			'language'           => $lang,
			'enableContentHub'   => false,
			'nonce'              => wp_create_nonce( 'wp_rest' ),
			'token'              => wp_create_nonce( self::NONCE_ACTION ),
			'contentsUrl'        => Paths::url( 'content' ),
			'content'            => null,
		);
		if ( null !== $content_id ) {
			$row = Contents::row( $content_id );
			if ( null === $row || null !== $row['archived_at'] ) {
				DomainError::raise( ErrorCode::NOT_FOUND, array( 'content' => $content_id ) );
			}
			$out['nodeVersionId'] = $content_id;
			$out['content']       = self::content_for_editor( $row );
		}
		return $out;
	}

	public static function content_for_editor( array $row ): array {
		$metadata = array( 'title' => (string) $row['title'] );
		foreach ( array(
			'authors'          => 'authors',
			'source'           => 'source',
			'year_from'        => 'yearFrom',
			'year_to'          => 'yearTo',
			'license'          => 'license',
			'license_version'  => 'licenseVersion',
			'license_extras'   => 'licenseExtras',
			'author_comments'  => 'authorComments',
			'changes'          => 'changes',
			'default_language' => 'defaultLanguage',
			'a11y_title'       => 'a11yTitle',
		) as $column => $key ) {
			if ( isset( $row[ $column ] ) && '' !== (string) $row[ $column ] ) {
				$metadata[ $key ] = in_array( $column, array( 'authors', 'changes' ), true ) ? json_decode( (string) $row[ $column ] ) : $row[ $column ];
			}
		}
		return array(
			'id'       => (int) $row['id'],
			'library'  => (string) $row['library_name'] . ' ' . (int) $row['major_version'] . '.' . (int) $row['minor_version'],
			'title'    => (string) $row['title'],
			'params'   => (string) $row['parameters'],
			'metadata' => $metadata,
		);
	}

	public static function action( string $endpoint, array $args = array(), array $post = array() ): \WP_REST_Response {
		$editor = self::instance();
		$before = http_response_code();
		set_error_handler( static fn( int $no, string $message ): bool => str_contains( $message, 'Cannot modify header information' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- scoped to the vendored call below.
		try {
			$body = Output::capture(
				static function () use ( $editor, $endpoint, $args, $post ): void {
					Request::with_posted( $post, static fn() => $editor->ajax->action( $endpoint, ...$args ) );
				}
			);
		} finally {
			restore_error_handler();
		}
		$status = http_response_code();
		$status = is_int( $status ) && $status >= 400 ? $status : 200;
		if ( $before !== $status ) {
			http_response_code( is_int( $before ) ? $before : 200 );
		}
		$data = json_decode( $body, true );
		if ( null === $data && 'null' !== trim( $body ) ) {
			$data = array(
				'success' => '' !== trim( $body ),
				'raw'     => $body,
			);
		}
		return new \WP_REST_Response( $data, $status );
	}

	public static function save( ?int $content_id, string $library, array|string $parameters, array $metadata, Actor $actor, string $lang ): int {
		$old = null !== $content_id ? Contents::row( $content_id ) : null;
		$id  = Contents::save( $content_id, $library, $parameters, $metadata, $actor, $lang );
		$row = Contents::row( $id );
		if ( null === $row ) {
			return $id;
		}
		$editor      = self::instance();
		$new_library = array(
			'machineName'  => (string) $row['library_name'],
			'majorVersion' => (int) $row['major_version'],
			'minorVersion' => (int) $row['minor_version'],
		);
		$old_library = null === $old ? null : array(
			'name'         => (string) $old['library_name'],
			'majorVersion' => (int) $old['major_version'],
			'minorVersion' => (int) $old['minor_version'],
		);
		$editor->processParameters( $id, $new_library, json_decode( (string) $row['parameters'] ), $old_library, null === $old ? null : json_decode( (string) $old['parameters'] ) );
		return $id;
	}
}
