<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Admin\Builder;
use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\OrgContext;
use RoosterLMS\Blocks\OrgView;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\HC1u\Module;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Builder\Access;
use RoosterLMS\Orgs\Builder\Payload;
use RoosterLMS\Orgs\Builder\PendingScope;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\Orgs\UnitWallets;
use RoosterLMS\Rest\UnitsController;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OrgStructure {

	public const ALIAS = 'org-locations';

	public const CSS_CLASS = 'rooster-lms-org-structure';

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$name = null !== $block && 'rooster-lms/' . self::ALIAS === $block->name ? self::ALIAS : Module::BLOCK;
		$ctx  = OrgView::open( $name, $attributes, $block );
		if ( is_string( $ctx ) ) {
			return self::classed( $ctx, $name );
		}
		return self::view( $ctx, $name, $block );
	}

	public static function shortcode( $atts = array() ): string {
		$atts       = shortcode_atts( array( 'org' => null ), is_array( $atts ) ? $atts : array(), Module::SHORTCODE );
		$attributes = array();
		if ( null !== $atts['org'] && is_scalar( $atts['org'] ) ) {
			$attributes['orgId'] = max( 0, (int) $atts['org'] );
		}
		if ( BlockRegistry::is_registered( Module::BLOCK ) ) {
			return render_block(
				array(
					'blockName'    => 'rooster-lms/' . Module::BLOCK,
					'attrs'        => $attributes,
					'innerHTML'    => '',
					'innerContent' => array(),
					'innerBlocks'  => array(),
				)
			);
		}
		return self::render( $attributes );
	}

	public static function builds( OrgContext $ctx ): bool {
		if ( '' === Builder::register_script() ) {
			return false;
		}
		$user = $ctx->scope->user_id();
		if ( $ctx->org->is_active() && get_current_user_id() === $user ) {
			$scope = $ctx->scope;
			return $scope->is_site_wide() || ( $scope->can_view_reports( $ctx->org->id ) && ( $scope->can_manage( $ctx->org->id ) || array() !== ( $scope->unit_scope( $ctx->org->id, OrgScope::MANAGE_MASK ) ?? array( 0 ) ) ) );
		}
		return Access::OK === Access::check( $ctx->org->id, $user );
	}

	public static function view( OrgContext $ctx, string $name = Module::BLOCK, ?\WP_Block $block = null ): string {
		return self::builds( $ctx ) ? self::builder( $ctx, $name, $block ) : self::read_only( $ctx, $name, $block );
	}

	private static function builder( OrgContext $ctx, string $name, ?\WP_Block $block ): string {
		$user = $ctx->scope->user_id();
		return self::mount( $ctx->org, $ctx->scope->is_site_wide() ? Actor::admin( $user ) : Actor::manager( $user ), self::links( $ctx ), $ctx, $name, $block );
	}

	public static function pending( Org $org, int $user_id ): string {
		if ( '' === Builder::register_script() ) {
			return Markup::notice( __( 'The structure builder is not available right now.', 'rooster-lms' ) );
		}
		return (string) PendingScope::with(
			$org,
			$user_id,
			static fn(): string => self::mount(
				$org,
				Actor::manager( $user_id ),
				array(
					'members'   => '',
					'offerings' => '',
				),
				null,
				Module::BLOCK,
				null
			)
		);
	}

	private static function mount( Org $org, Actor $actor, array $links, ?OrgContext $ctx, string $name, ?\WP_Block $block ): string {
		$opts = array( 'lang' => Strings::edit_language( Switcher::current() ) );
		if ( null !== $ctx ) {
			$opts['context'] = $ctx;
		}
		$payload = Payload::build( $org, $actor, $opts );
		Builder::boot(
			array(
				'api'     => Payload::API,
				'mode'    => 'org',
				'orgId'   => $org->id,
				'surface' => 'portal',
				'userId'  => $actor->user_id,
				'payload' => $payload,
				'links'   => $links,
			)
		);
		wp_enqueue_script( Builder::HANDLE );
		if ( wp_style_is( Builder::HANDLE, 'registered' ) ) {
			wp_enqueue_style( Builder::HANDLE );
		}
		Assets::enqueue_styles();
		self::enqueue_style( $name );
		$html = '<h3 class="screen-reader-text">' . esc_html( UnitLabels::structure_for( $org ) ) . '</h3>'
			. Builder::mount_html(
				'org',
				array(
					'org'     => $org->id,
					'surface' => 'portal',
				),
				self::outline( $payload )
			);
		return self::classed( '<div ' . Markup::wrapper( $name, $block, array( 'data-org' => $org->id ) ) . '>' . $html . '</div>', $name );
	}

	public static function outline( array $payload ): string {
		$items = '';
		$level = 0;
		foreach ( is_array( $payload['units'] ?? null ) ? $payload['units'] : array() as $unit ) {
			if ( ! is_array( $unit ) || (int) ( $unit['depth'] ?? 0 ) <= 0 ) {
				continue;
			}
			$depth = 0 === $level ? 1 : min( (int) $unit['depth'], $level + 1 );
			if ( $level > 0 ) {
				$items .= $depth > $level ? '<ul role="list">' : '</li>' . str_repeat( '</ul></li>', $level - $depth );
			}
			$items .= '<li class="rl-org-builder__fallback-item" dir="auto">' . esc_html( (string) ( $unit['name'] ?? '' ) );
			$level  = $depth;
		}
		if ( $level > 0 ) {
			$items .= '</li>' . str_repeat( '</ul></li>', $level - 1 );
		}
		$loading = '<p class="rl-org-builder__loading" role="status">' . esc_html__( 'Loading the structure…', 'rooster-lms' ) . '</p>';
		return $loading . ( '' === $items ? '' : '<ul class="rl-org-builder__fallback" role="list">' . $items . '</ul>' );
	}

	private static function links( OrgContext $ctx ): array {
		$drop = array( 'rl_unit', 'rl_page', 'rl_view', 'rl_status' );
		return array(
			'members'   => $ctx->allows( 'members' ) ? Request::url( array( 'rl_tab' => 'members' ), $drop ) : '',
			'offerings' => $ctx->allows( 'assessments' ) ? Request::url( array( 'rl_tab' => 'assessments' ), $drop ) : '',
		);
	}

	private static function read_only( OrgContext $ctx, string $name, ?\WP_Block $block ): string {
		$org     = $ctx->org->id;
		$lang    = Strings::edit_language( Switcher::current() );
		$stored  = Strings::writes_stored( $lang );
		$units   = UnitLabels::units( $org, $ctx->unit_scope );
		$heading = UnitLabels::structure_for( $ctx->org );
		$html    = '<h3>' . esc_html( $heading ) . '</h3>';
		$html   .= array() === $units ? self::empty_state( $org ) : self::tree( $ctx, $units, $lang, $stored, $heading );
		Assets::enqueue_styles();
		self::enqueue_style( $name );
		return self::classed( '<div ' . Markup::wrapper( $name, $block, array( 'data-org' => $org ) ) . '>' . $html . '</div>', $name );
	}

	private static function tree( OrgContext $ctx, array $units, string $lang, bool $stored, string $caption ): string {
		$org       = $ctx->org->id;
		$names     = array();
		$addresses = array();
		$base      = PHP_INT_MAX;
		foreach ( $units as $unit ) {
			$names[ $unit->id ]     = $unit->name;
			$addresses[ $unit->id ] = $unit->address;
			$base                   = min( $base, $unit->depth );
		}
		if ( ! $stored ) {
			$names     = Services::strings()->translate_many( TextObject::LOCATION, $names, $lang );
			$addresses = Services::strings()->translate_many( TextObject::LOCATION, $addresses, $lang, 'address' );
		}
		$counts   = UnitsController::counts( $org );
		$deep     = UnitLabels::depth_count( $org ) > 1;
		$managers = UnitLabels::any_type_allows( $org, Level::ALLOWS_MANAGERS );
		$manage = $ctx->scope->unit_scope( $org, OrgScope::MANAGE_MASK );
		$purses = array();
		if ( null === $manage || array() !== $manage ) {
			foreach ( $units as $unit ) {
				if ( UnitLabels::in_scope( $unit->id, $manage ) && ( null === $manage || UnitLabels::in_scope( self::parent_of( $ctx, $unit->id ), $manage ) ) && UnitLabels::allows_unit( $org, $unit, Level::ALLOWS_WALLET ) ) {
					$purses[] = $unit->id;
				}
			}
		}
		$balances = UnitWallets::own_balances( $purses );
		$kinds    = array() === $balances ? array() : UnitWallets::kinds();
		$attr    = ' lang="' . esc_attr( $lang ) . '" dir="auto"';
		$members = __( 'Members', 'rooster-lms' );
		$rows    = '';
		foreach ( $units as $unit ) {
			$id     = $unit->id;
			$cells  = '<span class="rooster-lms-org-structure__text"' . $attr . '>' . esc_html( (string) ( $names[ $id ] ?? $unit->name ) ) . '</span>';
			$cells .= $deep ? ' ' . Ui::badge( UnitLabels::label( $ctx->org, $unit, false, $lang ), 'secondary sm' ) : '';
			$held    = $managers ? (int) ( $counts['managers'][ $id ] ?? 0 ) : 0;
			$details = self::details( $unit->seat_limit, $held, $balances[ $id ] ?? array(), $kinds, $held > 0 ? self::managers_title( $ctx->org, $unit, $lang ) : '' );
			$rows   .= '<tr class="rooster-lms-org-structure__item" data-unit="' . esc_attr( (string) $id ) . '" data-parent="' . esc_attr( (string) $unit->parent_id ) . '" data-depth="' . esc_attr( (string) $unit->depth ) . '" style="' . esc_attr( '--rl-depth:' . max( 0, $unit->depth - $base ) ) . '">'
				. '<td class="rooster-lms-org-structure__name"><span class="rooster-lms-org-structure__unit">' . $cells . '</span>'
				. ( '' === $details ? '' : '<span class="rooster-lms-org-structure__details">' . esc_html( $details ) . '</span>' ) . '</td>'
				. '<td data-label="' . esc_attr__( 'Address', 'rooster-lms' ) . '"><span' . $attr . '>' . esc_html( (string) ( $addresses[ $id ] ?? $unit->address ) ) . '</span></td>'
				. '<td data-label="' . esc_attr( $members ) . '">' . esc_html( Format::number( (int) ( $counts['members'][ $id ] ?? 0 ) ) ) . '</td></tr>';
		}
		$head = '<th scope="col">' . esc_html__( 'Name', 'rooster-lms' ) . '</th><th scope="col">' . esc_html__( 'Address', 'rooster-lms' ) . '</th><th scope="col">' . esc_html( $members ) . '</th>';
		return '<div class="rooster-lms-org-structure__frame"><div class="rooster-lms-table__scroll"><table class="rooster-lms-table rooster-lms-org-structure__tree" data-rl-num="3">'
			. '<caption class="screen-reader-text">' . esc_html( $caption ) . '</caption><thead><tr>' . $head . '</tr></thead><tbody>' . $rows . '</tbody></table></div></div>';
	}

	private static function parent_of( OrgContext $ctx, int $unit_id ): int {
		$chain = $ctx->scope->chain( $unit_id );
		$count = count( $chain );
		return $count > 1 ? (int) $chain[ $count - 2 ] : 0;
	}

	public static function managers_title( \RoosterLMS\Orgs\Org $org, \RoosterLMS\Orgs\OrgUnit $unit, string $lang = '' ): string {
		$title = \RoosterLMS\Orgs\ManagerTitles::for_type( $org, $org->settings->type_mode() ? $unit->type_id : $unit->depth, $lang );
		return \RoosterLMS\Orgs\ManagerTitles::is_neutral( $title, $lang ) ? '' : $title['plural'];
	}

	public static function details( ?int $pool, int $managers, array $balances, array $kinds, string $title = '' ): string {
		$parts = array();
		if ( null !== $pool ) {
			/* translators: %s: a number of seats, e.g. "50". */
			$parts[] = sprintf( __( 'Seat pool: %s', 'rooster-lms' ), Format::number( $pool ) );
		}
		foreach ( $balances as $kind => $balance ) {
			if ( isset( $kinds[ $kind ]['label'] ) ) {
				/* translators: 1: a wallet's name, e.g. "Seats" or "Credits"; 2: its balance, e.g. "12". */
				$parts[] = sprintf( __( '%1$s: %2$s', 'rooster-lms' ), (string) $kinds[ $kind ]['label'], Format::number( $balance ) );
			}
		}
		if ( $managers > 0 ) {
			$parts[] = '' === $title
				/* translators: %s: a number of people, e.g. "2". */
				? sprintf( __( 'Managers: %s', 'rooster-lms' ), Format::number( $managers ) )
				/* translators: 1: what the managers of a unit are called, plural (e.g. "Hotel managers"); 2: a number of people, e.g. "2". */
				: sprintf( __( '%1$s: %2$s', 'rooster-lms' ), $title, Format::number( $managers ) );
		}
		return implode( ' · ', $parts );
	}

	public static function map_reason( string $reason ): string {
		return match ( $reason ) {
			'unmapped', 'required' => __( 'No type chosen for it', 'rooster-lms' ),
			'unknown_type' => __( 'The type chosen is not one of the template\'s', 'rooster-lms' ),
			'type_rule' => __( 'Its new type may not sit under its parent\'s', 'rooster-lms' ),
			'type_flags' => __( 'Its new type would not allow what it holds (members, a seat pool or managers)', 'rooster-lms' ),
			default => __( 'It does not fit', 'rooster-lms' ),
		};
	}

	private static function empty_state( int $org ): string {
		if ( UnitLabels::depth_count( $org ) < 1 ) {
			return Ui::empty_state( __( 'This organisation has no level below itself, so it has no units.', 'rooster-lms' ) );
		}
		return Ui::empty_state( UnitLabels::units_phrase( $org, 'none_yet' ) );
	}

	private static function enqueue_style( string $name ): void {
		$handle = generate_block_asset_handle( 'rooster-lms/' . Module::BLOCK, 'style' );
		if ( Module::BLOCK !== $name && wp_style_is( $handle, 'registered' ) ) {
			wp_enqueue_style( $handle );
		}
	}

	private static function classed( string $html, string $name ): string {
		if ( Module::BLOCK === $name ) {
			return $html;
		}
		$tags = new \WP_HTML_Tag_Processor( $html );
		if ( ! $tags->next_tag() ) {
			return $html;
		}
		$tags->add_class( self::CSS_CLASS );
		return $tags->get_updated_html();
	}
}
