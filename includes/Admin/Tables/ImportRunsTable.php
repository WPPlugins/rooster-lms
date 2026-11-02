<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\RunView;
use RoosterLMS\Data\Db;
use RoosterLMS\I18n\Format;
use RoosterLMS\Jobs\Run;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class ImportRunsTable extends AdminTable {

	public const ID = 'admin.import-runs';

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::IMPORT_SLUG;
	}

	public function columns(): array {
		return array(
			new Column( 'run', __( 'Run', 'rooster-lms' ), false, 'start', false ),
			new Column( 'kind', __( 'Kind', 'rooster-lms' ) ),
			new Column( 'status', __( 'Status', 'rooster-lms' ) ),
			new Column( 'started', __( 'Started', 'rooster-lms' ) ),
			new Column( 'finished', __( 'Finished', 'rooster-lms' ) ),
		);
	}

	public function per_page_options(): array {
		return array( 20, 50, 100 );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Runs', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return __( 'No import has run yet.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-import-runs';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, AdminModule::IMPORT_CAP );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$like  = $wpdb->esc_like( 'import' ) . '%';
		$runs  = array_map( array( Run::class, 'from_row' ), Db::rows( 'SELECT * FROM %i WHERE kind LIKE %s ORDER BY id DESC LIMIT %d OFFSET %d', Db::table( 'runs' ), $like, $q->per_page, $q->offset() ) );
		$total = $q->known_total ?? ( 1 === $q->page && count( $runs ) < $q->per_page ? count( $runs ) : (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE kind LIKE %s', Db::table( 'runs' ), $like ) );
		return new TablePage( $runs, $total );
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof Run ) {
			return '';
		}
		$format = Format::datetime_format();
		return sprintf(
			'<tr data-run="%2$d"><td><a href="%1$s">#%2$d</a></td><td><code>%3$s</code></td><td>%4$s</td><td>%5$s</td><td>%6$s</td></tr>',
			esc_url( AdminModule::page_url( AdminModule::IMPORT_SLUG, array( 'run' => $row->id ) ) ),
			(int) $row->id,
			esc_html( $row->kind ),
			esc_html( RunView::status_label( $row->status ) ),
			esc_html( null === $row->started_at ? '—' : Format::date( $row->started_at, $format ) ),
			esc_html( null === $row->finished_at ? '—' : Format::date( $row->finished_at, $format ) )
		);
	}
}
