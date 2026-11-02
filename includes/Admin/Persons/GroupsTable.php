<?php

namespace RoosterLMS\Admin\Persons;

use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\Structure\ScreenScope;
use RoosterLMS\Admin\Tables\AdminTable;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Persons\GroupState;
use RoosterLMS\Persons\LinkState;
use RoosterLMS\Persons\PersonCaps;
use RoosterLMS\Persons\PersonGroup;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\Persons\Urls;
use RoosterLMS\Persons\Vocabulary;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class GroupsTable extends AdminTable {

	public const ID = 'admin.person_groups';

	private array $page = array();

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return PersonsPage::SLUG;
	}

	protected function page_args(): array {
		$args  = array( 'tab' => 'committees' );
		$state = $this->state();
		if ( GroupState::ACTIVE !== $state ) {
			$args[ GroupPage::VIEW_ARG ] = $state->slug();
		}
		return $args;
	}

	public function state(): GroupState {
		return GroupState::tryFrom( $this->ctx( 'state' ) ) ?? GroupState::ACTIVE;
	}

	public function language(): string {
		return NameFields::multilingual() ? NameFields::language() : '';
	}

	private function lang(): string {
		return '' !== $this->language() ? $this->language() : Names::display_language();
	}

	public function columns(): array {
		return EditLanguage::with_column(
			array(
				new Column( 'name', __( 'Name', 'rooster-lms' ), true, 'start', false ),
				new Column( 'type', _x( 'Type', 'committee type', 'rooster-lms' ) ),
				new Column( 'owner', __( 'Owner', 'rooster-lms' ) ),
				new Column( 'members', __( 'Members', 'rooster-lms' ), false, 'end' ),
				new Column( 'page', __( 'Page', 'rooster-lms' ) ),
				new Column( 'state', __( 'Status', 'rooster-lms' ) ),
			)
		);
	}

	public function search_label(): string {
		return _x( 'Search committees', 'persons', 'rooster-lms' );
	}

	public function filters(): array {
		$lang   = $this->lang();
		$owners = array(
			''     => __( 'Any owner', 'rooster-lms' ),
			'site' => __( 'Site', 'rooster-lms' ),
		);
		foreach ( PersonTarget::owners() as $owner ) {
			$owners[ $owner->slug() ] = $owner->label();
		}
		$orgs = array( '' => __( 'Any organisation', 'rooster-lms' ) );
		foreach ( Lookup::org_options( $lang ) as $id => $name ) {
			$orgs[ (string) $id ] = $name;
		}
		$types = array( '' => _x( 'Any type', 'committee type', 'rooster-lms' ) );
		foreach ( Lookup::vocab_options( Vocabulary::GROUP_TYPE, $lang, true ) as $id => $name ) {
			$types[ (string) $id ] = $name;
		}
		return array(
			new Filter( 'owner', __( 'Owner', 'rooster-lms' ), $owners ),
			new Filter( 'org', __( 'Organisation', 'rooster-lms' ), $orgs ),
			new Filter( 'type', _x( 'Committee type', 'persons', 'rooster-lms' ), $types ),
		);
	}

	public function local_filters(): array {
		return array(
			'owner' => array(),
			'type'  => array(),
		);
	}

	public function filter_values( mixed $row ): array {
		if ( ! $row instanceof PersonGroup ) {
			return array();
		}
		$owner = PersonTarget::SITE_OWNER === $row->owner_type ? 'site' : PersonTarget::tryFrom( $row->owner_type )?->slug();
		return array(
			'owner' => null === $owner ? array() : array( $owner ),
			'type'  => $row->type_id > 0 ? array( (string) $row->type_id ) : array(),
		);
	}

	public function local_sorts(): array {
		return array(
			'name' => array(
				'type' => 'text',
				'tie'  => 'dir',
			),
		);
	}

	public function sort_values( mixed $row ): array {
		if ( ! $row instanceof PersonGroup ) {
			return array();
		}
		return array(
			'_id'  => $row->id,
			'name' => $row->name,
		);
	}

	public function bulk(): array {
		return Bulk::standard( GroupState::ARCHIVED === $this->state() ? 'archived' : 'active' );
	}

	public function bulk_fields(): array {
		return Bulk::fields( GroupPage::BULK );
	}

	public function caption(): string {
		return _x( 'Committees', 'persons', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return _x( 'No committees match these filters.', 'persons', 'rooster-lms' );
		}
		return match ( $this->state() ) {
			GroupState::HIDDEN => _x( 'No hidden committees.', 'persons', 'rooster-lms' ),
			GroupState::ARCHIVED => _x( 'No archived committees.', 'persons', 'rooster-lms' ),
			default => _x( 'No committees yet. Add a scientific committee, an organising committee, a board or a faculty, then its members.', 'persons', 'rooster-lms' ),
		};
	}

	public function table_class(): string {
		return 'rooster-lms-person-groups-table';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, PersonsPage::CAP );
	}

	public static function scope_sql(): SqlPart {
		global $wpdb;
		if ( current_user_can( PersonCaps::SITE_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			return SqlPart::of( '' );
		}
		$scope = PersonCaps::pick_scope( get_current_user_id() );
		if ( $scope['all'] ) {
			return SqlPart::of( '' );
		}
		$orgs = ScreenScope::org_ids();
		if ( null === $orgs ) {
			return SqlPart::of( '' );
		}
		if ( array() === $orgs ) {
			return SqlPart::of( ' AND 1 = 0' );
		}
		$manager = \RoosterLMS\Orgs\OrgScope::for_user( get_current_user_id() );
		$whole   = array_values( array_filter( $orgs, static fn( int $id ): bool => $manager->can_manage( $id ) ) );
		$sql     = SqlPart::of( ' AND ( ( g.owner_type = %d AND g.owner_id IN (SELECT u.id FROM %i u WHERE 1 = 1', PersonTarget::ORG_UNIT->value, Db::table( 'org_units' ) )->add( ScreenScope::unit_where( 'u.org_id', 'u.id' ) )->add( ') )' );
		if ( array() !== $whole ) {
			$sql = $sql->add( SqlPart::of( ' OR ( g.owner_type = %d', PersonTarget::ORG->value )->add( SqlPart::and_in( 'g.owner_id', $whole ) )->add( ' )' ) );
		}
		return $sql->add( ' )' );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$lang  = $this->lang();
		$from  = SqlPart::of( '%i g', Db::table( 'person_groups' ) );
		$where = SqlPart::of( 'g.state = %d', $this->state()->value );
		$owner = (string) $q->filter( 'owner' );
		if ( 'site' === $owner ) {
			$where = $where->add( SqlPart::of( ' AND g.owner_type = %d', PersonTarget::SITE_OWNER ) );
		} elseif ( null !== PersonTarget::from_slug( $owner ) ) {
			$where = $where->add( SqlPart::of( ' AND g.owner_type = %d', PersonTarget::from_slug( $owner )->value ) );
		}
		$org = (int) $q->filter( 'org' );
		if ( $org > 0 ) {
			$where = $where->add( SqlPart::of( ' AND ( ( g.owner_type = %d AND g.owner_id = %d ) OR ( g.owner_type = %d AND g.owner_id IN ( SELECT u.id FROM %i u WHERE u.org_id = %d ) ) )', PersonTarget::ORG->value, $org, PersonTarget::ORG_UNIT->value, Db::table( 'org_units' ), $org ) );
		}
		$type = (int) $q->filter( 'type' );
		if ( $type > 0 ) {
			$where = $where->add( SqlPart::of( ' AND g.type_id = %d', $type ) );
		}
		if ( '' !== $q->search ) {
			$where = $where->add( SqlPart::of( ' AND ( g.name LIKE %s OR g.slug LIKE %s )', '%' . $wpdb->esc_like( $q->search ) . '%', '%' . $wpdb->esc_like( $q->search ) . '%' ) );
		}
		$where = $where->add( self::scope_sql() );
		$dir    = 'desc' === $q->order ? 'DESC' : 'ASC';
		$order  = 'name' === $q->orderby ? 'g.name ' . $dir . ', g.id ' . $dir : 'g.owner_type, g.owner_id, g.position, g.id';
		$rows   = Db::rows( SqlPart::of( 'SELECT g.* FROM ' )->add( $from )->add( ' WHERE ' )->add( $where )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$groups = array();
		foreach ( $rows as $row ) {
			$group                = PersonGroup::from_row( $row );
			$groups[ $group->id ] = $group;
		}
		$total = $this->counted( $q, count( $groups ), static fn(): int => (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM ' )->add( $from )->add( ' WHERE ' )->add( $where ) ) );
		$this->read_page( $groups, $lang );
		return new TablePage( array_values( $groups ), $total );
	}

	private function read_page( array $groups, string $lang ): void {
		$this->page = array(
			'names'  => Lookup::group_names( $groups, $lang ),
			'owners' => Lookup::owner_labels( $groups, $lang ),
			'types'  => array(),
			'counts' => self::member_counts( array_keys( $groups ) ),
			'state'  => array(),
		);
		$pages = array_values( array_unique( array_filter( array_map( static fn( PersonGroup $g ): int => (int) $g->page_id, $groups ) ) ) );
		if ( array() !== $pages ) {
			_prime_post_caches( $pages, false, false );
		}
		$types = array_values( array_unique( array_filter( array_map( static fn( PersonGroup $g ): int => $g->type_id, $groups ) ) ) );
		if ( array() !== $types ) {
			$this->page['types'] = \RoosterLMS\Domain\Services::person_vocabularies()->names( Vocabulary::GROUP_TYPE, $types, $lang );
		}
		$stored = array();
		foreach ( $groups as $id => $group ) {
			$stored[ $id ] = $group->name;
		}
		$this->page['state'] = EditLanguage::state( TextObject::PERSON_GROUP, $stored );
	}

	public static function member_counts( array $ids ): array {
		global $wpdb;
		if ( array() === $ids ) {
			return array();
		}
		$today = (string) wp_date( 'Y-m-d' );
		$out   = array();
		$rows  = Db::rows(
			SqlPart::of(
				'SELECT target_id, COUNT(DISTINCT CASE WHEN ends_on IS NULL OR ends_on >= %s THEN person_id END) AS cur, COUNT(DISTINCT CASE WHEN ends_on < %s THEN person_id END) AS former FROM %i WHERE target_type = %d AND state = %d',
				$today,
				$today,
				Db::table( 'person_links' ),
				PersonTarget::COMMITTEE->value,
				LinkState::ACTIVE->value
			)->add( SqlPart::and_in( 'target_id', $ids ) )->add( ' GROUP BY target_id' )
		);
		foreach ( $rows as $row ) {
			$out[ (int) $row['target_id'] ] = array( (int) $row['cur'], (int) $row['former'] );
		}
		return $out;
	}

	public function search_text( mixed $row ): string {
		return $row instanceof PersonGroup ? self::search_text_of( array( $row->name, $row->slug ) ) : '';
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof PersonGroup ) {
			return '';
		}
		$name = (string) ( $this->page['names'][ $row->id ] ?? $row->name );
		$edit = GroupPage::edit_url( $row->id );
		$can    = current_user_can( PersonCaps::SITE_CAP ) || current_user_can( 'rooster_lms_edit_person_group', $row->id ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability and PE meta capability (Persons\PersonCaps).
		$title  = $can ? '<strong><a class="row-title" href="' . esc_url( EditLanguage::link( $edit ) ) . '">' . esc_html( $name ) . '</a></strong>' : '<strong>' . esc_html( $name ) . '</strong>';
		$title .= '<br /><span class="rooster-lms-muted" dir="ltr">' . esc_html( $row->slug ) . '</span>';
		$counts = $this->page['counts'][ $row->id ] ?? array( 0, 0 );
		/* translators: 1: current members, 2: former members. */
		$members = 0 === $counts[1] ? esc_html( number_format_i18n( $counts[0] ) ) : esc_html( sprintf( __( '%1$s (%2$s former)', 'rooster-lms' ), number_format_i18n( $counts[0] ), number_format_i18n( $counts[1] ) ) );
		$page    = '<span class="rooster-lms-muted">—</span>';
		$url     = Urls::committee( $row );
		if ( '' !== $url ) {
			$page = '<a href="' . esc_url( $url ) . '">' . esc_html( (string) get_the_title( (int) $row->page_id ) ) . '</a>';
		}
		$type = $row->type_id > 0 ? (string) ( $this->page['types'][ $row->type_id ] ?? '' ) : '';
		return sprintf(
			'<tr data-person-group="%1$d" data-state="%2$s" data-rl-text="%12$s">%3$s<td>%4$s%5$s</td>%6$s<td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td><td>%11$s</td></tr>',
			(int) $row->id,
			esc_attr( $row->state->slug() ),
			/* translators: %s: a committee's name. */
			DataTable::check_cell( $row->id, sprintf( __( 'Select %s', 'rooster-lms' ), $name ) ),
			$title,
			RowActions::html( $can ? GroupPage::row_actions( $row, $name, (int) ( $counts[0] + $counts[1] ) ) : array() ),
			EditLanguage::cell( $this->page['state'], $row->id, $edit ),
			'' !== $type ? esc_html( $type ) : '<span class="rooster-lms-muted">—</span>',
			esc_html( (string) ( $this->page['owners'][ $row->id ] ?? '' ) ),
			$members,
			$page,
			esc_html( Lookup::group_state_label( $row->state ) ),
			esc_attr( $this->search_text( $row ) )
		);
	}
}
