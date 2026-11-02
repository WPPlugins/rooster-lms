<?php

namespace RoosterLMS\Import\Lms\Content;

defined( 'ABSPATH' ) || exit;

abstract class Rules {

	public function shortcodes(): array {
		return array();
	}

	public function shortcode_prefixes(): array {
		return array();
	}

	public function blocks(): array {
		return array();
	}

	public function block_namespaces(): array {
		return array();
	}

	public function elementor(): array {
		return array();
	}

	public function elementor_prefixes(): array {
		return array();
	}

	public function video_shortcodes(): array {
		return array();
	}
}
