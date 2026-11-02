<?php

namespace RoosterLMS\Admin\Home;

use RoosterLMS\Account\RoosterAccount;
use RoosterLMS\Account\Signup;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class TrialCard {

	public const CONNECT = 'rooster_lms_account_connect';

	public const DISCONNECT = 'rooster_lms_account_disconnect';

	public const REFRESH = 'rooster_lms_account_refresh';

	public const SIGNUP = 'rooster_lms_account_signup';

	public const SIGNUP_CHECK = 'rooster_lms_account_signup_check';

	public const SIGNUP_CANCEL = 'rooster_lms_account_signup_cancel';

	public static function html( array $visible ): string {
		$groups = array();
		foreach ( $visible as $entry ) {
			if ( empty( $entry['available'] ) && Registry::CREATE !== $entry['section'] ) {
				$groups[ (string) $entry['plugin'] ][] = $entry;
			}
		}
		$admin = current_user_can( 'manage_options' );
		$pro   = Registry::plugin_active( Registry::PRO );
		if ( array() === $groups && ! $admin ) {
			return '';
		}
		if ( self::kit() ) {
			$body = ( $pro ? '' : self::pitch() ) . ( array() !== $groups ? self::adds( $groups ) : '' );
			$html = '' !== $body ? rooster_admin_card(
				'',
				$pro ? __( 'Add-ons from rooster.systems', 'rooster-lms' ) : __( 'Rooster LMS Pro trial', 'rooster-lms' ),
				$body,
				array(
					'dom_id' => Registry::PRO_ANCHOR,
					'icon'   => 'rocket',
				)
			) : '';
			return $html . ( $admin ? self::account_box() : '' );
		}
		$title = $pro ? __( 'Rooster account', 'rooster-lms' ) : __( 'Rooster LMS Pro trial', 'rooster-lms' );
		$html  = '<section class="rooster-lms-trial" id="' . esc_attr( Registry::PRO_ANCHOR ) . '" aria-labelledby="rooster-lms-trial-title" tabindex="-1"><h2 id="rooster-lms-trial-title">' . esc_html( $title ) . '</h2>';
		if ( ! $pro ) {
			$html .= self::pitch();
		}
		if ( array() !== $groups ) {
			$html .= self::adds( $groups );
		}
		if ( $admin ) {
			$html .= self::account_box( $pro ? __( 'Connection', 'rooster-lms' ) : '' );
		}
		return $html . '</section>';
	}

	private static function pitch(): string {
		$offer = StatusRows::offer();
		$trial = $offer['trial_days'] > 0
			/* translators: %d: length of the free trial in days. */
			? sprintf( __( 'Rooster LMS works free, right now — everything you see unlocked stays free forever, no account needed. Optionally, create a free Rooster account to try all Pro features free for %d days.', 'rooster-lms' ), $offer['trial_days'] )
			: __( 'Rooster LMS works free, right now — everything you see unlocked stays free forever, no account needed. Optionally, create a free Rooster account to try all Pro features free for a trial period.', 'rooster-lms' );
		$html = '<p class="rooster-lms-trial__lead">' . esc_html( $trial ) . '</p>'
			. '<p class="rooster-lms-trial__credits"><strong>' . esc_html__( 'Includes AI credits, bundled in.', 'rooster-lms' ) . '</strong> ' . self::credits_sentence( $offer['converter_url'] ) . '</p>';
		if ( array() !== $offer['tiers'] ) {
			$html .= self::tiers( $offer['tiers'] );
		} elseif ( '' !== $offer['price'] ) {
			/* translators: %s: the Pro price, e.g. "from $99/year". */
			$html .= '<p class="rooster-lms-trial__price">' . esc_html( sprintf( __( 'Pro is %s after the trial.', 'rooster-lms' ), $offer['price'] ) ) . '</p>';
		}
		if ( ! RoosterAccount::is_connected() && current_user_can( 'manage_options' ) ) {
			if ( array() !== Signup::pending() ) {
				$html .= self::signup_waiting();
			} elseif ( 'signup_' . Signup::CLOSED === \RoosterLMS\Admin\Request::notice() ) {
				$html .= Ui::kit_markup() ? Ui::notice( self::closed_sentence(), 'warning' ) : '<p class="rooster-lms-trial__closed rooster-lms-notice rooster-lms-notice--warning">' . esc_html( self::closed_sentence() ) . '</p>';
			} else {
				$html .= self::signup_form();
			}
		}
		if ( '' !== $offer['pricing_url'] ) {
			$html .= '<p class="rooster-lms-trial__actions"><a class="' . esc_attr( Ui::button_class( 'outline' ) ) . '" href="' . esc_url( $offer['pricing_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'See pricing + full feature list', 'rooster-lms' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span></a></p>';
		}
		return $html;
	}

	public static function closed_sentence(): string {
		return __( 'New trial signups are paused at the moment. You can still paste an account key below.', 'rooster-lms' );
	}

	private static function credits_sentence( string $converter_url ): string {
		$link = '' === $converter_url
			? esc_html__( 'SCORM to cmi5 conversions', 'rooster-lms' )
			: '<a href="' . esc_url( $converter_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'SCORM to cmi5 conversions', 'rooster-lms' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span></a>';
		/* translators: %s: "SCORM to cmi5 conversions" (a link to the converter's page). */
		return sprintf( esc_html__( 'Credits pay for %s (Pro) and the AI agents of Rooster LTI, from one wallet.', 'rooster-lms' ), $link );
	}

	private static function tiers( array $tiers ): string {
		$items = '';
		foreach ( $tiers as $tier ) {
			/* translators: 1: a yearly price, e.g. "$99", 2: how many sites, e.g. "up to 10 sites". */
			$items .= '<li>' . sprintf( esc_html__( '%1$s per year — %2$s', 'rooster-lms' ), '<strong>' . esc_html( $tier['price'] ) . '</strong>', esc_html( $tier['sites'] ) ) . '</li>';
		}
		return '<div class="rooster-lms-trial__pricing"><p class="rooster-lms-trial__price">' . esc_html__( 'After the trial, Pro is:', 'rooster-lms' ) . '</p><ul class="rooster-lms-trial__tiers">' . $items . '</ul></div>';
	}

	private static function signup_form(): string {
		$user = wp_get_current_user();
		$f    = static fn( string $name, string $label, string $type, string $value, string $auto ): string => Ui::field(
			$label,
			'<input type="' . esc_attr( $type ) . '" class="' . esc_attr( Ui::input_class() ) . '" name="rl_signup[' . esc_attr( $name ) . ']" id="rooster-lms-signup-' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" autocomplete="' . esc_attr( $auto ) . '" maxlength="190" required />',
			array( 'for' => 'rooster-lms-signup-' . $name )
		);
		if ( self::kit() ) {
			$body = AdminPost::fields( self::SIGNUP )
				. Ui::kit_fields(
					$f( 'email', __( 'E-mail', 'rooster-lms' ), 'email', (string) $user->user_email, 'email' )
					. '<div class="rooster-lms-signup__row">' . $f( 'first_name', __( 'First name', 'rooster-lms' ), 'text', (string) $user->first_name, 'given-name' ) . $f( 'surname', __( 'Surname', 'rooster-lms' ), 'text', (string) $user->last_name, 'family-name' ) . '</div>'
					. $f( 'company', __( 'Company', 'rooster-lms' ), 'text', (string) get_bloginfo( 'name' ), 'organization' )
				)
				. '<p class="rooster-lms-account__note">' . esc_html__( 'Sends this e-mail address, your name and company, this site\'s address and an install fingerprint to rooster.systems. It creates your free Rooster account, or adds the Rooster LMS Pro trial to the account this address already has, after you confirm the link it e-mails you. This site then connects by itself.', 'rooster-lms' ) . '</p>';
			return '<p class="rooster-lms-trial__actions">' . Ui::button(
				__( 'Start my free Pro trial →', 'rooster-lms' ),
				'primary',
				array(
					'data-ra-dialog' => 'rooster-lms-signup',
					'aria-haspopup'  => 'dialog',
				)
			) . '</p>' . \Rooster\Admin\Ui::dialog(
				'rooster-lms-signup',
				__( 'Rooster LMS Pro trial', 'rooster-lms' ),
				$body,
				array(
					'confirm' => __( 'Start my free trial', 'rooster-lms' ),
					'form'    => array(
						'method' => 'post',
						'action' => admin_url( 'admin-post.php' ),
					),
					'class'   => 'rooster-lms',
				)
			);
		}
		return '<details class="rooster-lms-signup" id="rooster-lms-signup"><summary class="' . esc_attr( Ui::button_class( 'primary' ) ) . '">' . esc_html__( 'Start my free Pro trial →', 'rooster-lms' ) . '</summary><div class="rooster-lms-signup__body">'
			. AdminPost::form( self::SIGNUP, 0, array(), 'rooster-lms-signup__form' )
			. Ui::kit_fields(
				$f( 'email', __( 'E-mail', 'rooster-lms' ), 'email', (string) $user->user_email, 'email' )
				. '<div class="rooster-lms-signup__row">' . $f( 'first_name', __( 'First name', 'rooster-lms' ), 'text', (string) $user->first_name, 'given-name' ) . $f( 'surname', __( 'Surname', 'rooster-lms' ), 'text', (string) $user->last_name, 'family-name' ) . '</div>'
				. $f( 'company', __( 'Company', 'rooster-lms' ), 'text', (string) get_bloginfo( 'name' ), 'organization' )
			)
			. '<p class="rooster-lms-account__note">' . esc_html__( 'Sends this e-mail address, your name and company, this site\'s address and an install fingerprint to rooster.systems. It creates your free Rooster account, or adds the Rooster LMS Pro trial to the account this address already has, after you confirm the link it e-mails you. This site then connects by itself.', 'rooster-lms' ) . '</p>'
			. '<p>' . Ui::button( __( 'Start my free trial', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ) . '</p></form></div></details>';
	}

	private static function signup_waiting(): string {
		$claim   = Signup::pending();
		$partner = (string) ( $claim['approval']['partner'] ?? '' );
		$text    = '' !== $partner
			/* translators: %s: the name of the Rooster account this site belongs to. */
			? sprintf( __( 'This site already belongs to the Rooster account %s: its manager has been asked to approve you. This page connects by itself once they do.', 'rooster-lms' ), $partner )
			/* translators: %s: the e-mail address the confirmation was sent to. */
			: sprintf( __( 'Check your inbox: rooster.systems sent a confirmation link to %s. Your trial starts when you confirm, and this page connects by itself.', 'rooster-lms' ), (string) ( $claim['email'] ?? '' ) );
		if ( self::kit() ) {
			return '<div class="rooster-lms-signup is-waiting" id="rooster-lms-signup" data-rl-signup-poll="" role="status"><p><span class="rooster-lms-signup__spinner" aria-hidden="true"></span>' . esc_html( $text ) . '</p><div class="rooster-lms-account__buttons">'
				. Ui::button( __( 'Check now', 'rooster-lms' ), 'secondary', array( 'href' => self::action_url( self::SIGNUP_CHECK ) ) ) . ' '
				. Ui::button( __( 'Cancel', 'rooster-lms' ), 'ghost', array( 'href' => self::action_url( self::SIGNUP_CANCEL ) ) )
				. '</div></div>';
		}
		return '<div class="rooster-lms-signup is-waiting" id="rooster-lms-signup" data-rl-signup-poll="" role="status"><p><span class="rooster-lms-signup__spinner" aria-hidden="true"></span>' . esc_html( $text ) . '</p><div class="rooster-lms-account__buttons">'
			. AdminPost::form( self::SIGNUP_CHECK, 0, array(), 'rooster-lms-account__inline' ) . Ui::button( __( 'Check now', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) . '</form>'
			. AdminPost::form( self::SIGNUP_CANCEL, 0, array(), 'rooster-lms-account__inline' ) . Ui::button( __( 'Cancel', 'rooster-lms' ), 'ghost', array( 'type' => 'submit' ) ) . '</form>'
			. '</div></div>';
	}

	private static function adds( array $groups ): string {
		$names = array(
			Registry::PRO => __( 'Rooster LMS Pro', 'rooster-lms' ),
			Registry::LTI => __( 'Rooster LTI (AI agents)', 'rooster-lms' ),
		);
		$html  = '<h3 class="rooster-lms-trial__subhead" id="rooster-lms-home-proadds">' . esc_html__( 'What Pro adds', 'rooster-lms' ) . '</h3>'
			. '<p>' . esc_html__( 'These functions come with plugins that are not active on this site. They are listed so you know what they do and where they will be.', 'rooster-lms' ) . '</p><div class="rooster-lms-proadds__groups">';
		foreach ( $groups as $plugin => $entries ) {
			$html .= '<div class="rooster-lms-proadds__group"><h4>' . esc_html( $names[ $plugin ] ?? $plugin ) . '</h4><ul>';
			foreach ( $entries as $entry ) {
				$html .= '<li><strong>' . esc_html( (string) $entry['title'] ) . '</strong> <span>' . esc_html( (string) $entry['desc'] ) . '</span></li>';
			}
			$html .= '</ul></div>';
		}
		return $html . '</div>';
	}

	public static function account_box( string $title = '' ): string {
		$title     = '' !== $title ? $title : __( 'Rooster account', 'rooster-lms' );
		$connected = RoosterAccount::is_connected();
		$hint      = $connected ? __( 'Connected. The wallet, the key and the add-ons.', 'rooster-lms' ) : __( 'Already have an account key? Paste it here.', 'rooster-lms' );
		if ( self::kit() ) {
			$opts = array(
				'dom_id'      => StatusRows::ACCOUNT_ANCHOR,
				'icon'        => 'circle-user',
				'description' => $hint,
			);
			if ( ! $connected ) {
				return rooster_admin_card(
					'',
					$title,
					self::form( 'rooster-lms-account-form' ),
					$opts + array(
						'footer' => Ui::button(
							__( 'Save & Authenticate', 'rooster-lms' ),
							'primary',
							array(
								'type' => 'submit',
								'form' => 'rooster-lms-account-form',
							)
						),
					)
				);
			}
			$wallet = RoosterAccount::cached_wallet();
			$footer = null !== $wallet && '' !== $wallet->topup_url ? '<a class="' . esc_attr( Ui::button_class( 'outline' ) ) . '" href="' . esc_url( $wallet->topup_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Buy credits', 'rooster-lms' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span></a> ' : '';
			$footer .= Ui::button( __( 'Refresh balance', 'rooster-lms' ), 'secondary', array( 'href' => self::action_url( self::REFRESH ) ) ) . ' '
				. Ui::button( __( 'Disconnect', 'rooster-lms' ), 'ghost', array( 'href' => self::action_url( self::DISCONNECT ) ) );
			return rooster_admin_card( '', $title, self::connected( false ), $opts + array( 'footer' => $footer ) );
		}
		$html      = '<details class="rooster-lms-account" id="' . esc_attr( StatusRows::ACCOUNT_ANCHOR ) . '"' . ( $connected ? ' open' : '' ) . '><summary><span class="rooster-lms-account__title">' . esc_html( $title ) . '</span> <span class="rooster-lms-account__hint">' . esc_html( $hint ) . '</span></summary><div class="rooster-lms-account__body">';
		$html     .= $connected ? self::connected() : self::form();
		return $html . '</div></details>';
	}

	private static function form( string $id = '' ): string {
		return '<p class="rooster-lms-account__intro">' . esc_html__( 'Nothing is sent to rooster.systems until you save a key here. Saving checks the key with rooster.systems (it sends the key, this site\'s address and an install fingerprint), then reads your credits balance.', 'rooster-lms' ) . '</p>'
			. ( '' !== $id ? '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-account__form" id="' . esc_attr( $id ) . '">' . AdminPost::fields( self::CONNECT ) : AdminPost::form( self::CONNECT, 0, array(), 'rooster-lms-account__form' ) )
			. Ui::kit_fields(
				Ui::field(
					__( 'Account key', 'rooster-lms' ),
					'<input type="password" class="' . esc_attr( Ui::input_class( 'rooster-lms-input code', array( 'code' => true ) ) ) . '" name="rl_account[key]" id="rooster-lms-account-key" value="" autocomplete="off" spellcheck="false" maxlength="' . esc_attr( (string) RoosterAccount::KEY_MAX ) . '" required />',
					array( 'for' => 'rooster-lms-account-key' )
				)
				. Ui::field(
					__( 'Hub URL', 'rooster-lms' ),
					'<input type="url" class="' . esc_attr( Ui::input_class() ) . '" name="rl_account[hub]" id="rooster-lms-account-hub" value="' . esc_attr( RoosterAccount::DEFAULT_HUB ) . '" required />',
					array( 'for' => 'rooster-lms-account-hub' )
				)
			)
			. ( '' !== $id ? '' : '<p>' . Ui::button( __( 'Save & Authenticate', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ) . '</p>' ) . '</form>';
	}

	private static function kit(): bool {
		return Ui::kit_markup() && function_exists( 'rooster_admin_card' );
	}

	private static function action_url( string $action ): string {
		return add_query_arg(
			array(
				'action'   => $action,
				'_wpnonce' => wp_create_nonce( AdminPost::nonce_action( $action ) ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	private static function connected( bool $buttons = true ): string {
		$wallet   = RoosterAccount::cached_wallet();
		$verified = RoosterAccount::verified_at();
		$rows     = array(
			__( 'Status', 'rooster-lms' )      => $verified > 0
				/* translators: %s: how long ago, e.g. "5 mins". */
				? sprintf( __( 'Connected (checked %s ago)', 'rooster-lms' ), human_time_diff( $verified ) )
				: __( 'Connected (the key Rooster LMS Pro used; not checked yet)', 'rooster-lms' ),
			__( 'Account key', 'rooster-lms' ) => RoosterAccount::key_hint(),
			__( 'Hub URL', 'rooster-lms' )     => RoosterAccount::hub_url(),
			__( 'Credits', 'rooster-lms' )     => null === $wallet || '' === $wallet->balance_text()
				? __( 'Not read yet', 'rooster-lms' )
				/* translators: 1: balance, e.g. "12.34 USD", 2: how long ago. */
				: sprintf( __( '%1$s (as of %2$s ago)', 'rooster-lms' ), $wallet->balance_text(), human_time_diff( $wallet->fetched_at ) ),
		);
		$html     = '<dl class="rooster-lms-account__facts">';
		foreach ( $rows as $label => $value ) {
			$html .= '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
		}
		$html .= '</dl><p class="rooster-lms-account__note">' . esc_html__( 'One wallet for this account: SCORM to cmi5 conversions (Rooster LMS Pro) and AI usage (Rooster LTI) are paid from it.', 'rooster-lms' ) . '</p>';
		if ( ! $buttons ) {
			return $html . self::addons();
		}
		$html .= '<div class="rooster-lms-account__buttons">';
		if ( null !== $wallet && '' !== $wallet->topup_url ) {
			$html .= '<a class="' . esc_attr( Ui::button_class( 'outline' ) ) . '" href="' . esc_url( $wallet->topup_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Buy credits', 'rooster-lms' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span></a>';
		}
		$html .= AdminPost::form( self::REFRESH, 0, array(), 'rooster-lms-account__inline' ) . Ui::button( __( 'Refresh balance', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) . '</form>';
		$html .= AdminPost::form( self::DISCONNECT, 0, array(), 'rooster-lms-account__inline' ) . Ui::button( __( 'Disconnect', 'rooster-lms' ), 'ghost', array( 'type' => 'submit' ) ) . '</form>';
		return $html . '</div>' . self::addons();
	}

	private static function addons(): string {
		$names   = array(
			'lms-pro' => array( __( 'Rooster LMS Pro', 'rooster-lms' ), Registry::PRO ),
			'lti'     => array( __( 'Rooster LTI add-on', 'rooster-lms' ), Registry::LTI ),
		);
		$missing = false;
		$html    = '<h3 class="rooster-lms-account__subhead">' . esc_html__( 'Add-ons from rooster.systems', 'rooster-lms' ) . '</h3><ul class="rooster-lms-account__addons">';
		foreach ( $names as $slug => $name ) {
			$html .= '<li data-rl-addon="' . esc_attr( $slug ) . '"><strong>' . esc_html( $name[0] ) . '</strong> ';
			if ( Registry::plugin_active( $name[1] ) ) {
				$html .= '<span class="rooster-lms-account__state is-on">' . esc_html__( 'Active', 'rooster-lms' ) . '</span>';
			} elseif ( Addons::installed( $slug ) ) {
				$url   = Addons::activate_url( $slug );
				$html .= '<span class="rooster-lms-account__state is-hold">' . esc_html__( 'Installed, not active', 'rooster-lms' ) . '</span>'
					. ( '' !== $url ? ' ' . Ui::button(
						__( 'Activate', 'rooster-lms' ),
						'primary',
						array(
							'href' => $url,
							'size' => 'sm',
						)
					) : '' );
			} else {
				$missing = true;
				$html   .= '<span class="rooster-lms-account__state">' . esc_html__( 'Not installed', 'rooster-lms' ) . '</span> '
					. '<a class="' . esc_attr( Ui::button_class( 'outline', array( 'size' => 'sm' ) ) ) . '" href="' . esc_url( Addons::downloads_url() ) . '" target="_blank" rel="noopener" data-rl-download="">' . esc_html__( 'Download from your Rooster account', 'rooster-lms' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span></a>';
			}
			$html .= '</li>';
		}
		$html .= '</ul>';
		return $missing ? $html . '<p class="rooster-lms-account__note" data-rl-upload="">' . self::upload_line() . '</p>' : $html;
	}

	public static function upload_line(): string {
		$url  = Addons::upload_url();
		$path = esc_html__( 'Plugins → Add New Plugin → Upload Plugin', 'rooster-lms' );
		if ( '' !== $url ) {
			$path = '<a href="' . esc_url( $url ) . '">' . $path . '</a>';
		}
		/* translators: %s: "Plugins → Add New Plugin → Upload Plugin" (a link to that screen when the user may upload plugins). */
		$line = sprintf( esc_html__( 'Then upload the zip under %s and activate it.', 'rooster-lms' ), $path );
		return '' !== $url ? $line : $line . ' ' . esc_html__( 'Your account cannot upload plugins on this site: ask the person who manages its plugins.', 'rooster-lms' );
	}
}
