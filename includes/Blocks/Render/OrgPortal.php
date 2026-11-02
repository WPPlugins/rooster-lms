<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\OrgContext;
use RoosterLMS\Blocks\OrgView;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Domain\Services;
use RoosterLMS\HC1u\Module;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\ApparentRoot;
use RoosterLMS\Orgs\Levels;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgBranding;
use RoosterLMS\Orgs\OrgListQuery;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\UI\Looks;
use RoosterLMS\UI\PortalWidth;
use RoosterLMS\UI\Tokens;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OrgPortal {

	private const TAB_ARGS = array( 'rl_brand_lang', 'rl_page', 'rl_course', 'rl_status', 'rl_orderby', 'rl_order', 'rl_job_role', 'rl_location', 'rl_unit', 'rl_staff', 'rl_role', 'rl_after', 'rl_tpl', 'rl_user', 'rl_per_page', 'rl_quiz', 'rl_result', 'rl_view' );

	private const PICKER_LIMIT = 200;

	private const TAB_BLOCKS = array();

	public static function attributes( array $attributes ): array {
		$tab   = isset( $attributes['tab'] ) && is_string( $attributes['tab'] ) ? sanitize_key( $attributes['tab'] ) : '';
		$known = '' !== $tab && ( isset( OrgContext::TABS[ $tab ] ) || isset( OrgContext::TAB_ALIASES[ $tab ] ) || isset( OrgContext::extra_tabs()[ $tab ] ) );
		return array(
			'tab'          => $known ? $tab : '',
			'orgId'        => isset( $attributes['orgId'] ) ? max( 0, (int) $attributes['orgId'] ) : 0,
			'apparentRoot' => ApparentRoot::format( ApparentRoot::parse( $attributes['apparentRoot'] ?? '' ) ),
		);
	}

	public static function current_tab( OrgContext $ctx, string $fallback ): string {
		$tabs = $ctx->tabs();
		foreach ( array( Request::key( 'rl_tab' ), $fallback ) as $candidate ) {
			$candidate = OrgContext::canonical_tab( $candidate );
			if ( '' !== $candidate && in_array( $candidate, $tabs, true ) ) {
				return $candidate;
			}
		}
		return (string) ( $tabs[0] ?? '' );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$attributes = self::attributes( $attributes );
		return ApparentRoot::render( $attributes['apparentRoot'], static fn(): string => self::render_portal( $attributes, $block ) );
	}

	private static function render_portal( array $attributes, ?\WP_Block $block ): string {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return '<div ' . Markup::wrapper( 'org-portal', $block ) . '>' . Markup::login_prompt( __( 'Log in to see your organisation.', 'rooster-lms' ) ) . '</div>';
		}
		\RoosterLMS\Blocks\Interactivity::no_page_cache();
		$scope = OrgScope::for_user( $user_id );
		$wide  = OrgContext::picks_org( $scope );
		$ctx   = OrgContext::resolve( $attributes['orgId'] );
		if ( $wide ) {
			OrgView::enqueue_store();
		}
		if ( null === $ctx || array() === $ctx->tabs() ) {
			$pending = $wide ? null : OrgContext::pending_org( $user_id );
			if ( null !== $pending ) {
				return self::pending_portal( $pending, $user_id, $block );
			}
			if ( ! $wide ) {
				$message = null !== $ctx && array() !== $ctx->rights_tabs()
					? __( 'The portal tabs for your role in this organisation are switched off.', 'rooster-lms' )
					: __( 'This page is for the managers of an organisation.', 'rooster-lms' );
				return '<div ' . Markup::wrapper( 'org-portal', $block ) . '>' . Markup::notice( $message ) . '</div>';
			}
			$picked = Request::int( 'rl_org' ) > 0;
			$html   = self::picker( $scope, $attributes['orgId'] );
			$html  .= Markup::notice( __( 'Choose an organisation.', 'rooster-lms' ) );
			$html  .= self::cards( $scope );
			$extra  = self::memory( $wide, $picked ? 'forget' : 'forward' );
			$extra  = Account::$inside ? $extra : PortalWidth::merge( $extra, get_current_user_id() );
			return '<div ' . Markup::wrapper( 'org-portal', $block, $extra ) . ' ' . self::store_context() . '>' . $html . '</div>';
		}
		$tab   = self::current_tab( $ctx, $attributes['tab'] );
		$html  = $wide ? self::picker( $scope, $attributes['orgId'] ) : self::own_picker( $scope, $ctx->org->id );
		$html .= self::header( $ctx );
		$panel = null;
		if ( 'structure' === $tab && null !== $ctx->unit_scope && OrgStructure::builds( $ctx ) ) {
			$panel = self::render_tab( $tab, $ctx->org->id );
		}
		$html .= self::breadcrumb( $ctx );
		if ( $wide && OrgStatus::ARCHIVED === $ctx->org->status ) {
			$html .= Ui::notice( __( 'This organisation is archived.', 'rooster-lms' ), 'warning' );
		}
		$labels = self::labels( $ctx->org->id );
		if ( $wide ) {
			$html .= self::switched_off_notice( $ctx, $labels );
		}
		$html  .= self::nav( $ctx, $tab, $labels );
		$memory = $wide ? self::memory( true, 'remember', $ctx->org->id, $tab ) : array();
		$builder = 'structure' === $tab && OrgStructure::builds( $ctx );
		if ( $builder && $wide ) {
			$html   = '<div class="rooster-lms-org-portal__head" ' . self::attributes_html( $memory ) . ' ' . self::store_context() . '>' . $html . '</div>';
			$memory = array();
		}
		$html .= '<div class="rooster-lms-org-portal__panel" id="rooster-lms-org-panel" data-rl-tab="' . esc_attr( $tab ) . '">' . ( $panel ?? self::render_tab( $tab, $ctx->org->id ) ) . '</div>';
		$extra = array( 'data-org' => $ctx->org->id ) + $memory;
		$token = ApparentRoot::current_token();
		if ( '' !== $token ) {
			$extra['data-rl-ar'] = $token;
		}
		$style = Tokens::brand_style( ApparentRoot::branding( $ctx->org )['color'] );
		if ( '' !== $style ) {
			$extra['class'] = Tokens::BRANDED_CLASS;
			$extra['style'] = $style;
		}
		$look  = Looks::for_viewer( $ctx->org, $user_id, $ctx->org->settings->unit_looks ? Services::org_unit_repo()->for_org( $ctx->org->id, true ) : null );
		$attrs = Tokens::look_attributes( $look, $style );
		$extra = array( 'data-rl-look' => $attrs['data-rl-look'] ) + $extra;
		if ( '' !== $attrs['class'] ) {
			$extra['class'] = trim( ( $extra['class'] ?? '' ) . ' ' . $attrs['class'] );
		}
		if ( '' !== $attrs['style'] ) {
			$extra['style'] = $attrs['style'];
		}
		$extra = Account::$inside ? $extra : PortalWidth::merge( $extra, $user_id );
		return '<div ' . Markup::wrapper( 'org-portal', $block, $extra ) . ( $wide && ! $builder ? ' ' . self::store_context() : '' ) . '>' . $html . '</div>';
	}

	private static function pending_portal( Org $org, int $user_id, ?\WP_Block $block ): string {
		$html  = '<header class="rooster-lms-card rooster-lms-org-portal__header"><div><h2 class="rooster-lms-org-portal__title">' . esc_html( OrgBranding::org_name( $org, Switcher::current() ) ) . '</h2></div></header>';
		$html .= Ui::notice( __( 'Your organisation is under review. You can already build its structure; your people can join once it is approved.', 'rooster-lms' ), 'info' );
		$html .= '<div class="rooster-lms-org-portal__panel" id="rooster-lms-org-panel" data-rl-tab="structure">' . OrgStructure::pending( $org, $user_id ) . '</div>';
		$extra = array(
			'data-org'     => $org->id,
			'data-pending' => '1',
		);
		$token = ApparentRoot::current_token();
		if ( '' !== $token ) {
			$extra['data-rl-ar'] = $token;
		}
		$extra = Account::$inside ? $extra : PortalWidth::merge( $extra, $user_id );
		return '<div ' . Markup::wrapper( 'org-portal', $block, $extra ) . '>' . $html . '</div>';
	}

	private static function attributes_html( array $attrs ): string {
		$out = array();
		foreach ( $attrs as $name => $value ) {
			$out[] = esc_attr( (string) $name ) . '="' . esc_attr( (string) $value ) . '"';
		}
		return implode( ' ', $out );
	}

	private static function memory( bool $wide, string $action, int $org_id = 0, string $tab = '' ): array {
		if ( ! $wide ) {
			return array();
		}
		$out = array( 'data-rl-memory' => $action );
		if ( $org_id > 0 ) {
			$out['data-rl-memory-org'] = $org_id;
			$out['data-rl-memory-tab'] = $tab;
		}
		return $out;
	}

	private static function store_context(): string {
		return 'data-wp-interactive="' . esc_attr( \RoosterLMS\Blocks\Interactivity::ORG_STORE ) . '" ' . wp_interactivity_data_wp_context(
			array(
				'orgId'    => 0,
				'busy'     => false,
				'error'    => '',
				'notice'   => '',
				'confirm'  => array(
					'open'  => false,
					'text'  => '',
					'token' => '',
				),
				'pending'  => null,
				'messages' => OrgView::messages(),
			)
		);
	}

	private static function header( OrgContext $ctx ): string {
		$logo_id = ApparentRoot::branding( $ctx->org )['logo_id'];
		$logo    = null !== $logo_id && $logo_id > 0 ? (string) wp_get_attachment_image(
			$logo_id,
			'thumbnail',
			false,
			array(
				'alt'   => '',
				'class' => 'rooster-lms-org-portal__logo',
			)
		) : '';
		$kind = '' === $ctx->org->settings->kind || ApparentRoot::unit_in( $ctx->org->id ) > 0 ? '' : \RoosterLMS\Orgs\OrgKind::label( $ctx->org, Switcher::current() );
		/* translators: %s: organisation name. */
		$sub = sprintf( __( '%s — Organisation portal', 'rooster-lms' ), $ctx->name() );
		if ( '' !== $kind ) {
			/* translators: 1: organisation name, 2: its type, e.g. "Patient association". */
			$sub = sprintf( __( '%1$s · %2$s — Organisation portal', 'rooster-lms' ), $ctx->name(), $kind );
		}
		if ( UnitLabels::has_top_word( $ctx->org ) ) {
			$top = UnitLabels::top_word( $ctx->org, false, Switcher::current() );
			$sub = '' !== $kind
				/* translators: 1: organisation name, 2: its type, 3: what it is called, e.g. "Programme". */
				? sprintf( __( '%1$s · %2$s · %3$s', 'rooster-lms' ), $ctx->name(), $kind, $top )
				/* translators: 1: organisation name, 2: what it is called, e.g. "Programme". */
				: sprintf( __( '%1$s · %2$s', 'rooster-lms' ), $ctx->name(), $top );
		}
		return '<header class="rooster-lms-card rooster-lms-org-portal__header">' . $logo
			. '<div><h2 class="rooster-lms-org-portal__title">' . esc_html( $ctx->name() ) . '</h2><p class="rooster-lms-org-portal__subtitle">' . esc_html( $sub ) . '</p></div>'
			. ( Account::$inside ? '' : PortalWidth::toggle( get_current_user_id() ) ) . '</header>';
	}

	public static function breadcrumb( OrgContext $ctx ): string {
		$top = ApparentRoot::hides() ? ApparentRoot::unit_in( $ctx->org->id ) : 0;
		if ( null === $ctx->unit_scope || ( $top > 0 && array( $top ) === array_values( array_unique( array_map( 'intval', $ctx->unit_scope ) ) ) ) ) {
			return '';
		}
		$hide = $top > 0 ? array_flip( array_merge( ApparentRoot::units_above( $ctx->org->id ), array( $top ) ) ) : array();
		$repo = Services::org_unit_repo();
		$repo->for_org( $ctx->org->id, true );
		$chains = array();
		$inside = array();
		$need   = array();
		foreach ( array_unique( array_map( 'intval', $ctx->unit_scope ) ) as $unit_id ) {
			$unit = $unit_id > 0 ? $repo->get( $unit_id ) : null;
			if ( null === $unit || $unit->org_id !== $ctx->org->id || $unit->is_root() ) {
				continue;
			}
			$chain = array();
			foreach ( $repo->ancestor_ids( $unit_id ) as $id ) {
				$ancestor = $repo->get( $id );
				if ( null !== $ancestor && ! $ancestor->is_root() && ! isset( $hide[ $id ] ) ) {
					$chain[]     = $id;
					$need[ $id ] = true;
				}
			}
			$chains[ $unit_id ] = $chain;
			$inside[ $unit_id ] = $top <= 0 || $unit_id === $top || in_array( $top, $repo->ancestor_ids( $unit_id ), true );
		}
		if ( array() === $chains ) {
			return '';
		}
		$lang  = Switcher::current();
		$names = $repo->names( array_keys( $need ), Strings::writes_stored( $lang ) ? '' : $lang );
		$org   = $ctx->name();
		$lists = '';
		foreach ( $chains as $unit_id => $chain ) {
			$items = $inside[ $unit_id ] ? '<li class="rooster-lms-breadcrumbs__item">' . esc_html( $org ) . '</li>' : '';
			foreach ( $chain as $id ) {
				$items .= '<li class="rooster-lms-breadcrumbs__item' . ( $id === $unit_id ? ' is-current' : '' ) . '" data-unit="' . esc_attr( (string) $id ) . '">' . esc_html( $names[ $id ] ?? '' ) . '</li>';
			}
			$lists .= '<ol class="rooster-lms-breadcrumbs__list" data-scope="' . esc_attr( (string) $unit_id ) . '">' . $items . '</ol>';
		}
		$style = generate_block_asset_handle( 'rooster-lms/breadcrumbs', 'style' );
		if ( wp_style_is( $style, 'registered' ) ) {
			wp_enqueue_style( $style );
		}
		return '<nav class="rooster-lms-breadcrumbs rooster-lms-org-portal__scope" aria-label="' . esc_attr__( 'Your units', 'rooster-lms' ) . '">' . $lists . '</nav>';
	}

	private static function nav( OrgContext $ctx, string $tab, array $labels ): string {
		$items = '';
		foreach ( $ctx->tabs() as $slug ) {
			$url    = Request::url( array( 'rl_tab' => $slug ), self::TAB_ARGS );
			$count  = $ctx->tab_count( $slug );
			$items .= '<li class="rooster-lms-org-portal__tab' . ( $slug === $tab ? ' is-current' : '' ) . '" data-tab="' . esc_attr( $slug ) . '">'
				. '<a href="' . esc_url( $url ) . '"' . ( $slug === $tab ? ' aria-current="page"' : '' ) . '>' . esc_html( $labels[ $slug ] ?? $slug )
				. ( $count > 0 ? '<span class="rooster-lms-tabs__count">' . esc_html( number_format_i18n( $count ) ) . '</span>' : '' ) . '</a></li>';
		}
		$settings = self::settings_url( $ctx );
		if ( '' !== $settings ) {
			$items .= '<li class="rooster-lms-org-portal__tab rooster-lms-org-portal__tab--settings"><a href="' . esc_url( $settings ) . '" title="' . esc_attr__( 'Choose the tabs this portal shows: the organisation\'s settings in wp-admin', 'rooster-lms' ) . '">' . esc_html__( 'Portal tabs…', 'rooster-lms' ) . '</a></li>';
		}
		return '<nav class="rooster-lms-tabs rooster-lms-org-portal__tabs" aria-label="' . esc_attr__( 'Organisation', 'rooster-lms' ) . '"><ul>' . $items . '</ul></nav>';
	}

	private static function settings_url( OrgContext $ctx ): string {
		if ( ! $ctx->scope->is_site_wide() || ( ApparentRoot::unit_in( $ctx->org->id ) > 0 && ApparentRoot::hides() ) ) {
			return '';
		}
		return \RoosterLMS\Admin\AdminModule::page_url(
			\RoosterLMS\Admin\AdminModule::ORGS_SLUG,
			array(
				'action' => 'edit',
				'org'    => $ctx->org->id,
				'tab'    => 'settings',
			)
		);
	}

	private static function switched_off_notice( OrgContext $ctx, array $labels ): string {
		$url = self::settings_url( $ctx );
		if ( '' === $url ) {
			return '';
		}
		$off = array_values( array_diff( $ctx->rights_tabs(), $ctx->tabs() ) );
		if ( array() === $off ) {
			return '';
		}
		$names = array_map( static fn( string $slug ): string => (string) ( $labels[ $slug ] ?? $slug ), $off );
		return '<div class="rooster-lms-notice rooster-lms-notice--info rooster-lms-org-portal__tabs-off" role="status" data-tabs-off="' . esc_attr( implode( ' ', $off ) ) . '"><p>'
			/* translators: %s: the names of the portal tabs switched off, comma-separated. */
			. esc_html( sprintf( __( 'Switched off for this organisation: %s.', 'rooster-lms' ), implode( ', ', $names ) ) )
			. ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Change the portal tabs in the organisation\'s settings', 'rooster-lms' ) . '</a></p></div>';
	}

	public static function render_tab( string $tab, int $org_id ): string {
		$tab  = OrgContext::canonical_tab( $tab );
		$name = OrgContext::TABS[ $tab ] ?? '';
		if ( '' === $name ) {
			$extra = OrgContext::extra_tabs()[ $tab ] ?? null;
			return null === $extra ? '' : (string) call_user_func( $extra['render'], $org_id );
		}
		if ( 'grading' === $tab ) {
			$results = 'results' === Request::key( 'rl_view' );
			$views   = array(
				'queue'   => __( 'To grade', 'rooster-lms' ),
				'results' => __( 'Results', 'rooster-lms' ),
			);
			$nav     = '';
			foreach ( $views as $view => $label ) {
				$on   = ( 'results' === $view ) === $results;
				$url  = Request::url( 'results' === $view ? array( 'rl_view' => 'results' ) : array(), array_merge( self::TAB_ARGS, 'results' === $view ? array() : array( 'rl_view' ) ) );
				$nav .= '<li><a href="' . esc_url( $url ) . '"' . ( $on ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
			}
			return '<nav class="rooster-lms-tabs rooster-lms-org-portal__views" aria-label="' . esc_attr__( 'Quizzes', 'rooster-lms' ) . '"><ul>' . $nav . '</ul></nav>'
				. self::render_block( $results ? 'org-quiz-results' : 'grading-queue', $org_id );
		}
		$html = '';
		foreach ( self::TAB_BLOCKS[ $tab ] ?? array( $name ) as $one ) {
			$html .= self::render_block( $one, $org_id );
		}
		return $html;
	}

	private static function render_block( string $name, int $org_id ): string {
		$attrs = array( 'orgId' => $org_id );
		if ( BlockRegistry::is_registered( $name ) ) {
			return render_block(
				array(
					'blockName'    => 'rooster-lms/' . $name,
					'attrs'        => $attrs,
					'innerHTML'    => '',
					'innerContent' => array(),
					'innerBlocks'  => array(),
				)
			);
		}
		$class = BlockRegistry::BLOCKS[ $name ] ?? ( Module::BLOCK === $name ? OrgStructure::class : '' );
		return '' === $class ? '' : (string) $class::render( $attrs );
	}

	private static function names( OrgScope $scope ): array {
		$search = Request::text( 'rl_org_q' );
		if ( '' !== $search ) {
			$names = array();
			$lang  = Switcher::current();
			$rows  = Services::org_repo()->page( $scope, new OrgListQuery( mb_substr( $search, 0, 100 ), null, 1, self::PICKER_LIMIT, '', $lang ) )['rows'];
			$names = Services::org_repo()->names( array_map( static fn( Org $o ): int => $o->id, $rows ), $lang );
			$more  = true;
		} else {
			$names = Services::org_repo()->names_page( 0, self::PICKER_LIMIT + 1, Switcher::current() );
			$more  = count( $names ) > self::PICKER_LIMIT;
			$names = array_slice( $names, 0, self::PICKER_LIMIT, true );
		}
		uksort(
			$names,
			static fn( int $a, int $b ): int => array( Fold::fold( $names[ $a ] ), $a ) <=> array( Fold::fold( $names[ $b ] ), $b )
		);
		return array(
			'names' => $names,
			'more'  => $more,
		);
	}

	private static function picker( OrgScope $scope, int $org_attr ): string {
		$list   = self::names( $scope );
		$counts = $scope->is_site_wide() && array() !== $list['names'] ? Services::member_repo()->counts_for_orgs( $scope, array_keys( $list['names'] ) ) : array();
		$html   = '<div class="rooster-lms-card rooster-lms-org-portal__bar">';
		if ( array() !== $list['names'] ) {
			$selected = Request::int( 'rl_org' ) > 0 ? Request::int( 'rl_org' ) : $org_attr;
			$options  = '<option value="0">' . esc_html__( 'Choose…', 'rooster-lms' ) . '</option>';
			foreach ( $list['names'] as $id => $name ) {
				$label = isset( $counts[ $id ] )
					/* translators: 1: organisation name, 2: number of members. */
					? sprintf( _n( '%1$s — %2$s member', '%1$s — %2$s members', $counts[ $id ], 'rooster-lms' ), $name, Format::number( $counts[ $id ] ) )
					: $name;
				$options .= '<option value="' . (int) $id . '"' . selected( (int) $id, $selected, false ) . '>' . esc_html( $label ) . '</option>';
			}
			$html .= '<form class="rooster-lms-org-portal__picker" method="get" action="' . esc_url( Request::base() ) . '">'
				. Markup::hidden_args( array_merge( array( 'rl_org', 'rl_org_q' ), self::TAB_ARGS ) )
				. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-org-pick">' . esc_html__( 'Organisation', 'rooster-lms' ) . '</label>'
				. '<select class="rooster-lms-select" id="rooster-lms-org-pick" name="rl_org" data-wp-on--change="actions.pickOrg">' . $options . '</select></p>'
				. \RoosterLMS\UI\DataTable::nojs_submit( __( 'Show', 'rooster-lms' ) ) . '</form>';
		}
		if ( $list['more'] ) {
			$html .= '<form class="rooster-lms-org-portal__search" method="get" action="' . esc_url( Request::base() ) . '" role="search">'
				. Markup::hidden_args( array_merge( array( 'rl_org', 'rl_org_q' ), self::TAB_ARGS ) )
				. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-org-search">' . esc_html__( 'Find an organisation', 'rooster-lms' ) . '</label>'
				. '<input class="rooster-lms-input" type="search" id="rooster-lms-org-search" name="rl_org_q" maxlength="100" value="' . esc_attr( Request::text( 'rl_org_q' ) ) . '"></p>'
				. '<button type="submit" class="rooster-lms-button rooster-lms-button--secondary">' . esc_html__( 'Search', 'rooster-lms' ) . '</button></form>';
		}
		if ( $scope->is_site_wide() ) {
			$html .= self::create_form();
		}
		return $html . '</div>';
	}

	private static function own_picker( OrgScope $scope, int $org_id ): string {
		$pickable = OrgContext::pickable( $scope );
		if ( count( $pickable ) < 2 ) {
			return '';
		}
		$lang    = Switcher::current();
		$rows    = Services::org_repo()->page( $scope, new OrgListQuery( '', null, 1, self::PICKER_LIMIT, '', $lang ) )['rows'];
		$ids     = array_values( array_filter( array_map( static fn( Org $o ): int => $o->id, $rows ), static fn( int $id ): bool => in_array( $id, $pickable, true ) ) );
		$names   = array() === $ids ? array() : Services::org_repo()->names( $ids, $lang );
		$options = '';
		foreach ( $ids as $id ) {
			$options .= '<option value="' . (int) $id . '"' . selected( (int) $id, $org_id, false ) . '>' . esc_html( $names[ $id ] ?? '' ) . '</option>';
		}
		if ( count( $ids ) < 2 ) {
			return '';
		}
		return '<div class="rooster-lms-card rooster-lms-org-portal__bar" data-rl-own-picker="1"><form class="rooster-lms-org-portal__picker" method="get" action="' . esc_url( Request::base() ) . '">'
			. Markup::hidden_args( array_merge( array( 'rl_org', 'rl_org_q' ), self::TAB_ARGS ) )
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-org-own-pick">' . esc_html__( 'Organisation', 'rooster-lms' ) . '</label>'
			. '<select class="rooster-lms-select" id="rooster-lms-org-own-pick" name="rl_org">' . $options . '</select></p>'
			. '<p>' . Ui::button( __( 'Show', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) . '</p></form></div>';
	}

	private static function create_form(): string {
		$templates = Levels::templates();
		$default   = \RoosterLMS\Orgs\Templates::default_key();
		$select    = '';
		if ( count( $templates ) > 1 ) {
			$options = '';
			foreach ( $templates as $key => $template ) {
				$options .= '<option value="' . esc_attr( (string) $key ) . '"' . ( $default === (string) $key ? ' data-defaults="1"' : '' ) . selected( $default, (string) $key, false ) . '>' . esc_html( \RoosterLMS\Orgs\TemplateMapping::option_label( (string) $key, $template, \RoosterLMS\I18n\Switcher::current() ) ) . '</option>';
			}
			$select = '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-org-template">' . esc_html__( 'Structure template', 'rooster-lms' ) . '</label>'
				. '<select class="rooster-lms-select" id="rooster-lms-org-template" name="template">' . $options . '</select></p>';
		}
		return '<form class="rooster-lms-org-portal__create" method="post" data-wp-on--submit="actions.createOrg">'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-org-new">' . esc_html__( 'New organisation', 'rooster-lms' ) . '</label>'
			. '<input class="rooster-lms-input" type="text" id="rooster-lms-org-new" name="name" maxlength="190" required autocomplete="off"></p>'
			. $select
			. '<button type="submit" class="rooster-lms-button wp-element-button" data-wp-bind--disabled="context.busy">' . esc_html__( 'Create', 'rooster-lms' ) . '</button>'
			. '<p class="rooster-lms-message rooster-lms-notice rooster-lms-notice--destructive" role="alert" data-wp-text="context.error"></p></form>';
	}

	private static function cards( OrgScope $scope ): string {
		$page = Services::org_repo()->page( $scope, new OrgListQuery( '', null, 1, 60, '', Switcher::current() ) );
		if ( array() === $page['rows'] ) {
			return Ui::empty_state(
				__( 'There is no organisation yet.', 'rooster-lms' ),
				$scope->is_site_wide() ? __( 'Quick setup: create the first organisation above.', 'rooster-lms' ) : ''
			);
		}
		$ids    = array_map( static fn( Org $o ): int => $o->id, $page['rows'] );
		$counts = $scope->is_site_wide() ? Services::member_repo()->counts_for_orgs( $scope, $ids ) : array();
		$names  = Services::org_repo()->names( $ids, Switcher::current() );
		$html   = '';
		foreach ( $page['rows'] as $org ) {
			$url    = Request::url(
				array(
					'rl_org' => $org->id,
					'rl_tab' => 'dashboard',
				),
				array_merge( self::TAB_ARGS, array( 'rl_org_q' ) )
			);
			$status = $org->is_active() ? Ui::badge( __( 'Active', 'rooster-lms' ), 'success sm' ) : Ui::badge( __( 'Archived', 'rooster-lms' ), 'secondary sm' );
			$html  .= '<li class="rooster-lms-card rooster-lms-org-portal__org" data-org="' . (int) $org->id . '"><a class="rooster-lms-org-portal__org-link" href="' . esc_url( $url ) . '">'
				. '<span class="rooster-lms-org-portal__org-name">' . esc_html( $names[ $org->id ] ?? $org->name ) . '</span>'
				. ( isset( $counts[ $org->id ] ) ? '<span class="rooster-lms-org-portal__org-count">' . esc_html( sprintf( /* translators: %s: number of members. */ _n( '%s member', '%s members', $counts[ $org->id ], 'rooster-lms' ), Format::number( $counts[ $org->id ] ) ) ) . '</span>' : '' )
				. $status . '</a></li>';
		}
		return '<ul class="rooster-lms-org-portal__orgs" role="list">' . $html . '</ul>';
	}

	public static function labels( int $org_id = 0 ): array {
		$structure = $org_id > 0 ? UnitLabels::structure_for( $org_id ) : (string) Levels::default_labels()[1][1];
		$labels    = array(
			'dashboard'           => __( 'Dashboard', 'rooster-lms' ),
			'branding'            => __( 'Branding', 'rooster-lms' ),
			'structure'           => $structure,
			'job-roles'           => __( 'Job roles', 'rooster-lms' ),
			'registration-fields' => __( 'Registration fields', 'rooster-lms' ),
			'members'             => __( 'Members', 'rooster-lms' ),
			'assignments'         => __( 'Assignments', 'rooster-lms' ),
			'matrix'              => __( 'Access matrix', 'rooster-lms' ),
			'enroller'            => __( 'Enroller', 'rooster-lms' ),
			'progress'            => __( 'Progress', 'rooster-lms' ),
			'grading'             => __( 'Quizzes', 'rooster-lms' ),
			'assessments'         => __( 'Assessments', 'rooster-lms' ),
			'sessions'            => __( 'Sessions', 'rooster-lms' ),
		);
		foreach ( OrgContext::TAB_ALIASES as $alias => $tab ) {
			$labels[ $alias ] = $labels[ $tab ];
		}
		foreach ( OrgContext::extra_tabs() as $slug => $tab ) {
			$labels[ $slug ] = $tab['label'];
		}
		return $labels;
	}
}
