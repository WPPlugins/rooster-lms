<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Content\Delivery;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\UI\Kses;
use RoosterLMS\Venues\Venue;

defined( 'ABSPATH' ) || exit;

final class CourseScheduleBox {

	public const ID = 'rooster-lms-schedule';

	private const NONCE = 'rooster_lms_schedule_nonce';

	public function add(): void {
		add_meta_box( self::ID, __( 'Schedule', 'rooster-lms' ), array( $this, 'render' ), PostTypes::COURSE, 'side', 'high' );
	}

	public static function label( Delivery $delivery ): string {
		return match ( $delivery ) {
			Delivery::SELF_PACED => __( 'Self-paced', 'rooster-lms' ),
			Delivery::ONLINE => __( 'Live online', 'rooster-lms' ),
			Delivery::IN_PERSON => __( 'In person', 'rooster-lms' ),
			Delivery::HYBRID => __( 'Hybrid (in person and online)', 'rooster-lms' ),
		};
	}

	public function render( $post ): void {
		$post_id   = $post instanceof \WP_Post ? (int) $post->ID : 0;
		$course_id = Services::course_repo()->id_for_post( $post_id );
		$course    = $course_id > 0 ? Services::course_repo()->get( $course_id ) : null;
		if ( null === $course ) {
			echo '<p class="description">' . esc_html__( 'Save the course first.', 'rooster-lms' ) . '</p>';
			return;
		}
		$editable = current_user_can( 'edit_post', $course->home_post_id );
		wp_nonce_field( self::NONCE . $course->id, self::NONCE );
		$disabled = $editable ? '' : ' disabled';
		echo '<div class="rooster-lms-schedule-box">';
		echo '<p><label for="rooster-lms-delivery"><strong>' . esc_html__( 'Delivery', 'rooster-lms' ) . '</strong></label><br />';
		echo '<select id="rooster-lms-delivery" name="rooster_lms_delivery" class="widefat"' . esc_attr( $disabled ) . '>';
		foreach ( Delivery::cases() as $case ) {
			echo '<option value="' . esc_attr( $case->slug() ) . '"' . selected( $case === $course->delivery, true, false ) . '>' . esc_html( self::label( $case ) ) . '</option>';
		}
		echo '</select></p>';
		$venues = Services::venue_repo()->all( Venue::ACTIVE );
		if ( $course->venue_id > 0 && ! in_array( $course->venue_id, array_map( static fn( Venue $v ): int => $v->id, $venues ), true ) ) {
			$kept = Services::venue_repo()->get( $course->venue_id );
			if ( null !== $kept ) {
				$venues[] = $kept;
			}
		}
		echo '<p><label for="rooster-lms-venue"><strong>' . esc_html__( 'Venue', 'rooster-lms' ) . '</strong></label><br />';
		echo '<select id="rooster-lms-venue" name="rooster_lms_venue" class="widefat"' . esc_attr( $disabled ) . '><option value="0">' . esc_html__( 'None', 'rooster-lms' ) . '</option>';
		foreach ( $venues as $venue ) {
			$label = $venue->name . ( '' !== $venue->city ? ' · ' . $venue->city : '' ) . ( $venue->is_active() ? '' : ' (' . __( 'archived', 'rooster-lms' ) . ')' );
			echo '<option value="' . esc_attr( (string) $venue->id ) . '"' . selected( $venue->id, $course->venue_id, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		if ( current_user_can( \RoosterLMS\Admin\Venues\VenuesPage::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- AdminModule::SETTINGS_CAP.
			echo '<br /><a href="' . esc_url( \RoosterLMS\Admin\Venues\VenuesPage::url( array( 'action' => 'new' ) ) ) . '">' . esc_html__( 'Add a venue', 'rooster-lms' ) . '</a>';
		}
		echo '</p>';
		echo '<p><label for="rooster-lms-capacity"><strong>' . esc_html__( 'Capacity', 'rooster-lms' ) . '</strong></label><br />';
		echo '<input type="number" min="0" max="1000000" class="small-text" id="rooster-lms-capacity" name="rooster_lms_capacity" value="' . esc_attr( (string) $course->capacity ) . '"' . esc_attr( $disabled ) . ' /> ';
		echo '<span class="description">' . esc_html__( '0 = no limit', 'rooster-lms' ) . '</span>';
		$left = Services::capacity()->remaining( $course->id );
		if ( null !== $left ) {
			/* translators: %s: number of places left. */
			echo '<br /><span class="rooster-lms-schedule-box__left" data-rl-places-left="' . esc_attr( (string) $left ) . '">' . esc_html( sprintf( _n( '%s place left', '%s places left', $left, 'rooster-lms' ), Format::number( $left ) ) ) . '</span>';
		}
		echo '</p>';
		echo '<p><label><input type="checkbox" name="rooster_lms_attendance_required" value="1"' . checked( $course->attendance_required, true, false ) . esc_attr( $disabled ) . ' /> ' . esc_html__( 'Attendance is required to complete a live lesson', 'rooster-lms' ) . '</label>';
		echo '<input type="hidden" name="rooster_lms_attendance_box" value="1" />';
		echo '<br /><span class="description">' . esc_html__( 'Off: live lessons are optional for completion. On: a learner completes a live lesson by attending it (check-in or the trainer\'s marks).', 'rooster-lms' ) . '</span></p>';
		$ways = array_values( array_map( static fn( $p ): string => $p->label(), Services::live_providers()->available() ) );
		echo '<p class="description rooster-lms-schedule-box__join" data-rl-join-providers="' . esc_attr( implode( ' ', array_keys( Services::live_providers()->available() ) ) ) . '">';
		/* translators: %s: list of ways to join, e.g. "Meeting link, Zoom and In person". */
		echo esc_html( sprintf( __( 'How people join: %s.', 'rooster-lms' ), wp_sprintf_l( '%l', $ways ) ) );
		$pro = \RoosterLMS\Live\Providers\ProviderAdmin::pro_html();
		if ( '' !== $pro ) {
			echo '<br />';
			echo wp_kses( $pro, Kses::admin() );
		}
		echo '</p>';
		$late = $editable ? \RoosterLMS\Live\SyncStatus::out_of_sync( Services::live_session_repo()->for_course( $course->id ) ) : array();
		if ( array() !== $late ) {
			$titles = Services::live_session_repo()->titles( $late );
			$links  = array();
			foreach ( array_slice( $late, 0, 5 ) as $s ) {
				$links[] = '<a href="' . esc_url( LivePage::edit_url( $s->id ) ) . '">' . esc_html( (string) ( $titles[ $s->id ] ?? '' ) ) . '</a>';
			}
			echo '<p class="rooster-lms-schedule-box__sync" data-rl-out-of-sync="' . esc_attr( (string) count( $late ) ) . '"><strong>' . esc_html(
				sprintf(
					/* translators: %s: number of sessions. */
					_n( '%s session is out of sync with its meeting provider:', '%s sessions are out of sync with their meeting provider:', count( $late ), 'rooster-lms' ),
					Format::number( count( $late ) )
				)
			) . '</strong> ' . wp_kses( implode( ', ', $links ), Kses::admin() ) . '. ' . esc_html__( 'Open a session and choose Resync.', 'rooster-lms' ) . '</p>';
		}
		echo '<p class="description">' . esc_html__( 'The dates, times and online links are the course\'s live sessions.', 'rooster-lms' ) . ' ';
		echo '<a href="#' . esc_attr( LivePage::COURSE_ANCHOR ) . '">' . esc_html__( 'See the sessions', 'rooster-lms' ) . '</a>';
		if ( $editable ) {
			echo ' · <a href="' . esc_url(
				LivePage::new_url(
					array(
						'placement'   => 'lesson',
						'course'      => $course->id,
						'return_post' => $post_id,
					)
				)
			) . '">' . esc_html__( 'Add a session', 'rooster-lms' ) . '</a>';
		}
		echo '</p></div>';
	}

	public function save( $post_id ): void {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$course_id = Services::course_repo()->id_for_post( $post_id );
		if ( $course_id <= 0 || ! Request::posted_nonce_valid( self::NONCE, self::NONCE . $course_id ) || ! Request::posted_has( 'rooster_lms_delivery' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$delivery = Delivery::from_slug( Request::posted_key( 'rooster_lms_delivery' ) ) ?? Delivery::SELF_PACED;
		try {
			self::apply( $course_id, $delivery, Request::posted_int( 'rooster_lms_venue' ), Request::posted_int( 'rooster_lms_capacity' ), Actor::admin( get_current_user_id() ) );
		} catch ( DomainError $e ) {
			unset( $e );
		}
		if ( Request::posted_has( 'rooster_lms_attendance_box' ) ) {
			try {
				self::apply_attendance( $course_id, Request::posted_flag( 'rooster_lms_attendance_required' ), Actor::admin( get_current_user_id() ) );
			} catch ( DomainError $e ) {
				unset( $e );
			}
		}
	}

	public static function apply_attendance( int $course_id, bool $required, Actor $actor ): bool {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course || $course->attendance_required === $required ) {
			return false;
		}
		\RoosterLMS\Live\Lesson\AttendanceRules::set_course( $course_id, $required, $actor );
		return true;
	}

	public static function apply( int $course_id, Delivery $delivery, int $venue_id, int $capacity, Actor $actor ): void {
		Services::delivery()->set( $course_id, $delivery, max( 0, $venue_id ), max( 0, $capacity ), $actor );
	}
}
