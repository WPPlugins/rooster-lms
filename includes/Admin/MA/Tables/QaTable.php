<?php

namespace RoosterLMS\Admin\MA\Tables;

use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\MA\CommunityPage;
use RoosterLMS\Admin\MA\Screen;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\Tables\AdminTable;
use RoosterLMS\Community\DiscussionState;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\UI\BulkAction;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class QaTable extends AdminTable {

	public const ID = 'admin.qa';

	private const CHOICES = 200;

	private const COLUMNS = array(
		'course' => 'course_id',
		'lesson' => 'unit_id',
		'author' => 'user_id',
	);

	private array $labels = array(
		'names'   => array(),
		'courses' => array(),
		'units'   => array(),
		'parents' => array(),
	);

	private array $objects = array(
		'courses' => array(),
		'units'   => array(),
	);

	private ?array $home = null;

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return CommunityPage::SLUG;
	}

	public function state_view(): ?DiscussionState {
		return DiscussionState::tryFrom( $this->ctx( 'state' ) );
	}

	protected function page_args(): array {
		$state = $this->state_view();
		return array( 'tab' => 'qa' ) + ( null === $state ? array() : array( 'qa_state' => $state->slug() ) );
	}

	public function columns(): array {
		return array(
			new Column( 'post', __( 'Question or reply', 'rooster-lms' ), false, 'start', false ),
			new Column( 'author', __( 'Author', 'rooster-lms' ), true ),
			new Column( 'course', __( 'Course', 'rooster-lms' ), true ),
			new Column( 'lesson', __( 'Lesson', 'rooster-lms' ), true ),
			new Column( 'replies', __( 'Replies', 'rooster-lms' ), true, 'end' ),
			new Column( 'state', __( 'Status', 'rooster-lms' ), true ),
			new Column( 'when', __( 'Last activity', 'rooster-lms' ), true ),
		);
	}

	public function filters(): array {
		$units = array();
		foreach ( Db::col( 'SELECT DISTINCT unit_id FROM %i ORDER BY unit_id DESC LIMIT %d', Db::table( 'discussions' ), self::CHOICES ) as $id ) {
			$units[] = (int) $id;
		}
		$lessons = array( '' => __( 'All lessons', 'rooster-lms' ) );
		foreach ( Screen::unit_titles( $units ) as $id => $title ) {
			$lessons[ (string) $id ] = $title;
		}
		$users   = array_map( 'intval', Db::col( 'SELECT DISTINCT user_id FROM %i WHERE user_id IS NOT NULL ORDER BY user_id DESC LIMIT %d', Db::table( 'discussions' ), self::CHOICES ) );
		$authors = array( '' => __( 'All authors', 'rooster-lms' ) );
		foreach ( Screen::names( $users ) as $id => $name ) {
			$authors[ (string) $id ] = $name;
		}
		return array(
			new Filter( 'course', __( 'Course', 'rooster-lms' ), Screen::course_options( __( 'All courses', 'rooster-lms' ) ) ),
			new Filter( 'lesson', __( 'Lesson', 'rooster-lms' ), $lessons ),
			new Filter( 'author', __( 'Author', 'rooster-lms' ), $authors ),
		);
	}

	public function local_filters(): array {
		return array(
			'course' => array(),
			'lesson' => array(),
			'author' => array(),
		);
	}

	public function filter_values( mixed $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}
		$out = array();
		foreach ( self::COLUMNS as $key => $column ) {
			$id          = (int) ( $row[ $column ] ?? 0 );
			$out[ $key ] = $id > 0 ? array( (string) $id ) : array();
		}
		return $out;
	}

	public function local_sorts(): array {
		return array(
			'author'  => array(
				'type' => 'text',
				'tie'  => 'dir',
			),
			'course'  => array(
				'type' => 'text',
				'tie'  => 'dir',
			),
			'lesson'  => array(
				'type' => 'text',
				'tie'  => 'dir',
			),
			'replies' => array(
				'type' => 'number',
				'tie'  => 'dir',
			),
			'state'   => array(
				'type' => 'number',
				'tie'  => 'dir',
			),
			'when'    => array(
				'type' => 'date',
				'tie'  => 'dir',
			),
		);
	}

	public function sort_values( mixed $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}
		$label   = (string) $row['author_label'];
		$account = wp_cache_get( (int) ( $row['user_id'] ?? 0 ), 'users' );
		$titles  = $this->home_titles();
		return array(
			'_id'     => (int) $row['id'],
			'author'  => '' !== $label ? $label : ( is_object( $account ) ? (string) $account->display_name : '' ),
			'course'  => $titles['courses'][ (int) $row['course_id'] ] ?? '',
			'lesson'  => $titles['units'][ (int) $row['unit_id'] ] ?? '',
			'replies' => (int) $row['reply_count'],
			'state'   => (int) $row['state'],
			'when'    => (string) $row['last_activity_at'],
		);
	}

	private function home_titles(): array {
		if ( null !== $this->home ) {
			return $this->home;
		}
		global $wpdb;
		$this->home = array(
			'courses' => array(),
			'units'   => array(),
		);
		$parts      = array();
		foreach ( array( 'courses', 'units' ) as $kind ) {
			if ( array() !== $this->objects[ $kind ] ) {
				$parts[] = SqlPart::of( 'SELECT %s AS kind, o.id, p.post_title FROM %i o JOIN %i p ON p.ID = o.home_post_id WHERE 1 = 1', $kind, Db::table( $kind ), $wpdb->posts )->add( SqlPart::and_in( 'o.id', $this->objects[ $kind ] ) );
			}
		}
		if ( array() !== $parts ) {
			foreach ( Db::rows( SqlPart::join( ' UNION ALL ', $parts ) ) as $r ) {
				$this->home[ (string) $r['kind'] ][ (int) $r['id'] ] = (string) $r['post_title'];
			}
		}
		return $this->home;
	}

	public function search_label(): string {
		return __( 'Search questions and replies', 'rooster-lms' );
	}

	public function default_order(): array {
		return array( '', 'desc' );
	}

	public function bulk(): array {
		return array(
			new BulkAction( 'approve', __( 'Approve', 'rooster-lms' ) ),
			new BulkAction( 'hide', __( 'Hide', 'rooster-lms' ) ),
			new BulkAction( Bulk::TRASH, __( 'Move to the trash', 'rooster-lms' ), 'destructive' ),
		);
	}

	public function bulk_fields(): array {
		return Bulk::fields( CommunityPage::QA_BULK );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Questions and replies', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return __( 'No question or reply matches these filters.', 'rooster-lms' );
		}
		return DiscussionState::PENDING === $this->state_view() ? __( 'Nothing waits for approval.', 'rooster-lms' ) : __( 'No questions yet. Learners ask them in the Q&A tab of a lesson.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-ma-qa';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, CommunityPage::CAP );
	}

	private function where( TableQuery $q ): SqlPart {
		global $wpdb;
		$state = $this->state_view();
		$where = array( null === $state ? SqlPart::of( 'd.state <> %d', DiscussionState::TRASHED->value ) : SqlPart::of( 'd.state = %d', $state->value ) );
		foreach ( self::COLUMNS as $key => $column ) {
			$value = (int) $q->filter( $key );
			if ( $value > 0 ) {
				$where[] = SqlPart::of( 'd.%i = %d', $column, $value );
			}
		}
		if ( '' !== $q->search ) {
			$where[] = SqlPart::of( 'd.body LIKE %s', '%' . $wpdb->esc_like( $q->search ) . '%' );
		}
		return SqlPart::join( ' AND ', $where );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$where = $this->where( $q );
		$dir   = 'asc' === $q->order ? 'ASC' : 'DESC';
		$joins = SqlPart::of( '' );
		switch ( $q->orderby ) {
			case 'author':
				$joins = SqlPart::of( ' LEFT JOIN ' . $wpdb->users . ' u ON u.ID = d.user_id' );
				$order = self::empty_last( "COALESCE(NULLIF(d.author_label, ''), u.display_name)", $dir );
				break;
			case 'course':
				$joins = SqlPart::of( ' LEFT JOIN %i c ON c.id = d.course_id LEFT JOIN %i pc ON pc.ID = c.home_post_id', Db::table( 'courses' ), $wpdb->posts );
				$order = self::empty_last( 'pc.post_title', $dir );
				break;
			case 'lesson':
				$joins = SqlPart::of( ' LEFT JOIN %i un ON un.id = d.unit_id LEFT JOIN %i pu ON pu.ID = un.home_post_id', Db::table( 'units' ), $wpdb->posts );
				$order = self::empty_last( 'pu.post_title', $dir );
				break;
			case 'replies':
				$order = 'd.reply_count ' . $dir . ', d.id ' . $dir;
				break;
			case 'state':
				$order = 'd.state ' . $dir . ', d.id ' . $dir;
				break;
			case 'when':
				$order = 'd.last_activity_at ' . $dir . ', d.id ' . $dir;
				break;
			default:
				$order = 'd.state = ' . DiscussionState::PENDING->value . ' DESC, d.last_activity_at DESC, d.id DESC';
		}
		$rows  = Db::rows( SqlPart::of( 'SELECT d.* FROM %i d', Db::table( 'discussions' ) )->add( $joins )->add( ' WHERE ' )->add( $where )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$total = $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i d WHERE ', Db::table( 'discussions' ) )->add( $where ) ) );
		$this->prime( $rows );
		return new TablePage( $rows, $total );
	}

	private static function empty_last( string $key, string $dir ): string {
		return 'COALESCE(' . $key . ", '') = '', COALESCE(" . $key . ", '') " . $dir . ', d.id ' . $dir;
	}

	private function prime( array $rows ): void {
		$this->labels = array(
			'names'   => array(),
			'courses' => array(),
			'units'   => array(),
			'parents' => array(),
		);

		$this->home    = null;
		$this->objects = array(
			'courses' => array_values( array_unique( array_filter( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) ) ) ),
			'units'   => array_values( array_unique( array_filter( array_map( static fn( array $r ): int => (int) $r['unit_id'], $rows ) ) ) ),
		);
		if ( array() === $rows ) {
			return;
		}
		$parents = array_values( array_unique( array_filter( array_map( static fn( array $r ): int => (int) $r['parent_id'], $rows ) ) ) );
		if ( array() !== $parents ) {
			foreach ( Db::rows( 'SELECT id, body FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $parents ), '%d' ) ) . ')', array_merge( array( Db::table( 'discussions' ) ), $parents ) ) as $p ) {
				$this->labels['parents'][ (int) $p['id'] ] = Screen::excerpt( (string) $p['body'], 80 );
			}
		}
		$this->labels['names']   = Screen::names( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) );
		$this->labels['courses'] = Screen::course_titles( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) );
		$this->labels['units']   = Screen::unit_titles( array_map( static fn( array $r ): int => (int) $r['unit_id'], $rows ) );
	}

	public static function state_badge( DiscussionState $state ): string {
		return Ui::badge(
			$state->label(),
			match ( $state ) {
				DiscussionState::VISIBLE => 'success',
				DiscussionState::PENDING => 'warning',
				DiscussionState::HIDDEN => 'secondary',
				DiscussionState::TRASHED => 'destructive',
			}
		);
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$id       = (int) $row['id'];
		$state    = DiscussionState::tryFrom( (int) $row['state'] ) ?? DiscussionState::VISIBLE;
		$question = 0 === (int) $row['parent_id'];
		$meta     = $question ? Ui::badge( __( 'Question', 'rooster-lms' ), 'info' ) : Ui::badge( __( 'Reply', 'rooster-lms' ), 'secondary' );
		if ( $question && 1 === (int) $row['pinned'] ) {
			$meta .= Ui::badge( __( 'Pinned', 'rooster-lms' ), 'primary' );
		}
		if ( ! $question && 1 === (int) $row['is_answer'] ) {
			$meta .= Ui::badge( __( 'Answer', 'rooster-lms' ), 'success' );
		}
		if ( 1 === (int) ( $row['is_private'] ?? 0 ) ) {
			$meta .= Ui::badge( __( 'Private', 'rooster-lms' ), 'secondary' );
		}
		$post = '<div class="rooster-lms-ma-post__meta">' . $meta . '</div><p class="rooster-lms-ma-post__body">' . esc_html( Screen::excerpt( (string) $row['body'], 220 ) ) . '</p>';
		if ( ! $question ) {
			/* translators: %s: the beginning of the question a reply answers. */
			$post .= '<p class="rooster-lms-ma-reply">' . esc_html( sprintf( __( 'To: %s', 'rooster-lms' ), $this->labels['parents'][ (int) $row['parent_id'] ] ?? '#' . (int) $row['parent_id'] ) ) . '</p>';
		}
		$user  = (int) ( $row['user_id'] ?? 0 );
		$cells = DataTable::check_cell( $id, Screen::excerpt( (string) $row['body'], 40 ) )
			. '<td>' . $post . RowActions::html( CommunityPage::qa_actions( $row ) ) . '</td>'
			. '<td>' . esc_html( $user > 0 ? ( $this->labels['names'][ $user ] ?? '' ) : __( 'Deleted account', 'rooster-lms' ) ) . '</td>'
			. '<td>' . esc_html( $this->labels['courses'][ (int) $row['course_id'] ] ?? '#' . (int) $row['course_id'] ) . '</td>'
			. '<td>' . esc_html( $this->labels['units'][ (int) $row['unit_id'] ] ?? '#' . (int) $row['unit_id'] ) . '</td>'
			. '<td>' . esc_html( $question ? number_format_i18n( (int) $row['reply_count'] ) : '—' ) . '</td>'
			. '<td>' . self::state_badge( $state ) . '</td>'
			. '<td>' . esc_html( Screen::when( (string) $row['last_activity_at'] ) ) . '</td>';
		return '<tr data-discussion="' . esc_attr( (string) $id ) . '" data-state="' . esc_attr( $state->slug() ) . '">' . $cells . '</tr>';
	}
}
