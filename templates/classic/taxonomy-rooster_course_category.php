<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase -- template hierarchy name.

defined( 'ABSPATH' ) || exit;

get_header();

\RoosterLMS\Routing\Templates::classic_print( 'taxonomy-rooster_course_category' );

get_footer();
