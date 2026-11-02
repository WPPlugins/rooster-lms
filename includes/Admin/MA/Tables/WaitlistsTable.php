<?php

namespace RoosterLMS\Admin\MA\Tables;

use RoosterLMS\Admin\MA\CommunityPage;
use RoosterLMS\Admin\MA\Screen;
use RoosterLMS\Admin\Tables\AdminTable;
use RoosterLMS\CourseInfo\ComingSoonFlag;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class WaitlistsTable extends AdminTable {

	public const ID = 'admin.waitlists';

	private array $courses = array();

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return CommunityPage::SLUG;
	}

	protected function page_args(): array {
		return array( 'tab' => 'waitlists' );
	}

	public function columns(): array {
		return array(
			new Column( 'course', __( 'Course', 'rooster-lms' ), false, 'start', false ),
			new Column( 'status', __( 'Course status', 'rooster-lms' ) ),
			new Column( 'confirmed', __( 'Confirmed', 'rooster-lms' ), true, 'end' ),
			new Column( 'unconfirmed', __( 'Not confirmed yet', 'rooster-lms' ), false, 'end', priority: 'low' ),
			new Column( 'notified', __( 'Told at launch', 'rooster-lms' ), false, 'end', priority: 'low' ),
			new Column( 'total', __( 'All', 'rooster-lms' ), true, 'end' ),
		);
	}

	public function default_order(): array {
		return array( 'total', 'desc' );
	}

	public function kind(): string {
		return 'wide';
	}

	public function caption(): string {
		return __( 'Waitlists', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return __( 'No one is on a waitlist. A course marked "coming soon" offers one on its page.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-ma-waitlists';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, CommunityPage::CAP );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$dir   = 'asc' === $q->order ? 'ASC' : 'DESC';
		$order = 'confirmed' === $q->orderby ? 'confirmed ' . $dir . ', course_id DESC' : 'total ' . $dir . ', course_id DESC';
		$rows  = Db::rows( SqlPart::of( 'SELECT course_id, COUNT(*) AS total, SUM( confirmed_at IS NOT NULL ) AS confirmed, SUM( confirmed_at IS NULL ) AS unconfirmed, SUM( notified_at IS NOT NULL ) AS notified FROM %i GROUP BY course_id ORDER BY ', Db::table( 'course_waitlist' ) )->add( $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$total = $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( 'SELECT COUNT(DISTINCT course_id) FROM %i', Db::table( 'course_waitlist' ) ) );
		$this->courses = array();
		$ids           = array_map( static fn( array $r ): int => (int) $r['course_id'], $rows );
		if ( array() !== $ids ) {
			$titles = Screen::course_titles( $ids );
			foreach ( Db::rows( 'SELECT id, coming_soon_flags, available_from FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'courses' ) ), $ids ) ) as $c ) {
				$this->courses[ (int) $c['id'] ] = array(
					'title'  => $titles[ (int) $c['id'] ] ?? '#' . (int) $c['id'],
					'flags'  => (int) $c['coming_soon_flags'],
					'launch' => null === $c['available_from'] ? null : (string) $c['available_from'],
				);
			}
		}
		return new TablePage( $rows, $total );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$id     = (int) $row['course_id'];
		$course = $this->courses[ $id ] ?? array(
			'title'  => '#' . $id,
			'flags'  => 0,
			'launch' => null,
		);
		$soon   = 0 !== ( $course['flags'] & ComingSoonFlag::ON->value );
		$status = $soon ? Ui::badge( __( 'Coming soon', 'rooster-lms' ), 'warning' ) : Ui::badge( _x( 'Open', 'course open for enrolment', 'rooster-lms' ), 'success' );
		if ( $soon && null !== $course['launch'] ) {
			/* translators: %s: a date and time. */
			$status .= ' ' . esc_html( sprintf( __( 'opens %s', 'rooster-lms' ), Screen::when( $course['launch'] ) ) );
		}
		$link   = CommunityPage::url(
			array(
				'tab'    => 'waitlists',
				'course' => $id,
			)
		);
		return '<tr data-course="' . esc_attr( (string) $id ) . '"><td><strong><a href="' . esc_url( $link ) . '">' . esc_html( $course['title'] ) . '</a></strong>'
			. ( \RoosterLMS\UI\Ui::kit_markup()
				? \RoosterLMS\Admin\RowActions::html( array( \RoosterLMS\Admin\RowActions::link( __( 'See the entries', 'rooster-lms' ), $link ) ) )
				: '<div class="row-actions rooster-lms-row-actions"><a href="' . esc_url( $link ) . '">' . esc_html__( 'See the entries', 'rooster-lms' ) . '</a></div>' ) . '</td>'
			. '<td>' . $status . '</td>'
			. '<td>' . esc_html( number_format_i18n( (int) $row['confirmed'] ) ) . '</td>'
			. '<td>' . esc_html( number_format_i18n( (int) $row['unconfirmed'] ) ) . '</td>'
			. '<td>' . esc_html( number_format_i18n( (int) $row['notified'] ) ) . '</td>'
			. '<td>' . esc_html( number_format_i18n( (int) $row['total'] ) ) . '</td></tr>';
	}
}
