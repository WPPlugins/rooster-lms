<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\NotificationsPage;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\I18n\Format;
use RoosterLMS\Notify\NotificationKey;
use RoosterLMS\Notify\NotificationStatus;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class NotificationsTable extends AdminTable {

	public const ID = 'admin.notifications';

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::NOTIFICATIONS_SLUG;
	}

	public function columns(): array {
		return array(
			new Column( 'id', __( 'ID', 'rooster-lms' ), false, 'end', false ),
			new Column( 'key', __( 'E-mail', 'rooster-lms' ) ),
			new Column( 'recipient', __( 'Recipient (user ID)', 'rooster-lms' ), false, 'end', priority: 'low' ),
			new Column( 'org', __( 'Organisation (ID)', 'rooster-lms' ), false, 'end', priority: 'low' ),
			new Column( 'status', __( 'Status', 'rooster-lms' ) ),
			new Column( 'due', __( 'Due', 'rooster-lms' ) ),
			new Column( 'sent', __( 'Sent', 'rooster-lms' ) ),
			new Column( 'tries', __( 'Tries', 'rooster-lms' ), false, 'end', priority: 'low' ),
		);
	}

	public function filters(): array {
		$statuses = array( '' => __( 'All', 'rooster-lms' ) );
		foreach ( NotificationStatus::cases() as $case ) {
			$statuses[ (string) $case->value ] = NotificationsPage::status_label( $case );
		}
		$keys = array( '' => __( 'All', 'rooster-lms' ) );
		foreach ( NotificationKey::cases() as $case ) {
			$keys[ $case->value ] = $case->label();
		}
		return array(
			new Filter( 'status', __( 'Status', 'rooster-lms' ), $statuses ),
			new Filter( 'key', __( 'E-mail', 'rooster-lms' ), $keys ),
		);
	}

	public function local_filters(): array {
		return array(
			'status' => array(),
			'key'    => array(),
		);
	}

	public function filter_values( mixed $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}
		return array(
			'status' => array( (string) (int) $row['status'] ),
			'key'    => array( (string) $row['notif_key'] ),
		);
	}

	public function per_page_options(): array {
		return array( 25, NotificationsPage::PER_PAGE, 100 );
	}

	public function kind(): string {
		return 'wide';
	}

	public function caption(): string {
		return __( 'E-mails in the queue', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return __( 'No e-mails in the queue.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-notification-queue';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, AdminModule::SETTINGS_CAP );
	}

	public function page( TableQuery $q ): TablePage {
		$status = NotificationStatus::tryFrom( (int) $q->filter( 'status' ) );
		$key    = NotificationKey::tryFrom( (string) $q->filter( 'key' ) );
		$rows   = NotificationsPage::rows( $status, $key, 0, $q->per_page, $q->offset() );
		$total  = $q->known_total ?? ( 1 === $q->page && count( $rows ) < $q->per_page ? count( $rows ) : self::count( $status, $key ) );
		return new TablePage( $rows, $total );
	}

	private static function count( ?NotificationStatus $status, ?NotificationKey $key ): int {
		global $wpdb;
		$sql = SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE 1 = 1', Db::table( 'notifications' ) );
		if ( null !== $status ) {
			$sql = $sql->add( SqlPart::of( ' AND status = %d', $status->value ) );
		}
		if ( null !== $key ) {
			$sql = $sql->add( SqlPart::of( ' AND notif_key = %s', $key->value ) );
		}
		return (int) Db::value( $sql );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$format = Format::datetime_format();
		$case   = NotificationKey::tryFrom( (string) $row['notif_key'] );
		$state  = NotificationStatus::tryFrom( (int) $row['status'] );
		return sprintf(
			'<tr data-notification="%1$d"><td>%1$d</td><td>%2$s</td><td>%3$d</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$d</td></tr>',
			(int) $row['id'],
			esc_html( null === $case ? (string) $row['notif_key'] : $case->label() ),
			(int) $row['recipient_id'],
			0 === (int) $row['org_id'] ? '—' : esc_html( (string) (int) $row['org_id'] ),
			esc_html( null === $state ? (string) $row['status'] : NotificationsPage::status_label( $state ) ),
			esc_html( Format::date( (string) $row['send_after'], $format ) ),
			esc_html( null === $row['sent_at'] ? '—' : Format::date( (string) $row['sent_at'], $format ) ),
			(int) $row['tries']
		);
	}
}
