<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\CourseLearners\CourseLearnersPage;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Enrolment\EnrolRequests;
use RoosterLMS\Enrolment\RequestStatus;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\OrgRepository;
use RoosterLMS\UI\BulkAction;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class EnrolRequestsTable extends AdminTable {

	public const ID = 'admin.enrol_requests';

	public const APPROVE = 'approve';
	public const REJECT  = 'reject';

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return CourseLearnersPage::SLUG;
	}

	public function course(): int {
		return $this->ctx( 'course' );
	}

	protected function page_args(): array {
		return array(
			'course'                     => $this->course(),
			CourseLearnersPage::VIEW_ARG => CourseLearnersPage::REQUESTS_VIEW,
		);
	}

	public function columns(): array {
		return array(
			new Column( 'learner', __( 'Learner', 'rooster-lms' ), true, 'start', false ),
			new Column( 'org', __( 'Organisation', 'rooster-lms' ) ),
			new Column( 'note', __( 'Note from the learner', 'rooster-lms' ) ),
			new Column( 'asked', __( 'Asked on', 'rooster-lms' ), true ),
			new Column( 'status', __( 'Status', 'rooster-lms' ) ),
			new Column( 'decision', __( 'Decision', 'rooster-lms' ) ),
		);
	}

	public function filters(): array {
		$options = array( '' => __( 'Any status', 'rooster-lms' ) );
		foreach ( RequestStatus::cases() as $status ) {
			$options[ $status->slug() ] = $status->label();
		}
		return array( new Filter( 'status', __( 'Status', 'rooster-lms' ), $options, Filter::MULTI ) );
	}

	public function search_label(): string {
		return __( 'Search learners', 'rooster-lms' );
	}

	public function default_order(): array {
		return array( 'asked', 'desc' );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Requests to join the course', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? __( 'No requests match these filters.', 'rooster-lms' ) : __( 'No requests yet. When the course\'s enrolment is on approval, learners ask to join from the course page and their requests wait here.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-enrol-requests-table';
	}

	public function bulk(): array {
		if ( ! self::decides( $this->course() ) ) {
			return array();
		}
		return array(
			new BulkAction( self::APPROVE, __( 'Approve…', 'rooster-lms' ), 'primary' ),
			new BulkAction( self::REJECT, __( 'Reject…', 'rooster-lms' ), 'outline' ),
		);
	}

	public function bulk_fields(): array {
		return \RoosterLMS\Admin\Bulk::fields( CourseLearnersPage::PICK ) + array( 'course' => (string) $this->course() );
	}

	public static function decides( int $course_id ): bool {
		return EnrolRequests::can_decide(
			get_current_user_id(),
			array(
				'course_id' => $course_id,
				'org_id'    => 0,
			)
		);
	}

	public function can_view( int $user_id, array $context ): bool {
		return CourseLearnersPage::can_view( (int) ( $context['course'] ?? 0 ), $user_id );
	}

	private function from( TableQuery $q ): SqlPart {
		global $wpdb;
		$names    = OrgRepository::name_sql( Names::display_language() );
		$sql      = SqlPart::of( ' FROM %i r LEFT JOIN %i u ON u.ID = r.user_id LEFT JOIN %i pe ON pe.user_id = r.user_id LEFT JOIN %i o ON o.id = r.org_id ', EnrolRequests::table(), $wpdb->users, Db::table( 'people' ), Db::table( 'orgs' ) )
			->add( $names['join'] )
			->add( SqlPart::of( ' WHERE r.course_id = %d', $this->course() ) );
		$statuses = array();
		foreach ( $q->values( 'status' ) as $slug ) {
			$status = RequestStatus::from_slug( (string) $slug );
			if ( null !== $status ) {
				$statuses[] = $status->value;
			}
		}
		if ( array() !== $statuses ) {
			$sql = $sql->add( ' AND r.status IN (' )->add( SqlPart::in_list( $statuses ) )->add( ')' );
		}
		if ( '' !== $q->search ) {
			$sql = $sql->add( SqlPart::of( ' AND ( pe.name_key LIKE %s OR u.user_email LIKE %s )', '% ' . $wpdb->esc_like( Fold::fold( $q->search ) ) . '%', '%' . $wpdb->esc_like( $q->search ) . '%' ) );
		}
		return $sql;
	}

	public function page( TableQuery $q ): TablePage {
		if ( $this->course() <= 0 ) {
			return new TablePage( array(), 0 );
		}
		$names = OrgRepository::name_sql( Names::display_language() );
		$from  = $this->from( $q );
		$dir   = 'asc' === $q->order ? 'ASC' : 'DESC';
		$order = 'learner' === $q->orderby
			? "r.status = 1 DESC, COALESCE(u.display_name, '') = '', COALESCE(u.display_name, '') " . $dir . ', r.id ' . $dir
			: 'r.status = 1 DESC, r.requested_at ' . $dir . ', r.id ' . $dir;
		$rows  = Db::rows( SqlPart::of( 'SELECT r.*, u.display_name, u.user_email, ' . $names['label'] . ' AS org_name' )->add( $from )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$total = $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*)' )->add( $from ) ) );
		\RoosterLMS\UI\Avatar::prime( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) );
		$deciders = array_values( array_unique( array_filter( array_map( static fn( array $r ): int => (int) $r['decided_by'], $rows ) ) ) );
		if ( array() !== $deciders ) {
			cache_users( $deciders );
		}
		return new TablePage( $rows, $total );
	}

	public static function name_of( array $row ): string {
		/* translators: %d: user ID. */
		return null !== ( $row['display_name'] ?? null ) && '' !== (string) $row['display_name'] ? (string) $row['display_name'] : sprintf( __( 'Deleted user #%d', 'rooster-lms' ), (int) $row['user_id'] );
	}

	public static function status_html( array $row ): string {
		$status = RequestStatus::tryFrom( (int) $row['status'] ) ?? RequestStatus::PENDING;
		return Ui::badge( $status->label(), $status->tone() . ' sm' );
	}

	public static function decision_html( array $row ): string {
		if ( null === ( $row['decided_at'] ?? null ) ) {
			return '<span class="rooster-lms-muted">—</span>';
		}
		if ( RequestStatus::CLOSED->value === (int) $row['status'] ) {
			return esc_html( Format::date( (string) $row['decided_at'] ) );
		}
		$by   = (int) $row['decided_by'];
		$user = $by > 0 ? get_userdata( $by ) : false;
		$who  = RequestStatus::WITHDRAWN->value === (int) $row['status'] ? __( 'the learner', 'rooster-lms' ) : ( $user instanceof \WP_User ? (string) $user->display_name : __( 'staff', 'rooster-lms' ) );
		/* translators: 1: date, 2: who decided. */
		$html = esc_html( sprintf( __( '%1$s, by %2$s', 'rooster-lms' ), Format::date( (string) $row['decided_at'] ), $who ) );
		if ( '' !== (string) $row['decision_note'] ) {
			$html .= '<br /><span class="rooster-lms-muted">' . esc_html( wp_html_excerpt( (string) $row['decision_note'], 200, '…' ) ) . '</span>';
		}
		return $html;
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$id      = (int) $row['id'];
		$name    = self::name_of( $row );
		$email   = (string) ( $row['user_email'] ?? '' );
		$pending = RequestStatus::PENDING->value === (int) $row['status'];
		$decide  = $pending && EnrolRequests::can_decide( get_current_user_id(), $row );
		$bulk    = self::decides( $this->course() );
		$actions = array();
		if ( $decide ) {
			$actions[] = RowActions::link( __( 'Approve…', 'rooster-lms' ), CourseLearnersPage::decide_url( $this->course(), self::APPROVE, array( $id ) ), false, 'approve' );
			$actions[] = RowActions::link( __( 'Reject…', 'rooster-lms' ), CourseLearnersPage::decide_url( $this->course(), self::REJECT, array( $id ) ), false, 'reject' );
		}
		$avatar  = (int) $row['user_id'] > 0 ? \RoosterLMS\UI\Avatar::html( (int) $row['user_id'], 32, 'rooster-lms-course-learners__avatar' ) : '';
		$learner = '<div class="rooster-lms-course-learners__who">' . $avatar . '<div><strong>' . esc_html( $name ) . '</strong>'
			. ( '' !== $email ? '<br /><span class="rooster-lms-muted">' . esc_html( $email ) . '</span>' : '' )
			. RowActions::html( $actions ) . '</div></div>';
		$org     = (int) $row['org_id'];
		$check   = '';
		if ( $bulk ) {
			/* translators: %s: learner name. */
			$check = $decide ? DataTable::check_cell( $id, sprintf( __( 'Select %s', 'rooster-lms' ), $name ) ) : '<td class="rooster-lms-table__check"></td>';
		}
		return sprintf(
			'<tr data-request="%1$d" data-status="%2$s">%3$s<td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td></tr>',
			$id,
			esc_attr( ( RequestStatus::tryFrom( (int) $row['status'] ) ?? RequestStatus::PENDING )->slug() ),
			$check,
			$learner,
			0 === $org ? esc_html__( 'Site', 'rooster-lms' ) : esc_html( (string) ( $row['org_name'] ?? '#' . $org ) ),
			'' !== (string) $row['note'] ? esc_html( wp_html_excerpt( (string) $row['note'], 300, '…' ) ) : '<span class="rooster-lms-muted">—</span>',
			esc_html( Format::date( (string) $row['requested_at'] ) ),
			self::status_html( $row ),
			self::decision_html( $row )
		);
	}
}
