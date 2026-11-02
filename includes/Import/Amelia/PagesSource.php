<?php

namespace RoosterLMS\Import\Amelia;

use RoosterLMS\Data\Db;
use RoosterLMS\Import\Amelia\Steps\ShortcodesStep;
use RoosterLMS\Import\Detection;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\Source;

defined( 'ABSPATH' ) || exit;

final class PagesSource implements Source {

	public const ID = 'amelia_pages';

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Amelia shortcodes in pages and templates', 'rooster-lms' );
	}

	public function detect(): Detection {
		$posts  = count( ShortcodesStep::candidates() );
		$ledger = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE source_lms = %s', Db::table( 'import_map' ), self::ID );
		return new Detection(
			$posts > 0 || $ledger > 0,
			array(),
			array(
				'posts:ameliaevents'   => $posts,
				'ledger:amelia_pages'  => $ledger,
				'ledger:amelia_events' => self::events_imported(),
			)
		);
	}

	public function steps(): array {
		return array( new ShortcodesStep() );
	}

	public function preflight( ImportContext $c ): array {
		return 0 === self::events_imported()
			? array(
				array(
					'check'     => 'amelia_not_imported',
					'object_id' => 0,
				),
			)
			: array();
	}

	public static function events_imported(): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE source_lms = %s AND source_type = %s', Db::table( 'import_map' ), AmeliaSource::ID, 'event' );
	}
}
