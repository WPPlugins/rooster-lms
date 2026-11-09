<?php

namespace RoosterLMS\H5P\Admin;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\RowHandlers;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\CourseBuilder\NewItem;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\H5P\Engine;
use RoosterLMS\H5P\Libraries;
use RoosterLMS\H5P\Loader;
use RoosterLMS\H5P\Upgrades;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\Rest\DownloadRoute;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Upload;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class ContentsPage {

	public const PAGE = 'interactive_content';

	public const SLUG = 'rooster-lms-h5p';

	public const CAP = 'edit_rooster_lessons';

	public const VIEWS = array( 'all', 'archived' );

	public const UPGRADE_SCRIPT = 'rooster-lms-h5p-content-upgrade';

	public const DUPLICATE = 'rooster_lms_h5p_content_duplicate';
	public const ARCHIVE   = 'rooster_lms_h5p_content_archive';
	public const RESTORE   = 'rooster_lms_h5p_content_restore';
	public const DELETE    = 'rooster_lms_h5p_content_delete';
	public const BULK      = 'rooster_lms_h5p_contents_bulk';
	public const PACKAGE   = 'rooster_lms_h5p_package';

	public const ACTIONS = array(
		self::DUPLICATE => 'duplicate',
		self::ARCHIVE   => 'archive',
		self::RESTORE   => 'restore',
		self::DELETE    => 'delete',
		self::BULK      => 'bulk',
		self::PACKAGE   => 'package',
	);

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public static function view(): string {
		$view = Request::key( 'view' );
		return in_array( $view, self::VIEWS, true ) || 'upgrade' === $view ? $view : 'all';
	}

	public static function export_url( int $id ): string {
		return DownloadRoute::url( 'h5p_export', '/h5p/contents/' . $id . '/export' );
	}

	public static function enqueue(): void {
		if ( self::SLUG !== Request::page() || 'upgrade' !== Request::key( 'view' ) || ! Engine::available() ) {
			return;
		}
		$library = Libraries::find( Request::int( 'library' ) );
		if ( null === $library ) {
			return;
		}
		$versions = array();
		foreach ( Upgrades::available( (int) $library['id'] ) as $version ) {
			$versions[ (string) (int) $version['id'] ] = (string) $version['version'];
		}
		$contents = (int) ( $library['usage']['contents'] ?? 0 );
		if ( array() === $versions || 0 === $contents ) {
			return;
		}
		$url = Loader::url( 'core' );
		$ver = Loader::PLUGIN_VERSION;
		wp_enqueue_style( 'rooster-lms-h5p-admin', $url . 'styles/h5p-admin.css', array(), $ver );
		wp_enqueue_script( 'rooster-lms-h5p-core-jquery', \RoosterLMS\H5P\Player::jquery_shim(), array( 'jquery' ), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- the URL carries the version.
		wp_enqueue_script( 'rooster-lms-h5p-utils', $url . 'js/h5p-utils.js', array( 'rooster-lms-h5p-core-jquery' ), $ver, true );
		wp_enqueue_script( 'rooster-lms-h5p-version', $url . 'js/h5p-version.js', array( 'rooster-lms-h5p-core-jquery' ), $ver, true );
		wp_enqueue_script( self::UPGRADE_SCRIPT, $url . 'js/h5p-content-upgrade.js', array( 'rooster-lms-h5p-utils', 'rooster-lms-h5p-version' ), $ver, true );
		/* translators: %s: number of contents. */
		$plural   = sprintf( _n( '%s content', '%s contents', $contents, 'rooster-lms' ), Format::number( $contents ) );
		$rest     = rest_url( 'rooster-lms/v1/h5p/contents/upgrade' );
		$settings = array(
			'containerSelector' => '#h5p-admin-container',
			'libraryInfo'       => array(
				/* translators: %s: "N contents". */
				'message'             => sprintf( __( 'You are about to upgrade %s. Choose the version to move them to.', 'rooster-lms' ), $plural ),
				'inProgress'          => __( 'Upgrading to %ver…', 'rooster-lms' ),
				'error'               => __( 'An error occurred while processing the parameters:', 'rooster-lms' ),
				'errorData'           => __( 'Could not load the data of library %lib.', 'rooster-lms' ),
				'errorContent'        => __( 'Could not upgrade content %id:', 'rooster-lms' ),
				'errorScript'         => __( 'Could not load the upgrade script of %lib.', 'rooster-lms' ),
				'errorParamsBroken'   => __( 'The parameters are broken.', 'rooster-lms' ),
				'errorLibrary'        => __( 'Missing required library %lib.', 'rooster-lms' ),
				/* translators: %used and %supported are replaced by the H5P upgrade script with library versions; keep them as they are. */
				'errorTooHighVersion' => __( 'The parameters contain %used while only %supported or earlier is supported.', 'rooster-lms' ), // phpcs:ignore WordPress.WP.I18n.UnorderedPlaceholdersText -- H5P's own placeholders, not printf's.
				/* translators: %used is replaced by the H5P upgrade script with a library version; keep it as it is. */
				'errorNotSupported'   => __( 'The parameters contain %used, which is not supported.', 'rooster-lms' ), // phpcs:ignore WordPress.WP.I18n.UnorderedPlaceholdersText -- H5P's own placeholder, not printf's.
				/* translators: %s: "N contents". */
				'done'                => sprintf( __( 'You have upgraded %s.', 'rooster-lms' ), $plural ) . '<br /><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Back to the list', 'rooster-lms' ) . '</a>',
				'library'             => array(
					'name'    => (string) $library['name'],
					'version' => (int) $library['major'] . '.' . (int) $library['minor'],
				),
				'libraryBaseUrl'      => $rest,
				'scriptBaseUrl'       => $url . 'js',
				'buster'              => '?ver=' . rawurlencode( $ver ),
				'versions'            => $versions,
				'contents'            => $contents,
				'buttonLabel'         => __( 'Upgrade', 'rooster-lms' ),
				'infoUrl'             => add_query_arg( 'library_id', (int) $library['id'], $rest ),
				'total'               => $contents,
				'token'               => '',
			),
		);
		wp_add_inline_script(
			self::UPGRADE_SCRIPT,
			'window.H5PAdminIntegration = ' . wp_json_encode( $settings, JSON_HEX_TAG | JSON_HEX_AMP ) . ';window.H5P.jQuery.ajaxPrefilter(function(o,x,j){if(String(o.url||"").indexOf(' . wp_json_encode( rest_url( 'rooster-lms/v1/' ), JSON_HEX_TAG | JSON_HEX_AMP ) . ')===0){j.setRequestHeader("X-WP-Nonce",' . wp_json_encode( wp_create_nonce( 'wp_rest' ), JSON_HEX_TAG | JSON_HEX_AMP ) . ');}});',
			'before'
		);
	}

	public function render(): void {
		AdminPost::require_cap( self::CAP );
		$view = self::view();
		if ( 'upgrade' === $view ) {
			$this->render_upgrade( Request::int( 'library' ) );
			return;
		}
		$counts = self::view_counts();
		Page::open(
			self::PAGE,
			array(
				'class'   => 'rooster-lms-h5p-contents',
				'actions' => self::add_button(),
			)
		);
		if ( ! Engine::available() ) {
			Card::open( self::PAGE, 'list' );
			Card::empty_state( __( 'The Rooster H5P engine is off', 'rooster-lms' ), __( 'Deactivate the H5P plugin to use the engine; Site Health explains the state.', 'rooster-lms' ) );
			Card::close();
			Page::close();
			return;
		}
		$views = StateViews::table(
			self::url(),
			'view',
			array(
				'all'      => array(
					'label' => __( 'All', 'rooster-lms' ),
					'count' => $counts['all'],
				),
				'archived' => array(
					'label' => __( 'Archived', 'rooster-lms' ),
					'count' => $counts['archived'],
				),
			),
			$view
		);
		Card::open( self::PAGE, 'list', array( 'flush' => true ) );
		DataTable::display( ( new ContentsTable() )->with_context( array( 'view' => (int) array_search( $view, self::VIEWS, true ) ) )->with_views( $views ) );
		Card::close();
		$this->import_card();
		Page::close();
	}

	public static function view_counts(): array {
		if ( ! Engine::available() ) {
			return array(
				'all'      => 0,
				'archived' => 0,
			);
		}
		return array(
			'all'      => (int) Engine::contents( array(), 1, 1 )['total'],
			'archived' => (int) Engine::contents( array( 'archived' => true ), 1, 1 )['total'],
		);
	}

	public static function add_button(): string {
		$type = get_post_type_object( PostTypes::LESSON );
		if ( null === $type || ! current_user_can( (string) $type->cap->create_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the lesson type's own create capability.
			return '';
		}
		return Ui::button(
			__( 'Add interactive content', 'rooster-lms' ),
			'primary',
			array(
				'href' => NewItem::url( 'lesson', 'h5p' ),
				'size' => 'sm',
			)
		);
	}

	public static function row_actions( array $row ): array {
		$id    = (int) $row['id'];
		$title = (string) $row['title'];
		if ( null !== ( $row['archived_at'] ?? null ) ) {
			return array(
				RowActions::restore( self::RESTORE, $id, array( 'view' => 'archived' ) ),
				RowActions::delete( self::DELETE, $id, $title, array( 'view' => 'archived' ) ),
			);
		}
		return array(
			RowActions::action( __( 'Duplicate', 'rooster-lms' ), self::DUPLICATE, $id ),
			RowActions::link( __( 'Export (.h5p)', 'rooster-lms' ), self::export_url( $id ), false, 'export' ),
			RowActions::archive( self::ARCHIVE, $id ),
			RowActions::delete( self::DELETE, $id, $title ),
		);
	}

	private function import_card(): void {
		Card::open( self::PAGE, 'import' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" enctype="multipart/form-data" class="rooster-lms-h5p-package" id="rooster-lms-h5p-package-form">';
		echo wp_kses( AdminPost::fields( self::PACKAGE, 0 ), Kses::admin() );
		Upload::field(
			'package',
			array(
				'id'       => 'rooster-lms-h5p-package',
				'accept'   => '.h5p,application/zip,application/octet-stream',
				'types'    => 'H5P',
				'label'    => __( 'Package (.h5p)', 'rooster-lms' ),
				'required' => true,
			)
		);
		echo wp_kses(
			Ui::guidance(
				sprintf(
					/* translators: %s: language code. */
					__( 'The package\'s content types are installed when missing; the content is stored in the language shown now (%s). An exported package of another site imports this way too.', 'rooster-lms' ),
					Names::display_language()
				),
				array( 'question' => __( 'What happens on import?', 'rooster-lms' ) )
			),
			Kses::admin()
		);
		echo '</form>';
		Card::footer();
		echo wp_kses(
			Ui::button(
				__( 'Upload the package', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'form' => 'rooster-lms-h5p-package-form',
				)
			),
			Kses::admin()
		);
		if ( current_user_can( SettingsCards::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			echo wp_kses( '<p class="' . ( Ui::kit_markup() ? 'rooster-admin-card__note' : 'rooster-lms-card__note' ) . '">' . esc_html__( 'The contents of the official H5P plugin are brought over from Settings → Integrations.', 'rooster-lms' ) . ' <a href="' . esc_url( SettingsCards::url() ) . '">' . esc_html__( 'Open Integrations', 'rooster-lms' ) . '</a></p>', Kses::admin() );
		}
		Card::close();
	}

	private function render_upgrade( int $library_id ): void {
		$library = Engine::available() ? Libraries::find( $library_id ) : null;
		Page::open(
			self::PAGE,
			array(
				'record' => null === $library ? __( 'Content type not found', 'rooster-lms' ) : sprintf(
					/* translators: 1: content type title, 2: its version. */
					__( 'Upgrade the contents of %1$s %2$s', 'rooster-lms' ),
					(string) $library['title'],
					(string) $library['version']
				),
				'back'   => self::url(),
				'class'  => 'rooster-lms-h5p-contents',
			)
		);
		Card::open( self::PAGE, 'upgrade', array( 'pin' => false ) );
		if ( null === $library ) {
			Card::empty_state( __( 'Content type not found', 'rooster-lms' ), __( 'It may have been deleted.', 'rooster-lms' ) );
		} elseif ( array() === Upgrades::available( $library_id ) ) {
			Card::empty_state( __( 'No newer version installed', 'rooster-lms' ), __( 'Install a newer version of this content type (from the H5P Hub or a .h5p package) and come back: the contents stay on this version until then.', 'rooster-lms' ) );
		} elseif ( 0 === (int) ( $library['usage']['contents'] ?? 0 ) ) {
			Card::empty_state( __( 'No content uses this version', 'rooster-lms' ), __( 'Nothing to upgrade.', 'rooster-lms' ) );
		} else {
			echo '<div id="h5p-admin-container" class="rooster-lms-h5p-upgrade"><p>' . esc_html__( 'Loading the upgrade tool…', 'rooster-lms' ) . '</p></div>';
			echo '<p class="description">' . esc_html__( 'Each content\'s parameters are converted in your browser by the content type\'s own upgrade script and saved back; the page shows the progress. Keep it open until it reports done.', 'rooster-lms' ) . '</p>';
		}
		Card::close();
		Page::close();
	}

	private static function guard( int $id ): void {
		if ( null !== Engine::content( $id ) && ! Engine::may_edit_content( $id, get_current_user_id() ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN, array( 'reason' => 'ownership' ) );
		}
	}

	public function duplicate(): void {
		RowHandlers::row(
			self::DUPLICATE,
			self::CAP,
			static function ( int $id ): string {
				Engine::duplicate( $id, AdminPost::actor() );
				return 'h5p_content_copied';
			},
			self::url()
		);
	}

	public function archive(): void {
		RowHandlers::row(
			self::ARCHIVE,
			self::CAP,
			static function ( int $id ): string {
				self::guard( $id );
				Engine::archive_content( $id, AdminPost::actor(), true );
				return 'object_archived';
			},
			self::url()
		);
	}

	public function restore(): void {
		RowHandlers::row(
			self::RESTORE,
			self::CAP,
			static function ( int $id ): string {
				self::guard( $id );
				Engine::archive_content( $id, AdminPost::actor(), false );
				return 'object_restored';
			},
			self::url( array( 'view' => 'archived' ) )
		);
	}

	public function delete(): void {
		RowHandlers::delete(
			self::DELETE,
			self::CAP,
			static function ( int $id ): void {
				self::guard( $id );
				Engine::delete( $id, AdminPost::actor() );
			},
			self::url(),
			static function ( int $id ): string {
				$content = Engine::content( $id );
				return null !== $content && null === ( $content['archived_at'] ?? null ) && 0 === (int) ( $content['usage']['units'] ?? 0 ) && 0 === (int) ( $content['usage']['posts'] ?? 0 ) ? self::ARCHIVE : '';
			}
		);
	}

	public function bulk(): void {
		RowHandlers::bulk(
			self::BULK,
			self::CAP,
			array(
				Bulk::ARCHIVE => static function ( int $id ): void {
					self::guard( $id );
					Engine::archive_content( $id, AdminPost::actor(), true );
				},
				Bulk::RESTORE => static function ( int $id ): void {
					self::guard( $id );
					Engine::archive_content( $id, AdminPost::actor(), false );
				},
				Bulk::DELETE  => static function ( int $id ): void {
					self::guard( $id );
					Engine::delete( $id, AdminPost::actor() );
				},
			),
			self::url()
		);
	}

	public function package(): void {
		AdminPost::verify( self::PACKAGE, self::CAP );
		$back = self::url();
		$file = Request::posted_upload( 'package' );
		$tmp  = (string) ( $file['tmp_name'] ?? '' );
		$name = strtolower( (string) ( $file['name'] ?? '' ) );
		if ( '' === $tmp || ! is_uploaded_file( $tmp ) || (int) ( $file['size'] ?? 0 ) > wp_max_upload_size() || ! str_ends_with( $name, '.h5p' ) ) {
			AdminPost::redirect( $back, 'h5p_bad_file' );
		}
		$result = AdminPost::attempt(
			static function () use ( $tmp ): string {
				Engine::import_package( $tmp, AdminPost::actor(), Names::display_language() );
				return 'h5p_package_imported';
			},
			array( 'package' => 'h5p_bad_file' )
		);
		AdminPost::redirect( $back, $result[0], $result[1] );
	}
}
