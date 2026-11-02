<?php

namespace RoosterLMS\Admin\Structure;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\OrgHandlers;
use RoosterLMS\Admin\OrgTabs;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class UnitForms {

	public static function add( Org $org, int $parent_id, int $type, string $back, string $change = '', ?callable $open = null, bool $footer = false ): string {
		$lang = Names::display_language();
		$root = Services::org_unit_repo()->root( $org->id );
		if ( null === $root ? ! UnitLabels::has_deeper( $org->id, 0 ) : ! UnitLabels::has_children_types( $org, $root ) ) {
			if ( null !== $open ) {
				$open( '' );
			}
			if ( '' === $back ) {
				echo '<p class="description">' . esc_html__( 'This organisation has no level below itself, so it has no units. Add a level in the Levels panel below to create some.', 'rooster-lms' ) . '</p>';
				return '';
			}
			$levels = AdminModule::page_url(
				AdminModule::LEVELS_SLUG,
				array(
					'action' => 'edit',
					'org'    => $org->id,
				)
			);
			echo '<p class="description">' . esc_html__( 'This organisation has no level below itself, so it has no units.', 'rooster-lms' ) . ' <a href="' . esc_url( $levels ) . '">' . esc_html__( 'Edit its levels', 'rooster-lms' ) . '</a></p>';
			return '';
		}
		$parents = self::parents( $org );
		$by_id   = array();
		foreach ( $parents as $unit ) {
			$by_id[ $unit->id ] = $unit;
		}
		$chosen = isset( $by_id[ $parent_id ] ) && ! $by_id[ $parent_id ]->is_root() ? $parent_id : 0;
		$types  = UnitLabels::child_types( $org, 0 === $chosen ? ( $root ?? 0 ) : $by_id[ $chosen ] );
		$picked = 1 === count( $types ) ? $types[0]->id : 0;
		foreach ( $types as $candidate ) {
			$picked = $type === $candidate->id ? $candidate->id : $picked;
		}

		$heading = $picked > 0 ? UnitLabels::phrase_for( $org, 'add_heading', $picked, $lang ) : UnitLabels::units_phrase( $org, 'add_heading', $lang );
		if ( null !== $open ) {
			$open( $heading );
		}
		echo wp_kses( self::open( 'rooster_lms_unit_add', $org, 'rooster-lms-unit-add-form', 'rooster-lms-unit-add', $back ), Kses::admin() );
		if ( null === $open ) {
			echo '<h3>' . esc_html( $heading ) . '</h3>';
		}
		$options = self::parent_options( $org, $parents, $lang );
		if ( count( $options ) < 2 ) {
			echo '<input type="hidden" name="parent" value="0" />';
		} elseif ( '' !== $change ) {
			$where = 0 === $chosen ? (string) $options[0] : UnitLabels::path( $chosen, $lang );
			echo '<input type="hidden" name="parent" value="' . esc_attr( (string) $chosen ) . '" />';
			echo '<p class="rooster-lms-unit-parent">' . esc_html__( 'Add under', 'rooster-lms' ) . '<br /><strong>' . esc_html( '' !== $where ? $where : (string) $options[ $chosen ] ) . '</strong> <a href="' . esc_url( $change ) . '">' . esc_html__( 'Change', 'rooster-lms' ) . '</a></p>';
		} else {
			echo '<p><label for="rooster-lms-unit-parent">' . esc_html__( 'Add under', 'rooster-lms' ) . '</label><br /><select id="rooster-lms-unit-parent" name="parent">';
			foreach ( $options as $value => $label ) {
				printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $value, selected( $chosen, (int) $value, false ), esc_html( $label ) );
			}
			echo '</select></p>';
		}
		if ( count( $types ) > 1 ) {
			echo wp_kses( self::type_choice( $org, $types, $picked, $lang ), Kses::admin() );
		}
		echo '<p><label for="rooster-lms-unit-name">' . esc_html__( 'Name', 'rooster-lms' ) . '</label><br />';
		echo '<input type="text" id="rooster-lms-unit-name" name="name" class="regular-text" maxlength="190" required /></p>';
		echo '<p><label for="rooster-lms-unit-address">' . esc_html__( 'Address', 'rooster-lms' ) . '</label><br />';
		echo '<input type="text" id="rooster-lms-unit-address" name="address" class="regular-text" maxlength="255" /></p>';
		if ( self::add_pool( $org, $types, $picked ) ) {
			printf(
				'<p><label for="rooster-lms-unit-seats">%1$s</label><br /><input type="number" min="0" step="1" id="rooster-lms-unit-seats" name="seat_limit" class="small-text" aria-describedby="rooster-lms-unit-seats-help" /></p><p class="description" id="rooster-lms-unit-seats-help">%2$s</p>',
				esc_html__( 'Seat pool', 'rooster-lms' ),
				$org->settings->type_mode()
					? esc_html__( 'Optional: the most current learners in the new unit and the units below it. Only where its type allows a seat pool; leave empty for none.', 'rooster-lms' )
					: esc_html__( 'Optional: the most current learners in the new unit and the units below it. Only where its level allows a seat pool; leave empty for none.', 'rooster-lms' )
			);
		}
		return self::submit( $picked > 0 ? UnitLabels::phrase_for( $org, 'add', $picked, $lang ) : UnitLabels::units_phrase( $org, 'add', $lang ), 'secondary', 'rooster-lms-unit-add-submit', 'rooster-lms-unit-add', $footer );
	}

	private static function submit( string $label, string $variant, string $id, string $form, bool $footer ): string {
		if ( $footer ) {
			echo '</form>';
			return Ui::button(
				$label,
				$variant,
				array(
					'type' => 'submit',
					'id'   => $id,
					'form' => $form,
				)
			);
		}
		echo wp_kses(
			'<p class="submit">' . Ui::button(
				$label,
				$variant,
				array(
					'type' => 'submit',
					'id'   => $id,
				)
			) . '</p>',
			Kses::admin()
		);
		echo '</form>';
		return '';
	}

	public static function names( Org $org, OrgUnit $unit, string $back, bool $footer = false ): string {
		$id = $unit->id;
		echo wp_kses( self::open( 'rooster_lms_unit_save', $org, 'rooster-lms-unit-names', 'rooster-lms-unit-names-form', $back ), Kses::admin() );
		echo wp_kses(
			Card::rows_html(
				array(
					Field::row(
						__( 'Name', 'rooster-lms' ),
						'<input type="text" class="regular-text" maxlength="190" id="rooster-lms-unit-name-' . (int) $id . '" name="names[' . (int) $id . ']" value="' . esc_attr( NameFields::value( TextObject::LOCATION, $id, $unit->name, 'name' ) ) . '"' . ( NameFields::edits_stored() ? ' required' : '' ) . ' />',
						'',
						array( 'for' => 'rooster-lms-unit-name-' . (int) $id )
					),
					Field::row(
						__( 'Address', 'rooster-lms' ),
						'<input type="text" class="regular-text" maxlength="255" id="rooster-lms-unit-address-' . (int) $id . '" name="addresses[' . (int) $id . ']" value="' . esc_attr( NameFields::value( TextObject::LOCATION, $id, $unit->address, 'address' ) ) . '" />',
						'',
						array( 'for' => 'rooster-lms-unit-address-' . (int) $id )
					),
				)
			),
			Kses::admin()
		);
		return self::submit( __( 'Save unit', 'rooster-lms' ), 'primary', 'rooster-lms-unit-names-save', 'rooster-lms-unit-names-form', $footer );
	}

	public static function move( Org $org, OrgUnit $unit, string $lang, string $back, bool $footer = false ): string {
		echo wp_kses( self::open( 'rooster_lms_unit_move', $org, 'rooster-lms-unit-move', 'rooster-lms-unit-move-form', $back ), Kses::admin() );
		echo '<input type="hidden" name="unit" value="' . esc_attr( (string) $unit->id ) . '" />';
		echo '<p><label for="rooster-lms-unit-move-parent">' . esc_html__( 'Move under', 'rooster-lms' ) . '</label><br /><select id="rooster-lms-unit-move-parent" name="parent">';
		$root    = Services::org_unit_repo()->root( $org->id );
		$current = null !== $root && $unit->parent_id === $root->id ? 0 : $unit->parent_id;
		foreach ( self::parent_options( $org, OrgTabs::move_targets( $org, $unit ), $lang ) as $value => $label ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $value, selected( $current, (int) $value, false ), esc_html( $label ) );
		}
		echo '</select></p>';
		printf(
			'<p><label for="rooster-lms-unit-move-position">%1$s</label><br /><input type="number" min="0" step="1" id="rooster-lms-unit-move-position" name="position" value="0" class="small-text" aria-describedby="rooster-lms-unit-move-position-help" /></p><p class="description" id="rooster-lms-unit-move-position-help">%2$s</p>',
			esc_html__( 'Position', 'rooster-lms' ),
			esc_html__( 'Its place among the units there: 1 = first, 0 = last.', 'rooster-lms' )
		);
		return self::submit( __( 'Move', 'rooster-lms' ), 'secondary', 'rooster-lms-unit-move-submit', 'rooster-lms-unit-move-form', $footer );
	}

	public static function type( Org $org, OrgUnit $unit, string $lang, string $back, bool $footer = false ): string {
		$parent  = Services::org_unit_repo()->get( $unit->parent_id );
		$choices = null === $parent ? array() : UnitLabels::child_types( $org, $parent );
		if ( count( $choices ) < 2 ) {
			return '';
		}
		echo '<h4>' . esc_html__( 'Type', 'rooster-lms' ) . '</h4>';
		echo wp_kses( self::open( 'rooster_lms_unit_type_save', $org, 'rooster-lms-unit-type', 'rooster-lms-unit-type-form', $back ), Kses::admin() );
		echo '<input type="hidden" name="unit" value="' . esc_attr( (string) $unit->id ) . '" />';
		echo '<p><label for="rooster-lms-unit-type-id">' . esc_html__( 'Type', 'rooster-lms' ) . '</label><br /><select id="rooster-lms-unit-type-id" name="type_id" aria-describedby="rooster-lms-unit-type-help">';
		foreach ( $choices as $type ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $type->id, selected( $unit->type_id, $type->id, false ), esc_html( UnitLabels::label( $org, $type->id, false, $lang ) ) );
		}
		echo '</select></p><p class="description" id="rooster-lms-unit-type-help">' . esc_html__( 'The new type must allow what the unit holds (members, a seat pool, managers) and the types of the units below it.', 'rooster-lms' ) . '</p>';
		return self::submit( __( 'Save type', 'rooster-lms' ), 'secondary', 'rooster-lms-unit-type-submit', 'rooster-lms-unit-type-form', $footer );
	}

	public static function parents( Org $org ): array {
		return array_values( array_filter( UnitLabels::units( $org->id, null, false, true ), static fn( OrgUnit $u ): bool => UnitLabels::has_children_types( $org, $u ) ) );
	}

	public static function parent_options( Org $org, array $units, string $lang ): array {
		$root = Services::org_unit_repo()->root( $org->id );
		$list = null === $root ? $units : array_merge( array( $root ), array_values( array_filter( $units, static fn( OrgUnit $u ): bool => ! $u->is_root() ) ) );
		$out  = array( 0 => (string) ( Services::org_repo()->names( array( $org->id ), $lang )[ $org->id ] ?? $org->name ) );
		foreach ( UnitLabels::options( $org->id, $list, $lang ) as $id => $label ) {
			if ( null === $root || $id !== $root->id ) {
				$out[ $id ] = $label;
			}
		}
		return $out;
	}

	private static function open( string $action, Org $org, string $css, string $id, string $back ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . ' class="' . esc_attr( $css ) . '">'
			. OrgHandlers::hidden_fields( $action, $org->id, 'structure' )
			. ( '' !== $back ? AdminPost::back_field( $back ) : '' );
	}

	private static function type_choice( Org $org, array $types, int $chosen, string $lang ): string {
		$html = '<p><label for="rooster-lms-unit-type">' . esc_html__( 'Type', 'rooster-lms' ) . '</label><br /><select id="rooster-lms-unit-type" name="type_id">'
			. '<option value="0">' . esc_html__( 'Choose a type', 'rooster-lms' ) . '</option>';
		foreach ( $types as $type ) {
			$html .= '<option value="' . esc_attr( (string) $type->id ) . '"' . selected( $chosen, $type->id, false ) . '>' . esc_html( UnitLabels::label( $org, $type->id, false, $lang ) ) . '</option>';
		}
		return $html . '</select></p>';
	}

	private static function add_pool( Org $org, array $types, int $type ): bool {
		if ( ! $org->settings->type_mode() ) {
			return UnitLabels::any_type_allows( $org, Level::ALLOWS_WALLET );
		}
		if ( $type > 0 ) {
			return UnitLabels::allows_type( $org, $type, Level::ALLOWS_WALLET );
		}
		foreach ( $types as $candidate ) {
			if ( $candidate->allows( Level::ALLOWS_WALLET ) ) {
				return true;
			}
		}
		return false;
	}
}
