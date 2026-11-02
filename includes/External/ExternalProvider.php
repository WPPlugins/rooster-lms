<?php

namespace RoosterLMS\External;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum ExternalProvider: int {
	case UDEMY = 1;
	case OTHER = 9;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public static function from_slug( string $slug ): ?self {
		foreach ( self::cases() as $case ) {
			if ( $case->slug() === $slug ) {
				return $case;
			}
		}
		return null;
	}

	public static function slugs(): array {
		return array_map( static fn( self $c ): string => $c->slug(), self::cases() );
	}

	public function name_shown(): string {
		return self::UDEMY === $this ? 'Udemy' : '';
	}

	public function default_button(): string {
		return self::UDEMY === $this
			/* translators: %s: provider name, e.g. Udemy. */
			? sprintf( __( 'Get it on %s', 'rooster-lms' ), 'Udemy' )
			: __( 'Go to the course', 'rooster-lms' );
	}
}
