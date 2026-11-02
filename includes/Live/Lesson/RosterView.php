<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Data\SqlPart;
use RoosterLMS\I18n\Format;
use RoosterLMS\Admin\LivePage;
use RoosterLMS\Admin\RunView;
use RoosterLMS\Admin\Tables\StaticTable;
use RoosterLMS\Attendance\AttendanceStatus;
use RoosterLMS\Blocks\LiveData;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Blocks\Request as BlocksRequest;
use RoosterLMS\Certificates\AttendanceCertificateHandler;
use RoosterLMS\Certificates\CertificateCode;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Jobs\Run;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Output;
use RoosterLMS\UI\Pager;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class RosterView {

	public const SAVE = 'rooster_lms_live_attendance';

	public const CSV = 'rooster_lms_live_roster_csv';

	public const RULE = 'rooster_lms_live_attendance_rule';

	public const PER_PAGE = 50;

	public const FORM_ID = 'rooster-lms-live-roster-form';

	public static function roster( int $occurrence_id, string $base, bool $qr, ?string &$title = null ): string {
		$viewer = get_current_user_id();
		$roster = Roster::for_viewer( $occurrence_id, $viewer );
		if ( null === $roster ) {
			return '';
		}
		$s       = $roster['session'];
		$o       = $roster['occurrence'];
		$heading = null === $title;
		$title   = LiveData::titles( array( $s ) )[ $s->id ];
		$all     = 'all' === $roster['scope'];
		$html    = '<div class="rooster-lms rooster-lms-live-roster">' . ( $heading ? '<h2 class="rooster-lms-live-roster__title">' . esc_html( $title ) . '</h2>' : '' )
			. '<p class="rooster-lms-live-roster__when">' . esc_html( LiveMarkup::when( $s, $o->start() ) ) . '</p>';
		$counts  = array();
		foreach ( $roster['rows'] as $row ) {
			$key            = null === $row['status'] ? 'none' : $row['status']->slug();
			$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
		}
		$stats = '';
		foreach ( AttendanceStatus::cases() as $status ) {
			$stats .= Ui::stat( (string) ( $counts[ $status->slug() ] ?? 0 ), Roster::status_label( $status ), $status->slug() );
		}
		$stats .= Ui::stat( (string) ( $counts['none'] ?? 0 ), __( 'Not marked', 'rooster-lms' ), 'none' );
		$html  .= '<div class="rooster-lms-live-roster__stats' . ( Ui::kit_markup() ? ' rooster-admin-stats' : '' ) . '">' . $stats . '</div>';
		$tools  = Ui::button(
			__( 'Export CSV', 'rooster-lms' ),
			'outline',
			array(
				'href' => self::csv_url( $o->id ),
				'size' => 'sm',
			)
		);
		if ( $all ) {
			$tools .= ' ' . Ui::button(
				$qr ? __( 'Hide check-in QR', 'rooster-lms' ) : __( 'Show check-in QR', 'rooster-lms' ),
				'secondary',
				array(
					'href' => $qr ? remove_query_arg( 'qr', $base ) : add_query_arg( 'qr', 1, $base ),
					'size' => 'sm',
				)
			);
		}
		if ( ! $o->is_cancelled() && \RoosterLMS\Attendance\DoorAccess::may_scan( $s, $viewer ) ) {
			$tools .= ' ' . Ui::button(
				__( 'Door check-in', 'rooster-lms' ),
				'secondary',
				array(
					'href'  => \RoosterLMS\Attendance\DoorRoute::door_url( $o->id ),
					'size'  => 'sm',
					'class' => 'rooster-lms-live-roster__door',
				)
			);
		}
		if ( $all && $s->has_certificate() && $s->is_active() ) {
			$tools .= ' ' . Ui::button(
				__( 'Issue certificates of attendance', 'rooster-lms' ),
				'outline',
				array(
					'href'  => LivePage::issue_certificates_url( $o->id, 0 ),
					'size'  => 'sm',
					'class' => 'rooster-lms-live-roster__issue-certs',
				)
			);
		}
		$html .= '<p class="rooster-lms-live-roster__tools">' . $tools . '</p>';
		if ( $all && $s->has_certificate() ) {
			$html .= self::certificates_run_html( $s->id );
		}
		$extra = Output::capture(
			static function () use ( $o ): void {
				do_action( 'rooster_lms_live_roster_actions', $o->id );
			}
		);
		if ( '' !== trim( $extra ) ) {
			$html .= '<div class="rooster-lms-live-roster__actions">' . $extra . '</div>';
		}
		if ( $qr && $all ) {
			$html .= self::qr( $s, $o );
		}
		$rows = array();
		foreach ( $roster['rows'] as $row ) {
			$select = '<label class="screen-reader-text" for="rl-mark-' . esc_attr( (string) $row['user_id'] ) . '">' . esc_html( $row['name'] ) . '</label><select id="rl-mark-' . esc_attr( (string) $row['user_id'] ) . '" name="marks[' . esc_attr( (string) $row['user_id'] ) . ']"><option value="">' . esc_html__( '—', 'rooster-lms' ) . '</option>';
			foreach ( AttendanceStatus::cases() as $status ) {
				$select .= '<option value="' . esc_attr( $status->slug() ) . '"' . selected( null === $row['status'] ? 0 : $row['status']->value, $status->value, false ) . '>' . esc_html( Roster::status_label( $status ) ) . '</option>';
			}
			$select .= '</select>';
			$cert    = '';
			if ( $s->has_certificate() ) {
				$c    = $row['certificate'] ?? null;
				$cert = null === $c ? '<td class="rooster-lms-live-roster__cert"></td>' : '<td class="rooster-lms-live-roster__cert" data-certificate="' . esc_attr( (string) $c->id ) . '"><code>' . esc_html( CertificateCode::display( $c->code ) ) . '</code>'
					. ( 'revoked' === $c->status() ? ' ' . Ui::badge( __( 'Revoked', 'rooster-lms' ), 'destructive' ) : '' )
					. ( ! empty( $row['flag'] ) ? ' ' . Ui::badge( __( 'Mark changed after issue', 'rooster-lms' ), 'warning' ) : '' ) . '</td>';
			}
			$rows[]  = StaticTable::row_of(
				'<tr data-user="' . esc_attr( (string) $row['user_id'] ) . '"><td>' . esc_html( $row['name'] ) . '</td>'
				. ( $all ? '<td>' . esc_html( $row['email'] ) . '</td>' : '' )
				. '<td>' . $select . '</td><td>' . esc_html( null === $row['method'] ? '' : Roster::method_label( $row['method'] ) ) . '</td>'
				. '<td>' . esc_html( '' === $row['marked_at'] ? '' : Format::datetime( $row['marked_at'] ) ) . '</td>' . $cert . '</tr>',
				array(
					'name'        => $row['name'],
					'email'       => $row['email'],
					'status'      => null === $row['status'] ? 9 : $row['status']->value,
					'certificate' => isset( $row['certificate'] ) ? 1 : 0,
				)
			);
		}
		$columns = array( new Column( 'name', __( 'Learner', 'rooster-lms' ), true, 'start', false ) );
		if ( $all ) {
			$columns[] = new Column( 'email', __( 'E-mail', 'rooster-lms' ), true );
		}
		$columns[] = new Column( 'status', __( 'Attendance', 'rooster-lms' ), true );
		$columns[] = new Column( 'method', __( 'How', 'rooster-lms' ) );
		$columns[] = new Column( 'marked', __( 'Marked', 'rooster-lms' ) );
		if ( $s->has_certificate() ) {
			$columns[] = new Column( 'certificate', __( 'Certificate', 'rooster-lms' ), true );
		}
		$html     .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-live-roster__form"' . ( $heading ? '' : ' id="' . esc_attr( self::FORM_ID ) . '"' ) . '>'
			. '<input type="hidden" name="action" value="' . esc_attr( self::SAVE ) . '"><input type="hidden" name="occurrence" value="' . esc_attr( (string) $o->id ) . '">'
			. wp_nonce_field( self::SAVE, '_wpnonce', true, false );
		$html     .= DataTable::render(
			new StaticTable(
				'live.roster',
				$columns,
				$rows,
				array(
					'caption' => __( 'Roster', 'rooster-lms' ),
					'empty'   => __( 'No learners in this lesson yet.', 'rooster-lms' ),
					'base'    => $base,
				)
			)
		);
		$html     .= ( $heading ? '<p>' . Ui::button( __( 'Save attendance', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ) . '</p>' : '' ) . '</form></div>';
		return $html;
	}

	public static function occurrences( int $viewer, int $org_id = 0, int $limit = self::PER_PAGE, int $offset = 0 ): array {
		global $wpdb;
		$rows = Db::rows( SqlPart::of( 'SELECT o.* ' )->add( self::occurrences_from( $viewer, $org_id ) )->add( SqlPart::of( ' ORDER BY o.starts_at DESC, o.id DESC LIMIT %d OFFSET %d', max( 1, $limit ), max( 0, $offset ) ) ) );
		$out  = array();
		foreach ( $rows as $row ) {
			$o     = Occurrence::from_row( $row );
			$out[] = array(
				'occurrence' => $o,
				'session_id' => $o->session_id,
			);
		}
		return $out;
	}

	public static function occurrences_total( int $viewer, int $org_id = 0 ): int {
		return (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( self::occurrences_from( $viewer, $org_id ) ) );
	}

	private static function occurrences_from( int $viewer, int $org_id ): SqlPart {
		global $wpdb;
		$now   = \RoosterLMS\Live\PhaseService::now();
		$from  = $now->modify( '-60 days' )->format( 'Y-m-d H:i:s' );
		$to    = $now->modify( '+30 days' )->format( 'Y-m-d H:i:s' );
		$where = $org_id > 0
			? self::org_courses_sql( $org_id )
			: Services::live_visibility()->sql_for_editor( $viewer, 's' );
		$placement = 0 === $org_id && Services::live_visibility()->can_edit_standalone( $viewer ) ? SqlPart::of( '' ) : SqlPart::of( 's.placement <> %d AND ', Placement::STANDALONE->value );
		return SqlPart::of( 'FROM %i o JOIN %i s ON s.id = o.session_id WHERE s.state = %d AND ', Db::table( 'live_occurrences' ), Db::table( 'live_sessions' ), SessionState::ACTIVE->value )->add( $placement )->add( SqlPart::of( 'o.state = %d AND o.starts_at >= %s AND o.starts_at < %s AND ', Occurrence::SCHEDULED, $from, $to ) )->add( $where );
	}

	public static function org_courses_sql( int $org_id ): SqlPart {
		global $wpdb;
		return SqlPart::of( 's.course_id IN (SELECT DISTINCT e.course_id FROM %i e JOIN %i m ON m.user_id = e.user_id AND m.org_id = %d AND m.left_at IS NULL WHERE e.status = 1)', Db::table( 'enrolments' ), Db::table( 'org_members' ), $org_id );
	}

	public static function org_sessions_sql( int $org_id ): SqlPart {
		global $wpdb;
		return SqlPart::of( 's.placement <> %d AND ', Placement::STANDALONE->value )->add( self::org_courses_sql( $org_id ) );
	}

	public static function paged_list( int $viewer, int $org_id, callable $url, string $arg, string $base, string $empty_html = '' ): string {
		$page    = max( 1, min( 1000000, BlocksRequest::int( $arg ) ) );
		$entries = self::occurrences( $viewer, $org_id, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		$total   = 1 === $page && count( $entries ) < self::PER_PAGE ? count( $entries ) : self::occurrences_total( $viewer, $org_id );
		if ( array() === $entries && $total > 0 && Pager::clamp( $page, self::PER_PAGE, $total ) < $page ) {
			$page    = Pager::clamp( $page, self::PER_PAGE, $total );
			$entries = self::occurrences( $viewer, $org_id, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		}
		if ( array() === $entries && '' !== $empty_html ) {
			return $empty_html;
		}
		return self::list( $entries, $url ) . Pager::with_summary( $page, self::PER_PAGE, count( $entries ), $total, static fn( int $n ): string => add_query_arg( $arg, $n, $base ) );
	}

	public static function list( array $entries, callable $url ): string {
		if ( array() === $entries ) {
			return Ui::notice( __( 'No live lessons in the last 60 days or the next 30.', 'rooster-lms' ) );
		}
		$sessions = Services::live_session_repo()->get_many( array_values( array_unique( array_map( static fn( array $e ): int => $e['session_id'], $entries ) ) ) );
		$titles   = LiveData::titles( array_values( $sessions ) );
		$html     = '<ul class="rooster-lms-live-roster__list">';
		foreach ( $entries as $entry ) {
			$s = $sessions[ $entry['session_id'] ] ?? null;
			if ( null === $s ) {
				continue;
			}
			$html .= '<li><a href="' . esc_url( $url( $entry['occurrence']->id ) ) . '">' . esc_html( $titles[ $s->id ] ?? '' ) . '</a> <span class="rooster-lms-live-roster__date">' . esc_html( LiveMarkup::short_when( $s, $entry['occurrence']->start() ) ) . '</span></li>';
		}
		return $html . '</ul>';
	}

	public static function qr( \RoosterLMS\Live\Session $s, Occurrence $o ): string {
		$url = Links::checkin( $s, Services::attendance()->checkin_token( $o->id ) );
		try {
			$svg = QrCode::svg( $url, __( 'Check-in code', 'rooster-lms' ) );
		} catch ( \InvalidArgumentException $e ) {
			$svg = '';
		}
		$tools = '';
		foreach ( array(
			'show' => __( 'Show the class QR', 'rooster-lms' ),
			'png'  => __( 'Download PNG', 'rooster-lms' ),
			'svg'  => __( 'Download SVG', 'rooster-lms' ),
		) as $format => $label ) {
			$tools .= Ui::button(
				$label,
				'show' === $format ? 'primary' : 'outline',
				array_filter(
					array(
						'href'   => \RoosterLMS\Live\MaterialQr\QrActions::image_url( 'c', 'occurrence', $o->id, $format ),
						'size'   => 'sm',
						'target' => 'show' === $format ? '_blank' : '',
						'rel'    => 'show' === $format ? 'noopener' : '',
					)
				)
			) . ' ';
		}
		return '<figure class="rooster-lms-live-roster__qr" style="max-width:360px;margin:16px 0;">' . $svg . '<figcaption>' . esc_html__( 'Learners scan this code to check in (from 30 minutes before the start to 30 minutes after the end).', 'rooster-lms' ) . '<br><code>' . esc_html( $url ) . '</code></figcaption></figure>'
			. '<p class="rooster-lms-live-roster__qr-tools">' . trim( $tools ) . '</p>'
			. '<p class="rooster-lms-live-roster__qr-note">' . esc_html( \RoosterLMS\Live\MaterialQr\QrActions::class_note( $s, $o ) ) . '</p>';
	}

	public static function certificates_run_html( int $session_id ): string {
		$html = '';
		if ( 'attendance_certs_queued' === BlocksRequest::key( 'rl_notice' ) ) {
			$html .= Ui::notice( __( 'The certificates of attendance are being issued in the background.', 'rooster-lms' ), 'success' );
		}
		$run_id = BlocksRequest::int( 'run' );
		$run    = $run_id > 0 && is_admin() ? Services::runs()->get( $run_id ) : null;
		if ( $run instanceof Run && AttendanceCertificateHandler::KIND . ':' . $session_id === $run->kind ) {
			$html .= '<div class="rooster-lms-live-roster__run">' . RunView::html( $run, \RoosterLMS\Admin\AdminModule::CERTIFICATES_SLUG ) . '</div>';
		}
		return $html;
	}

	public static function csv_url( int $occurrence_id ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'     => self::CSV,
					'occurrence' => $occurrence_id,
				),
				admin_url( 'admin-post.php' )
			),
			self::CSV
		);
	}
}
