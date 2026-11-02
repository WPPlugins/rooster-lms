<?php

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'rooster_lms_current_look' ) ) {
	function rooster_lms_current_look(): string {
		return \RoosterLMS\UI\Looks::current();
	}
}

if ( ! function_exists( 'rooster_lms_apparent_root' ) ) {
	function rooster_lms_apparent_root( array $context = array() ): ?array {
		return \RoosterLMS\Orgs\ApparentRoot::resolve( $context );
	}
}
