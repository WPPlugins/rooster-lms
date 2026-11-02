<?php

namespace RoosterLMS\Persons\Render;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;

defined( 'ABSPATH' ) || exit;

final class StaffLine {

	public static function profiles( array $user_ids ): array {
		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $user_ids ) {
			return array();
		}
		$profiles = Services::staff_profiles()->for_users( $user_ids, Names::display_language() );
		$photos   = array();
		foreach ( $profiles as $profile ) {
			if ( (int) $profile['photo_id'] > 0 ) {
				$photos[] = (int) $profile['photo_id'];
			}
		}
		if ( array() !== $photos ) {
			_prime_post_caches( array_values( array_unique( $photos ) ), false, true );
		}
		return $profiles;
	}

	public static function picture( int $user_id, int $size, string $css_class, array $profiles ): string {
		$photo = (int) ( $profiles[ $user_id ]['photo_id'] ?? 0 );
		if ( $photo > 0 ) {
			$img = (string) wp_get_attachment_image(
				$photo,
				array( 2 * $size, 2 * $size ),
				false,
				array(
					'alt'     => '',
					'class'   => $css_class . ' rooster-lms-staff-photo',
					'width'   => (string) $size,
					'height'  => (string) $size,
					'loading' => 'lazy',
				)
			);
			if ( '' !== $img ) {
				return $img;
			}
		}
		return \RoosterLMS\UI\Avatar::html( $user_id, $size, $css_class, true, 0 );
	}

	public static function name( \WP_User $user, array $profiles ): string {
		$profile = $profiles[ $user->ID ] ?? null;
		if ( null === $profile || '' === (string) $profile['url'] ) {
			return esc_html( $user->display_name );
		}
		$name = '' !== (string) $profile['name'] ? (string) $profile['name'] : $user->display_name;
		return '<a class="rooster-lms-staff-profile" href="' . esc_url( (string) $profile['url'] ) . '">' . esc_html( $name ) . '</a>';
	}
}
