<?php

namespace RoosterLMS\Blocks;

defined( 'ABSPATH' ) || exit;

final class OrgView {

	public static function open( string $name, array $attributes, ?\WP_Block $block, bool $manage = true ) {
		if ( get_current_user_id() <= 0 ) {
			return '<div ' . Markup::wrapper( $name, $block ) . '>' . Markup::login_prompt( __( 'Log in to see your organisation.', 'rooster-lms' ) ) . '</div>';
		}
		Interactivity::no_page_cache();
		$ctx = OrgContext::resolve( isset( $attributes['orgId'] ) ? max( 0, (int) $attributes['orgId'] ) : 0 );
		if ( null === $ctx ) {
			return '<div ' . Markup::wrapper( $name, $block ) . '>' . Markup::notice( self::no_org_message() ) . '</div>';
		}
		if ( ! ( $ctx->allows_block( $name ) ?? ( $manage ? $ctx->manage : $ctx->reports ) ) ) {
			return '<div ' . Markup::wrapper( $name, $block ) . '>' . Markup::notice( __( 'You may not manage this organisation.', 'rooster-lms' ) ) . '</div>';
		}
		return $ctx;
	}

	public static function no_org_message(): string {
		$scope = \RoosterLMS\Orgs\OrgScope::for_user( get_current_user_id() );
		return OrgContext::picks_org( $scope )
			? __( 'Choose an organisation.', 'rooster-lms' )
			: __( 'You have no organisation to manage.', 'rooster-lms' );
	}

	public static function wrap( string $name, ?\WP_Block $block, OrgContext $ctx, string $body, array $context = array() ): string {
		Interactivity::org_config();
		BlockRegistry::enqueue_view_module( $name );
		$context = array_merge(
			array(
				'orgId'    => $ctx->org->id,
				'busy'     => false,
				'error'    => '',
				'notice'   => '',
				'confirm'  => array(
					'open'  => false,
					'text'  => '',
					'token' => '',
				),
				'pending'  => null,
				'messages' => self::messages(),
			),
			$context
		);
		$wrapper = Markup::wrapper(
			$name,
			$block,
			array(
				'data-wp-interactive' => Interactivity::ORG_STORE,
				'data-org'            => $ctx->org->id,
			)
		);
		return '<div ' . $wrapper . ' ' . wp_interactivity_data_wp_context( $context ) . '>' . $body . self::status() . '</div>';
	}

	public static function status(): string {
		return '<div class="rooster-lms-org__confirm rooster-lms-notice rooster-lms-notice--warning" hidden data-wp-bind--hidden="!context.confirm.open">'
			. '<p data-wp-text="context.confirm.text"></p>'
			. '<p><button type="button" class="rooster-lms-button wp-element-button" data-wp-on--click="actions.confirmYes" data-wp-bind--disabled="context.busy">' . esc_html__( 'Confirm', 'rooster-lms' ) . '</button> '
			. '<button type="button" class="rooster-lms-button rooster-lms-button--outline" data-wp-on--click="actions.confirmNo">' . esc_html__( 'Cancel', 'rooster-lms' ) . '</button></p>'
			. '</div>'
			. '<p class="rooster-lms-message rooster-lms-org__notice rooster-lms-notice rooster-lms-notice--success" role="status" aria-live="polite" data-wp-text="context.notice"></p>'
			. '<p class="rooster-lms-message rooster-lms-org__error rooster-lms-notice rooster-lms-notice--destructive" role="alert" data-wp-text="context.error"></p>';
	}

	public static function dialog( string $id, string $title, string $body, string $confirm, string $variant, string $action, bool $type_to_confirm = false ): string {
		$heading = $id . '-title';
		$html    = '<dialog class="rooster-lms rooster-lms-dialog" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $heading ) . '">'
			. '<form method="dialog">'
			. '<div class="rooster-lms-dialog__header"><h2 id="' . esc_attr( $heading ) . '">' . esc_html( $title ) . '</h2></div>'
			. '<div class="rooster-lms-dialog__body">' . $body;
		if ( $type_to_confirm ) {
			$field = $id . '-typed';
			$html .= '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="' . esc_attr( $field ) . '">' . esc_html__( 'Type the name to confirm', 'rooster-lms' ) . ' <strong data-wp-text="context.typeName"></strong></label>'
				. '<input class="rooster-lms-input" type="text" id="' . esc_attr( $field ) . '" autocomplete="off" data-wp-on--input="actions.typeConfirm" data-wp-bind--value="context.typed" /></p>';
		}
		$html .= '</div><div class="rooster-lms-dialog__footer">'
			. '<button type="submit" value="cancel" formnovalidate class="rooster-lms-button rooster-lms-button--outline">' . esc_html__( 'Cancel', 'rooster-lms' ) . '</button>'
			. '<button type="submit" value="confirm" class="rooster-lms-button rooster-lms-button--' . esc_attr( 'destructive' === $variant ? 'destructive' : 'primary' ) . '" data-wp-on--click="' . esc_attr( $action ) . '"'
			. ( $type_to_confirm ? ' data-wp-bind--disabled="!state.typedMatches"' : '' ) . '>' . esc_html( $confirm ) . '</button>'
			. '</div></form></dialog>';
		return $html;
	}

	public static function enqueue_store(): void {
		Interactivity::org_config();
		foreach ( array( 'org-job-roles', 'org-members', 'org-locations' ) as $name ) {
			if ( array() !== BlockRegistry::view_module_ids( $name ) ) {
				BlockRegistry::enqueue_view_module( $name );
				return;
			}
		}
	}

	public static function button( string $action, string $label, string $extra = '', bool $primary = true ): string {
		return '<button type="button" class="rooster-lms-button' . ( $primary ? ' wp-element-button' : ' rooster-lms-button--secondary' ) . '" data-wp-on--click="' . esc_attr( $action ) . '"'
			. ' data-wp-bind--disabled="context.busy" data-wp-bind--aria-busy="context.busy"' . $extra . '>' . esc_html( $label ) . '</button>';
	}

	public static function messages(): array {
		return array_merge(
			Interactivity::messages(),
			array(
				'saved'    => __( 'Saved.', 'rooster-lms' ),
				'working'  => __( 'Working…', 'rooster-lms' ),
				/* translators: 1: number of course assignments that would be removed, 2: number of learners. */
				'confirm'  => __( 'This change removes course assignments: %1$s, from learners: %2$s. Confirm to go on.', 'rooster-lms' ),
				'queued'   => __( 'The change is large: it runs in the background. This page shows when it is done.', 'rooster-lms' ),
				'done'     => __( 'Done.', 'rooster-lms' ),
				'failed'   => __( 'The background job did not finish. Please try again.', 'rooster-lms' ),
				'noChange' => __( 'Nothing to save: no change was made.', 'rooster-lms' ),
				'noFile'   => __( 'Choose a file first.', 'rooster-lms' ),
				'removed'  => __( 'Removed.', 'rooster-lms' ),
			)
		);
	}

	public static function outcome_labels(): array {
		return array(
			'created'          => __( 'New account', 'rooster-lms' ),
			'updated'          => __( 'Member updated', 'rooster-lms' ),
			'unchanged'        => __( 'No change', 'rooster-lms' ),
			'exists_elsewhere' => __( 'This e-mail address belongs to an account that you cannot manage', 'rooster-lms' ),
			'protected'        => __( 'This e-mail address belongs to an account that you cannot manage', 'rooster-lms' ),
			'own_manager'      => __( 'You cannot remove your own manager role', 'rooster-lms' ),
			'invalid'          => __( 'Not imported: check the fields', 'rooster-lms' ),
			'skipped'          => __( 'Skipped: already a member', 'rooster-lms' ),
			'moved'            => __( 'Moved here from another organisation', 'rooster-lms' ),
			'added'            => __( 'Added: also a member of this organisation now', 'rooster-lms' ),
		);
	}

	public static function problem_labels( int $org_id = 0 ): array {
		$labels = array(
			'email'         => __( 'E-mail address', 'rooster-lms' ),
			'first_name'    => __( 'First name', 'rooster-lms' ),
			'last_name'     => __( 'Last name', 'rooster-lms' ),
			'job_role'      => __( 'Job role', 'rooster-lms' ),
			'location'      => \RoosterLMS\Orgs\UnitLabels::depth_label( $org_id, 1 ),
			'status'        => __( 'Staff status', 'rooster-lms' ),
			'active_until'  => __( 'Active until', 'rooster-lms' ),
			'duplicate'     => __( 'The same e-mail address appears twice in the file', 'rooster-lms' ),
			'seats'         => __( 'The organisation has no free seat', 'rooster-lms' ),
			'unit_seats'    => __( 'The seat pool of this unit is full', 'rooster-lms' ),
			'manager'       => __( 'The manager role was not given: only site administrators give it', 'rooster-lms' ),
			'unit'          => __( 'This unit does not take members', 'rooster-lms' ),
			'scope'         => __( 'Outside the units you manage', 'rooster-lms' ),
			'manages'       => __( 'Manages', 'rooster-lms' ),
			'teaches'       => __( 'Teaches', 'rooster-lms' ),
			'assign'        => __( 'The role could not be given', 'rooster-lms' ),
			'several_units' => __( 'Several units, but this organisation places each member at one unit', 'rooster-lms' ),
			'also_at'       => __( 'Also at: a unit of that name was not found', 'rooster-lms' ),
			'placement'     => __( 'The member could not be placed at a unit', 'rooster-lms' ),
		);
		$labels += array(
			'member_elsewhere'  => __( 'Not added: an organisation this person belongs to does not allow several organisations', 'rooster-lms' ),
			'shared_person'     => __( 'Names not changed: this person also belongs to another organisation (a site administrator changes them)', 'rooster-lms' ),
			'multi_org_allowed' => __( 'Several organisations are now allowed for this organisation and the person\'s organisations', 'rooster-lms' ),
			/* translators: %s: number of memberships in other organisations that a move ends (the preview of a moved row). */
			'ends'              => __( 'memberships ended elsewhere: %s', 'rooster-lms' ),
		);
		$depths = \RoosterLMS\Orgs\UnitLabels::depth_count( $org_id );
		for ( $depth = 1; $depth <= $depths; $depth++ ) {
			$labels[ 'level_' . $depth ] = \RoosterLMS\Orgs\UnitLabels::depth_label( $org_id, $depth );
		}
		return $labels + self::regf_labels( $org_id );
	}

	public static function regf_labels( int $org_id ): array {
		$labels = array(
			'place'              => __( 'Unit: the member must be placed at a unit', 'rooster-lms' ),
			'branches'           => __( 'The unit cells name units on different branches', 'rooster-lms' ),
			'ambiguous'          => __( 'Several units match: add the missing level or a unit path', 'rooster-lms' ),
			'path'               => __( 'Unit path: no unit of that path was found', 'rooster-lms' ),
			'header_ambiguous'   => __( 'This column header matches several fields', 'rooster-lms' ),
			'job_role_ambiguous' => __( 'Several job roles have this name', 'rooster-lms' ),
		);
		$org    = $org_id > 0 ? \RoosterLMS\Domain\Services::org_repo()->get( $org_id ) : null;
		if ( null === $org ) {
			return $labels;
		}
		$lang = \RoosterLMS\I18n\Switcher::current();
		$lang = \RoosterLMS\I18n\Names::match( $lang ) === \RoosterLMS\I18n\Names::match( \RoosterLMS\I18n\Names::default_language() ) ? '' : $lang;
		$set  = \RoosterLMS\Orgs\Registration\FieldSet::of( $org, $lang );
		foreach ( $set->levels() as $def ) {
			$name = $def->shown();
			/* translators: %s: a unit type's name ("Department"). */
			$labels[ 'level.t' . $def->type_id ] = sprintf( __( '%s: required', 'rooster-lms' ), $name );
			/* translators: %s: a unit type's name ("Department"). */
			$labels[ 'unit.t' . $def->type_id ] = sprintf( __( '%s: no unit of that name', 'rooster-lms' ), $name );
		}
		foreach ( $set->fields() as $def ) {
			$name                           = $def->shown();
			$labels[ 'x' . $def->id ]       = $name;
			/* translators: %s: a registration field's name ("Employee number"). */
			$labels[ 'x' . $def->id . '.kind' ] = sprintf( __( '%s: not a valid value', 'rooster-lms' ), $name );
			/* translators: %s: a registration field's name ("Employee number"). */
			$labels[ 'x' . $def->id . '.unique' ] = sprintf( __( '%s: another member already has this value', 'rooster-lms' ), $name );
		}
		return $labels;
	}
}
