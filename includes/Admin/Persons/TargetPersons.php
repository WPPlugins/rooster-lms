<?php

namespace RoosterLMS\Admin\Persons;

use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\Tables\PersonsTable;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\Persons\LinkService;
use RoosterLMS\Persons\LinkState;
use RoosterLMS\Persons\Person;
use RoosterLMS\Persons\PersonLink;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\Persons\Vocabulary;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\LibraryTable;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class TargetPersons {

	public const FIELD = 'rooster_lms_persons';

	public static function nonce_action( PersonTarget $type, int $id ): string {
		return 'rooster_lms_persons_' . $type->slug() . '_' . $id;
	}

	public static function can_edit( PersonTarget $type, int $id ): bool {
		return $id > 0 && current_user_can( 'rooster_lms_link_persons', $type->value, $id ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
	}

	public static function part( PersonTarget $type, int $id, string $note = '' ): string {
		$lang  = Names::display_language();
		$links = $id > 0 ? Services::person_repo()->links_to( $type, array( $id ), null ) : array();
		$html  = '<div class="rooster-lms-persons-part" data-rl-persons-part="' . esc_attr( $type->slug() ) . '" data-target="' . esc_attr( (string) $id ) . '">';
		$html .= '<p class="description">' . esc_html( '' !== $note ? $note : __( 'The persons shown with this item, in this order, each with an optional role or label and term. Their profiles are edited under Rooster LMS → Persons.', 'rooster-lms' ) ) . '</p>';
		if ( ! self::can_edit( $type, $id ) ) {
			return $html . self::read_only( $links, $lang ) . '</div>';
		}
		$html .= wp_nonce_field( self::nonce_action( $type, $id ), self::FIELD . '_nonce', false, false );
		$html .= '<input type="hidden" name="' . esc_attr( self::FIELD . '_present' ) . '" value="1" />';
		$html .= '<input type="hidden" name="' . esc_attr( self::FIELD . '_expect' ) . '" value="' . esc_attr( LinkService::hash( $links ) ) . '" />';
		$html .= self::table( self::FIELD, $links, $lang, false );
		return $html . '</div>';
	}

	public static function read_only( array $links, string $lang ): string {
		$active = array_values( array_filter( $links, static fn( PersonLink $l ): bool => LinkState::ACTIVE === $l->state ) );
		if ( array() === $active ) {
			return '<p class="rooster-lms-muted">' . esc_html__( 'No persons yet.', 'rooster-lms' ) . '</p>';
		}
		$persons = Services::person_repo()->get_many( array_map( static fn( PersonLink $l ): int => $l->person_id, $active ) );
		$names   = Lookup::person_names( $persons, $lang );
		$roles   = self::role_names( $active, $lang );
		$today   = (string) wp_date( 'Y-m-d' );
		$html    = '<ul class="rooster-lms-persons-part__list">';
		foreach ( $active as $link ) {
			$role  = '' !== $link->label ? $link->label : (string) ( $roles[ $link->role_id ] ?? '' );
			$html .= '<li>' . esc_html( (string) ( $names[ $link->person_id ] ?? '#' . $link->person_id ) ) . ( '' !== $role ? ' <span class="rooster-lms-muted">· ' . esc_html( $role ) . '</span>' : '' )
				. ( $link->is_former( $today ) ? ' ' . ( Ui::kit_badge( __( 'Former', 'rooster-lms' ), 'secondary' ) ?? '<span class="rooster-lms-badge rooster-lms-badge--secondary">' . esc_html__( 'Former', 'rooster-lms' ) . '</span>' ) : '' ) . '</li>';
		}
		return $html . '</ul>';
	}

	private static function role_names( array $links, string $lang ): array {
		$ids = array_values( array_unique( array_filter( array_map( static fn( PersonLink $l ): int => $l->role_id, $links ) ) ) );
		return array() === $ids ? array() : Services::person_vocabularies()->names( Vocabulary::ROLE, $ids, $lang );
	}

	public static function table( string $field, array $links, string $lang, bool $committee ): string {
		$persons = Services::person_repo()->get_many( array_map( static fn( PersonLink $l ): int => $l->person_id, $links ) );
		$parts   = Lookup::person_parts( $persons, $lang );
		$roles   = Lookup::vocab_options( Vocabulary::ROLE, $lang );
		$missing = array_diff( array_values( array_unique( array_filter( array_map( static fn( PersonLink $l ): int => $l->role_id, $links ) ) ) ), array_keys( $roles ) );
		if ( array() !== $missing ) {
			foreach ( Services::person_vocabularies()->names( Vocabulary::ROLE, $missing, $lang ) as $rid => $rname ) {
				/* translators: %s: name of an archived item. */
				$roles[ $rid ] = sprintf( __( '%s (archived)', 'rooster-lms' ), $rname );
			}
		}
		$photos = array_values( array_filter( array_map( static fn( Person $p ): int => (int) $p->photo_id, $persons ) ) );
		if ( array() !== $photos ) {
			_prime_post_caches( $photos, false, true );
		}
		$today  = (string) wp_date( 'Y-m-d' );
		$former = 0;
		$rows   = '';
		foreach ( array_values( $links ) as $i => $link ) {
			$person = $persons[ $link->person_id ] ?? null;
			if ( null === $person ) {
				continue;
			}
			$is_former = $link->is_former( $today );
			$former   += $is_former ? 1 : 0;
			$rows     .= self::row( $field . '[' . $i . ']', $person, $parts[ $person->id ] ?? array(), $roles, $link, $is_former );
		}
		$html  = '<div class="rooster-lms-persons-table" data-rl-persons-table="' . esc_attr( $field ) . '" data-rl-former="' . esc_attr( (string) $former ) . '">';
		$html .= LibraryTable::editable(
			array(
				new Column( 'photo', __( 'Photo', 'rooster-lms' ), sr_only: true ),
				new Column( 'person', $committee ? __( 'Member', 'rooster-lms' ) : _x( 'Person', 'persons', 'rooster-lms' ) ),
				new Column( 'role', _x( 'Role', 'person role', 'rooster-lms' ) ),
				new Column( 'label', __( 'Label', 'rooster-lms' ) ),
				new Column( 'from', __( 'From', 'rooster-lms' ) ),
				new Column( 'until', __( 'Until', 'rooster-lms' ) ),
				new Column( 'status', __( 'Status', 'rooster-lms' ) ),
				new Column( 'order', _x( 'Order', 'sort position', 'rooster-lms' ) ),
			),
			$rows,
			self::template_row( $field . '[__key__]', $roles ),
			$committee ? __( 'Members', 'rooster-lms' ) : _x( 'Persons', 'persons', 'rooster-lms' )
		);
		$html .= '<p class="rooster-lms-muted" data-rl-empty' . ( '' === $rows ? '' : ' hidden' ) . '>' . esc_html( $committee ? __( 'No members yet.', 'rooster-lms' ) : __( 'No persons yet.', 'rooster-lms' ) ) . '</p>';
		if ( $former > 0 ) {
			/* translators: %s: number of former members. */
			$html .= '<p>' . Ui::button( sprintf( _n( 'Show former (%s)', 'Show former (%s)', $former, 'rooster-lms' ), number_format_i18n( $former ) ), 'ghost', array( 'size' => 'sm', 'data-rl-show-former' => '', 'aria-expanded' => 'true' ) ) . '</p>';
		}
		$html .= self::add_row( $field, $roles, $lang, $committee );
		return $html . '</div>';
	}

	private static function template_row( string $prefix, array $roles ): string {
		$name = __( 'person', 'rooster-lms' );
		return '<tr data-rl-row data-person="">'
			. '<td class="rooster-lms-persons__photo-cell"><span class="rooster-lms-persons__initials" aria-hidden="true" data-rl-field="initials"></span></td>'
			. '<td><input type="hidden" name="' . esc_attr( $prefix . '[person_id]' ) . '" value="" /><strong data-rl-field="name"></strong> ' . ( Ui::kit_badge( __( 'New', 'rooster-lms' ), 'secondary' ) ?? '<span class="rooster-lms-badge rooster-lms-badge--outline">' . esc_html__( 'New', 'rooster-lms' ) . '</span>' ) . '</td>'
			. Fields::link_cells( $prefix, $roles, 0, '', null, null, LinkState::ACTIVE, $name )
			. '<td>' . Fields::row_buttons( $name, true ) . '</td></tr>';
	}

	private static function row( string $prefix, Person $person, array $parts, array $roles, PersonLink $link, bool $is_former ): string {
		$name = Person::full_name( (string) ( $parts['given_name'] ?? $person->given_name ), (string) ( $parts['family_name'] ?? $person->family_name ), (string) ( $parts['honorific'] ?? $person->honorific ) );
		$cell = current_user_can( 'rooster_lms_edit_person', $person->id ) // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
			? '<a href="' . esc_url( PersonsPage::edit_url( $person->id ) ) . '">' . esc_html( $name ) . '</a>'
			: esc_html( $name );
		if ( ! $person->is_published() ) {
			$cell .= ' ' . ( Ui::kit_badge( Lookup::state_label( $person->state ), 'secondary' ) ?? '<span class="rooster-lms-badge rooster-lms-badge--outline">' . esc_html( Lookup::state_label( $person->state ) ) . '</span>' );
		}
		if ( $is_former ) {
			$cell .= ' ' . ( Ui::kit_badge( __( 'Former', 'rooster-lms' ), 'secondary' ) ?? '<span class="rooster-lms-badge rooster-lms-badge--secondary">' . esc_html__( 'Former', 'rooster-lms' ) . '</span>' );
		}
		/* translators: %s: a person's name. */
		$remove = sprintf( __( 'Remove %s', 'rooster-lms' ), $name );
		return '<tr data-rl-row data-person="' . esc_attr( (string) $person->id ) . '"' . ( $is_former ? ' class="is-former"' : '' ) . '>'
			. '<td class="rooster-lms-persons__photo-cell">' . PersonsTable::photo_html( $person, $parts ) . '</td>'
			. '<td><input type="hidden" name="' . esc_attr( $prefix . '[person_id]' ) . '" value="' . esc_attr( (string) $person->id ) . '" />' . $cell . '</td>'
			. Fields::link_cells( $prefix, $roles, $link->role_id, $link->label, $link->starts_on, $link->ends_on, $link->state, $name )
			. '<td>' . Fields::row_buttons( $name, false ) . ' ' . Ui::check( '<input type="checkbox" name="' . esc_attr( $prefix . '[remove]' ) . '" value="1" data-rl-remove-check />', '<span aria-hidden="true">' . esc_html__( 'Remove', 'rooster-lms' ) . '</span><span class="screen-reader-text">' . esc_html( $remove ) . '</span>', array( 'class' => 'rooster-lms-remove-check' ) ) . '</td></tr>';
	}

	private static function add_row( string $field, array $roles, string $lang, bool $committee ): string {
		$options = Lookup::person_options( $lang );
		$add     = $field . '_add';
		$id      = 'rl-add-' . sanitize_html_class( $field );
		$html    = '<fieldset class="rooster-lms-add-person" data-rl-add-person="' . esc_attr( $field ) . '"><legend>' . esc_html( $committee ? __( 'Add member', 'rooster-lms' ) : __( 'Add person', 'rooster-lms' ) ) . '</legend>';
		if ( array() === $options ) {
			return $html . '<p class="rooster-lms-muted">' . esc_html__( 'There are no persons you can add yet.', 'rooster-lms' ) . ' <a href="' . esc_url( PersonsPage::edit_url( 0 ) ) . '">' . esc_html__( 'Add person', 'rooster-lms' ) . '</a></p></fieldset>';
		}
		$attrs = array( 'data-rl-add-field' => 'person_id' );
		if ( count( $options ) >= Lookup::OPTIONS_MAX ) {
			$attrs += array(
				'data-rl-search'       => rest_url( 'rooster-lms/v1/persons?per_page=20&search={q}' ),
				'data-rl-nonce'        => wp_create_nonce( 'wp_rest' ),
				'data-rl-search-items' => 'persons',
				'data-rl-search-value' => 'id',
				'data-rl-search-label' => 'display_name',
			);
		}
		$html .= Fields::field( _x( 'Person', 'persons', 'rooster-lms' ), $id . '-person', Fields::select( $add . '[person_id]', $id . '-person', array( '' => __( 'Choose…', 'rooster-lms' ) ) + $options, '', $attrs ) );
		$html .= Fields::field( _x( 'Role', 'person role', 'rooster-lms' ), $id . '-role', Fields::select( $add . '[role_id]', $id . '-role', array( 0 => __( 'No role', 'rooster-lms' ) ) + $roles, 0, array( 'data-rl-add-field' => 'role_id' ) ) );
		$html .= Fields::field( __( 'Label', 'rooster-lms' ), $id . '-label', '<input type="text" id="' . esc_attr( $id . '-label' ) . '" name="' . esc_attr( $add . '[label]' ) . '" maxlength="190" class="regular-text" dir="auto" data-rl-add-field="label" />' );
		$html .= Ui::kit_markup()
			? Fields::field( __( 'From', 'rooster-lms' ), $id . '-from', '<input type="date" class="rooster-admin-input" id="' . esc_attr( $id . '-from' ) . '" name="' . esc_attr( $add . '[starts_on]' ) . '" data-rl-add-field="starts_on" />' )
				. Fields::field( __( 'Until', 'rooster-lms' ), $id . '-until', '<input type="date" class="rooster-admin-input" id="' . esc_attr( $id . '-until' ) . '" name="' . esc_attr( $add . '[ends_on]' ) . '" data-rl-add-field="ends_on" />' )
			: '<p class="rooster-lms-field"><label for="' . esc_attr( $id . '-from' ) . '">' . esc_html__( 'From', 'rooster-lms' ) . '</label><input type="date" id="' . esc_attr( $id . '-from' ) . '" name="' . esc_attr( $add . '[starts_on]' ) . '" data-rl-add-field="starts_on" /> '
			. '<label for="' . esc_attr( $id . '-until' ) . '">' . esc_html__( 'Until', 'rooster-lms' ) . '</label><input type="date" id="' . esc_attr( $id . '-until' ) . '" name="' . esc_attr( $add . '[ends_on]' ) . '" data-rl-add-field="ends_on" /></p>';
		$html .= '<p class="description" data-rl-add-note>' . esc_html__( 'Added at the end when you save.', 'rooster-lms' ) . '</p>';
		return $html . '</fieldset>';
	}

	public static function save( PersonTarget $type, int $id, Actor $actor ): ?string {
		if ( $id <= 0 || ! Request::posted_nonce_valid( self::FIELD . '_nonce', self::nonce_action( $type, $id ) ) || ! Request::posted_flag( self::FIELD . '_present' ) || ! self::can_edit( $type, $id ) ) {
			return null;
		}
		$rows    = Fields::posted_target_rows( self::FIELD );
		$current = Services::person_repo()->links_to( $type, array( $id ), null );
		if ( Fields::same( $rows, $current, false ) ) {
			return null;
		}
		return PersonsPage::attempt(
			static function () use ( $type, $id, $rows, $actor ): string {
				Services::person_links()->replace_for_target( $type, $id, $rows, $actor, Request::posted_text( self::FIELD . '_expect', 16 ) );
				return 'tile_saved';
			}
		);
	}
}
