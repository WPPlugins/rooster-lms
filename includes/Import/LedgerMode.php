<?php

namespace RoosterLMS\Import;

defined( 'ABSPATH' ) || exit;

enum LedgerMode: int {
	case COPIED   = 1;
	case ADOPTED  = 2;
	case EXTERNAL = 3;
}
