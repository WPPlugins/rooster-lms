<?php

namespace RoosterLMS\Reports\Export;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum ExportFormat: string {
	case XLSX = 'xlsx';
	case CSV  = 'csv';

	public function content_type(): string {
		return self::XLSX === $this ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=UTF-8';
	}
}
