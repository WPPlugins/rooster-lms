<?php

namespace RoosterLMS\Import;

defined( 'ABSPATH' ) || exit;

interface UndoGuard {

	public function before_undo( ImportContext $c ): void;
}
