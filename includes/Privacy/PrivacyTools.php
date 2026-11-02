<?php

namespace RoosterLMS\Privacy;

use RoosterLMS\Consent\Suppressions;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class PrivacyTools {

	private const ERASE_SECONDS = 10.0;

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'exporters' ), 10, 1 );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'erasers' ), 10, 1 );
		add_action( 'admin_init', array( $this, 'policy' ), 10, 0 );
	}

	public function exporters( $exporters ): array {
		$exporters = is_array( $exporters ) ? $exporters : array();
		$exporters['rooster-lms-registration-pending'] = array(
			'exporter_friendly_name' => __( 'Rooster LMS: registrations waiting for confirmation', 'rooster-lms' ),
			'callback'               => fn( $email ): array => $this->export_pending( (string) $email ),
		);
		foreach ( Services::user_data()->tables() as $t ) {
			if ( array() === $t->export_columns ) {
				continue;
			}
			$table                                = $t->table;
			$exporters[ 'rooster-lms-' . $table ] = array(
				'exporter_friendly_name' => $t->group_label,
				'callback'               => fn( $email, $page = 1 ): array => $this->export( $table, (string) $email, (int) $page ),
			);
		}
		return $exporters;
	}

	private static function pending_details( array $details ): array {
		$labels   = array(
			'first_name'   => __( 'First name', 'rooster-lms' ),
			'last_name'    => __( 'Last name', 'rooster-lms' ),
			'phone'        => __( 'Phone', 'rooster-lms' ),
			'organisation' => __( 'Organisation', 'rooster-lms' ),
			'job_role'     => __( 'Job role', 'rooster-lms' ),
			'lang'         => __( 'Language', 'rooster-lms' ),
			'variant'      => __( 'Form variant', 'rooster-lms' ),
			'consented_at' => __( 'Consents given on', 'rooster-lms' ),
			'privacy_page' => __( 'Privacy policy page accepted (page ID)', 'rooster-lms' ),
			'terms_page'   => __( 'Terms and conditions page accepted (page ID)', 'rooster-lms' ),
		);
		$consents = array(
			'privacy' => __( 'Privacy policy accepted', 'rooster-lms' ),
			'terms'   => __( 'Terms and conditions accepted', 'rooster-lms' ),
			'offers'  => __( 'E-mails about related lessons', 'rooster-lms' ),
		);
		$out      = array();
		foreach ( $labels as $key => $label ) {
			$value = $details[ $key ] ?? '';
			if ( is_scalar( $value ) && '' !== (string) $value && '0' !== (string) $value ) {
				$out[] = array(
					'name'  => $label,
					'value' => (string) $value,
				);
			}
		}
		foreach ( $consents as $key => $label ) {
			if ( is_bool( $details['consents'][ $key ] ?? null ) ) {
				$out[] = array(
					'name'  => $label,
					'value' => $details['consents'][ $key ] ? __( 'yes', 'rooster-lms' ) : __( 'no', 'rooster-lms' ),
				);
			}
		}
		if ( is_array( $details['extras'] ?? null ) && array() !== $details['extras'] ) {
			$out[] = array(
				'name'  => __( 'Other answers', 'rooster-lms' ),
				'value' => (string) wp_json_encode( $details['extras'] ),
			);
		}
		return $out;
	}

	public function erasers( $erasers ): array {
		$erasers                = is_array( $erasers ) ? $erasers : array();
		$erasers['rooster-lms'] = array(
			'eraser_friendly_name' => __( 'Rooster LMS', 'rooster-lms' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	public function export_pending( string $email ): array {
		$items = array();
		foreach ( Services::registration_pending()->for_email( $email ) as $i => $row ) {
			$items[] = array(
				'group_id'    => 'rooster-lms-registration-pending',
				'group_label' => __( 'Rooster LMS: registrations waiting for confirmation', 'rooster-lms' ),
				'item_id'     => 'rooster-lms-registration-pending-' . ( $i + 1 ),
				'data'        => array(
					array(
						'name'  => __( 'E-mail', 'rooster-lms' ),
						'value' => $row['email'],
					),
					array(
						'name'  => __( 'Registered', 'rooster-lms' ),
						'value' => $row['created_at'],
					),
					array(
						'name'  => __( 'Link expires', 'rooster-lms' ),
						'value' => $row['expires_at'],
					),
				),
			);
			$last    = count( $items ) - 1;
			foreach ( self::pending_details( (array) ( $row['details'] ?? array() ) ) as $pair ) {
				$items[ $last ]['data'][] = $pair;
			}
		}
		return array(
			'data' => $items,
			'done' => true,
		);
	}

	public function export( string $table, string $email, int $page = 1 ): array {
		$user = get_user_by( 'email', $email );
		if ( ! $user instanceof \WP_User ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		foreach ( Services::user_data()->tables() as $t ) {
			if ( $t->table === $table ) {
				return Services::user_data()->export_page( $t, (int) $user->ID, max( 1, $page ) );
			}
		}
		return array(
			'data' => array(),
			'done' => true,
		);
	}

	public function erase( $email, $page = 1 ): array {
		unset( $page );
		$pending = Services::registration_pending()->erase_email( (string) $email );
		$user    = get_user_by( 'email', (string) $email );
		if ( ! $user instanceof \WP_User ) {
			Suppressions::fire( 0, (string) $email, 'erased' );
			return array(
				'items_removed'  => $pending > 0,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}
		$kept   = Suppressions::before_erase( (int) $user->ID );
		$result = Services::user_data()->purge_user( (int) $user->ID, 'erased', microtime( true ) + self::ERASE_SECONDS, 1 );
		if ( $result->done ) {
			Suppressions::fire( (int) $user->ID, (string) $user->user_email, 'erased' );
		}
		$messages = $result->total() > 0 ? array( __( 'Learning records deleted; course access removed.', 'rooster-lms' ) ) : array();
		if ( $kept ) {
			$messages[] = __( 'Kept: the person\'s "no" to e-mails about new lessons, as a one-way hash of the address only, so they are never sent such e-mails again.', 'rooster-lms' );
		}
		return array(
			'items_removed'  => $result->total() > 0 || $pending > 0,
			'items_retained' => $kept,
			'messages'       => $messages,
			'done'           => $result->done,
		);
	}

	public function policy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'Rooster LMS stores, for each learner: organisation memberships, course assignments and enrolments, progress through courses and lessons, quiz attempts with the answers given (including essay texts), their scores and any grader feedback, certificates with their verification code, notifications queued or sent, and a log of learning events. Data imported from another learning system may be kept as archived records.', 'rooster-lms' ) . '</p>'
			. '<p>' . esc_html__( 'Anyone with a certificate code can verify the certificate; the verification shows only the fields chosen in the settings (by default the learner\'s name, the course title and the completion date).', 'rooster-lms' ) . '</p>'
			. '<p>' . esc_html__( 'The data is exported and erased with the tools under Tools → Export Personal Data and Tools → Erase Personal Data. When an account is deleted, its learning records are deleted as well. The IDs of accounts that granted courses or graded answers stay with those records.', 'rooster-lms' ) . '</p>'
			. '<p>' . esc_html__( 'When a person who asked not to receive e-mails about new lessons (or who stopped our invitations) is erased or deleted, we keep only a one-way hash of their e-mail address with the date, on a suppression list, so that we respect that objection and never send them such e-mails again (GDPR art. 17(3) and 21(3)). The hash is removed if they later ask for these e-mails again.', 'rooster-lms' ) . '</p>';
		wp_add_privacy_policy_content( __( 'Rooster LMS', 'rooster-lms' ), wp_kses_post( $text ) );
	}
}
