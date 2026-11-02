<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\ImportPage;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\Findings;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class FindingsTable extends AdminTable {

	public const ID = 'admin.findings';

	private ?array $counts = null;

	public function __construct( int $run = 0, int $view = 0 ) {
		if ( $run > 0 ) {
			$this->context = array(
				'run'  => $run,
				'view' => $view > 0 ? $view : $run,
			);
		}
	}

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::IMPORT_SLUG;
	}

	protected function page_args(): array {
		return array( 'run' => $this->ctx( 'view' ) > 0 ? $this->ctx( 'view' ) : $this->ctx( 'run' ) );
	}

	public function counts(): array {
		if ( null === $this->counts ) {
			$this->counts = $this->ctx( 'run' ) > 0 ? ( new Findings() )->counts( $this->ctx( 'run' ) ) : array();
		}
		return $this->counts;
	}

	public function columns(): array {
		return array(
			new Column( 'id', __( 'ID', 'rooster-lms' ), false, 'end', false ),
			new Column( 'check', __( 'Check', 'rooster-lms' ) ),
			new Column( 'object', __( 'Object', 'rooster-lms' ) ),
			new Column( 'detail', __( 'Detail', 'rooster-lms' ) ),
		);
	}

	public function filters(): array {
		$options = array( '' => __( 'Every check', 'rooster-lms' ) );
		foreach ( array_keys( $this->counts() ) as $check ) {
			$options[ (string) $check ] = (string) $check;
		}
		return count( $options ) > 2 ? array( new Filter( 'check', __( 'Check', 'rooster-lms' ), $options ) ) : array();
	}

	public function local_filters(): array {
		return array() === $this->filters() ? array() : array( 'check' => array() );
	}

	public function filter_values( mixed $row ): array {
		return is_array( $row ) ? array( 'check' => array( (string) $row['check'] ) ) : array();
	}

	public function per_page_options(): array {
		return array( 50, ImportPage::REPORT_PAGE, 200 );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Details', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return __( 'No findings.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-findings';
	}

	public function can_view( int $user_id, array $context ): bool {
		$run = (int) ( $context['run'] ?? 0 );
		if ( $run <= 0 || ! self::user_can( $user_id, AdminModule::IMPORT_CAP ) ) {
			return false;
		}
		$found = Services::runs()->get( $run );
		return null !== $found && 'import' === $found->handler_kind();
	}

	public function page( TableQuery $q ): TablePage {
		$run    = $this->ctx( 'run' );
		$check  = (string) $q->filter( 'check' );
		$counts = $this->counts();
		if ( '' === $check ) {
			$rows = ( new Findings() )->page( $run, 0, $q->per_page, $q->offset() );
		} else {
			$rows = array();
			foreach ( Db::rows( 'SELECT id, check_key, object_type, object_id, detail FROM %i WHERE run_id = %d AND check_key = %s ORDER BY id LIMIT %d OFFSET %d', Db::table( 'findings' ), $run, $check, $q->per_page, $q->offset() ) as $row ) {
				$detail = is_string( $row['detail'] ) ? json_decode( $row['detail'], true ) : null;
				$rows[] = array(
					'id'          => (int) $row['id'],
					'check'       => (string) $row['check_key'],
					'object_type' => (int) $row['object_type'],
					'object_id'   => (int) $row['object_id'],
					'detail'      => is_array( $detail ) ? $detail : array(),
				);
			}
		}
		return new TablePage( $rows, '' === $check ? array_sum( $counts ) : (int) ( $counts[ $check ] ?? 0 ) );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$type = ImportObject::tryFrom( (int) $row['object_type'] );
		return sprintf(
			'<tr><td>%1$d</td><td><code>%2$s</code></td><td>%3$s #%4$d</td><td><code>%5$s</code></td></tr>',
			(int) $row['id'],
			esc_html( (string) $row['check'] ),
			esc_html( null === $type ? (string) $row['object_type'] : strtolower( $type->name ) ),
			(int) $row['object_id'],
			esc_html( ImportPage::detail( (array) $row['detail'] ) )
		);
	}
}
