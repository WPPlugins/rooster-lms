<?php

namespace RoosterLMS\Import\Lms;

defined( 'ABSPATH' ) || exit;

final class Signals {

	public function __construct(
		public readonly array $plugins,
		public readonly array $version_options = array(),
		public readonly array $floors = array(),
		public readonly array $options = array(),
		public readonly array $tables = array(),
		public readonly array $optional_tables = array(),
		public readonly array $table_probes = array(),
		public readonly array $columns = array(),
		public readonly array $post_types = array(),
		public readonly array $addons = array(),
		public readonly array $table_prefixes = array()
	) {}
}
