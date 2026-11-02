<?php

namespace RoosterLMS\Live\Providers;

use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

interface ProviderAccount {

	public const ACCOUNT_OPTION = 'account_id';

	public function accounts( int $user_id ): array;

	public function account_id( Session $s ): int;

	public function account_label( Session $s ): string;
}
