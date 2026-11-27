<?php

namespace RoosterLMS\Account\Render;

use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Account\ProfileService;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\Registration\FieldDef;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\FieldValues;
use RoosterLMS\Orgs\StaffStatus;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class SettingsSection {

	public static function render( AccountViewer $viewer ): string {
		$p     = ProfileService::profile( $viewer->id(), $viewer->user );
		$html  = '<div class="rooster-lms-account-page__settings">';
		$html .= self::card( 'profile', __( 'Profile', 'rooster-lms' ), self::profile_form( $p ) );
		$html .= self::card( 'password', __( 'Password', 'rooster-lms' ), self::password_form() );
		$html .= self::card( 'sessions', __( 'Sessions', 'rooster-lms' ), self::sessions( $p['sessions'] ) );
		$memberships = Services::member_repo()->memberships_of( $viewer->id() );
		$org         = count( $memberships ) >= 2 ? self::organisations( $memberships ) : self::organisation( $viewer );
		if ( '' !== $org ) {
			$html .= self::card( 'organisation', count( $memberships ) >= 2 ? __( 'My organisations', 'rooster-lms' ) : __( 'My organisation', 'rooster-lms' ), $org );
		}
		if ( \RoosterLMS\Persons\SelfProfile::shows( $viewer ) ) {
			$html .= self::card( 'public-profile', __( 'Public profile and photo', 'rooster-lms' ), \RoosterLMS\Persons\SelfProfile::form( $viewer ) );
		}
		if ( \RoosterLMS\Account\Sections::has_portal( $viewer ) && ! \RoosterLMS\UI\PortalWidth::row() ) {
			$html .= self::card( 'layout', __( 'Portal layout', 'rooster-lms' ), self::layout_form( $viewer->id() ) );
		}
		$html .= self::card( 'data', __( 'My data', 'rooster-lms' ), self::data() );
		return $html . '</div><noscript>' . Markup::notice( __( 'Saving these settings needs JavaScript.', 'rooster-lms' ) ) . '</noscript>';
	}

	private static function card( string $key, string $title, string $body ): string {
		return '<section class="rooster-lms-card rooster-lms-account-page__card" data-card="' . esc_attr( $key ) . '" aria-labelledby="rooster-lms-settings-' . esc_attr( $key ) . '">'
			. '<div class="rooster-lms-card__header"><h3 class="rooster-lms-card__title" id="rooster-lms-settings-' . esc_attr( $key ) . '">' . esc_html( $title ) . '</h3></div>'
			. '<div class="rooster-lms-card__body">' . $body . '</div></section>';
	}

	private static function field( string $name, string $label, string $value, string $type = 'text', string $extra = '', string $help = '' ): string {
		$id = 'rooster-lms-set-' . $name;
		return '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>'
			. '<input class="rooster-lms-input" type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . $extra . ( '' !== $help ? ' aria-describedby="' . esc_attr( $id ) . '-help"' : '' ) . '>'
			. ( '' !== $help ? '<span class="rooster-lms-field__help" id="' . esc_attr( $id ) . '-help">' . esc_html( $help ) . '</span>' : '' ) . '</p>';
	}

	private static function form( string $route, string $method, string $fields, string $label, string $extra = '', string $variant = 'primary' ): string {
		return '<form class="rooster-lms-account-page__form" method="post" data-rl-rest="' . esc_attr( $route ) . '" data-rl-method="' . esc_attr( $method ) . '"' . $extra . ' novalidate>'
			. $fields
			. '<p class="rooster-lms-account-page__form-msg" role="status" aria-live="polite"></p>'
			. '<p>' . Ui::button( $label, $variant, array( 'type' => 'submit' ) ) . '</p></form>';
	}

	private static function profile_form( array $p ): string {
		$fields  = '<div class="rooster-lms-account-page__grid">'
			. self::field( 'first_name', __( 'First name', 'rooster-lms' ), (string) $p['first_name'], 'text', ' autocomplete="given-name" maxlength="60"' )
			. self::field( 'last_name', __( 'Last name', 'rooster-lms' ), (string) $p['last_name'], 'text', ' autocomplete="family-name" maxlength="60"' )
			. '</div>';
		$choices = array();
		foreach ( (array) $p['display_choices'] as $choice ) {
			$choices[ (string) $choice ] = (string) $choice;
		}
		$fields .= '<p class="rooster-lms-field">' . Markup::select( 'display_name', __( 'Name shown to others', 'rooster-lms' ), $choices, (string) $p['display_name'], ' class="rooster-lms-select" id="rooster-lms-set-display_name"' ) . '</p>';
		if ( $p['email_locked'] ) {
			$fields .= self::field( 'email', __( 'E-mail address', 'rooster-lms' ), (string) $p['email'], 'email', ' readonly aria-readonly="true"', __( 'Your organisation manages this address.', 'rooster-lms' ) );
		} else {
			$fields .= self::field( 'email', __( 'E-mail address', 'rooster-lms' ), (string) $p['email'], 'email', ' autocomplete="email" maxlength="254" data-rl-email="' . esc_attr( (string) $p['email'] ) . '"' )
				. '<div class="rooster-lms-account-page__when-email" hidden>' . self::field( 'current_password', __( 'Current password (needed to change your e-mail address)', 'rooster-lms' ), '', 'password', ' autocomplete="current-password"', __( 'We send a notice to your old address.', 'rooster-lms' ) ) . '</div>';
		}
		$languages = array( '' => __( 'Site default', 'rooster-lms' ) ) + (array) $p['languages'];
		$fields   .= '<p class="rooster-lms-field">' . Markup::select( 'locale', __( 'Language', 'rooster-lms' ), $languages, (string) $p['locale'], ' class="rooster-lms-select" id="rooster-lms-set-locale"' ) . '</p>';
		return self::form( 'me/profile', 'PATCH', $fields, __( 'Save profile', 'rooster-lms' ), ' data-rl-reload' );
	}

	private static function layout_form( int $user_id ): string {
		$width  = \RoosterLMS\UI\PortalWidth::of( $user_id );
		$fields = '<p class="rooster-lms-field">' . \RoosterLMS\UI\Ui::check( '<input type="checkbox" name="portal_full" value="1"' . checked( $width['full'], true, false ) . '>', esc_html__( 'Full width: the portal uses the whole width of the window', 'rooster-lms' ), array( 'markup' => 'lms' ) ) . '</p>'
			. self::field( 'portal_pad', __( 'Space on the left and on the right (pixels)', 'rooster-lms' ), (string) $width['pad'], 'number', ' min="0" max="' . \RoosterLMS\UI\PortalWidth::PAD_MAX . '" step="4" inputmode="numeric"', __( 'Used while the portal is full width.', 'rooster-lms' ) );
		return self::form( 'me/layout', 'PATCH', $fields, __( 'Save layout', 'rooster-lms' ) );
	}

	private static function password_form(): string {
		$fields = self::field( 'current', __( 'Current password', 'rooster-lms' ), '', 'password', ' autocomplete="current-password" required' )
			. '<div class="rooster-lms-account-page__grid">'
			. self::field( 'new', __( 'New password', 'rooster-lms' ), '', 'password', ' autocomplete="new-password" required minlength="8"', __( 'At least 8 characters, with letters and numbers.', 'rooster-lms' ) )
			. self::field( 'repeat', __( 'New password again', 'rooster-lms' ), '', 'password', ' autocomplete="new-password" required minlength="8"' )
			. '</div>';
		return self::form( 'me/password', 'POST', $fields, __( 'Change password', 'rooster-lms' ), ' data-rl-clear' );
	}

	private static function sessions( int $others ): string {
		$text = 0 === $others
			? __( 'You are not logged in anywhere else.', 'rooster-lms' )
			/* translators: %s: number of other sessions. */
			: sprintf( _n( 'You are also logged in on %s other device or browser.', 'You are also logged in on %s other devices or browsers.', $others, 'rooster-lms' ), Format::number( $others ) );
		return '<p>' . esc_html( $text ) . '</p>' . ( $others > 0 ? self::form( 'me/sessions/others', 'POST', '', __( 'Log out of all other devices', 'rooster-lms' ), ' data-rl-reload', 'secondary' ) : '' );
	}

	private static function organisation( AccountViewer $viewer ): string {
		$m = Services::member_repo()->current_for_user( $viewer->id() );
		if ( null === $m ) {
			return '';
		}
		$org = Services::org_repo()->get( $m->org_id );
		if ( null === $org ) {
			return '';
		}
		$lang = Switcher::current();
		$roles = \RoosterLMS\Orgs\ManagerTitles::role_labels( $m->roles, $org );
		$rows = array(
			array( __( 'Organisation', 'rooster-lms' ), Services::org_repo()->names( array( $org->id ), $lang )[ $org->id ] ?? $org->name ),
			array( __( 'Role', 'rooster-lms' ), implode( ', ', $roles ) ),
		);
		if ( $m->location_id > 0 ) {
			Services::org_unit_repo()->for_org( $m->org_id, true );
			$unit = Services::org_unit_repo()->get( $m->location_id );
			if ( null !== $unit && ! $unit->is_root() && $unit->org_id === $m->org_id ) {
				$rows[] = array( UnitLabels::label( $m->org_id, $unit ), UnitLabels::path( $unit->id, $lang ) );
			}
		}
		if ( $m->job_role_id > 0 ) {
			$rows[] = array( __( 'Job role', 'rooster-lms' ), (string) ( Services::job_role_repo()->names( array( $m->job_role_id ), $lang )[ $m->job_role_id ] ?? '' ) );
		}
		$rows   = array_merge( $rows, self::field_rows( $org, (int) $m->user_id, $lang ) );
		$status = self::staff_status( $m );
		if ( '' !== $status ) {
			$rows[] = array( __( 'Staff status', 'rooster-lms' ), $status );
		}
		if ( null !== $m->active_until ) {
			$rows[] = array( __( 'Active until', 'rooster-lms' ), Markup::day( $m->active_until ) );
		}
		$html = '';
		foreach ( $rows as list( $label, $value ) ) {
			if ( '' !== $value ) {
				$html .= '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
			}
		}
		return '<dl class="rooster-lms-account-page__facts">' . $html . '</dl><p class="rooster-lms-field__help">' . esc_html__( 'Your organisation keeps these details. Ask your manager about changes.', 'rooster-lms' ) . '</p>';
	}

	private static function organisations( array $memberships ): string {
		$home = Services::orgs()->home_membership( (int) $memberships[0]->user_id );
		usort(
			$memberships,
			static fn( \RoosterLMS\Orgs\Membership $a, \RoosterLMS\Orgs\Membership $b ): int => array( null !== $home && $a->org_id === $home->org_id ? 0 : 1, $a->org_id ) <=> array( null !== $home && $b->org_id === $home->org_id ? 0 : 1, $b->org_id )
		);
		$lang  = Switcher::current();
		$orgs  = Services::org_repo()->get_many( array_map( static fn( \RoosterLMS\Orgs\Membership $m ): int => $m->org_id, $memberships ) );
		$names = Services::org_repo()->names( array_keys( $orgs ), $lang );
		$jobs  = Services::job_role_repo()->names( array_values( array_filter( array_map( static fn( \RoosterLMS\Orgs\Membership $m ): int => (int) $m->job_role_id, $memberships ) ) ), $lang );
		$html  = '';
		foreach ( $memberships as $m ) {
			$org = $orgs[ $m->org_id ] ?? null;
			if ( null === $org ) {
				continue;
			}
			$name  = $names[ $org->id ] ?? $org->name;
			$roles = \RoosterLMS\Orgs\ManagerTitles::role_labels( $m->roles, $org );
			$rows  = array( array( __( 'Role', 'rooster-lms' ), implode( ', ', $roles ) ) );
			$units = Services::placement_repo()->units_of( $m->org_id, $m->user_id );
			if ( array() !== $units ) {
				Services::org_unit_repo()->for_org( $m->org_id, true );
				foreach ( $units as $unit_id ) {
					$unit = Services::org_unit_repo()->get( (int) $unit_id );
					if ( null !== $unit && ! $unit->is_root() && $unit->org_id === $m->org_id ) {
						$rows[] = array( UnitLabels::label( $org, $unit, false, $lang ), UnitLabels::path( $unit->id, $lang ) );
					}
				}
			}
			if ( $m->job_role_id > 0 ) {
				$rows[] = array( __( 'Job role', 'rooster-lms' ), (string) ( $jobs[ $m->job_role_id ] ?? '' ) );
			}
			$rows   = array_merge( $rows, self::field_rows( $org, (int) $m->user_id, $lang ) );
			$status = self::staff_status( $m );
			if ( '' !== $status ) {
				$rows[] = array( __( 'Staff status', 'rooster-lms' ), $status );
			}
			if ( null !== $m->active_until ) {
				$rows[] = array( __( 'Active until', 'rooster-lms' ), Markup::day( $m->active_until ) );
			}
			$facts = '';
			foreach ( $rows as list( $label, $value ) ) {
				if ( '' !== $value ) {
					$facts .= '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
				}
			}
			$html .= '<div class="rooster-lms-account-page__membership" data-org="' . (int) $m->org_id . '"><h4 class="rooster-lms-account-page__membership-title">' . esc_html( $name ) . '</h4>'
				. '<dl class="rooster-lms-account-page__facts">' . $facts . '</dl></div>';
		}
		if ( '' === $html ) {
			return '';
		}
		return $html . '<p class="rooster-lms-field__help">' . esc_html__( 'Each organisation keeps its own details. Ask its manager about changes.', 'rooster-lms' ) . '</p>';
	}

	private static function field_rows( Org $org, int $user_id, string $lang ): array {
		$structure = FieldSet::for_settings( $org->settings );
		if ( ! $structure->has_fields() || ! FieldValues::ready() ) {
			return array();
		}
		$asked = array_filter( $structure->asked(), static fn( FieldDef $d ): bool => FieldDef::FIELD === $d->entry );
		if ( array() === $asked ) {
			return array();
		}
		$values = FieldValues::read( $org->id, array( $user_id ) )[ $user_id ] ?? array();
		if ( array() === $values ) {
			return array();
		}
		$shown = Names::match( $lang ) === Names::match( Names::default_language() ) ? '' : $lang;
		$out   = array();
		foreach ( FieldSet::of( $org, $shown )->asked() as $def ) {
			if ( FieldDef::FIELD !== $def->entry || ! isset( $values[ $def->id ] ) || '' === $values[ $def->id ] ) {
				continue;
			}
			$out[] = array( $def->shown(), self::field_value( $def, $values[ $def->id ] ) );
		}
		return $out;
	}

	private static function field_value( FieldDef $def, string $value ): string {
		switch ( $def->kind ) {
			case 'select':
				foreach ( $def->opts as $opt ) {
					if ( (int) $opt['id'] === (int) $value ) {
						return (string) ( $opt['shown'] ?? $opt['label'] );
					}
				}
				return '';
			case 'yesno':
				return '1' === $value ? __( 'Yes', 'rooster-lms' ) : __( 'No', 'rooster-lms' );
			case 'date':
				return Markup::day( $value );
			default:
				return $value;
		}
	}

	private static function staff_status( \RoosterLMS\Orgs\Membership $m ): string {
		return StaffStatus::label( StaffStatus::effective( $m, \RoosterLMS\Core\Clock::org_today( $m->org_id ) ) );
	}

	private static function data(): string {
		return '<p>' . esc_html__( 'Ask for a copy of the personal data this site keeps about you, or for its erasure. We send you an e-mail to confirm the request first.', 'rooster-lms' ) . '</p>'
			. '<div class="rooster-lms-account-page__actions">'
			. self::form( 'me/data-requests', 'POST', '<input type="hidden" name="type" value="export">', __( 'Download my data', 'rooster-lms' ), '', 'secondary' )
			. self::form( 'me/data-requests', 'POST', '<input type="hidden" name="type" value="erase">', __( 'Request erasure', 'rooster-lms' ), ' data-rl-confirm="' . esc_attr__( 'Ask for your personal data to be erased? Once an administrator erases it, it cannot be restored.', 'rooster-lms' ) . '"', 'destructive' )
			. '</div>';
	}
}
