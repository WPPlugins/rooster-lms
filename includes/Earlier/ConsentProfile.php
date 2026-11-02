<?php

namespace RoosterLMS\Earlier;

use RoosterLMS\Admin\Request;
use RoosterLMS\Consent\ConsentSource;
use RoosterLMS\Consent\OffersConsent;
use RoosterLMS\Consent\ServiceNotice;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class ConsentProfile {

	private const NONCE = 'rooster_lms_consent_nonce';

	private const HISTORY = 10;

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'show_user_profile', array( $this, 'render' ), 30 );
		add_action( 'edit_user_profile', array( $this, 'render' ), 30 );
		add_action( 'personal_options_update', array( $this, 'save' ), 30 );
		add_action( 'edit_user_profile_update', array( $this, 'save' ), 30 );
	}

	private static function allowed( int $user_id ): bool {
		return $user_id > 0 && current_user_can( 'rooster_lms_manage_orgs' ) && current_user_can( 'edit_user', $user_id ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster's capability (Core\Capabilities).
	}

	public function render( $user ): void {
		if ( ! $user instanceof \WP_User || ! self::allowed( (int) $user->ID ) ) {
			return;
		}
		$of    = Services::consent()->of( (int) $user->ID );
		$offer = $of['offers'];
		echo '<h2 id="rooster-lms-consent">' . esc_html__( 'Rooster LMS: e-mails', 'rooster-lms' ) . '</h2>';
		wp_nonce_field( self::NONCE . $user->ID, self::NONCE );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="rooster-lms-offers">' . esc_html__( 'New lessons related to theirs', 'rooster-lms' ) . '</label></th><td>';
		echo '<select id="rooster-lms-offers" name="rooster_lms_offers">';
		if ( OffersConsent::NOT_ASKED === $offer ) {
			echo '<option value="" selected>' . esc_html__( 'Not asked yet', 'rooster-lms' ) . '</option>';
		} elseif ( OffersConsent::SOFT === $offer ) {
			echo '<option value="" selected>' . esc_html__( 'Soft opt-in at checkout (not an explicit yes)', 'rooster-lms' ) . '</option>';
		}
		echo '<option value="yes"' . selected( OffersConsent::YES === $offer, true, false ) . '>' . esc_html__( 'Yes, they agreed', 'rooster-lms' ) . '</option>';
		echo '<option value="no"' . selected( OffersConsent::NO === $offer, true, false ) . '>' . esc_html__( 'No', 'rooster-lms' ) . '</option>';
		echo '</select><p class="description">' . esc_html( self::last_line( $of['at'], $of['source'] ) ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Change it only on the person\'s own request (for example by phone or e-mail): the change is recorded as made by an administrator.', 'rooster-lms' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Notices about booked lessons', 'rooster-lms' ) . '</th><td><fieldset>';
		foreach ( self::service_labels() as $slug => $label ) {
			$notice = ServiceNotice::from_slug( $slug );
			$on     = null !== $notice && 0 === ( $of['service_off'] & $notice->value );
			echo '<label><input type="hidden" name="rooster_lms_service[' . esc_attr( $slug ) . ']" value="0" /><input type="checkbox" name="rooster_lms_service[' . esc_attr( $slug ) . ']" value="1"' . checked( $on, true, false ) . ' /> ' . esc_html( $label ) . '</label><br />';
		}
		echo '</fieldset></td></tr>';
		$history = self::history( (int) $user->ID );
		if ( array() !== $history ) {
			echo '<tr><th scope="row">' . esc_html__( 'Last changes', 'rooster-lms' ) . '</th><td><ul>';
			foreach ( $history as $line ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
			echo '</ul></td></tr>';
		}
		echo '</table>';
	}

	public function save( $user_id ): void {
		$user_id = (int) $user_id;
		if ( ! self::allowed( $user_id ) || ! Request::posted_nonce_valid( self::NONCE, self::NONCE . $user_id ) ) {
			return;
		}
		$service = array();
		foreach ( Request::posted_array( 'rooster_lms_service' ) as $slug => $value ) {
			$service[ (string) $slug ] = '1' === (string) $value;
		}
		self::apply( $user_id, Request::posted_key( 'rooster_lms_offers' ), $service, Actor::admin( get_current_user_id() ) );
	}

	public static function apply( int $user_id, string $offers, array $service, Actor $actor ): void {
		$consent = Services::consent();
		try {
			if ( 'yes' === $offers || 'no' === $offers ) {
				$consent->set_offers( $user_id, 'yes' === $offers, ConsentSource::ADMIN, $actor );
			}
			foreach ( $service as $slug => $on ) {
				$notice = ServiceNotice::from_slug( (string) $slug );
				if ( null !== $notice ) {
					$consent->set_service( $user_id, $notice, (bool) $on, $actor );
				}
			}
		} catch ( DomainError $e ) {
			unset( $e );
		}
	}

	public static function last_line( ?string $at, ConsentSource $source ): string {
		if ( null === $at || '' === $at ) {
			return __( 'Never answered.', 'rooster-lms' );
		}
		/* translators: 1: date and time, 2: where the answer came from (e.g. "the checkout"). */
		return sprintf( __( 'Answered on %1$s through %2$s.', 'rooster-lms' ), Format::datetime( $at ), self::source_label( $source ) );
	}

	public static function source_label( ConsentSource $source ): string {
		return match ( $source ) {
			ConsentSource::CHECKOUT => __( 'the checkout', 'rooster-lms' ),
			ConsentSource::SETTINGS => __( 'their notification settings', 'rooster-lms' ),
			ConsentSource::UNSUBSCRIBE => __( 'the "Stop these e-mails" link', 'rooster-lms' ),
			ConsentSource::ADMIN => __( 'an administrator', 'rooster-lms' ),
			ConsentSource::IMPORT => __( 'an import', 'rooster-lms' ),
			ConsentSource::REGISTRATION => __( 'the registration form', 'rooster-lms' ),
			ConsentSource::EVENTS => __( 'the "Notify me" form of upcoming events', 'rooster-lms' ),
			default => __( 'unknown', 'rooster-lms' ),
		};
	}

	public static function service_labels(): array {
		return array(
			ServiceNotice::REMINDERS->slug()  => __( 'Reminders before live lessons', 'rooster-lms' ),
			ServiceNotice::CHANGES->slug()    => __( 'Changes and cancellations of live lessons', 'rooster-lms' ),
			ServiceNotice::RECORDINGS->slug() => __( 'New recordings', 'rooster-lms' ),
		);
	}

	public static function history( int $user_id, int $limit = self::HISTORY ): array {
		$out = array();
		foreach ( self::changes( $user_id, $limit ) as $change ) {
			$out[] = Format::datetime( $change['at'] ) . ': ' . $change['text'];
		}
		return $out;
	}

	public static function changes( int $user_id, int $limit = 500 ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT /* outside-tx */ occurred_at, value, ref_id FROM %i WHERE user_id = %d AND verb = %d ORDER BY occurred_at DESC, id DESC LIMIT %d', Db::table( 'events' ), $user_id, Verb::CONSENT_CHANGED->value, max( 1, $limit ) ) as $row ) {
			$ref = (int) $row['ref_id'];
			if ( $ref >= 100 ) {
				$off    = (int) $row['value'];
				$notice = ServiceNotice::tryFrom( $ref - 100 );
				$label  = null === $notice ? '' : ( self::service_labels()[ $notice->slug() ] ?? '' );
				$text   = 0 !== ( $off & ( $ref - 100 ) )
					/* translators: %s: a kind of notice (e.g. "Reminders before live lessons"). */
					? sprintf( __( '%s: switched off', 'rooster-lms' ), $label )
					/* translators: %s: a kind of notice (e.g. "Reminders before live lessons"). */
					: sprintf( __( '%s: switched on', 'rooster-lms' ), $label );
			} else {
				$text = sprintf(
					/* translators: 1: yes or no, 2: where the answer came from (e.g. "the checkout"). */
					__( 'E-mails about new related lessons: %1$s (through %2$s)', 'rooster-lms' ),
					match ( (int) $row['value'] ) {
						OffersConsent::YES->value => __( 'yes', 'rooster-lms' ),
						OffersConsent::SOFT->value => __( 'soft opt-in', 'rooster-lms' ),
						default => __( 'no', 'rooster-lms' ),
					},
					self::source_label( ConsentSource::tryFrom( $ref ) ?? ConsentSource::NONE )
				);
			}
			$out[] = array(
				'at'   => (string) $row['occurred_at'],
				'text' => $text,
			);
		}
		return $out;
	}
}
