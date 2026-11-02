<?php

namespace RoosterLMS\Spreadsheet;

defined( 'ABSPATH' ) || exit;

final class Sheet {

	public function __construct( public readonly bool $date1904, private \Closure $rows ) {}

	public function rows(): \Generator {
		foreach ( ( $this->rows )() as $number => $cells ) {
			yield (int) $number => $cells;
		}
	}
}
