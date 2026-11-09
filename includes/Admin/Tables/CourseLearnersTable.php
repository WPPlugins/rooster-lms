<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\CourseLearners\CourseLearnersPage;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Certificates\CertificateKind;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\OrgRepository;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\UI\BulkAction;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\ExportLink;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class CourseLearnersTable extends AdminTable {

	public const ID = 'admin.course_learners';

	public const REMOVE = 'remove';

	private const ORG_CHOICES = 200;

	private array $orgs = array();

	private ?array $org_options = null;

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return CourseLearnersPage::SLUG;
	}

	public function course(): int {
		return $this->ctx( 'course' );
	}

	public function former(): bool {
		return $this->ctx( 'former' ) > 0;
	}

	protected function page_args(): array {
		return array( 'course' => $this->course() ) + ( $this->former() ? array( CourseLearnersPage::VIEW_ARG => 'former' ) : array() );
	}

	public function columns(): array {
		$out = array(
			new Column( 'learner', __( 'Learner', 'rooster-lms' ), true, 'start', false ),
			new Column( 'orgs', __( 'Organisations', 'rooster-lms' ) ),
			new Column( 'enrolled', __( 'Enrolled', 'rooster-lms' ), true ),
			new Column( 'activity', __( 'Last activity', 'rooster-lms' ), true ),
			new Column( 'progress', __( 'Progress', 'rooster-lms' ), true, 'end' ),
			new Column( 'status', __( 'Status', 'rooster-lms' ) ),
			new Column( 'certificate', __( 'Certificate', 'rooster-lms' ) ),
		);
		return $out;
	}

	public function filters(): array {
		return array(
			new Filter(
				'status',
				__( 'Status', 'rooster-lms' ),
				array(
					''            => __( 'Any status', 'rooster-lms' ),
					'not_started' => ProgressStatus::NOT_STARTED->label(),
					'in_progress' => ProgressStatus::IN_PROGRESS->label(),
					'completed'   => ProgressStatus::COMPLETED->label(),
				),
				Filter::MULTI
			),
			new Filter( 'org', __( 'Organisation', 'rooster-lms' ), array( '' => __( 'All organisations', 'rooster-lms' ) ) + $this->org_options(), Filter::MULTI ),
		);
	}

	public function local_filters(): array {
		return array( 'status' => array() );
	}

	public function filter_values( mixed $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}
		$status = ProgressStatus::tryFrom( (int) ( $row['status'] ?? 0 ) );
		return array( 'status' => null === $status ? array() : array( $status->slug() ) );
	}

	public function local_sorts(): array {
		return array(
			'learner'  => array(
				'type' => 'text',
				'tie'  => 'dir',
			),
			'enrolled' => array(
				'type' => 'date',
				'tie'  => 'dir',
			),
			'activity' => array(
				'type' => 'date',
				'tie'  => 'dir',
			),
			'progress' => array(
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
			'_id'      => (int) $row['id'],
			'learner'  => (string) ( $row['display_name'] ?? '' ),
			'enrolled' => (string) $row['enrolled_at'],
			'activity' => (string) ( $row['last_activity_at'] ?? '' ),
			'progress' => (int) ( $row['percent'] ?? 0 ),
		);
	}

	private function org_options(): array {
		if ( null === $this->org_options ) {
			global $wpdb;
			$this->org_options = array();
			if ( $this->course() > 0 ) {
				$names = OrgRepository::name_sql( Names::display_language() );
				$rows = Db::rows(
					SqlPart::of( 'SELECT DISTINCT g.org_id, ' . $names['label'] . ' AS name' )->add( SqlPart::of( ' FROM %i g LEFT JOIN %i o ON o.id = g.org_id ', Db::table( 'grants' ), Db::table( 'orgs' ) ) )->add( $names['join'] )->add( SqlPart::of( ' WHERE g.course_id = %d', $this->course() ) )->add( ( $this->former() ? '' : ' AND g.revoked_at IS NULL' ) )->add( SqlPart::of( ' ORDER BY g.org_id = 0 DESC, name LIMIT %d', self::ORG_CHOICES ) )
				);
				foreach ( $rows as $row ) {
					$id                                = (int) $row['org_id'];
					$this->org_options[ (string) $id ] = 0 === $id ? __( 'Site (no organisation)', 'rooster-lms' ) : (string) ( $row['name'] ?? '#' . $id );
				}
			}
		}
		return $this->org_options;
	}

	public function search_label(): string {
		return __( 'Search learners', 'rooster-lms' );
	}

	public function default_order(): array {
		return array( 'enrolled', 'desc' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return $this->former() ? __( 'Former learners of the course', 'rooster-lms' ) : __( 'Learners of the course', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return __( 'No learners match these filters.', 'rooster-lms' );
		}
		return $this->former() ? __( 'No former learners: nobody has left this course yet.', 'rooster-lms' ) : __( 'This course has no learners yet. Add learners or import a list.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-course-learners-table';
	}

	public function exports(): array {
		if ( $this->course() <= 0 ) {
			return array();
		}
		return array(
			new ExportLink( 'xlsx', __( 'Export to Excel', 'rooster-lms' ), ExportLink::URL, CourseLearnersPage::export_url( $this->course(), 'xlsx', $this->former() ) ),
			new ExportLink( 'csv', __( 'Export to CSV', 'rooster-lms' ), ExportLink::URL, CourseLearnersPage::export_url( $this->course(), 'csv', $this->former() ) ),
		);
	}

	public function bulk(): array {
		if ( $this->former() || ! CourseLearnersPage::can_manage( get_current_user_id() ) ) {
			return array();
		}
		return array( new BulkAction( self::REMOVE, __( 'Remove from the course', 'rooster-lms' ), 'destructive', __( 'Remove the selected learners from this course? Their access ends; their progress and certificates are kept, and they appear under Former learners.', 'rooster-lms' ) ) );
	}

	public function bulk_fields(): array {
		return \RoosterLMS\Admin\Bulk::fields( CourseLearnersPage::BULK ) + array( 'course' => (string) $this->course() );
	}

	public function can_view( int $user_id, array $context ): bool {
		return CourseLearnersPage::can_view( (int) ( $context['course'] ?? 0 ), $user_id );
	}

	public function where( TableQuery $q ): SqlPart {
		global $wpdb;
		if ( $this->former() ) {
			$sql = SqlPart::of( ' AND e.status IN (%d, %d)', EnrolmentStatus::ENDED->value, EnrolmentStatus::EXPIRED->value );
		} else {
			$sql = SqlPart::of( ' AND e.status = %d', EnrolmentStatus::ACTIVE->value )->add( self::counted_sql() );
		}
		$statuses = array();
		foreach ( $q->values( 'status' ) as $slug ) {
			$status = ProgressStatus::from_slug( $slug );
			if ( null !== $status ) {
				$statuses[ $status->value ] = $status->value;
			}
		}
		if ( array() !== $statuses ) {
			$sql = $sql->add( SqlPart::of( ' AND COALESCE(p.status, 0) IN (' )->add( SqlPart::in_list( $statuses ) )->add( ')' ) );
		}
		$ids  = $q->ints( 'org' );
		$none = in_array( '0', $q->values( 'org' ), true );
		if ( array() !== $ids || $none ) {
			$sql = $sql->add( SqlPart::of( ' AND EXISTS ( SELECT 1 FROM %i g WHERE g.user_id = e.user_id AND g.course_id = e.course_id', Db::table( 'grants' ) )->add( SqlPart::or_none( 'g.org_id', array() !== $ids ? SqlPart::and_in( 'g.org_id', $ids ) : null, $none ) )->add( ( $this->former() ? '' : ' AND g.revoked_at IS NULL' ) . ' )' ) );
		}
		if ( '' !== $q->search ) {
			$sql = $sql->add( SqlPart::of( ' AND ( pe.name_key LIKE %s OR u.user_email LIKE %s )', '% ' . $wpdb->esc_like( Fold::fold( $q->search ) ) . '%', '%' . $wpdb->esc_like( $q->search ) . '%' ) );
		}
		return $sql;
	}

	public static function counted_sql(): SqlPart {
		global $wpdb;
		return SqlPart::of(
			' AND ( NOT EXISTS ( SELECT 1 FROM %i ga WHERE ga.user_id = e.user_id AND ga.course_id = e.course_id AND ga.revoked_at IS NULL ) OR EXISTS ( SELECT 1 FROM %i gb WHERE gb.user_id = e.user_id AND gb.course_id = e.course_id AND gb.revoked_at IS NULL AND ( gb.sources & %d ) <> 0 ) )',
			Db::table( 'grants' ),
			Db::table( 'grants' ),
			0xFFFF & ~GrantSource::STAFF->value
		);
	}

	public function from(): SqlPart {
		global $wpdb;
		return SqlPart::of(
			' FROM %i e LEFT JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle LEFT JOIN %i u ON u.ID = e.user_id LEFT JOIN %i pe ON pe.user_id = e.user_id'
			. ' LEFT JOIN %i c ON c.user_id = e.user_id AND c.course_id = e.course_id AND c.cycle = e.cycle AND c.kind = %d AND c.source_id = 0 AND c.revoked_at IS NULL WHERE e.course_id = %d',
			Db::table( 'enrolments' ),
			Db::table( 'progress' ),
			$wpdb->users,
			Db::table( 'people' ),
			Db::table( 'certificates' ),
			CertificateKind::COURSE->value,
			$this->course()
		);
	}

	public function page( TableQuery $q ): TablePage {
		if ( $this->course() <= 0 ) {
			return new TablePage( array(), 0 );
		}
		global $wpdb;
		$from  = $this->from()->add( $this->where( $q ) );
		$dir   = 'asc' === $q->order ? 'ASC' : 'DESC';
		$order = match ( $q->orderby ) {
			'learner'  => "COALESCE(u.display_name, '') = '', COALESCE(u.display_name, '') " . $dir . ', e.id ' . $dir,
			'activity' => 'p.last_activity_at IS NULL, p.last_activity_at ' . $dir . ', e.id ' . $dir,
			'progress' => 'COALESCE(p.percent, 0) ' . $dir . ', e.id ' . $dir,
			default    => 'e.enrolled_at ' . $dir . ', e.id ' . $dir,
		};
		$rows  = Db::rows( SqlPart::of( 'SELECT e.id, e.user_id, e.status AS e_status, e.cycle, e.enrolled_at, e.ended_at, p.status, p.percent, p.items_done, p.items_total, p.completed_at, p.last_activity_at, u.display_name, u.user_email, c.code' )->add( $from )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$total = $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*)' )->add( $from ) ) );
		$this->load_orgs( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) );
		\RoosterLMS\UI\Avatar::prime( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) );
		return new TablePage( $rows, $total );
	}

	private function load_orgs( array $users ): void {
		$this->orgs = array();
		$users      = array_values( array_unique( array_filter( $users ) ) );
		if ( array() === $users ) {
			return;
		}
		global $wpdb;
		$names = OrgRepository::name_sql( Names::display_language() );
		$rows = Db::rows(
			SqlPart::of( 'SELECT DISTINCT g.user_id, g.org_id, ' . $names['label'] . ' AS name' )->add( SqlPart::of( ' FROM %i g LEFT JOIN %i o ON o.id = g.org_id ', Db::table( 'grants' ), Db::table( 'orgs' ) ) )->add( $names['join'] )->add( SqlPart::of( ' WHERE g.course_id = %d', $this->course() ) )->add( ( $this->former() ? '' : ' AND g.revoked_at IS NULL' ) )->add( SqlPart::of( ' AND g.user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') ORDER BY g.user_id, g.org_id', $users ) )
		);
		foreach ( $rows as $row ) {
			$org                                   = (int) $row['org_id'];
			$this->orgs[ (int) $row['user_id'] ][] = 0 === $org ? __( 'Site', 'rooster-lms' ) : (string) ( $row['name'] ?? '#' . $org );
		}
	}

	public function orgs(): array {
		return $this->orgs;
	}

	public static function status_of( array $row ): ProgressStatus {
		return ProgressStatus::tryFrom( (int) ( $row['status'] ?? 0 ) ) ?? ProgressStatus::NOT_STARTED;
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$user   = (int) $row['user_id'];
		$course = $this->course();
		/* translators: %d: user ID. */
		$name     = null !== $row['display_name'] && '' !== (string) $row['display_name'] ? (string) $row['display_name'] : sprintf( __( 'Deleted user #%d', 'rooster-lms' ), $user );
		$email    = (string) ( $row['user_email'] ?? '' );
		$progress = CourseLearnersPage::url(
			$course,
			array(
				'tab'     => 'learners',
				'learner' => $user,
			)
		);
		$manage   = CourseLearnersPage::can_manage( get_current_user_id() );
		$actions  = array( RowActions::link( __( 'Progress', 'rooster-lms' ), $progress, false, 'progress' ) );
		if ( $manage && ! $this->former() ) {
			$actions[] = RowActions::action(
				__( 'Remove from the course', 'rooster-lms' ),
				CourseLearnersPage::REMOVE,
				$user,
				array( 'course' => $course ),
				/* translators: %s: learner name. */
				sprintf( __( 'Remove %s from this course? Their access ends; their progress and certificates are kept.', 'rooster-lms' ), $name ),
				true
			);
		}
		$avatar  = $user > 0 ? \RoosterLMS\UI\Avatar::html( $user, 32, 'rooster-lms-course-learners__avatar' ) : '';
		$learner = '<div class="rooster-lms-course-learners__who">' . $avatar . '<div><a class="row-title" href="' . esc_url( $progress ) . '">' . esc_html( $name ) . '</a>'
			. ( '' !== $email ? '<br /><span class="rooster-lms-muted">' . esc_html( $email ) . '</span>' : '' )
			. RowActions::html( $actions ) . '</div></div>';
		$status  = self::status_of( $row );
		$tone    = match ( $status ) {
			ProgressStatus::COMPLETED => 'success',
			ProgressStatus::IN_PROGRESS => 'info',
			default => 'secondary',
		};
		$state = Ui::badge( $status->label(), $tone . ' sm' );
		if ( $this->former() ) {
			$ended  = EnrolmentStatus::tryFrom( (int) $row['e_status'] ) ?? EnrolmentStatus::ENDED;
			$state .= ' ' . Ui::badge( $ended->label(), 'warning sm' );
		}
		$code     = (string) ( $row['code'] ?? '' );
		$cert     = '' !== $code
			? '<a href="' . esc_url( home_url( user_trailingslashit( \RoosterLMS\Core\Settings::base( 'certificate_base' ) . '/' . $code ) ) ) . '">' . esc_html__( 'View', 'rooster-lms' ) . '</a>'
			: '<span class="rooster-lms-muted">—</span>';
		$orgs     = $this->orgs[ $user ] ?? array();
		$activity = Format::date( null === $row['last_activity_at'] ? null : (string) $row['last_activity_at'] );
		return sprintf(
			'<tr data-user="%1$d" data-status="%2$s" data-percent="%3$d">%4$s<td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td><td>%11$s</td></tr>',
			$user,
			esc_attr( $status->slug() ),
			(int) ( $row['percent'] ?? 0 ),
			$manage && ! $this->former() ? DataTable::check_cell( $user, sprintf( /* translators: %s: learner name. */ __( 'Select %s', 'rooster-lms' ), $name ) ) : '',
			$learner,
			array() === $orgs ? '<span class="rooster-lms-muted">—</span>' : esc_html( implode( ', ', $orgs ) ),
			esc_html( Format::date( (string) $row['enrolled_at'] ) ),
			'' !== $activity ? esc_html( $activity ) : '<span class="rooster-lms-muted">—</span>',
			Markup::bar( (int) ( $row['percent'] ?? 0 ) ),
			$state,
			$cert
		);
	}
}
