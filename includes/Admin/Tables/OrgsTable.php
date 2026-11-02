<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\OrgLifecycle;
use RoosterLMS\Admin\OrgsPage;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgDeletion;
use RoosterLMS\Orgs\OrgKind;
use RoosterLMS\Orgs\OrgRepository;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\UI\BulkAction;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class OrgsTable extends AdminTable {

	public const ID = 'admin.orgs';

	private array $counts = array();

	private string $lang = '';

	private array $labels = array();

	private array $kinds = array();

	private bool $relabelled = false;

	private array $state = array();

	private array $deleting = array();

	private array $failed = array();

	private array $removed = array();

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::ORGS_SLUG;
	}

	public function language(): string {
		return NameFields::multilingual() ? NameFields::language() : '';
	}

	public function columns(): array {
		return EditLanguage::with_column(
			array(
				new Column( 'name', __( 'Name', 'rooster-lms' ), true, 'start', false ),
				new Column( 'kind', __( 'Type', 'rooster-lms' ), true ),
				new Column( 'slug', __( 'Slug', 'rooster-lms' ) ),
				new Column( 'external_id', __( 'Business ID', 'rooster-lms' ) ),
				new Column( 'status', __( 'Status', 'rooster-lms' ) ),
				new Column( 'members', __( 'Members', 'rooster-lms' ), false, 'end' ),
				new Column( 'id', __( 'ID', 'rooster-lms' ), true, 'end', true, false ),
			)
		);
	}

	public function filters(): array {
		$options = array( '' => __( 'Any status', 'rooster-lms' ) );
		foreach ( OrgStatus::cases() as $status ) {
			if ( OrgStatus::DELETED !== $status ) {
				$options[ $status->slug() ] = OrgsPage::status_label( $status );
			}
		}
		return array( new Filter( 'status', __( 'Status', 'rooster-lms' ), $options ) );
	}

	public function search_label(): string {
		return __( 'Search organisations', 'rooster-lms' );
	}

	public function default_order(): array {
		return array( 'name', 'asc' );
	}

	public function search_text( mixed $row ): string {
		if ( ! $row instanceof Org || $this->relabelled ) {
			return '';
		}
		return self::search_text_of( array( $this->labels[ $row->id ] ?? $row->name, $row->name, $row->slug, $row->external_id, $this->kinds[ $row->id ] ?? '', $row->settings->kind ) );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Organisations', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return __( 'No organisations found.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-orgs-table';
	}

	public function archived(): bool {
		return $this->ctx( 'archived' ) > 0;
	}

	public function bulk(): array {
		return $this->archived()
			? array( Bulk::item( Bulk::RESTORE ), new BulkAction( Bulk::DELETE, __( 'Delete permanently…', 'rooster-lms' ), 'destructive' ) )
			: array( Bulk::item( Bulk::ARCHIVE ) );
	}

	public function bulk_fields(): array {
		return Bulk::fields( OrgLifecycle::BULK );
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, AdminModule::ORGS_CAP );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$this->lang = '' !== $this->language() ? $this->language() : Names::display_language();
		$names      = OrgRepository::name_sql( $this->lang );
		$where  = SqlPart::of( 'o.status <> %d', OrgStatus::DELETED->value );
		$status = OrgStatus::from_slug( (string) $q->filter( 'status' ) );
		if ( null !== $status ) {
			$where = $where->add( SqlPart::of( ' AND o.status = %d', $status->value ) );
		} else {
			$where = $where->add( SqlPart::of( ' AND o.status <> %d', OrgStatus::PENDING->value ) );
		}
		$kind = 'kind' === $q->orderby || '' !== $q->search ? OrgRepository::kind_sql( $this->lang ) : array(
			'join'   => '',
			'label'  => '',
			'search' => array(),
		);
		if ( '' !== $q->search ) {
			$where = $where->add( OrgRepository::search_sql( $q->search, $names['translated'], $kind['search'] ) );
		}
		$where = $where->add( \RoosterLMS\Orgs\ApparentRoot::branch_where( 'o.id' ) );
		$dir    = 'desc' === $q->order ? 'DESC' : 'ASC';
		$order  = match ( $q->orderby ) {
			'id'    => 'o.id ' . $dir,
			'kind'  => $kind['label'] . ' ' . $dir . ', ' . $names['label'] . ' ' . $dir . ', o.id ' . $dir,
			default => $names['label'] . ' ' . $dir . ', o.id ' . $dir,
		};
		$from = SqlPart::of( '%i o', Db::table( 'orgs' ) )->add( $names['join']->add( $kind['join'] ) );
		$late           = OrgDeletion::latest_sql();
		$rows           = Db::rows( SqlPart::of( 'SELECT o.*, ' . $names['label'] . ' AS rl_label, ' )->add( $late['select'] )->add( ' FROM ' )->add( $from )->add( $late['join']->add( ' WHERE ' ) )->add( $where )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$orgs           = Services::org_repo()->remember( $rows );
		$this->deleting = array();
		$this->failed   = array();
		$this->removed  = array();
		foreach ( $rows as $row ) {
			$run = isset( $row['rl_delete_status'] ) ? (int) $row['rl_delete_status'] : null;
			if ( OrgDeletion::is_active_status( $run ) ) {
				$this->deleting[ (int) $row['id'] ] = true;
			} elseif ( \RoosterLMS\Jobs\RunStatus::FAILED->value === $run ) {
				$totals                            = isset( $row['rl_delete_totals'] ) ? (string) $row['rl_delete_totals'] : null;
				$this->failed[ (int) $row['id'] ]  = OrgDeletion::failure_text( $totals );
				$this->removed[ (int) $row['id'] ] = OrgDeletion::removed( $totals );
			}
		}
		if ( null !== $q->known_total ) {
			$total = $q->known_total;
		} elseif ( 1 === $q->page && count( $orgs ) < $q->per_page ) {
			$total = count( $orgs );
		} else {
			$total = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM ' )->add( $from )->add( ' WHERE ' )->add( $where ) );
		}
		$ids          = array_map( static fn( Org $org ): int => $org->id, $orgs );
		$this->counts = array() === $ids ? array() : Services::member_repo()->counts_for_orgs( OrgScope::for_user( get_current_user_id() ), $ids );
		$this->labels = Services::org_repo()->names( $ids, $this->lang );
		$kinds = array();
		foreach ( $orgs as $org ) {
			$kinds[ $org->id ] = $org->settings->kind;
		}
		$this->kinds      = OrgKind::labels( $kinds, $this->lang );
		$this->relabelled = false;
		foreach ( $ids as $id ) {
			if ( null !== \RoosterLMS\Orgs\ApparentRoot::org_label( $id, $this->lang ) ) {
				$this->relabelled = true;
			}
		}
		$stored = array();
		foreach ( $orgs as $org ) {
			$stored[ $org->id ] = $org->name;
		}
		$this->state = EditLanguage::state( TextObject::ORG, $stored );
		return new TablePage( $orgs, $total );
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof Org ) {
			return '';
		}
		$args = array(
			'action' => 'edit',
			'org'    => $row->id,
		);
		$tab = Request::key( 'tab' );
		if ( '' !== $tab ) {
			$args['tab'] = $tab;
		}
		$url      = AdminModule::page_url( AdminModule::ORGS_SLUG, $args );
		$name     = $this->labels[ $row->id ] ?? $row->name;
		$deleting = isset( $this->deleting[ $row->id ] );
		$failed = ! $deleting && OrgStatus::ARCHIVED === $row->status && isset( $this->failed[ $row->id ] );
		$status = esc_html( $deleting ? __( 'Being deleted', 'rooster-lms' ) : ( $failed ? __( 'Deletion failed', 'rooster-lms' ) : OrgsPage::status_label( $row->status ) ) );
		if ( $failed ) {
			$status .= '<br /><span class="description rooster-lms-org-delete-failed">' . esc_html( $this->failed[ $row->id ] ) . '</span>';
		}
		return sprintf(
			'<tr data-org="%1$d" data-status="%2$s"%11$s data-rl-text="%14$s">%12$s<td><strong><a class="row-title" href="%3$s">%4$s</a></strong> %9$s%13$s</td>%10$s<td>%15$s</td><td>%5$s</td><td>%8$s</td><td>%6$s</td><td>%7$s</td><td>%1$d</td></tr>',
			(int) $row->id,
			esc_attr( $row->status->slug() ),
			esc_url( EditLanguage::link( $url ) ),
			esc_html( $name ),
			esc_html( $row->slug ),
			$status,
			esc_html( Format::number( $this->counts[ $row->id ] ?? 0 ) ),
			'' === $row->external_id ? '' : '<code>' . esc_html( $row->external_id ) . '</code>',
			'',
			EditLanguage::cell( $this->state, $row->id, $url ),
			$deleting ? ' data-deleting="1"' : ( $failed ? ' data-delete-failed="1"' : '' ),
			/* translators: %s: organisation name. */
			DataTable::check_cell( $row->id, sprintf( __( 'Select %s', 'rooster-lms' ), $name ) ),
			RowActions::html( $deleting ? array() : self::actions( $row, $url, $failed ? ( $this->removed[ $row->id ] ?? array() ) : null, $name ) ),
			esc_attr( $this->search_text( $row ) ),
			esc_html( $this->kinds[ $row->id ] ?? '' )
		);
	}

	public static function actions( Org $org, string $url, ?array $removed = null, string $name = '' ): array {
		if ( OrgStatus::ARCHIVED === $org->status ) {
			$restore = RowActions::restore( OrgLifecycle::RESTORE, $org->id );
			if ( null !== $removed ) {
				$restore['confirm'] = OrgDeletion::restore_question( '' !== $name ? $name : $org->name, $removed );
			}
			return array(
				$restore,
				RowActions::delete_permanently_link( OrgsPage::delete_url( array( $org->id ) ) ),
			);
		}
		return array(
			RowActions::edit( EditLanguage::link( $url ) ),
			RowActions::archive( OrgLifecycle::ARCHIVE, $org->id ),
		);
	}
}
