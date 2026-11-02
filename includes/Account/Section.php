<?php

namespace RoosterLMS\Account;

defined( 'ABSPATH' ) || exit;

final class Section {

	public const GROUPS = array( 'main', 'communication', 'progress', 'account' );

	public const MODES = array( 'learner', 'staff', 'both' );

	public const SLUG = '/^[a-z0-9][a-z0-9-]{0,39}$/';

	public function __construct(
		public readonly string $slug,
		public readonly string $label,
		public readonly string $group,
		public readonly string $mode,
		public readonly int $order,
		private readonly \Closure $visible,
		private readonly ?\Closure $render = null,
		private readonly ?\Closure $badge = null,
		public readonly string $icon = '',
		public readonly string $url = ''
	) {}

	public function is_valid(): bool {
		return 1 === preg_match( self::SLUG, $this->slug )
			&& '' !== trim( $this->label )
			&& in_array( $this->group, self::GROUPS, true )
			&& in_array( $this->mode, self::MODES, true )
			&& ( null !== $this->render || '' !== $this->url );
	}

	public function in_mode( AccountMode $mode ): bool {
		return 'both' === $this->mode || $mode->value === $this->mode;
	}

	public function visible( AccountViewer $viewer ): bool {
		return (bool) ( $this->visible )( $viewer );
	}

	public function badge( AccountViewer $viewer ): ?int {
		if ( null === $this->badge ) {
			return null;
		}
		$badge = $this->badge;
		return $viewer->badge( $this->mode . ':' . $this->slug, static fn() => $badge( $viewer ) );
	}

	public function render( AccountViewer $viewer ): string {
		return null === $this->render ? '' : (string) ( $this->render )( $viewer );
	}

	public function is_link(): bool {
		return '' !== $this->url;
	}
}
