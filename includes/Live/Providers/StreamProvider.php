<?php

namespace RoosterLMS\Live\Providers;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Live\Crypto;
use RoosterLMS\Live\Lesson\Embed;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

final class StreamProvider implements Provider {

	public function key(): string {
		return ProviderKey::STREAM->slug();
	}

	public function label(): string {
		return __( 'Live stream (embedded)', 'rooster-lms' );
	}

	public function available(): bool {
		return true;
	}

	public function supports( string $feature ): bool {
		return self::RECURRENCE === $feature;
	}

	public function save( Session $s, array $input ): ProviderResult {
		unset( $input );
		if ( '' === Embed::src( Crypto::open( $s->stream_url_sealed ) ) ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'field'  => 'stream_url',
					'reason' => 'required',
				)
			);
		}
		return new ProviderResult( '', '', Crypto::open( $s->studio_url_sealed ) );
	}

	public function delete( Session $s ): void {}

	public function join_url( Session $s, int $user_id ): string {
		unset( $s, $user_id );
		return '';
	}

	public function host_url( Session $s ): string {
		$studio = Crypto::open( $s->studio_url_sealed );
		return '' !== $studio ? $studio : Crypto::open( $s->host_url_sealed );
	}
}
