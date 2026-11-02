<?php

namespace RoosterLMS\UI;

defined( 'ABSPATH' ) || exit;

final class Filter {

	public const SELECT = 'select';

	public const MULTI = 'multi';

	public const TOGGLE = 'toggle';

	public function __construct(
		public readonly string $key,
		public readonly string $label,
		public readonly array $options,
		public readonly string $type = self::SELECT,
		public readonly string $depends = '',
		public readonly string $hint = ''
	) {}

	public function allows( string $value ): bool {
		return '' !== $value && array_key_exists( $value, $this->options );
	}
}
