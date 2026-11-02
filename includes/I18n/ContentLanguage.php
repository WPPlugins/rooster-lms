<?php

namespace RoosterLMS\I18n;

defined( 'ABSPATH' ) || exit;

interface ContentLanguage {

	public function language_from_content(): bool;
}
