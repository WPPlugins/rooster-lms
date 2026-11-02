<?php

namespace RoosterLMS\Content;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum UnitType: int {
	case LESSON     = 1;
	case QUIZ       = 2;
	case PACKAGE    = 3;
	case ASSIGNMENT = 4;
	case LIVE       = 5;
	case EXTERNAL   = 6;
	case H5P        = 7;

	public function is_content_controlled(): bool {
		return self::PACKAGE === $this || self::EXTERNAL === $this;
	}

	public function completes_itself(): bool {
		return self::PACKAGE === $this || self::EXTERNAL === $this || self::QUIZ === $this || self::ASSIGNMENT === $this || self::H5P === $this;
	}
}
