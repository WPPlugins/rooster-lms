<?php

namespace RoosterLMS\Commerce\WooCommerce;

use RoosterLMS\Admin\Tables\AdminTable;
use RoosterLMS\Commerce\Offer;
use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Commerce\Sale;
use RoosterLMS\Commerce\SaleState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class SalesTable extends AdminTable {

	public const ID = 'admin.sales';

	private array $labels = array(
		'offers'   => array(),
		'titles'   => array(),
		'imported' => array(),
	);

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return SalesPage::SLUG;
	}

	public function columns(): array {
		return array(
			new Column( 'id', __( 'Sale', 'rooster-lms' ), true, 'end', false ),
			new Column( 'order', _x( 'Order', 'WooCommerce order', 'rooster-lms' ), false, 'end' ),
			new Column( 'user', __( 'User ID', 'rooster-lms' ), false, 'end' ),
			new Column( 'course', __( 'Gives', 'rooster-lms' ) ),
			new Column( 'product', __( 'Product line', 'rooster-lms' ), false, 'end' ),
			new Column( 'state', __( 'State', 'rooster-lms' ) ),
			new Column( 'flags', __( 'Flags', 'rooster-lms' ) ),
			new Column( 'until', __( 'Access until', 'rooster-lms' ) ),
			new Column( 'created', __( 'Date', 'rooster-lms' ), true ),
		);
	}

	public function filters(): array {
		$states = array( '' => __( 'Any state', 'rooster-lms' ) );
		foreach ( SaleState::cases() as $case ) {
			$states[ $case->slug() ] = self::state_label( $case );
		}
		$courses = array( '' => __( 'All courses', 'rooster-lms' ) );
		foreach ( Services::posts()->titles( ObjectType::COURSE, self::sold_courses(), Switcher::current() ) as $id => $entry ) {
			$courses[ (string) $id ] = $entry['title'];
		}
		return array(
			new Filter( 'sale_state', __( 'State', 'rooster-lms' ), $states ),
			new Filter(
				'flag',
				__( 'Flags', 'rooster-lms' ),
				array(
					''         => __( 'Any', 'rooster-lms' ),
					'oversold' => __( 'Oversold', 'rooster-lms' ),
				)
			),
			new Filter( 'course', __( 'Course', 'rooster-lms' ), $courses ),
		);
	}

	public function local_filters(): array {
		return array(
			'sale_state' => array(),
			'flag'       => array(),
		);
	}

	public function filter_values( mixed $row ): array {
		if ( ! $row instanceof Sale ) {
			return array();
		}
		return array(
			'sale_state' => array( $row->state->slug() ),
			'flag'       => 0 !== ( $row->flags & Sale::FLAG_OVERSOLD ) ? array( 'oversold' ) : array(),
		);
	}

	public function local_sorts(): array {
		return array(
			'id'      => array(
				'type' => 'number',
				'tie'  => '',
			),
			'created' => array(
				'type' => 'date',
				'tie'  => 'dir',
			),
		);
	}

	public function sort_values( mixed $row ): array {
		if ( ! $row instanceof Sale ) {
			return array();
		}
		return array(
			'_id'     => $row->id,
			'id'      => $row->id,
			'created' => $row->created_at,
		);
	}

	private static function sold_courses(): array {
		return array_map( 'intval', Db::col( 'SELECT DISTINCT target_id FROM %i WHERE target_type IN (%d, %d, %d) ORDER BY target_id DESC LIMIT 500', Db::table( 'offers' ), OfferTarget::COURSE->value, OfferTarget::SECTIONS->value, OfferTarget::LESSON->value ) );
	}

	public function default_order(): array {
		return array( 'id', 'desc' );
	}

	public function caption(): string {
		return __( 'Sales', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $filtered ? __( 'No sales match these filters.', 'rooster-lms' ) : __( 'No courses have been sold yet.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-sales-table';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, SalesPage::CAP );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$sales = Db::table( 'sales' );
		$where = SqlPart::of( '1=1' );
		$state = SaleState::from_slug( (string) $q->filter( 'sale_state' ) );
		if ( null !== $state ) {
			$where = $where->add( SqlPart::of( ' AND s.state = %d', $state->value ) );
		}
		if ( 'oversold' === $q->filter( 'flag' ) ) {
			$where = $where->add( SqlPart::of( ' AND (s.flags & %d) <> 0', Sale::FLAG_OVERSOLD ) );
		}
		$course = (int) $q->filter( 'course' );
		$from   = SqlPart::of( '%i s', $sales );
		if ( $course > 0 ) {
			$from = $from->add( SqlPart::of( ' JOIN %i o ON o.id = s.offer_id', Db::table( 'offers' ) ) );
			$where = $where->add( SqlPart::of( ' AND o.target_type IN (%d, %d, %d) AND o.target_id = %d', OfferTarget::COURSE->value, OfferTarget::SECTIONS->value, OfferTarget::LESSON->value, $course ) );
		}
		$dir  = 'asc' === $q->order ? 'ASC' : 'DESC';
		$sort = 'created' === $q->orderby ? 's.created_at ' . $dir . ', s.id ' . $dir : 's.id ' . $dir;
		$rows = array_map( array( Sale::class, 'from_row' ), Db::rows( SqlPart::of( 'SELECT s.* FROM ' )->add( $from )->add( ' WHERE ' )->add( $where )->add( ' ORDER BY ' . $sort )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) ) );
		if ( null !== $q->known_total ) {
			$total = $q->known_total;
		} elseif ( 1 === $q->page && count( $rows ) < $q->per_page ) {
			$total = count( $rows );
		} else {
			$total = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM ' )->add( $from )->add( ' WHERE ' )->add( $where ) );
		}
		if ( array() !== $rows ) {
			$offer_ids = array_values( array_unique( array_map( static fn( Sale $s ): int => $s->offer_id, $rows ) ) );
			$offers    = array();
			foreach ( Db::rows( 'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $offer_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'offers' ) ), $offer_ids ) ) as $row ) {
				$offer                = Offer::from_row( $row );
				$offers[ $offer->id ] = $offer;
			}
			$courses      = array_values( array_unique( array_map( static fn( Offer $o ): int => $o->target_id, array_filter( $offers, static fn( Offer $o ): bool => $o->is_course_based() ) ) ) );
			$imported     = self::imported( array_values( array_filter( $rows, static fn( Sale $s ): bool => 0 === $s->offer_id ) ) );
			$courses      = array_values( array_unique( array_merge( $courses, array_column( $imported, 'course' ) ) ) );
			$this->labels = array(
				'offers'   => $offers,
				'titles'   => Services::posts()->titles( ObjectType::COURSE, $courses, Switcher::current() ),
				'imported' => $imported,
			);
		}
		return new TablePage( $rows, $total );
	}

	private static function imported( array $sales ): array {
		if ( array() === $sales ) {
			return array();
		}
		$grant_of = array();
		foreach ( $sales as $sale ) {
			$grant_of[ $sale->id ] = (int) ( $sale->grant_ids[0] ?? 0 );
		}
		$grants  = array_values( array_unique( array_filter( $grant_of ) ) );
		$courses = array();
		if ( array() !== $grants ) {
			foreach ( Db::rows( 'SELECT id, course_id FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $grants ), '%d' ) ) . ')', array_merge( array( Db::table( 'grants' ) ), $grants ) ) as $row ) {
				$courses[ (int) $row['id'] ] = (int) $row['course_id'];
			}
		}
		$ids     = array_keys( $grant_of );
		$sources = array();
		foreach ( Db::rows( 'SELECT object_id, source_lms FROM %i WHERE object_type = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'import_map' ), \RoosterLMS\Import\ImportObject::SALE->value ), $ids ) ) as $row ) {
			$sources[ (int) $row['object_id'] ] = (string) $row['source_lms'];
		}
		$out = array();
		foreach ( $grant_of as $sale_id => $grant_id ) {
			$out[ $sale_id ] = array(
				'course' => $courses[ $grant_id ] ?? 0,
				'source' => $sources[ $sale_id ] ?? '',
			);
		}
		return $out;
	}

	public static function state_label( SaleState $state ): string {
		return match ( $state ) {
			SaleState::GRANTED   => __( 'Granted', 'rooster-lms' ),
			SaleState::REFUNDED  => __( 'Refunded', 'rooster-lms' ),
			SaleState::CANCELLED => __( 'Cancelled', 'rooster-lms' ),
			SaleState::EXPIRED   => __( 'Expired', 'rooster-lms' ),
		};
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof Sale ) {
			return '';
		}
		$offer    = $this->labels['offers'][ $row->offer_id ] ?? null;
		$imported = 0 === $row->offer_id ? ( $this->labels['imported'][ $row->id ] ?? null ) : null;
		if ( null !== $imported ) {
			$gives  = $imported['course'] > 0 ? esc_html( (string) ( $this->labels['titles'][ $imported['course'] ]['title'] ?? '#' . $imported['course'] ) ) : '—';
			$gives .= ' <span class="description">(' . esc_html( 'amelia' === $imported['source'] ? __( 'Imported from Amelia', 'rooster-lms' ) : __( 'Imported', 'rooster-lms' ) ) . ')</span>';
		} elseif ( null === $offer ) {
			$gives = '—';
		} elseif ( $offer->is_course_based() ) {
			$gives = esc_html( (string) ( $this->labels['titles'][ $offer->target_id ]['title'] ?? '#' . $offer->target_id ) );
			if ( OfferTarget::COURSE !== $offer->target_type ) {
				$gives .= ' <span class="description">(' . esc_html( OfferTarget::SECTIONS === $offer->target_type ? __( 'sections', 'rooster-lms' ) : __( 'lesson', 'rooster-lms' ) ) . ')</span>';
			}
		} elseif ( OfferTarget::ADMISSION === $offer->target_type ) {
			/* translators: %d: admission tier ID. */
			$gives = esc_html( sprintf( __( 'Admission tier #%d (Rooster LMS Pro)', 'rooster-lms' ), $offer->target_id ) );
		} else {
			/* translators: %d: plan ID. */
			$gives = esc_html( sprintf( __( 'Plan #%d', 'rooster-lms' ), $offer->target_id ) );
		}
		$product = null === $offer ? '—' : (string) $offer->product_id . ( $offer->variation_id > 0 ? ' / ' . $offer->variation_id : '' );
		$badge   = SaleState::GRANTED === $row->state ? 'success' : ( SaleState::EXPIRED === $row->state ? 'warning' : 'destructive' );
		return sprintf(
			'<tr data-sale="%1$d" data-state="%2$s"><td>%1$d</td><td><a href="%3$s">#%4$d</a></td><td>%5$d</td><td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td><td>%11$s</td></tr>',
			(int) $row->id,
			esc_attr( $row->state->slug() ),
			esc_url( Compat::order_edit_url( $row->order_id ) ),
			(int) $row->order_id,
			(int) $row->user_id,
			$gives,
			esc_html( $product ),
			\RoosterLMS\UI\Ui::kit_badge( self::state_label( $row->state ), $badge . ' sm' ) ?? '<span class="rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--' . esc_attr( $badge ) . '">' . esc_html( self::state_label( $row->state ) ) . '</span>',
			0 !== ( $row->flags & Sale::FLAG_OVERSOLD ) ? ( \RoosterLMS\UI\Ui::kit_badge( __( 'Oversold', 'rooster-lms' ), 'warning sm' ) ?? '<span class="rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--warning">' . esc_html__( 'Oversold', 'rooster-lms' ) . '</span>' ) : '—',
			esc_html( null === $row->access_until ? '—' : Format::date( $row->access_until ) ),
			esc_html( Format::date( $row->created_at ) )
		);
	}
}
