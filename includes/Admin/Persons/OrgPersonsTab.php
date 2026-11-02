<?php

namespace RoosterLMS\Admin\Persons;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\OrgsPage;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Persons\GroupState;
use RoosterLMS\Persons\LinkState;
use RoosterLMS\Persons\PersonGroup;
use RoosterLMS\Persons\PersonLink;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\Persons\Vocabulary;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OrgPersonsTab {

	public const TAB = 'persons';

	public const SAVE = 'rooster_lms_org_persons_save';

	public const ACTIONS = array( self::SAVE => 'save' );

	public const UNIT_LINKS_MAX = 200;

	public static function tabs( $tabs ) {
		if ( is_array( $tabs ) && current_user_can( PersonsPage::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
			$tabs[ self::TAB ] = array(
				'label'    => _x( 'Persons', 'post type general name', 'rooster-lms' ),
				'own_form' => true,
			);
		}
		return $tabs;
	}

	public static function url( int $org_id ): string {
		return AdminModule::page_url(
			AdminModule::ORGS_SLUG,
			array(
				'action' => 'edit',
				'org'    => $org_id,
				'tab'    => self::TAB,
			)
		);
	}

	public static function render( $org ): void {
		if ( $org instanceof Org ) {
			echo wp_kses( self::html( $org ), Kses::admin() );
		}
	}

	public static function html( Org $org ): string {
		$lang  = Names::display_language();
		$html  = self::committees_html( $org, $lang );
		$html .= Card::open_html( OrgsPage::PAGE, 'org_persons' ) . PersonsNotice::current();
		$part  = TargetPersons::part( PersonTarget::ORG, $org->id, __( 'Persons shown with the organisation itself (e.g. its lecturers or its admissions secretary), in this order. Showing a person gives them no rights.', 'rooster-lms' ) );
		if ( TargetPersons::can_edit( PersonTarget::ORG, $org->id ) ) {
			$html .= str_replace( '<form ', '<form id="rooster-lms-org-persons-form" ', AdminPost::form( self::SAVE, $org->id ) ) . $part . '</form>'
				. Card::footer_html() . Ui::button(
					__( 'Save persons', 'rooster-lms' ),
					'primary',
					array(
						'type' => 'submit',
						'form' => 'rooster-lms-org-persons-form',
					)
				);
		} else {
			$html .= $part;
		}
		$html .= Card::close_html();
		return $html . self::units_html( $org, $lang );
	}

	private static function committees_html( Org $org, string $lang ): string {
		$repo   = Services::person_repo();
		$units  = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE org_id = %d', Db::table( 'org_units' ), $org->id ) );
		$groups = array_merge(
			$repo->groups_of( PersonTarget::ORG->value, array( $org->id ) ),
			array() === $units ? array() : $repo->groups_of( PersonTarget::ORG_UNIT->value, $units )
		);
		$keyed  = array();
		foreach ( $groups as $group ) {
			$keyed[ $group->id ] = $group;
		}
		$add = '';
		if ( current_user_can( 'rooster_lms_create_person_group', PersonTarget::ORG->value, $org->id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
			$url = GroupPage::edit_url(
				0,
				array(
					'owner_type' => PersonTarget::ORG->slug(),
					'owner_id'   => $org->id,
				)
			);
			$add = Ui::button(
				_x( 'Add committee', 'persons', 'rooster-lms' ),
				'secondary',
				array(
					'href' => $url,
					'size' => 'sm',
				)
			);
		}
		$html = Card::open_html( OrgsPage::PAGE, 'committees', array( 'actions' => $add ) );
		if ( array() === $keyed ) {
			return $html . Card::empty_state_html( _x( 'The organisation and its units own no committees yet.', 'persons', 'rooster-lms' ) ) . Card::close_html();
		}
		$names  = Lookup::group_names( $keyed, $lang );
		$owners = Lookup::owner_labels( $keyed, $lang );
		$counts = GroupsTable::member_counts( array_keys( $keyed ) );
		$type   = array_values( array_unique( array_filter( array_map( static fn( PersonGroup $g ): int => $g->type_id, $groups ) ) ) );
		$types  = array() === $type ? array() : Services::person_vocabularies()->names( Vocabulary::GROUP_TYPE, $type, $lang );
		$rows   = '';
		foreach ( $keyed as $id => $group ) {
			$name   = (string) ( $names[ $id ] ?? $group->name );
			$cell   = current_user_can( 'rooster_lms_edit_person_group', $id ) ? '<a href="' . esc_url( GroupPage::edit_url( $id ) ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
			$hidden = GroupState::HIDDEN === $group->state ? ' <span class="rooster-lms-muted">(' . esc_html( Lookup::group_state_label( GroupState::HIDDEN ) ) . ')</span>' : '';
			$rows  .= '<tr data-person-group="' . esc_attr( (string) $id ) . '"><td>' . $cell . $hidden . '</td><td>' . esc_html( (string) ( $types[ $group->type_id ] ?? '—' ) ) . '</td><td>' . esc_html( (string) ( $owners[ $id ] ?? '' ) ) . '</td><td>' . esc_html( number_format_i18n( $counts[ $id ][0] ?? 0 ) ) . '</td></tr>';
		}
		return $html . \RoosterLMS\UI\DataTable::bare(
			array(
				__( 'Name', 'rooster-lms' ),
				_x( 'Type', 'committee type', 'rooster-lms' ),
				__( 'Owner', 'rooster-lms' ),
				new \RoosterLMS\UI\Column( 'members', __( 'Members', 'rooster-lms' ), false, 'end' ),
			),
			$rows,
			'rooster-lms-org-persons__committees',
			_x( 'Committees', 'persons', 'rooster-lms' )
		) . Card::close_html();
	}

	private static function units_html( Org $org, string $lang ): string {
		$rows  = Db::rows( 'SELECT l.* FROM %i l JOIN %i u ON u.id = l.target_id WHERE l.target_type = %d AND l.state = %d AND u.org_id = %d ORDER BY l.target_id, l.position, l.id LIMIT %d', Db::table( 'person_links' ), Db::table( 'org_units' ), PersonTarget::ORG_UNIT->value, LinkState::ACTIVE->value, $org->id, self::UNIT_LINKS_MAX );
		$links = array();
		foreach ( $rows as $row ) {
			$link = PersonLink::from_row( $row );
			if ( null !== $link ) {
				$links[] = $link;
			}
		}
		if ( array() === $links ) {
			return '';
		}
		$units   = Lookup::target_names( PersonTarget::ORG_UNIT, array_map( static fn( PersonLink $l ): int => $l->target_id, $links ), $lang );
		$persons = Lookup::person_names( Services::person_repo()->get_many( array_map( static fn( PersonLink $l ): int => $l->person_id, $links ) ), $lang );
		$html    = Card::open_html( OrgsPage::PAGE, 'unit_persons' ) . '<ul class="rooster-lms-org-persons__units">';
		$by      = array();
		foreach ( $links as $link ) {
			$by[ $link->target_id ][] = (string) ( $persons[ $link->person_id ] ?? '#' . $link->person_id );
		}
		foreach ( $by as $unit => $names ) {
			$html .= '<li><strong>' . esc_html( (string) ( $units[ $unit ] ?? '#' . $unit ) ) . ':</strong> ' . esc_html( implode( ', ', array_unique( $names ) ) ) . '</li>';
		}
		return $html . '</ul>' . Card::footer_html() . Card::note_html( __( 'Change them per unit in the structure builder ("Committees and profiles") or on the person.', 'rooster-lms' ) ) . Card::close_html();
	}

	public function save(): void {
		$org = AdminPost::verify( self::SAVE, PersonsPage::CAP );
		if ( ! TargetPersons::can_edit( PersonTarget::ORG, $org ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$key = TargetPersons::save( PersonTarget::ORG, $org, AdminPost::actor() ) ?? 'nothing';
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( PersonsNotice::url( self::url( $org ), $key ) ) );
		exit;
	}
}
