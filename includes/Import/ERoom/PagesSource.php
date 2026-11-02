<?php

namespace RoosterLMS\Import\ERoom;

use RoosterLMS\Data\Db;
use RoosterLMS\Import\Detection;
use RoosterLMS\Import\ERoom\Steps\ContentStep;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\Source;

defined( 'ABSPATH' ) || exit;

final class PagesSource implements Source {

	public const ID = 'eroom_pages';

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'eRoom shortcodes and widgets in pages', 'rooster-lms' );
	}

	public function detect(): Detection {
		$posts  = count( ContentStep::candidates( true ) );
		$ledger = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE source_lms = %s', Db::table( 'import_map' ), self::ID );
		return new Detection(
			$posts > 0 || $ledger > 0,
			array(),
			array(
				'posts:eroom_tags'      => $posts,
				'ledger:eroom_pages'    => $ledger,
				'ledger:eroom_meetings' => self::imported(),
			)
		);
	}

	public function steps(): array {
		return array( new ContentStep() );
	}

	public function preflight( ImportContext $c ): array {
		return 0 === self::imported()
			? array(
				array(
					'check'     => 'eroom_not_imported',
					'object_id' => 0,
				),
			)
			: array();
	}

	public static function imported(): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE source_lms = %s AND source_type = %s', Db::table( 'import_map' ), ERoomSource::ID, 'meeting' );
	}
}
