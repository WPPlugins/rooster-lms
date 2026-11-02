<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\QuizScreens;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

abstract class QuizHistoryTable extends AdminTable {

	public function __construct( int $quiz = 0 ) {
		if ( $quiz > 0 ) {
			$this->context = array( 'quiz' => $quiz );
		}
	}

	abstract protected function history( int $quiz, int $limit, int $offset, bool $oldest_first ): array;

	abstract protected function history_total( int $quiz ): int;

	protected function page_args(): array {
		return array( 'quiz' => $this->ctx( 'quiz' ) );
	}

	public function arg_prefix(): string {
		return 'history_';
	}

	public function default_order(): array {
		return array( 'applied', 'desc' );
	}

	public function caption(): string {
		return __( 'History', 'rooster-lms' );
	}

	public function can_view( int $user_id, array $context ): bool {
		$quiz = (int) ( $context['quiz'] ?? 0 );
		if ( $quiz <= 0 || ! self::user_can( $user_id, QuizScreens::CAP ) ) {
			return false;
		}
		$unit = Services::unit_repo()->get_many( array( $quiz ) )[ $quiz ] ?? null;
		return null !== $unit && UnitType::QUIZ === $unit->type && (int) $unit->home_post_id > 0 && self::user_can( $user_id, 'edit_post', (int) $unit->home_post_id );
	}

	public function page( TableQuery $q ): TablePage {
		$quiz = $this->ctx( 'quiz' );
		$rows = $this->history( $quiz, $q->per_page, $q->offset(), 'asc' === $q->order );
		return new TablePage( $rows, $this->counted( $q, count( $rows ), fn(): int => $this->history_total( $quiz ) ) );
	}

	protected static function author( array $row ): string {
		if ( (int) $row['actor_id'] <= 0 ) {
			return __( 'System', 'rooster-lms' );
		}
		/* translators: %d: user ID. */
		return null === $row['actor_name'] ? sprintf( __( 'Deleted user #%d', 'rooster-lms' ), (int) $row['actor_id'] ) : (string) $row['actor_name'];
	}
}
