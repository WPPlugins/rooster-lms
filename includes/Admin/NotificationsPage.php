<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Notify\NotificationKey;
use RoosterLMS\Notify\NotificationStatus;
use RoosterLMS\Orgs\MemberListQuery;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Admin\Tables\NotificationsTable;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class NotificationsPage {

	public const ACTIONS = array(
		'rooster_lms_notifications_send' => 'send_due',
	);

	public const PER_PAGE = 50;

	private const PICKER = 100;

	public const PAGE = 'notifications';

	public function render(): void {
		AdminPost::require_cap( AdminModule::SETTINGS_CAP );
		$centre = \RoosterLMS\Messages\CentreView::html();
		Page::open(
			self::PAGE,
			array(
				'class' => 'rooster-lms-notifications',
				'aside' => '' !== $centre ? NameFields::language_bar( self::here() ) : '',
			)
		);
		if ( '' !== $centre ) {
			Card::open( self::PAGE, 'centre', array( 'title' => __( 'Notifications', 'rooster-lms' ) ) );
			echo wp_kses( $centre, Kses::admin() );
			Card::close();
		}
		$this->render_counts();
		$this->render_queue();
		if ( current_user_can( AdminModule::ORGS_CAP ) ) {
			$this->render_preview();
		}
		Page::close();
	}

	private static function here(): string {
		$filter = \RoosterLMS\Messages\CentreView::filter();
		return AdminModule::page_url( AdminModule::NOTIFICATIONS_SLUG, 'all' !== $filter ? array( \RoosterLMS\Messages\CentreView::FILTER_ARG => $filter ) : array() );
	}

	private function render_counts(): void {
		$counts = self::counts();
		Card::open( self::PAGE, 'counts', array( 'flush' => true ) );
		$head = array( __( 'E-mail', 'rooster-lms' ) );
		foreach ( NotificationStatus::cases() as $status ) {
			$head[] = new Column( 'status_' . $status->value, self::status_label( $status ), false, 'end' );
		}
		$body = '';
		foreach ( NotificationKey::cases() as $key ) {
			$body .= '<tr><th scope="row">' . esc_html( $key->label() ) . '</th>';
			foreach ( NotificationStatus::cases() as $status ) {
				$body .= '<td>' . esc_html( Format::number( $counts[ $key->value ][ $status->value ] ?? 0 ) ) . '</td>';
			}
			$body .= '</tr>';
		}
		DataTable::display_bare( $head, $body, 'rooster-lms-notification-counts', __( 'E-mails by status', 'rooster-lms' ) );
		$due = self::due_count();
		/* translators: %s: number of e-mails. */
		$due_text = sprintf( _n( '%s e-mail is due now.', '%s e-mails are due now.', $due, 'rooster-lms' ), number_format_i18n( $due ) );
		$confirm = Ui::confirm( __( 'Send every due e-mail now?', 'rooster-lms' ) . ' ' . $due_text, __( 'Send due now', 'rooster-lms' ), false );
		echo wp_kses( $confirm['dialog'], Kses::admin() );
		Card::footer();
		echo wp_kses( AdminPost::form( 'rooster_lms_notifications_send' ), Kses::admin() );
		echo wp_kses(
			Ui::button(
				__( 'Send due now', 'rooster-lms' ),
				'secondary',
				array(
					'type' => 'submit',
					'name' => 'submit',
				) + $confirm['attrs']
			),
			Kses::admin()
		);
		echo ' <span class="description">' . esc_html__( 'Due e-mails are sent in the background too; this sends up to 50 at once.', 'rooster-lms' ) . '</span></form>';
		Card::note( $due_text );
		Card::close();
	}

	private function render_queue(): void {
		Card::open( self::PAGE, 'queue', array( 'flush' => true ) );
		echo wp_kses( DataTable::render( new NotificationsTable() ), Kses::admin() );
		Card::close();
	}

	private function render_preview(): void {
		$key       = NotificationKey::tryFrom( Request::key( 'preview_key' ) );
		$org       = Request::int( 'preview_org' );
		$recipient = Request::int( 'preview_user' );
		$lang      = Language::normalize( Request::text( 'preview_lang', 35 ) );

		Card::open( self::PAGE, 'preview' );
		echo '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) . '#rooster-lms-preview' ) . '" class="' . esc_attr( Ui::filters_class( 'rooster-lms-report-filters' ) ) . '">';
		echo wp_kses( AdminPost::hidden_get( AdminModule::NOTIFICATIONS_SLUG ) . Ui::filter_start( __( 'E-mail', 'rooster-lms' ), 'rooster-lms-pv-key' ), Kses::admin() ) . '<select id="rooster-lms-pv-key" name="preview_key">';
		foreach ( NotificationKey::cases() as $case ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $case->value ), selected( $key === $case, true, false ), esc_html( $case->label() ) );
		}
		echo '</select>' . wp_kses( Ui::filter_end() . Ui::filter_start( __( 'Organisation', 'rooster-lms' ), 'rooster-lms-pv-org' ), Kses::admin() ) . '<select id="rooster-lms-pv-org" name="preview_org"><option value="0">' . esc_html__( 'None (site level)', 'rooster-lms' ) . '</option>';
		foreach ( Services::org_repo()->names_page( 0, 500, \RoosterLMS\I18n\Names::display_language() ) as $id => $name ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $id, selected( $org, $id, false ), esc_html( $name ) );
		}
		echo '</select>' . wp_kses( Ui::filter_end() . Ui::filter_start( __( 'Member (user ID)', 'rooster-lms' ), 'rooster-lms-pv-user' ), Kses::admin() );
		printf( '<input type="number" min="1" step="1" id="rooster-lms-pv-user" name="preview_user" class="small-text" value="%1$s" list="rooster-lms-pv-members" />', esc_attr( $recipient > 0 ? (string) $recipient : '' ) );
		if ( $org > 0 ) {
			echo '<datalist id="rooster-lms-pv-members">';
			try {
				$page = Services::member_repo()->page( OrgScope::for_user( get_current_user_id() ), $org, new MemberListQuery( '', 0, 1, self::PICKER ) );
				foreach ( $page['rows'] as $row ) {
					printf( '<option value="%1$d">%2$s</option>', (int) $row->membership->user_id, esc_html( $row->display_name ) );
				}
			} catch ( \RoosterLMS\Domain\DomainError $e ) {
				unset( $e );
			}
			echo '</datalist>';
		}
		echo wp_kses( Ui::filter_end() . Ui::filter_start( __( 'Language', 'rooster-lms' ), 'rooster-lms-pv-lang' ), Kses::admin() ) . '<select id="rooster-lms-pv-lang" name="preview_lang"><option value="">' . esc_html__( 'The member\'s language', 'rooster-lms' ) . '</option>';
		foreach ( Providers::current()->languages() as $code ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $code ), selected( $lang, Language::normalize( (string) $code ), false ), esc_html( (string) $code ) );
		}
		echo '</select>' . wp_kses( Ui::filter_end() . Ui::filter_actions( Ui::button( __( 'Preview', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) ), Kses::admin() ) . '</form>';

		if ( null === $key || $recipient <= 0 ) {
			Card::close();
			return;
		}
		if ( ! get_userdata( $recipient ) instanceof \WP_User ) {
			echo wp_kses( Notices::message_html( 'error', __( 'No user has that ID.', 'rooster-lms' ) ), Kses::admin() );
			Card::close();
			return;
		}
		$preview = Services::notifier()->preview( $key, $recipient, $org, $lang );
		if ( '' === $preview['html'] ) {
			echo wp_kses( Notices::message_html( 'info', __( 'This e-mail has nothing to say for this member (for example: no courses).', 'rooster-lms' ) ), Kses::admin() );
			Card::close();
			return;
		}
		echo '<p><strong>' . esc_html__( 'Subject:', 'rooster-lms' ) . '</strong> ' . esc_html( $preview['subject'] ) . '</p>';
		printf(
			'<iframe class="rooster-lms-mail-preview skip-lazy" data-no-lazy="1" sandbox="" referrerpolicy="no-referrer" title="%1$s" srcdoc="%2$s"></iframe>',
			esc_attr__( 'E-mail preview', 'rooster-lms' ),
			esc_attr( $preview['html'] )
		);
		Card::close();
	}

	public static function status_label( NotificationStatus $status ): string {
		return match ( $status ) {
			NotificationStatus::PENDING => __( 'Waiting', 'rooster-lms' ),
			NotificationStatus::SENT => __( 'Sent', 'rooster-lms' ),
			NotificationStatus::SKIPPED => __( 'Skipped', 'rooster-lms' ),
			NotificationStatus::FAILED => __( 'Failed', 'rooster-lms' ),
		};
	}

	public static function counts(): array {
		$out = array();
		foreach ( Db::rows( 'SELECT notif_key, status, COUNT(*) AS n FROM %i GROUP BY notif_key, status', Db::table( 'notifications' ) ) as $row ) {
			$out[ (string) $row['notif_key'] ][ (int) $row['status'] ] = (int) $row['n'];
		}
		return $out;
	}

	public static function due_count(): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE status = %d AND send_after <= %s', Db::table( 'notifications' ), NotificationStatus::PENDING->value, Clock::now() );
	}

	public static function rows( ?NotificationStatus $status, ?NotificationKey $key, int $before, int $limit, int $offset = 0 ): array {
		global $wpdb;
		$sql = SqlPart::of( 'SELECT id, recipient_id, notif_key, org_id, status, send_after, sent_at, tries FROM %i WHERE 1 = 1', Db::table( 'notifications' ) );
		if ( null !== $status ) {
			$sql = $sql->add( SqlPart::of( ' AND status = %d', $status->value ) );
		}
		if ( null !== $key ) {
			$sql = $sql->add( SqlPart::of( ' AND notif_key = %s', $key->value ) );
		}
		if ( $before > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND id < %d', $before ) );
		}
		return Db::rows( $sql->add( SqlPart::of( ' ORDER BY id DESC LIMIT %d OFFSET %d', max( 1, $limit ), max( 0, $offset ) ) ) );
	}

	public function send_due(): void {
		AdminPost::verify( 'rooster_lms_notifications_send', AdminModule::SETTINGS_CAP );
		$out = Services::notifier()->send_due();
		AdminPost::redirect( AdminModule::page_url( AdminModule::NOTIFICATIONS_SLUG ), 'notifications_sent', array( $out['sent'], $out['skipped'], $out['failed'] ) );
	}
}
