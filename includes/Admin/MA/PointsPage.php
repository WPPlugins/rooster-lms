<?php

namespace RoosterLMS\Admin\MA;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\MA\Tables\PointsLedgerTable;
use RoosterLMS\Admin\Request;
use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Services;
use RoosterLMS\Points\PointsEvent;
use RoosterLMS\Points\PointsService;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Tabs;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class PointsPage {

	public const SLUG = 'rooster-lms-points';

	public const PAGE = 'points';

	public const CAP = PointsService::CAP;

	public const RULES    = 'rooster_lms_w2_points_rules';
	public const ADJUST   = 'rooster_lms_w2_points_adjust';
	public const SETTINGS = 'rooster_lms_w2_points_settings';

	public const ACTIONS = array(
		self::RULES    => 'save_rules',
		self::ADJUST   => 'adjust',
		self::SETTINGS => 'save_settings',
	);

	private const TOP = 10;

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- a Rooster site capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to manage points.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$tabs = array(
			'distribution' => __( 'Points distribution', 'rooster-lms' ),
			'ledger'       => __( 'Ledger', 'rooster-lms' ),
			'settings'     => array(
				'label' => __( 'Settings', 'rooster-lms' ),
				'align' => 'right',
			),
		);
		$tab  = Tabs::current( $tabs, array( 'default' => 'distribution' ) );
		$board = Ui::chrome() && method_exists( '\Rooster\Admin\Board', 'start' );
		Page::open(
			self::PAGE,
			array(
				'class' => 'rooster-lms-ma-points',
				'board' => false,
			)
		);
		Tabs::strip( self::PAGE, $tabs, $tab );
		if ( true !== Settings::get( 'points_enabled' ) ) {
			echo wp_kses(
				Ui::notice( __( 'Points are off: learners earn none until you switch them on in the Settings tab.', 'rooster-lms' ), 'warning' ),
				Kses::admin()
			);
		}
		if ( $board ) {
			\Rooster\Admin\Board::start( 'rooster-lms/points' );
		}
		if ( 'ledger' === $tab ) {
			$this->render_ledger();
		} elseif ( 'settings' === $tab ) {
			$this->render_settings();
		} else {
			$this->render_rules();
		}
		if ( $board ) {
			\Rooster\Admin\Board::end();
		}
		Page::close();
	}

	private function render_rules(): void {
		$rules = Services::points_repo()->rules();
		Card::open( self::PAGE, 'rules', array( 'flush' => true ) );
		echo wp_kses( self::form_open( self::RULES ), Kses::admin() );
		$body = '';
		foreach ( PointsEvent::live() as $event ) {
			$rule  = $rules[ $event->value ];
			$id    = 'rooster-lms-points-' . $event->slug();
			$body .= '<tr data-event="' . esc_attr( $event->slug() ) . '"><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $event->label() ) . '</label></th>'
				. '<td><input type="number" class="' . esc_attr( \RoosterLMS\UI\Ui::input_class( 'small-text', array( 'short' => true ) ) ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( 'points[' . $event->slug() . ']' ) . '" value="' . esc_attr( (string) $rule['points'] ) . '" min="' . esc_attr( (string) -PointsService::MAX_POINTS ) . '" max="' . esc_attr( (string) PointsService::MAX_POINTS ) . '" step="1" /></td>'
				. '<td>' . ( \RoosterLMS\UI\Ui::kit_toggle( 'state[' . $event->slug() . ']', 1 === $rule['state'], array( 'id' => $id . '-state', 'label' => __( 'On', 'rooster-lms' ) ) )
					?? '<input type="hidden" name="' . esc_attr( 'state[' . $event->slug() . ']' ) . '" value="0" /><label class="rooster-lms-toggle"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" name="' . esc_attr( 'state[' . $event->slug() . ']' ) . '" value="1"' . checked( 1 === $rule['state'], true, false ) . ' /> <span class="rooster-lms-toggle__label">' . esc_html__( 'On', 'rooster-lms' ) . '</span></label>' ) . '</td></tr>';
		}
		DataTable::display_bare(
			array(
				__( 'Event', 'rooster-lms' ),
				new \RoosterLMS\UI\Column( 'points', _x( 'Points', 'gamification', 'rooster-lms' ) ),
				__( 'Awarded', 'rooster-lms' ),
			),
			$body,
			'rooster-lms-ma-rules',
			__( 'Points distribution', 'rooster-lms' )
		);
		echo '</form>';
		Card::footer();
		Card::note( __( 'Each event earns its points once per learner and object (a lesson, a quiz, a course). A change applies to new events; points already earned stay.', 'rooster-lms' ) );
		echo wp_kses( self::save_button( __( 'Save the distribution', 'rooster-lms' ), self::RULES ), Kses::admin() );
		Card::close();
	}

	public function save_rules(): void {
		AdminPost::verify( self::RULES, self::CAP );
		$points = Request::posted_array( 'points' );
		$states = Request::posted_array( 'state' );
		$rules  = array();
		foreach ( PointsEvent::live() as $event ) {
			if ( ! isset( $points[ $event->slug() ] ) ) {
				continue;
			}
			$rules[] = array(
				'event'  => $event->slug(),
				'points' => is_numeric( $points[ $event->slug() ] ) ? (int) $points[ $event->slug() ] : 0,
				'state'  => ! empty( $states[ $event->slug() ] ) ? 1 : 0,
			);
		}
		$key = AdminPost::attempt(
			static function () use ( $rules ): string {
				Services::points()->set_rules( $rules, AdminPost::actor() );
				return 'w2_saved';
			}
		)[0];
		AdminPost::redirect( self::url(), $key );
	}

	private function render_ledger(): void {
		Card::open( self::PAGE, 'ledger', array( 'flush' => true ) );
		DataTable::display( new PointsLedgerTable() );
		Card::close();

		Card::open( self::PAGE, 'adjust' );
		echo wp_kses( self::form_open( self::ADJUST ), Kses::admin() );
		$users = '<select id="rooster-lms-points-user" name="user_id" class="rooster-lms-multiselect" required'
			. ' data-placeholder="' . esc_attr__( 'Search learners…', 'rooster-lms' ) . '"'
			. \RoosterLMS\UI\Ui::search_attr( add_query_arg( array( 'search' => '{q}', 'per_page' => 20, 'context' => 'edit', '_fields' => 'id,name' ), rest_url( 'wp/v2/users' ) ) )
			. '><option value="">' . esc_html__( 'Choose a learner', 'rooster-lms' ) . '</option></select>';
		Card::rows(
			array(
				Field::row( __( 'Learner', 'rooster-lms' ), $users, '', array( 'for' => 'rooster-lms-points-user' ) ),
				Field::row(
					_x( 'Points', 'gamification', 'rooster-lms' ),
					'<input type="number" id="rooster-lms-points-adjust" name="points" class="' . esc_attr( \RoosterLMS\UI\Ui::input_class( 'small-text', array( 'short' => true ) ) ) . '" required step="1" min="' . esc_attr( (string) -PointsService::MAX_POINTS ) . '" max="' . esc_attr( (string) PointsService::MAX_POINTS ) . '" aria-describedby="rooster-lms-points-adjust-help" />',
					__( 'Use a minus sign to take points away, e.g. -20.', 'rooster-lms' ),
					array( 'for' => 'rooster-lms-points-adjust' )
				),
			)
		);
		echo '</form>';
		Card::footer();
		echo wp_kses( self::save_button( __( 'Adjust the points', 'rooster-lms' ), self::ADJUST ), Kses::admin() );
		Card::close();

		$top = Services::points_repo()->top( self::TOP );
		Card::open( self::PAGE, 'top', array( 'flush' => array() !== $top ) );
		if ( array() === $top ) {
			Card::empty_state( __( 'No points earned yet', 'rooster-lms' ), __( 'The learners with the most points appear here.', 'rooster-lms' ) );
		} else {
			$names = Screen::names( array_map( static fn( array $r ): int => $r['user_id'], $top ) );
			$body  = '';
			foreach ( $top as $i => $row ) {
				$body .= '<tr><td>' . esc_html( number_format_i18n( $i + 1 ) ) . '</td><td>' . esc_html( $names[ $row['user_id'] ] ?? '' ) . '</td><td>' . esc_html( number_format_i18n( $row['total'] ) ) . '</td></tr>';
			}
			DataTable::display_bare(
				array(
					new \RoosterLMS\UI\Column( 'rank', __( 'Rank', 'rooster-lms' ), false, 'end' ),
					__( 'Learner', 'rooster-lms' ),
					new \RoosterLMS\UI\Column( 'total', _x( 'Points', 'gamification', 'rooster-lms' ), false, 'end' ),
				),
				$body,
				'rooster-lms-ma-top',
				__( 'Top learners', 'rooster-lms' )
			);
		}
		Card::close();
	}

	public function adjust(): void {
		AdminPost::verify( self::ADJUST, self::CAP );
		$user   = Request::posted_int( 'user_id' );
		$points = (int) Request::posted_text( 'points', 12 );
		$key    = AdminPost::attempt(
			static function () use ( $user, $points ): string {
				Services::points()->adjust( $user, $points, AdminPost::actor() );
				return 'w2_saved';
			}
		)[0];
		AdminPost::redirect( self::url( array( 'tab' => 'ledger' ) ), $key );
	}

	private function render_settings(): void {
		Card::open( self::PAGE, 'settings' );
		echo wp_kses( self::form_open( self::SETTINGS ), Kses::admin() );
		$toggle = static function ( string $key, string $label ): string {
			$kit = \RoosterLMS\UI\Ui::kit_toggle( $key, true === Settings::get( $key ), array( 'id' => 'rooster-lms-' . $key, 'label' => $label ) );
			if ( null !== $kit ) {
				return $kit;
			}
			return '<input type="hidden" name="' . esc_attr( $key ) . '" value="0" /><label class="rooster-lms-toggle"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" id="' . esc_attr( 'rooster-lms-' . $key ) . '" name="' . esc_attr( $key ) . '" value="1"' . checked( true === Settings::get( $key ), true, false ) . ' /> <span class="rooster-lms-toggle__label">' . esc_html( $label ) . '</span></label>';
		};
		Card::rows(
			array(
				Field::row( _x( 'Points', 'gamification', 'rooster-lms' ), $toggle( 'points_enabled', __( 'Learners earn points for the events of the distribution', 'rooster-lms' ) ), '', array( 'layout' => 'check' ) ),
				Field::row(
					__( 'Name of the points', 'rooster-lms' ),
					'<input type="text" class="' . esc_attr( \RoosterLMS\UI\Ui::input_class( 'regular-text', array( 'medium' => true ) ) ) . '" id="rooster-lms-points-label" name="points_label" maxlength="60" value="' . esc_attr( (string) Settings::get( 'points_label' ) ) . '" placeholder="' . esc_attr_x( 'points', 'gamification', 'rooster-lms' ) . '" aria-describedby="rooster-lms-points-label-help" dir="auto" />',
					__( 'What learners see, e.g. "stars" or "XP". Empty: "points".', 'rooster-lms' ),
					array( 'for' => 'rooster-lms-points-label' )
				),
				Field::row( __( 'Leaderboard', 'rooster-lms' ), $toggle( 'points_leaderboard_names', __( 'Show learners\' names on the leaderboard (off: their initials)', 'rooster-lms' ) ), '', array( 'layout' => 'check' ) ),
			)
		);
		echo '</form>';
		Card::footer();
		echo wp_kses( self::save_button( __( 'Save changes', 'rooster-lms' ), self::SETTINGS ), Kses::admin() );
		Card::close();
	}

	private static function form_open( string $action ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( str_replace( '_', '-', $action ) ) . '">' . AdminPost::fields( $action );
	}

	private static function save_button( string $label, string $action ): string {
		return Ui::button(
			$label,
			'primary',
			array(
				'type' => 'submit',
				'form' => str_replace( '_', '-', $action ),
			)
		);
	}

	public function save_settings(): void {
		AdminPost::verify( self::SETTINGS, self::CAP );
		Settings::update(
			array(
				'points_enabled'           => Request::posted_flag( 'points_enabled' ),
				'points_label'             => Request::posted_text( 'points_label', 60 ),
				'points_leaderboard_names' => Request::posted_flag( 'points_leaderboard_names' ),
			)
		);
		AdminPost::redirect( self::url( array( 'tab' => 'settings' ) ), 'w2_saved' );
	}
}
