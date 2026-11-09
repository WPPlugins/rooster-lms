<?php

namespace RoosterLMS\Earlier;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class TellForm {

	public const SCRIPT = 'rooster-lms-tell-earlier';

	public const ANCHOR = 'rooster-lms-tell';

	public const BOX = 'rooster-lms-tell-earlier';

	public function add_box( $post = null ): void {
		$post_id = $post instanceof \WP_Post ? (int) $post->ID : absint( $GLOBALS['post_ID'] ?? 0 );
		if ( $post_id <= 0 || Services::course_repo()->id_for_post( $post_id ) <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		add_meta_box( self::BOX, __( 'Tell earlier learners', 'rooster-lms' ), array( $this, 'render_box' ), PostTypes::COURSE, 'side', 'low' );
		self::enqueue();
	}

	public function render_box( $post ): void {
		$course_id = $post instanceof \WP_Post ? Services::course_repo()->id_for_post( (int) $post->ID ) : 0;
		echo wp_kses( self::html( $course_id, 0, true ), Kses::admin() );
	}

	public static function enqueue(): void {
		wp_enqueue_script( self::SCRIPT, plugins_url( 'assets/ui/tell-earlier.js', ROOSTER_LMS_FILE ), array( \RoosterLMS\UI\Assets::ask() ), ROOSTER_LMS_VERSION, true );
	}

	public static function html( int $course_id, int $unit_id, bool $admin ): string {
		if ( $course_id <= 0 ) {
			return '';
		}
		self::enqueue();
		$config = array(
			'rest'   => esc_url_raw( rest_url( 'rooster-lms/v1/courses/' . $course_id . '/notify-earlier' ) ),
			'nonce'  => wp_create_nonce( 'wp_rest' ),
			'unit'   => $unit_id,
			'anchor' => self::ANCHOR,
			'i18n'   => array(
				'loading'   => __( 'Counting…', 'rooster-lms' ),
				'none'      => __( 'Nobody would get it now: no earlier learner agreed to these e-mails, or they already have it or were told.', 'rooster-lms' ),
				/* translators: %s: number of people. */
				'confirm'   => __( 'Send this e-mail now to %s people?', 'rooster-lms' ),
				'dismiss'   => __( 'Cancel', 'rooster-lms' ),
				/* translators: %s: number of people. */
				'sent'      => __( 'Sent: %s people will get it in the next minutes.', 'rooster-lms' ),
				'failed'    => __( 'It could not be sent. Try again.', 'rooster-lms' ),
				/* translators: %s: date and time (UTC). */
				'scheduled' => __( 'Scheduled for %s (UTC).', 'rooster-lms' ),
				'from'      => __( 'Their earlier courses:', 'rooster-lms' ),
				'language'  => __( 'Language', 'rooster-lms' ),
			),
		);
		$button = \RoosterLMS\UI\Ui::button_class( 'primary', array( 'size' => 'sm' ) );
		$field  = $admin ? 'widefat' : '';
		if ( $admin ) {
			\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::UI_ACCORDION );
		}
		$html  = '<details class="rooster-lms-tell' . ( $admin ? ' rooster-lms-admin rooster-lms-acc rooster-lms-acc--lines' : ' rooster-lms-live-lesson__form' ) . '" id="' . esc_attr( self::ANCHOR ) . '" data-rl-tell="' . esc_attr( (string) wp_json_encode( $config ) ) . '">';
		$html .= '<summary>' . esc_html( $unit_id > 0 ? __( 'Tell earlier learners about this lesson', 'rooster-lms' ) : __( 'Tell earlier learners about this course', 'rooster-lms' ) ) . '</summary>';
		$html .= '<p class="description rooster-lms-tell__help">' . esc_html__( 'E-mails the learners of the earlier lessons and linked courses who agreed to hear about new lessons, once per person, at most a few times a week. Everyone gets it in their own language, with a one-click unsubscribe.', 'rooster-lms' ) . '</p>';
		$html .= '<p class="rooster-lms-tell__count" data-rl-tell-count role="status"></p>';
		$html .= '<p class="rooster-lms-tell__langs" data-rl-tell-langs hidden><label>' . esc_html__( 'Language', 'rooster-lms' ) . ' <select data-rl-tell-lang></select></label></p>';
		$html .= '<p><label>' . esc_html__( 'Subject', 'rooster-lms' ) . '<br /><input type="text" class="' . esc_attr( $field ) . '" maxlength="190" data-rl-tell-subject /></label></p>';
		$html .= '<p><label>' . esc_html__( 'Message', 'rooster-lms' ) . '<br /><textarea rows="7" class="' . esc_attr( $field ) . '" maxlength="5000" data-rl-tell-body></textarea></label></p>';
		/* translators: the placeholders are literal and must stay as they are. */
		$html .= '<p class="description">' . esc_html__( 'You can use {first_name}, {title}, {course}, {when} and {site}. The link to the page, the reason ("because you attended …") and "Stop these e-mails" are added.', 'rooster-lms' ) . '</p>';
		$extra = apply_filters( 'rooster_lms_earlier_learners_form_fields', '', $course_id, $unit_id );
		$html .= is_string( $extra ) ? wp_kses( $extra, self::allowed_fields() ) : '';
		$html .= '<p><button type="button" class="' . esc_attr( $button ) . '" data-rl-tell-send disabled>' . esc_html__( 'Send now', 'rooster-lms' ) . '</button></p>';
		$html .= '<p class="rooster-lms-tell__msg" data-rl-tell-msg role="status"></p>';
		return $html . '</details>';
	}

	private static function allowed_fields(): array {
		$common = array(
			'class'               => true,
			'id'                  => true,
			'data-rl-tell-option' => true,
		);
		return array(
			'fieldset' => $common,
			'legend'   => $common,
			'label'    => $common + array( 'for' => true ),
			'br'       => array(),
			'p'        => $common,
			'span'     => $common,
			'input'    => $common + array(
				'type'    => true,
				'value'   => true,
				'name'    => true,
				'checked' => true,
				'min'     => true,
			),
			'select'   => $common + array( 'name' => true ),
			'option'   => array(
				'value'    => true,
				'selected' => true,
			),
		);
	}
}
