<?php

namespace RoosterLMS\Live\Providers;

use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

final class InPersonProvider implements Provider {

	public function key(): string {
		return ProviderKey::IN_PERSON->slug();
	}

	public function label(): string {
		return __( 'In person', 'rooster-lms' );
	}

	public function available(): bool {
		return true;
	}

	public function supports( string $feature ): bool {
		return self::RECURRENCE === $feature;
	}

	public function save( Session $s, array $input ): ProviderResult {
		unset( $s, $input );
		return new ProviderResult( '', '', '' );
	}

	public function delete( Session $s ): void {}

	public function join_url( Session $s, int $user_id ): string {
		unset( $s, $user_id );
		return '';
	}

	public function host_url( Session $s ): string {
		unset( $s );
		return '';
	}
}
