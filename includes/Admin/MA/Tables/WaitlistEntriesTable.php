<?php

namespace RoosterLMS\Admin\MA\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\MA\CommunityPage;
use RoosterLMS\Admin\MA\Screen;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\Tables\AdminTable;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\I18n\Names;
use RoosterLMS\UI\BulkAction;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\ExportLink;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class WaitlistEntriesTable extends AdminTable {

	public const ID = 'admin.waitlist-entries';

	private array $names = array();

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return CommunityPage::SLUG;
	}

	public function course(): int {
		return $this->ctx( 'course' );
	}

	public function view(): int {
		$view = $this->ctx( 'view' );
		return in_array( $view, array( 1, 2, 3 ), true ) ? $view : 0;
	}

	public const VIEWS = array(
		1 => 'confirmed',
		2 => 'unconfirmed',
		3 => 'notified',
	);

	protected function page_args(): array {
		return array(
			'tab'    => 'waitlists',
			'course' => $this->course(),
		) + ( $this->view() > 0 ? array( 'wl_view' => self::VIEWS[ $this->view() ] ) : array() );
	}

	public static function shows_email(): bool {
		return current_user_can( AdminModule::SETTINGS_CAP ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- a Rooster site capability.
	}

	public function columns(): array {
		return array(
			new Column( 'person', __( 'Person', 'rooster-lms' ), false, 'start', false ),
			new Column( 'status', __( 'Status', 'rooster-lms' ) ),
			new Column( 'lang', __( 'Language', 'rooster-lms' ) ),
			new Column( 'joined', __( 'Joined', 'rooster-lms' ), true ),
			new Column( 'notified', __( 'Told at launch', 'rooster-lms' ) ),
		);
	}

	public function default_order(): array {
		return array( 'joined', 'desc' );
	}

	public function bulk(): array {
		return array( new BulkAction( 'remove', __( 'Remove from the waitlist', 'rooster-lms' ), 'destructive', __( 'Remove the selected people from the waitlist? They are not told.', 'rooster-lms' ) ) );
	}

	public function bulk_fields(): array {
		return \RoosterLMS\Admin\Bulk::fields( CommunityPage::WAITLIST_BULK ) + array( 'course' => (string) $this->course() );
	}

	public function exports(): array {
		return array( new ExportLink( 'csv', __( 'Export to CSV', 'rooster-lms' ), ExportLink::URL, CommunityPage::export_url( $this->course() ) ) );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Waitlist entries', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return __( 'No one in this view of the waitlist.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-ma-waitlist';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, CommunityPage::CAP );
	}

	public function where(): SqlPart {
		global $wpdb;
		$where = SqlPart::of( 'course_id = %d', $this->course() );
		return $where->add( ( match ( $this->view() ) {
			1 => ' AND confirmed_at IS NOT NULL',
			2 => ' AND confirmed_at IS NULL',
			3 => ' AND notified_at IS NOT NULL',
			default => '',
		} ) );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$where       = $this->where();
		$dir         = 'asc' === $q->order ? 'ASC' : 'DESC';
		$rows        = Db::rows( SqlPart::of( 'SELECT id, user_id, email, lang, confirmed_at, created_at, notified_at FROM %i WHERE ', Db::table( 'course_waitlist' ) )->add( $where )->add( ' ORDER BY id ' . $dir )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$total       = $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE ', Db::table( 'course_waitlist' ) )->add( $where ) ) );
		$this->names = Screen::names( array_filter( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) ) );
		return new TablePage( $rows, $total );
	}

	public static function person( array $row, array $names, bool $email ): string {
		$user = (int) ( $row['user_id'] ?? 0 );
		if ( $user > 0 ) {
			/* translators: 1: a person's name, 2: their account ID. */
			return sprintf( __( '%1$s (account #%2$d)', 'rooster-lms' ), $names[ $user ] ?? '', $user );
		}
		/* translators: %d: a waitlist entry's ID. */
		return $email && '' !== (string) ( $row['email'] ?? '' ) ? (string) $row['email'] : sprintf( __( 'Guest #%d', 'rooster-lms' ), (int) $row['id'] );
	}

	public static function status( array $row ): string {
		if ( null !== $row['notified_at'] ) {
			return __( 'Told at launch', 'rooster-lms' );
		}
		return null !== $row['confirmed_at'] ? __( 'Confirmed', 'rooster-lms' ) : __( 'Not confirmed yet', 'rooster-lms' );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$id     = (int) $row['id'];
		$person = self::person( $row, $this->names, self::shows_email() );
		$remove = RowActions::action( __( 'Remove', 'rooster-lms' ), CommunityPage::WAITLIST_REMOVE, $id, array(), __( 'Remove this person from the waitlist? They are not told.', 'rooster-lms' ), true );
		$status = self::status( $row );
		return '<tr data-entry="' . esc_attr( (string) $id ) . '">' . DataTable::check_cell( $id, $person )
			. '<td><strong>' . esc_html( $person ) . '</strong>' . RowActions::html( array( $remove ) ) . '</td>'
			. '<td>' . Ui::badge( $status, null !== $row['confirmed_at'] ? 'success' : 'warning' ) . '</td>'
			. '<td>' . esc_html( '' !== (string) $row['lang'] ? Names::native_name( (string) $row['lang'] ) : '—' ) . '</td>'
			. '<td>' . esc_html( Screen::when( (string) $row['created_at'] ) ) . '</td>'
			. '<td>' . esc_html( null === $row['notified_at'] ? '—' : Screen::when( (string) $row['notified_at'] ) ) . '</td></tr>';
	}
}
