<?php

namespace RoosterLMS\Account\Render;

use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Blocks\Tables\AccountAttemptsTable;
use RoosterLMS\UI\DataTable;

defined( 'ABSPATH' ) || exit;

final class Quizzes {

	public static function render( AccountViewer $viewer ): string {
		unset( $viewer );
		return DataTable::render( new AccountAttemptsTable() );
	}
}
