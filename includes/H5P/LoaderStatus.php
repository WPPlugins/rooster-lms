<?php

namespace RoosterLMS\H5P;

defined( 'ABSPATH' ) || exit;

enum LoaderStatus: string {
	case READY          = 'ready';
	case FOREIGN_CORE   = 'foreign_core';
	case MISSING_VENDOR = 'missing_vendor';
}
