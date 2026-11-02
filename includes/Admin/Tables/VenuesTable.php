<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\Venues\VenuesPage;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\Venues\Venue;

defined( 'ABSPATH' ) || exit;

final class VenuesTable extends AdminTable {

	public const ID = 'admin.venues';

	private array $shown = array();

	private array $state = array();

	public function language(): string {
		return NameFields::multilingual() ? NameFields::language() : '';
	}

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return VenuesPage::SLUG;
	}

	public function archived(): bool {
		return $this->ctx( 'archived' ) > 0;
	}

	protected function page_args(): array {
		return $this->archived() ? array( 'venue_status' => 'archived' ) : array();
	}

	public function columns(): array {
		return EditLanguage::with_column(
			array(
				new Column( 'name', __( 'Name', 'rooster-lms' ), true, 'start', false ),
				new Column( 'address', __( 'Address', 'rooster-lms' ) ),
				new Column( 'city', __( 'City', 'rooster-lms' ), true ),
				new Column( 'country', __( 'Country', 'rooster-lms' ) ),
				new Column( 'capacity', __( 'Capacity', 'rooster-lms' ), false, 'end' ),
				new Column( 'timezone', __( 'Time zone', 'rooster-lms' ) ),
			)
		);
	}

	public function bulk(): array {
		return Bulk::standard( $this->archived() ? 'archived' : 'active' );
	}

	public function bulk_fields(): array {
		return Bulk::fields( VenuesPage::BULK );
	}

	public function kind(): string {
		return 'list';
	}

	public function caption(): string {
		return __( 'Venues', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		return $this->archived() ? __( 'No archived venues.', 'rooster-lms' ) : __( 'No venues yet. Add the places where your in-person and hybrid courses take place.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-venues';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, VenuesPage::CAP );
	}

	public function page( TableQuery $q ): TablePage {
		$state  = $this->archived() ? Venue::ARCHIVED : Venue::ACTIVE;
		$venues = Services::venue_repo()->page( $state, $q->orderby, $q->order, $q->per_page, $q->offset() );
		$total  = $q->known_total ?? ( 1 === $q->page && count( $venues ) < $q->per_page ? count( $venues ) : Services::venue_repo()->count( $state ) );
		$this->shown = array();
		$this->state = array();
		if ( '' !== $this->language() && array() !== $venues ) {
			$ids         = array_map( static fn( Venue $v ): int => $v->id, $venues );
			$this->shown = Services::venue_repo()->names( $ids, $this->language() );
			$stored      = array();
			foreach ( $venues as $venue ) {
				$stored[ $venue->id ] = $venue->name;
			}
			$this->state = EditLanguage::state( TextObject::VENUE, $stored );
		}
		return new TablePage( $venues, $total );
	}

	public function row( mixed $row ): string {
		return $row instanceof Venue ? VenuesPage::row_html( $row, $this->shown[ $row->id ] ?? array(), $this->state ) : '';
	}
}
