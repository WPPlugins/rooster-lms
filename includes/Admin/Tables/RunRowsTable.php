<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\QuizScreens;
use RoosterLMS\Assessment\RegradeRow;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Run;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

abstract class RunRowsTable extends AdminTable {

	public const PER_PAGE = 50;

	protected array $names = array();

	private int $total = 0;

	public function __construct( int $quiz = 0, int $run = 0 ) {
		if ( $quiz > 0 && $run > 0 ) {
			$this->context = array(
				'quiz' => $quiz,
				'run'  => $run,
			);
		}
	}

	abstract protected function kinds(): array;

	protected function row_kind(): int {
		return RegradeRow::CHANGED;
	}

	protected function page_args(): array {
		return array(
			'quiz' => $this->ctx( 'quiz' ),
			'run'  => $this->ctx( 'run' ),
		);
	}

	public function per_page_options(): array {
		return array( 25, self::PER_PAGE, 100, 200 );
	}

	public function total(): int {
		return $this->total;
	}

	public function can_view( int $user_id, array $context ): bool {
		$quiz = (int) ( $context['quiz'] ?? 0 );
		$run  = (int) ( $context['run'] ?? 0 );
		if ( $quiz <= 0 || $run <= 0 || ! self::user_can( $user_id, QuizScreens::CAP ) ) {
			return false;
		}
		$unit = Services::unit_repo()->get_many( array( $quiz ) )[ $quiz ] ?? null;
		if ( null === $unit || UnitType::QUIZ !== $unit->type || (int) $unit->home_post_id <= 0 || ! self::user_can( $user_id, 'edit_post', (int) $unit->home_post_id ) ) {
			return false;
		}
		$found = Services::runs()->get( $run );
		return $found instanceof Run && in_array( $found->kind, array_map( static fn( string $kind ): string => $kind . ':' . $quiz, $this->kinds() ), true );
	}

	public function page( TableQuery $q ): TablePage {
		$rows = Services::regrades()->rows( $this->ctx( 'run' ), 0, $q->per_page, $this->row_kind(), $q->offset() );
		if ( null !== $q->known_total ) {
			$total = $q->known_total;
		} elseif ( 1 === $q->page && count( $rows ) < $q->per_page ) {
			$total = count( $rows );
		} else {
			$run     = Services::runs()->get( $this->ctx( 'run' ) );
			$preview = null !== $run && str_ends_with( $run->handler_kind(), '_apply' ) ? $run->parent_id : $this->ctx( 'run' );
			$total   = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE run_id = %d AND kind = %d', Db::table( 'regrades' ), $preview, $this->row_kind() );
		}
		$this->total = $total;
		$this->names = array() === $rows ? array() : QuizScreens::names( array_map( static fn( RegradeRow $r ): int => $r->user_id, $rows ) );
		return new TablePage( $rows, $total );
	}

	protected function attempt_url( RegradeRow $r ): string {
		return AdminModule::page_url(
			AdminModule::ATTEMPTS_SLUG,
			array(
				'quiz'    => $this->ctx( 'quiz' ),
				'attempt' => $r->attempt_id,
			)
		);
	}
}
