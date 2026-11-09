<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Data\SqlPart;
use RoosterLMS\I18n\Format;
use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\CertificateTemplatesPage;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Certificates\CertTemplateKind;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Live\SessionState;
use RoosterLMS\UI\BulkAction;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class CertTemplatesTable extends AdminTable {

	public const ID = 'admin.cert_templates';

	public const VIEW_IDS = array(
		'published' => 1,
		'draft'     => 2,
		'trash'     => 3,
	);

	public const VIEW_STATUSES = array(
		'published' => array( 'publish', 'private', 'future' ),
		'draft'     => array( 'draft', 'pending' ),
		'trash'     => array( 'trash' ),
	);

	private array $page = array(
		'posts'    => array(),
		'modified' => array(),
		'courses'  => array(),
		'sessions' => array(),
	);

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::CERT_TEMPLATES_SLUG;
	}

	public function template_kind(): CertTemplateKind {
		return CertTemplateKind::tryFrom( $this->ctx( 'kind' ) ) ?? CertTemplateKind::COURSE;
	}

	public function view(): string {
		$by = array_flip( self::VIEW_IDS );
		return $by[ $this->ctx( 'view' ) ] ?? 'published';
	}

	public static function context_of( CertTemplateKind $kind, string $view ): array {
		return array(
			'kind' => $kind->value,
			'view' => self::VIEW_IDS[ $view ] ?? self::VIEW_IDS['published'],
		);
	}

	protected function page_args(): array {
		$args = CertTemplateKind::ATTENDANCE === $this->template_kind() ? array( 'tab' => 'events' ) : array();
		if ( 'published' !== $this->view() ) {
			$args[ CertificateTemplatesPage::VIEW_ARG ] = $this->view();
		}
		return $args;
	}

	private static function languages(): array {
		return array( Language::normalize( Switcher::current() ), Language::normalize( Providers::current()->default_language() ) );
	}

	public static function other_languages(): array {
		$all = array_values( array_unique( array_map( array( Language::class, 'normalize' ), Providers::current()->languages() ) ) );
		if ( count( $all ) < 2 ) {
			return array();
		}
		list( $current ) = self::languages();
		return array_values( array_filter( $all, static fn( string $lang ): bool => $lang !== $current ) );
	}

	public function columns(): array {
		$columns = array(
			new Column( 'title', __( 'Template', 'rooster-lms' ), true, 'start', false ),
		);
		$others  = self::other_languages();
		if ( array() !== $others ) {
			$columns[] = new Column( 'languages', implode( ' · ', array_map( array( Names::class, 'native_name' ), $others ) ), false, 'start', true, true, false, false );
		}
		$columns[] = new Column( 'used', __( 'Used by', 'rooster-lms' ) );
		$columns[] = new Column( 'status', __( 'Status', 'rooster-lms' ) );
		$columns[] = new Column( 'modified', __( 'Last changed', 'rooster-lms' ), true );
		return $columns;
	}

	public function default_order(): array {
		return array( 'title', 'asc' );
	}

	public function search_label(): string {
		return __( 'Search templates', 'rooster-lms' );
	}

	public function bulk(): array {
		if ( 'trash' === $this->view() ) {
			return Bulk::standard( 'trash' );
		}
		return array( Bulk::item( Bulk::TRASH ) );
	}

	public function bulk_fields(): array {
		return Bulk::fields( CertificateTemplatesPage::BULK );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return CertTemplateKind::ATTENDANCE === $this->template_kind() ? __( 'Attendance certificate templates', 'rooster-lms' ) : __( 'Course certificate templates', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return __( 'No templates match.', 'rooster-lms' );
		}
		return match ( $this->view() ) {
			'draft' => __( 'No draft templates.', 'rooster-lms' ),
			'trash' => __( 'The trash is empty.', 'rooster-lms' ),
			default => CertTemplateKind::ATTENDANCE === $this->template_kind()
				? __( 'No template for certificates of attendance yet: live sessions use the built-in one until you add one.', 'rooster-lms' )
				: __( 'No certificate template yet: courses use the built-in certificate until you add one.', 'rooster-lms' ),
		};
	}

	public function table_class(): string {
		return 'rooster-lms-cert-templates-table';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, CertificateTemplatesPage::CAP );
	}

	private static function statuses_sql( string $view ): SqlPart {
		global $wpdb;
		$statuses = self::VIEW_STATUSES[ $view ] ?? self::VIEW_STATUSES['published'];
		return SqlPart::of( implode( ',', array_fill( 0, count( $statuses ), '%s' ) ), $statuses );
	}

	private function where( TableQuery $q, SqlPart $statuses ): SqlPart {
		global $wpdb;
		$exists = SqlPart::of( 'SELECT 1 FROM %i ox JOIN %i px ON px.ID = ox.post_id WHERE ox.object_type = %d AND ox.object_id = t.id AND px.post_type = %s', Db::table( 'object_posts' ), $wpdb->posts, ObjectType::CERT_TEMPLATE->value, PostTypes::CERTIFICATE_TPL )->add( ' AND px.post_status IN (' )->add( $statuses )->add( ')' );
		if ( '' !== $q->search ) {
			$exists = $exists->add( SqlPart::of( ' AND px.post_title LIKE %s', '%' . $wpdb->esc_like( $q->search ) . '%' ) );
		}
		return SqlPart::of( 't.kind = %d', $this->template_kind()->value )->add( ' AND EXISTS ( ' )->add( $exists )->add( ' )' );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		list( $lang, $default ) = self::languages();
		$statuses               = self::statuses_sql( $this->view() );
		$where                  = $this->where( $q, $statuses );
		$dir                    = 'desc' === $q->order ? 'DESC' : 'ASC';
		$order                  = 'modified' === $q->orderby ? 't.updated_at ' . $dir . ', t.id ' . $dir : 'rep_title ' . $dir . ', t.id ' . $dir;
		$op                     = Db::table( 'object_posts' );
		$type                   = ObjectType::CERT_TEMPLATE->value;
		$from = SqlPart::of( '%i t LEFT JOIN %i ol ON ol.object_type = %d AND ol.object_id = t.id AND ol.lang = %s LEFT JOIN %i pl ON pl.ID = ol.post_id AND pl.post_status IN (', Db::table( 'cert_templates' ), $op, $type, $lang, $wpdb->posts )->add( $statuses )->add( SqlPart::of( ') LEFT JOIN %i od ON od.object_type = %d AND od.object_id = t.id AND od.lang = %s LEFT JOIN %i pd ON pd.ID = od.post_id AND pd.post_status IN (', $op, $type, $default, $wpdb->posts ) )->add( $statuses )->add( SqlPart::of( ') LEFT JOIN %i pa ON pa.ID = ( SELECT MIN( oa.post_id ) FROM %i oa JOIN %i px ON px.ID = oa.post_id WHERE oa.object_type = %d AND oa.object_id = t.id AND px.post_status IN (', $wpdb->posts, $op, $wpdb->posts, $type ) )->add( $statuses )->add( ') )' );
		$rows  = Db::rows(
			SqlPart::of( 'SELECT t.id, t.kind, t.updated_at, COALESCE( pl.ID, pd.ID, pa.ID ) AS rep_id, COALESCE( pl.post_title, pd.post_title, pa.post_title ) AS rep_title, COALESCE( pl.post_status, pd.post_status, pa.post_status ) AS rep_status' . ' FROM ' )->add( $from )->add( ' WHERE ' )->add( $where )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) )
		);
		$total = $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i t WHERE ', Db::table( 'cert_templates' ) )->add( $where ) ) );
		$this->read_page( array_map( static fn( array $r ): int => (int) $r['id'], $rows ) );
		return new TablePage( $rows, $total );
	}

	private function read_page( array $ids ): void {
		$this->page = array(
			'posts'    => array(),
			'modified' => array(),
			'courses'  => array(),
			'sessions' => array(),
		);
		if ( array() === $ids ) {
			return;
		}
		global $wpdb;
		$posts = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT op.object_id, op.post_id, op.lang, p.post_status, p.post_modified_gmt FROM %i op JOIN %i p ON p.ID = op.post_id WHERE op.object_type = %d', Db::table( 'object_posts' ), $wpdb->posts, ObjectType::CERT_TEMPLATE->value )->add( SqlPart::and_in( 'op.object_id', $ids ) )->add( ' ORDER BY op.object_id, op.post_id' ) ) as $row ) {
			$template = (int) $row['object_id'];
			$post_id  = (int) $row['post_id'];
			$this->page['posts'][ $template ][ Language::normalize( (string) $row['lang'] ) ] = array(
				'id'     => $post_id,
				'status' => (string) $row['post_status'],
			);
			$modified = (string) $row['post_modified_gmt'];
			if ( $modified > (string) ( $this->page['modified'][ $template ] ?? '' ) ) {
				$this->page['modified'][ $template ] = $modified;
			}
			$posts[ $post_id ] = $template;
		}
		if ( array() === $posts ) {
			return;
		}
		$in   = SqlPart::and_in( 'certificate_tpl_id', array_keys( $posts ) );
		$rows = Db::rows(
			SqlPart::of( 'SELECT %s AS src, certificate_tpl_id, COUNT(*) AS n FROM %i WHERE state <> %d', 'course', Db::table( 'courses' ), ObjectState::TRASHED->value )->add( $in )->add( ' GROUP BY certificate_tpl_id' . ' UNION ALL ' )->add( SqlPart::of( 'SELECT %s AS src, certificate_tpl_id, COUNT(*) AS n FROM %i WHERE state <> %d', 'session', Db::table( 'live_sessions' ), SessionState::TRASHED->value ) )->add( $in )->add( ' GROUP BY certificate_tpl_id' )
		);
		foreach ( $rows as $row ) {
			$template = $posts[ (int) $row['certificate_tpl_id'] ] ?? 0;
			$slot     = 'course' === (string) $row['src'] ? 'courses' : 'sessions';
			$this->page[ $slot ][ $template ] = (int) ( $this->page[ $slot ][ $template ] ?? 0 ) + (int) $row['n'];
		}
	}

	public static function edit_url( int $post_id ): string {
		return (string) get_edit_post_link( $post_id, 'raw' );
	}

	public static function new_url( CertTemplateKind $kind ): string {
		return \RoosterLMS\Admin\View::url(
			add_query_arg(
				array(
					'post_type'                        => PostTypes::CERTIFICATE_TPL,
					CertificateTemplatesPage::KIND_ARG => $kind->slug(),
				),
				admin_url( 'post-new.php' )
			)
		);
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$id     = (int) $row['id'];
		$rep    = (int) ( $row['rep_id'] ?? 0 );
		$title  = trim( wp_strip_all_tags( html_entity_decode( (string) ( $row['rep_title'] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		$title  = '' !== $title ? $title : __( '(no title)', 'rooster-lms' );
		$can    = $rep > 0 && current_user_can( 'edit_post', $rep );
		$trash  = 'trash' === $this->view();
		$name   = $can && ! $trash
			? '<strong><a class="row-title" href="' . esc_url( self::edit_url( $rep ) ) . '">' . esc_html( $title ) . '</a></strong>'
			: '<strong>' . esc_html( $title ) . '</strong>';
		$status = get_post_status_object( (string) ( $row['rep_status'] ?? '' ) );
		$used   = $this->used_text( $id );
		$when   = (string) ( $this->page['modified'][ $id ] ?? $row['updated_at'] ?? '' );
		$cells  = DataTable::check_cell( $id, sprintf( /* translators: %s: a template's title. */ __( 'Select %s', 'rooster-lms' ), $title ) )
			. '<td>' . $name . RowActions::html( $this->row_actions( $id, $rep, $can ) ) . '</td>'
			. $this->languages_cell( $id, $rep );
		return sprintf(
			'<tr data-template="%1$d" data-kind="%2$d">%3$s<td>%4$s</td><td>%5$s</td><td>%6$s</td></tr>',
			$id,
			(int) $row['kind'],
			$cells,
			$used,
			esc_html( null !== $status ? (string) $status->label : (string) ( $row['rep_status'] ?? '' ) ),
			esc_html( '' !== $when ? Format::date( $when ) : '—' )
		);
	}

	private function used_text( int $id ): string {
		$courses  = (int) ( $this->page['courses'][ $id ] ?? 0 );
		$sessions = (int) ( $this->page['sessions'][ $id ] ?? 0 );
		$parts    = array();
		if ( $courses > 0 ) {
			/* translators: %s: number of courses. */
			$parts[] = sprintf( _n( '%s course', '%s courses', $courses, 'rooster-lms' ), number_format_i18n( $courses ) );
		}
		if ( $sessions > 0 ) {
			/* translators: %s: number of live sessions. */
			$parts[] = sprintf( _n( '%s live session', '%s live sessions', $sessions, 'rooster-lms' ), number_format_i18n( $sessions ) );
		}
		return array() === $parts ? '<span class="rooster-lms-muted">' . esc_html__( 'Not used', 'rooster-lms' ) . '</span>' : esc_html( implode( ' · ', $parts ) );
	}

	private function languages_cell( int $id, int $rep ): string {
		$others = self::other_languages();
		if ( array() === $others ) {
			return '';
		}
		unset( $rep );
		$out = '';
		foreach ( $others as $lang ) {
			$post = $this->page['posts'][ $id ][ $lang ] ?? null;
			$name = Names::native_name( $lang );
			if ( null !== $post && current_user_can( 'edit_post', (int) $post['id'] ) ) {
				/* translators: %s: language name, e.g. "English". */
				$label = sprintf( __( 'Edit the %s version', 'rooster-lms' ), $name );
				$out .= '<a class="rooster-lms-lang-link" href="' . esc_url( self::edit_url( (int) $post['id'] ) ) . '" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '" data-lang="' . esc_attr( $lang ) . '"><span class="rooster-lms-flag rooster-lms-flag--code" aria-hidden="true">' . esc_html( strtoupper( Language::primary( $lang ) ) ) . '</span></a> ';
			} elseif ( null === $post && current_user_can( CertificateTemplatesPage::create_cap() ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the template type's own create capability.
				/* translators: %s: language name, e.g. "English". */
				$label = sprintf( __( 'Add the %s version', 'rooster-lms' ), $name );
				$out  .= '<a class="rooster-lms-lang-link rooster-lms-lang-new is-missing" href="' . esc_url( add_query_arg( 'lang', $lang, self::new_url( $this->template_kind() ) ) ) . '" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '" data-lang="' . esc_attr( $lang ) . '">+ ' . esc_html( strtoupper( Language::primary( $lang ) ) ) . '</a> ';
			} else {
				$out .= '<span class="rooster-lms-muted" aria-hidden="true">—</span> ';
			}
		}
		return '<td class="rooster-lms-lang-cell">' . trim( $out ) . '</td>';
	}

	private function row_actions( int $id, int $rep, bool $can ): array {
		$args = $this->page_args();
		if ( 'trash' === $this->view() ) {
			return array(
				RowActions::restore( CertificateTemplatesPage::RESTORE, $id, $args ),
				array( 'key' => 'delete' ) + RowActions::action(
					__( 'Delete permanently', 'rooster-lms' ),
					CertificateTemplatesPage::DELETE,
					$id,
					$args,
					__( 'Delete this template permanently, in every language? This cannot be undone. Certificates already issued keep their text.', 'rooster-lms' ),
					true
				),
			);
		}
		$actions = array();
		if ( $can ) {
			$actions[] = RowActions::edit( self::edit_url( $rep ) );
		}
		$actions[] = array( 'key' => 'trash' ) + RowActions::action( __( 'Trash', 'rooster-lms' ), CertificateTemplatesPage::TRASH, $id, $args, '', true );
		return $actions;
	}

	public static function view_counts( CertTemplateKind $kind ): array {
		global $wpdb;
		$out = array_fill_keys( array_keys( self::VIEW_IDS ), 0 );
		$by  = array();
		foreach ( self::VIEW_STATUSES as $view => $statuses ) {
			foreach ( $statuses as $status ) {
				$by[ $status ] = $view;
			}
		}
		foreach ( Db::rows( 'SELECT p.post_status, COUNT( DISTINCT op.object_id ) AS n FROM %i op JOIN %i p ON p.ID = op.post_id JOIN %i t ON t.id = op.object_id WHERE op.object_type = %d AND t.kind = %d AND p.post_type = %s GROUP BY p.post_status', Db::table( 'object_posts' ), $wpdb->posts, Db::table( 'cert_templates' ), ObjectType::CERT_TEMPLATE->value, $kind->value, PostTypes::CERTIFICATE_TPL ) as $row ) {
			$view = $by[ (string) $row['post_status'] ] ?? '';
			if ( '' !== $view ) {
				$out[ $view ] += (int) $row['n'];
			}
		}
		return $out;
	}
}
