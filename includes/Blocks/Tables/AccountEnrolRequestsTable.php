<?php

namespace RoosterLMS\Blocks\Tables;

use RoosterLMS\Account\AccountMode;
use RoosterLMS\Account\AccountUrls;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\Request as AdminRequest;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolRequests;
use RoosterLMS\Enrolment\RequestStatus;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\OrgRepository;
use RoosterLMS\UI\BulkAction;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\TableDefinition;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\TableSource;

defined( 'ABSPATH' ) || exit;

final class AccountEnrolRequestsTable extends TableDefinition implements TableSource {

	public const ID = 'account.enrol_requests';

	public const VIEW = 'requests';

	public const PICK   = 'rooster_lms_account_requests_pick';
	public const DECIDE = 'rooster_lms_account_requests_decide';

	public const DECIDE_ARG = 'rl_decide';
	public const IDS_ARG    = 'rl_ids';

	private array $titles = array();

	public static function register(): void {
		add_action( 'admin_post_' . self::PICK, array( self::class, 'pick' ) );
		add_action( 'admin_post_' . self::DECIDE, array( self::class, 'decide' ) );
	}

	public function id(): string {
		return self::ID;
	}

	public static function url( array $args = array() ): string {
		return AccountUrls::url( 'students', AccountMode::STAFF->value, array( 'rl_view' => self::VIEW ) + $args );
	}

	public static function decide_url( string $op, array $ids ): string {
		return self::url(
			array(
				self::DECIDE_ARG => 'reject' === $op ? 'reject' : 'approve',
				self::IDS_ARG    => implode( ',', array_map( 'intval', $ids ) ),
			)
		);
	}

	public function columns(): array {
		return array(
			new Column( 'learner', __( 'Learner', 'rooster-lms' ), true, 'start', false ),
			new Column( 'course', __( 'Course', 'rooster-lms' ) ),
			new Column( 'org', __( 'Organisation', 'rooster-lms' ) ),
			new Column( 'note', __( 'Note from the learner', 'rooster-lms' ) ),
			new Column( 'asked', __( 'Asked on', 'rooster-lms' ), true ),
		);
	}

	public function default_order(): array {
		return array( 'asked', 'desc' );
	}

	public function arg_prefix(): string {
		return 'rl_';
	}

	public function mode(): string {
		return 'none';
	}

	public function search_label(): string {
		return __( 'Search learners', 'rooster-lms' );
	}

	public function caption(): string {
		return __( 'Requests to join waiting for your decision', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? __( 'No requests match this search.', 'rooster-lms' ) : __( 'No requests are waiting for your decision.', 'rooster-lms' );
	}

	public function bulk(): array {
		return array(
			new BulkAction( 'approve', __( 'Approve…', 'rooster-lms' ), 'primary' ),
			new BulkAction( 'reject', __( 'Reject…', 'rooster-lms' ), 'outline' ),
		);
	}

	public function bulk_fields(): array {
		return Bulk::fields( self::PICK );
	}

	public function source(): TableSource {
		return $this;
	}

	public function can_view( int $user_id, array $context ): bool {
		unset( $context );
		return $user_id > 0 && get_current_user_id() === $user_id;
	}

	private function from( TableQuery $q ): SqlPart {
		global $wpdb;
		$names = OrgRepository::name_sql( Names::display_language() );
		$sql   = SqlPart::of( ' FROM %i r LEFT JOIN %i u ON u.ID = r.user_id LEFT JOIN %i pe ON pe.user_id = r.user_id LEFT JOIN %i o ON o.id = r.org_id ', EnrolRequests::table(), $wpdb->users, Db::table( 'people' ), Db::table( 'orgs' ) )
			->add( $names['join'] )
			->add( SqlPart::of( ' WHERE r.status = %d', RequestStatus::PENDING->value ) )
			->add( EnrolRequests::scope_sql( get_current_user_id() ) ?? '' );
		if ( '' !== $q->search ) {
			$sql = $sql->add( SqlPart::of( ' AND ( pe.name_key LIKE %s OR u.user_email LIKE %s )', '% ' . $wpdb->esc_like( Fold::fold( $q->search ) ) . '%', '%' . $wpdb->esc_like( $q->search ) . '%' ) );
		}
		return $sql;
	}

	public function page( TableQuery $q ): TablePage {
		$names = OrgRepository::name_sql( Names::display_language() );
		$from  = $this->from( $q );
		$dir   = 'asc' === $q->order ? 'ASC' : 'DESC';
		$order = 'learner' === $q->orderby ? "COALESCE(u.display_name, '') " . $dir . ', r.id ' . $dir : 'r.requested_at ' . $dir . ', r.id ' . $dir;
		$rows  = Db::rows( SqlPart::of( 'SELECT r.*, u.display_name, u.user_email, ' . $names['label'] . ' AS org_name' )->add( $from )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$total = 1 === $q->page && count( $rows ) < $q->per_page ? count( $rows ) : (int) Db::value( SqlPart::of( 'SELECT COUNT(*)' )->add( $from ) );
		$ids   = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) ) );
		foreach ( array() === $ids ? array() : Services::posts()->titles( ObjectType::COURSE, $ids, Switcher::current() ) as $course_id => $title ) {
			$this->titles[ (int) $course_id ] = trim( wp_strip_all_tags( (string) ( $title['title'] ?? '' ) ) );
		}
		return new TablePage( $rows, $total );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$id = (int) $row['id'];
		/* translators: %d: user ID. */
		$name  = null !== $row['display_name'] && '' !== (string) $row['display_name'] ? (string) $row['display_name'] : sprintf( __( 'Deleted user #%d', 'rooster-lms' ), (int) $row['user_id'] );
		$email = (string) ( $row['user_email'] ?? '' );
		$links = '<span class="rooster-lms-table__row-links"><a href="' . esc_url( self::decide_url( 'approve', array( $id ) ) ) . '">' . esc_html__( 'Approve…', 'rooster-lms' ) . '</a> · <a href="' . esc_url( self::decide_url( 'reject', array( $id ) ) ) . '">' . esc_html__( 'Reject…', 'rooster-lms' ) . '</a></span>';
		if ( EnrolRequests::org_gone( get_current_user_id(), $row ) ) {
			$links = '<span class="rooster-lms-muted">' . esc_html( EnrolRequests::org_gone_text( 1 ) ) . '</span>';
		}
		$org   = (int) $row['org_id'];
		return sprintf(
			'<tr data-request="%1$d">%2$s<td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td></tr>',
			$id,
			/* translators: %s: learner name. */
			DataTable::check_cell( $id, sprintf( __( 'Select %s', 'rooster-lms' ), $name ) ),
			'<strong>' . esc_html( $name ) . '</strong>' . ( '' !== $email ? '<br /><span class="rooster-lms-muted">' . esc_html( $email ) . '</span>' : '' ) . '<br />' . $links,
			esc_html( $this->titles[ (int) $row['course_id'] ] ?? '#' . (int) $row['course_id'] ),
			0 === $org ? esc_html__( 'Site', 'rooster-lms' ) : esc_html( (string) ( $row['org_name'] ?? '#' . $org ) ),
			'' !== (string) $row['note'] ? esc_html( wp_html_excerpt( (string) $row['note'], 300, '…' ) ) : '<span class="rooster-lms-muted">—</span>',
			esc_html( Format::date( (string) $row['requested_at'] ) )
		);
	}

	public static function decidable( array $ids ): array {
		$user = get_current_user_id();
		return array_filter(
			EnrolRequests::get_many( array_slice( $ids, 0, EnrolRequests::MAX ) ),
			static fn( array $row ): bool => RequestStatus::PENDING->value === (int) $row['status'] && EnrolRequests::can_decide( $user, $row )
		);
	}

	public static function decide_html( string $op, array $ids ): string {
		$rows = self::decidable( $ids );
		$back = '<p><a class="rooster-lms-button rooster-lms-button--outline wp-element-button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Back to the requests', 'rooster-lms' ) . '</a></p>';
		$user = get_current_user_id();
		$gone = count( array_filter( EnrolRequests::get_many( array_slice( $ids, 0, EnrolRequests::MAX ) ), static fn( array $row ): bool => EnrolRequests::org_gone( $user, $row ) ) );
		$said = $gone > 0 ? Markup::notice( EnrolRequests::org_gone_text( $gone ), 'warning' ) : '';
		if ( array() === $rows ) {
			return ( '' !== $said ? $said : Markup::notice( __( 'None of the chosen requests is waiting any more, or you may not decide them.', 'rooster-lms' ), 'warning' ) ) . $back;
		}
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::UI_FORM );
		$approve = 'reject' !== $op;
		$n       = count( $rows );
		$title   = $approve
			/* translators: %s: number of requests. */
			? sprintf( _n( 'Approve %s request', 'Approve %s requests', $n, 'rooster-lms' ), Format::number( $n ) )
			/* translators: %s: number of requests. */
			: sprintf( _n( 'Reject %s request', 'Reject %s requests', $n, 'rooster-lms' ), Format::number( $n ) );
		$titles = Services::posts()->titles( ObjectType::COURSE, array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) ) ), Switcher::current() );
		cache_users( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) );
		$list = '';
		foreach ( $rows as $row ) {
			$user = get_userdata( (int) $row['user_id'] );
			/* translators: %d: user ID. */
			$name   = $user instanceof \WP_User ? (string) $user->display_name : sprintf( __( 'Deleted user #%d', 'rooster-lms' ), (int) $row['user_id'] );
			$course = trim( wp_strip_all_tags( (string) ( $titles[ (int) $row['course_id'] ]['title'] ?? '' ) ) );
			$list  .= '<li><strong>' . esc_html( $name ) . '</strong> · ' . esc_html( $course ) . ( '' !== (string) $row['note'] ? '<br />' . esc_html( wp_html_excerpt( (string) $row['note'], 200, '…' ) ) : '' ) . '</li>';
		}
		$help = $approve
			? __( 'Each learner is enrolled in the course and gets an e-mail with your note.', 'rooster-lms' )
			: __( 'Each learner gets an e-mail saying the request could not be accepted, with your note; they may ask again.', 'rooster-lms' );
		$full = '';
		foreach ( $approve ? EnrolRequests::capacity_warnings( $rows ) : array() as $course_id => $text ) {
			$name = trim( wp_strip_all_tags( (string) ( $titles[ $course_id ]['title'] ?? '' ) ) );
			/* translators: 1: course title, 2: what approving does to its capacity. */
			$full .= Markup::notice( '' !== $name ? sprintf( __( '%1$s: %2$s', 'rooster-lms' ), $name, $text ) : $text, 'warning' );
		}
		return '<form class="rooster-lms-account-page__form rooster-lms-enrol-decide" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<h2 class="rooster-lms-account-page__subtitle">' . esc_html( $title ) . '</h2>'
			. $said . $full
			. '<input type="hidden" name="action" value="' . esc_attr( self::DECIDE ) . '" />'
			. '<input type="hidden" name="op" value="' . esc_attr( $approve ? 'approve' : 'reject' ) . '" />'
			. '<input type="hidden" name="ids" value="' . esc_attr( implode( ',', array_keys( $rows ) ) ) . '" />'
			. wp_nonce_field( \RoosterLMS\Admin\AdminPost::nonce_action( self::DECIDE ), '_wpnonce', false, false )
			. '<ul class="rooster-lms-enrol-decide__list">' . $list . '</ul>'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-decision-note">' . esc_html__( 'Note to the learners (optional)', 'rooster-lms' ) . '</label>'
			. '<textarea class="rooster-lms-textarea" id="rooster-lms-decision-note" name="note" rows="3" maxlength="' . esc_attr( (string) EnrolRequests::NOTE_MAX ) . '" aria-describedby="rooster-lms-decision-note-help"></textarea>'
			. '<span class="rooster-lms-field__help" id="rooster-lms-decision-note-help">' . esc_html( $help ) . '</span></p>'
			. '<p><button type="submit" class="rooster-lms-button wp-element-button">' . esc_html( $title ) . '</button> '
			. '<a class="rooster-lms-button rooster-lms-button--outline wp-element-button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Cancel', 'rooster-lms' ) . '</a></p></form>';
	}

	public static function pick(): void {
		$read = Bulk::read( self::PICK, 'read', EnrolRequests::MAX );
		wp_safe_redirect( self::decide_url( 'reject' === $read['op'] ? 'reject' : 'approve', $read['ids'] ) );
		exit;
	}

	public static function decide(): void {
		if ( get_current_user_id() <= 0 ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		AdminRequest::check_referer( \RoosterLMS\Admin\AdminPost::nonce_action( self::DECIDE ) );
		$rows   = self::decidable( AdminRequest::posted_id_list( 'ids' ) );
		$to     = 'reject' === AdminRequest::posted_key( 'op' ) ? RequestStatus::REJECTED : RequestStatus::APPROVED;
		$counts = array() === $rows ? array( 0, 0, 0 ) : EnrolRequests::decide( array_keys( $rows ), $to, get_current_user_id(), AdminRequest::posted_textarea( 'note', EnrolRequests::NOTE_MAX ) );
		$said   = ( RequestStatus::REJECTED === $to ? 'rejected-' : 'approved-' ) . (int) $counts[0];
		wp_safe_redirect( self::url( array( \RoosterLMS\Learn\LessonNav::SAID => $said ) ) );
		exit;
	}

	public static function said_html( string $said ): string {
		if ( 1 !== preg_match( '/^(approved|rejected)-(\d+)$/', $said, $m ) ) {
			return '';
		}
		$n    = (int) $m[2];
		$text = 'approved' === $m[1]
			/* translators: %s: number of requests. */
			? sprintf( _n( '%s request approved: the learner is enrolled and told by e-mail.', '%s requests approved: the learners are enrolled and told by e-mail.', $n, 'rooster-lms' ), Format::number( $n ) )
			/* translators: %s: number of requests. */
			: sprintf( _n( '%s request rejected: the learner is told by e-mail.', '%s requests rejected: the learners are told by e-mail.', $n, 'rooster-lms' ), Format::number( $n ) );
		return Markup::notice( $text, $n > 0 ? 'success' : 'warning' );
	}
}
