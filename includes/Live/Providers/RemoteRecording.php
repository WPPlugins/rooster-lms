<?php

namespace RoosterLMS\Live\Providers;

defined( 'ABSPATH' ) || exit;

final class RemoteRecording {

	public const LINK = 'link';

	public const FILE = 'file';

	public function __construct(
		public readonly string $kind,
		public readonly string $handle = '',
		public readonly string $url = '',
		public readonly string $mime = '',
		public readonly int $size = 0,
		public readonly string $external_id = '',
		public readonly string $started_at = ''
	) {}
}
