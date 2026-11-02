<?php

namespace RoosterLMS\Live\Providers;

use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

final class Registry {

	private ?array $providers = null;

	public function all(): array {
		if ( null === $this->providers ) {
			$filtered = apply_filters( 'rooster_lms_live_providers', $this->defaults() );
			$out      = array();
			foreach ( ProviderKey::cases() as $case ) {
				$provider = is_array( $filtered ) ? ( $filtered[ $case->slug() ] ?? null ) : null;
				if ( $provider instanceof Provider && $provider->key() === $case->slug() ) {
					$out[ $case->slug() ] = $provider;
				}
			}
			$this->providers = $out;
		}
		return $this->providers;
	}

	public function available(): array {
		return array_filter( $this->all(), static fn( Provider $p ): bool => $p->available() );
	}

	public function has( string $key ): bool {
		return isset( $this->all()[ $key ] );
	}

	public function get( string $key ): ?Provider {
		return $this->all()[ $key ] ?? null;
	}

	public function for_session( Session $s ): ?Provider {
		return $this->get( $s->provider->slug() );
	}

	public function forget(): void {
		$this->providers = null;
	}

	private function defaults(): array {
		$out = array();
		foreach ( array( new LinkProvider(), new ZoomProvider(), new ERoomProvider(), new InPersonProvider(), new StreamProvider() ) as $provider ) {
			$out[ $provider->key() ] = $provider;
		}
		return $out;
	}
}
