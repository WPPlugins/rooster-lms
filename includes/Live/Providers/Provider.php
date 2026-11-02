<?php

namespace RoosterLMS\Live\Providers;

use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

interface Provider {

	public const CREATE = 'create';

	public const RECURRENCE = 'recurrence';

	public const WEBINAR = 'webinar';

	public const MEET = 'meet';

	public const TEAMS = 'teams';

	public function key(): string;

	public function label(): string;

	public function available(): bool;

	public function supports( string $feature ): bool;

	public function save( Session $s, array $input ): ProviderResult;

	public function delete( Session $s ): void;

	public function join_url( Session $s, int $user_id ): string;

	public function host_url( Session $s ): string;
}
