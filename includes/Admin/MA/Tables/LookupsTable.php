<?php

namespace RoosterLMS\Admin\MA\Tables;

use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\MA\LookupsPage;
use RoosterLMS\Admin\MA\Screen;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\Tables\AdminTable;
use RoosterLMS\CourseInfo\Lookup;
use RoosterLMS\CourseInfo\LookupService;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class LookupsTable extends AdminTable {

	public const ID = 'admin.course-lookups';

	private array $uses = array();

	private array $labels = array();

	private array $state = array();

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return LookupsPage::SLUG;
	}

	public function badges(): bool {
		return 2 === $this->ctx( 'kind' );
	}

	public function archived(): bool {
		return $this->ctx( 'archived' ) > 0;
	}

	public function service(): LookupService {
		return $this->badges() ? Services::course_badges() : Services::course_levels();
	}

	public function base(): string {
		return $this->badges() ? 'course-badges' : 'course-levels';
	}

	protected function page_args(): array {
		return array( 'tab' => $this->badges() ? 'badges' : 'levels' ) + ( $this->archived() ? array( 'lookup_status' => 'archived' ) : array() );
	}

	public function language(): string {
		return NameFields::multilingual() ? NameFields::language() : '';
	}

	public function columns(): array {
		$cols = array();
		if ( ! $this->archived() ) {
			$cols[] = new Column( 'order', _x( 'Order', 'sort position', 'rooster-lms' ), false, 'start', false, true, false, true );
		}
		$cols[] = new Column( 'label', __( 'Label', 'rooster-lms' ), false, 'start', false );
		$cols[] = new Column( 'slug', __( 'Slug', 'rooster-lms' ) );
		if ( $this->badges() ) {
			$cols[] = new Column( 'color', __( 'Colour', 'rooster-lms' ) );
			$cols[] = new Column( 'icon', __( 'Icon', 'rooster-lms' ) );
		}
		$cols[] = new Column( 'uses', __( 'Courses', 'rooster-lms' ), false, 'end' );
		return EditLanguage::with_column( $cols, 'label' );
	}

	public function paging(): string {
		return 'none';
	}

	public function mode(): string {
		return 'none';
	}

	public function bulk(): array {
		return Bulk::standard( $this->archived() ? 'archived' : 'active' );
	}

	public function bulk_fields(): array {
		return Bulk::fields( LookupsPage::BULK ) + array( 'kind' => $this->badges() ? 'badges' : 'levels' );
	}

	public function caption(): string {
		return $this->badges() ? __( 'Course badges', 'rooster-lms' ) : __( 'Course levels', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $this->archived() ) {
			return $this->badges() ? __( 'No archived badges.', 'rooster-lms' ) : __( 'No archived levels.', 'rooster-lms' );
		}
		return $this->badges() ? __( 'No badges yet. Add one; courses then show it on their cards for the dates you choose.', 'rooster-lms' ) : __( 'No levels yet. Add one; courses then show it and the catalogue filters by it.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-ma-lookups';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, LookupService::CAP );
	}

	public function page( TableQuery $q ): TablePage {
		$service = $this->service();
		$rows    = array_values(
			array_filter(
				$service->all(),
				fn( Lookup $l ): bool => $this->archived() ? ! $l->is_active() : $l->is_active()
			)
		);
		$this->uses   = array() === $rows ? array() : $service->uses_all();
		$this->labels = $service->labels( $rows, $this->language() );
		$stored       = array();
		foreach ( $rows as $row ) {
			$stored[ $row->id ] = '' !== $row->label ? $row->label : ( $service->builtin_labels()[ $row->slug ] ?? $row->slug );
		}
		$this->state = EditLanguage::state( $service->text_object(), $stored );
		return new TablePage( $rows, count( $rows ) );
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof Lookup ) {
			return '';
		}
		$service = $this->service();
		$path    = $this->base() . '/' . $row->id;
		$lang    = $this->language();
		$extra   = '' !== $lang ? array( 'lang' => $lang ) : array();
		$shown   = (string) ( $this->labels[ $row->id ] ?? $row->label );
		$builtin = $service->builtin_labels()[ $row->slug ] ?? '';
		$own   = $row->builtin && $shown === $builtin ? '' : $shown;
		$label = Screen::inline(
			$path,
			'label',
			$own,
			__( 'Label', 'rooster-lms' ),
			array(
				'max'   => $this->badges() ? 60 : 100,
				'extra' => $extra,
				'class' => 'rooster-lms-ma-inline--wide',
			)
		);
		if ( '' !== $builtin ) {
			$label = str_replace( ' />', ' placeholder="' . esc_attr( $builtin ) . '" />', $label );
		}
		$uses    = $this->uses[ $row->id ] ?? 0;
		$actions = array();
		if ( $row->is_active() ) {
			$actions[] = Screen::call_button( __( 'Archive', 'rooster-lms' ), $path, 'PATCH', $extra + array( 'archived' => true ) );
		} else {
			$actions[] = Screen::call_button( __( 'Restore', 'rooster-lms' ), $path, 'PATCH', $extra + array( 'archived' => false ) );
		}
		if ( ! $row->builtin ) {
			$actions[] = Screen::call_button(
				__( 'Delete', 'rooster-lms' ),
				$path,
				'DELETE',
				$extra,
				$uses > 0
					/* translators: %s: number of courses. */
					? sprintf( _n( '%s course uses it, so it is archived instead of deleted. Continue?', '%s courses use it, so it is archived instead of deleted. Continue?', $uses, 'rooster-lms' ), number_format_i18n( $uses ) )
					: __( 'Delete it? This cannot be undone.', 'rooster-lms' ),
				'is-destructive'
			);
		}
		$cells  = DataTable::check_cell( $row->id, '' !== $shown ? $shown : $row->slug );
		$cells .= $this->archived() ? '' : Screen::order_cell( '' !== $shown ? $shown : $row->slug );
		$cells .= '<td>' . $label . ( $row->builtin ? ' ' . Ui::badge( __( 'Built-in', 'rooster-lms' ), 'secondary' ) : '' ) . '<div class="row-actions rooster-lms-row-actions rooster-lms-ma-actions">' . implode( ' <span aria-hidden="true">|</span> ', $actions ) . '</div></td>';
		$cells .= EditLanguage::cell( $this->state, $row->id, LookupsPage::url( array( 'tab' => $this->badges() ? 'badges' : 'levels' ) ) );
		$cells .= '<td><code>' . esc_html( $row->slug ) . '</code></td>';
		if ( $this->badges() ) {
			$cells .= '<td>' . Screen::inline( $path, 'color', '' !== $row->color ? $row->color : '#000000', __( 'Colour', 'rooster-lms' ), array( 'type' => 'color' ) ) . '</td>';
			$cells .= '<td>' . Screen::inline(
				$path,
				'icon',
				$row->icon,
				__( 'Icon', 'rooster-lms' ),
				array(
					'type'    => 'select',
					'options' => LookupsPage::icons(),
				)
			) . '</td>';
		}
		$cells .= '<td>' . esc_html( number_format_i18n( $uses ) ) . '</td>';
		return '<tr data-rl-ma-id="' . esc_attr( (string) $row->id ) . '" data-lookup="' . esc_attr( $row->slug ) . '">' . $cells . '</tr>';
	}
}
