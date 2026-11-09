<?php

namespace RoosterLMS\Admin\Plans;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Confirmation;
use RoosterLMS\Admin\OrgHandlers;
use RoosterLMS\Admin\OrgsPage;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\Tables\StaticTable;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Plans\AssignmentStatus;
use RoosterLMS\Plans\PlanService;
use RoosterLMS\S1b\OrgPlan;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OrgPlanTab {

	public const TAB = 'plan';

	public const OP = 'rl_plan_op';

	public static function tabs( $tabs ) {
		if ( is_array( $tabs ) && current_user_can( PlanService::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			$tabs[ self::TAB ] = array(
				'label'    => __( 'Plan', 'rooster-lms' ),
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
		if ( ! $org instanceof Org ) {
			return;
		}
		echo wp_kses( self::html( $org ), Kses::admin() );
	}

	public static function html( Org $org ): string {
		$lang    = Switcher::current();
		$summary = OrgPlan::summary( $org->id, $lang );
		$current = $summary['current'];
		$html  = Card::open_html( OrgsPage::PAGE, 'plan' ) . PlanNotice::current();
		if ( '' !== $summary['banner'] ) {
			$html .= \RoosterLMS\UI\Ui::notice( $summary['banner'], 'warning' );
		}
		$limit = null === $summary['seat_limit'] ? __( 'unlimited', 'rooster-lms' ) : Format::number( (int) $summary['seat_limit'] );
		$rows  = array(
			self::row( 'plan', __( 'Plan', 'rooster-lms' ), null === $current ? __( 'No plan', 'rooster-lms' ) : (string) $current['plan'] . ' — ' . (string) $current['status_label'] ),
			/* translators: 1: seats in use, 2: seat limit (a number or "unlimited"). */
			self::row( 'seats', __( 'Seats', 'rooster-lms' ), sprintf( __( '%1$s used of %2$s', 'rooster-lms' ), Format::number( (int) $summary['seats_used'] ), $limit ) ),
		);
		if ( null !== $current ) {
			$period = Format::date( (string) $current['starts_at'] ) . ' – ' . ( null === $current['ends_at'] ? __( 'no end', 'rooster-lms' ) : Format::date( (string) $current['ends_at'] ) );
			$rows[] = self::row( 'period', __( 'Period', 'rooster-lms' ), $period );
			if ( null !== $current['grace_ends_at'] ) {
				$rows[] = self::row( 'grace', __( 'Grace until', 'rooster-lms' ), Format::date( (string) $current['grace_ends_at'] ) );
			}
		}
		$html .= '<div class="rooster-lms-org-plan" data-rl-org-plan="' . esc_attr( (string) $org->id ) . '">' . Card::rows_html( $rows ) . '</div>' . Card::close_html();
		$html .= self::operations( $org, $current, $lang );
		return $html . self::history( $summary['history'] );
	}

	public static function save( $org ): void {
		if ( ! $org instanceof Org ) {
			return;
		}
		if ( ! current_user_can( PlanService::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			wp_die( esc_html__( 'Sorry, you are not allowed to manage plans.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$in = array(
			'op'      => Request::posted_key( self::OP ),
			'plan_id' => Request::posted_int( 'rl_plan_id' ),
			'ends_at' => Request::posted_text( 'rl_plan_ends', 10 ),
			'seats'   => Request::posted_text( 'rl_plan_seats', 12 ),
			'confirm' => Request::posted_text( 'confirm', 64 ),
		);
		if ( 'preview' === $in['op'] ) {
			self::preview_page( $org, $in['plan_id'] );
			return;
		}
		$out = self::handle( $org, $in, Actor::admin( get_current_user_id() ) );
		if ( isset( $out['change'] ) ) {
			Confirmation::ask( $out['change'], OrgHandlers::nonce_action( 'rooster_lms_org_tab_save' ), self::url( $org->id ), array( 'org', 'tab', self::OP, 'rl_plan_id', 'rl_plan_ends', 'rl_plan_seats' ) );
			return;
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( PlanNotice::url( self::url( $org->id ), $out['key'], $out['count'] ) ) );
		exit;
	}

	public static function handle( Org $org, array $in, Actor $actor ): array {
		$op = (string) ( $in['op'] ?? '' );
		if ( '' === $op ) {
			return array(
				'key'   => 'nothing',
				'count' => 0,
			);
		}
		try {
			$result = OrgPlan::apply( $org->id, $op, $in, $actor );
		} catch ( DomainError $e ) {
			return array(
				'key'   => PlanNotice::of_error( $e ),
				'count' => (int) ( $e->data['in_use'] ?? 0 ),
			);
		}
		if ( null === $result['assignment'] && $result['change']->needs_confirmation ) {
			return array( 'change' => $result['change'] );
		}
		$keys = array(
			'assign' => 'plan_assigned',
			'extend' => 'plan_extended',
			'seats'  => 'plan_seats',
			'cancel' => 'plan_cancelled',
		);
		return array(
			'key'   => $keys[ $op ] ?? 'nothing',
			'count' => 0,
		);
	}

	private static function preview_page( Org $org, int $plan_id ): void {
		try {
			$p = OrgPlan::preview( $org->id, $plan_id, Switcher::current() );
		} catch ( DomainError $e ) {
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( PlanNotice::url( self::url( $org->id ), PlanNotice::of_error( $e ) ) ) );
			exit;
		}
		wp_die(
			wp_kses( Confirmation::styles_html(), Confirmation::LINK_TAGS ) . wp_kses( self::preview_html( $org, $plan_id, $p ), Kses::admin() ),
			esc_html__( 'Change the plan', 'rooster-lms' ),
			array(
				'response'  => 200,
				'back_link' => false,
			)
		);
	}

	public static function preview_html( Org $org, int $plan_id, array $p ): string {
		$title = OrgPlan::titles( array( $plan_id ), Switcher::current() )[ $plan_id ] ?? '';
		/* translators: %s: plan name. */
		$html  = '<div class="rooster-lms-admin rooster-lms-confirm"><h1>' . esc_html( sprintf( __( 'Change the plan to “%s”', 'rooster-lms' ), $title ) ) . '</h1>';
		$list  = static function ( array $titles, string $none ): string {
			if ( array() === $titles ) {
				return '<p>' . esc_html( $none ) . '</p>';
			}
			$out = '<ul>';
			foreach ( $titles as $course ) {
				$out .= '<li>' . esc_html( (string) $course ) . '</li>';
			}
			return $out . '</ul>';
		};
		$html .= '<h2>' . esc_html__( 'Courses added', 'rooster-lms' ) . '</h2>' . $list( (array) $p['added'], __( 'None.', 'rooster-lms' ) );
		$html .= '<h2>' . esc_html__( 'Courses of the current plan that the new plan does not include', 'rooster-lms' ) . '</h2>' . $list( (array) $p['removed'], __( 'None.', 'rooster-lms' ) );
		$seats = null === $p['seats'] ? __( 'unlimited', 'rooster-lms' ) : Format::number( (int) $p['seats'] );
		/* translators: 1: seats of the new plan, 2: people in the organisation. */
		$html .= '<p>' . esc_html( sprintf( __( 'Seats: %1$s (the organisation has %2$s people).', 'rooster-lms' ), $seats, Format::number( (int) $p['seats_used'] ) ) ) . '</p>';
		if ( ! $p['seats_ok'] ) {
			$html .= '<p><strong>' . esc_html__( 'The new plan has fewer seats than the people in the organisation: it cannot be applied until people leave or the seats are raised.', 'rooster-lms' ) . '</strong></p>';
		}
		$html .= '<p>' . esc_html__( 'The courses join the organisation\'s catalogue and the plan\'s access template becomes its matrix; if that removes many course assignments, you confirm once more. Progress and certificates are kept.', 'rooster-lms' ) . '</p>';
		$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$html .= '<input type="hidden" name="action" value="rooster_lms_org_tab_save" />';
		$html .= '<input type="hidden" name="org" value="' . esc_attr( (string) $org->id ) . '" />';
		$html .= '<input type="hidden" name="tab" value="' . esc_attr( self::TAB ) . '" />';
		$html .= '<input type="hidden" name="' . esc_attr( self::OP ) . '" value="assign" />';
		$html .= '<input type="hidden" name="rl_plan_id" value="' . esc_attr( (string) $plan_id ) . '" />';
		$html .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( OrgHandlers::nonce_action( 'rooster_lms_org_tab_save' ) ) ) . '" />';
		$html .= '<p class="submit">' . Ui::button(
			__( 'Apply the plan', 'rooster-lms' ),
			'primary',
			array(
				'type'     => 'submit',
				'disabled' => ! $p['seats_ok'],
			)
		) . ' ' . Ui::button( __( 'Cancel', 'rooster-lms' ), 'secondary', array( 'href' => self::url( $org->id ) ) ) . '</p>';
		return $html . '</form></div>';
	}

	private static function operations( Org $org, ?array $current, string $lang ): string {
		$choices = OrgPlan::choices( $lang );
		$html    = Card::open_html( OrgsPage::PAGE, 'plan_change' );
		if ( array() === $choices ) {
			$html .= Card::empty_state_html(
				__( 'There is no organisation plan yet.', 'rooster-lms' ),
				'',
				\RoosterLMS\UI\Ui::button(
					__( 'Add a plan', 'rooster-lms' ),
					'secondary',
					array(
						'href' => PlansPage::url( array( 'action' => 'new' ) ),
						'size' => 'sm',
					)
				)
			);
		} else {
			$options = '';
			foreach ( $choices as $id => $title ) {
				$options .= '<option value="' . esc_attr( (string) $id ) . '"' . selected( null !== $current && (int) $current['plan_id'] === $id, true, false ) . '>' . esc_html( $title ) . '</option>';
			}
			$html .= self::form_open( $org, 'rooster-lms-org-plan-change-form' )
				. Card::rows_html( array( Field::row( __( 'Plan', 'rooster-lms' ), '<select id="rooster-lms-org-plan-id" name="rl_plan_id">' . $options . '</select>', '', array( 'for' => 'rooster-lms-org-plan-id' ) ) ) )
				. '</form>' . Card::footer_html() . self::op_button( __( 'Preview the change', 'rooster-lms' ), 'preview', 'secondary', '', 'rooster-lms-org-plan-change-form' );
		}
		$html .= Card::close_html();
		if ( null === $current ) {
			return $html;
		}
		$open   = in_array( $current['status'], array( 'pending', 'active', 'grace' ), true );
		$lapsed = AssignmentStatus::LAPSED->slug() === $current['status'];
		$html  .= Card::open_html( OrgsPage::PAGE, 'plan_extend' ) . self::form_open( $org, 'rooster-lms-org-plan-extend-form' );
		$html  .= Card::rows_html(
			array(
				Field::row(
					__( 'New end date', 'rooster-lms' ),
					'<input type="date" id="rooster-lms-org-plan-ends" name="rl_plan_ends" aria-describedby="rooster-lms-org-plan-ends-help" />',
					__( 'Empty date: one more term of the plan from its current end. Renewing a lapsed plan restores the courses it suspended.', 'rooster-lms' ),
					array( 'for' => 'rooster-lms-org-plan-ends' )
				),
			)
		) . '</form>';
		$html .= Card::footer_html() . self::op_button( $lapsed ? __( 'Renew', 'rooster-lms' ) : __( 'Extend', 'rooster-lms' ), 'extend', 'secondary', '', 'rooster-lms-org-plan-extend-form' );
		if ( $lapsed ) {
			$html .= Card::note_html( __( 'While the plan is lapsed, a job-role change cannot bring the plan\'s courses back: they are suspended again at once.', 'rooster-lms' ) );
		}
		$html .= Card::close_html();
		if ( $open ) {
			$seats = null === $current['seats'] ? '' : (string) (int) $current['seats'];
			$html .= Card::open_html( OrgsPage::PAGE, 'plan_seats' ) . self::form_open( $org, 'rooster-lms-org-plan-seats-form' );
			$html .= Card::rows_html(
				array(
					Field::row(
						__( 'Seats', 'rooster-lms' ),
						'<input type="number" class="small-text" min="0" max="1000000" id="rooster-lms-org-plan-seats" name="rl_plan_seats" value="' . esc_attr( $seats ) . '" aria-describedby="rooster-lms-org-plan-seats-help" />',
						__( 'Empty: unlimited. Never fewer than the people already in the organisation.', 'rooster-lms' ),
						array( 'for' => 'rooster-lms-org-plan-seats' )
					),
				)
			) . '</form>';
			$html .= Card::footer_html() . self::op_button( __( 'Set seats', 'rooster-lms' ), 'seats', 'secondary', '', 'rooster-lms-org-plan-seats-form' ) . Card::close_html();
			$html .= Card::open_html( OrgsPage::PAGE, 'plan_cancel' ) . self::form_open( $org, 'rooster-lms-org-plan-cancel-form' ) . '</form>';
			$html .= Card::footer_html() . self::op_button( __( 'Cancel the plan', 'rooster-lms' ), 'cancel', 'destructive', __( 'Cancel the plan now? The courses it gave are suspended; progress and certificates are kept.', 'rooster-lms' ), 'rooster-lms-org-plan-cancel-form' ) . Card::close_html();
		}
		return $html;
	}

	private static function op_button( string $label, string $op, string $variant = 'secondary', string $confirm = '', string $form = '' ): string {
		$asks = '' !== $confirm ? Ui::confirm( $confirm, $label, 'destructive' === $variant ) : null;
		return Ui::button(
			$label,
			$variant,
			array(
				'type'  => 'submit',
				'name'  => self::OP,
				'value' => $op,
				'form'  => '' !== $form ? $form : null,
			) + ( null !== $asks ? $asks['attrs'] : array() )
		) . ( null !== $asks ? $asks['dialog'] : '' );
	}

	private static function form_open( Org $org, string $id = '' ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rooster-lms-extension-tab rooster-lms-org-plan__form"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '>'
			. OrgHandlers::hidden_fields( 'rooster_lms_org_tab_save', $org->id, self::TAB );
	}

	private static function history( array $history ): string {
		if ( array() === $history ) {
			return '';
		}
		$rows = array();
		foreach ( $history as $a ) {
			$rows[] = StaticTable::row_of(
				sprintf(
					'<tr data-assignment="%1$d"><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td></tr>',
					(int) $a['id'],
					esc_html( (string) $a['plan'] ),
					esc_html( (string) $a['status_label'] ),
					esc_html( null === $a['seats'] ? __( 'Unlimited', 'rooster-lms' ) : Format::number( (int) $a['seats'] ) ),
					esc_html( Format::date( (string) $a['starts_at'] ) ),
					esc_html( null === $a['ends_at'] ? __( 'No end', 'rooster-lms' ) : Format::date( (string) $a['ends_at'] ) )
				)
			);
		}
		return Card::open_html( OrgsPage::PAGE, 'plan_history', array( 'flush' => true ) ) . DataTable::render(
			new StaticTable(
				'admin.org-plan-history',
				array(
					new Column( 'plan', __( 'Plan', 'rooster-lms' ), false, 'start', false ),
					new Column( 'status', __( 'Status', 'rooster-lms' ) ),
					new Column( 'seats', __( 'Seats', 'rooster-lms' ), false, 'end' ),
					new Column( 'starts', __( 'Started', 'rooster-lms' ) ),
					new Column( 'ends', __( 'Ends', 'rooster-lms' ) ),
				),
				$rows,
				array(
					'class'   => 'rooster-lms-org-plan-history',
					'caption' => __( 'Plan history', 'rooster-lms' ),
					'mode'    => 'none',
					'cap'     => AdminModule::ORGS_CAP,
				)
			)
		) . Card::close_html();
	}

	private static function row( string $key, string $label, string $value ): string {
		return Field::row( $label, esc_html( $value ), '', array( 'id' => 'rooster-lms-org-plan-summary-' . $key . '-row' ) );
	}
}
