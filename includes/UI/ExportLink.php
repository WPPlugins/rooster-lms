<?php

namespace RoosterLMS\UI;

defined( 'ABSPATH' ) || exit;

final class ExportLink {

	public const REST_TOKEN = 'rest_token';

	public const URL = 'url';

	public function __construct(
		public readonly string $format,
		public readonly string $label,
		public readonly string $kind,
		public readonly string $target,
		public readonly array $map = array(),
		public readonly bool $shown = false,
		public readonly bool $sheets = false
	) {}
}
