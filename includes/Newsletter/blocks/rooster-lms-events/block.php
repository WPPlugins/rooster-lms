<?php

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- they are Newsletter's, not globals.
$rooster_lms_events = \RoosterLMS\Newsletter\EventsBlock::render(
	isset( $options ) && is_array( $options ) ? $options : array(),
	isset( $context ) && is_array( $context ) ? $context : array(),
	isset( $composer ) && is_array( $composer ) ? $composer : array()
);
$options            = $rooster_lms_events['options'];
if ( isset( $out ) && is_array( $out ) ) {
	$out['stop'] = ! empty( $out['stop'] ) || $rooster_lms_events['stop'];
	$out['skip'] = ! empty( $out['skip'] ) || $rooster_lms_events['skip'];
}
// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
\RoosterLMS\Newsletter\EventsBlock::allow_css();
echo wp_kses( $rooster_lms_events['html'], \RoosterLMS\Newsletter\EventsBlock::allowed() );
\RoosterLMS\Newsletter\EventsBlock::release_css();
