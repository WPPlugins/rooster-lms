<?php

defined( 'ABSPATH' ) || exit;

$rooster_lms_o         = \RoosterLMS\Newsletter\EventsBlock::clean( isset( $options ) && is_array( $options ) ? $options : array() );
$rooster_lms_user      = get_current_user_id();
$rooster_lms_sig       = $rooster_lms_o['invitation'] > 0 ? \RoosterLMS\Newsletter\EventsBlock::sign_for( (int) $rooster_lms_o['invitation'], $rooster_lms_user ) : '';
$rooster_lms_languages = \RoosterLMS\Newsletter\EventsBlock::languages();
$rooster_lms_type      = isset( $context['type'] ) ? (string) $context['type'] : '';

echo '<input type="hidden" name="options[rsvp_sig]" value="' . esc_attr( $rooster_lms_sig ) . '">';

$fields->select(
	'mode',
	__( 'Show', 'rooster-lms' ),
	array(
		'next' => __( 'Next upcoming events', 'rooster-lms' ),
		'one'  => __( 'One event', 'rooster-lms' ),
	),
	array( 'reload' => true )
);

if ( 'one' === $rooster_lms_o['mode'] ) {
	$rooster_lms_picker = \RoosterLMS\Newsletter\EventsBlock::picker();
	$fields->select(
		'occurrence',
		__( 'Event', 'rooster-lms' ),
		array( '0' => __( 'Choose an event', 'rooster-lms' ) ) + $rooster_lms_picker,
		array(
			'reload'      => true,
			'description' => array() === $rooster_lms_picker ? esc_html__( 'No public live lesson is scheduled in the next 12 months.', 'rooster-lms' ) : esc_html__( 'The public live lessons of the next 12 months, in the session\'s own time zone.', 'rooster-lms' ),
		)
	);
	if ( $rooster_lms_o['occurrence'] > 0 ) {
		$rooster_lms_invitations = \RoosterLMS\Newsletter\EventsBlock::invitations( (int) $rooster_lms_o['occurrence'], $rooster_lms_user );
		$fields->select(
			'invitation',
			__( 'RSVP buttons', 'rooster-lms' ),
			array( '0' => __( 'None (Details link only)', 'rooster-lms' ) ) + $rooster_lms_invitations,
			array(
				'reload'      => true,
				'description' => array() === $rooster_lms_invitations
					? esc_html__( 'No RSVP invitation of this lesson that you may manage: make one in the course\'s "Invitations and RSVP" box, then choose it here.', 'rooster-lms' )
					: esc_html__( 'Every subscriber gets personal answer buttons of this invitation; people not on it yet are added when the newsletter is sent (source "Newsletter list"). Its answers show in the invitation\'s report.', 'rooster-lms' ),
			)
		);
	}
} else {
	echo '<div class="tnp-field-row"><div class="tnp-field-col-2">';
	$fields->select_number( 'count', __( 'Events', 'rooster-lms' ), 1, \RoosterLMS\Newsletter\EventsBlock::MAX_COUNT );
	echo '</div><div class="tnp-field-col-2">';
	$fields->select_number( 'months', __( 'Months ahead', 'rooster-lms' ), 1, \RoosterLMS\Newsletter\EventsBlock::MAX_MONTHS );
	echo '</div><div style="clear: both"></div></div>';
	$fields->terms( \RoosterLMS\Content\Taxonomies::COURSE_CATEGORY, __( 'Course categories', 'rooster-lms' ), array( 'name' => 'categories' ) );
	echo '<div class="tnp-field-row"><div class="tnp-field-col-2">';
	$fields->select(
		'delivery',
		__( 'Delivery', 'rooster-lms' ),
		array(
			''          => __( 'Any', 'rooster-lms' ),
			'online'    => __( 'Online', 'rooster-lms' ),
			'in_person' => __( 'In person', 'rooster-lms' ),
			'hybrid'    => __( 'Hybrid', 'rooster-lms' ),
		)
	);
	echo '</div><div class="tnp-field-col-2">';
	$fields->text( 'city', __( 'City', 'rooster-lms' ), array( 'description' => esc_html__( 'Venue city (empty = any).', 'rooster-lms' ) ) );
	echo '</div><div style="clear: both"></div></div>';
	$rooster_lms_trainers = \RoosterLMS\Events\Facets::choices()['trainers'];
	$fields->select( 'trainer', __( 'Trainer', 'rooster-lms' ), array( '0' => __( 'Any', 'rooster-lms' ) ) + $rooster_lms_trainers );
	$fields->yesno( 'series', __( 'One entry per series (its next date)', 'rooster-lms' ) );
}

echo '<div class="tnp-accordion">';

echo '<h3>' . esc_html__( 'Appearance', 'rooster-lms' ) . '</h3><div>';
$fields->select(
	'layout',
	__( 'Layout', 'rooster-lms' ),
	array(
		'cards' => __( 'Cards', 'rooster-lms' ),
		'list'  => __( 'List', 'rooster-lms' ),
	)
);
echo '<div class="tnp-field-row">';
echo '<div class="tnp-field-col-4">';
$fields->yesno( 'show_image', __( 'Image', 'rooster-lms' ) );
echo '</div><div class="tnp-field-col-4">';
$fields->yesno( 'show_course', __( 'Course', 'rooster-lms' ) );
echo '</div><div class="tnp-field-col-4">';
$fields->yesno( 'show_venue', __( 'Venue', 'rooster-lms' ) );
echo '</div><div class="tnp-field-col-4">';
$fields->yesno( 'show_calendar', __( 'Calendar links', 'rooster-lms' ) );
echo '</div><div style="clear: both"></div></div>';
$fields->text( 'heading', __( 'Heading', 'rooster-lms' ), array( 'description' => esc_html__( 'Empty: no heading.', 'rooster-lms' ) ) );
$fields->button(
	'button',
	__( 'Buttons', 'rooster-lms' ),
	array(
		'url'            => false,
		'label'          => false,
		'family_default' => true,
		'size_default'   => true,
		'weight_default' => true,
	)
);
echo '</div>';

echo '<h3>' . esc_html__( 'Labels and language', 'rooster-lms' ) . '</h3><div>';
$fields->text( 'details_label', __( 'Details link', 'rooster-lms' ), array( 'placeholder' => __( 'Details', 'rooster-lms' ) ) );
$fields->text( 'yes_label', __( 'Yes button', 'rooster-lms' ), array( 'placeholder' => \RoosterLMS\Invitations\RsvpAnswer::YES->button() ) );
$fields->text( 'no_label', __( 'No button', 'rooster-lms' ), array( 'placeholder' => \RoosterLMS\Invitations\RsvpAnswer::NO->button() ) );
$fields->text( 'maybe_label', __( 'Maybe button', 'rooster-lms' ), array( 'placeholder' => \RoosterLMS\Invitations\RsvpAnswer::MAYBE->button() ) );
if ( count( $rooster_lms_languages ) > 1 ) {
	$fields->select(
		'language',
		__( 'Language', 'rooster-lms' ),
		array( '' => __( 'Site default', 'rooster-lms' ) ) + $rooster_lms_languages,
		array( 'description' => esc_html__( 'The texts, dates and page links of the events in this language (one newsletter per language, as Newsletter targets languages).', 'rooster-lms' ) )
	);
}
echo '</div>';

if ( 'automated' === $rooster_lms_type ) {
	echo '<h3>' . esc_html__( 'Automated', 'rooster-lms' ) . '</h3><div>';
	$fields->select(
		'automated',
		__( 'If there is no upcoming event', 'rooster-lms' ),
		array(
			'stop' => __( 'Do not send the newsletter', 'rooster-lms' ),
			'skip' => __( 'Remove this block', 'rooster-lms' ),
			'text' => __( 'Show the text below', 'rooster-lms' ),
		)
	);
	$fields->text( 'automated_text', '', array( 'placeholder' => __( 'No upcoming events.', 'rooster-lms' ) ) );
	echo '</div>';
}

echo '<h3>' . esc_html__( 'Commons', 'rooster-lms' ) . '</h3><div>';
$fields->block_commons();
echo '</div>';

echo '</div>';
