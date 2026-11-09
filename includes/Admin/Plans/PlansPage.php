<?php

namespace RoosterLMS\Admin\Plans;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\Tables\PlanAssignmentsTable;
use RoosterLMS\Admin\Tables\StaticTable;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Plans\Plan;
use RoosterLMS\Plans\PlanAssignment;
use RoosterLMS\Plans\PlanBadge;
use RoosterLMS\Plans\PlanCta;
use RoosterLMS\Plans\PlanKind;
use RoosterLMS\Plans\PlanOffer;
use RoosterLMS\Plans\PlanPeriod;
use RoosterLMS\Plans\PlanService;
use RoosterLMS\Plans\PlansModule;
use RoosterLMS\Plans\PlanStatus;
use RoosterLMS\S1b\OrgPlan;
use RoosterLMS\S1b\PlanLinks;
use RoosterLMS\S1b\PlanPrice;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Tabs;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class PlansPage {

	public const SLUG = 'rooster-lms-plans';

	public const SCRIPT = 'rooster-lms-plans-admin';

	public const ORDER_FORM = 'rooster-lms-plans-order-form';

	public const COURSE_LIMIT = 1000;

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public static function edit_url( int $plan_id ): string {
		return self::url(
			array(
				'action' => 'edit',
				'plan'   => $plan_id,
			)
		);
	}

	public const PAGE = 'plans';

	public const VIEW_ARG = 'view';

	public const STATUS_ARG = 'plan_status';

	public function render(): void {
		if ( ! current_user_can( PlanService::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			wp_die( esc_html__( 'Sorry, you are not allowed to manage plans.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$action = Request::action();
		if ( 'edit' === $action && Request::int( 'plan' ) > 0 ) {
			$this->render_edit( Request::int( 'plan' ) );
			return;
		}
		if ( 'new' === $action ) {
			$this->render_new();
			return;
		}
		$tabs = array(
			'plans'       => __( 'Plans', 'rooster-lms' ),
			'assignments' => __( 'Assignments', 'rooster-lms' ),
		);
		$view = Tabs::current( $tabs, array( 'arg' => self::VIEW_ARG ) );
		$here = 'assignments' === $view ? self::url( array( self::VIEW_ARG => 'assignments' ) ) : self::list_url( Request::key( self::STATUS_ARG ) );
		Page::open(
			self::PAGE,
			array(
				'aside'   => 'plans' === $view ? NameFields::language_bar( $here, 'list' ) : '',
				'actions' => Ui::button(
					__( 'Add new plan', 'rooster-lms' ),
					'primary',
					array(
						'href' => self::url( array( 'action' => 'new' ) ),
						'size' => 'sm',
					)
				),
				'class'   => 'rooster-lms-plans-admin',
			)
		);
		echo wp_kses( PlanNotice::current( true ), Kses::admin() );
		Tabs::strip(
			self::PAGE,
			array(
				'plans'       => array(
					'label' => $tabs['plans'],
					'url'   => EditLanguage::keep( self::url() ),
				),
				'assignments' => array(
					'label' => $tabs['assignments'],
					'url'   => self::url( array( self::VIEW_ARG => 'assignments' ) ),
				),
			),
			$view,
			array( 'arg' => self::VIEW_ARG )
		);
		if ( 'assignments' === $view ) {
			$this->render_assignments();
		} else {
			$this->render_list();
		}
		Page::close();
	}

	private static function list_url( string $status = '' ): string {
		return EditLanguage::keep( self::url( in_array( $status, array( 'active', 'hidden', 'archived' ), true ) ? array( self::STATUS_ARG => $status ) : array() ) );
	}

	private function render_list(): void {
		$filter   = Request::key( self::STATUS_ARG );
		$filter   = in_array( $filter, array( 'active', 'hidden', 'archived' ), true ) ? $filter : '';
		$statuses = match ( $filter ) {
			'hidden' => array( PlanStatus::HIDDEN ),
			'archived' => array( PlanStatus::ARCHIVED ),
			'active' => array( PlanStatus::ACTIVE ),
			default => array( PlanStatus::ACTIVE, PlanStatus::HIDDEN ),
		};
		$all    = Services::plan_repo()->list( PlanStatus::cases() );
		$count  = static fn( PlanStatus $s ): int => count( array_filter( $all, static fn( Plan $p ): bool => $s === $p->status ) );
		$views  = array(
			''         => array(
				'label' => __( 'Active and hidden', 'rooster-lms' ),
				'count' => $count( PlanStatus::ACTIVE ) + $count( PlanStatus::HIDDEN ),
			),
			'active'   => array(
				'label' => __( 'Active', 'rooster-lms' ),
				'count' => $count( PlanStatus::ACTIVE ),
			),
			'hidden'   => array(
				'label' => __( 'Hidden', 'rooster-lms' ),
				'count' => $count( PlanStatus::HIDDEN ),
			),
			'archived' => array(
				'label' => __( 'Archived', 'rooster-lms' ),
				'count' => $count( PlanStatus::ARCHIVED ),
			),
		);
		$plans  = array_values( array_filter( $all, static fn( Plan $p ): bool => in_array( $p->status, $statuses, true ) ) );
		$ids    = array_map( static fn( Plan $p ): int => $p->id, $plans );
		$lang   = NameFields::language();
		$titles = OrgPlan::titles( $ids, $lang );
		$counts = Services::plan_repo()->open_counts( $ids );
		$prices = PlanPrice::prices( $plans );
		$state  = self::language_state( $ids );
		$rows   = array();
		$last   = count( $plans ) - 1;
		foreach ( $plans as $n => $plan ) {
			$title   = (string) ( $titles[ $plan->id ] ?? '' );
			$edit    = self::edit_url( $plan->id );
			$actions = array(
				RowActions::edit( EditLanguage::link( $edit ) ),
				PlanStatus::ARCHIVED === $plan->status ? RowActions::restore( PlanHandlers::RESTORE, $plan->id ) : RowActions::archive( PlanHandlers::ARCHIVE, $plan->id ),
				RowActions::delete( PlanHandlers::DELETE, $plan->id, $title ),
			);
			$rows[]  = StaticTable::row_of(
				sprintf(
					'<tr data-plan="%1$d" draggable="true">%15$s<td class="rooster-lms-plans__order">%2$s<input type="hidden" name="order[]" value="%1$d" form="%17$s" />%3$s%5$s</td><td><strong><a href="%6$s">%7$s</a></strong>%16$s</td>%18$s<td>%8$s</td><td>%9$s</td><td>%10$s</td><td>%11$s</td><td>%12$s</td><td>%13$s</td><td>%14$s</td></tr>',
					(int) $plan->id,
					self::handle(),
					0 === $n ? '' : self::move_link( $plan->id, 'up', $title, $ids ),
					'',
					$last === $n ? '' : self::move_link( $plan->id, 'down', $title, $ids ),
					esc_url( EditLanguage::link( $edit ) ),
					esc_html( $title ),
					esc_html( self::kind_label( $plan->kind ) ),
					esc_html( PlanKind::ORGANISATION === $plan->kind ? ( null === $plan->seat_limit ? __( 'Unlimited', 'rooster-lms' ) : Format::number( $plan->seat_limit ) ) : '—' ),
					esc_html( PlanPrice::term_text( $plan ) ),
					'' !== ( $prices[ $plan->id ] ?? '' ) ? wp_kses_post( $prices[ $plan->id ] ) : '—',
					esc_html( self::cta_label( $plan->cta ) . ( PlanLinks::available( $plan->cta ) ? '' : ' (' . __( 'needs Rooster LMS Pro', 'rooster-lms' ) . ')' ) ),
					esc_html( Format::number( $counts[ $plan->id ] ?? 0 ) ),
					esc_html( self::status_label( $plan->status ) ),
					DataTable::check_cell( $plan->id, \RoosterLMS\Admin\JobRolesPage::select_label( $title ) ),
					RowActions::html( $actions ),
					esc_attr( self::ORDER_FORM ),
					EditLanguage::cell( $state, $plan->id, $edit )
				),
				array(
					'plan'        => $title,
					'assignments' => $counts[ $plan->id ] ?? 0,
				)
			);
		}
		Card::open( self::PAGE, 'list', array( 'flush' => true ) );
		echo '<form id="' . esc_attr( self::ORDER_FORM ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . wp_kses( AdminPost::fields( PlanHandlers::ORDER ), Kses::admin() ) . '</form><div class="rooster-lms-plans-order">';
		DataTable::display(
			( new StaticTable(
				'admin.plans',
				EditLanguage::with_column(
					array(
						new Column( 'order', _x( 'Order', 'sort position', 'rooster-lms' ), false, 'start', false, width: 'min' ),
						new Column( 'plan', __( 'Plan', 'rooster-lms' ), false, 'start', false ),
						new Column( 'kind', __( 'For', 'rooster-lms' ) ),
						new Column( 'seats', __( 'Seats', 'rooster-lms' ), false, 'end' ),
						new Column( 'period', __( 'Term', 'rooster-lms' ) ),
						new Column( 'price', __( 'Price', 'rooster-lms' ), false, 'end' ),
						new Column( 'cta', __( 'Call to action', 'rooster-lms' ) ),
						new Column( 'assignments', __( 'Assignments', 'rooster-lms' ), false, 'end' ),
						new Column( 'status', __( 'Status', 'rooster-lms' ) ),
					),
					'plan'
				),
				$rows,
				array(
					'class'       => 'rooster-lms-plans-table',
					'caption'     => __( 'Plans', 'rooster-lms' ),
					'mode'        => 'none',
					'cap'         => PlanService::CAP,
					'base'        => self::list_url( $filter ),
					'empty'       => __( 'No plans yet. Add one to sell or open accounts with it.', 'rooster-lms' ),
					'bulk'        => Bulk::standard( 'archived' === $filter ? 'archived' : 'active' ),
					'bulk_fields' => Bulk::fields( PlanHandlers::BULK ),
				)
			) )->with_views( \RoosterLMS\Admin\StateViews::table( self::list_url(), self::STATUS_ARG, $views, $filter, __( 'Plans by status', 'rooster-lms' ) ) )
		);
		echo '</div>';
		if ( count( $plans ) > 1 ) {
			Card::footer();
			echo wp_kses(
				Ui::button(
					__( 'Save order', 'rooster-lms' ),
					'secondary',
					array(
						'type'               => 'submit',
						'form'               => self::ORDER_FORM,
						'data-rl-plans-save' => true,
					)
				),
				Kses::admin()
			);
			Card::note( __( 'Drag the rows, or use the arrows. The plans grid shows them in this order.', 'rooster-lms' ) );
		}
		Card::close();
	}

	private static function handle(): string {
		$icon = Ui::kit_markup() && class_exists( '\Rooster\Admin\Icons' ) ? \Rooster\Admin\Icons::svg( 'grip-vertical', 16 ) : '';
		return '' !== $icon
			? '<span class="rooster-lms-plans__handle" aria-hidden="true">' . $icon . '</span>'
			: '<span class="rooster-lms-plans__handle dashicons dashicons-menu" aria-hidden="true"></span>';
	}

	private static function move_link( int $id, string $dir, string $title, array $ids ): string {
		$url   = add_query_arg(
			array(
				'action'          => PlanHandlers::ORDER,
				Request::ID_FIELD => 0,
				'order'           => implode( ',', $ids ),
				'move'            => $id . ':' . $dir,
				'_wpnonce'        => wp_create_nonce( AdminPost::nonce_action( PlanHandlers::ORDER ) ),
			),
			admin_url( 'admin-post.php' )
		);
		/* translators: %s: plan name. */
		$label = 'up' === $dir ? sprintf( __( 'Move %s up', 'rooster-lms' ), $title ) : sprintf( __( 'Move %s down', 'rooster-lms' ), $title );
		$icon  = Ui::kit_markup() && class_exists( '\Rooster\Admin\Icons' ) ? \Rooster\Admin\Icons::svg( 'up' === $dir ? 'arrow-up' : 'arrow-down', 16 ) : '';
		$icon  = '' !== $icon ? $icon : '<span class="dashicons dashicons-arrow-' . ( 'up' === $dir ? 'up' : 'down' ) . '-alt2" aria-hidden="true"></span>';
		return '<a class="rooster-lms-plans__move" href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $label ) . '" data-move="' . esc_attr( $dir ) . '">' . $icon . '</a>';
	}

	private static function in_form( string $html ): string {
		return (string) preg_replace( '/<(input|select|textarea)\b(?![^>]*\bform=)/', '<$1 form="' . self::PLAN_FORM . '"', $html );
	}

	private const PLAN_FORM = 'rooster-lms-plan-form';

	private static function language_state( array $ids ): array {
		$out = array();
		foreach ( NameFields::column_languages() as $lang ) {
			foreach ( $ids as $id ) {
				$out[ $lang ][ $id ] = \RoosterLMS\I18n\Names::default_language() === $lang || in_array( $lang, Services::plan_repo()->post_languages( $id ), true );
			}
		}
		return $out;
	}

	private function render_new(): void {
		Page::open(
			self::PAGE,
			array(
				'entry' => 'new_plan',
				'pin'   => false,
				'class' => 'rooster-lms-plans-admin',
			)
		);
		Card::open( self::PAGE, 'new', array( 'pin' => false ) );
		echo wp_kses( PlanNotice::current( true ), Kses::admin() );
		echo wp_kses( str_replace( '<form ', '<form id="rooster-lms-plan-new-form" ', AdminPost::form( PlanHandlers::CREATE ) ), Kses::admin() );
		$kinds = '';
		foreach ( PlanKind::cases() as $i => $kind ) {
			$kinds .= Ui::check( '<input type="radio" name="kind" value="' . esc_attr( $kind->slug() ) . '"' . checked( 0, $i, false ) . ' />', esc_html( self::kind_help( $kind ) ) );
		}
		$kinds = Ui::checks( $kinds );
		echo wp_kses(
			Card::rows_html(
				array(
					Field::row( __( 'Name', 'rooster-lms' ), '<input type="text" class="regular-text" id="rooster-lms-plan-title" name="title" maxlength="190" required aria-describedby="rooster-lms-plan-title-help" />', __( 'The title of the plan\'s text post. The post\'s translations give the name in the other languages.', 'rooster-lms' ), array( 'for' => 'rooster-lms-plan-title' ) ),
					Field::row( __( 'For', 'rooster-lms' ), $kinds, '', array( 'id' => 'rooster-lms-plan-kind-row' ) ),
				)
			),
			Kses::admin()
		);
		echo '</form>';
		Card::footer();
		echo wp_kses(
			Ui::button(
				__( 'Create plan', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'form' => 'rooster-lms-plan-new-form',
				)
			),
			Kses::admin()
		);
		Card::close();
		Page::close();
	}

	private function render_edit( int $plan_id ): void {
		$plan = Services::plan_repo()->get( $plan_id );
		if ( null === $plan ) {
			Page::open(
				self::PAGE,
				array(
					'record' => __( 'Plan not found', 'rooster-lms' ),
					'pin'    => false,
					'class'  => 'rooster-lms-plans-admin',
				)
			);
			Card::open( self::PAGE, 'not_found', array( 'pin' => false ) );
			Card::empty_state(
				__( 'That plan does not exist.', 'rooster-lms' ),
				'',
				Ui::button(
					__( 'All plans', 'rooster-lms' ),
					'secondary',
					array( 'href' => self::url() )
				)
			);
			Card::close();
			Page::close();
			return;
		}
		$lang  = NameFields::language();
		$title = OrgPlan::titles( array( $plan->id ), $lang )[ $plan->id ] ?? '';
		Page::open(
			self::PAGE,
			array(
				'record' => $title,
				'meta'   => Ui::badge( self::status_label( $plan->status ), self::status_tone( $plan->status ) . ' sm' ),
				'aside'  => NameFields::language_bar( self::edit_url( $plan->id ) ),
				'class'  => 'rooster-lms-plans-admin',
			)
		);
		$this->texts_box( $plan, $lang, PlanNotice::current( true ) );

		Card::open( self::PAGE, 'status_term', array( 'pin' => false ) );
		echo wp_kses( str_replace( '<form ', '<form id="' . self::PLAN_FORM . '" ', AdminPost::form( PlanHandlers::SAVE, $plan->id ) ) . NameFields::hidden() . '</form>', Kses::admin() );
		echo wp_kses(
			self::in_form(
				Card::rows_html(
				array(
					$this->row_select( 'status', __( 'Status', 'rooster-lms' ), self::options( PlanStatus::cases(), array( self::class, 'status_label' ) ), $plan->status->slug(), __( 'Active plans show in the plans grid; hidden ones can still be assigned; archived ones neither.', 'rooster-lms' ) ),
					$this->row_select( 'kind', __( 'For', 'rooster-lms' ), self::options( PlanKind::cases(), array( self::class, 'kind_label' ) ), $plan->kind->slug(), __( 'Changing the kind does not change existing assignments.', 'rooster-lms' ) ),
					Field::row(
						__( 'Term', 'rooster-lms' ),
						'<input type="number" class="small-text" min="1" max="36" id="rooster-lms-plan-period_count" name="period_count" value="' . (int) $plan->period_count . '" aria-describedby="rooster-lms-plan-period_count-help" /> <label class="screen-reader-text" for="rooster-lms-plan-period">' . esc_html__( 'Period', 'rooster-lms' ) . '</label><select id="rooster-lms-plan-period" name="period" aria-describedby="rooster-lms-plan-period_count-help">' . self::option_tags( self::options( PlanPeriod::cases(), array( self::class, 'period_label' ) ), $plan->period->slug() ) . '</select>',
						__( 'How long an assignment lasts. One-off plans have no end. Reminders go to managers 30, 7 and 1 days before the end.', 'rooster-lms' ),
						array( 'for' => 'rooster-lms-plan-period_count' )
					),
				)
				)
			),
			Kses::admin()
		);
		Card::close();

		Card::open( self::PAGE, 'organisation', array( 'pin' => false ) );
		$seats     = Field::row(
			__( 'Seats (organisation plans)', 'rooster-lms' ),
			'<input type="number" class="small-text" min="0" max="1000000" id="rooster-lms-plan-seats" name="seat_limit" value="' . esc_attr( null === $plan->seat_limit ? '' : (string) $plan->seat_limit ) . '" aria-describedby="rooster-lms-plan-seats-help" />',
			__( 'The most people the organisation can have. Empty: unlimited. It becomes the organisation\'s seat limit when the plan is assigned.', 'rooster-lms' ),
			array( 'for' => 'rooster-lms-plan-seats' )
		);
		$templates = array( '0' => __( 'None', 'rooster-lms' ) );
		foreach ( Services::access_rule_repo()->templates( 0 ) as $template ) {
			if ( $template->is_master() && ( $template->is_active() || $template->id === $plan->access_template_id ) ) {
				/* translators: %s: name of an archived access template. */
				$templates[ (string) $template->id ] = $template->is_active() ? $template->name : sprintf( __( '%s (archived)', 'rooster-lms' ), $template->name );
			}
		}
		echo wp_kses(
			self::in_form(
				Card::rows_html(
					array(
						$seats,
						$this->row_select( 'access_template_id', __( 'Master access template (organisation plans)', 'rooster-lms' ), $templates, (string) $plan->access_template_id, __( 'Its courses join the organisation\'s catalogue and its rules become the organisation\'s access matrix.', 'rooster-lms' ) ),
					)
				)
			),
			Kses::admin()
		);
		Card::close();

		Card::open( self::PAGE, 'individual', array( 'pin' => false ) );
		echo wp_kses( self::in_form( Card::rows_html( array( $this->courses_row( $plan, $lang ) ) ) ), Kses::admin() );
		Card::close();

		Card::open( self::PAGE, 'price', array( 'pin' => false ) );
		$ctas = PlanLinks::ctas();
		if ( ! isset( $ctas[ $plan->cta->slug() ] ) ) {
			$ctas[ $plan->cta->slug() ] = self::cta_label( $plan->cta ) . ' (' . __( 'needs Rooster LMS Pro', 'rooster-lms' ) . ')';
		}
		$rows  = array(
			Field::row(
				__( 'Display price', 'rooster-lms' ),
				'<input type="text" inputmode="decimal" class="small-text" id="rooster-lms-plan-price" name="display_price" value="' . esc_attr( null === $plan->display_price_minor ? '' : self::decimal( $plan->display_price_minor ) ) . '" aria-describedby="rooster-lms-plan-price-help" /> <label class="screen-reader-text" for="rooster-lms-plan-currency">' . esc_html__( 'Currency', 'rooster-lms' ) . '</label><input type="text" class="small-text" maxlength="3" id="rooster-lms-plan-currency" name="currency" value="' . esc_attr( $plan->currency ) . '" placeholder="EUR" aria-describedby="rooster-lms-plan-price-help" />',
				__( 'Shown on the card per period. With WooCommerce it follows the shop\'s tax display (entered as the shop\'s prices are entered); a plan sold as a product shows the product\'s price instead (Rooster LMS Pro). Empty: no price.', 'rooster-lms' ),
				array( 'for' => 'rooster-lms-plan-price' )
			),
			$this->row_select( 'cta', __( 'Call to action', 'rooster-lms' ), $ctas, $plan->cta->slug(), __( 'Contact: a page with a contact form; the button adds ?plan= (the plan\'s name, read by Rooster One\'s contact form) and ?rl_plan= (the signed plan). Link: any address.', 'rooster-lms' ) ),
			Field::row(
				__( 'Button address', 'rooster-lms' ),
				'<input type="url" class="regular-text" id="rooster-lms-plan-cta_url" name="cta_url" value="' . esc_attr( $plan->cta_url ) . '" maxlength="500" placeholder="https://" aria-describedby="rooster-lms-plan-cta_url-help" />',
				__( 'For contact and link plans: the page the button opens.', 'rooster-lms' ),
				array( 'for' => 'rooster-lms-plan-cta_url' )
			),
		);
		$flows = PlanLinks::flows();
		if ( array() !== $flows ) {
			$rows[] = $this->row_select( 'flow_id', __( 'Application flow', 'rooster-lms' ), array( '0' => __( 'None', 'rooster-lms' ) ) + array_combine( array_map( 'strval', array_keys( $flows ) ), array_values( $flows ) ), (string) $plan->flow_id, __( 'The admission flow an "Apply" button opens.', 'rooster-lms' ) );
		}
		echo wp_kses( self::in_form( Card::rows_html( $rows ) ), Kses::admin() );
		Card::close();

		Card::open( self::PAGE, 'badge', array( 'pin' => false ) );
		echo wp_kses(
			self::in_form(
				Card::rows_html(
					array_merge(
						array( $this->row_select( 'badge', __( 'Badge', 'rooster-lms' ), self::options( PlanBadge::cases(), array( self::class, 'badge_label' ) ), $plan->badge->slug(), __( 'Its words say what it is (never colour alone). "Special offer" can hide itself when the offer ends.', 'rooster-lms' ) ) ),
						$this->offer_rows( $plan )
					)
				)
			),
			Kses::admin()
		);
		Card::footer();
		echo wp_kses(
			Ui::button(
				__( 'Save plan', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'form' => self::PLAN_FORM,
				)
			),
			Kses::admin()
		);
		Card::close();
		Page::close();
	}

	private static function status_tone( PlanStatus $status ): string {
		return match ( $status ) {
			PlanStatus::ACTIVE => 'success',
			PlanStatus::HIDDEN => 'warning',
			PlanStatus::ARCHIVED => 'secondary',
		};
	}

	private function offer_rows( Plan $plan ): array {
		$default = PlanBadge::NONE === $plan->badge ? '' : PlanLinks::badge( $plan->badge );
		$base    = PlanOffer::badge_text( $plan );
		$compare = PlanOffer::compare_minor( $plan );
		$ends    = PlanOffer::ends_at( $plan );
		$zone    = wp_timezone_string();
		$help    = array(
			esc_html(
				sprintf(
					/* translators: %s: the site's time zone (Europe/Athens, UTC+2). */
					__( 'In the site\'s time zone (%s). Cards show "Offer ends on …" until then; grids that hide ended offers then drop the badge "Special offer", the earlier price and the date by themselves. Empty: no end. A plan sold as a product uses the product\'s sale end.', 'rooster-lms' ),
					'' !== $zone ? $zone : 'UTC'
				)
			),
		);
		if ( '' !== $ends && (int) PlanOffer::timestamp( $ends ) <= \RoosterLMS\Core\Clock::timestamp() ) {
			$help[] = '<strong>' . esc_html__( 'This offer has ended.', 'rooster-lms' ) . '</strong>';
		}
		return array(
			Field::row(
				__( 'Badge text', 'rooster-lms' ),
				'<input type="text" class="regular-text" id="rooster-lms-plan-badge_text" name="badge_text" value="' . esc_attr( NameFields::value( TextObject::PLAN, $plan->id, $base, PlanOffer::FIELD ) ) . '" maxlength="' . (int) PlanOffer::BADGE_MAX . '" placeholder="' . esc_attr( $default ) . '" aria-describedby="rooster-lms-plan-badge_text-help" />',
				__( 'Empty: the badge\'s own words. Each language has its own text.', 'rooster-lms' ),
				array( 'for' => 'rooster-lms-plan-badge_text' )
			),
			Field::row(
				__( 'Earlier price (special offer)', 'rooster-lms' ),
				'<input type="text" inputmode="decimal" class="small-text" id="rooster-lms-plan-compare_price" name="compare_price" value="' . esc_attr( null === $compare ? '' : self::decimal( $compare ) ) . '" aria-describedby="rooster-lms-plan-compare_price-help" />',
				__( 'Shown crossed out before the display price, entered the same way; it must be above the display price. A plan sold as a WooCommerce product shows the product\'s regular and sale price instead.', 'rooster-lms' ),
				array( 'for' => 'rooster-lms-plan-compare_price' )
			),
			Field::row(
				__( 'Offer ends', 'rooster-lms' ),
				'<input type="datetime-local" id="rooster-lms-plan-offer_ends_at" name="offer_ends_at" value="' . esc_attr( PlanOffer::utc_to_local_input( $ends ) ) . '" aria-describedby="rooster-lms-plan-offer_ends_at-help" />',
				$help,
				array(
					'for'       => 'rooster-lms-plan-offer_ends_at',
					'help_html' => true,
				)
			),
		);
	}

	private function texts_box( Plan $plan, string $lang, string $notice = '' ): void {
		$posts  = Services::plan_repo()->posts( array( $plan->id ), $lang );
		$post   = isset( $posts[ $plan->id ] ) ? get_post( $posts[ $plan->id ] ) : null;
		$action = '';
		if ( $post instanceof \WP_Post && current_user_can( 'edit_post', $post->ID ) ) {
			$action = Ui::button(
				__( 'Edit the texts', 'rooster-lms' ),
				'outline',
				array(
					'href' => (string) get_edit_post_link( $post->ID, 'raw' ),
					'size' => 'sm',
				)
			);
		} elseif ( ! $post instanceof \WP_Post && current_user_can( 'edit_posts' ) ) {
			$action = Ui::button(
				__( 'Write the texts', 'rooster-lms' ),
				'outline',
				array(
					'href' => \RoosterLMS\Admin\RowActions::url( PlanHandlers::TEXTS, $plan->id, array( 'lang' => $lang ) ),
					'size' => 'sm',
				)
			);
		}
		Card::open(
			self::PAGE,
			'texts',
			array(
				'pin'     => false,
				'actions' => $action,
			)
		);
		echo wp_kses( $notice, Kses::admin() );
		if ( $post instanceof \WP_Post ) {
			echo '<p><strong>' . esc_html( Services::posts()->title( $post->ID ) ) . '</strong></p>';
			if ( '' !== trim( (string) $post->post_excerpt ) ) {
				echo '<p>' . esc_html( wp_strip_all_tags( $post->post_excerpt ) ) . '</p>';
			}
			$features = \RoosterLMS\Blocks\Render\PlansData::features( (string) $post->post_content );
			if ( array() !== $features ) {
				echo '<ul class="ul-disc">';
				foreach ( array_slice( $features, 0, 8 ) as $feature ) {
					echo '<li>' . esc_html( $feature ) . '</li>';
				}
				echo '</ul>';
			}
		} else {
			Card::empty_state( __( 'The plan has no texts yet.', 'rooster-lms' ), __( 'Its card shows its name only until its text post is written.', 'rooster-lms' ) );
		}
		Card::footer();
		Card::note( __( 'Title = the plan\'s name; excerpt = the short line under it; content = the features, one per line or list item. Each language has its own text post.', 'rooster-lms' ) );
		Card::close();
	}

	private function courses_row( Plan $plan, string $lang ): string {
		$set     = Services::plan_repo()->courses( $plan->id );
		$ids     = Services::course_repo()->active_ids( self::COURSE_LIMIT );
		$ids     = array_values( array_unique( array_merge( $ids, $set['courses'] ) ) );
		$courses  = array();
		$archived = Services::course_repo()->archived_ids( $set['courses'] );
		foreach ( Services::posts()->titles( ObjectType::COURSE, $ids, $lang ) as $id => $entry ) {
			$courses[ (int) $id ] = (string) $entry['title'] . ( isset( $archived[ (int) $id ] ) ? ' ' . __( '(archived)', 'rooster-lms' ) : '' );
		}
		$courses = \RoosterLMS\I18n\Fold::sort_titles( $courses );
		$control = '<select id="rooster-lms-plan-courses" name="courses[]" multiple size="8" class="rooster-lms-multiselect" data-placeholder="' . esc_attr__( 'Search courses…', 'rooster-lms' ) . '" aria-describedby="rooster-lms-plan-courses-help">';
		foreach ( $courses as $id => $title ) {
			$control .= '<option value="' . (int) $id . '"' . selected( in_array( (int) $id, $set['courses'], true ), true, false ) . '>' . esc_html( $title ) . '</option>';
		}
		$control .= '</select>';
		$tree     = Services::category_repo()->tree( CategoryTaxonomy::COURSE );
		$nodes    = array() === $tree ? array() : Services::category_resolver()->nodes( array_map( static fn( $c ): int => $c->id, $tree ), $lang );
		if ( array() !== $nodes ) {
			$control .= '<p><label for="rooster-lms-plan-categories">' . esc_html__( 'And every course of these categories (with their subcategories)', 'rooster-lms' ) . '</label><br />'
				. '<select id="rooster-lms-plan-categories" name="categories[]" multiple size="6" class="rooster-lms-multiselect" data-placeholder="' . esc_attr__( 'Search categories…', 'rooster-lms' ) . '" aria-describedby="rooster-lms-plan-courses-help">';
			foreach ( $tree as $category ) {
				if ( isset( $nodes[ $category->id ] ) ) {
					$control .= '<option value="' . (int) $category->id . '" data-depth="' . (int) max( 0, $category->depth ) . '"' . selected( in_array( $category->id, $set['categories'], true ), true, false ) . '>' . esc_html( str_repeat( '— ', max( 0, $category->depth ) ) ) . esc_html( $nodes[ $category->id ]->name ) . '</option>';
				}
			}
			$control .= '</select></p>';
		}
		return Field::row(
			__( 'Courses (individual plans)', 'rooster-lms' ),
			$control,
			__( 'A person assigned this plan gets these courses until the end of the term. Courses filed later in the categories are included at the next renewal.', 'rooster-lms' ),
			array( 'for' => 'rooster-lms-plan-courses' )
		);
	}

	private function render_assignments(): void {
		Card::open( self::PAGE, 'assignments', array( 'flush' => true ) );
		DataTable::display( new PlanAssignmentsTable() );
		Card::footer();
		Card::note( __( 'Organisations get their plan on their own screen: Organisations → edit → Plan.', 'rooster-lms' ) );
		Card::close();
		$this->assign_person_form( NameFields::language() );
	}

	public static function person_actions( PlanAssignment $a ): string {
		if ( Ui::kit_markup() && class_exists( '\Rooster\Admin\Ui' ) ) {
			return self::person_row_actions( $a );
		}
		$html = AdminPost::form( PlanHandlers::PERSON, $a->id, array( 'op' => 'extend' ), 'rooster-lms-inline-form' )
			. '<label class="screen-reader-text" for="rooster-lms-plan-ends-' . esc_attr( (string) $a->id ) . '">' . esc_html__( 'New end date', 'rooster-lms' ) . '</label>'
			. '<input type="date" id="rooster-lms-plan-ends-' . esc_attr( (string) $a->id ) . '" name="ends_at" /> '
			. Ui::button(
				__( 'Extend', 'rooster-lms' ),
				'secondary',
				array(
					'type' => 'submit',
					'size' => 'sm',
				)
			) . '</form> ';
		if ( $a->is_open() ) {
			$html .= AdminPost::form( PlanHandlers::PERSON, $a->id, array( 'op' => 'cancel' ), 'rooster-lms-inline-form' )
				. Ui::button(
					__( 'Cancel', 'rooster-lms' ),
					'destructive',
					array(
						'type'                     => 'submit',
						'size'                     => 'sm',
						'data-rooster-lms-confirm' => __( 'Cancel this plan now? The courses it gave are suspended.', 'rooster-lms' ),
					)
				) . '</form>';
		}
		return $html;
	}

	private static function person_row_actions( PlanAssignment $a ): string {
		$id     = 'rooster-lms-plan-extend-' . $a->id;
		$field  = 'rooster-lms-plan-ends-' . $a->id;
		$dialog = \Rooster\Admin\Ui::dialog(
			$id,
			__( 'Extend', 'rooster-lms' ),
			AdminPost::fields( PlanHandlers::PERSON, $a->id, array( 'op' => 'extend' ) )
				. Ui::field(
					__( 'New end date', 'rooster-lms' ),
					'<input type="date" id="' . esc_attr( $field ) . '" name="ends_at" />',
					array( 'for' => $field )
				),
			array(
				'confirm' => __( 'Extend', 'rooster-lms' ),
				'form'    => array(
					'method' => 'post',
					'action' => admin_url( 'admin-post.php' ),
				),
				'class'   => 'rooster-lms',
			)
		);
		$html   = '<button type="button" class="rooster-admin-table__action" data-ra-dialog="' . esc_attr( $id ) . '" aria-haspopup="dialog">' . esc_html__( 'Extend', 'rooster-lms' ) . '</button>';
		if ( $a->is_open() ) {
			$ask    = 'rooster-lms-plan-cancel-' . $a->id;
			$parts  = preg_split( '/(?<=\?)\s+/u', __( 'Cancel this plan now? The courses it gave are suspended.', 'rooster-lms' ), 2 );
			$dialog = $dialog . \Rooster\Admin\States::confirm( $ask, 'delete', (string) ( $parts[0] ?? '' ), isset( $parts[1] ) ? '<p>' . esc_html( (string) $parts[1] ) . '</p>' : '', array( 'confirm' => __( 'Cancel', 'rooster-lms' ) ) );
			$html  .= '<a href="' . esc_url( RowActions::url( PlanHandlers::PERSON, $a->id, array( 'op' => 'cancel' ) ) ) . '" class="rooster-admin-table__action is-destructive"' . Ui::attrs( \RoosterLMS\UI\LibraryTable::confirm_attrs( $ask ) ) . '>' . esc_html__( 'Cancel', 'rooster-lms' ) . '</a>';
		}
		return '<div class="rooster-admin-table__actions" data-rl-row-actions="">' . $html . '</div>' . $dialog;
	}

	private function assign_person_form( string $lang ): void {
		$plans = OrgPlan::choices( $lang, PlanKind::INDIVIDUAL );
		Card::open( self::PAGE, 'assign_person' );
		if ( array() === $plans ) {
			Card::empty_state(
				__( 'Create an individual plan first.', 'rooster-lms' ),
				'',
				Ui::button(
					__( 'Add new plan', 'rooster-lms' ),
					'secondary',
					array( 'href' => self::url( array( 'action' => 'new' ) ) )
				)
			);
			Card::close();
			return;
		}
		$url = add_query_arg(
			array(
				'search'   => '{q}',
				'per_page' => 20,
				'context'  => 'edit',
				'_fields'  => 'id,name,email',
			),
			rest_url( 'wp/v2/users' )
		);
		echo wp_kses( str_replace( '<form ', '<form id="rooster-lms-plan-assign-form" ', AdminPost::form( PlanHandlers::ASSIGN_USER ) ), Kses::admin() );
		$placeholder = __( 'Search users…', 'rooster-lms' );
		$options     = '';
		foreach ( $plans as $id => $title ) {
			$options .= '<option value="' . (int) $id . '">' . esc_html( $title ) . '</option>';
		}
		echo wp_kses(
			Card::rows_html(
				array(
					Field::row(
						__( 'Person', 'rooster-lms' ),
						'<select id="rooster-lms-plan-user" name="user" required data-placeholder="' . esc_attr( $placeholder ) . '"' . \RoosterLMS\UI\Ui::search_attr( $url, array( 'meta' => 'email' ) ) . '><option value="">' . esc_html( $placeholder ) . '</option></select>',
						'',
						array( 'for' => 'rooster-lms-plan-user' )
					),
					Field::row( __( 'Plan', 'rooster-lms' ), '<select id="rooster-lms-plan-assign-plan" name="plan" required>' . $options . '</select>', '', array( 'for' => 'rooster-lms-plan-assign-plan' ) ),
					Field::row( __( 'Ends on', 'rooster-lms' ), '<input type="date" id="rooster-lms-plan-assign-ends" name="ends_at" aria-describedby="rooster-lms-plan-assign-ends-help" />', __( 'Empty: one term of the plan from today.', 'rooster-lms' ), array( 'for' => 'rooster-lms-plan-assign-ends' ) ),
				)
			),
			Kses::admin()
		);
		echo '</form>';
		Card::footer();
		echo wp_kses(
			Ui::button(
				__( 'Assign plan', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'form' => 'rooster-lms-plan-assign-form',
				)
			),
			Kses::admin()
		);
		Card::close();
	}

	private function row_select( string $name, string $label, array $options, string $selected, string $help ): string {
		$id = 'rooster-lms-plan-' . $name;
		return Field::row(
			$label,
			'<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . ( '' !== $help ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : '' ) . '>' . self::option_tags( $options, $selected ) . '</select>',
			$help,
			array( 'for' => $id )
		);
	}

	private static function option_tags( array $options, string $selected ): string {
		$html = '';
		foreach ( $options as $value => $label ) {
			$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value, $selected, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $html;
	}

	private static function options( array $cases, callable $label ): array {
		$out = array();
		foreach ( $cases as $case ) {
			$out[ $case->slug() ] = (string) $label( $case );
		}
		return $out;
	}

	public static function decimal( int $minor ): string {
		return 0 === $minor % 100 ? (string) intdiv( $minor, 100 ) : sprintf( '%d.%02d', intdiv( $minor, 100 ), $minor % 100 );
	}

	public static function kind_label( PlanKind $kind ): string {
		return PlanKind::ORGANISATION === $kind ? __( 'Organisations', 'rooster-lms' ) : __( 'Individuals', 'rooster-lms' );
	}

	public static function kind_help( PlanKind $kind ): string {
		return PlanKind::ORGANISATION === $kind
			? __( 'Organisations: seats, a catalogue and a term (account opening)', 'rooster-lms' )
			: __( 'Individuals: courses for a term', 'rooster-lms' );
	}

	public static function status_label( PlanStatus $status ): string {
		return match ( $status ) {
			PlanStatus::ACTIVE => __( 'Active', 'rooster-lms' ),
			PlanStatus::HIDDEN => __( 'Hidden', 'rooster-lms' ),
			PlanStatus::ARCHIVED => __( 'Archived', 'rooster-lms' ),
		};
	}

	public static function period_label( PlanPeriod $period ): string {
		return match ( $period ) {
			PlanPeriod::ONE_OFF => __( 'one-off (no end)', 'rooster-lms' ),
			PlanPeriod::MONTH => __( 'month(s)', 'rooster-lms' ),
			PlanPeriod::YEAR => __( 'year(s)', 'rooster-lms' ),
		};
	}

	public static function cta_label( PlanCta $cta ): string {
		return match ( $cta ) {
			PlanCta::APPLY => __( 'Apply', 'rooster-lms' ),
			PlanCta::BUY => __( 'Buy', 'rooster-lms' ),
			PlanCta::CONTACT => __( 'Contact', 'rooster-lms' ),
			PlanCta::LINK => __( 'Link', 'rooster-lms' ),
		};
	}

	public static function badge_label( PlanBadge $badge ): string {
		return PlanBadge::NONE === $badge ? __( 'None', 'rooster-lms' ) : PlanLinks::badge( $badge );
	}
}
