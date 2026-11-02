<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\CurriculumMetaBox;
use RoosterLMS\Admin\LivePage;
use RoosterLMS\Admin\QuizScreens;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Certificates\Certificate;
use RoosterLMS\Certificates\CertificateCode;
use RoosterLMS\Certificates\CertificateKind;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Live\Schedule;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Live\Visibility;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class CertificatesTable extends AdminTable {

	public const ID = 'admin.certificates';

	public const KIND_COURSES = 1;

	public const KIND_EVENTS = 2;

	public const EVENT_LIMIT = 500;

	private ?array $courses = null;

	private ?array $events = null;

	private array $labels = array(
		'names'   => array(),
		'courses' => array(),
		'sources' => array(),
		'titles'  => array(),
	);

	private int $course = 0;

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return AdminModule::CERTIFICATES_SLUG;
	}

	public function events(): bool {
		return self::KIND_EVENTS === $this->ctx( 'kind' );
	}

	protected function page_args(): array {
		return $this->events() ? array( 'tab' => 'events' ) : array();
	}

	public function columns(): array {
		if ( $this->events() ) {
			return array(
				new Column( 'code', __( 'Code', 'rooster-lms' ), false, 'start', false ),
				new Column( 'learner', __( 'Learner', 'rooster-lms' ) ),
				new Column( 'event', __( 'Event', 'rooster-lms' ) ),
				new Column( 'dates', __( 'Date(s)', 'rooster-lms' ) ),
				new Column( 'course', __( 'Course', 'rooster-lms' ) ),
				new Column( 'issued', __( 'Issued', 'rooster-lms' ), true ),
				new Column( 'status', __( 'Status', 'rooster-lms' ) ),
				new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'start', false, true, false, true ),
			);
		}
		return array(
			new Column( 'code', __( 'Code', 'rooster-lms' ), false, 'start', false ),
			new Column( 'learner', __( 'Learner', 'rooster-lms' ) ),
			new Column( 'course', __( 'Course', 'rooster-lms' ) ),
			new Column( 'round', __( 'Round', 'rooster-lms' ), false, 'end' ),
			new Column( 'issued', __( 'Issued', 'rooster-lms' ), true ),
			new Column( 'expires', __( 'Expires', 'rooster-lms' ), true ),
			new Column( 'status', __( 'Status', 'rooster-lms' ) ),
			new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'start', false, true, false, true ),
		);
	}

	private function courses(): array {
		if ( null === $this->courses ) {
			$this->courses = Services::posts()->titles( ObjectType::COURSE, Services::course_repo()->active_ids( CurriculumMetaBox::COURSE_LIMIT ), Switcher::current() );
		}
		return $this->courses;
	}

	private function event_options(): array {
		if ( null === $this->events ) {
			$rows         = Db::rows( 'SELECT * FROM %i WHERE certificate_tpl_id IS NOT NULL AND state <> %d ORDER BY id DESC LIMIT %d', Db::table( 'live_sessions' ), SessionState::TRASHED->value, self::EVENT_LIMIT );
			$sessions     = Services::live_session_repo()->prime( $rows );
			$this->events = array() === $sessions ? array() : Services::live_session_repo()->titles( $sessions, Switcher::current() );
		}
		return $this->events;
	}

	public function filters(): array {
		$status = new Filter(
			'status',
			__( 'Status', 'rooster-lms' ),
			array(
				''        => __( 'Any status', 'rooster-lms' ),
				'valid'   => __( 'Valid', 'rooster-lms' ),
				'expired' => __( 'Expired', 'rooster-lms' ),
				'revoked' => __( 'Revoked', 'rooster-lms' ),
			)
		);
		if ( $this->events() ) {
			$events = array( '' => __( 'All events', 'rooster-lms' ) );
			foreach ( $this->event_options() as $id => $title ) {
				$events[ (string) $id ] = $title;
			}
			return array( new Filter( 'event', __( 'Event', 'rooster-lms' ), $events ), $status );
		}
		$courses = array( '' => __( 'All courses', 'rooster-lms' ) );
		foreach ( $this->courses() as $id => $entry ) {
			$courses[ (string) $id ] = $entry['title'];
		}
		return array( new Filter( 'course', __( 'Course', 'rooster-lms' ), $courses ), $status );
	}

	public function local_filters(): array {
		return array( 'status' => array( 'valid', 'expired' ) );
	}

	public function filter_values( mixed $row ): array {
		if ( ! $row instanceof Certificate ) {
			return array();
		}
		return array( 'status' => null !== $row->revoked_at ? array( 'revoked' ) : array() );
	}

	public function local_sorts(): array {
		$date  = array(
			'type' => 'date',
			'tie'  => 'dir',
		);
		$sorts = array( 'issued' => $date );
		if ( ! $this->events() ) {
			$sorts['expires'] = $date;
		}
		return $sorts;
	}

	public function sort_values( mixed $row ): array {
		if ( ! $row instanceof Certificate ) {
			return array();
		}
		return array(
			'_id'     => $row->id,
			'issued'  => $row->issued_at,
			'expires' => $row->expires_at,
		);
	}

	public function search_label(): string {
		return __( 'Certificate code', 'rooster-lms' );
	}

	public function default_order(): array {
		return array( 'issued', 'desc' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return $this->events() ? __( 'Certificates of attendance', 'rooster-lms' ) : __( 'Certificates', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return __( 'No certificates match these filters.', 'rooster-lms' );
		}
		return $this->events()
			? __( 'No certificate of attendance has been issued yet. A live session issues them once it has a certificate template.', 'rooster-lms' )
			: __( 'No certificates have been issued yet.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-certificates-table';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, AdminModule::ORGS_CAP );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$events       = $this->events();
		$where        = $events
			? SqlPart::of( 'kind IN (%d, %d)', CertificateKind::OCCURRENCE->value, CertificateKind::SERIES->value )
			: SqlPart::of( 'kind = %d', CertificateKind::COURSE->value );
		$course       = $events ? 0 : (int) $q->filter( 'course' );
		$this->course = $course;
		if ( $course > 0 ) {
			$where = $where->add( SqlPart::of( ' AND course_id = %d', $course ) );
		}
		$event = $events ? (int) $q->filter( 'event' ) : 0;
		if ( $event > 0 ) {
			$where = $where->add( SqlPart::of(
				' AND ( ( kind = %d AND source_id = %d ) OR ( kind = %d AND source_id IN ( SELECT o.id FROM %i o WHERE o.session_id = %d ) ) )',
				CertificateKind::SERIES->value,
				$event,
				CertificateKind::OCCURRENCE->value,
				Db::table( 'live_occurrences' ),
				$event
			) );
		}
		$now = Clock::now();
		switch ( (string) $q->filter( 'status' ) ) {
			case 'revoked':
				$where = $where->add( ' AND revoked_at IS NOT NULL' );
				break;
			case 'expired':
				$where = $where->add( SqlPart::of( ' AND revoked_at IS NULL AND expires_at IS NOT NULL AND expires_at <= %s', $now ) );
				break;
			case 'valid':
				$where = $where->add( SqlPart::of( ' AND revoked_at IS NULL AND ( expires_at IS NULL OR expires_at > %s )', $now ) );
				break;
		}
		$code = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $q->search ) );
		if ( '' !== $code ) {
			$where = $where->add( SqlPart::of( ' AND code LIKE %s', '%' . $wpdb->esc_like( $code ) . '%' ) );
		}
		$dir   = 'asc' === $q->order ? 'ASC' : 'DESC';
		$order = 'expires' === $q->orderby && ! $events ? 'expires_at IS NULL, expires_at ' . $dir . ', id ' . $dir : 'issued_at ' . $dir . ', id ' . $dir;
		$table = SqlPart::of( '%i', Db::table( 'certificates' ) );
		$rows = array_map( array( Certificate::class, 'from_row' ), Db::rows( SqlPart::of( 'SELECT * FROM ' )->add( $table )->add( ' WHERE ' )->add( $where )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) ) );
		if ( null !== $q->known_total ) {
			$total = $q->known_total;
		} elseif ( 1 === $q->page && count( $rows ) < $q->per_page ) {
			$total = count( $rows );
		} else {
			$total = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM ' )->add( $table )->add( ' WHERE ' )->add( $where ) );
		}
		if ( array() !== $rows ) {
			$this->labels['names'] = QuizScreens::names( array_map( static fn( Certificate $c ): int => $c->user_id, $rows ) );
			$courses               = array_values( array_filter( array_map( static fn( Certificate $c ): int => $c->course_id, $rows ) ) );
			$this->labels['courses'] = array() === $courses ? array() : Services::posts()->titles( ObjectType::COURSE, $courses, Switcher::current() );
			if ( $events ) {
				$this->labels['sources'] = Services::certificate_repo()->attendance_sources( $rows );
				$sessions                = array();
				foreach ( $this->labels['sources'] as $source ) {
					$sessions[ $source['session']->id ] = $source['session'];
				}
				$this->labels['titles'] = array() === $sessions ? array() : Services::live_session_repo()->titles( array_values( $sessions ), Switcher::current() );
			}
		}
		return new TablePage( $rows, $total );
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof Certificate ) {
			return '';
		}
		$events  = $this->events();
		$revoked = null !== $row->revoked_at;
		$action  = $revoked ? 'rooster_lms_certificate_restore' : 'rooster_lms_certificate_revoke';
		$extra   = $this->course > 0 ? array( 'course' => $this->course ) : array();
		if ( $events ) {
			$extra['tab'] = 'events';
		}
		$form   = AdminPost::form( $action, $row->id, $extra, 'rooster-lms-inline-form' )
			. Ui::button(
				$revoked ? __( 'Restore', 'rooster-lms' ) : __( 'Revoke', 'rooster-lms' ),
				'secondary',
				array(
					'type'                     => 'submit',
					'size'                     => 'sm',
					'data-rooster-lms-confirm' => $revoked ? __( 'Restore this certificate?', 'rooster-lms' ) : __( 'Revoke this certificate? Verification by its code will show it as revoked.', 'rooster-lms' ),
				)
			) . '</form>';
		$tone   = 'valid' === $row->status() ? 'success' : ( 'revoked' === $row->status() ? 'destructive' : 'warning' );
		$status = Ui::kit_badge( $row->status_label(), $tone . ' sm' ) ?? '<span class="rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--' . esc_attr( $tone ) . '">' . esc_html( $row->status_label() ) . '</span>';
		$code   = '<a href="' . esc_url( Services::certificate_renderer()->print_url( $row ) ) . '"><code>' . esc_html( CertificateCode::display( $row->code ) ) . '</code></a>';
		$course = isset( $this->labels['courses'][ $row->course_id ] ) ? esc_html( $this->labels['courses'][ $row->course_id ]['title'] ) : '<span class="rooster-lms-muted">—</span>';
		if ( $events ) {
			return sprintf(
				'<tr data-certificate="%1$d" data-status="%2$s" data-kind="%3$d"><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td><td>%11$s</td></tr>',
				(int) $row->id,
				esc_attr( $row->status() ),
				$row->kind->value,
				$code,
				esc_html( $this->labels['names'][ $row->user_id ] ?? '' ),
				$this->event_html( $row ),
				esc_html( $this->dates_text( $row ) ),
				$course,
				esc_html( Format::date( $row->issued_at ) ),
				$status,
				$form
			);
		}
		return sprintf(
			'<tr data-certificate="%1$d" data-status="%2$s"><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td></tr>',
			(int) $row->id,
			esc_attr( $row->status() ),
			$code,
			esc_html( $this->labels['names'][ $row->user_id ] ?? '' ),
			esc_html( $this->labels['courses'][ $row->course_id ]['title'] ?? '' ),
			esc_html( number_format_i18n( $row->cycle ) ),
			esc_html( Format::date( $row->issued_at ) ),
			esc_html( null === $row->expires_at ? '—' : Format::date( $row->expires_at ) ),
			$status,
			$form
		);
	}

	private function event_html( Certificate $c ): string {
		$source = $this->labels['sources'][ $c->id ] ?? null;
		if ( null === $source ) {
			return '<span class="rooster-lms-muted">' . esc_html__( 'Event no longer exists', 'rooster-lms' ) . '</span>';
		}
		$session = $source['session'];
		$title   = (string) ( $this->labels['titles'][ $session->id ] ?? \RoosterLMS\Live\SessionRepository::fallback_title() );
		$html    = current_user_can( Visibility::SCREEN_CAP ) // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course writers' capability (Live\Visibility).
			? '<a href="' . esc_url( LivePage::edit_url( $session->id ) ) . '">' . esc_html( $title ) . '</a>'
			: esc_html( $title );
		$badge   = CertificateKind::SERIES === $c->kind ? _x( 'Series', 'certificate of attendance', 'rooster-lms' ) : _x( 'One date', 'certificate of attendance', 'rooster-lms' );
		return $html . ' ' . ( Ui::kit_badge( $badge, 'secondary sm' ) ?? '<span class="rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--outline">' . esc_html( $badge ) . '</span>' );
	}

	private function dates_text( Certificate $c ): string {
		$source = $this->labels['sources'][ $c->id ] ?? null;
		if ( null === $source ) {
			return Format::date( $c->issued_at );
		}
		$session = $source['session'];
		if ( CertificateKind::OCCURRENCE === $c->kind && null !== $source['occurrence'] ) {
			return LiveMarkup::when( $session, new \DateTimeImmutable( $source['occurrence']->starts_at, new \DateTimeZone( 'UTC' ) ) );
		}
		$zone = new \DateTimeZone( Schedule::is_zone( $session->timezone ) ? $session->timezone : 'UTC' );
		$day  = static function ( ?string $utc ) use ( $zone ): string {
			$ts = null === $utc || '' === $utc ? false : strtotime( $utc . ' UTC' );
			/* translators: PHP date format of a live session's day in another year, e.g. "Tue 14 Oct 2025". */
			return false === $ts ? '' : (string) wp_date( __( 'D j M Y', 'rooster-lms' ), $ts, $zone );
		};
		$first = $day( $session->starts_at );
		$last  = $day( $c->issued_at );
		if ( '' === $first || $first === $last ) {
			return '' === $last ? $first : $last;
		}
		/* translators: 1: the first date of a series, 2: the last date attended. */
		return sprintf( __( '%1$s – %2$s', 'rooster-lms' ), $first, $last );
	}
}
