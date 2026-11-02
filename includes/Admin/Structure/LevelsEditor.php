<?php

namespace RoosterLMS\Admin\Structure;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\OrgHandlers;
use RoosterLMS\Admin\OrgTabs;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\Tables\StaticTable;
use RoosterLMS\Blocks\Render\OrgStructure;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Collate;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\Levels;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgUnitService;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\Rest\LevelsController;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class LevelsEditor {

	private function __construct( private string $back, private string $here, private string $page = '' ) {}

	private array $submits = array();

	private function submit( string $label, string $id, string $form, string $variant = 'secondary', array $attrs = array() ): string {
		if ( '' !== $this->page ) {
			$this->submits[] = Ui::button(
				$label,
				$variant,
				array(
					'type' => 'submit',
					'id'   => $id,
					'form' => $form,
				) + $attrs
			);
			return '';
		}
		return '<p class="submit">' . Ui::button(
			$label,
			$variant,
			array(
				'type' => 'submit',
				'id'   => $id,
			) + $attrs
		) . '</p>';
	}

	public static function render( Org $org, string $back, string $page = '' ): void {
		$editor = new self( $back, '' !== $back ? $back : self::tab_url( $org ), $page );
		$editor->template_mapping( $org, $editor->here );
		if ( $org->settings->type_mode() ) {
			$editor->types_panel( $org );
		} else {
			$editor->levels_panel( $org );
		}
		$editor->structure_settings( $org );
	}

	private static function tab_url( Org $org ): string {
		return EditLanguage::link(
			AdminModule::page_url(
				AdminModule::ORGS_SLUG,
				array(
					'action' => 'edit',
					'org'    => $org->id,
					'tab'    => 'structure',
				)
			)
		);
	}

	private function open( string $action, Org $org, string $css ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( str_ends_with( $css, '-form' ) ? $css : $css . '-form' ) . '" class="' . esc_attr( $css ) . '">'
			. OrgHandlers::hidden_fields( $action, $org->id, 'structure' )
			. ( '' !== $this->back ? AdminPost::back_field( $this->back ) : '' );
	}

	private function screen_link( Org $org ): string {
		return '' !== $this->back || '' !== $this->page ? '' : OrgTabs::screen_link( AdminModule::LEVELS_SLUG, $org, __( 'Open in the Levels list', 'rooster-lms' ) );
	}

	private function panel_open( Org $org, string $card, string $id, string $css, string $heading, string $sentence = '', array $opts = array() ): void {
		if ( '' !== $this->page ) {
			if ( in_array( $card, array( 'levels', 'types' ), true ) && '' === $this->back ) {
				$opts['actions'] = OrgTabs::screen_action( AdminModule::LEVELS_SLUG, $org, __( 'Open in the Levels list', 'rooster-lms' ) );
			}
			Card::open( $this->page, $card, $opts );
			echo '<div class="' . esc_attr( $css ) . '">';
			return;
		}
		echo '<div id="' . esc_attr( $id ) . '" class="' . esc_attr( $css ) . '">';
		echo '<h2>' . esc_html( $heading ) . '</h2>';
		echo wp_kses( $this->screen_link( $org ), Kses::admin() );
		if ( '' !== $sentence ) {
			echo '<p class="description">' . esc_html( $sentence ) . '</p>';
		}
	}

	private function panel_close(): void {
		echo '</div>';
		if ( '' !== $this->page ) {
			if ( array() !== $this->submits ) {
				Card::footer();
				echo wp_kses( implode( ' ', $this->submits ), Kses::admin() );
				$this->submits = array();
			}
			Card::close();
		}
	}

	private function structure_settings( Org $org ): void {
		$settings = $org->settings;
		$may      = Services::orgs()->may_switch_multi_org( $org->id, \RoosterLMS\Domain\Actor::admin( get_current_user_id() ), ! $settings->multi_org );
		$this->panel_open( $org, 'structure_settings', 'rooster-lms-structure-settings', 'rooster-lms-structure-settings', __( 'Structure settings', 'rooster-lms' ) );
		echo wp_kses( $this->open( 'rooster_lms_structure_settings', $org, 'rooster-lms-structure-settings-form' ), Kses::admin() );
		echo '<input type="hidden" name="multi_unit_shown" value="1" />';
		echo wp_kses( '<p>' . Ui::check( '<input type="checkbox" name="multi_unit" value="1"' . checked( $settings->multi_unit, true, false ) . ' />', esc_html__( 'Members can be placed at several units (for example two hotels)', 'rooster-lms' ) ) . '</p>', Kses::admin() );
		if ( $may ) {
			echo '<input type="hidden" name="multi_org_shown" value="1" />';
			echo wp_kses( '<p>' . Ui::check( '<input type="checkbox" name="multi_org" value="1"' . checked( $settings->multi_org, true, false ) . ' />', esc_html__( 'Members can also belong to other organisations', 'rooster-lms' ) ) . '</p>', Kses::admin() );
		} else {
			echo wp_kses( '<p>' . Ui::check( '<input type="checkbox" disabled="disabled" aria-describedby="rooster-lms-multi-org-help"' . checked( $settings->multi_org, true, false ) . ' />', esc_html__( 'Members can also belong to other organisations', 'rooster-lms' ) ) . '</p>', Kses::admin() );
			echo '<p class="description" id="rooster-lms-multi-org-help">' . esc_html__( 'Switched on and off by site administrators', 'rooster-lms' ) . '</p>';
		}
		if ( $settings->multi_unit ) {
			echo '<p class="description">' . esc_html__( 'A member placed at several units is counted at each of them; the organisation counts them once.', 'rooster-lms' ) . '</p>';
		}
		echo wp_kses( $this->submit( __( 'Save settings', 'rooster-lms' ), 'rooster-lms-structure-settings-save', 'rooster-lms-structure-settings-form' ), Kses::admin() );
		echo '</form>';
		$this->panel_close();
	}

	private static function template_label( array $template, string $lang ): string {
		return \RoosterLMS\Orgs\TemplateMapping::option_label( (string) ( $template['key'] ?? '' ), $template, $lang );
	}

	private function convert_form( Org $org, string $mode ): void {
		$types = 'types' === $mode;
		echo '<h3 class="rooster-admin-card__subtitle">' . esc_html( $types ? __( 'Unit types', 'rooster-lms' ) : __( 'Levels', 'rooster-lms' ) ) . '</h3>';
		echo '<p class="description">' . esc_html( $types ? __( 'Unit types let a unit contain several kinds of unit (a Valley holding a Lodge of Perfection and a Chapter of Rose Croix) and each top unit its own chain. Each level becomes a type with the same words and flags.', 'rooster-lms' ) : __( 'Back to levels: possible only while the types form one chain (each type contains at most the next one).', 'rooster-lms' ) ) . '</p>';
		echo wp_kses( $this->open( 'rooster_lms_types_save', $org, 'rooster-lms-structure-convert' ), Kses::admin() );
		echo '<input type="hidden" name="mode" value="' . esc_attr( $mode ) . '" />';
		echo wp_kses(
			$this->submit(
				$types ? __( 'Use unit types', 'rooster-lms' ) : __( 'Use levels again', 'rooster-lms' ),
				'rooster-lms-structure-convert-' . $mode,
				'rooster-lms-structure-convert-form',
				'secondary',
				array( 'data-rooster-lms-confirm' => $types ? __( 'Use unit types? Each level becomes a type with the same words and flags; you can then let a unit contain several kinds of unit.', 'rooster-lms' ) : __( 'Use levels again? This works only while the types form one chain (each type contains at most the next one).', 'rooster-lms' ) )
			),
			Kses::admin()
		);
		echo '</form>';
	}

	private function types_panel( Org $org ): void {
		$lang  = NameFields::edits_stored() ? Names::default_language() : NameFields::language();
		$flags = array(
			'members'   => array( __( 'Members', 'rooster-lms' ), __( 'People can belong to units of this level.', 'rooster-lms' ) ),
			'catalogue' => array( __( 'Catalogue', 'rooster-lms' ), __( 'Units of this level can have courses of their own.', 'rooster-lms' ) ),
			'managers'  => array( __( 'Managers', 'rooster-lms' ), __( 'Units of this level can have their own managers, instructors and reporters.', 'rooster-lms' ) ),
			'wallet'    => array( __( 'Seat pool', 'rooster-lms' ), __( 'Units of this level can have a seat pool: the most learners they may hold.', 'rooster-lms' ) ),
		);
		$all   = array();
		foreach ( $org->settings->types() as $type ) {
			$all[ $type->id ] = UnitLabels::label( $org, $type->id, false, $lang );
		}
		$all    = Collate::texts( $all, Names::display_language() );
		$titles = \RoosterLMS\Orgs\UnitTypes::manager_titles( $org, $lang );
		$rows   = array();
		foreach ( $org->settings->types() as $type ) {
			$rows[] = StaticTable::row_of( self::type_row( (string) $type->id, $type, $all[ $type->id ], UnitLabels::label( $org, $type->id, true, $lang ), $all, $flags, $titles[ $type->id ] ?? array( '', '' ) ) );
		}
		$rows[]  = StaticTable::row_of( self::type_row( 'new', null, '', '', $all, $flags ) );
		$columns = array(
			new Column( 'singular', __( 'Singular', 'rooster-lms' ), false, 'start', false ),
			new Column( 'plural', __( 'Plural', 'rooster-lms' ), false, 'start', false ),
			new Column( 'manager', __( 'Manager title', 'rooster-lms' ), false, 'start', false ),
			new Column( 'icon', __( 'Icon', 'rooster-lms' ), false, 'start', false ),
			new Column( 'allows', __( 'Units may have', 'rooster-lms' ), false, 'start', false ),
			new Column( 'children', __( 'May contain', 'rooster-lms' ), false, 'start', false ),
			new Column( 'top', __( 'At the top', 'rooster-lms' ), false, 'start', false ),
			new Column( 'remove', __( 'Remove', 'rooster-lms' ), false, 'start', false, width: 'sm' ),
		);
		$this->panel_open( $org, 'types', 'rooster-lms-types', 'rooster-lms-levels-panel rooster-lms-types-panel', __( 'Types', 'rooster-lms' ), __( 'Types name the kinds of unit of this organisation and what each may contain: e.g. a Valley may contain a Lodge of Perfection and a Chapter of Rose Croix. Each type says what its units may have: members, a catalogue of their own, managers of their own, a seat pool.', 'rooster-lms' ) );
		echo wp_kses( $this->open( 'rooster_lms_types_save', $org, 'rooster-lms-types-form' ), Kses::admin() );
		DataTable::display(
			new StaticTable(
				'admin.org-types',
				$columns,
				$rows,
				array(
					'class'   => 'rooster-lms-levels rooster-lms-types',
					'caption' => __( 'Types', 'rooster-lms' ),
					'mode'    => 'none',
					'cap'     => AdminModule::ORGS_CAP,
					'base'    => $this->here,
				)
			)
		);
		echo '<dl class="rooster-lms-types-flags">';
		foreach ( $flags as $key => list( $label, $help ) ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd id="' . esc_attr( 'rooster-lms-types-flag-' . $key . '-help' ) . '">' . esc_html( $help ) . '</dd>';
		}
		echo '</dl>';
		echo '<p class="description" id="rooster-lms-types-icon-help">' . esc_html__( 'A Dashicons name without the "dashicons-" prefix, such as welcome-learn-more. Leave empty for none.', 'rooster-lms' ) . ' ' . esc_html__( 'The last row adds a type; it can be chosen in “May contain” once it is saved.', 'rooster-lms' ) . '</p>';
		echo '<p class="description" id="rooster-lms-types-key-help">' . esc_html__( 'The slug is made from the singular name and follows it until you change it by hand. Units keep their type whatever the slug.', 'rooster-lms' ) . '</p>';
		echo '<p class="description" id="rooster-lms-types-manager-help">' . esc_html__( 'What the manager of a unit of this type is called, e.g. Head teacher / Head teachers or Department head / Department heads. Leave empty for “Manager”.', 'rooster-lms' ) . '</p>';
		$neutral = \RoosterLMS\Orgs\ManagerTitles::neutral( $lang );
		foreach ( array(
			'unit_word'    => array( __( 'Unit word', 'rooster-lms' ), __( 'What this organisation calls its units in lists and filters, e.g. Body / Bodies. Leave both empty for “Unit / Units”.', 'rooster-lms' ) ),
			'cohort_word'  => array( __( 'Cohort word', 'rooster-lms' ), __( 'What this organisation calls its cohorts, e.g. Intake year / Intake years. Leave both empty to keep the plugin’s own words.', 'rooster-lms' ) ),
			'top_word'     => array( __( 'What this organisation is', 'rooster-lms' ), __( 'The word for the organisation itself, e.g. Programme / Programmes or Hotel / Hotels: the portal’s header shows it. Leave both empty for “Organisation / Organisations”.', 'rooster-lms' ) ),
			/* translators: %s: the neutral manager title, e.g. "Manager". */
			'manager_word' => array( __( 'Title of the organisation’s managers', 'rooster-lms' ), sprintf( __( 'What the managers of the whole organisation are called, e.g. Group director / Group directors or Country director / Country directors. Leave both empty for “%s”.', 'rooster-lms' ), $neutral['singular'] ) ),
		) as $name => list( $legend, $help ) ) {
			echo '<fieldset class="rooster-lms-types-word" aria-describedby="' . esc_attr( 'rooster-lms-types-' . $name . '-help' ) . '"><legend>' . esc_html( $legend ) . '</legend>';
			foreach ( array(
				'singular' => __( 'Singular', 'rooster-lms' ),
				'plural'   => __( 'Plural', 'rooster-lms' ),
			) as $form => $label ) {
				$id = 'rooster-lms-types-' . $name . '-' . $form;
				printf(
					'<label for="%1$s">%2$s</label> <input type="text" id="%1$s" name="%3$s" value="%4$s" maxlength="%5$d" class="regular-text" /> ',
					esc_attr( $id ),
					esc_html( $label ),
					esc_attr( $name . '[' . $form . ']' ),
					esc_attr( (string) ( \RoosterLMS\Orgs\UnitTypes::word( $org, $name, 'plural' === $form, $lang ) ?? '' ) ),
					(int) Level::MAX_LABEL
				);
			}
			echo '<p class="description" id="' . esc_attr( 'rooster-lms-types-' . $name . '-help' ) . '">' . esc_html( $help ) . '</p></fieldset>';
		}
		echo wp_kses( $this->submit( __( 'Save types', 'rooster-lms' ), 'rooster-lms-types-save', 'rooster-lms-types-form' ), Kses::admin() );
		echo '</form>';

		$payload = LevelsController::payload( $org->id, Names::display_language() );
		echo '<h3 class="rooster-admin-card__subtitle">' . esc_html__( 'Apply a template', 'rooster-lms' ) . '</h3>';
		echo wp_kses( $this->open( 'rooster_lms_levels_save', $org, 'rooster-lms-levels-template' ), Kses::admin() );
		echo '<p><label for="rooster-lms-levels-template">' . esc_html__( 'Structure template', 'rooster-lms' ) . '</label><br /><select id="rooster-lms-levels-template" name="template" required aria-describedby="rooster-lms-types-template-help"><option value="">' . esc_html__( 'Choose a template', 'rooster-lms' ) . '</option>';
		foreach ( (array) $payload['templates'] as $template ) {
			printf( '<option value="%1$s">%2$s</option>', esc_attr( (string) $template['key'] ), esc_html( self::template_label( $template, $lang ) ) );
		}
		echo '</select></p><p class="description" id="rooster-lms-types-template-help">' . esc_html__( 'The template\'s types replace these. With units, you choose first which of its types each of your types becomes.', 'rooster-lms' ) . '</p>';
		echo wp_kses( $this->submit( __( 'Apply template', 'rooster-lms' ), 'rooster-lms-levels-apply', 'rooster-lms-levels-template-form' ), Kses::admin() );
		echo '</form>';
		$this->convert_form( $org, 'levels' );
		$this->panel_close();
	}

	private static function type_row( string $slot, ?\RoosterLMS\Orgs\UnitType $type, string $singular, string $plural, array $all, array $flags, array $titles = array( '', '' ) ): string {
		$field = 'types[' . $slot . ']';
		$base  = 'rooster-lms-type-' . $slot;
		$fresh = null === $type;
		/* translators: 1: a column of the Types table ("Singular", "Members"), 2: a type's name, or "new type". */
		$named = static fn( string $what ): string => sprintf( __( '%1$s, %2$s', 'rooster-lms' ), $what, $fresh ? __( 'new type', 'rooster-lms' ) : $singular );
		$html  = '<tr data-type="' . esc_attr( $slot ) . '">';
		foreach ( array(
			'singular' => array( __( 'Singular', 'rooster-lms' ), $singular ),
			'plural'   => array( __( 'Plural', 'rooster-lms' ), $plural ),
		) as $key => list( $label, $value ) ) {
			$html .= sprintf(
				'<td><label class="screen-reader-text" for="%1$s">%2$s</label><input type="text" id="%1$s" name="%3$s" value="%4$s" maxlength="%5$d" class="regular-text"%6$s />%7$s</td>',
				esc_attr( $base . '-' . $key ),
				esc_html( $named( $label ) ),
				esc_attr( $field . '[' . $key . ']' ),
				esc_attr( $value ),
				Level::MAX_LABEL,
				$fresh ? '' : ' required',
				'singular' === $key ? self::key_field( $field, $base, $type, $named ) . ( $fresh ? ' ' . ( Ui::kit_badge( __( 'New type', 'rooster-lms' ), 'secondary' ) ?? '<span class="rooster-lms-badge">' . esc_html__( 'New type', 'rooster-lms' ) . '</span>' ) : '' ) : ''
			);
		}
		$html .= '<td class="rooster-lms-types__manager">';
		foreach ( array(
			'manager_singular' => array( __( 'Manager title, singular', 'rooster-lms' ), $titles[0] ),
			'manager_plural'   => array( __( 'Manager title, plural', 'rooster-lms' ), $titles[1] ),
		) as $key => list( $label, $value ) ) {
			$html .= sprintf(
				'<label class="screen-reader-text" for="%1$s">%2$s</label><input type="text" id="%1$s" name="%3$s" value="%4$s" maxlength="%5$d" class="regular-text" placeholder="%6$s" aria-describedby="rooster-lms-types-manager-help" />',
				esc_attr( $base . '-' . $key ),
				esc_html( $named( $label ) ),
				esc_attr( $field . '[' . $key . ']' ),
				esc_attr( $value ),
				Level::MAX_LABEL,
				esc_attr( 'manager_singular' === $key ? __( 'e.g. Head teacher', 'rooster-lms' ) : __( 'e.g. Head teachers', 'rooster-lms' ) )
			);
		}
		$html .= '</td>';
		$icon  = null === $type ? '' : $type->icon;
		$html .= sprintf(
			'<td><label class="screen-reader-text" for="%1$s">%2$s</label><input type="text" id="%1$s" name="%3$s" value="%4$s" maxlength="64" pattern="[a-z0-9_\-]*" class="medium-text code" autocomplete="off" aria-describedby="rooster-lms-types-icon-help" />%5$s</td>',
			esc_attr( $base . '-icon' ),
			esc_html( $named( __( 'Icon', 'rooster-lms' ) ) ),
			esc_attr( $field . '[icon]' ),
			esc_attr( $icon ),
			''
		);
		$bits  = UnitLabels::flag_names();
		$mask  = null === $type ? Level::ALLOWS_MEMBERS | Level::ALLOWS_MANAGERS : $type->flags;
		$html .= '<td class="rooster-lms-levels__allows"><fieldset class="rooster-lms-levels__flags"><legend class="screen-reader-text">' . esc_html( $named( __( 'Units may have', 'rooster-lms' ) ) ) . '</legend>';
		foreach ( $flags as $key => list( $label ) ) {
			$html .= sprintf(
				'<label for="%1$s"><input type="checkbox" id="%1$s" name="%2$s" value="%3$s"%4$s aria-describedby="%6$s" /> %5$s</label>',
				esc_attr( $base . '-' . $key ),
				esc_attr( $field . '[flags][]' ),
				esc_attr( $key ),
				checked( ( $mask & $bits[ $key ] ) === $bits[ $key ], true, false ),
				esc_html( $label ),
				esc_attr( 'rooster-lms-types-flag-' . $key . '-help' )
			);
		}
		$html .= '</fieldset></td><td><fieldset class="rooster-lms-levels__flags"><legend class="screen-reader-text">' . esc_html( $named( __( 'May contain', 'rooster-lms' ) ) ) . '</legend>';
		foreach ( $all as $child => $label ) {
			$html .= sprintf(
				'<label for="%1$s"><input type="checkbox" id="%1$s" name="%2$s" value="%3$d"%4$s /> %5$s</label>',
				esc_attr( $base . '-child-' . $child ),
				esc_attr( $field . '[children][]' ),
				$child,
				checked( null !== $type && in_array( $child, $type->children, true ), true, false ),
				esc_html( $label )
			);
		}
		$html .= '</fieldset></td>';
		$html .= sprintf(
			'<td><label for="%1$s"><input type="checkbox" id="%1$s" name="%2$s" value="1"%3$s /> <span class="screen-reader-text">%4$s</span></label></td>',
			esc_attr( $base . '-top' ),
			esc_attr( $field . '[top]' ),
			checked( null !== $type && $type->top, true, false ),
			esc_html( $named( __( 'May sit at the top (directly under the organisation)', 'rooster-lms' ) ) )
		);
		$html .= '<td>' . ( $fresh ? '' : Ui::check( '<input type="checkbox" id="' . esc_attr( $base . '-remove' ) . '" name="' . esc_attr( $field . '[remove]' ) . '" value="1" />', esc_html__( 'Remove this type', 'rooster-lms' ) ) ) . '</td>';
		return $html . '</tr>';
	}

	private static function key_field( string $field, string $base, ?\RoosterLMS\Orgs\UnitType $type, callable $named ): string {
		return sprintf(
			'<label class="rooster-lms-types__key" for="%1$s"><span class="screen-reader-text">%2$s</span><span class="rooster-lms-types__key-caption" aria-hidden="true">%3$s</span><input type="text" id="%1$s" name="%4$s" value="%5$s" maxlength="64" class="medium-text code" autocomplete="off" spellcheck="false" dir="ltr" placeholder="%6$s" aria-describedby="rooster-lms-types-key-help" /></label>',
			esc_attr( $base . '-key' ),
			esc_html( $named( __( 'Slug', 'rooster-lms' ) ) ),
			esc_html__( 'Slug', 'rooster-lms' ),
			esc_attr( $field . '[key]' ),
			esc_attr( null === $type ? '' : $type->key ),
			esc_attr__( 'made from the name', 'rooster-lms' )
		);
	}

	private function template_mapping( Org $org, string $here ): void {
		$key       = Request::key( 'apply_template' );
		$templates = '' === $key ? array() : Levels::templates();
		if ( ! isset( $templates[ $key ] ) ) {
			return;
		}
		$lang = Names::display_language();
		try {
			$step = \RoosterLMS\Orgs\TemplateMapping::step( $org, $key, \RoosterLMS\Domain\Actor::admin( get_current_user_id() ), $lang );
		} catch ( \RoosterLMS\Domain\DomainError $e ) {
			unset( $e );
			return;
		}
		$select = static function ( string $name, string $chosen, string $label ) use ( $step ): string {
			$html = '<select name="' . esc_attr( $name ) . '" aria-label="' . esc_attr( $label ) . '"><option value="">' . esc_html__( 'Choose a type', 'rooster-lms' ) . '</option>';
			foreach ( $step['choices'] as $value => $text ) {
				$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( $chosen, (string) $value, false ) . '>' . esc_html( $text ) . '</option>';
			}
			return $html . '</select>';
		};
		/* translators: %s: a structure template's name, already in quotes. */
		$heading = sprintf( __( 'Apply %s: choose the new types', 'rooster-lms' ), '“' . (string) $templates[ $key ]['label'] . '”' );
		$this->panel_open(
			$org,
			'template_map',
			'rooster-lms-template-map',
			'rooster-lms-template-map',
			$heading,
			__( 'Each level or type of this organisation becomes one of the template\'s types. The units that do not fit as proposed are listed below with a choice of their own. Nothing changes until you apply.', 'rooster-lms' ),
			array(
				'title' => $heading,
				'pin'   => false,
			)
		);
		echo wp_kses( $this->open( 'rooster_lms_levels_save', $org, 'rooster-lms-template-map-form' ), Kses::admin() );
		echo '<input type="hidden" name="template" value="' . esc_attr( $key ) . '" /><input type="hidden" name="map_step" value="1" />';
		if ( array() !== $step['rows'] ) {
			$rows = '';
			foreach ( $step['rows'] as $row ) {
				$rows .= '<tr><th scope="row">' . esc_html( $row['label'] ) . '</th><td>' . $select( 'map[' . $step['side'] . '][' . $row['key'] . ']', $row['chosen'], $row['label'] ) . '</td></tr>';
			}
			DataTable::display_bare(
				array( new Column( 'now', __( 'Now', 'rooster-lms' ) ), new Column( 'becomes', __( 'Becomes', 'rooster-lms' ) ) ),
				$rows,
				'rooster-lms-template-map__rows',
				__( 'New type of each level or type', 'rooster-lms' ),
				array( 'cards' => true )
			);
		}
		if ( array() !== $step['units'] ) {
			echo '<h3 class="rooster-admin-card__subtitle">' . esc_html__( 'Units that do not fit', 'rooster-lms' ) . '</h3>';
			$rows = '';
			foreach ( $step['units'] as $unit ) {
				/* translators: 1: a unit's name; 2: its ID. */
				$name  = sprintf( __( '%1$s (#%2$s)', 'rooster-lms' ), $unit['name'], Format::number( $unit['id'] ) );
				$rows .= '<tr data-unit="' . esc_attr( (string) $unit['id'] ) . '"><th scope="row">' . esc_html( $name ) . '</th><td>' . esc_html( OrgStructure::map_reason( $unit['reason'] ) ) . '</td><td>' . $select( 'map[units][' . $unit['id'] . ']', $unit['chosen'], $name ) . '</td></tr>';
			}
			DataTable::display_bare(
				array( new Column( 'unit', __( 'Unit', 'rooster-lms' ) ), new Column( 'why', __( 'Why', 'rooster-lms' ) ), new Column( 'becomes', __( 'Becomes', 'rooster-lms' ) ) ),
				$rows,
				'rooster-lms-template-map__units',
				__( 'Units that do not fit', 'rooster-lms' ),
				array( 'cards' => true )
			);
		}
		$counts = $step['counts'];
		/* translators: 1: number of units; 2: number of units with a type chosen; 3: number of units that do not fit; 4: number of units the template creates. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Units: %1$s. With a type: %2$s. Not fitting: %3$s. To be created: %4$s.', 'rooster-lms' ), Format::number( (int) ( $counts['units'] ?? 0 ) ), Format::number( (int) ( $counts['mapped'] ?? 0 ) ), Format::number( (int) ( $counts['violations'] ?? 0 ) ), Format::number( (int) ( $counts['sections'] ?? 0 ) ) ) ) . '</p>';
		$apply = $this->submit( __( 'Apply template', 'rooster-lms' ), 'rooster-lms-template-map-apply', 'rooster-lms-template-map-form', 'primary' );
		$back  = Ui::button( __( 'Cancel', 'rooster-lms' ), 'secondary', array( 'href' => $here ) );
		if ( '' !== $this->page ) {
			$this->submits[] = $back;
			echo '</form>';
		} else {
			echo wp_kses( $apply, Kses::admin() );
			echo ' ' . wp_kses( $back, Kses::admin() ) . '</form>';
		}
		$this->panel_close();
	}

	private function levels_panel( Org $org ): void {
		$lang    = NameFields::edits_stored() ? Names::default_language() : NameFields::language();
		$levels  = UnitLabels::levels( $org->id );
		$deepest = count( $levels ) - 1;
		$payload = LevelsController::payload( $org->id, Names::display_language() );
		$flags   = array(
			'members'   => __( 'Members', 'rooster-lms' ),
			'catalogue' => __( 'Catalogue', 'rooster-lms' ),
			'managers'  => __( 'Managers', 'rooster-lms' ),
			'wallet'    => __( 'Seat pool', 'rooster-lms' ),
		);
		$rows    = array();
		foreach ( $levels as $level ) {
			$rows[] = StaticTable::row_of( self::level_row( $level->depth, UnitLabels::level( $org->id, $level->depth, false, $lang ), UnitLabels::level( $org->id, $level->depth, true, $lang ), $level->icon, $level->flags, $flags, $level->depth === $deepest && $level->depth > 0, (int) $payload['deepest'] >= $level->depth ) );
		}
		if ( $deepest < OrgUnitService::MAX_DEPTH ) {
			$rows[] = StaticTable::row_of( self::level_row( $deepest + 1, '', '', '', Level::ALLOWS_MEMBERS | Level::ALLOWS_MANAGERS, $flags, false, false ) );
		}
		$columns = array(
			new Column( 'depth', __( 'Depth', 'rooster-lms' ), false, 'start', false ),
			new Column( 'singular', __( 'Singular', 'rooster-lms' ), false, 'start', false ),
			new Column( 'plural', __( 'Plural', 'rooster-lms' ), false, 'start', false ),
			new Column( 'icon', __( 'Icon', 'rooster-lms' ), false, 'start', false ),
			new Column( 'allows', __( 'Units may have', 'rooster-lms' ), false, 'start', false ),
			new Column( 'remove', __( 'Remove', 'rooster-lms' ), false, 'start', false, width: 'sm' ),
		);

		$this->panel_open( $org, 'levels', 'rooster-lms-levels', 'rooster-lms-levels-panel', __( 'Levels', 'rooster-lms' ), __( 'The levels of this organisation\'s structure, from the organisation itself (depth 0) down. Each level names its units and says what they may have: members, a catalogue of their own, managers of their own, a seat pool.', 'rooster-lms' ) );
		echo wp_kses( $this->open( 'rooster_lms_levels_save', $org, 'rooster-lms-levels-form' ), Kses::admin() );
		DataTable::display(
			new StaticTable(
				'admin.org-levels',
				$columns,
				$rows,
				array(
					'class'   => 'rooster-lms-levels',
					'caption' => __( 'Levels', 'rooster-lms' ),
					'mode'    => 'none',
					'cap'     => AdminModule::ORGS_CAP,
					'base'    => $this->here,
				)
			)
		);
		echo '<p class="description" id="rooster-lms-levels-icon-help">' . esc_html__( 'A Dashicons name without the "dashicons-" prefix, such as welcome-learn-more. Leave empty for none.', 'rooster-lms' ) . ' ' . esc_html__( 'Depth 0 is the organisation itself: it always has everything.', 'rooster-lms' ) . '</p>';
		echo wp_kses( $this->submit( __( 'Save levels', 'rooster-lms' ), 'rooster-lms-levels-save', 'rooster-lms-levels-form' ), Kses::admin() );
		echo '</form>';

		echo '<h3 class="rooster-admin-card__subtitle">' . esc_html__( 'Apply a template', 'rooster-lms' ) . '</h3>';
		echo wp_kses( $this->open( 'rooster_lms_levels_save', $org, 'rooster-lms-levels-template' ), Kses::admin() );
		echo '<p><label for="rooster-lms-levels-template">' . esc_html__( 'Structure template', 'rooster-lms' ) . '</label><br /><select id="rooster-lms-levels-template" name="template" required aria-describedby="rooster-lms-levels-template-help"><option value="">' . esc_html__( 'Choose a template', 'rooster-lms' ) . '</option>';
		foreach ( (array) $payload['templates'] as $template ) {
			printf( '<option value="%1$s">%2$s</option>', esc_attr( (string) $template['key'] ), esc_html( self::template_label( $template, $lang ) ) );
		}
		echo '</select></p><p class="description" id="rooster-lms-levels-template-help">' . esc_html__( 'The template\'s levels replace these, with their labels, icons and flags. Units deeper than its levels must be archived or moved first.', 'rooster-lms' ) . '</p>';
		echo wp_kses( $this->submit( __( 'Apply template', 'rooster-lms' ), 'rooster-lms-levels-apply', 'rooster-lms-levels-template-form', 'secondary', array( 'data-rooster-lms-confirm' => __( 'Apply this template? The labels, icons and flags of the levels are replaced by the template\'s.', 'rooster-lms' ) ) ), Kses::admin() );
		echo '</form>';

		$words  = Levels::default_labels_in( Names::default_language() );
		$levels = array();
		foreach ( $org->settings->levels() as $level ) {
			$row = $level->to_array();
			if ( $level->default_labels && isset( $words[ $level->depth ] ) ) {
				$row['singular'] = $words[ $level->depth ][0];
				$row['plural']   = $words[ $level->depth ][1];
			}
			$levels[] = $row;
		}
		do_action( 'rooster_lms_org_levels_panel', $org->id, $levels );
		$this->convert_form( $org, 'types' );
		$this->panel_close();
	}

	private static function level_row( int $depth, string $singular, string $plural, string $icon, int $mask, array $flags, bool $removable, bool $occupied ): string {
		$fresh = '' === $singular && '' === $plural && $depth > 0;
		/* translators: 1: a column of the Levels table ("Singular", "Members"), 2: a depth number. */
		$named = static fn( string $what ): string => sprintf( __( '%1$s, depth %2$s', 'rooster-lms' ), $what, Format::number( $depth ) );
		$field = 'levels[' . $depth . ']';
		$base  = 'rooster-lms-level-' . $depth;
		$html  = '<tr data-depth="' . esc_attr( (string) $depth ) . '"><td>' . esc_html( Format::number( $depth ) ) . ( $fresh ? ' ' . ( Ui::kit_badge( __( 'New level', 'rooster-lms' ), 'secondary' ) ?? '<span class="rooster-lms-badge">' . esc_html__( 'New level', 'rooster-lms' ) . '</span>' ) : '' ) . '</td>';
		foreach ( array(
			'singular' => array( __( 'Singular', 'rooster-lms' ), $singular ),
			'plural'   => array( __( 'Plural', 'rooster-lms' ), $plural ),
		) as $key => list( $label, $value ) ) {
			$html .= sprintf(
				'<td><label class="screen-reader-text" for="%1$s">%2$s</label><input type="text" id="%1$s" name="%3$s" value="%4$s" maxlength="%5$d" class="regular-text"%6$s /></td>',
				esc_attr( $base . '-' . $key ),
				esc_html( $named( $label ) ),
				esc_attr( $field . '[' . $key . ']' ),
				esc_attr( $value ),
				Level::MAX_LABEL,
				$fresh ? '' : ' required'
			);
		}
		$html .= sprintf(
			'<td><label class="screen-reader-text" for="%1$s">%2$s</label><span class="rooster-lms-levels__icon" style="display:inline-flex;align-items:center;gap:4px;white-space:nowrap">%3$s<input type="text" id="%1$s" name="%4$s" value="%5$s" maxlength="64" pattern="[a-z0-9_\-]*" class="medium-text code" autocomplete="off" aria-describedby="rooster-lms-levels-icon-help" /></span></td>',
			esc_attr( $base . '-icon' ),
			esc_html( $named( __( 'Icon', 'rooster-lms' ) ) ),
			'' !== $icon ? \RoosterLMS\UI\UnitIcon::svg( $icon ) . ' ' : '',
			esc_attr( $field . '[icon]' ),
			esc_attr( $icon )
		);
		$bits  = UnitLabels::flag_names();
		$html .= '<td class="rooster-lms-levels__allows"><fieldset class="rooster-lms-levels__flags"><legend class="screen-reader-text">' . esc_html( $named( __( 'Units may have', 'rooster-lms' ) ) ) . '</legend>';
		foreach ( $flags as $key => $label ) {
			$html .= sprintf(
				'<label for="%1$s"><input type="checkbox" id="%1$s" name="%2$s" value="%3$s"%4$s%5$s /> %6$s</label>',
				esc_attr( $base . '-' . $key ),
				esc_attr( $field . '[flags][]' ),
				esc_attr( $key ),
				checked( 0 === $depth || ( $mask & $bits[ $key ] ) === $bits[ $key ], true, false ),
				0 === $depth ? ' disabled' : '',
				esc_html( $label )
			);
		}
		$html  .= '</fieldset></td>';
		$remove = '';
		if ( $removable ) {
			$remove = Ui::check( '<input type="checkbox" id="' . esc_attr( $base . '-remove' ) . '" name="' . esc_attr( $field . '[remove]' ) . '" value="1"' . ( $occupied ? ' disabled aria-describedby="' . esc_attr( $base . '-remove-note' ) . '"' : '' ) . ' />', esc_html__( 'Remove this level', 'rooster-lms' ) );
			if ( $occupied ) {
				$remove .= '<p class="description" id="' . esc_attr( $base . '-remove-note' ) . '">' . esc_html__( 'Units exist at this depth: archive or move them first.', 'rooster-lms' ) . '</p>';
			}
		}
		return $html . '<td class="rooster-lms-levels__remove">' . $remove . '</td></tr>';
	}
}
