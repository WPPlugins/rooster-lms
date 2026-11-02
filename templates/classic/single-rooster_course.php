<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase -- template hierarchy name.

defined( 'ABSPATH' ) || exit;

get_header();

while ( have_posts() ) {
	the_post();
	\RoosterLMS\Routing\Templates::classic_print( 'single-rooster_course' );
}

get_footer();
