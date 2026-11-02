<?php

namespace RoosterLMS\S1b;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Plans\AssignmentStatus;
use RoosterLMS\Plans\PlanAssignment;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class PortalPlan {

	public const ALERTS = 'rooster_lms_plan_alerts';

	private static array $latest = array();

	public static function portal( $html, $block = array() ) {
		unset( $block );
		if ( ! is_string( $html ) || 1 !== preg_match( '/^(\s*<div\b[^>]*\bdata-org="(\d+)"[^>]*>)/', $html, $m ) ) {
			return $html;
		}
		$org_id = (int) $m[2];
		$banner = self::banner( $org_id );
		return '' === $banner ? $html : $m[1] . $banner . substr( $html, strlen( $m[1] ) );
	}

	public static function dashboard( $html, $block = array() ) {
		if ( ! is_string( $html ) ) {
			return $html;
		}
		$org_id = is_array( $block ) ? (int) ( $block['attrs']['orgId'] ?? 0 ) : 0;
		if ( $org_id <= 0 && 1 === preg_match( '/\bdata-org="(\d+)"/', $html, $m ) ) {
			$org_id = (int) $m[1];
		}
		$card = self::card( $org_id );
		if ( '' === $card ) {
			return $html;
		}
		return 1 === preg_match( '/^(\s*<div\b[^>]*>)/', $html, $open ) ? $open[1] . $card . substr( $html, strlen( $open[1] ) ) : $card . $html;
	}

	public static function banner( int $org_id ): string {
		$alerts = Module::autoloaded( self::ALERTS );
		if ( ! is_array( $alerts ) || ! isset( $alerts[ $org_id ] ) ) {
			return '';
		}
		$a = self::visible( $org_id );
		if ( null === $a || ( AssignmentStatus::GRACE !== $a->status && AssignmentStatus::LAPSED !== $a->status ) ) {
			return '';
		}
		$text = OrgPlan::banner( $a, OrgPlan::titles( array( $a->plan_id ), Switcher::current() )[ $a->plan_id ] ?? '' );
		return '' === $text ? '' : '<div class="rooster-lms-org-portal__plan-banner" data-rl-plan-status="' . esc_attr( $a->status->slug() ) . '"' . \RoosterLMS\Blocks\Markup::ui_attr( 'plans/portal-banner' ) . '>' . Ui::notice( $text, AssignmentStatus::LAPSED === $a->status ? 'destructive' : 'warning' ) . '</div>';
	}

	public static function card( int $org_id ): string {
		$a = self::visible( $org_id );
		if ( null === $a || ( ! $a->is_open() && AssignmentStatus::LAPSED !== $a->status ) ) {
			return '';
		}
		$org   = Services::org_repo()->get( $org_id );
		$title = OrgPlan::titles( array( $a->plan_id ), Switcher::current() )[ $a->plan_id ] ?? '';
		$used  = Services::plan_repo()->seats_in_use( $org_id );
		$limit = null === $org || null === $org->seat_limit ? __( 'unlimited', 'rooster-lms' ) : Format::number( (int) $org->seat_limit );
		$rows  = array(
			__( 'Status', 'rooster-lms' ) => OrgPlan::status_label( $a->status ),
			/* translators: 1: seats in use, 2: seat limit (a number or "unlimited"). */
			__( 'Seats', 'rooster-lms' )  => sprintf( __( '%1$s used of %2$s', 'rooster-lms' ), Format::number( $used ), $limit ),
			__( 'Ends', 'rooster-lms' )   => null === $a->ends_at ? __( 'No end', 'rooster-lms' ) : Format::date( $a->ends_at ),
		);
		$body  = '<dl class="rooster-lms-org-plan-card__facts">';
		foreach ( $rows as $label => $value ) {
			$body .= '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
		}
		$body .= '</dl>';
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::SCHEDULE );
		return '<section class="rooster-lms-card rooster-lms-org-plan-card" data-rl-plan="' . esc_attr( (string) $a->plan_id ) . '" aria-labelledby="rooster-lms-org-plan-' . esc_attr( (string) $org_id ) . '"' . \RoosterLMS\Blocks\Markup::ui_attr( 'plans/portal-card' ) . '>'
			. '<div class="rooster-lms-card__header"><h3 class="rooster-lms-card__title" id="rooster-lms-org-plan-' . esc_attr( (string) $org_id ) . '">'
			/* translators: %s: plan name. */
			. esc_html( sprintf( __( 'Plan: %s', 'rooster-lms' ), $title ) ) . '</h3></div>'
			. '<div class="rooster-lms-card__body">' . $body . '</div></section>';
	}

	private static function visible( int $org_id ): ?PlanAssignment {
		$user = get_current_user_id();
		if ( $org_id <= 0 || $user <= 0 || ! OrgScope::for_user( $user )->can_manage( $org_id ) ) {
			return null;
		}
		if ( ! array_key_exists( $org_id, self::$latest ) ) {
			$row                     = Db::row( 'SELECT * FROM %i WHERE org_id = %d ORDER BY id DESC LIMIT 1', Db::table( 'plan_assignments' ), $org_id );
			self::$latest[ $org_id ] = null === $row ? false : PlanAssignment::from_row( $row );
		}
		$a = self::$latest[ $org_id ];
		return false === $a ? null : $a;
	}

	public static function on_status( $assignment_id, $status = '', $org_id = 0 ): void {
		unset( $assignment_id );
		self::alert( (int) $org_id, in_array( $status, array( AssignmentStatus::GRACE->slug(), AssignmentStatus::LAPSED->slug() ), true ) ? (string) $status : '' );
		self::reset();
	}

	public static function on_assigned( $assignment_id, $plan_id = 0, $org_id = 0 ): void {
		unset( $assignment_id, $plan_id );
		self::alert( (int) $org_id, '' );
		self::reset();
	}

	private static function alert( int $org_id, string $status ): void {
		if ( $org_id <= 0 ) {
			return;
		}
		$alerts = get_option( self::ALERTS, array() );
		$alerts = is_array( $alerts ) ? $alerts : array();
		if ( '' === $status && ! isset( $alerts[ $org_id ] ) ) {
			return;
		}
		if ( '' === $status ) {
			unset( $alerts[ $org_id ] );
		} else {
			$alerts[ $org_id ] = $status;
		}
		update_option( self::ALERTS, $alerts, true );
	}

	public static function reset(): void {
		self::$latest = array();
	}
}
