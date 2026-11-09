<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\OrgView;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\Levels;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\Registration\FieldDef;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\FieldStore;
use RoosterLMS\Orgs\Registration\FieldValues;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OrgRegistrationFields {

	public const ADMIN  = 'admin';
	public const PORTAL = 'portal';

	private const NO_ROLES_ID = 'rooster-lms-regf-no-roles';

	public static function labels( int $org_id = 0 ): array {
		return array(
			'email'      => __( 'E-mail address', 'rooster-lms' ),
			'first_name' => __( 'First name', 'rooster-lms' ),
			'last_name'  => __( 'Last name', 'rooster-lms' ),
			'job_role'   => __( 'Job role', 'rooster-lms' ),
			'location'   => UnitLabels::depth_label( $org_id, 1 ),
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$ctx = OrgView::open( 'org-registration-fields', $attributes, $block );
		if ( is_string( $ctx ) ) {
			return $ctx;
		}
		$lang = \RoosterLMS\I18n\Switcher::current();
		$html = '<h3>' . esc_html__( 'Registration fields', 'rooster-lms' ) . '</h3>'
			. '<p>' . esc_html__( 'Choose the fields asked when you add members or import staff, whether each one is required, and their order (the order of the columns of the sheet).', 'rooster-lms' ) . '</p>'
			. self::editor( $ctx->org, $lang, self::PORTAL );
		return OrgView::wrap( 'org-registration-fields', $block, $ctx, $html, array( 'regfReasons' => self::reasons() ) );
	}

	public static function editor( Org $org, string $lang, string $surface, string $hidden = '', string $form_id = '' ): string {
		$lang     = Names::match( $lang ) === Names::match( Names::default_language() ) ? '' : Names::match( $lang );
		$root     = FieldSet::hidden_root( $org->id );
		$view     = FieldStore::view( $org, $lang, $root, true );
		$facts    = self::facts( $org, $view );
		$admin    = self::ADMIN === $surface;
		$people   = '';
		$units    = '';
		$extras   = '';
		$order    = array();
		$sections = array();
		foreach ( $view['fields'] as $row ) {
			$section              = self::section( $row );
			$order[]              = (string) $row['key'];
			$sections[ $section ] = true;
			$html                 = self::row( $row, $facts, $org );
			if ( 'people' === $section ) {
				$people .= $html;
			} elseif ( 'units' === $section ) {
				$units .= $html;
			} else {
				$extras .= $html;
			}
		}
		$config = array(
			'surface'  => $surface,
			'orgId'    => $org->id,
			'rev'      => (int) $view['rev'],
			'lang'     => $lang,
			'order'    => $order,
			'template' => (string) $view['template'],
			'restUrl'  => $admin ? esc_url_raw( rest_url( 'rooster-lms/v1/' ) ) : '',
			'nonce'    => $admin ? wp_create_nonce( 'wp_rest' ) : '',
			'labels'   => self::js_labels(),
			'reasons'  => self::reasons(),
			'types'    => $facts['type_labels'],
		);

		$html  = '<div class="rooster-lms-regf" data-rl-regf data-surface="' . esc_attr( $surface ) . '" data-rl-regf-config="' . esc_attr( (string) wp_json_encode( $config ) ) . '">';
		$html .= self::head( $view, $facts );
		$html .= '<div class="rooster-lms-regf__warnings" data-rl-regf-warnings>' . self::warnings( $view['warnings'], $facts ) . '</div>';
		$form  = $admin
			? '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-org-registration-fields__form"' . ( '' !== $form_id ? ' id="' . esc_attr( $form_id ) . '"' : '' ) . ' data-rl-regf-form>' . $hidden
			: '<form method="post" class="rooster-lms-org-registration-fields__form" data-rl-regf-form data-wp-on--submit="actions.saveRegistration">';
		$html .= $form . '<input type="hidden" name="rev" value="' . esc_attr( (string) $view['rev'] ) . '" data-rl-regf-rev />';

		$html .= self::section_html( 'people', __( 'People', 'rooster-lms' ), '', $people );
		$place = '';
		if ( $facts['has_types'] ) {
			$place = self::place_row( (string) $view['place'] );
		}
		if ( '' !== $units || '' !== $place ) {
			$html .= self::section_html( 'units', __( 'Units', 'rooster-lms' ), __( 'One row per type of unit, from the top. A required level must be named by everyone whose unit has a unit of that type below it.', 'rooster-lms' ), $units, $place );
		}
		$add = '<p class="rooster-lms-regf__add">' . Ui::button(
			__( 'Add a field', 'rooster-lms' ),
			'outline',
			array(
				'size'             => 'sm',
				'data-rl-regf-add' => true,
			)
		) . '</p>';
		$empty = '';
		if ( '' === $extras ) {
			$empty = Ui::kit_markup() && class_exists( '\\Rooster\\Admin\\Ui' )
				? '<div class="rooster-lms-regf__empty" data-rl-regf-empty>' . \Rooster\Admin\Ui::empty_state( __( 'No extra fields yet', 'rooster-lms' ), __( 'Add one for anything else the organisation asks, such as an employee number.', 'rooster-lms' ), array( 'compact' => true ) ) . '</div>'
				: '<p class="rooster-lms-regf__empty" data-rl-regf-empty>' . esc_html__( 'No extra fields yet. Add one for anything else the organisation asks, such as an employee number.', 'rooster-lms' ) . '</p>';
		}
		$html .= self::section_html( 'extras', __( 'Extra fields', 'rooster-lms' ), '', $extras, '', $empty . $add );
		if ( ! $view['stored'] ) {
			$note  = __( 'These are the default fields. Saving stores them for this organisation.', 'rooster-lms' );
			$html .= Ui::kit_markup() ? Ui::guidance( $note, array( 'question' => __( 'Where do these fields come from?', 'rooster-lms' ) ) ) : '<p class="rooster-lms-regf__note">' . esc_html( $note ) . '</p>';
		}
		$save = '' !== $form_id ? '' : ( Ui::kit_markup() ? Ui::button( __( 'Save registration fields', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ) : '<button type="submit" class="rooster-lms-button wp-element-button rooster-lms-button--primary"' . ( $admin ? '' : ' data-wp-bind--disabled="context.busy"' ) . '>' . esc_html__( 'Save registration fields', 'rooster-lms' ) . '</button>' ) . ' ';
		$html .= '<p class="rooster-lms-regf__save">' . $save . '<span class="rooster-lms-regf__status" role="status" aria-live="polite" data-rl-regf-status></span></p>';
		$html .= '</form>';
		$html .= self::new_row_template( $facts );
		$html .= self::field_dialog();
		$html .= self::delete_dialog();
		if ( '' !== (string) $view['template'] ) {
			$html .= self::sync_dialog();
		}
		return $html . '</div>';
	}

	private static function facts( Org $org, array $view ): array {
		$settings = $org->settings;
		$types    = array();
		foreach ( $settings->types() as $type ) {
			$types[ $type->id ] = $type;
		}
		$depth   = FieldSet::tree_order( $settings );
		$parents = array();
		foreach ( $types as $type ) {
			foreach ( $type->children as $child ) {
				$parents[ (int) $child ][] = $type->id;
			}
		}
		$units = array();
		if ( array() !== $types ) {
			foreach ( Services::org_unit_repo()->for_org( $org->id ) as $unit ) {
				if ( $unit->is_root() ) {
					continue;
				}
				$id           = $settings->type_mode() ? $unit->type_id : $unit->depth;
				$units[ $id ] = ( $units[ $id ] ?? 0 ) + 1;
			}
		}
		$ids = array();
		foreach ( $view['fields'] as $row ) {
			if ( FieldDef::FIELD === $row['entry'] && (int) $row['id'] > 0 ) {
				$ids[] = (int) $row['id'];
			}
		}
		$values = FieldValues::ready() ? FieldValues::exists_many( $org->id, $ids ) : array();
		$labels = array();
		foreach ( $view['fields'] as $row ) {
			if ( FieldDef::LEVEL === $row['entry'] ) {
				$labels[ 't' . (int) ( $row['type'] ?? $row['depth'] ?? 0 ) ] = (string) $row['label'];
			}
		}
		return array(
			'types'       => $types,
			'depth'       => $depth,
			'parents'     => $parents,
			'units'       => $units,
			'roles'       => count( Services::job_role_repo()->for_org( $org->id ) ),
			'values'      => $values,
			'has_types'   => array() !== $types,
			'multi_unit'  => $settings->multi_unit,
			'type_labels' => $labels,
		);
	}

	private static function section( array $row ): string {
		if ( FieldDef::FIELD === $row['entry'] ) {
			return 'extras';
		}
		if ( FieldDef::LEVEL === $row['entry'] || 'also_at' === ( $row['core'] ?? '' ) ) {
			return 'units';
		}
		return 'people';
	}

	private static function section_html( string $key, string $title, string $note, string $rows, string $lead = '', string $tail = '' ): string {
		$id = 'rooster-lms-regf-' . $key;
		return '<section class="rooster-lms-regf__section" data-section="' . esc_attr( $key ) . '" aria-labelledby="' . esc_attr( $id ) . '">'
			. '<h4 class="rooster-lms-regf__title" id="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</h4>'
			. ( '' !== $note ? ( Ui::kit_markup() ? Ui::guidance( $note, array( 'question' => 'units' === $key ? __( 'How are the rows ordered?', 'rooster-lms' ) : '' ) ) : '<p class="rooster-lms-regf__hint">' . esc_html( $note ) . '</p>' ) : '' )
			. $lead
			. '<ol class="rooster-lms-regf__list" data-rl-regf-list="' . esc_attr( $key ) . '">' . $rows . '</ol>'
			. $tail . '</section>';
	}

	private static function head( array $view, array $facts ): string {
		unset( $facts );
		$key = (string) $view['template'];
		if ( '' === $key ) {
			return '<p class="rooster-lms-regf__head">' . esc_html__( 'Own fields (no structure template).', 'rooster-lms' ) . '</p>';
		}
		/* translators: %s: a structure template's name ("Hotel group"). */
		$line   = sprintf( __( 'Fields from template: %s', 'rooster-lms' ), self::template_label( $key ) );
		$button = Ui::button(
			__( 'Refresh fields from template', 'rooster-lms' ),
			'outline',
			array(
				'size'              => 'sm',
				'data-rl-regf-sync' => true,
			)
		);
		if ( Ui::kit_markup() && class_exists( '\\Rooster\\Admin\\Ui' ) ) {
			return \Rooster\Admin\Ui::facts(
				array(
					array(
						'label' => __( 'Fields from template', 'rooster-lms' ),
						'html'  => esc_html( self::template_label( $key ) ) . ' ' . $button,
					),
				)
			);
		}
		return '<p class="rooster-lms-regf__head"><span>' . esc_html( $line ) . '</span> ' . $button . '</p>';
	}

	public static function template_label( string $key ): string {
		$v1 = Levels::v1_templates()[ $key ]['label'] ?? null;
		if ( is_string( $v1 ) && '' !== $v1 ) {
			return $v1;
		}
		return ucfirst( trim( str_replace( array( '_', '-' ), ' ', $key ) ) );
	}

	public static function warnings( array $warnings, array $facts ): string {
		$out = '';
		foreach ( $warnings as $warning ) {
			$name = (string) ( $facts['type_labels'][ 't' . (int) ( $warning['type'] ?? 0 ) ] ?? '' );
			if ( '' === $name ) {
				continue;
			}
			$text = 'placeable' === ( $warning['why'] ?? '' )
				/* translators: %s: a unit type's name ("Faculty"). */
				? sprintf( __( 'People at a %s cannot be registered there: a required level below it has no "People at the units above may stay there".', 'rooster-lms' ), $name )
				/* translators: %s: a unit type's name ("Franchise"). */
				: sprintf( __( 'Nobody can be registered at a %s: its level is not asked.', 'rooster-lms' ), $name );
			$type = (string) (int) ( $warning['type'] ?? 0 );
			$out .= Ui::kit_markup()
				? \Rooster\Admin\Ui::notice(
					esc_html( $text ),
					'warning',
					array(
						'inline' => true,
						'attrs'  => array(
							'data-warning' => 'reg_reach',
							'data-type'    => $type,
						),
					)
				)
				: '<p class="rooster-lms-notice rooster-lms-notice--warning" data-warning="reg_reach" data-type="' . esc_attr( $type ) . '">' . esc_html( $text ) . '</p>';
		}
		return $out;
	}

	private static function place_row( string $place ): string {
		$words  = array(
			FieldSet::PLACE_OPTIONAL => __( 'Optional', 'rooster-lms' ),
			FieldSet::PLACE_REQUIRED => __( 'Required', 'rooster-lms' ),
		);
		$radios = self::segmented( 'place', $words, $place, __( 'Placement', 'rooster-lms' ) );
		if ( '' === $radios ) {
			foreach ( $words as $value => $label ) {
				$radios .= '<label class="rooster-lms-regf__mode"><input type="radio" name="place" value="' . esc_attr( $value ) . '"' . checked( $place, $value, false ) . ' /> <span>' . esc_html( $label ) . '</span></label>';
			}
			$radios = '<fieldset class="rooster-lms-regf__modes"><legend class="screen-reader-text">' . esc_html__( 'Placement', 'rooster-lms' ) . '</legend>' . $radios . '</fieldset>';
		}
		return '<div class="rooster-lms-regf__row rooster-lms-regf__row--fixed" data-rl-regf-place>'
			. '<span class="rooster-lms-regf__name"><span class="rooster-lms-regf__label">' . esc_html__( 'Placement', 'rooster-lms' ) . '</span>'
			. '<span class="rooster-lms-regf__sub">' . esc_html__( 'Whether every member must be placed at a unit.', 'rooster-lms' ) . '</span></span>'
			. $radios . '</div>';
	}

	private static function row( array $row, array $facts, Org $org ): string {
		unset( $org );
		$key   = (string) $row['key'];
		$label = (string) $row['label'];
		$mode  = (string) $row['mode'];
		$def   = $row;
		$css   = array( 'rooster-lms-regf__row', 'rooster-lms-regf__row--' . $row['entry'] );
		$sub   = '';
		$after = '';
		$modes = array( FieldDef::OFF, FieldDef::OPTIONAL, FieldDef::REQUIRED );
		$attrs = '';
		$lock  = '';
		if ( FieldDef::CORE === $row['entry'] ) {
			if ( 'email' === $row['core'] ) {
				$modes = array();
				$lock  = '<span class="rooster-lms-regf__locked">' . esc_html__( 'Required', 'rooster-lms' ) . '</span>'
					. '<input type="hidden" name="mode[email]" value="required" />';
			} elseif ( 'also_at' === $row['core'] ) {
				$modes = array( FieldDef::OFF, FieldDef::OPTIONAL );
				$sub   = __( 'Further units of a member (several units are allowed in this organisation).', 'rooster-lms' );
				if ( ! $facts['multi_unit'] ) {
					$attrs .= ' hidden';
				}
			} elseif ( 'job_role' === $row['core'] && 0 === (int) $facts['roles'] ) {
				$def['no_roles'] = true;
				$why             = __( 'The organisation has no active job roles: job role cannot be required.', 'rooster-lms' );
				if ( ! Ui::kit_markup() || ! class_exists( '\\Rooster\\Admin\\Ui' ) ) {
					$after .= '<p class="rooster-lms-regf__warn" data-warning="reg_no_roles">' . esc_html( $why ) . '</p>';
				} elseif ( FieldDef::REQUIRED !== $mode ) {
					$after .= '<p class="rooster-admin-reason is-essential rooster-lms-regf__why" id="' . esc_attr( self::NO_ROLES_ID ) . '" data-warning="reg_no_roles">' . esc_html( $why ) . '</p>';
				} else {
					$after .= \Rooster\Admin\Ui::notice(
						esc_html( $why ),
						'warning',
						array(
							'inline' => true,
							'attrs'  => array(
								'class'        => 'rooster-lms-regf__why',
								'data-warning' => 'reg_no_roles',
							),
						)
					);
				}
			}
		} elseif ( FieldDef::LEVEL === $row['entry'] ) {
			$id    = (int) ( $row['type'] ?? $row['depth'] ?? 0 );
			$type  = $facts['types'][ $id ] ?? null;
			$depth = (int) ( $facts['depth'][ $id ] ?? 1 );
			$css[] = 'is-depth-' . min( 6, max( 1, PHP_INT_MAX === $depth ? 1 : $depth ) );
			$top   = null !== $type && ( $type->top || array() === ( $facts['parents'][ $id ] ?? array() ) );
			$above = false;
			foreach ( $facts['parents'][ $id ] ?? array() as $parent ) {
				$p = $facts['types'][ $parent ] ?? null;
				if ( null !== $p && $p->allows( Level::ALLOWS_MEMBERS ) ) {
					$above = true;
				}
			}
			$members          = null !== $type && $type->allows( Level::ALLOWS_MEMBERS );
			$def['members']   = $members;
			$def['units']     = (int) ( $facts['units'][ $id ] ?? 0 );
			$def['top']       = $top;
			$def['above_can'] = $above || $top;
			if ( ! $members ) {
				$sub = __( 'Units of this type take no members: when it is asked, a required level below it must be asked too.', 'rooster-lms' );
			}
			if ( $above || $top ) {
				$box   = '<input type="checkbox" name="above[' . esc_attr( $key ) . ']" value="1"' . checked( ! empty( $row['above'] ), true, false ) . ' />';
				$words = esc_html__( 'People at the units above may stay there', 'rooster-lms' )
					. ( $top ? ' <span class="rooster-lms-regf__sub">' . esc_html__( '(on a top level: it then acts as optional for members without a unit)', 'rooster-lms' ) . '</span>' : '' );
				$after .= Ui::kit_markup()
					? Ui::check(
						$box,
						$words,
						array(
							'class' => 'rooster-lms-regf__above',
							'attrs' => array(
								'data-rl-regf-above' => true,
								'hidden'             => FieldDef::REQUIRED !== $mode,
							),
						)
					)
					: '<label class="rooster-lms-regf__above" data-rl-regf-above' . ( FieldDef::REQUIRED === $mode ? '' : ' hidden' ) . '>' . $box . ' ' . $words . '</label>';
			}
			$none   = esc_html__( 'There is no unit of this type yet.', 'rooster-lms' );
			$hidden = ! ( FieldDef::REQUIRED === $mode && 0 === $def['units'] );
			$after .= Ui::kit_markup() && class_exists( '\\Rooster\\Admin\\Ui' )
				? \Rooster\Admin\Ui::notice(
					$none,
					'warning',
					array(
						'inline' => true,
						'attrs'  => array(
							'class'        => 'rooster-lms-regf__why',
							'data-warning' => 'no_units',
							'hidden'       => $hidden,
						),
					)
				)
				: '<p class="rooster-lms-regf__warn" data-warning="no_units"' . ( $hidden ? ' hidden' : '' ) . '>' . $none . '</p>';
		} else {
			$id             = (int) $row['id'];
			$def['values']  = (bool) ( $facts['values'][ $id ] ?? false );
			$def['follows'] = self::follows( (string) $row['slug'], (string) $row['label'] );
			$kind           = self::kinds()[ (string) $row['kind'] ] ?? (string) $row['kind'];
			$sub            = '';
			$badges         = Ui::badge( $kind, 'secondary sm', array( 'attrs' => array( 'data-rl-regf-kind' => true ) ) );
			if ( ! empty( $row['unique'] ) ) {
				$badges .= ' ' . Ui::badge( __( 'Unique', 'rooster-lms' ), 'secondary sm' );
			}
			if ( '' !== (string) ( $row['origin'] ?? '' ) ) {
				$badges .= ' ' . Ui::badge( __( 'From the template', 'rooster-lms' ), 'info sm' );
			}
			if ( $def['values'] ) {
				$badges .= ' ' . Ui::badge( __( 'Has values', 'rooster-lms' ), 'secondary sm', array( 'attrs' => array( 'data-rl-regf-values' => true ) ) );
			}
			$lock   = '';
			$after .= '<span class="rooster-lms-regf__tools">' . self::edit_button()
				. ( '' === (string) ( $row['origin'] ?? '' ) ? ' ' . self::delete_button() : '' )
				. '</span>';
			return self::li( $key, $def, $css, $attrs, $label, '<span class="rooster-lms-regf__badges">' . $badges . '</span><code class="rooster-lms-regf__slug" data-rl-regf-slug>' . esc_html( (string) $row['slug'] ) . '</code>', self::modes( $key, $label, $mode, $modes ), $after );
		}
		$sub_html = '' !== $sub ? '<span class="rooster-lms-regf__sub">' . esc_html( $sub ) . '</span>' : '';
		return self::li( $key, $def, $css, $attrs, $label, $sub_html, '' !== $lock ? $lock : self::modes( $key, $label, $mode, $modes, ! empty( $def['no_roles'] ) ), $after );
	}

	private static function li( string $key, array $def, array $css, string $attrs, string $label, string $sub, string $modes, string $after ): string {
		/* translators: %s: a registration field's name. */
		$up = sprintf( __( 'Move %s up', 'rooster-lms' ), $label );
		/* translators: %s: a registration field's name. */
		$down = sprintf( __( 'Move %s down', 'rooster-lms' ), $label );
		return '<li class="' . esc_attr( implode( ' ', $css ) ) . '" data-key="' . esc_attr( $key ) . '" data-def="' . esc_attr( (string) wp_json_encode( $def ) ) . '"' . $attrs . '>'
			. '<span class="rooster-lms-regf__handle" draggable="true" aria-hidden="true" data-rl-regf-handle>⋮⋮</span>'
			. '<span class="rooster-lms-regf__name"><span class="rooster-lms-regf__label" data-rl-regf-label>' . esc_html( $label ) . '</span>' . $sub . '</span>'
			. $modes
			. '<span class="rooster-lms-regf__move">' . self::move_button( 'up', $up, true ) . self::move_button( 'down', $down, true ) . '</span>'
			. '<input type="hidden" name="order[]" value="' . esc_attr( $key ) . '" />'
			. $after . '</li>';
	}

	public static function modes( string $key, string $label, string $mode, array $modes, bool $no_roles = false ): string {
		$words = array(
			FieldDef::OFF      => __( 'Off', 'rooster-lms' ),
			FieldDef::OPTIONAL => __( 'Optional', 'rooster-lms' ),
			FieldDef::REQUIRED => __( 'Required', 'rooster-lms' ),
		);
		/* translators: %s: a registration field's name. */
		$legend = sprintf( __( 'Asked at registration: %s', 'rooster-lms' ), $label );
		$off    = $no_roles && in_array( FieldDef::REQUIRED, $modes, true ) && FieldDef::REQUIRED !== $mode;
		$kit    = self::segmented( 'mode[' . $key . ']', array_intersect_key( $words, array_flip( $modes ) ), $mode, $legend, $off ? FieldDef::REQUIRED : '' );
		if ( '' !== $kit ) {
			return $kit;
		}
		$html = '';
		foreach ( $modes as $value ) {
			$off   = $no_roles && FieldDef::REQUIRED === $value && FieldDef::REQUIRED !== $mode;
			$html .= '<label class="rooster-lms-regf__mode"><input type="radio" name="mode[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '"' . checked( $mode, $value, false ) . ( $off ? ' disabled' : '' ) . ' /> <span>' . esc_html( $words[ $value ] ) . '</span></label>';
		}
		return '<fieldset class="rooster-lms-regf__modes"><legend class="screen-reader-text">' . esc_html( $legend ) . '</legend>' . $html . '</fieldset>';
	}

	private static function segmented( string $name, array $options, string $value, string $label, string $disabled = '' ): string {
		if ( ! Ui::kit_markup() || ! method_exists( '\Rooster\Admin\Fields', 'segmented' ) ) {
			return '';
		}
		$opts = array( 'label' => $label );
		if ( '' !== $disabled ) {
			$opts['attrs'] = array( 'aria-describedby' => self::NO_ROLES_ID );
		}
		$html = \Rooster\Admin\Fields::segmented( $name, $options, $value, $opts );
		$html = (string) preg_replace( '/class="rooster-admin-segmented\b/', 'class="rooster-lms-regf__modes rooster-admin-segmented', $html, 1 );
		if ( '' !== $disabled ) {
			$html = str_replace( 'value="' . esc_attr( $disabled ) . '"', 'value="' . esc_attr( $disabled ) . '" disabled', $html );
		}
		return $html;
	}

	private static function follows( string $slug, string $label ): bool {
		return \RoosterLMS\I18n\Slug::follows( $slug, $label, FieldDef::KEY_MAX );
	}

	public static function kinds(): array {
		return array(
			'text'   => __( 'Text', 'rooster-lms' ),
			'number' => __( 'Number', 'rooster-lms' ),
			'date'   => __( 'Date', 'rooster-lms' ),
			'select' => __( 'Choice list', 'rooster-lms' ),
			'yesno'  => __( 'Yes / No', 'rooster-lms' ),
		);
	}

	private static function new_row_template( array $facts ): string {
		unset( $facts );
		return '<template data-rl-regf-new>'
			. '<li class="rooster-lms-regf__row rooster-lms-regf__row--field" data-key="" data-def="{}">'
			. '<span class="rooster-lms-regf__handle" draggable="true" aria-hidden="true" data-rl-regf-handle>⋮⋮</span>'
			. '<span class="rooster-lms-regf__name"><span class="rooster-lms-regf__label" data-rl-regf-label></span>'
			. '<span class="rooster-lms-regf__badges">' . Ui::badge( '', 'secondary sm', array( 'attrs' => array( 'data-rl-regf-kind' => true ) ) ) . '</span>'
			. '<code class="rooster-lms-regf__slug" data-rl-regf-slug></code></span>'
			. self::modes( 'new', '', FieldDef::OPTIONAL, array( FieldDef::OFF, FieldDef::OPTIONAL, FieldDef::REQUIRED ) )
			. '<span class="rooster-lms-regf__move">' . self::move_button( 'up', __( 'Move up', 'rooster-lms' ) ) . self::move_button( 'down', __( 'Move down', 'rooster-lms' ) ) . '</span>'
			. '<span class="rooster-lms-regf__tools">' . self::edit_button() . ' ' . self::delete_button() . '</span></li></template>';
	}

	private static function move_button( string $dir, string $label, bool $tip = false, string $hook = 'data-move' ): string {
		return Ui::button(
			'up' === $dir ? '↑' : '↓',
			'ghost',
			array(
				'size'       => 'sm',
				$hook        => $dir,
				'aria-label' => $label,
				'title'      => $tip ? $label : null,
			)
		);
	}

	private static function edit_button(): string {
		return Ui::button(
			__( 'Edit', 'rooster-lms' ),
			'ghost',
			array(
				'size'              => 'sm',
				'data-rl-regf-edit' => true,
			)
		);
	}

	private static function delete_button(): string {
		if ( Ui::kit_markup() ) {
			return Ui::button(
				__( 'Delete', 'rooster-lms' ),
				'destructive',
				array(
					'size'                => 'sm',
					'data-rl-regf-delete' => true,
				)
			);
		}
		return '<button type="button" class="rooster-lms-button rooster-lms-button--ghost rooster-lms-button--sm rooster-lms-button--destructive" data-rl-regf-delete>' . esc_html__( 'Delete', 'rooster-lms' ) . '</button>';
	}

	private static function dialog( string $id, string $title, string $body, string $confirm, string $variant, string $attr ): string {
		$dom = 'rooster-lms-regf-' . $id;
		if ( Ui::kit_markup() ) {
			return '<dialog class="rooster-admin-dialog rooster-admin-dialog--kit' . ( 'destructive' === $variant ? ' is-destructive' : '' ) . ' rooster-lms rooster-lms-regf__dialog" id="' . esc_attr( $dom ) . '" aria-labelledby="' . esc_attr( $dom . '-title' ) . '" ' . $attr . '>'
				. '<form method="dialog"><div class="rooster-admin-dialog__header"><h2 id="' . esc_attr( $dom . '-title' ) . '" data-rl-regf-dialog-title>' . esc_html( $title ) . '</h2>'
				. '<button type="button" class="rooster-admin-dialog__x" data-ra-dialog-close="" aria-label="' . esc_attr__( 'Close', 'rooster-lms' ) . '">' . \Rooster\Admin\Icons::ui( 'close', 16 ) . '</button></div>'
				. '<div class="rooster-admin-dialog__body">' . $body
				. \Rooster\Admin\Ui::notice(
					'',
					'destructive',
					array(
						'inline' => true,
						'attrs'  => array(
							'data-rl-regf-dialog-error' => '',
							'hidden'                    => '',
						),
					)
				) . '</div>'
				. '<div class="rooster-admin-dialog__footer">'
				. \Rooster\Admin\Ui::button(
					__( 'Cancel', 'rooster-lms' ),
					array(
						'attrs' => array(
							'value'                => 'cancel',
							'data-rl-regf-cancel'  => '',
							'data-ra-dialog-close' => '',
						),
					)
				)
				. \Rooster\Admin\Ui::button(
					$confirm,
					array(
						'variant' => 'destructive' === $variant ? 'destructive' : 'primary',
						'type'    => 'submit',
						'attrs'   => array(
							'value'                  => 'confirm',
							'data-rl-regf-confirm'   => '',
							'data-ra-dialog-confirm' => '',
						),
					)
				)
				. '</div></form></dialog>';
		}
		return '<dialog class="rooster-lms rooster-lms-dialog rooster-lms-regf__dialog" id="' . esc_attr( $dom ) . '" aria-labelledby="' . esc_attr( $dom . '-title' ) . '" ' . $attr . '>'
			. '<form method="dialog"><div class="rooster-lms-dialog__header"><h2 id="' . esc_attr( $dom . '-title' ) . '" data-rl-regf-dialog-title>' . esc_html( $title ) . '</h2></div>'
			. '<div class="rooster-lms-dialog__body">' . $body . '<p class="rooster-lms-message rooster-lms-notice rooster-lms-notice--destructive" role="alert" data-rl-regf-dialog-error hidden></p></div>'
			. '<div class="rooster-lms-dialog__footer">'
			. '<button type="button" class="rooster-lms-button rooster-lms-button--outline" value="cancel" data-rl-regf-cancel>' . esc_html__( 'Cancel', 'rooster-lms' ) . '</button> '
			. '<button type="submit" class="rooster-lms-button rooster-lms-button--' . esc_attr( $variant ) . '" value="confirm" data-rl-regf-confirm>' . esc_html( $confirm ) . '</button>'
			. '</div></form></dialog>';
	}

	private static function field_dialog(): string {
		$kinds = '';
		foreach ( self::kinds() as $value => $label ) {
			$kinds .= '<option value="' . esc_attr( $value ) . '">' . esc_html( $label ) . '</option>';
		}
		$field   = static function ( string $name, string $label, string $control, string $help = '', array $more = array() ): string {
			$id    = 'rooster-lms-regf-f-' . $name;
			$kit   = Ui::kit_field(
				$label,
				str_replace( '{id}', esc_attr( $id ), '' !== $help ? str_replace( ' id="{id}"', ' id="{id}" aria-describedby="{id}-help"', $control ) : $control ),
				array(
					'for'   => $id,
					'help'  => $help,
					'attrs' => array( 'data-rl-regf-for' => $name ) + $more,
				)
			);
			$extra = '';
			foreach ( $more as $attr => $value ) {
				$extra .= ' ' . $attr . '="' . esc_attr( $value ) . '"';
			}
			return $kit ?? '<p class="rooster-lms-field" data-rl-regf-for="' . esc_attr( $name ) . '"' . $extra . '><label class="rooster-lms-field__label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>'
				. str_replace( '{id}', esc_attr( $id ), $control )
				. ( '' !== $help ? '<span class="rooster-lms-field__help">' . esc_html( $help ) . '</span>' : '' ) . '</p>';
		};
		$input   = esc_attr( Ui::input_class() );
		$short   = esc_attr( Ui::input_class( 'rooster-lms-input', array( 'short' => true ) ) );
		$body    = $field( 'label', __( 'Label', 'rooster-lms' ), '<input class="' . $input . '" type="text" id="{id}" name="label" maxlength="60" required />' );
		$body   .= $field( 'key', __( 'Short name in sheets', 'rooster-lms' ), '<input class="' . $input . '" type="text" id="{id}" name="key" maxlength="32" pattern="[a-z0-9_]{1,32}" spellcheck="false" autocomplete="off" />', __( 'Follows the label until you change it. Lower-case letters, digits and _.', 'rooster-lms' ) );
		$body   .= $field( 'kind', __( 'Kind', 'rooster-lms' ), '<select class="' . esc_attr( Ui::select_class() ) . '" id="{id}" name="kind">' . $kinds . '</select>', __( 'The kind cannot change while members have values in this field.', 'rooster-lms' ) );
		$body   .= $field( 'help', __( 'Help text', 'rooster-lms' ), '<input class="' . $input . '" type="text" id="{id}" name="help" maxlength="190" />' );
		$body   .= $field( 'max', __( 'Most characters', 'rooster-lms' ), '<input class="' . $short . '" type="number" id="{id}" name="max" min="1" max="190" step="1" />', '', array( 'data-kinds' => 'text' ) );
		$body   .= $field( 'min_date', __( 'Earliest date', 'rooster-lms' ), '<input class="' . $input . '" type="date" id="{id}" name="min_date" />', '', array( 'data-kinds' => 'date' ) );
		$body   .= $field( 'max_date', __( 'Latest date', 'rooster-lms' ), '<input class="' . $input . '" type="date" id="{id}" name="max_date" />', '', array( 'data-kinds' => 'date' ) );
		$ordered = Ui::check( '<input type="checkbox" name="ordered" value="1" />', esc_html__( 'Keep this order (otherwise alphabetical in each language)', 'rooster-lms' ) );
		$options = '<ol class="rooster-lms-regf__opts" data-rl-regf-opts></ol>'
			. '<p>' . Ui::button(
				__( 'Add a choice', 'rooster-lms' ),
				'outline',
				array(
					'size'                 => 'sm',
					'data-rl-regf-opt-add' => true,
				)
			) . '</p>';
		$unique  = Ui::check( '<input type="checkbox" name="unique" value="1" />', esc_html__( 'Unique: no two current members may have the same value', 'rooster-lms' ) );
		$kit     = Ui::kit_field(
			__( 'Choices', 'rooster-lms' ),
			$options . Ui::checks( $ordered ),
			array(
				'id'    => 'rooster-lms-regf-f-options',
				'class' => 'rooster-lms-regf__options',
				'attrs' => array( 'data-kinds' => 'select' ),
			)
		);
		$body   .= $kit ?? '<fieldset class="rooster-lms-regf__options" data-kinds="select"><legend>' . esc_html__( 'Choices', 'rooster-lms' ) . '</legend>' . $options . '<p>' . $ordered . '</p></fieldset>';
		$kit     = Ui::kit_field(
			__( 'Unique', 'rooster-lms' ),
			Ui::checks( $unique ),
			array(
				'id'    => 'rooster-lms-regf-f-unique',
				'help'  => __( 'Text fields: at most 64 characters.', 'rooster-lms' ),
				'attrs' => array( 'data-kinds' => 'text number' ),
			)
		);
		$body   .= $kit ?? '<p class="rooster-lms-field" data-kinds="text number">' . $unique . '<span class="rooster-lms-field__help">' . esc_html__( 'Text fields: at most 64 characters.', 'rooster-lms' ) . '</span></p>';
		$body    = Ui::kit_fields( $body );
		$body   .= '<template data-rl-regf-opt><li class="rooster-lms-regf__opt"><input class="' . $input . '" type="text" maxlength="60" data-rl-regf-opt-label aria-label="' . esc_attr__( 'Choice', 'rooster-lms' ) . '" />'
			. self::move_button( 'up', __( 'Move up', 'rooster-lms' ), false, 'data-opt-move' )
			. self::move_button( 'down', __( 'Move down', 'rooster-lms' ), false, 'data-opt-move' )
			. Ui::check( '<input type="checkbox" data-rl-regf-opt-retired />', esc_html__( 'Retired', 'rooster-lms' ) ) . '</li></template>';
		return self::dialog( 'field', __( 'Add a field', 'rooster-lms' ), $body, __( 'Done', 'rooster-lms' ), 'primary', 'data-rl-regf-field-dialog' );
	}

	private static function delete_dialog(): string {
		$body = '<p data-rl-regf-delete-text>' . esc_html__( 'Counting the stored values…', 'rooster-lms' ) . '</p>'
			. '<p class="rooster-lms-regf__hint">' . esc_html__( 'The field leaves the list when you save; its stored values are then deleted.', 'rooster-lms' ) . '</p>';
		return self::dialog( 'delete', __( 'Delete this field?', 'rooster-lms' ), $body, __( 'Delete', 'rooster-lms' ), 'destructive', 'data-rl-regf-delete-dialog' );
	}

	private static function sync_dialog(): string {
		$body = '<div data-rl-regf-sync-body><p>' . esc_html__( 'Reading the template…', 'rooster-lms' ) . '</p></div>';
		return self::dialog( 'sync', __( 'Refresh fields from template', 'rooster-lms' ), $body, __( 'Apply', 'rooster-lms' ), 'primary', 'data-rl-regf-sync-dialog' );
	}

	public static function input_from_view( array $view, array $modes, array $above, string $place, array $order, int $rev ): array {
		$rows = array();
		foreach ( (array) ( $view['fields'] ?? array() ) as $row ) {
			$rows[ (string) $row['key'] ] = $row;
		}
		$keys = array_values( array_unique( array_filter( array_map( 'strval', $order ), static fn( string $k ): bool => isset( $rows[ $k ] ) ) ) );
		foreach ( array_keys( $rows ) as $key ) {
			if ( ! in_array( (string) $key, $keys, true ) ) {
				$keys[] = (string) $key;
			}
		}
		$fields = array();
		foreach ( $keys as $key ) {
			$row  = $rows[ $key ];
			$mode = $modes[ $key ] ?? '';
			$mode = in_array( $mode, FieldDef::MODES, true ) ? $mode : (string) $row['mode'];
			if ( FieldDef::CORE === $row['entry'] ) {
				$fields[] = array(
					'core' => (string) $row['core'],
					'mode' => $mode,
				);
				continue;
			}
			if ( FieldDef::LEVEL === $row['entry'] ) {
				$entry          = isset( $row['depth'] ) ? array( 'depth' => (int) $row['depth'] ) : array( 'type' => (int) $row['type'] );
				$entry['mode']  = $mode;
				$entry['above'] = FieldDef::REQUIRED === $mode && isset( $above[ $key ] );
				$fields[]       = $entry;
				continue;
			}
			$entry = array(
				'id'     => (int) $row['id'],
				'key'    => (string) $row['slug'],
				'label'  => (string) $row['label'],
				'help'   => (string) ( $row['help'] ?? '' ),
				'kind'   => (string) $row['kind'],
				'mode'   => $mode,
				'unique' => ! empty( $row['unique'] ),
			);
			if ( 'text' === $row['kind'] && isset( $row['max'] ) ) {
				$entry['max'] = (int) $row['max'];
			}
			if ( 'date' === $row['kind'] ) {
				foreach ( array( 'min', 'max' ) as $end ) {
					if ( '' !== (string) ( $row[ $end ] ?? '' ) ) {
						$entry[ $end ] = (string) $row[ $end ];
					}
				}
			}
			if ( 'select' === $row['kind'] ) {
				$entry['ordered'] = ! empty( $row['ordered'] );
				$entry['opts']    = array();
				foreach ( (array) ( $row['options'] ?? array() ) as $opt ) {
					$entry['opts'][] = array(
						'id'      => (int) $opt['id'],
						'key'     => (string) $opt['key'],
						'label'   => (string) $opt['label'],
						'retired' => ! empty( $opt['retired'] ),
					);
				}
			}
			$fields[] = $entry;
		}
		return array(
			'rev'    => $rev,
			'place'  => in_array( $place, array( FieldSet::PLACE_OPTIONAL, FieldSet::PLACE_REQUIRED ), true ) ? $place : (string) ( $view['place'] ?? FieldSet::PLACE_OPTIONAL ),
			'fields' => $fields,
		);
	}

	public static function js_labels(): array {
		return array(
			'addField'       => __( 'Add a field', 'rooster-lms' ),
			'editField'      => __( 'Edit field', 'rooster-lms' ),
			'kinds'          => self::kinds(),
			'saved'          => __( 'Registration fields saved.', 'rooster-lms' ),
			'saving'         => __( 'Saving…', 'rooster-lms' ),
			'error'          => __( 'Something went wrong. Please try again.', 'rooster-lms' ),
			'expired'        => __( 'Your session has expired. Reload the page and try again.', 'rooster-lms' ),
			/* translators: %s: number of stored values. */
			'deleteCount'    => __( 'Members have %s stored values in this field.', 'rooster-lms' ),
			'deleteNone'     => __( 'No member has a value in this field.', 'rooster-lms' ),
			'nothing'        => __( 'Nothing to update: the fields match the template.', 'rooster-lms' ),
			'added'          => __( 'Added', 'rooster-lms' ),
			'refreshed'      => __( 'Refreshed from the template', 'rooster-lms' ),
			'skipped'        => __( 'Skipped', 'rooster-lms' ),
			'adjusted'       => __( 'Adjusted', 'rooster-lms' ),
			'unsaved'        => __( 'Save or discard your changes first.', 'rooster-lms' ),
			'labelNeeded'    => __( 'Give the field a label.', 'rooster-lms' ),
			'optsNeeded'     => __( 'Add at least one choice.', 'rooster-lms' ),
			'uniqueMax'      => __( 'A unique text field can hold at most 64 characters.', 'rooster-lms' ),
			'labelTaken'     => __( 'Another field already has this label.', 'rooster-lms' ),
			'counting'       => __( 'Counting the stored values…', 'rooster-lms' ),
			/* translators: %s: a unit type's name ("Faculty"). */
			'reachPlaceable' => __( 'People at a %s cannot be registered there: a required level below it has no "People at the units above may stay there".', 'rooster-lms' ),
			/* translators: %s: a unit type's name ("Franchise"). */
			'reachNameable'  => __( 'Nobody can be registered at a %s: its level is not asked.', 'rooster-lms' ),
		);
	}

	public static function reasons(): array {
		return array(
			'stale'            => __( 'The registration fields were changed by someone else. Reload the page and make your changes again.', 'rooster-lms' ),
			'schema'           => __( 'The database update for registration fields has not run yet. Try again in a minute.', 'rooster-lms' ),
			'reg_entry'        => __( 'A field of the list is not valid. Reload the page and try again.', 'rooster-lms' ),
			'reg_dup'          => __( 'A field appears twice.', 'rooster-lms' ),
			'reg_type'         => __( 'A level is not one of the organisation\'s, or Placement cannot be required without units.', 'rooster-lms' ),
			'reg_members'      => __( 'A level whose units take no members needs a required level below it.', 'rooster-lms' ),
			'reg_no_roles'     => __( 'Job role cannot be required: the organisation has no active job roles.', 'rooster-lms' ),
			'reg_caps'         => __( 'Too many fields or choices: at most 20 asked fields, 40 in all, 50 choices per field and 200 in all.', 'rooster-lms' ),
			'reg_key'          => __( 'A short name is reserved, the name of a type of unit, or taken by another field.', 'rooster-lms' ),
			'reg_label'        => __( 'A label is empty or longer than 60 characters.', 'rooster-lms' ),
			'reg_label_taken'  => __( 'A label is the same as another field\'s or level\'s, or a reserved column name.', 'rooster-lms' ),
			'reg_kind_values'  => __( 'The kind of a field with stored values cannot change.', 'rooster-lms' ),
			'reg_unique_max'   => __( 'A unique text field can hold at most 64 characters.', 'rooster-lms' ),
			'reg_unique_dupes' => __( 'A field cannot become unique: current members share values in it.', 'rooster-lms' ),
			'reg_origin'       => __( 'A field from the template cannot be deleted: switch it off instead.', 'rooster-lms' ),
		);
	}
}
