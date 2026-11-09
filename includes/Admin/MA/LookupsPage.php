<?php

namespace RoosterLMS\Admin\MA;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\MA\Tables\LookupsTable;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\CourseInfo\Lookup;
use RoosterLMS\CourseInfo\LookupService;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Tabs;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class LookupsPage {

	public const SLUG = 'rooster-lms-course-levels';

	public const PAGE = 'course_levels';

	public const CAP = LookupService::CAP;

	public const BULK = 'rooster_lms_w2_lookups_bulk';

	public const ACTIONS = array(
		self::BULK => 'bulk',
	);

	public const DIALOG = 'rooster-lms-lookup-dialog';

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public static function icons(): array {
		return array(
			''            => __( 'No icon', 'rooster-lms' ),
			'sparkles'    => __( 'Sparkles', 'rooster-lms' ),
			'rocket'      => __( 'Rocket', 'rooster-lms' ),
			'award'       => __( 'Award', 'rooster-lms' ),
			'badge-check' => __( 'Check mark', 'rooster-lms' ),
			'tag'         => __( 'Tag', 'rooster-lms' ),
			'lightbulb'   => __( 'Light bulb', 'rooster-lms' ),
			'target'      => __( 'Target', 'rooster-lms' ),
			'trending-up' => __( 'Trending', 'rooster-lms' ),
		);
	}

	private static function tabs(): array {
		$active = static fn( LookupService $s ): int => count( $s->active() );
		return array(
			'levels' => array(
				'label' => __( 'Levels', 'rooster-lms' ),
				'count' => $active( Services::course_levels() ),
			),
			'badges' => array(
				'label' => __( 'Badges', 'rooster-lms' ),
				'count' => $active( Services::course_badges() ),
			),
		);
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- course editors' capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to manage course levels and badges.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$tabs     = self::tabs();
		$tab      = Tabs::current( $tabs, array( 'default' => 'levels' ) );
		$badges   = 'badges' === $tab;
		$archived = 'archived' === Request::key( 'lookup_status' );
		$service  = $badges ? Services::course_badges() : Services::course_levels();
		$base     = $badges ? 'course-badges' : 'course-levels';
		$lang     = NameFields::multilingual() ? NameFields::language() : '';
		$extra    = '' !== $lang ? array( 'lang' => $lang ) : array();
		$here     = self::url( array( 'tab' => $tab ) );
		$add      = Ui::button(
			$badges ? __( 'Add badge', 'rooster-lms' ) : __( 'Add level', 'rooster-lms' ),
			'primary',
			array(
				'type'              => 'button',
				'size'              => 'sm',
				'data-rl-ma-open'   => self::DIALOG,
				'data-rl-ma-save'   => $base,
				'data-rl-ma-method' => 'POST',
				'data-rl-ma-extra'  => (string) wp_json_encode( (object) $extra ),
				'data-rl-ma-values' => (string) wp_json_encode( $badges ? array( 'label' => '', 'color' => '#2563eb', 'icon' => '' ) : array( 'label' => '' ) ),
				'data-rl-ma-title'  => $badges ? __( 'Add badge', 'rooster-lms' ) : __( 'Add level', 'rooster-lms' ),
			)
		);
		Page::open(
			self::PAGE,
			array(
				'class'   => 'rooster-lms-ma-lookups-page',
				'aside'   => NameFields::language_bar( $here, 'list' ),
				'actions' => $add,
			)
		);
		Tabs::strip( self::PAGE, $tabs, $tab );
		$counts = array(
			'active'   => 0,
			'archived' => 0,
		);
		foreach ( $service->all() as $item ) {
			++$counts[ $item->is_active() ? 'active' : 'archived' ];
		}
		$views = StateViews::table(
			EditLanguage::keep( $here ),
			'lookup_status',
			array(
				'active'   => array(
					'label' => __( 'Active', 'rooster-lms' ),
					'count' => $counts['active'],
				),
				'archived' => array(
					'label' => __( 'Archived', 'rooster-lms' ),
					'count' => $counts['archived'],
				),
			),
			$archived ? 'archived' : 'active'
		);
		$table = ( new LookupsTable() )->with_context(
			array(
				'kind'     => $badges ? 2 : 1,
				'archived' => $archived ? 1 : 0,
			)
		)->with_views( $views );
		Card::open( self::PAGE, $tab, array( 'flush' => true ) );
		echo '<div' . ( $archived ? ' data-rl-ma-noorder="1"' : ' data-rl-ma-order="' . esc_attr( $base . '/order' ) . '" data-rl-ma-extra="' . esc_attr( (string) wp_json_encode( (object) $extra ) ) . '"' ) . '>';
		DataTable::display( $table );
		echo '</div>';
		Card::footer();
		Card::note( $badges ? __( 'A course shows its badge on its card and page between the dates set in the course; Hot, New and Special come with the plugin and are translated with it until you give them your own label.', 'rooster-lms' ) : __( 'Beginner, Intermediate and Advanced come with the plugin and are translated with it until you give them your own label. Archived levels stay on the courses that use them but are no longer offered.', 'rooster-lms' ) );
		Card::close();
		echo wp_kses( self::dialog( $badges ), Kses::admin() );
		Page::close();
	}

	private static function dialog( bool $badges ): string {
		$body = Ui::field(
			__( 'Label', 'rooster-lms' ),
			'<input class="' . esc_attr( Ui::input_class() ) . '" type="text" id="rooster-lms-lookup-label" name="label" maxlength="' . ( $badges ? '60' : '100' ) . '" required dir="auto" />',
			array(
				'for'  => 'rooster-lms-lookup-label',
				'help' => $badges ? __( 'The word on the badge, shown on the course\'s card and page between the dates the course sets, for example Hot or New.', 'rooster-lms' ) : '',
			)
		);
		if ( $badges ) {
			$body   .= Ui::field(
				__( 'Colour', 'rooster-lms' ),
				'<input type="color" id="rooster-lms-lookup-color" name="color" value="#2563eb" />',
				array(
					'for'  => 'rooster-lms-lookup-color',
					'help' => __( 'The badge\'s background, behind light text: choose a colour dark enough to read.', 'rooster-lms' ),
				)
			);
			$options = '';
			foreach ( self::icons() as $key => $label ) {
				$options .= '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
			}
			$body .= Ui::field(
				__( 'Icon', 'rooster-lms' ),
				'<select id="rooster-lms-lookup-icon" name="icon">' . $options . '</select>',
				array(
					'for'  => 'rooster-lms-lookup-icon',
					'help' => __( 'Kept with the badge for themes that show an icon beside the label; the course\'s own badge shows the label alone.', 'rooster-lms' ),
				)
			);
		}
		return Ui::dialog( self::DIALOG, $badges ? __( 'Add badge', 'rooster-lms' ) : __( 'Add level', 'rooster-lms' ), Ui::kit_fields( $body ), __( 'Add', 'rooster-lms' ) );
	}

	public function bulk(): void {
		$request = Bulk::read( self::BULK, self::CAP );
		$badges  = 'badges' === Request::posted_key( 'kind' );
		$service = $badges ? Services::course_badges() : Services::course_levels();
		$actor   = AdminPost::actor();
		$back    = AdminPost::back( self::url( array( 'tab' => $badges ? 'badges' : 'levels' ) ) );
		$call    = match ( $request['op'] ) {
			Bulk::ARCHIVE => static fn( int $id ) => $service->set_archived( $id, true, $actor ),
			Bulk::RESTORE => static fn( int $id ) => $service->set_archived( $id, false, $actor ),
			Bulk::DELETE => static fn( int $id ) => $service->delete( $id, $actor ),
			default => null,
		};
		if ( null === $call || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		Screen::bulk_run( $request['ids'], $call, $back );
	}

	public static function name( Lookup $item ): string {
		return '' !== $item->label ? $item->label : $item->slug;
	}
}
