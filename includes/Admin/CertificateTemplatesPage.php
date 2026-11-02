<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Tables\CertTemplatesTable;
use RoosterLMS\Certificates\CertTemplateKind;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Tabs;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class CertificateTemplatesPage {

	public const PAGE = 'certificate_templates';

	public const CAP = 'edit_rooster_certificate_tpls';

	public const VIEW_ARG = 'status';

	public const KIND_ARG = 'rl_kind';

	public const TRASH   = 'rooster_lms_cert_tpl_trash';
	public const RESTORE = 'rooster_lms_cert_tpl_restore';
	public const DELETE  = 'rooster_lms_cert_tpl_delete';
	public const BULK    = 'rooster_lms_cert_tpls_bulk';

	public const ACTIONS = array(
		self::TRASH   => 'trash',
		self::RESTORE => 'restore',
		self::DELETE  => 'delete',
		self::BULK    => 'bulk',
	);

	public static function tabs(): array {
		return array(
			'courses' => __( 'Courses', 'rooster-lms' ),
			'events'  => __( 'Live events', 'rooster-lms' ),
		);
	}

	public static function kind_of_tab( string $tab ): CertTemplateKind {
		return 'events' === $tab ? CertTemplateKind::ATTENDANCE : CertTemplateKind::COURSE;
	}

	public static function create_cap(): string {
		$type = get_post_type_object( PostTypes::CERTIFICATE_TPL );
		return null !== $type ? (string) $type->cap->create_posts : self::CAP;
	}

	public static function url( CertTemplateKind $kind = CertTemplateKind::COURSE, string $view = 'published', array $args = array() ): string {
		if ( CertTemplateKind::ATTENDANCE === $kind ) {
			$args['tab'] = 'events';
		}
		if ( 'published' !== $view && isset( CertTemplatesTable::VIEW_IDS[ $view ] ) ) {
			$args[ self::VIEW_ARG ] = $view;
		}
		return AdminModule::page_url( AdminModule::CERT_TEMPLATES_SLUG, $args );
	}

	public static function view(): string {
		$view = Request::key( self::VIEW_ARG );
		return isset( CertTemplatesTable::VIEW_IDS[ $view ] ) ? $view : 'published';
	}

	public function render(): void {
		AdminPost::require_cap( self::CAP );
		$tab  = Tabs::current( self::tabs(), array( 'default' => 'courses' ) );
		$kind = self::kind_of_tab( $tab );
		$view = self::view();
		$add  = '';
		if ( current_user_can( self::create_cap() ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the template type's own create capability.
			$add = Ui::button(
				CertTemplateKind::ATTENDANCE === $kind ? __( 'Add attendance template', 'rooster-lms' ) : __( 'Add course template', 'rooster-lms' ),
				'primary',
				array(
					'href' => CertTemplatesTable::new_url( $kind ),
					'size' => 'sm',
				)
			);
		}
		Page::open(
			self::PAGE,
			array(
				'class'   => 'rooster-lms-cert-templates',
				'actions' => $add,
			)
		);
		Tabs::strip( self::PAGE, self::tabs(), $tab, array( 'label' => __( 'Certificate templates sections', 'rooster-lms' ) ) );
		$counts = CertTemplatesTable::view_counts( $kind );
		$views  = StateViews::table(
			self::url( $kind ),
			self::VIEW_ARG,
			array(
				'published' => array(
					'label' => __( 'Published', 'rooster-lms' ),
					'count' => $counts['published'],
				),
				'draft'     => array(
					'label' => __( 'Drafts', 'rooster-lms' ),
					'count' => $counts['draft'],
				),
				'trash'     => array(
					'label' => __( 'Trash', 'rooster-lms' ),
					'count' => $counts['trash'],
				),
			),
			$view
		);
		Card::open( self::PAGE, 'events' === $tab ? 'events_list' : 'list', array( 'flush' => true ) );
		DataTable::display( ( new CertTemplatesTable() )->with_context( CertTemplatesTable::context_of( $kind, $view ) )->with_views( $views ) );
		Card::close();
		Page::close();
	}

	private static function posts_of( int $template_id ): array {
		$posts = array_values( Services::cert_templates()->posts_of( $template_id ) );
		if ( array() === $posts ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $posts;
	}

	private static function authorise( array $posts, string $cap ): void {
		foreach ( $posts as $post_id ) {
			if ( ! current_user_can( $cap, $post_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- edit_post or delete_post.
				DomainError::raise( ErrorCode::FORBIDDEN );
			}
		}
	}

	public static function trash_template( int $template_id ): void {
		$posts = self::posts_of( $template_id );
		self::authorise( $posts, 'delete_post' );
		foreach ( $posts as $post_id ) {
			if ( 'trash' !== get_post_status( $post_id ) ) {
				wp_trash_post( $post_id );
			}
		}
	}

	public static function restore_template( int $template_id ): void {
		$posts = self::posts_of( $template_id );
		self::authorise( $posts, 'edit_post' );
		foreach ( $posts as $post_id ) {
			if ( 'trash' === get_post_status( $post_id ) ) {
				wp_untrash_post( $post_id );
			}
		}
	}

	public static function delete_template( int $template_id ): void {
		$posts = self::posts_of( $template_id );
		self::authorise( $posts, 'delete_post' );
		foreach ( $posts as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		Services::reset();
	}

	private static function back(): string {
		return AdminPost::back( self::url() );
	}

	public function trash(): void {
		$id     = AdminPost::verify( self::TRASH, self::CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				self::trash_template( $id );
				return 'object_trashed';
			}
		);
		if ( 'object_trashed' === $result[0] ) {
			self::undo_detail( 'object_trashed', array( $id ) );
		}
		AdminPost::redirect( self::back(), $result[0] );
	}

	public function restore(): void {
		$id     = AdminPost::verify( self::RESTORE, self::CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				self::restore_template( $id );
				return 'object_restored';
			}
		);
		AdminPost::redirect( self::back(), $result[0] );
	}

	public function delete(): void {
		$id     = AdminPost::verify( self::DELETE, self::CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				self::delete_template( $id );
				return 'object_deleted';
			}
		);
		AdminPost::redirect( self::back(), $result[0] );
	}

	public function bulk(): void {
		$request = Bulk::read( self::BULK, self::CAP );
		$outcome = new BulkOutcome( self::BULK );
		$verbs   = array(
			Bulk::TRASH   => 'trashed',
			Bulk::RESTORE => 'restored',
			Bulk::DELETE  => 'deleted',
		);
		$back    = self::back();
		if ( ! isset( $verbs[ $request['op'] ] ) || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		$call = match ( $request['op'] ) {
			Bulk::TRASH => static fn( int $i ) => self::trash_template( $i ),
			Bulk::RESTORE => static fn( int $i ) => self::restore_template( $i ),
			default => static fn( int $i ) => self::delete_template( $i ),
		};
		$done = array();
		foreach ( $request['ids'] as $id ) {
			if ( $outcome->apply( $id, $call, '#' . $id ) ) {
				$done[] = $id;
			}
		}
		list( $key, $counts ) = $outcome->finish( $verbs[ $request['op'] ], '' );
		if ( Bulk::TRASH === $request['op'] && array() !== $done && count( $done ) === count( $request['ids'] ) ) {
			self::undo_detail( $key, $done );
		}
		AdminPost::redirect( $back, $key, $counts );
	}

	private static function undo_detail( string $key, array $ids ): void {
		Notices::set_detail(
			$key,
			array(
				'action_url'   => self::undo_url( $ids ),
				'action_label' => __( 'Undo', 'rooster-lms' ),
			)
		);
	}

	public static function undo_url( array $ids ): string {
		return add_query_arg(
			array(
				'action'   => self::BULK,
				'rl_bulk'  => Bulk::RESTORE,
				'rl_ids'   => implode( ',', array_map( 'intval', $ids ) ),
				'_wpnonce' => wp_create_nonce( AdminPost::nonce_action( self::BULK ) ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	public static function redirect_core_list( $query = null ): void {
		if ( ! CoreList::is_list( $query, PostTypes::CERTIFICATE_TPL ) ) {
			return;
		}
		$status             = CoreList::vars( $query )['status'];
		$view               = 'trash' === $status ? 'trash' : ( in_array( $status, array( 'draft', 'pending' ), true ) ? 'draft' : 'published' );
		$kind               = CertTemplateKind::COURSE;
		list( $verb, $ids ) = CoreList::take( PostTypes::CERTIFICATE_TPL );
		$map                = Services::cert_templates();
		if ( array() !== $ids ) {
			$kinds = $map->kinds_of_posts( $ids );
			$kind  = array() !== $kinds ? reset( $kinds ) : $kind;
		}
		$url   = self::url( $kind, $view );
		$words = array(
			'trashed'   => 'trashed',
			'untrashed' => 'restored',
			'deleted'   => 'deleted',
		);
		if ( '' !== $verb ) {
			$n   = count( $ids );
			$key = 1 === $n ? 'object_' . $words[ $verb ] : 'bulk_' . $words[ $verb ];
			if ( 'trashed' === $verb ) {
				$templates = array_values( array_unique( $map->ids_for_posts( $ids ) ) );
				if ( array() !== $templates ) {
					self::undo_detail( $key, $templates );
				}
			}
			$url = Notices::url( $url, $key, 1 === $n ? array() : array( $n, 0, 0 ) );
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( $url ), 302 );
		exit;
	}
}
