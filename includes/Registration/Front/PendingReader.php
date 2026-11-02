<?php

namespace RoosterLMS\Registration\Front;

use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class PendingReader {

	public static function expired( string $token ): bool {
		return Services::registration_pending()->expired( $token );
	}

	public static function renew( string $email ): ?array {
		return Services::registration_pending()->renew( $email );
	}
}
