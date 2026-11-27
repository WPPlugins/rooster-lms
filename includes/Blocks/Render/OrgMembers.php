<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\OrgContext;
use RoosterLMS\Blocks\OrgView;
use RoosterLMS\Blocks\Tables\PortalMembersTable;
use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Collate;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\ManagerTitles;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\MemberStatus;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\Registration;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\FieldStore;
use RoosterLMS\Orgs\Registration\SheetLayout;
use RoosterLMS\Orgs\StaffStatus;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\Orgs\UnitTypes;
use RoosterLMS\Spreadsheet\XlsxWriter;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OrgMembers {

	public const PER_PAGE = 50;

	public const GRID_MAX = 50;

	private static string $manager = '';

	private static function manager_label(): string {
		return '' !== self::$manager ? self::$manager : __( 'Manager', 'rooster-lms' );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$ctx = OrgView::open( 'org-members', $attributes, $block );
		if ( is_string( $ctx ) ) {
			return $ctx;
		}
		$org_id        = $ctx->org->id;
		self::$manager = ManagerTitles::role_label( MemberRole::MANAGER, $ctx->org );
		$table         = new PortalMembersTable( $org_id );
		$job_roles     = $table->job_roles();
		$units         = self::unit_view( $ctx );
		$regf            = self::fields_view( $ctx );
		$columns         = self::level_columns( $ctx, $units, $regf );
		$units['depths'] = array_values( array_filter( array_map( static fn( array $c ): int => $c['type'], $columns ) ) );
		$field_keys      = self::field_keys( $regf );
		$meter  = null === $ctx->units( 'manage' ) && null !== $ctx->org->seat_limit;
		$totals = Services::member_repo()->totals( $org_id, $ctx->scope, $meter );
		$table->with_known_members( $totals['members'] );
		$wide = $ctx->scope->is_site_wide();
		$multi = $table->multi_unit();

		$html  = '<div class="rooster-lms-org-members__head">';
		$html .= '<h3>' . esc_html__( 'Members', 'rooster-lms' ) . ' ' . Ui::badge( Format::number( $totals['members'] ), 'secondary' ) . '</h3>';
		$html   .= $meter ? self::seat_meter( $ctx->org->seat_limit, $totals['learners'] ) : '';
		$html   .= $multi && array() !== $units['selectable'] ? self::branch_button() : '';
		$html   .= '</div>';
		$html   .= DataTable::render( $table, $table->request_query() );
		$html   .= $multi ? self::multi_edit_dialog( $job_roles, $units, $wide, $regf ) : self::edit_dialog( $job_roles, $units, $wide, '', $regf );
		$html   .= $multi && array() !== $units['selectable'] ? self::branch_dialog( $units ) : '';
		$html   .= self::remove_dialogs( $table->deletes_accounts() );
		$html   .= self::register_grid( $ctx, $job_roles, $units, $wide, $multi, $regf, $columns );
		$html   .= self::import_form( $ctx, $job_roles, $units, $wide );
		$context = array(
			'edit'     => array(
				'open'   => false,
				'userId' => 0,
				'name'   => '',
				'roles'  => '',
			) + ( $multi ? self::multi_edit_context() : array() ),
			'remove'   => array(
				'userId' => 0,
				'name'   => '',
				'mode'   => 'remove',
			),
			'grid'     => array(
				'rows'   => array( self::grid_row( 1, $units['depths'], $multi && array() !== $columns && '' !== self::core_mode( $regf, 'also_at' ), $field_keys ) ),
				'next'   => 2,
				'report' => array(
					'lines' => array(),
					'rows'  => array(),
				),
			),
			'import'   => array(
				'rows'    => array(),
				'summary' => '',
				'hash'    => '',
				'ready'   => false,
				'values'  => false,
				'manages' => false,
				'teaches' => false,
				'missing' => '',
				'confirm' => false,
				'mode'    => '',
			),
			'register' => array( 'result' => '' ),
			'options'  => array(
				'jobRoles'  => self::options( $job_roles ),
				'locations' => self::options( array_intersect_key( $units['paths'], $units['selectable'] ) ),
				'units'     => (object) $units['map'],
				'levels'    => $units['levels'],
				'depths'    => $units['depths'],
				'fields'    => $regf,
				'max'       => self::GRID_MAX,
			),
			'labels'   => array(
				'outcomes'   => OrgView::outcome_labels(),
				'problems'   => OrgView::problem_labels( $org_id ),
				'roles'      => array(
					'learner'    => __( 'Learner', 'rooster-lms' ),
					'manager'    => self::manager_label(),
					'instructor' => __( 'Instructor', 'rooster-lms' ),
					'reporter'   => __( 'Reporter', 'rooster-lms' ),
				),
				/* translators: %s: number of rows with example addresses (example.com and the like) that are skipped. */
				'examples'   => __( 'Example rows skipped: %s', 'rooster-lms' ),
				/* translators: 1: outcome label, 2: number of rows. */
				'total'      => __( '%1$s: %2$s', 'rooster-lms' ),
				'registered' => __( 'The member was saved.', 'rooster-lms' ),
				/* translators: %s: a list of outcomes with numbers. */
				'imported'   => __( 'Import finished. %s', 'rooster-lms' ),
				'fixFields'  => __( 'Check the marked fields first.', 'rooster-lms' ),
				'gridFull'   => __( 'The grid holds 50 rows; import a file for more.', 'rooster-lms' ),
				'gridEmpty'  => __( 'Fill in at least one row.', 'rooster-lms' ),
				/* translators: %s: row number in the grid. */
				'rowNumber'  => __( 'Row %s', 'rooster-lms' ),
				/* translators: %s: the titles of the file's columns that were not read, separated by commas. */
				'ignored'    => __( 'Columns not read: %s', 'rooster-lms' ),
				/* translators: %s: rows of the file with the units of their Manages / Teaches columns that name no unit, e.g. "Row 3: Manages Nowhere". */
				'leftOut'    => __( 'Not carried into the grid (no unit of that name): %s', 'rooster-lms' ),
			),
		);
		if ( array() !== $field_keys ) {
			$context['edit']   += array(
				'fieldValues'  => (object) array(),
				'fieldsLoaded' => false,
			);
			$context['labels'] += array(
				'yes' => __( 'Yes', 'rooster-lms' ),
				'no'  => __( 'No', 'rooster-lms' ),
			);
		}
		if ( $multi ) {
			$context['options'] += array(
				'multiUnit' => true,
				'whole'     => $units['whole'],
			);
			$context['branch']  = array(
				'result' => '',
				'good'   => false,
				'state'  => null,
			);
			$context['labels'] += array(
				/* translators: %s: the name of a unit, e.g. "Hotel Blue / Kitchen". */
				'branchAdded' => __( 'Added to %s.', 'rooster-lms' ),
				'branchNone'  => __( 'No member of this organisation has this e-mail or username.', 'rooster-lms' ),
				/* translators: %s: the names of units, separated by commas. */
				'alsoAt'      => __( '+ %s', 'rooster-lms' ),
				'pickUnit'    => __( 'Choose at least one unit.', 'rooster-lms' ),
			);
		}
		return OrgView::wrap( 'org-members', $block, $ctx, $html, $context );
	}

	public static function seat_meter( ?int $limit, int $learners ): string {
		if ( null === $limit ) {
			return '';
		}
		$pct     = $limit > 0 ? (int) floor( 100 * $learners / $limit ) : 100;
		$variant = $learners >= $limit ? 'destructive' : ( $pct >= 90 ? 'warning' : 'success' );
		/* translators: 1: seats used, 2: seat limit, 3: percentage used. */
		$text = sprintf( __( 'Seats: %1$s / %2$s (%3$s used)', 'rooster-lms' ), Format::number( $learners ), Format::number( $limit ), Format::percent( min( 100, $pct ) ) );
		return '<p class="rooster-lms-org-members__seats" data-seats="' . esc_attr( (string) $learners ) . '" data-limit="' . esc_attr( (string) $limit ) . '">' . Ui::badge( $text, $variant ) . '</p>';
	}

	private static function options( array $names ): array {
		$out = array();
		foreach ( $names as $id => $name ) {
			$out[] = array(
				'id'   => (int) $id,
				'name' => (string) $name,
			);
		}
		return $out;
	}

	public static function grid_row( int $key, array $depths = array(), bool $multi = false, array $fields = array() ): array {
		$row = array(
			'key'           => $key,
			'first_name'    => '',
			'last_name'     => '',
			'email'         => '',
			'job_role_id'   => '0',
			'location_id'   => '0',
			'is_manager'    => false,
			'is_instructor' => false,
			'status'        => '',
			'active_until'  => '',
			'bad'           => (object) array(),
			'message'       => '',
		);
		foreach ( $depths as $depth ) {
			$row[ 'unit_' . (int) $depth ] = '0';
		}
		if ( $multi ) {
			$row['extra_ids'] = array();
		}
		foreach ( $fields as $field ) {
			$row[ $field ] = '';
		}
		return $row;
	}

	private static function fields_view( OrgContext $ctx ): array {
		$lang = Switcher::current();
		$view = FieldStore::view( $ctx->org, $lang, FieldSet::hidden_root( $ctx->org->id ), false );
		foreach ( $view['fields'] as $i => $row ) {
			if ( 'select' === ( $row['kind'] ?? '' ) && empty( $row['ordered'] ) && ! empty( $row['options'] ) ) {
				$view['fields'][ $i ]['options'] = Collate::sort( $row['options'], static fn( array $o ): string => (string) $o['label'], $lang );
			}
		}
		return array(
			'place'  => (string) $view['place'],
			'fields' => array_values( $view['fields'] ),
		);
	}

	private static function entries( array $regf, string $entry ): array {
		return array_values( array_filter( (array) ( $regf['fields'] ?? array() ), static fn( array $row ): bool => ( $row['entry'] ?? '' ) === $entry ) );
	}

	private static function field_keys( array $regf ): array {
		return array_map( static fn( array $row ): string => 'x' . (int) $row['id'], self::entries( $regf, 'field' ) );
	}

	private static function core_mode( array $regf, string $core ): string {
		if ( 'email' === $core ) {
			return 'required';
		}
		foreach ( self::entries( $regf, 'core' ) as $row ) {
			if ( ( $row['core'] ?? '' ) === $core ) {
				return (string) $row['mode'];
			}
		}
		return '';
	}

	private static function level_columns( OrgContext $ctx, array $units, array $regf ): array {
		$levels = self::entries( $regf, 'level' );
		if ( array() === $levels || $units['max'] < 1 ) {
			return array();
		}
		$place = FieldSet::PLACE_REQUIRED === ( $regf['place'] ?? '' );
		if ( ! $units['per_level'] ) {
			$required = false;
			foreach ( $levels as $row ) {
				$required = $required || 'required' === $row['mode'];
			}
			return array(
				'location_id' => array(
					'label'    => 1 === count( $levels ) ? (string) $levels[0]['label'] : UnitLabels::depth_label( $ctx->org->id, 1 ),
					'type'     => 0,
					'required' => $place || $required,
					'names'    => array_intersect_key( $units['names'], $units['selectable'] ),
				),
			);
		}
		$out = array();
		foreach ( $levels as $row ) {
			$type  = (int) ( $row['type'] ?? $row['depth'] ?? 0 );
			$names = array();
			foreach ( $units['list'] as $unit ) {
				if ( ( $units['map'][ $unit->id ]['type'] ?? 0 ) === $type ) {
					$names[ $unit->id ] = $unit->depth >= 2 ? ( $units['paths'][ $unit->id ] ?? $unit->name ) : ( $units['names'][ $unit->id ] ?? $unit->name );
				}
			}
			if ( $type < 1 || array() === $names ) {
				continue;
			}
			$out[ 'unit_' . $type ] = array(
				'label'    => (string) $row['label'],
				'type'     => $type,
				'required' => 'required' === $row['mode'] || ( array() === $out && $place ),
				'names'    => $names,
			);
		}
		return $out;
	}

	private static function field_control( array $row, string $attrs ): string {
		$name = 'x' . (int) $row['id'];
		switch ( (string) $row['kind'] ) {
			case 'select':
				$html = '<option value="">' . esc_html__( 'None', 'rooster-lms' ) . '</option>';
				foreach ( (array) ( $row['options'] ?? array() ) as $opt ) {
					$html .= '<option value="' . esc_attr( (string) $opt['key'] ) . '" data-opt="' . esc_attr( (string) (int) $opt['id'] ) . '">' . esc_html( (string) $opt['label'] ) . '</option>';
				}
				return '<select class="rooster-lms-select" name="' . esc_attr( $name ) . '"' . $attrs . '>' . $html . '</select>';
			case 'yesno':
				return '<select class="rooster-lms-select" name="' . esc_attr( $name ) . '"' . $attrs . '><option value="">' . esc_html__( 'Not specified', 'rooster-lms' ) . '</option><option value="1">' . esc_html__( 'Yes', 'rooster-lms' ) . '</option><option value="0">' . esc_html__( 'No', 'rooster-lms' ) . '</option></select>';
			case 'date':
				$min = '' !== (string) ( $row['min'] ?? '' ) ? (string) $row['min'] : '1900-01-01';
				$max = '' !== (string) ( $row['max'] ?? '' ) ? (string) $row['max'] : '2100-12-31';
				return '<input class="rooster-lms-input" type="date" name="' . esc_attr( $name ) . '" min="' . esc_attr( $min ) . '" max="' . esc_attr( $max ) . '"' . $attrs . '>';
			case 'number':
				return '<input class="rooster-lms-input" type="text" inputmode="decimal" name="' . esc_attr( $name ) . '" maxlength="24" autocomplete="off"' . $attrs . '>';
			default:
				$max = max( 1, min( 190, (int) ( $row['max'] ?? 190 ) ) );
				return '<input class="rooster-lms-input" type="text" name="' . esc_attr( $name ) . '" maxlength="' . esc_attr( (string) $max ) . '" autocomplete="off"' . $attrs . '>';
		}
	}

	private static function field_cell( string $kind ): string {
		if ( in_array( $kind, array( 'select', 'yesno' ), true ) ) {
			return 'select';
		}
		return 'date' === $kind ? 'date' : 'text';
	}

	private static function edit_fields( array $regf ): string {
		$fields = self::entries( $regf, 'field' );
		if ( array() === $fields ) {
			return '';
		}
		$star = ' <abbr class="rooster-lms-required" title="' . esc_attr__( 'required', 'rooster-lms' ) . '">*</abbr>';
		$html = '';
		foreach ( $fields as $row ) {
			$id    = (int) $row['id'];
			$elem  = 'rooster-lms-edit-x' . $id;
			$help  = '' !== (string) ( $row['help'] ?? '' ) ? '<span class="rooster-lms-field__help" id="' . esc_attr( $elem . '-help' ) . '">' . esc_html( (string) $row['help'] ) . '</span>' : '';
			$attrs = ' id="' . esc_attr( $elem ) . '" data-rl-field="' . esc_attr( (string) $id ) . '"' . ( '' !== $help ? ' aria-describedby="' . esc_attr( $elem . '-help' ) . '"' : '' );
			$html .= '<p class="rooster-lms-field" data-field-id="' . esc_attr( (string) $id ) . '"><label class="rooster-lms-field__label" for="' . esc_attr( $elem ) . '">' . esc_html( (string) $row['label'] ) . ( 'required' === $row['mode'] ? $star : '' ) . '</label>'
				. self::field_control( $row, $attrs ) . $help
				. '<span class="rooster-lms-org-members__parked" hidden data-rl-parked="' . esc_attr( (string) $id ) . '">'
				. '<span class="rooster-lms-field__help">' . esc_html__( 'Kept aside: another member already has this value.', 'rooster-lms' ) . ' <strong data-rl-parked-value></strong></span> '
				. '<button type="button" class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" data-field-id="' . esc_attr( (string) $id ) . '" data-wp-on--click="actions.restoreField">' . esc_html__( 'Restore', 'rooster-lms' ) . '</button></span></p>';
		}
		return '<fieldset class="rooster-lms-fieldset rooster-lms-org-members__fields"><legend>' . esc_html__( 'Registration fields', 'rooster-lms' ) . '</legend>' . $html . '</fieldset>';
	}

	private static function unit_view( OrgContext $ctx ): array {
		$org_id = $ctx->org->id;
		$lang   = Switcher::current();
		$list   = UnitLabels::units( $org_id, $ctx->unit_scope );
		$names  = UnitLabels::names( $list, $lang );
		$paths  = array() === $list ? array() : Services::org_unit_repo()->path_labels( array_keys( $names ), Strings::writes_stored( $lang ) ? '' : $lang );
		$max    = UnitLabels::depth_count( $org_id );
		$base   = array() === $list ? 1 : min( array_map( static fn( OrgUnit $u ): int => $u->depth, $list ) );
		$indent = array();
		$map    = array();
		$typed  = $ctx->org->settings->type_mode();
		foreach ( $list as $unit ) {
			$indent[ $unit->id ] = $unit->depth - $base;
			$map[ $unit->id ]    = array(
				'parent'  => $unit->parent_id,
				'depth'   => $unit->depth,
				'type'    => $typed ? $unit->type_id : $unit->depth,
				'members' => UnitLabels::allows_unit( $org_id, $unit, Level::ALLOWS_MEMBERS ),
			);
		}
		$levels = array();
		for ( $depth = 1; $depth <= $max; $depth++ ) {
			$levels[] = array(
				'depth'    => $depth,
				'singular' => UnitLabels::depth_label( $org_id, $depth ),
			);
		}
		$per_level = $max >= 2;
		return array(
			'list'       => $list,
			'names'      => $names,
			'paths'      => $paths,
			'tree'       => UnitLabels::options( $org_id, $list, $lang, Level::ALLOWS_MEMBERS, true ),
			'indent'     => $indent,
			'selectable' => UnitLabels::selectable( $org_id, $list, Level::ALLOWS_MEMBERS ),
			'whole'      => null === $ctx->unit_scope,
			'max'        => $max,
			'per_level'  => $per_level,
			'label'      => $per_level || $max < 1 ? __( 'Unit', 'rooster-lms' ) : UnitLabels::depth_label( $org_id, 1 ),
			'levels'     => $levels,
			'depths'     => $per_level ? range( min( max( 1, $base ), $max ), $max ) : array(),
			'map'        => $map,
		);
	}

	private static function edit_dialog( array $job_roles, array $units, bool $wide, string $units_field = '', array $regf = array() ): string {
		$statuses = array();
		foreach ( MemberStatus::cases() as $case ) {
			$statuses[ $case->slug() ] = StaffStatus::label( $case->slug() );
		}
		$disabled = array_keys( array_diff_key( $units['tree'], $units['selectable'] ) );
		$place    = $units['max'] < 1 || '' !== $units_field ? '' : self::select( 'location_id', $units['label'], ( $units['whole'] ? array( 0 => __( 'None', 'rooster-lms' ) ) : array() ) + $units['tree'], '0', 'rooster-lms-edit-location', '', $disabled, $units['indent'] );
		$fields   = '<p class="rooster-lms-org-members__edit-name" data-wp-text="context.edit.name"></p>'
			. '<div class="rooster-lms-form-row">'
			. self::select( 'job_role_id', __( 'Job role', 'rooster-lms' ), array( 0 => __( 'None', 'rooster-lms' ) ) + $job_roles, '0', 'rooster-lms-edit-job-role' )
			. $place
			. '</div>' . $units_field . '<div class="rooster-lms-form-row">'
			. self::select( 'status', __( 'Staff status', 'rooster-lms' ), $statuses, MemberStatus::ACTIVE->slug(), 'rooster-lms-edit-status' )
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-edit-until">' . esc_html__( 'Active until', 'rooster-lms' ) . '</label>'
			. '<input class="rooster-lms-input" type="date" id="rooster-lms-edit-until" name="active_until" min="2000-01-01" max="2100-12-31"></p>'
			. '</div><fieldset class="rooster-lms-fieldset rooster-lms-org-members__roles"><legend>' . esc_html__( 'Roles', 'rooster-lms' ) . '</legend>'
			. self::toggle( 'is_instructor', __( 'Instructor', 'rooster-lms' ), 'rooster-lms-edit-instructor-tip', true )
			. ( $wide ? self::toggle( 'is_manager', self::manager_label(), 'rooster-lms-edit-manager-tip', true ) : '' )
			. self::role_tips( 'rooster-lms-edit', $wide )
			. '</fieldset>' . self::edit_fields( $regf );
		return '<dialog class="rooster-lms rooster-lms-dialog" id="rooster-lms-member-edit" aria-labelledby="rooster-lms-member-edit-title">'
			. '<form method="post" class="rooster-lms-org-members__edit" data-wp-on--submit="actions.saveMember">'
			. '<div class="rooster-lms-dialog__header"><h2 id="rooster-lms-member-edit-title">' . esc_html__( 'Edit member', 'rooster-lms' ) . '</h2></div>'
			. '<div class="rooster-lms-dialog__body">' . $fields . '</div>'
			. '<div class="rooster-lms-dialog__footer">'
			. '<button type="button" class="rooster-lms-button rooster-lms-button--outline" data-wp-on--click="actions.cancelEdit">' . esc_html__( 'Cancel', 'rooster-lms' ) . '</button>'
			. '<button type="submit" class="rooster-lms-button wp-element-button" data-wp-bind--disabled="context.busy">' . esc_html__( 'Save', 'rooster-lms' ) . '</button>'
			. '</div></form></dialog>';
	}

	private static function multi_edit_dialog( array $job_roles, array $units, bool $wide, array $regf = array() ): string {
		if ( $units['max'] < 1 ) {
			return self::edit_dialog( $job_roles, $units, $wide, '', $regf );
		}
		$options = '';
		foreach ( $units['tree'] as $id => $label ) {
			$depth    = (int) ( $units['indent'][ $id ] ?? 0 );
			$options .= '<option value="' . esc_attr( (string) $id ) . '"' . ( isset( $units['selectable'][ $id ] ) ? '' : ' disabled' ) . ( $depth > 0 ? ' data-depth="' . esc_attr( (string) $depth ) . '"' : '' ) . '>' . esc_html( $label ) . '</option>';
		}
		$field = '<div class="rooster-lms-org-members__units">'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-edit-units">' . esc_html__( 'Units', 'rooster-lms' ) . '</label>'
			. '<select class="rooster-lms-select" multiple name="unit_ids" id="rooster-lms-edit-units" aria-describedby="rooster-lms-edit-units-help" data-wp-bind--required="!context.edit.noneAllowed" data-wp-on--change="actions.pickUnits">' . $options . '</select></p>'
			. '<fieldset class="rooster-lms-fieldset rooster-lms-org-members__primary" hidden data-wp-bind--hidden="!context.edit.units.length"><legend>' . esc_html__( 'Main unit', 'rooster-lms' ) . '</legend>'
			. '<template data-wp-each--unit="context.edit.units" data-wp-each-key="context.unit.id">' . \RoosterLMS\UI\Ui::check( '<input type="radio" name="primary_unit" data-wp-bind--value="context.unit.id" data-wp-bind--checked="context.unit.primary" data-wp-on--change="actions.pickPrimary">', '<span data-wp-text="context.unit.name"></span>', array( 'markup' => 'lms' ) ) . '</template>'
			. '</fieldset>'
			. '<p class="rooster-lms-field__help" id="rooster-lms-edit-units-help"><span hidden data-wp-bind--hidden="!context.edit.noneAllowed">' . esc_html__( 'Choose no unit to place the member at the organisation itself.', 'rooster-lms' ) . '</span> ' . esc_html__( 'The main unit comes first in lists and reports.', 'rooster-lms' ) . '</p>'
			. '</div>';
		return self::edit_dialog( $job_roles, $units, $wide, $field, $regf );
	}

	private static function multi_edit_context(): array {
		return array(
			'units'       => array(),
			'before'      => array(),
			'primary'     => 0,
			'noneAllowed' => false,
		);
	}

	private static function branch_button(): string {
		return '<p class="rooster-lms-org-members__branch"><button type="button" class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" data-wp-on--click="actions.openBranch">' . esc_html__( 'Add someone from another branch', 'rooster-lms' ) . '</button></p>';
	}

	private static function branch_dialog( array $units ): string {
		$disabled = array_keys( array_diff_key( $units['tree'], $units['selectable'] ) );
		$body     = '<p>' . esc_html__( 'Place a member of this organisation who works in another branch at one of your units as well. Their other units stay as they are.', 'rooster-lms' ) . '</p>'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-branch-identifier">' . esc_html__( 'E-mail address or username', 'rooster-lms' ) . '</label>'
			. '<input class="rooster-lms-input" type="text" id="rooster-lms-branch-identifier" name="identifier" maxlength="100" autocomplete="off" required></p>'
			. self::select( 'unit_id', __( 'Unit', 'rooster-lms' ), $units['tree'], (string) (int) array_key_first( $units['selectable'] ), 'rooster-lms-branch-unit', ' required', $disabled, $units['indent'] )
			. '<p class="rooster-lms-message" role="status" data-wp-text="context.branch.result" data-wp-class--is-good="context.branch.good" data-wp-bind--data-state="context.branch.state"></p>';
		return '<dialog class="rooster-lms rooster-lms-dialog" id="rooster-lms-member-branch" aria-labelledby="rooster-lms-member-branch-title">'
			. '<form method="post" class="rooster-lms-org-members__branch-form" data-wp-on--submit="actions.addFromBranch">'
			. '<div class="rooster-lms-dialog__header"><h2 id="rooster-lms-member-branch-title">' . esc_html__( 'Add someone from another branch', 'rooster-lms' ) . '</h2></div>'
			. '<div class="rooster-lms-dialog__body">' . $body . '</div>'
			. '<div class="rooster-lms-dialog__footer">'
			. '<button type="button" class="rooster-lms-button rooster-lms-button--outline" data-wp-on--click="actions.closeBranch">' . esc_html__( 'Close', 'rooster-lms' ) . '</button>'
			. '<button type="submit" class="rooster-lms-button wp-element-button" data-wp-bind--disabled="context.busy">' . esc_html__( 'Add', 'rooster-lms' ) . '</button>'
			. '</div></form></dialog>';
	}

	private static function remove_dialogs( bool $deletes ): string {
		$html = OrgView::dialog(
			'rooster-lms-member-remove',
			__( 'Remove from the organisation', 'rooster-lms' ),
			'<p><strong data-wp-text="context.remove.name"></strong></p><p>' . esc_html__( 'The membership ends and the courses this organisation gave are taken back. The account and its progress stay.', 'rooster-lms' ) . '</p>',
			__( 'Remove', 'rooster-lms' ),
			'destructive',
			'actions.removeMember'
		);
		if ( $deletes ) {
			$html .= OrgView::dialog(
				'rooster-lms-member-delete',
				__( 'Delete account', 'rooster-lms' ),
				'<p><strong data-wp-text="context.remove.name"></strong></p><p>' . esc_html__( 'The membership ends and the account is deleted with its enrolments and progress. An account that belongs to another organisation or a protected account is only removed from this organisation.', 'rooster-lms' ) . '</p>',
				__( 'Delete account', 'rooster-lms' ),
				'destructive',
				'actions.removeMember'
			);
		}
		return $html;
	}

	private static function select( string $name, string $label, array $options, string $selected, string $id = '', string $attrs = '', array $disabled = array(), array $depths = array() ): string {
		$html = '';
		foreach ( $options as $value => $text ) {
			$depth = (int) ( $depths[ $value ] ?? 0 );
			$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value, $selected, false )
				. ( in_array( $value, $disabled, true ) ? ' disabled' : '' ) . ( $depth > 0 ? ' data-depth="' . esc_attr( (string) $depth ) . '"' : '' ) . '>' . esc_html( $text ) . '</option>';
		}
		return '<p class="rooster-lms-field"><label class="rooster-lms-field__label"' . ( '' !== $id ? ' for="' . esc_attr( $id ) . '"' : '' ) . '>' . esc_html( $label ) . '</label>'
			. '<select class="rooster-lms-select" name="' . esc_attr( $name ) . '"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . $attrs . '>' . $html . '</select></p>';
	}

	private static function role_hints(): array {
		return array(
			'is_instructor' => __( 'Instructors teach courses and grade their learners’ work.', 'rooster-lms' ),
			'is_manager'    => __( 'Managers open this portal and manage the organisation’s members, courses and reports.', 'rooster-lms' ),
		);
	}

	private static function role_tips( string $prefix, bool $wide ): string {
		$hints = self::role_hints();
		$html  = '<span class="screen-reader-text" id="' . esc_attr( $prefix . '-instructor-tip' ) . '">' . esc_html( $hints['is_instructor'] ) . '</span>';
		if ( $wide ) {
			$html .= '<span class="screen-reader-text" id="' . esc_attr( $prefix . '-manager-tip' ) . '">' . esc_html( $hints['is_manager'] ) . '</span>';
		}
		return $html;
	}

	private static function toggle( string $name, string $label, string $tip_id, bool $visible_label, string $attrs = '' ): string {
		$hint = self::role_hints()[ $name ] ?? '';
		return '<label class="rooster-lms-toggle" title="' . esc_attr( $hint ) . '">'
			. '<input class="rooster-lms-toggle__input" type="checkbox" role="switch" name="' . esc_attr( $name ) . '" value="1" aria-describedby="' . esc_attr( $tip_id ) . '"' . $attrs . '>'
			. '<span class="' . ( $visible_label ? 'rooster-lms-toggle__label' : 'screen-reader-text' ) . '">' . esc_html( $label ) . '</span></label>';
	}

	private static function on_existing( string $name, bool $wide, bool $add = false ): string {
		$choices = array(
			Registration::SKIP      => array( __( 'Skip', 'rooster-lms' ), __( 'Leave existing members of this organisation unchanged.', 'rooster-lms' ) ),
			Registration::OVERWRITE => array( __( 'Overwrite', 'rooster-lms' ), __( 'Update existing members of this organisation (never a protected account or another manager, and never your own manager role).', 'rooster-lms' ) ),
		);
		if ( $add ) {
			$choices[ Registration::ADD ] = array( __( 'Add', 'rooster-lms' ), __( 'Also make them a member here; their other memberships stay.', 'rooster-lms' ) );
		}
		if ( $add && $wide ) {
			$choices[ Registration::ADD_ALLOW ] = array( __( 'Add and allow several organisations', 'rooster-lms' ), __( 'As Add; for a manager of another organisation added here as a manager, several organisations are first allowed for their organisations and this one.', 'rooster-lms' ) );
		}
		if ( $wide ) {
			$choices[ Registration::MOVE ] = array( __( 'Move', 'rooster-lms' ), __( 'Also take accounts from another organisation: every membership they hold elsewhere ends (the preview shows how many).', 'rooster-lms' ) );
		}
		$html = '';
		foreach ( $choices as $value => $choice ) {
			$html .= \RoosterLMS\UI\Ui::check( '<input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . checked( Registration::SKIP, $value, false ) . '>', '<span><strong>' . esc_html( $choice[0] ) . '</strong> — ' . esc_html( $choice[1] ) . '</span>', array( 'markup' => 'lms' ) );
		}
		return '<fieldset class="rooster-lms-fieldset rooster-lms-org-members__existing"><legend>' . esc_html__( 'If the e-mail address already has an account', 'rooster-lms' ) . '</legend>' . $html . '</fieldset>';
	}

	private static function may_add( OrgContext $ctx, bool $wide ): bool {
		$user = get_current_user_id();
		return Registration::may_add_existing( $ctx->org->id, $wide ? \RoosterLMS\Domain\Actor::admin( $user ) : \RoosterLMS\Domain\Actor::manager( $user ) );
	}

	private static function register_grid( OrgContext $ctx, array $job_roles, array $units, bool $wide, bool $multi, array $regf, array $places ): string {
		$star     = ' <abbr class="rooster-lms-required" title="' . esc_attr__( 'required', 'rooster-lms' ) . '">*</abbr>';
		$req      = static fn( bool $on ): string => $on ? ' required aria-required="true"' : '';
		$options  = static function ( array $names ): string {
			$html = '<option value="0">' . esc_html__( 'None', 'rooster-lms' ) . '</option>';
			foreach ( $names as $id => $name ) {
				$html .= '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $name ) . '</option>';
			}
			return $html;
		};
		$statuses = '<option value="">' . esc_html__( 'Not specified', 'rooster-lms' ) . '</option>';
		foreach ( MemberStatus::cases() as $case ) {
			$statuses .= '<option value="' . esc_attr( $case->slug() ) . '">' . esc_html( StaffStatus::label( $case->slug() ) ) . '</option>';
		}
		$first  = (string) array_key_first( $places );
		$fields = array();
		foreach ( self::entries( $regf, 'field' ) as $row ) {
			$fields[ 'x' . (int) $row['id'] ] = $row;
		}
		$multi = $multi && array() !== $places && '' !== self::core_mode( $regf, 'also_at' );
		$columns  = array();
		$units_in = false;
		foreach ( (array) $regf['fields'] as $row ) {
			$entry = (string) ( $row['entry'] ?? '' );
			if ( 'core' === $entry && in_array( $row['core'], array( 'first_name', 'last_name' ), true ) ) {
				$columns[ $row['core'] ] = array( 'first_name' === $row['core'] ? __( 'First name', 'rooster-lms' ) : __( 'Last name', 'rooster-lms' ), 'required' === $row['mode'], 'text' );
			} elseif ( 'core' === $entry && 'email' === $row['core'] ) {
				$columns['email'] = array( __( 'E-mail address', 'rooster-lms' ), true, 'email' );
			} elseif ( 'core' === $entry && 'job_role' === $row['core'] ) {
				$columns['job_role_id'] = array( __( 'Job role', 'rooster-lms' ), 'required' === $row['mode'], 'select' );
			} elseif ( 'core' === $entry && 'also_at' === $row['core'] && $multi ) {
				$columns['extra_ids'] = array( __( 'Also at', 'rooster-lms' ), false, 'select' );
			} elseif ( 'level' === $entry && ! $units_in ) {
				$units_in = true;
				foreach ( $places as $field => $place ) {
					$columns[ $field ] = array( $place['label'], $place['required'], 'select' );
				}
			} elseif ( 'field' === $entry ) {
				$columns[ 'x' . (int) $row['id'] ] = array( (string) $row['label'], 'required' === $row['mode'], self::field_cell( (string) $row['kind'] ) );
			}
		}
		$columns += array( 'email' => array( __( 'E-mail address', 'rooster-lms' ), true, 'email' ) );
		if ( isset( $columns['extra_ids'] ) && '' !== $first ) {
			$keys = array_keys( $columns );
			if ( array_search( 'extra_ids', $keys, true ) < array_search( $first, $keys, true ) ) {
				$also = $columns['extra_ids'];
				unset( $columns['extra_ids'] );
				$at      = (int) array_search( (string) array_key_last( $places ), array_keys( $columns ), true );
				$columns = array_slice( $columns, 0, $at + 1, true ) + array( 'extra_ids' => $also ) + array_slice( $columns, $at + 1, null, true );
			}
		}
		$columns += array(
			'is_manager'    => array( self::manager_label(), false, 'toggle' ),
			'is_instructor' => array( __( 'Instructor', 'rooster-lms' ), false, 'toggle' ),
			'status'        => array( __( 'Status', 'rooster-lms' ), false, 'select' ),
			'active_until'  => array( __( 'Active until', 'rooster-lms' ), false, 'date' ),
		);
		if ( ! $wide ) {
			unset( $columns['is_manager'] );
		}
		$cell  = static function ( string $field, string $control ) use ( $columns ): string {
			$label = $columns[ $field ][0] . ( $columns[ $field ][1] ? ' *' : '' );
			return '<td class="rooster-lms-org-members__cell rooster-lms-org-members__cell--' . esc_attr( $columns[ $field ][2] ) . '" data-label="' . esc_attr( $label ) . '">' . $control . '</td>';
		};
		$bind  = static fn( string $field, string $bad, string $event ): string => ' data-field="' . esc_attr( $field ) . '" data-wp-bind--aria-invalid="context.row.bad.' . esc_attr( $bad ) . '" data-wp-on--' . $event . '="actions.gridInput"';
		$input = static fn( string $field, string $type, string $label, string $extra ): string => $cell(
			$field,
			'<input class="rooster-lms-input" type="' . esc_attr( $type ) . '" name="' . esc_attr( $field ) . '" aria-label="' . esc_attr( $label ) . '"'
				. ' data-wp-bind--value="context.row.' . esc_attr( $field ) . '"' . $bind( $field, $field, 'input' ) . $extra . '>'
		);
		$select = static fn( string $field, string $bad, string $label, string $extra, string $options ): string => $cell(
			$field,
			'<select class="rooster-lms-select" name="' . esc_attr( $field ) . '" aria-label="' . esc_attr( $label ) . '" data-wp-bind--value="context.row.' . esc_attr( $field ) . '"'
				. $bind( $field, $bad, 'change' ) . ' data-wp-run="callbacks.keepCombo"' . $extra . '>' . $options . '</select>'
		);
		$switch = static fn( string $field ): string => $cell(
			$field,
			self::toggle( $field, $columns[ $field ][0], 'rooster-lms-grid-' . ( 'is_manager' === $field ? 'manager' : 'instructor' ) . '-tip', false, ' data-field="' . esc_attr( $field ) . '" data-wp-bind--checked="context.row.' . esc_attr( $field ) . '" data-wp-on--change="actions.gridInput"' )
		);
		$field_cell = static function ( string $key, array $row ) use ( $cell, $bind, $req ): string {
			$kind  = (string) $row['kind'];
			$event = in_array( $kind, array( 'select', 'yesno' ), true ) ? 'change' : 'input';
			$attrs = ' aria-label="' . esc_attr( (string) $row['label'] ) . '" data-wp-bind--value="context.row.' . esc_attr( $key ) . '"' . $bind( $key, $key, $event )
				. ( 'change' === $event ? ' data-wp-run="callbacks.keepCombo"' : '' ) . $req( 'required' === $row['mode'] );
			return $cell( $key, self::field_control( $row, $attrs ) );
		};

		$head = '';
		$cols = '';
		$row  = '';
		foreach ( $columns as $field => $column ) {
			$head .= '<th scope="col">' . esc_html( $column[0] ) . ( $column[1] ? $star : '' ) . '</th>';
			$cols .= '<col class="rooster-lms-org-members__col--' . esc_attr( $column[2] ) . '">';
			if ( 'first_name' === $field || 'last_name' === $field ) {
				$row .= $input( $field, 'text', $column[0], ' maxlength="100" autocomplete="off"' . $req( $column[1] ) );
			} elseif ( 'email' === $field ) {
				$row .= $input( 'email', 'email', $column[0], ' maxlength="100" autocomplete="off" required aria-required="true"' );
			} elseif ( 'job_role_id' === $field ) {
				$row .= $select( 'job_role_id', 'job_role', $column[0], $req( $column[1] ), $options( $job_roles ) );
			} elseif ( isset( $places[ $field ] ) ) {
				$row .= $select( $field, 'location', $column[0], $req( $field === $first && FieldSet::PLACE_REQUIRED === $regf['place'] ), $options( $places[ $field ]['names'] ) );
			} elseif ( 'extra_ids' === $field ) {
				$also = '';
				foreach ( array_intersect_key( $units['paths'], $units['selectable'] ) as $id => $path ) {
					$also .= '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $path ) . '</option>';
				}
				$row .= $cell( 'extra_ids', '<select class="rooster-lms-select" multiple name="extra_ids" aria-label="' . esc_attr__( 'Also at', 'rooster-lms' ) . '" data-field="extra_ids" data-wp-bind--aria-invalid="context.row.bad.location" data-wp-on--change="actions.gridInput" data-wp-run="callbacks.keepCombo" data-wp-watch="callbacks.syncExtras">' . $also . '</select>' );
			} elseif ( isset( $fields[ $field ] ) ) {
				$row .= $field_cell( $field, $fields[ $field ] );
			} elseif ( 'is_manager' === $field || 'is_instructor' === $field ) {
				$row .= $switch( $field );
			} elseif ( 'status' === $field ) {
				$row .= $select( 'status', 'status', $column[0], '', $statuses );
			} elseif ( 'active_until' === $field ) {
				$row .= $input( 'active_until', 'date', $column[0], ' min="' . esc_attr( Clock::org_today( $ctx->org->id ) ) . '" max="2100-12-31"' );
			}
		}
		$head   = '<tr>' . $head . '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Remove row', 'rooster-lms' ) . '</span></th></tr>';
		$cols   = '<colgroup>' . $cols . '<col class="rooster-lms-org-members__col--remove"></colgroup>';
		$row    = '<tr data-wp-bind--data-invalid="context.row.message" data-wp-bind--title="context.row.message">' . $row
			. '<td class="rooster-lms-org-members__cell rooster-lms-org-members__cell--remove" data-label="' . esc_attr__( 'Member', 'rooster-lms' ) . '"><button type="button" class="rooster-lms-button rooster-lms-button--ghost rooster-lms-org-members__remove-row" data-wp-on--click="actions.removeGridRow" aria-label="' . esc_attr__( 'Remove this row', 'rooster-lms' ) . '">' . \RoosterLMS\Elementor\CourseSearch::icon( 'close' ) . '</button></td>'
			. '</tr>';
		$report = '<div class="rooster-lms-org-members__report" hidden data-wp-bind--hidden="!context.grid.report.lines.length">'
			. '<p class="rooster-lms-table__chips"><template data-wp-each--line="context.grid.report.lines" data-wp-each-key="context.line.key"><span class="rooster-lms-badge" data-wp-class--rooster-lms-badge--success="context.line.good" data-wp-text="context.line.text"></span> </template></p>'
			. '<div class="rooster-lms-table__scroll" hidden data-wp-bind--hidden="!context.grid.report.rows.length"><table class="rooster-lms-table rooster-lms-table--bare"><caption>' . esc_html__( 'Rows that were not created', 'rooster-lms' ) . '</caption><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Row', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'E-mail', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'Result', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'Details', 'rooster-lms' ) . '</th>'
			. '</tr></thead><tbody><template data-wp-each--line="context.grid.report.rows" data-wp-each-key="context.line.key"><tr>'
			. '<td data-wp-text="context.line.number"></td><td data-wp-text="context.line.email"></td><td data-wp-text="context.line.outcomeLabel"></td><td data-wp-text="context.line.problemsLabel"></td>'
			. '</tr></template></tbody></table></div></div>';
		return '<section class="rooster-lms-card rooster-lms-org-members__register-card"><div class="rooster-lms-card__header"><h3 class="rooster-lms-card__title">' . esc_html__( 'Register members', 'rooster-lms' ) . '</h3></div><div class="rooster-lms-card__body">'
			. '<form method="post" class="rooster-lms-org-members__register rooster-lms-stack" data-wp-on--submit="actions.registerBatch" novalidate>'
			. '<div class="rooster-lms-table__scroll" role="region" tabindex="0" aria-label="' . esc_attr__( 'Registration grid', 'rooster-lms' ) . '"><table class="rooster-lms-table rooster-lms-table--compact rooster-lms-org-members__grid' . ( $wide ? ' has-manager' : '' ) . '">' . $cols . '<thead>' . $head . '</thead><tbody>'
			. '<template data-wp-each--row="context.grid.rows" data-wp-each-key="context.row.key">' . $row . '</template>'
			. '</tbody></table></div>'
			. self::role_tips( 'rooster-lms-grid', $wide )
			. '<p class="rooster-lms-org-members__grid-actions"><button type="button" class="rooster-lms-button rooster-lms-button--outline" data-wp-on--click="actions.addGridRow">' . esc_html__( '+ Add row', 'rooster-lms' ) . '</button></p>'
			. self::on_existing( 'rl_grid_existing', $wide, self::may_add( $ctx, $wide ) )
			. '<p class="rooster-lms-field__help">' . esc_html__( 'Only members whose staff status is Active receive the welcome e-mail and the e-mails about new courses.', 'rooster-lms' ) . '</p>'
			. '<p><button type="submit" class="rooster-lms-button wp-element-button" data-wp-bind--disabled="context.busy">' . esc_html__( 'Register', 'rooster-lms' ) . '</button></p>'
			. '<p class="rooster-lms-message" role="status" data-wp-text="context.register.result"></p>'
			. '</form>' . $report . '</div></section>';
	}

	private static function import_form( OrgContext $ctx, array $job_roles, array $units, bool $wide ): string {
		$org_id = $ctx->org->id;
		$template = \RoosterLMS\Rest\DownloadRoute::url( 'staff_template', '/orgs/' . $org_id . '/staff-imports/template', array( 'lang' => Switcher::current() ) );
		$by_level = array();
		$example  = array();
		$first    = $units['list'][0] ?? null;
		foreach ( $units['list'] as $unit ) {
			$name = (string) ( $units['names'][ $unit->id ] ?? $unit->name );
			if ( ! in_array( $name, $by_level[ $unit->depth ] ?? array(), true ) ) {
				$by_level[ $unit->depth ][] = $name;
			}
			$parent = $example[ $unit->depth - 1 ] ?? null;
			if ( ! isset( $example[ $unit->depth ] ) && ( $unit === $first || ( null !== $parent && $parent->id === $unit->parent_id ) ) ) {
				$example[ $unit->depth ] = $unit;
			}
		}
		$layout  = SheetLayout::for( $ctx->org, Switcher::current(), FieldSet::hidden_root( $org_id ) );
		$by_key  = array();
		$type_on = $ctx->org->settings->type_mode();
		foreach ( $example as $unit ) {
			$type = UnitTypes::of( $ctx->org, $unit );
			$key  = null === $type ? '' : ( $type_on ? 't' . $type->id : 'd' . $unit->depth );
			if ( '' !== $key && ! isset( $by_key[ $key ] ) ) {
				$by_key[ $key ] = (string) ( $units['names'][ $unit->id ] ?? $unit->name );
			}
		}
		$assign = $units['max'] >= 1 && UnitLabels::any_type_allows( $org_id, Level::ALLOWS_MANAGERS );
		$path   = array() === $example ? '' : (string) ( $units['paths'][ $example[ max( array_keys( $example ) ) ]->id ] ?? '' );
		$spec   = array();
		foreach ( $layout->columns as $i => $column ) {
			$key    = $column['key'];
			$header = $column['header'];
			/* translators: %s: a column's header ("First name"). */
			$content = $column['required'] && 'email' !== $key ? sprintf( __( '%s (required)', 'rooster-lms' ), $header ) : $header;
			$sample  = '';
			switch ( $key ) {
				case 'first_name':
					$sample = 'Maria';
					break;
				case 'last_name':
					$sample = 'Papadopoulou';
					break;
				case 'email':
					$content = __( 'E-mail address (required)', 'rooster-lms' );
					$sample  = 'maria@example.com';
					break;
				case 'job_role':
					$sample = array() === $job_roles ? '' : (string) reset( $job_roles );
					break;
				case 'manager':
					$content = __( 'Manager (Yes / No)', 'rooster-lms' );
					$sample  = __( 'No', 'rooster-lms' );
					break;
				case 'instructor':
					$content = __( 'Instructor (Yes / No)', 'rooster-lms' );
					$sample  = __( 'No', 'rooster-lms' );
					break;
				case 'manages':
					$content = __( 'Manages (units, separated by |)', 'rooster-lms' );
					$sample  = $path;
					break;
				case 'teaches':
					$content = __( 'Teaches (units, separated by |)', 'rooster-lms' );
					break;
				case 'status':
					$content = __( 'Status (Active, Graduated, Inactive)', 'rooster-lms' );
					$sample  = StaffStatus::label( StaffStatus::ACTIVE );
					break;
				case 'active_until':
					$content = __( 'Active until (DD/MM/YYYY)', 'rooster-lms' );
					$sample  = '31/12/' . ( (int) gmdate( 'Y', Clock::timestamp() ) + 1 );
					break;
				default:
					if ( 'level' === $column['entry'] ) {
						$sample = $by_key[ $key ] ?? '';
					} elseif ( null !== $column['def'] && 'select' === $column['def']->kind ) {
						$first  = $column['def']->active_options()[0] ?? null;
						$sample = null === $first ? '' : (string) ( $first['shown'] ?? $first['label'] ?? '' );
					}
			}
			if ( ! $assign && ( 'manages' === $key || 'teaches' === $key ) ) {
				continue;
			}
			$spec[] = array( XlsxWriter::column_letter( $i ), $content, $sample );
		}
		$rows = '';
		foreach ( $spec as $line ) {
			$rows .= '<tr><td>' . esc_html( $line[0] ) . '</td><th scope="row">' . esc_html( $line[1] ) . '</th><td>' . esc_html( $line[2] ) . '</td></tr>';
		}
		$guide = DataTable::bare( array( __( 'Column', 'rooster-lms' ), __( 'Content', 'rooster-lms' ), __( 'Example', 'rooster-lms' ) ), $rows, 'rooster-lms-table--compact rooster-lms-org-members__columns', __( 'Columns of the staff file', 'rooster-lms' ) );
		$hints = '';
		if ( array() !== $job_roles ) {
			$hints .= '<p class="rooster-lms-field__help"><strong>' . esc_html__( 'Job roles of this organisation:', 'rooster-lms' ) . '</strong> ' . esc_html( implode( ', ', $job_roles ) ) . '</p>';
		}
		ksort( $by_level );
		foreach ( $by_level as $depth => $names ) {
			$hints .= '<p class="rooster-lms-field__help" data-level="' . esc_attr( (string) $depth ) . '"><strong>' . esc_html( UnitLabels::depth_phrase( $org_id, 'list', $depth ) ) . '</strong> ' . esc_html( implode( ', ', $names ) ) . '</p>';
		}
		$shown = static fn( string $key ): string => ' hidden data-wp-bind--hidden="!context.import.' . $key . '"';
		$table = '<div class="rooster-lms-table__scroll" hidden data-wp-bind--hidden="!context.import.rows.length"><table class="rooster-lms-table rooster-lms-report__table rooster-lms-org-members__preview"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Row', 'rooster-lms' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'E-mail', 'rooster-lms' ) . '</th>'
			. ( $units['max'] >= 1 ? '<th scope="col">' . esc_html( $units['label'] ) . '</th>' : '' )
			. ( $assign ? '<th scope="col"' . $shown( 'manages' ) . '>' . esc_html__( 'Manages', 'rooster-lms' ) . '</th><th scope="col"' . $shown( 'teaches' ) . '>' . esc_html__( 'Teaches', 'rooster-lms' ) . '</th>' : '' )
			. '<th scope="col">' . esc_html__( 'Result', 'rooster-lms' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Problems', 'rooster-lms' ) . '</th>'
			. '</tr></thead><tbody>'
			. '<template data-wp-each--row="context.import.rows" data-wp-each-key="context.row.key"><tr data-wp-bind--data-outcome="context.row.outcome">'
			. '<td data-wp-text="context.row.sheet_row"></td><td data-wp-text="context.row.email"></td>'
			. ( $units['max'] >= 1 ? '<td data-wp-text="context.row.unit"></td>' : '' )
			. ( $assign ? '<td' . $shown( 'manages' ) . ' data-wp-text="context.row.manages"></td><td' . $shown( 'teaches' ) . ' data-wp-text="context.row.teaches"></td>' : '' )
			. '<td data-wp-text="context.row.outcomeLabel"></td><td data-wp-text="context.row.problemsLabel"></td>'
			. '</tr></template></tbody></table></div>';
		return '<section class="rooster-lms-card rooster-lms-org-members__import-card"><div class="rooster-lms-card__header"><h3 class="rooster-lms-card__title">' . esc_html__( 'Import staff', 'rooster-lms' ) . '</h3></div><div class="rooster-lms-card__body">'
			. '<p>' . esc_html__( 'Upload an Excel (.xlsx) or CSV file with one member per row. Check the preview, then import, or correct the rows in the registration grid.', 'rooster-lms' )
			. ' <a class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" href="' . esc_url( $template ) . '">' . esc_html__( 'Download the template', 'rooster-lms' ) . '</a></p>'
			. $guide
			. '<p class="rooster-lms-field__help">' . esc_html__( 'The import finds each column by the hidden first row of the template, else by its header, in any site language; keep that row hidden and in place. The Instructions and Lists sheets of the template show what each column accepts.', 'rooster-lms' ) . '</p>'
			. $hints
			. '<form method="post" enctype="multipart/form-data" class="rooster-lms-org-members__import" data-wp-on--submit="actions.previewImport">'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-import-file">' . esc_html__( 'File', 'rooster-lms' ) . '</label> <input class="rooster-lms-input" id="rooster-lms-import-file" type="file" name="file" accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" data-wp-on--change="actions.resetImport"></p>'
			. self::on_existing( 'rl_import_existing', $wide, self::may_add( $ctx, $wide ) )
			. '<div class="rooster-lms-notice rooster-lms-notice--warning rooster-lms-org-members__missing" hidden data-wp-bind--hidden="!context.import.missing"><p><strong>' . esc_html__( 'No column for:', 'rooster-lms' ) . '</strong> <span data-wp-text="context.import.missing"></span></p>'
			. '<p class="rooster-lms-field" hidden data-wp-bind--hidden="!context.import.confirm"><label><input type="checkbox" name="confirm_columns" value="1"> ' . esc_html__( 'Import anyway: these fields stay as they are for the people in the file', 'rooster-lms' ) . '</label></p></div>'
			. '<p class="rooster-lms-org-members__import-actions"><button type="submit" class="rooster-lms-button rooster-lms-button--secondary" data-wp-bind--disabled="context.busy">' . esc_html__( 'Preview', 'rooster-lms' ) . '</button> '
			. '<button type="button" class="rooster-lms-button wp-element-button" hidden data-wp-bind--hidden="!context.import.ready" data-wp-bind--disabled="context.busy" data-wp-on--click="actions.applyImport">' . esc_html__( 'Import', 'rooster-lms' ) . '</button> '
			. '<button type="button" class="rooster-lms-button rooster-lms-button--outline" hidden data-wp-bind--hidden="!context.import.values" data-wp-on--click="actions.importToGrid">' . esc_html__( 'Correct in the grid', 'rooster-lms' ) . '</button></p>'
			. '</form>'
			. '<p class="rooster-lms-org-members__summary" data-wp-text="context.import.summary"></p>'
			. $table . '</div></section>';
	}
}
