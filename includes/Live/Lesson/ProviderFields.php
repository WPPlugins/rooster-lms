<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Live\Crypto;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Session;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class ProviderFields {

	public function register(): void {
		add_action( 'rooster_lms_live_provider_fields', array( self::class, 'fields' ), 20, 2 );
	}

	public static function fields( $session = null, $slug = '' ): void {
		if ( false === has_action( 'rooster_lms_live_provider_fields', array( \RoosterLMS\Admin\LivePage::class, 'link_fields' ) ) ) {
			return;
		}
		$slug    = is_string( $slug ) ? $slug : '';
		$session = $session instanceof Session ? $session : null;
		$id      = 'rooster-lms-live-' . sanitize_key( $slug );
		$venues  = Services::venue_repo()->all();
		$names   = array() === $venues ? array() : Services::venue_repo()->names( array_map( static fn( $v ): int => $v->id, $venues ), Switcher::current() );
		$current = null === $session ? 0 : $session->venue_id;
		$options = '<option value="0">' . esc_html( ProviderKey::IN_PERSON->slug() === $slug ? __( 'The course\'s venue', 'rooster-lms' ) : __( 'None (online only)', 'rooster-lms' ) ) . '</option>';
		foreach ( $venues as $venue ) {
			$options .= '<option value="' . esc_attr( (string) $venue->id ) . '"' . selected( $current, $venue->id, false ) . '>' . esc_html( (string) ( $names[ $venue->id ]['name'] ?? $venue->name ) . ( '' !== $venue->city ? ', ' . $venue->city : '' ) ) . '</option>';
		}
		$rows = array(
			Field::row(
				__( 'Venue', 'rooster-lms' ),
				'<select id="' . esc_attr( $id . '-venue' ) . '" name="provider_input[venue_id]" aria-describedby="' . esc_attr( $id . '-venue-help' ) . '">' . $options . '</select>',
				ProviderKey::IN_PERSON->slug() === $slug ? __( 'Where the class meets.', 'rooster-lms' ) : __( 'A venue makes the session hybrid: in the room and online.', 'rooster-lms' ),
				array( 'for' => $id . '-venue' )
			),
			Field::row(
				__( 'Places', 'rooster-lms' ),
				'<input type="number" min="0" max="1000000" id="' . esc_attr( $id . '-capacity' ) . '" name="provider_input[capacity]" class="small-text" value="' . esc_attr( (string) ( null === $session ? 0 : $session->capacity ) ) . '" aria-describedby="' . esc_attr( $id . '-capacity-help' ) . '" />',
				__( '0: the course\'s capacity applies.', 'rooster-lms' ),
				array( 'for' => $id . '-capacity' )
			),
		);
		if ( ProviderKey::IN_PERSON->slug() !== $slug ) {
			$stream = null === $session ? '' : Crypto::open( $session->stream_url_sealed );
			$studio = null === $session ? '' : Crypto::open( $session->studio_url_sealed );
			$rows[] = Field::row(
				__( 'Live stream', 'rooster-lms' ),
				'<input type="url" id="' . esc_attr( $id . '-stream' ) . '" name="provider_input[stream_url]" class="large-text code" maxlength="2000" placeholder="https://" value="' . esc_attr( $stream ) . '"' . ( ProviderKey::STREAM->slug() === $slug ? ' required' : '' ) . ' aria-describedby="' . esc_attr( $id . '-stream-help' ) . '" />',
				ProviderKey::STREAM->slug() === $slug ? __( 'The stream\'s page (YouTube Live unlisted, Vimeo Live, Bunny Stream, Cloudflare Stream). Embedded in the lesson for its learners only.', 'rooster-lms' ) : __( 'Optional: a stream embedded in the lesson for large audiences, beside the meeting.', 'rooster-lms' ),
				array( 'for' => $id . '-stream' )
			);
			$rows[] = Field::row(
				__( 'Studio link', 'rooster-lms' ),
				'<input type="url" id="' . esc_attr( $id . '-studio' ) . '" name="provider_input[studio_url]" class="large-text code" maxlength="2000" placeholder="https://" value="' . esc_attr( $studio ) . '" autocomplete="off" aria-describedby="' . esc_attr( $id . '-studio-help' ) . '" />',
				__( 'Optional. Where the trainer starts the stream; stored encrypted, shown only to the people who can edit this session.', 'rooster-lms' ),
				array( 'for' => $id . '-studio' )
			);
		}
		echo wp_kses( Card::rows_html( $rows ), Kses::admin() );
	}
}
