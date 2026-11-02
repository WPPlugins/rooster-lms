<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class CurriculumLayout {

	public function __construct(
		public readonly array $sections,
		public readonly array $items
	) {}
}
