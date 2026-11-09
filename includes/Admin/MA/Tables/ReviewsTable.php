<?php

namespace RoosterLMS\Admin\MA\Tables;

use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\MA\CommunityPage;
use RoosterLMS\Admin\MA\Screen;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\Tables\AdminTable;
use RoosterLMS\Community\ReviewState;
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

final class ReviewsTable extends AdminTable {

	public const ID = 'admin.reviews';

	private array $labels = array(
		'names'   => array(),
		'courses' => array(),
	);

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return CommunityPage::SLUG;
	}

	public function state_view(): ?ReviewState {
		return ReviewState::tryFrom( $this->ctx( 'state' ) );
	}

	protected function page_args(): array {
		$state = $this->state_view();
		return array( 'tab' => 'reviews' ) + ( null === $state ? array() : array( 'review_state' => $state->slug() ) );
	}

	public function columns(): array {
		return array(
			new Column( 'review', __( 'Review', 'rooster-lms' ), false, 'start', false ),
			new Column( 'author', __( 'Author', 'rooster-lms' ) ),
			new Column( 'course', __( 'Course', 'rooster-lms' ) ),
			new Column( 'rating', __( 'Stars', 'rooster-lms' ), true ),
			new Column( 'state', __( 'Status', 'rooster-lms' ) ),
			new Column( 'when', __( 'Date', 'rooster-lms' ), true ),
		);
	}

	public function filters(): array {
		$stars = array( '' => __( 'Any stars', 'rooster-lms' ) );
		for ( $i = 5; $i >= 1; $i-- ) {
			/* translators: %s: a number of stars from 1 to 5. */
			$stars[ (string) $i ] = sprintf( _n( '%s star', '%s stars', $i, 'rooster-lms' ), number_format_i18n( $i ) );
		}
		return array(
			new Filter( 'course', __( 'Course', 'rooster-lms' ), Screen::course_options( __( 'All courses', 'rooster-lms' ) ) ),
			new Filter( 'stars', __( 'Stars', 'rooster-lms' ), $stars ),
		);
	}

	public function local_filters(): array {
		return array(
			'course' => array(),
			'stars'  => array(),
		);
	}

	public function filter_values( mixed $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}
		return array(
			'course' => array( (string) (int) $row['course_id'] ),
			'stars'  => array( (string) (int) $row['rating'] ),
		);
	}

	public function local_sorts(): array {
		return array(
			'rating' => array(
				'type' => 'number',
				'tie'  => 'dir',
			),
			'when'   => array(
				'type' => 'date',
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
			'rating' => (int) $row['rating'],
			'when'   => (string) $row['created_at'],
		);
	}

	public function search_label(): string {
		return __( 'Search reviews', 'rooster-lms' );
	}

	public function bulk(): array {
		return array(
			new BulkAction( 'approve', __( 'Approve', 'rooster-lms' ) ),
			new BulkAction( 'reject', __( 'Reject', 'rooster-lms' ) ),
			new BulkAction( Bulk::TRASH, __( 'Move to the trash', 'rooster-lms' ), 'destructive' ),
		);
	}

	public function bulk_fields(): array {
		return Bulk::fields( CommunityPage::REVIEWS_BULK );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Course reviews', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return __( 'No review matches these filters.', 'rooster-lms' );
		}
		return ReviewState::PENDING === $this->state_view() ? __( 'No review waits for approval.', 'rooster-lms' ) : __( 'No reviews yet. Learners write them on the course page once they may.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-ma-reviews';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, CommunityPage::CAP );
	}

	private function where( TableQuery $q ): SqlPart {
		global $wpdb;
		$state = $this->state_view();
		$where = array( null === $state ? SqlPart::of( 'state <> %d', ReviewState::TRASHED->value ) : SqlPart::of( 'state = %d', $state->value ) );
		if ( (int) $q->filter( 'course' ) > 0 ) {
			$where[] = SqlPart::of( 'course_id = %d', (int) $q->filter( 'course' ) );
		}
		if ( (int) $q->filter( 'stars' ) > 0 ) {
			$where[] = SqlPart::of( 'rating = %d', (int) $q->filter( 'stars' ) );
		}
		if ( '' !== $q->search ) {
			$like    = '%' . $wpdb->esc_like( $q->search ) . '%';
			$where[] = SqlPart::of( '( title LIKE %s OR body LIKE %s )', $like, $like );
		}
		return SqlPart::join( ' AND ', $where );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$where = $this->where( $q );
		$dir   = 'asc' === $q->order ? 'ASC' : 'DESC';
		$order = match ( $q->orderby ) {
			'rating' => 'rating ' . $dir . ', id ' . $dir,
			'when' => 'created_at ' . $dir . ', id ' . $dir,
			default => 'state = ' . ReviewState::PENDING->value . ' DESC, created_at DESC, id DESC',
		};
		$rows  = Db::rows( SqlPart::of( 'SELECT * FROM %i WHERE ', Db::table( 'course_reviews' ) )->add( $where )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$total = $this->counted( $q, count( $rows ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE ', Db::table( 'course_reviews' ) )->add( $where ) ) );
		$this->labels = array(
			'names'   => array() === $rows ? array() : Screen::names( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) ),
			'courses' => array() === $rows ? array() : Screen::course_titles( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) ),
		);
		return new TablePage( $rows, $total );
	}

	public static function state_badge( ReviewState $state ): string {
		return Ui::badge(
			$state->label(),
			match ( $state ) {
				ReviewState::APPROVED => 'success',
				ReviewState::PENDING => 'warning',
				ReviewState::REJECTED => 'secondary',
				ReviewState::TRASHED => 'destructive',
			}
		);
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$id     = (int) $row['id'];
		$state  = ReviewState::tryFrom( (int) $row['state'] ) ?? ReviewState::PENDING;
		$review = Screen::stars( (int) $row['rating'] );
		if ( '' !== (string) $row['title'] ) {
			$review .= ' <strong>' . esc_html( (string) $row['title'] ) . '</strong>';
		}
		$review .= '<p class="rooster-lms-ma-post__body">' . esc_html( Screen::excerpt( (string) $row['body'], 260 ) ) . '</p>';
		if ( '' !== (string) ( $row['reply'] ?? '' ) ) {
			/* translators: %s: the beginning of the staff's reply. */
			$review .= '<p class="rooster-lms-ma-reply">' . esc_html( sprintf( __( 'Reply: %s', 'rooster-lms' ), Screen::excerpt( (string) $row['reply'], 160 ) ) ) . '</p>';
		}
		$user  = (int) ( $row['user_id'] ?? 0 );
		$cells = DataTable::check_cell( $id, '' !== (string) $row['title'] ? (string) $row['title'] : '#' . $id )
			. '<td>' . $review . self::actions_with_reply( $row ) . '</td>'
			. '<td>' . esc_html( $user > 0 ? ( $this->labels['names'][ $user ] ?? '' ) : __( 'Deleted account', 'rooster-lms' ) ) . '</td>'
			. '<td>' . esc_html( $this->labels['courses'][ (int) $row['course_id'] ] ?? '#' . (int) $row['course_id'] ) . '</td>'
			. '<td>' . esc_html( number_format_i18n( (int) $row['rating'] ) ) . '</td>'
			. '<td>' . self::state_badge( $state ) . '</td>'
			. '<td>' . esc_html( Screen::when( (string) $row['created_at'] ) ) . '</td>';
		return '<tr data-review="' . esc_attr( (string) $id ) . '" data-state="' . esc_attr( $state->slug() ) . '">' . $cells . '</tr>';
	}

	private static function actions_with_reply( array $row ): string {
		$line  = RowActions::html( CommunityPage::review_actions( $row ) );
		$reply = CommunityPage::reply_button( $row );
		return Ui::kit_markup() && str_ends_with( $line, '</div>' ) ? substr( $line, 0, -strlen( '</div>' ) ) . $reply . '</div>' : $line . $reply;
	}
}
