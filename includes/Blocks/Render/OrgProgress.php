<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\PortalData;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Blocks\Tables\PortalProgressTable;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgListQuery;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\StaffStatus;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\Reports\ReportCounts;
use RoosterLMS\UI\CountToken;
use RoosterLMS\UI\DataTable;

defined( 'ABSPATH' ) || exit;

final class OrgProgress {

	private const ARGS = array( 'rl_org', 'rl_course', 'rl_status', 'rl_orderby', 'rl_order', 'rl_page', 'rl_job_role', 'rl_location', 'rl_unit', 'rl_staff', 'rl_user', 'rl_per_page' );

	private const CLEAR = array( 'rl_course', 'rl_status', 'rl_user', 'rl_job_role', 'rl_location', 'rl_unit', 'rl_staff', 'rl_page' );

	private const SIZES = array( 25, 50, 100, 200 );

	private const LEARNER_SELECT = 200;

	public const NOT_ASSIGNED = 'not_assigned';

	public const FORMER = 'former';

	public static function attributes( array $attributes ): array {
		return array(
			'perPage' => max( 1, min( 100, isset( $attributes['perPage'] ) ? (int) $attributes['perPage'] : 25 ) ),
			'orgId'   => isset( $attributes['orgId'] ) ? max( 0, (int) $attributes['orgId'] ) : 0,
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$attributes = self::attributes( $attributes );
		$user_id    = get_current_user_id();
		if ( $user_id <= 0 ) {
			return '<div ' . Markup::wrapper( 'org-progress', $block ) . '>' . Markup::login_prompt( __( 'Log in to see your organisation reports.', 'rooster-lms' ) ) . '</div>';
		}
		Interactivity::no_page_cache();
		$scope = OrgScope::for_user( $user_id );
		$orgs  = self::orgs( $scope, $attributes['orgId'] );
		if ( array() === $orgs ) {
			return '<div ' . Markup::wrapper( 'org-progress', $block ) . '>' . Markup::notice( __( 'You have no organisation reports.', 'rooster-lms' ) ) . '</div>';
		}
		$lang   = Switcher::current();
		$org_id = Request::int( 'rl_org' );
		$org_id = isset( $orgs[ $org_id ] ) ? $org_id : (int) array_key_first( $orgs );

		try {
			$course_ids = Services::catalogue_repo()->course_ids( $scope, $org_id );
		} catch ( DomainError $e ) {
			return '<div ' . Markup::wrapper( 'org-progress', $block ) . '>' . Markup::notice( __( 'You have no organisation reports.', 'rooster-lms' ) ) . '</div>';
		}
		$course_posts = array() === $course_ids ? array() : Services::posts()->for_objects( ObjectType::COURSE, $course_ids, $lang );
		$names        = self::member_names( $scope, $org_id, $lang );
		$learners    = PortalData::learner_names( $org_id, self::LEARNER_SELECT, $scope );
		$form_number = (int) wp_unique_id();
		$view        = self::view( $scope, $org_id, $course_ids, $names, null === $learners, $learners, $attributes['perPage'], $form_number, '' );
		if ( null === $view ) {
			return '<div ' . Markup::wrapper( 'org-progress', $block ) . '>' . Markup::notice( __( 'You have no organisation reports.', 'rooster-lms' ) ) . '</div>';
		}
		$multi = count( $orgs ) > 1;
		$form  = self::filters( $orgs, $org_id, $course_ids, $course_posts, $names, $learners, $view );
		$html  = self::parts( $view, $form, current_user_can( 'rooster_lms_view_org_reports', $org_id ) );

		Interactivity::org_config();
		BlockRegistry::enqueue_view_module( 'org-progress' );
		$context = array(
			'orgId'    => $org_id,
			'busy'     => false,
			'error'    => '',
			'notice'   => '',
			'messages' => Interactivity::messages(),
			'query'    => $view['export'],
		);
		$wrapper = Markup::wrapper(
			'org-progress',
			$block,
			array(
				'data-org'            => $org_id,
				'data-wp-interactive' => Interactivity::ORG_STORE,
				'data-rl-live-host'   => 'org-progress',
				'data-rl-rest'        => DataTable::live_config(
					$view['table'],
					array(
						'per_page' => $attributes['perPage'],
						'org_id'   => $attributes['orgId'],
						'multi'    => $multi ? 1 : 0,
						'form'     => $form_number,
					)
				),
				'data-rl-token'       => $view['token'],
			)
		);
		return '<div ' . $wrapper . ' ' . wp_interactivity_data_wp_context( $context ) . '>' . $html . '</div>';
	}

	public static function live( array $attrs, int $org_id, string $token ): array {
		$attributes = self::attributes(
			array(
				'perPage' => $attrs['per_page'] ?? 25,
				'orgId'   => $attrs['org_id'] ?? 0,
			)
		);
		$asked      = Request::int( 'rl_org' );
		if ( $org_id <= 0 || ( $attributes['orgId'] > 0 && $attributes['orgId'] !== $org_id ) || ( $asked > 0 && $asked !== $org_id ) ) {
			return array(
				'html'   => '',
				'reload' => true,
			);
		}
		$scope = OrgScope::for_user( get_current_user_id() );
		try {
			$course_ids = Services::catalogue_repo()->course_ids( $scope, $org_id );
		} catch ( DomainError $e ) {
			return array(
				'html'   => '',
				'reload' => true,
			);
		}
		$known      = CountToken::read( $token, PortalProgressTable::ID, array( 'org' => $org_id ) );
		$user_links = isset( $known['counts']['l'] ) ? 1 === (int) $known['counts']['l'] : null === PortalData::learner_names( $org_id, self::LEARNER_SELECT, $scope );
		$view       = self::view( $scope, $org_id, $course_ids, null, $user_links, null, $attributes['perPage'], max( 0, (int) ( $attrs['form'] ?? 0 ) ), $token );
		if ( null === $view ) {
			return array(
				'html'   => '',
				'reload' => true,
			);
		}
		$form = self::live_filters( ! empty( $attrs['multi'] ), $org_id, $view );
		$host = '<div class="rooster-lms rooster-lms-org-progress" data-org="' . esc_attr( (string) $org_id ) . '" data-rl-live-host="org-progress" data-rl-token="' . esc_attr( $view['token'] ) . '"' . Markup::ui_attr( 'org-progress' ) . '>'
			. self::parts( $view, $form, false ) . '</div>';
		return array(
			'html'   => $host,
			'reload' => false,
		);
	}

	private static function view( OrgScope $scope, int $org_id, array $course_ids, ?array $names, bool $user_links, ?array $learners, int $per_page, int $form_number, string $token ): ?array {
		$lang         = Switcher::current();
		$courses      = array_values( array_intersect( Request::ints( 'rl_course' ), $course_ids ) );
		$asked        = Request::keys( 'rl_status' );
		$not_assigned = in_array( self::NOT_ASSIGNED, $asked, true ) && array() !== $courses;
		$former       = ! $not_assigned && in_array( self::FORMER, $asked, true );
		$statuses     = array();
		foreach ( $not_assigned || $former ? array() : ProgressStatus::cases() as $case ) {
			if ( in_array( $case->slug(), $asked, true ) ) {
				$statuses[] = $case;
			}
		}
		$status_keys = $not_assigned ? array( self::NOT_ASSIGNED ) : ( $former ? array( self::FORMER ) : array_map( static fn( ProgressStatus $s ): string => $s->slug(), $statuses ) );
		$search      = Request::search_term();
		$job_roles   = Request::ints( 'rl_job_role' );
		$unit_ids    = Request::ints( 'rl_unit' );
		$locations   = array() === $unit_ids ? Request::ints( 'rl_location' ) : array();
		if ( null !== $names ) {
			$listed    = static fn( int $id ): bool => isset( $names['units'][ $id ] );
			$job_roles = array_values( array_filter( $job_roles, static fn( int $id ): bool => isset( $names['job_roles'][ $id ] ) ) );
			$unit_ids  = array_values( array_filter( $unit_ids, $listed ) );
			$locations = array_values( array_filter( $locations, $listed ) );
		}
		$units   = array_values( array_unique( array_merge( $unit_ids, $locations ) ) );
		$staff   = array_values( array_intersect( StaffStatus::ALL, Request::keys( 'rl_staff' ) ) );
		$chosen  = array_values( array_filter( Request::ints( 'rl_user' ), static fn( int $id ): bool => $user_links || null === $learners || isset( $learners[ $id ] ) ) );
		$sizes   = self::sizes( $per_page );
		$size    = in_array( Request::int( 'rl_per_page' ), $sizes, true ) ? Request::int( 'rl_per_page' ) : $per_page;
		$filters = array(
			'course_ids'     => $courses,
			'statuses'       => $statuses,
			'not_assigned'   => $not_assigned,
			'former'         => $former,
			'user_ids'       => $chosen,
			'job_role_ids'   => $job_roles,
			'location_ids'   => $locations,
			'staff_statuses' => $staff,
			'unit_ids'       => $unit_ids,
			'lang'           => $lang,
		);
		$set  = array( $org_id );
		$sort = static function ( array $values ): array {
			sort( $values );
			return $values;
		};
		foreach ( array( $courses, $status_keys, $chosen, $job_roles, $locations, $staff, $unit_ids ) as $values ) {
			$set[] = $sort( $values );
		}
		$hash    = substr( hash( 'sha256', (string) wp_json_encode( array_merge( $set, array( $lang, $search ) ) ) ), 0, 16 );
		$context = array( 'org' => $org_id );
		$known   = CountToken::counts( $token, PortalProgressTable::ID, $context, $hash );
		$counts  = null;
		$total   = null;
		if ( null !== $known && isset( $known['n'], $known['a'], $known['ns'], $known['ip'], $known['c'] ) ) {
			$counts = new ReportCounts( (int) $known['a'], (int) $known['ns'], (int) $known['ip'], (int) $known['c'] );
			$total  = (int) $known['n'];
		}
		$table      = ( new PortalProgressTable( $org_id ) )->with_filters(
			$filters,
			$size,
			array(
				'job_roles' => $names['job_roles'] ?? array(),
				'locations' => $names['locations'] ?? array(),
			),
			'' !== $search,
			$user_links
		)->with_known( $counts, $total );
		$query      = $table->query_for( $search );
		$table_html = DataTable::render( $table, $query );
		$report     = $table->report();
		if ( null === $report ) {
			return null;
		}
		$unassigned = null;
		if ( array() !== $courses ) {
			$unassigned = null !== $counts && array_key_exists( 'u', $known ) && null !== $known['u'] ? (int) $known['u'] : Services::org_report()->not_assigned_count( $scope, $table->report_query( $query ) );
		}
		$token = CountToken::issue(
			PortalProgressTable::ID,
			$context,
			$hash,
			array(
				'n'  => $report->total,
				'a'  => $report->counts->assigned,
				'ns' => $report->counts->not_started,
				'ip' => $report->counts->in_progress,
				'c'  => $report->counts->completed,
				'u'  => $unassigned,
				'l'  => $user_links ? 1 : 0,
			)
		);
		$one   = static fn( array $values, $none ) => 1 === count( $values ) ? $values[0] : $none;
		return array(
			'org_id'       => $org_id,
			'course_ids'   => $courses,
			'status_keys'  => $status_keys,
			'search'       => $search,
			'job_role_ids' => $job_roles,
			'unit_ids'     => $units,
			'staff'        => $staff,
			'learners'     => $chosen,
			'user_links'   => $user_links,
			'sizes'        => $sizes,
			'size'         => $size,
			'table'        => $table,
			'query'        => $query,
			'table_html'   => $table_html,
			'report'       => $report,
			'unassigned'   => $unassigned,
			'form_id'      => 'rooster-lms-report-search-' . $form_number,
			'token'        => $token,
			'export'       => array(
				'course_id'      => $one( $courses, 0 ),
				'status'         => 1 === count( $statuses ) ? $statuses[0]->slug() : 'all',
				'not_assigned'   => $not_assigned,
				'user_id'        => $one( $chosen, 0 ),
				'search'         => $search,
				'orderby'        => $report->orderby,
				'order'          => $query->order,
				'job_role_id'    => $one( $job_roles, 0 ),
				'location_id'    => $one( $locations, 0 ),
				'staff_status'   => $one( $staff, '' ),
				'lang'           => $lang,
				'course_ids'     => $courses,
				'statuses'       => $not_assigned ? array() : $status_keys,
				'user_ids'       => $chosen,
				'job_role_ids'   => $job_roles,
				'location_ids'   => $locations,
				'staff_statuses' => $staff,
				'unit_ids'       => $unit_ids,
			),
		);
	}

	private static function parts( array $view, string $form, bool $export ): string {
		$report = $view['report'];
		$head = self::chips( $report->counts, $view['status_keys'], $view['unassigned'], array() !== $view['course_ids'] );
		if ( $report->course_sorts_only && '' !== Request::key( 'rl_orderby' ) && 'name' !== Request::key( 'rl_orderby' ) ) {
			$head .= Markup::notice( __( 'This organisation is large: choose a course to sort by status, progress or date. The list is sorted by name.', 'rooster-lms' ) );
		}
		$html  = $form;
		$html .= DataTable::live_part( 'org-progress:head', 'rooster-lms-report__head', $head, array( 'data-rl-report-query' => (string) wp_json_encode( $view['export'] ) ) );
		$html .= '<div class="rooster-lms-report__bar">' . self::search_form( $view['form_id'], $view['search'] );
		if ( $export ) {
			$html .= self::export();
		}
		$html .= '</div>';
		$html .= DataTable::live_part( 'org-progress:counts', 'rooster-lms-report__counts-slot', self::counts( $report->counts ) );
		$html .= $view['table_html'];
		$html .= DataTable::live_part( 'org-progress:pager', 'rooster-lms-report__pager-slot', '' !== $view['search'] ? self::search_pager( $view['form_id'], $view['query']->page, $report->pages ) : '' );
		return $html;
	}

	private static function sizes( int $own ): array {
		$sizes = array_values( array_unique( array_merge( array( $own ), self::SIZES ) ) );
		sort( $sizes );
		return $sizes;
	}

	private static function export(): string {
		return '<div class="rooster-lms-report__export">'
			. '<button type="button" class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" data-format="xlsx" data-wp-on--click="actions.exportReport" data-wp-bind--disabled="context.busy">' . esc_html__( 'Export to Excel', 'rooster-lms' ) . '</button> '
			. '<button type="button" class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" data-format="csv" data-wp-on--click="actions.exportReport" data-wp-bind--disabled="context.busy">' . esc_html__( 'Export to CSV', 'rooster-lms' ) . '</button>'
			. '<p class="rooster-lms-message rooster-lms-notice rooster-lms-notice--destructive" role="alert" data-wp-text="context.error"></p></div>';
	}

	private static function member_names( OrgScope $scope, int $org_id, string $lang ): array {
		$name_lang = PortalData::name_lang( $lang );
		$roles     = array();
		foreach ( Services::job_role_repo()->for_org( $org_id ) as $role ) {
			$roles[ $role->id ] = $role->name;
		}
		if ( '' !== $name_lang && array() !== $roles ) {
			$roles = Services::job_role_repo()->names( array_keys( $roles ), $name_lang ) + $roles;
		}
		$units  = UnitLabels::units( $org_id, $scope->unit_scope( $org_id, OrgScope::REPORT_MASK ) );
		$base   = array() === $units ? 0 : min( array_map( static fn( OrgUnit $u ): int => $u->depth, $units ) );
		$depths = array();
		foreach ( $units as $unit ) {
			$depths[ $unit->id ] = $unit->depth - $base;
		}
		$paths = array() === $units ? array() : Services::org_unit_repo()->path_labels( array_keys( $depths ), Strings::writes_stored( $lang ) ? '' : $lang );
		return array(
			'job_roles' => $roles,
			'locations' => $paths,
			'units'     => UnitLabels::options( $org_id, $units, $lang ),
			'depths'    => $depths,
		);
	}

	private static function orgs( OrgScope $scope, int $org_id ): array {
		$out = array();
		if ( $org_id > 0 ) {
			$org = Services::org_repo()->get( $org_id );
			$any = $scope->is_site_wide() || $scope->can_view_all_reports();
			if ( null !== $org && ( $org->is_active() || $any ) && $scope->can_view_reports( $org->id ) ) {
				$out[ $org->id ] = $org;
			}
			return $out;
		}
		$page = Services::org_repo()->page( $scope, new OrgListQuery( '', null, 1, 100, '', Switcher::current() ) );
		foreach ( $page['rows'] as $org ) {
			if ( ( 0 === $org_id || $org->id === $org_id ) && $scope->can_view_reports( $org->id ) ) {
				$out[ $org->id ] = $org;
			}
		}
		return $out;
	}

	private static function filters( array $orgs, int $org_id, array $course_ids, array $course_posts, array $names, ?array $learners, array $view ): string {
		$select = null !== $learners && array() !== $learners;
		$hidden = self::hidden_fields( count( $orgs ) > 1, $org_id, ! $select, $view['learners'] );
		$fields = '';
		if ( count( $orgs ) > 1 ) {
			$options = Services::org_repo()->names( array_map( static fn( $o ): int => $o->id, $orgs ), Switcher::current() );
			$fields .= self::select( 'rl_org', __( 'Organisation', 'rooster-lms' ), $options, (string) $org_id );
		}
		$courses = array( '' => __( 'All courses', 'rooster-lms' ) );
		foreach ( $course_ids as $id ) {
			$post_id = $course_posts[ $id ] ?? 0;
			/* translators: %d: course ID. */
			$courses[ $id ] = $post_id > 0 ? Services::posts()->title( $post_id ) : sprintf( __( 'Unavailable course #%d', 'rooster-lms' ), $id );
		}
		$fields .= self::multi_select( 'rl_course', __( 'Course', 'rooster-lms' ), $courses, $view['course_ids'] );
		$fields .= self::multi_select( 'rl_status', __( 'Status', 'rooster-lms' ), self::statuses( $view['course_ids'] ), $view['status_keys'], array( self::NOT_ASSIGNED ) );
		if ( $select ) {
			$fields .= self::multi_select( 'rl_user', __( 'Learner', 'rooster-lms' ), array( '' => __( 'All learners', 'rooster-lms' ) ) + $learners, $view['learners'] );
		}
		if ( array() !== $names['job_roles'] ) {
			$fields .= self::multi_select( 'rl_job_role', __( 'Job role', 'rooster-lms' ), array( '' => __( 'Any job role', 'rooster-lms' ) ) + $names['job_roles'], $view['job_role_ids'] );
		}
		if ( array() !== $names['units'] ) {
			$label   = UnitLabels::depth_count( $org_id ) > 1 ? __( 'Unit', 'rooster-lms' ) : UnitLabels::depth_label( $org_id, 1 );
			$fields .= self::multi_select( 'rl_unit', $label, array( '' => UnitLabels::units_phrase( $org_id, 'any' ) ) + $names['units'], $view['unit_ids'], array(), $names['depths'] );
		}
		$fields .= self::multi_select( 'rl_staff', __( 'Staff status', 'rooster-lms' ), self::staff_options(), $view['staff'] );
		$fields .= self::select( 'rl_per_page', __( 'Rows per page', 'rooster-lms' ), self::size_options( $view['sizes'] ), (string) $view['size'] );
		$clear   = DataTable::clear_button( Request::url( array(), self::CLEAR ), self::active( $view ), 'filters' );
		$action  = Request::url( array(), array_diff( self::ARGS, array( 'rl_org' ) ) );
		$fields .= '<div class="rooster-lms-report__apply">' . DataTable::nojs_submit( __( 'Filter', 'rooster-lms' ) ) . $clear . '</div>';
		$set     = 0;
		foreach ( array( 'course_ids', 'status_keys', 'learners', 'job_role_ids', 'unit_ids', 'staff' ) as $key ) {
			$set += array() !== $view[ $key ] ? 1 : 0;
		}
		return '<form class="rooster-lms-report__filters" method="get" action="' . esc_url( $action ) . '" data-rl-live-form="1">' . $hidden
			. ( \RoosterLMS\UI\FilterPanel::wanted() ? \RoosterLMS\UI\FilterPanel::html( $fields, $set, 'rl_org rl_per_page' ) : $fields ) . '</form>';
	}

	private static function hidden_fields( bool $multi, int $org_id, bool $user_hidden, array $learners ): string {
		$hidden = '';
		foreach ( Request::view_args() as $key => $value ) {
			if ( ! in_array( $key, self::ARGS, true ) ) {
				$hidden .= '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
			}
		}
		if ( ! $multi && Request::int( 'rl_org' ) > 0 ) {
			$hidden .= '<input type="hidden" name="rl_org" value="' . esc_attr( (string) $org_id ) . '">';
		}
		foreach ( array( 'rl_orderby', 'rl_order' ) as $key ) {
			if ( '' !== Request::key( $key ) ) {
				$hidden .= '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( Request::key( $key ) ) . '">';
			}
		}
		foreach ( $user_hidden ? $learners : array() as $learner ) {
			$hidden .= '<input type="hidden" name="rl_user[]" value="' . esc_attr( (string) $learner ) . '">';
		}
		return $hidden;
	}

	private static function live_filters( bool $multi, int $org_id, array $view ): string {
		$fields  = self::value_only( 'rl_course', $view['course_ids'] );
		$fields .= self::multi_select( 'rl_status', __( 'Status', 'rooster-lms' ), self::statuses( $view['course_ids'] ), $view['status_keys'], array( self::NOT_ASSIGNED ) );
		if ( ! $view['user_links'] ) {
			$fields .= self::value_only( 'rl_user', $view['learners'] );
		}
		$fields .= self::value_only( 'rl_job_role', $view['job_role_ids'] );
		$fields .= self::value_only( 'rl_unit', $view['unit_ids'] );
		$fields .= self::multi_select( 'rl_staff', __( 'Staff status', 'rooster-lms' ), self::staff_options(), $view['staff'] );
		$fields .= self::select( 'rl_per_page', __( 'Rows per page', 'rooster-lms' ), self::size_options( $view['sizes'] ), (string) $view['size'] );
		$clear   = DataTable::clear_button( Request::url( array(), self::CLEAR ), self::active( $view ), 'filters' );
		return '<form class="rooster-lms-report__filters" method="get" action="' . esc_url( Request::url( array(), array_diff( self::ARGS, array( 'rl_org' ) ) ) ) . '" data-rl-live-form="1">'
			. self::hidden_fields( $multi, $org_id, $view['user_links'], $view['learners'] ) . $fields
			. '<div class="rooster-lms-report__apply">' . $clear . '</div></form>';
	}

	private static function active( array $view ): bool {
		foreach ( array( 'course_ids', 'status_keys', 'learners', 'job_role_ids', 'unit_ids', 'staff' ) as $key ) {
			if ( array() !== $view[ $key ] ) {
				return true;
			}
		}
		return false;
	}

	private static function value_only( string $name, array $values ): string {
		return '<select name="' . esc_attr( $name ) . '[]" multiple="multiple" data-rl-value="' . esc_attr( implode( ',', array_map( 'intval', $values ) ) ) . '" hidden></select>';
	}

	private static function statuses( array $course_ids ): array {
		$statuses = array( '' => __( 'Any status', 'rooster-lms' ) );
		foreach ( ProgressStatus::cases() as $case ) {
			$statuses[ $case->slug() ] = $case->label();
		}
		if ( array() !== $course_ids ) {
			$statuses[ self::NOT_ASSIGNED ] = __( 'Not assigned', 'rooster-lms' );
		}
		$statuses[ self::FORMER ] = __( 'Former learners', 'rooster-lms' );
		return $statuses;
	}

	private static function staff_options(): array {
		$out = array( '' => __( 'Any staff status', 'rooster-lms' ) );
		foreach ( StaffStatus::ALL as $slug ) {
			$out[ $slug ] = StaffStatus::label( $slug );
		}
		return $out;
	}

	private static function size_options( array $sizes ): array {
		$out = array();
		foreach ( $sizes as $n ) {
			$out[ $n ] = Format::number( $n );
		}
		return $out;
	}

	private static function chips( ReportCounts $counts, array $statuses, ?int $unassigned, bool $course ): string {
		$chips = array(
			'not_started' => array( __( 'Not started', 'rooster-lms' ), $counts->not_started ),
			'in_progress' => array( __( 'In progress', 'rooster-lms' ), $counts->in_progress ),
			'completed'   => array( __( 'Completed', 'rooster-lms' ), $counts->completed ),
		);
		if ( $course && null !== $unassigned ) {
			$chips[ self::NOT_ASSIGNED ] = array( __( 'Not assigned', 'rooster-lms' ), $unassigned );
		}
		$html = '';
		foreach ( $chips as $slug => $chip ) {
			$on = in_array( $slug, $statuses, true );
			if ( $on ) {
				$next = array_diff( $statuses, array( $slug ) );
			} elseif ( self::NOT_ASSIGNED === $slug ) {
				$next = array( $slug );
			} else {
				$next = array_intersect( array_keys( $chips ), array_merge( array_diff( $statuses, array( self::NOT_ASSIGNED ) ), array( $slug ) ) );
			}
			$next  = array_values( $next );
			$url   = Request::url( array( 'rl_status' => 1 === count( $next ) ? $next[0] : $next ), array( 'rl_status', 'rl_page' ) );
			$html .= '<a class="rooster-lms-table__chip" role="button" href="' . esc_url( $url ) . '" aria-pressed="' . ( $on ? 'true' : 'false' ) . '" data-chip="' . esc_attr( $slug ) . '">' . esc_html( $chip[0] )
				. ' <span class="rooster-lms-badge rooster-lms-badge--sm">' . esc_html( Format::number( (int) $chip[1] ) ) . '</span></a>';
		}
		return '<p class="rooster-lms-table__chips rooster-lms-report__chips">' . $html . '</p>';
	}

	private static function search_form( string $form_id, string $search ): string {
		$input = $form_id . '-input';
		$html  = '<form id="' . esc_attr( $form_id ) . '" class="rooster-lms-report__search" method="post" action="' . esc_url( Request::url( array(), array( 'rl_page' ) ) ) . '" role="search">';
		$html .= wp_nonce_field( Request::SEARCH_ACTION, Request::SEARCH_NONCE, false, false );
		$html .= '<div class="rooster-lms-field"><label class="rooster-lms-field__label" for="' . esc_attr( $input ) . '">' . esc_html__( 'Search learners', 'rooster-lms' ) . '</label>'
			. '<span class="rooster-lms-input-group"><input class="rooster-lms-input" type="search" id="' . esc_attr( $input ) . '" name="rl_search" maxlength="100" value="' . esc_attr( $search ) . '" data-rl-search="post" autocomplete="off">'
			. DataTable::search_button( __( 'Search', 'rooster-lms' ) ) . '</span></div>';
		if ( '' !== $search ) {
			$html .= '<noscript><a class="rooster-lms-report__clear" href="' . esc_url( Request::url( array(), array( 'rl_page' ) ) ) . '">' . esc_html__( 'Clear search', 'rooster-lms' ) . '</a></noscript>';
		}
		return $html . '</form>';
	}

	private static function counts( ReportCounts $counts ): string {
		/* translators: %s: the number of course assignments the report covers. */
		$line = sprintf( esc_html__( 'Assigned: %s', 'rooster-lms' ), '<strong>' . esc_html( Format::number( (int) $counts->assigned ) ) . '</strong>' );
		return '<p class="rooster-lms-report__assigned" data-count="assigned">' . $line . '</p>';
	}

	private static function search_pager( string $form_id, int $current, int $pages ): string {
		if ( $pages <= 1 ) {
			return '';
		}
		$items = '';
		foreach ( Markup::page_numbers( $current, $pages ) as $n ) {
			if ( 0 === $n ) {
				$items .= '<li><span class="rooster-lms-pager__gap">&hellip;</span></li>';
			} elseif ( $n === $current ) {
				$items .= '<li><span aria-current="page">' . esc_html( Format::number( (int) $n ) ) . '</span></li>';
			} else {
				$items .= '<li><button type="submit" form="' . esc_attr( $form_id ) . '" name="rl_page" value="' . esc_attr( (string) $n ) . '">' . esc_html( Format::number( (int) $n ) ) . '</button></li>';
			}
		}
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::PAGER );
		return '<nav class="rooster-lms-pager" aria-label="' . esc_attr__( 'Pages', 'rooster-lms' ) . '"><ul>' . $items . '</ul></nav>';
	}

	private static function multi_select( string $name, string $label, array $options, array $chosen, array $exclusive = array(), array $depths = array() ): string {
		$chosen = array_map( 'strval', $chosen );
		$html   = '';
		foreach ( $options as $value => $text ) {
			$depth = (int) ( $depths[ $value ] ?? 0 );
			$value = (string) $value;
			$html .= '<option value="' . esc_attr( $value ) . '"' . selected( '' !== $value && in_array( $value, $chosen, true ), true, false )
				. ( in_array( $value, $exclusive, true ) ? ' data-rl-exclusive="1"' : '' ) . ( $depth > 0 ? ' data-depth="' . esc_attr( (string) $depth ) . '"' : '' ) . '>' . esc_html( $text ) . '</option>';
		}
		return '<label class="rooster-lms-field"><span class="rooster-lms-field__label">' . esc_html( $label ) . '</span> <select class="rooster-lms-select" name="' . esc_attr( $name ) . '[]" multiple="multiple" data-rl-summary="1">' . $html . '</select></label> ';
	}

	private static function select( string $name, string $label, array $options, string $selected ): string {
		$html = '';
		foreach ( $options as $value => $text ) {
			$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value, $selected, false ) . '>' . esc_html( $text ) . '</option>';
		}
		return '<label class="rooster-lms-field"><span class="rooster-lms-field__label">' . esc_html( $label ) . '</span> <select class="rooster-lms-select" name="' . esc_attr( $name ) . '">' . $html . '</select></label> ';
	}
}
