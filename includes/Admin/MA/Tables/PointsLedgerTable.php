<?php

namespace RoosterLMS\Admin\MA\Tables;

use RoosterLMS\Admin\MA\PointsPage;
use RoosterLMS\Admin\MA\Screen;
use RoosterLMS\Admin\Tables\AdminTable;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Points\PointsEvent;
use RoosterLMS\Points\PointsObject;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class PointsLedgerTable extends AdminTable {

	public const ID = 'admin.points-ledger';

	private const LEARNERS = 100;

	private array $labels = array(
		'names'   => array(),
		'courses' => array(),
		'units'   => array(),
	);

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return PointsPage::SLUG;
	}

	protected function page_args(): array {
		return array( 'tab' => 'ledger' );
	}

	public function columns(): array {
		return array(
			new Column( 'when', __( 'When', 'rooster-lms' ), true ),
			new Column( 'learner', __( 'Learner', 'rooster-lms' ), false, 'start', false ),
			new Column( 'event', __( 'For', 'rooster-lms' ) ),
			new Column( 'object', __( 'Earned with', 'rooster-lms' ) ),
			new Column( 'points', _x( 'Points', 'gamification', 'rooster-lms' ), true, 'end' ),
		);
	}

	public function filters(): array {
		$events = array( '' => __( 'All events', 'rooster-lms' ) );
		foreach ( PointsEvent::cases() as $event ) {
			$events[ (string) $event->value ] = $event->label();
		}
		$top      = Services::points_repo()->top( self::LEARNERS );
		$names    = Screen::names( array_map( static fn( array $r ): int => $r['user_id'], $top ) );
		$learners = array( '' => __( 'All learners', 'rooster-lms' ) );
		foreach ( $top as $row ) {
			$learners[ (string) $row['user_id'] ] = ( $names[ $row['user_id'] ] ?? '' ) . ' (' . number_format_i18n( $row['total'] ) . ')';
		}
		return array(
			new Filter( 'event', __( 'Event', 'rooster-lms' ), $events ),
			new Filter( 'learner', __( 'Learner', 'rooster-lms' ), $learners ),
		);
	}

	public function local_filters(): array {
		return array(
			'event'   => array(),
			'learner' => array(),
		);
	}

	public function filter_values( mixed $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}
		return array(
			'event'   => array( (string) (int) $row['event'] ),
			'learner' => array( (string) (int) $row['user_id'] ),
		);
	}

	public function local_sorts(): array {
		return array(
			'when'   => array(
				'type' => 'number',
				'tie'  => '',
			),
			'points' => array(
				'type' => 'number',
				'tie'  => 'dir',
			),
		);
	}

	public function sort_values( mixed $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}
		return array(
			'_id'    => (int) $row['id'],
			'when'   => (int) $row['id'],
			'points' => (int) $row['points'],
		);
	}

	public function search_label(): string {
		return __( 'Search learners', 'rooster-lms' );
	}

	public function default_order(): array {
		return array( 'when', 'desc' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Points ledger', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? __( 'No points match these filters.', 'rooster-lms' ) : __( 'No points yet. Learners earn them for the events of the Points distribution once points are switched on.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-ma-ledger';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, PointsPage::CAP );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$where = array( '1 = 1' );
		if ( '' !== (string) $q->filter( 'event' ) ) {
			$where[] = SqlPart::of( 'l.event = %d', (int) $q->filter( 'event' ) );
		}
		if ( (int) $q->filter( 'learner' ) > 0 ) {
			$where[] = SqlPart::of( 'l.user_id = %d', (int) $q->filter( 'learner' ) );
		}
		if ( '' !== $q->search ) {
			$where[] = SqlPart::of( 'l.user_id IN ( SELECT ID FROM %i WHERE display_name LIKE %s )', $wpdb->users, '%' . $wpdb->esc_like( $q->search ) . '%' );
		}
		$where = SqlPart::join( ' AND ', $where );
		$dir   = 'asc' === $q->order ? 'ASC' : 'DESC';
		$order = 'points' === $q->orderby ? 'l.points ' . $dir . ', l.id ' . $dir : 'l.id ' . $dir;
		$rows  = Db::rows( SqlPart::of( 'SELECT l.* FROM %i l WHERE ', Db::table( 'points_ledger' ) )->add( $where->add( ' ORDER BY ' . $order ) )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$total = $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i l WHERE ', Db::table( 'points_ledger' ) )->add( $where ) ) );
		$courses = array();
		$units   = array();
		foreach ( $rows as $row ) {
			if ( PointsObject::COURSE->value === (int) $row['object_type'] ) {
				$courses[] = (int) $row['object_id'];
			} elseif ( PointsObject::UNIT->value === (int) $row['object_type'] ) {
				$units[] = (int) $row['object_id'];
			}
		}
		$this->labels = array(
			'names'   => array() === $rows ? array() : Screen::names( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) ),
			'courses' => Screen::course_titles( $courses ),
			'units'   => Screen::unit_titles( $units ),
		);
		return new TablePage( $rows, $total );
	}

	private function object_text( array $row ): string {
		$id   = (int) $row['object_id'];
		$type = PointsObject::tryFrom( (int) $row['object_type'] ) ?? PointsObject::NONE;
		return match ( $type ) {
			PointsObject::COURSE => $this->labels['courses'][ $id ] ?? '#' . $id,
			PointsObject::UNIT => $this->labels['units'][ $id ] ?? '#' . $id,
			/* translators: %d: a cohort's ID. */
			PointsObject::COHORT => sprintf( __( 'Group #%d', 'rooster-lms' ), $id ),
			/* translators: %d: a certificate's ID. */
			PointsObject::CERTIFICATE => sprintf( __( 'Certificate #%d', 'rooster-lms' ), $id ),
			default => '—',
		};
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$user   = (int) $row['user_id'];
		$event  = PointsEvent::tryFrom( (int) $row['event'] );
		$points = (int) $row['points'];
		/* translators: 1: a person's name, 2: their account ID. */
		$learner = sprintf( __( '%1$s (account #%2$d)', 'rooster-lms' ), $this->labels['names'][ $user ] ?? '', $user );
		return '<tr data-ledger="' . esc_attr( (string) (int) $row['id'] ) . '">'
			. '<td>' . esc_html( Screen::when( (string) $row['created_at'] ) ) . '</td>'
			. '<td>' . esc_html( $learner ) . '</td>'
			. '<td>' . esc_html( null === $event ? '—' : $event->label() ) . '</td>'
			. '<td>' . esc_html( $this->object_text( $row ) ) . '</td>'
			. '<td class="' . ( $points < 0 ? 'is-negative' : 'is-positive' ) . '">' . esc_html( ( $points > 0 ? '+' : '' ) . number_format_i18n( $points ) ) . '</td></tr>';
	}
}
