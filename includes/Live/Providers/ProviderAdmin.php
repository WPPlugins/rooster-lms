<?php

namespace RoosterLMS\Live\Providers;

use RoosterLMS\Admin\Request;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Import\ERoom\Credentials;
use RoosterLMS\Live\ERoom\ERoom;
use RoosterLMS\Import\ERoom\Reader;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Session;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class ProviderAdmin {

	public const ACTION = 'rooster_lms_live_zoom';

	public const CAPABILITY = 'rooster_lms_manage_settings';

	public const RESULT_ARG = 'rooster_lms_zoom';

	private const PAGE = 'live';

	public function register(): void {
		add_action( 'rooster_lms_live_settings_panel', array( self::class, 'settings_panel' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'rooster_lms_live_provider_fields', array( self::class, 'provider_note' ), 4, 2 );
		add_action( 'rooster_lms_live_provider_fields', array( FieldSchema::class, 'render' ), 5, 2 );
		add_action( 'rooster_lms_live_provider_fields', array( self::class, 'provider_fields' ), 10, 2 );
		add_action( 'rooster_lms_live_admin_notices', array( self::class, 'pro_note' ) );
	}

	public static function settings_panel(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$ours    = ZoomCredentials::ours();
		$current = ZoomCredentials::current();
		Card::open( self::PAGE, 'zoom', array( 'class' => 'rooster-lms-live-zoom-settings' ) );
		Card::desc(
			ZoomCredentials::OURS === $current->source
				? __( 'Rooster creates Zoom meetings with the credentials below.', 'rooster-lms' )
				: __( 'To create Zoom meetings, add a Server-to-Server OAuth app in the Zoom App Marketplace (scopes to create, read, update and delete meetings and to read users) and paste its account ID, client ID and client secret.', 'rooster-lms' )
		);
		self::result_message();
		if ( ZoomCredentials::OURS !== $current->source ) {
			self::eroom_copy_form();
		}
		$privacy = wp_kses(
			sprintf(
				/* translators: 1: Zoom terms URL, 2: Zoom privacy statement URL. */
				__( 'When a Zoom session is saved, Rooster sends its title, time, time zone, duration, recurrence, passcode, agenda and meeting settings to Zoom (api.zoom.us). See Zoom\'s <a href="%1$s">terms</a> and <a href="%2$s">privacy statement</a>. The client secret is stored encrypted.', 'rooster-lms' ),
				'https://zoom.us/terms',
				'https://zoom.us/privacy'
			),
			array( 'a' => array( 'href' => array() ) )
		);
		$stored  = '' !== $ours->client_secret ? esc_html__( 'Stored. Leave empty to keep it.', 'rooster-lms' ) : '';
		$buttons = Ui::button(
			__( 'Save Zoom credentials', 'rooster-lms' ),
			'primary',
			array(
				'type'  => 'submit',
				'name'  => 'op',
				'value' => 'save',
				'form'  => 'rooster-lms-zoom-settings-form',
			)
		);
		if ( $current->complete() ) {
			$buttons .= ' ' . Ui::button(
				__( 'Test the connection', 'rooster-lms' ),
				'secondary',
				array(
					'type'  => 'submit',
					'name'  => 'op',
					'value' => 'test',
					'form'  => 'rooster-lms-zoom-settings-form',
				)
			);
		}
		$dialog = '';
		if ( '' !== $ours->account_id || '' !== $ours->client_id || '' !== $ours->client_secret ) {
			$ask      = Ui::confirm( __( 'Remove the Zoom credentials? Rooster can no longer create or change Zoom meetings until new ones are saved.', 'rooster-lms' ), __( 'Remove', 'rooster-lms' ), true );
			$dialog   = $ask['dialog'];
			$buttons .= ' ' . Ui::button(
				__( 'Remove', 'rooster-lms' ),
				'dim',
				array(
					'type'  => 'submit',
					'name'  => 'op',
					'value' => 'clear',
					'class' => 'rooster-lms-button--destructive',
					'form'  => 'rooster-lms-zoom-settings-form',
				) + $ask['attrs']
			);
		}
		echo wp_kses(
			'<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="rooster-lms-zoom-settings-form">'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />'
			. wp_nonce_field( self::ACTION, '_wpnonce', true, false )
			. Card::rows_html(
				array(
					self::text_row( 'rooster-lms-zoom-account', 'account_id', __( 'Account ID', 'rooster-lms' ), $ours->account_id, 'text' ),
					self::text_row( 'rooster-lms-zoom-client', 'client_id', __( 'Client ID', 'rooster-lms' ), $ours->client_id, 'text' ),
					self::text_row( 'rooster-lms-zoom-secret', 'client_secret', __( 'Client secret', 'rooster-lms' ), '', 'password', array_values( array_filter( array( $stored, $privacy ) ) ) ),
				)
			)
			. '</form>' . $dialog . Card::footer_html() . $buttons,
			Kses::admin()
		);
		Card::close();
	}

	public static function eroom_copy_form(): void {
		$masked = Credentials::offered() ? Credentials::masked() : null;
		if ( null === $masked ) {
			return;
		}
		$text = '<strong>' . esc_html__( 'eRoom\'s Zoom credentials were found on this site.', 'rooster-lms' ) . '</strong> '
			/* translators: 1: masked account ID, 2: masked client ID. */
			. esc_html( sprintf( __( 'Account ID %1$s, client ID %2$s, client secret stored.', 'rooster-lms' ), $masked['account_id'], $masked['client_id'] ) ) . ' '
			. esc_html__( 'Rooster does not use them on its own: copy them once to make them Rooster\'s (the secret is stored encrypted; eRoom keeps its copy).', 'rooster-lms' );
		$form = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />'
			. wp_nonce_field( self::ACTION, '_wpnonce', true, false )
			. '<p><label><input type="checkbox" name="confirm_eroom" value="1" required="required" /> ' . esc_html__( 'Yes, use eRoom\'s Zoom credentials as Rooster\'s', 'rooster-lms' ) . '</label></p>'
			. '<p>' . Ui::button(
				__( 'Use eRoom\'s Zoom credentials', 'rooster-lms' ),
				'secondary',
				array(
					'type'  => 'submit',
					'name'  => 'op',
					'value' => 'eroom_copy',
				)
			) . '</p></form>';
		echo wp_kses(
			Ui::kit_markup()
				? Ui::notice(
					'',
					'info',
					array(
						'html'   => $text,
						'detail' => $form,
					)
				)
				: '<div class="rooster-lms-notice rooster-lms-notice--info rooster-lms-live-zoom-eroom"><p>' . $text . '</p>' . $form . '</div>',
			Kses::admin()
		);
	}

	public static function handle(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		Request::check_referer( self::ACTION );
		$op = Request::posted_has( 'op' ) ? Request::posted_key( 'op' ) : 'save';
		if ( 'eroom_copy' === $op && ! Request::posted_flag( 'confirm_eroom' ) ) {
			$op = 'unconfirmed';
		}
		$result = self::apply(
			$op,
			Request::posted_text( 'account_id', 500 ),
			Request::posted_text( 'client_id', 500 ),
			Request::posted_text( 'client_secret', 500 )
		);
		$back   = wp_get_referer();
		$back   = is_string( $back ) && '' !== $back ? $back : admin_url();
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( add_query_arg( self::RESULT_ARG, $result, $back ) ) );
		exit;
	}

	public static function apply( string $op, string $account_id, string $client_id, string $client_secret ): string {
		if ( 'clear' === $op ) {
			ZoomCredentials::clear();
			return 'cleared';
		}
		if ( 'unconfirmed' === $op ) {
			return 'unconfirmed';
		}
		if ( 'eroom_copy' === $op ) {
			return 'eroom_' . Credentials::copy();
		}
		if ( 'test' === $op ) {
			try {
				ZoomApi::forget_token();
				( new ZoomApi( ZoomCredentials::current() ) )->token();
				return 'ok';
			} catch ( DomainError $e ) {
				return 'failed';
			}
		}
		if ( strlen( $account_id ) > 100 || strlen( $client_id ) > 100 || strlen( $client_secret ) > 200 || preg_match( '/[^A-Za-z0-9_.-]/', $account_id . $client_id ) ) {
			return 'invalid';
		}
		ZoomCredentials::save( $account_id, $client_id, $client_secret );
		return 'saved';
	}

	public static function provider_fields( $s, $provider_slug ): void {
		$s = $s instanceof Session ? $s : null;
		if ( ProviderKey::EROOM->slug() === $provider_slug && ERoomProvider::serves_existing() ) {
			self::eroom_fields( $s );
		}
	}

	public static function provider_note( $s, $provider_slug ): void {
		if ( ProviderKey::ZOOM->slug() === $provider_slug && ! ZoomCredentials::current()->complete() ) {
			echo '<p class="description rooster-lms-live-provider-note">' . esc_html__( 'Zoom is not connected: add the Zoom credentials in Rooster LMS → Live sessions → Settings.', 'rooster-lms' ) . '</p>';
		} elseif ( ProviderKey::EROOM->slug() === $provider_slug ) {
			echo '<p class="description rooster-lms-live-provider-note">' . esc_html__( 'eRoom takes no new sessions. This session keeps working while eRoom is active; Rooster LMS → Import converts eRoom meetings into Rooster sessions.', 'rooster-lms' ) . '</p>';
		}
		unset( $s );
	}

	public static function pro_html( bool $long = false ): string {
		$registry = \RoosterLMS\Domain\Services::live_providers();
		if ( $registry->has( ProviderKey::MEET->slug() ) && $registry->has( ProviderKey::TEAMS->slug() ) ) {
			return '';
		}
		$html = esc_html__( 'Google Meet and Microsoft Teams: Rooster LMS Pro', 'rooster-lms' );
		if ( $long ) {
			$html .= ' ' . esc_html__( '(their meetings are created from this same session editor). Until then, paste a Meet or Teams link as a meeting link.', 'rooster-lms' );
		}
		return $html;
	}

	public static function pro_note(): void {
		$text = self::pro_html( true );
		if ( '' === $text ) {
			return;
		}
		$text = wp_kses( $text, Kses::admin() );
		echo wp_kses(
			Ui::kit_markup() && class_exists( '\Rooster\Admin\Ui' )
				? \Rooster\Admin\Ui::notice(
					$text,
					'info',
					array(
						'dismissible' => true,
						'attrs'       => array( 'class' => 'rooster-lms-live-pro-note' ),
					)
				)
				: '<div class="notice notice-info is-dismissible rooster-lms-live-pro-note"><p>' . $text . '</p></div>',
			Kses::admin()
		);
		wp_print_inline_script_tag(
			"( function () { var k = 'roosterLmsLiveProNote', n = document.querySelector( '.rooster-lms-live-pro-note' ); if ( ! n ) { return; } try { if ( window.localStorage.getItem( k ) ) { n.remove(); return; } } catch ( e ) { return; } n.addEventListener( 'click', function ( ev ) { if ( ev.target.closest( '[data-ra-dismiss], .notice-dismiss' ) ) { try { window.localStorage.setItem( k, '1' ); } catch ( e ) {} } } ); } )();"
		);
	}

	private static function eroom_fields( ?Session $s ): void {
		$name    = 'provider_input[eroom]';
		$meeting = null !== $s && $s->eroom_post_id > 0 ? Reader::read( $s->eroom_post_id ) : null;
		$rows = array();
		if ( null !== $meeting ) {
			$edit   = get_edit_post_link( $meeting->post_id );
			$rows[] = Field::row(
				__( 'eRoom', 'rooster-lms' ),
				'<p class="description">' . esc_html__( 'This session is an eRoom meeting: eRoom shows it and joins it.', 'rooster-lms' )
					. ( is_string( $edit ) && '' !== $edit ? ' <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Open it in eRoom', 'rooster-lms' ) . '</a>' : '' ) . '</p>',
				'',
				array( 'id' => 'rooster-lms-eroom-meeting-row' )
			);
		} else {
			$rows[] = Field::row(
				__( 'Kind', 'rooster-lms' ),
				'<select id="rooster-lms-eroom-type" name="' . esc_attr( $name ) . '[type]"><option value="meeting">' . esc_html__( 'Meeting', 'rooster-lms' ) . '</option><option value="webinar">' . esc_html__( 'Webinar', 'rooster-lms' ) . '</option></select>',
				'',
				array( 'for' => 'rooster-lms-eroom-type' )
			);
		}
		$services = array(
			'zoom' => __( 'Zoom', 'rooster-lms' ),
			'gm'   => __( 'Google Meet', 'rooster-lms' ),
			'mst'  => __( 'Microsoft Teams', 'rooster-lms' ),
		);
		$current  = null !== $meeting ? $meeting->service : 'zoom';
		$allowed  = ERoom::services();
		if ( count( $allowed ) > 1 ) {
			$radios = '';
			foreach ( $allowed as $service ) {
				$radios .= '<label><input type="radio" name="' . esc_attr( $name ) . '[service]" value="' . esc_attr( $service ) . '"' . checked( $current, $service, false ) . ' /> ' . esc_html( $services[ $service ] ) . '</label> ';
			}
			$rows[] = Field::row( __( 'Service', 'rooster-lms' ), $radios, '', array( 'id' => 'rooster-lms-eroom-service-row' ) );
		}
		$hosts = array();
		if ( class_exists( 'StmZoom' ) && method_exists( 'StmZoom', 'get_users_options' ) ) {
			$list  = \StmZoom::get_users_options();
			$hosts = is_array( $list ) ? $list : array();
		}
		$host = null !== $meeting ? $meeting->host : '';
		if ( count( $hosts ) > 1 ) {
			$control = '<select id="rooster-lms-eroom-host" name="' . esc_attr( $name ) . '[host]">';
			foreach ( $hosts as $id => $label ) {
				$control .= '<option value="' . esc_attr( (string) $id ) . '"' . selected( $host, (string) $id, false ) . '>' . esc_html( (string) $label ) . '</option>';
			}
			$control .= '</select>';
		} else {
			$control = '<input type="text" class="regular-text" id="rooster-lms-eroom-host" name="' . esc_attr( $name ) . '[host]" value="' . esc_attr( $host ) . '" autocomplete="off" />';
		}
		$rows[] = Field::row( __( 'Zoom host', 'rooster-lms' ), $control, '', array( 'for' => 'rooster-lms-eroom-host' ) );
		$labels = array(
			'waiting_room'      => __( 'Waiting room', 'rooster-lms' ),
			'join_before_host'  => __( 'Participants may join before the host', 'rooster-lms' ),
			'mute_upon_entry'   => __( 'Mute participants when they join', 'rooster-lms' ),
			'host_video'        => __( 'Host video on', 'rooster-lms' ),
			'participant_video' => __( 'Participants\' video on', 'rooster-lms' ),
			'enforce_login'     => __( 'Only signed-in Zoom users may join', 'rooster-lms' ),
		);
		$boxes  = '';
		foreach ( ERoomProvider::OPTIONS as $key => $default ) {
			$on     = null !== $meeting ? (bool) ( $meeting->options[ $key ] ?? $default ) : $default;
			$boxes .= '<label><input type="checkbox" name="' . esc_attr( $name . '[' . $key . ']' ) . '" value="1"' . checked( $on, true, false ) . ' /> ' . esc_html( $labels[ $key ] ) . '</label><br />';
		}
		$rows[] = Field::row( __( 'Meeting settings', 'rooster-lms' ), $boxes, '', array( 'id' => 'rooster-lms-eroom-settings-row' ) );
		echo wp_kses( '<input type="hidden" name="' . esc_attr( $name ) . '[form]" value="1" /><div class="rooster-lms-live-provider-fields">' . Card::rows_html( $rows ) . '</div>', Kses::admin() );
		if ( 1 >= count( $allowed ) ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '[service]" value="zoom" />';
		}
	}

	private static function text_row( string $id, string $field, string $label, string $value, string $type, array $help = array() ): string {
		return Field::row(
			$label,
			'<input type="' . esc_attr( $type ) . '" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $field ) . '" value="' . esc_attr( $value ) . '" autocomplete="off" spellcheck="false"' . ( array() !== $help ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : '' ) . ' />',
			$help,
			array(
				'for'       => $id,
				'help_html' => true,
			)
		);
	}

	private static function result_message(): void {
		$code     = Request::key( self::RESULT_ARG );
		$messages = array(
			'saved'        => array( 'success', __( 'Zoom credentials saved.', 'rooster-lms' ) ),
			'cleared'      => array( 'success', __( 'Zoom credentials removed.', 'rooster-lms' ) ),
			'ok'           => array( 'success', __( 'Zoom accepted the credentials.', 'rooster-lms' ) ),
			'failed'       => array( 'error', __( 'Zoom refused the credentials, or could not be reached.', 'rooster-lms' ) ),
			'invalid'      => array( 'error', __( 'The account ID and client ID take letters, digits, dots, dashes and underscores only.', 'rooster-lms' ) ),
			'eroom_copied' => array( 'success', __( 'eRoom\'s Zoom credentials are now Rooster\'s.', 'rooster-lms' ) ),
			'eroom_exists' => array( 'error', __( 'Rooster has Zoom credentials of its own: nothing was copied.', 'rooster-lms' ) ),
			'eroom_none'   => array( 'error', __( 'eRoom has no complete Zoom credentials to copy.', 'rooster-lms' ) ),
			'unconfirmed'  => array( 'error', __( 'Tick the confirmation box to copy eRoom\'s Zoom credentials.', 'rooster-lms' ) ),
		);
		if ( isset( $messages[ $code ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $messages[ $code ][0] ) . ' inline"><p>' . esc_html( $messages[ $code ][1] ) . '</p></div>';
		}
	}
}
