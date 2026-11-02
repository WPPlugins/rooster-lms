<?php

namespace RoosterLMS\Admin\MA\Tables;

use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\MA\FaqPage;
use RoosterLMS\Admin\MA\Screen;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\Tables\AdminTable;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Faq\Faq;
use RoosterLMS\Faq\FaqLinks;
use RoosterLMS\Faq\FaqService;
use RoosterLMS\Faq\FaqTarget;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\UI\BulkAction;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class FaqTable extends AdminTable {

	public const ID = 'admin.faqs';

	public const GROUP_LIMIT = 500;

	private array $shown = array();

	private array $uses = array();

	private array $state = array();

	private array $groups = array();

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return FaqPage::SLUG;
	}

	public function group(): int {
		return $this->ctx( 'group' );
	}

	public function ungrouped(): bool {
		return $this->ctx( 'ungrouped' ) > 0;
	}

	public function ordered(): bool {
		return $this->group() > 0 || $this->ungrouped();
	}

	public function state_view(): int {
		$state = $this->ctx( 'state' );
		return in_array( $state, array( Faq::PUBLISHED, Faq::DRAFT, Faq::ARCHIVED ), true ) ? $state : 0;
	}

	protected function page_args(): array {
		$args = array();
		if ( $this->group() > 0 ) {
			$args['group'] = $this->group();
		} elseif ( $this->ungrouped() ) {
			$args['ungrouped'] = 1;
		}
		if ( $this->state_view() > 0 ) {
			$args['faq_state'] = Faq::state_slug( $this->state_view() );
		}
		return $args;
	}

	public function language(): string {
		return NameFields::multilingual() ? NameFields::language() : '';
	}

	public function columns(): array {
		$cols = array();
		if ( $this->ordered() ) {
			$cols[] = new Column( 'order', _x( 'Order', 'sort position', 'rooster-lms' ), false, 'start', false, true, false, true );
		}
		$cols[] = new Column( 'question', __( 'Question', 'rooster-lms' ), ! $this->ordered(), 'start', false );
		if ( ! $this->ordered() ) {
			$cols[] = new Column( 'group', __( 'Group', 'rooster-lms' ) );
		}
		$cols[] = new Column( 'state', __( 'Status', 'rooster-lms' ) );
		$cols[] = new Column( 'uses', __( 'Used in', 'rooster-lms' ) );
		$cols[] = new Column( 'updated', __( 'Last change', 'rooster-lms' ), ! $this->ordered() );
		return EditLanguage::with_column( $cols, 'question' );
	}

	public function paging(): string {
		return $this->ordered() ? 'none' : 'offset';
	}

	public function default_order(): array {
		return $this->ordered() ? array( '', 'asc' ) : array( 'updated', 'desc' );
	}

	public function search_label(): string {
		return __( 'Search questions', 'rooster-lms' );
	}

	public function search_text( mixed $row ): string {
		return $row instanceof Faq ? self::search_text_of( array( $row->question ) ) : '';
	}

	public function bulk(): array {
		return array(
			new BulkAction( 'publish', __( 'Publish', 'rooster-lms' ) ),
			new BulkAction( 'draft', __( 'Make draft', 'rooster-lms' ) ),
			new BulkAction( Bulk::ARCHIVE, __( 'Archive', 'rooster-lms' ) ),
			new BulkAction( Bulk::DELETE, __( 'Delete', 'rooster-lms' ), 'destructive', __( 'Delete the selected FAQs? Their links to courses, lessons and other pages go too. This cannot be undone.', 'rooster-lms' ) ),
		);
	}

	public function bulk_fields(): array {
		return Bulk::fields( FaqPage::BULK );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'FAQs', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return __( 'No FAQ matches this search.', 'rooster-lms' );
		}
		return $this->ordered() ? __( 'No FAQs here yet. Add one with "Add FAQ"; it is listed in this group.', 'rooster-lms' ) : __( 'No FAQs yet. Add your first one with "Add FAQ", then link it to courses, lessons or the whole site.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-ma-faqs';
	}

	public function can_view( int $user_id, array $context ): bool {
		return FaqService::can_write( $user_id );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$where = array( '1 = 1' );
		if ( $this->group() > 0 ) {
			$where[] = SqlPart::of( 'group_id = %d', $this->group() );
		} elseif ( $this->ungrouped() ) {
			$where[] = SqlPart::of( 'group_id = 0' );
		}
		if ( $this->state_view() > 0 ) {
			$where[] = SqlPart::of( 'state = %d', $this->state_view() );
		}
		if ( '' !== $q->search ) {
			$where[] = SqlPart::of( 'question LIKE %s', '%' . $wpdb->esc_like( $q->search ) . '%' );
		}
		$sql = SqlPart::of( 'SELECT * FROM %i WHERE ', Db::table( 'faqs' ) )->add( SqlPart::join( ' AND ', $where ) );
		if ( $this->ordered() ) {
			$rows  = Db::rows( $sql->add( SqlPart::of( ' ORDER BY position, id LIMIT %d', self::GROUP_LIMIT ) ) );
			$total = count( $rows );
		} else {
			$order = 'asc' === $q->order ? 'ASC' : 'DESC';
			$by    = 'question' === $q->orderby ? 'question ' . $order . ', id ' . $order : 'updated_at ' . $order . ', id ' . $order;
			$rows  = Db::rows( $sql->add( ' ORDER BY ' . $by )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
			$total = $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE ', Db::table( 'faqs' ) )->add( implode( ' AND ', $where ) ) ) );
		}
		$faqs = array_map( array( Faq::class, 'from_row' ), $rows );
		$this->prime( $faqs );
		return new TablePage( $faqs, $total );
	}

	private function prime( array $faqs ): void {
		$this->shown  = array();
		$this->uses   = array();
		$this->state  = array();
		$this->groups = array();
		if ( array() === $faqs ) {
			return;
		}
		$lang = $this->language();
		if ( '' !== $lang && Names::default_language() !== $lang ) {
			foreach ( Services::faqs()->texts( $faqs, $lang ) as $id => $texts ) {
				$this->shown[ $id ] = $texts['question'];
			}
		}
		$ids = array_map( static fn( Faq $f ): int => $f->id, $faqs );
		$this->uses = self::uses_of( FaqLinks::KIND_FAQ, $ids );
		$stored     = array();
		foreach ( $faqs as $faq ) {
			$stored[ $faq->id ] = $faq->question;
		}
		$this->state = EditLanguage::state( TextObject::FAQ, $stored );
		if ( ! $this->ordered() ) {
			$groups       = array_filter( array_map( static fn( Faq $f ) => Services::faqs()->group( $f->group_id ), $faqs ) );
			$this->groups = Services::faqs()->group_names( array_values( $groups ), $lang );
		}
	}

	public static function uses_of( int $kind, array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		$sql = SqlPart::of( 'SELECT ref_id, target_type, COUNT(*) AS n FROM %i WHERE kind = %d', Db::table( 'faq_links' ), $kind );
		if ( array() !== $ids ) {
			$sql = $sql->add( SqlPart::of( ' AND ref_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) );
		}
		$out = array();
		foreach ( Db::rows( $sql->add( ' GROUP BY ref_id, target_type' ) ) as $row ) {
			$target = FaqTarget::tryFrom( (int) $row['target_type'] );
			if ( null !== $target ) {
				$out[ (int) $row['ref_id'] ][ $target->slug() ] = (int) $row['n'];
			}
		}
		return $out;
	}

	public static function uses_text( array $uses ): string {
		$parts = array();
		foreach ( $uses as $slug => $n ) {
			$parts[] = match ( $slug ) {
				/* translators: %s: number of courses. */
				'course' => sprintf( _n( '%s course', '%s courses', $n, 'rooster-lms' ), number_format_i18n( $n ) ),
				/* translators: %s: number of lessons. */
				'lesson' => sprintf( _n( '%s lesson', '%s lessons', $n, 'rooster-lms' ), number_format_i18n( $n ) ),
				/* translators: %s: number of categories. */
				'category' => sprintf( _n( '%s category', '%s categories', $n, 'rooster-lms' ), number_format_i18n( $n ) ),
				/* translators: %s: number of organisations. */
				'org' => sprintf( _n( '%s organisation', '%s organisations', $n, 'rooster-lms' ), number_format_i18n( $n ) ),
				/* translators: %s: number of organisation units. */
				'org_unit' => sprintf( _n( '%s unit', '%s units', $n, 'rooster-lms' ), number_format_i18n( $n ) ),
				/* translators: %s: number of plans. */
				'plan' => sprintf( _n( '%s plan', '%s plans', $n, 'rooster-lms' ), number_format_i18n( $n ) ),
				'site' => __( 'the whole site', 'rooster-lms' ),
				default => '',
			};
		}
		return implode( ' · ', array_filter( $parts ) );
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof Faq ) {
			return '';
		}
		$question = $this->shown[ $row->id ] ?? $row->question;
		$lang     = $this->language();
		$extra    = '' !== $lang ? array( 'lang' => $lang ) : array();
		$editable = FaqService::can_edit( $row, get_current_user_id() );
		$cells    = DataTable::check_cell( $row->id, $question );
		if ( $this->ordered() ) {
			$cells .= Screen::order_cell( $question );
		}
		$main = $editable
			? Screen::inline(
				'faqs/' . $row->id,
				'question',
				$question,
				__( 'Question', 'rooster-lms' ),
				array(
					'max'   => FaqService::QUESTION_MAX,
					'extra' => $extra,
					'class' => 'rooster-lms-ma-inline--wide',
				)
			)
			: '<strong>' . esc_html( $question ) . '</strong>';
		$cells .= '<td>' . $main . FaqPage::row_actions( $row, $editable, $extra ) . '</td>';
		$cells .= EditLanguage::cell( $this->state, $row->id, FaqPage::url( array( 'action' => 'edit', 'faq' => $row->id ) ) );
		if ( ! $this->ordered() ) {
			$cells .= '<td>' . esc_html( $row->group_id > 0 ? ( $this->groups[ $row->group_id ] ?? '' ) : '—' ) . '</td>';
		}
		$cells .= '<td>' . FaqPage::state_badge( $row->state ) . '</td>';
		$uses   = self::uses_text( $this->uses[ $row->id ] ?? array() );
		$cells .= '<td>' . ( '' === $uses ? '<span class="rooster-lms-ma-muted">' . esc_html__( 'Not linked', 'rooster-lms' ) . '</span>' : '<a href="' . esc_url( FaqPage::url( array( 'action' => 'uses', 'faq' => $row->id ) ) ) . '">' . esc_html( $uses ) . '</a>' ) . '</td>';
		$cells .= '<td>' . esc_html( Format::date( $row->updated_at ) ) . '</td>';
		return '<tr data-rl-ma-id="' . esc_attr( (string) $row->id ) . '" data-faq="' . esc_attr( (string) $row->id ) . '">' . $cells . '</tr>';
	}
}
