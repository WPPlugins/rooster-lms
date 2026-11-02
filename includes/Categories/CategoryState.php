<?php

namespace RoosterLMS\Categories;

defined( 'ABSPATH' ) || exit;

enum CategoryState: int {
	case ACTIVE  = 1;
	case DELETED = 2;
}
