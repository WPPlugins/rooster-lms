<?php

namespace RoosterLMS\Admin\MA\Tables;

use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\MA\GradeScalesPage;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\Tables\AdminTable;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Grades\GradeScale;
use RoosterLMS\Grades\GradeScales;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class GradeScalesTable extends AdminTable {

	public const ID = 'admin.grade-scales';

	private array $uses = array();

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return GradeScalesPage::SLUG;
	}

	public function archived(): bool {
		return $this->ctx( 'archived' ) > 0;
	}

	protected function page_args(): array {
		return $this->archived() ? array( 'scale_status' => 'archived' ) : array();
	}

	public function columns(): array {
		return array(
			new Column( 'name', __( 'Name', 'rooster-lms' ), false, 'start', false ),
			new Column( 'bands', __( 'Bands', 'rooster-lms' ) ),
			new Column( 'default', __( 'Default', 'rooster-lms' ) ),
			new Column( 'uses', __( 'Courses', 'rooster-lms' ), false, 'end' ),
		);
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
		return Bulk::fields( GradeScalesPage::BULK );
	}

	public function caption(): string {
		return __( 'Grade scales', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $this->archived() ? __( 'No archived grade scales.', 'rooster-lms' ) : __( 'No grade scales yet. Add one to show a letter such as B next to the scores of quizzes and assignments.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-ma-scales';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, GradeScalesPage::CAP );
	}

	public function page( TableQuery $q ): TablePage {
		$rows       = array_values( array_filter( Services::grade_scales()->all( true ), fn( GradeScale $s ): bool => $this->archived() ? 1 !== $s->state : 1 === $s->state ) );
		$this->uses = array();
		if ( array() !== $rows ) {
			foreach ( Db::rows( 'SELECT grade_scale_id AS id, COUNT(*) AS n FROM %i WHERE grade_scale_id IS NOT NULL AND grade_scale_id > 0 GROUP BY grade_scale_id', Db::table( 'courses' ) ) as $row ) {
				$this->uses[ (int) $row['id'] ] = (int) $row['n'];
			}
		}
		return new TablePage( $rows, count( $rows ) );
	}

	public static function bands_text( GradeScale $scale ): string {
		$parts = array();
		foreach ( array_reverse( $scale->bands ) as $band ) {
			/* translators: 1: a band's label (a letter), 2: the lowest score of the band in percent, e.g. 90%. */
			$parts[] = sprintf( __( '%1$s from %2$s', 'rooster-lms' ), $band['label'], \RoosterLMS\Admin\MA\Screen::percent( (float) $band['min_percent'] ) );
		}
		return implode( ' · ', $parts );
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof GradeScale ) {
			return '';
		}
		$edit    = GradeScalesPage::url(
			array(
				'action' => 'edit',
				'scale'  => $row->id,
			)
		);
		$actions = array( RowActions::edit( $edit ) );
		if ( ! $row->is_default && 1 === $row->state ) {
			$actions[] = RowActions::action( __( 'Make default', 'rooster-lms' ), GradeScalesPage::MAKE_DEFAULT, $row->id );
		}
		$actions[] = 1 === $row->state ? RowActions::archive( GradeScalesPage::ARCHIVE, $row->id ) : RowActions::restore( GradeScalesPage::RESTORE, $row->id );
		$actions[] = RowActions::delete( GradeScalesPage::DELETE, $row->id, $row->name );
		return '<tr data-scale="' . esc_attr( (string) $row->id ) . '">' . DataTable::check_cell( $row->id, $row->name )
			. '<td><strong><a href="' . esc_url( $edit ) . '">' . esc_html( $row->name ) . '</a></strong>' . RowActions::html( $actions ) . '</td>'
			. '<td>' . esc_html( self::bands_text( $row ) ) . '</td>'
			. '<td>' . ( $row->is_default ? Ui::badge( __( 'Default', 'rooster-lms' ), 'primary' ) : '' ) . '</td>'
			. '<td>' . esc_html( number_format_i18n( $this->uses[ $row->id ] ?? 0 ) ) . '</td></tr>';
	}

	public static function none_yet(): bool {
		return ! GradeScales::in_use();
	}
}
