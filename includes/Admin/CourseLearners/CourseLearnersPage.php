<?php

namespace RoosterLMS\Admin\CourseLearners;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\Notices;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RunView;
use RoosterLMS\Admin\Tables\CourseLearnersTable;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\CourseBuilder\Access;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolRequests;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Reports\Export\ExportFormat;
use RoosterLMS\Spreadsheet\CsvReader;
use RoosterLMS\Spreadsheet\XlsxReader;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Tabs;
use RoosterLMS\UI\Admin\Upload;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\TableViews;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class CourseLearnersPage {

	public const SLUG = 'rooster-lms-course-learners';

	public const PAGE = 'course_learners';

	public const VIEW_ARG = 'view';

	public const REQUESTS_VIEW = 'requests';

	public const ADD    = 'rooster_lms_course_learners_add';
	public const REMOVE = 'rooster_lms_course_learners_remove';
	public const BULK   = 'rooster_lms_course_learners_bulk';
	public const IMPORT = 'rooster_lms_course_learners_import';
	public const EXPORT = 'rooster_lms_course_learners_export';
	public const PICK   = 'rooster_lms_course_learners_pick';
	public const DECIDE = 'rooster_lms_course_learners_decide';

	public const ACTIONS = array(
		self::ADD    => 'add',
		self::REMOVE => 'remove',
		self::BULK   => 'bulk',
		self::IMPORT => 'import',
		self::EXPORT => 'export',
		self::PICK   => 'pick',
		self::DECIDE => 'decide',
	);

	public const HANDLE = 'rooster-lms-course-learners';

	private const BATCH = 200;

	private const MAX_FILE = 2097152;

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'admin_menu', array( $this, 'menu' ), 30 );
		foreach ( self::ACTIONS as $action => $method ) {
			add_action( 'admin_post_' . $action, array( $this, $method ) );
		}
		LearnerActions::register();
		add_filter( 'parent_file', array( self::class, 'parent_file' ) );
		add_filter( 'submenu_file', array( self::class, 'submenu_file' ), 20 );
	}

	public function menu(): void {
		add_submenu_page( '', __( 'Learners', 'rooster-lms' ), __( 'Learners', 'rooster-lms' ), 'read', self::SLUG, \RoosterLMS\UI\Admin\Page::screen( array( $this, 'render' ) ) );
	}

	public static function parent_file( $file ) {
		return self::is_current() ? AdminModule::PARENT : $file;
	}

	public static function submenu_file( $file ) {
		return self::is_current() ? AdminModule::PARENT : $file;
	}

	public static function is_current(): bool {
		return is_admin() && self::SLUG === (string) ( $GLOBALS['plugin_page'] ?? '' );
	}

	public static function url( int $course_id, array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, array( 'course' => $course_id ) + $args );
	}

	public static function can_view( int $course_id, int $user_id ): bool {
		if ( $user_id <= 0 || $course_id <= 0 ) {
			return false;
		}
		if ( self::user_can( $user_id, AdminModule::REPORT_CAP ) ) {
			return null !== Services::course_repo()->get( $course_id );
		}
		return Access::OK === Access::check( $course_id, $user_id );
	}

	public static function can_manage( int $user_id ): bool {
		return self::user_can( $user_id, AdminModule::ORGS_CAP );
	}

	private static function user_can( int $user_id, string $cap ): bool {
		return get_current_user_id() === $user_id ? current_user_can( $cap ) : user_can( $user_id, $cap ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- AdminModule's capability constants.
	}

	public static function tabs(): array {
		return array(
			'learners'   => __( 'Learners', 'rooster-lms' ),
			'statistics' => __( 'Statistics', 'rooster-lms' ),
			'grades'     => __( 'Grades', 'rooster-lms' ),
		);
	}

	public static function title( int $course_id ): string {
		$titles = Services::posts()->titles( ObjectType::COURSE, array( $course_id ), Switcher::current() );
		return trim( wp_strip_all_tags( (string) ( $titles[ $course_id ]['title'] ?? '' ) ) );
	}

	public static function export_url( int $course_id, string $format, bool $former = false ): string {
		$args = array( 'format' => 'csv' === $format ? 'csv' : 'xlsx' );
		if ( $former ) {
			$args[ self::VIEW_ARG ] = 'former';
		}
		foreach ( array( 'status', 'org' ) as $key ) {
			if ( array() !== self::chosen( $key ) ) {
				$args[ $key ] = implode( ',', self::chosen( $key ) );
			}
		}
		if ( '' !== Request::search() ) {
			$args['s'] = Request::search();
		}
		return \RoosterLMS\Admin\View::url( \RoosterLMS\Admin\RowActions::url( self::EXPORT, $course_id, $args ) );
	}

	private static function chosen( string $key ): array {
		$list = Request::keys( $key );
		if ( array() !== $list ) {
			return $list;
		}
		$out = array();
		foreach ( explode( ',', Request::text( $key, 2000 ) ) as $one ) {
			$one = sanitize_key( $one );
			if ( '' !== $one && ! in_array( $one, $out, true ) ) {
				$out[] = $one;
			}
		}
		return $out;
	}

	public function render(): void {
		$course_id = Request::int( 'course' );
		if ( $course_id <= 0 ) {
			self::enqueue();
			echo wp_kses( self::choose_html(), Kses::admin() );
			return;
		}
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course || ! self::can_view( $course_id, get_current_user_id() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see the learners of this course.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		self::enqueue();
		self::page( $course_id );
	}

	public static function choose_html(): string {
		return Page::open_html(
			self::PAGE,
			array(
				'pin'   => false,
				'class' => 'rooster-lms-course-learners',
			)
		) . Card::open_html( self::PAGE, 'choose', array( 'pin' => false ) )
			. Card::empty_state_html(
				__( 'Choose a course', 'rooster-lms' ),
				__( 'Open a course\'s learners, statistics and grades from its row in the Courses list, or from the Designer.', 'rooster-lms' ),
				Ui::button(
					__( 'Courses', 'rooster-lms' ),
					'outline',
					array(
						'href' => \RoosterLMS\Admin\Courses\CoursesPage::url(),
						'size' => 'sm',
					)
				)
			) . Card::close_html() . Page::close_html();
	}

	public static function enqueue(): void {
		self::enqueue_styles();
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/admin/course-learners.js', ROOSTER_LMS_FILE ), array(), ROOSTER_LMS_VERSION, array( 'in_footer' => true ) );
	}

	public static function enqueue_styles(): void {
		\RoosterLMS\UI\Assets::enqueue_admin();
		if ( 'grades' === Request::key( 'tab' ) ) {
			\RoosterLMS\Admin\MA\Screen::enqueue();
		}
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/admin/course-learners.css', ROOSTER_LMS_FILE ), array( \RoosterLMS\UI\Assets::ADMIN_STYLE, \RoosterLMS\UI\Assets::KINDS, \RoosterLMS\UI\Assets::CHARTS ), ROOSTER_LMS_VERSION );
	}

	public static function html( int $course_id ): string {
		return \RoosterLMS\UI\Output::capture(
			static function () use ( $course_id ): void {
				self::page( $course_id );
			}
		);
	}

	private static function page( int $course_id ): void {
		list( $opts, $body ) = self::parts( $course_id );
		Page::open( self::PAGE, $opts );
		echo wp_kses( $body, Kses::admin() );
		Page::close();
	}

	private static function parts( int $course_id ): array {
		$title   = self::title( $course_id );
		$title   = '' !== $title ? $title : sprintf( /* translators: %d: course ID. */ __( 'Course #%d', 'rooster-lms' ), $course_id );
		$tab     = Tabs::current( self::tabs(), array( 'default' => 'learners' ) );
		$learner = 'learners' === $tab ? Request::int( 'learner' ) : 0;
		$user    = get_current_user_id();
		$manage  = self::can_manage( $user );
		$actions = '';
		if ( $learner > 0 ) {
			$actions .= Ui::button(
				__( 'All learners', 'rooster-lms' ),
				'outline',
				array(
					'href' => self::url( $course_id ),
					'size' => 'sm',
				)
			);
		} elseif ( 'learners' === $tab && $manage ) {
			$actions .= Ui::button(
				__( 'Add learners', 'rooster-lms' ),
				'primary',
				array(
					'href'            => self::url( $course_id, array( 'panel' => 'add' ) ),
					'size'            => 'sm',
					'data-rl-cl-open' => 'rooster-lms-cl-add',
				)
			) . ' ' . Ui::button(
				__( 'Import CSV', 'rooster-lms' ),
				'outline',
				array(
					'href'            => self::url( $course_id, array( 'panel' => 'import' ) ),
					'size'            => 'sm',
					'data-rl-cl-open' => 'rooster-lms-cl-import',
				)
			);
		}
		if ( Access::OK === Access::check( $course_id, $user ) ) {
			$actions .= ' ' . Ui::button(
				__( 'Edit the course', 'rooster-lms' ),
				'ghost',
				array(
					'href' => \RoosterLMS\Admin\Courses\CoursesTree::builder_url( $course_id ),
					'size' => 'sm',
				)
			);
		}
		$record = match ( $tab ) {
			/* translators: %s: course title. */
			'statistics' => sprintf( __( 'Statistics of “%s”', 'rooster-lms' ), $title ),
			/* translators: %s: course title. */
			'grades' => sprintf( __( 'Grades of “%s”', 'rooster-lms' ), $title ),
			/* translators: %s: course title. */
			default => sprintf( __( 'Learners of “%s”', 'rooster-lms' ), $title ),
		};
		$opts   = array(
			'record'  => $record,
			'desc'    => '',
			'pin'     => false,
			'actions' => $actions,
			'class'   => 'rooster-lms-course-learners',
			'board'   => ! in_array( Request::key( 'panel' ), array( 'add', 'import', 'decide' ), true ),
		);
		$key    = Request::notice();
		$html   = '' !== $key ? Notices::html( $key, Request::notice_counts() ) . Notices::detail_html( $key ) : '';
		if ( count( self::tabs() ) > 1 ) {
			$html .= Tabs::strip_html(
				self::PAGE,
				self::tabs(),
				$tab,
				array(
					/* translators: %s: course title. */
					'label'     => sprintf( __( 'Sections of “%s”', 'rooster-lms' ), $title ),
					'base_args' => array( 'course' => $course_id ),
					'pin'       => false,
				)
			);
		}
		if ( $learner > 0 ) {
			return array( $opts, $html . self::learner_html( $course_id, $learner ) );
		}
		if ( 'statistics' === $tab ) {
			return array( $opts, $html . self::statistics_html( $course_id ) );
		}
		if ( 'grades' === $tab ) {
			$grid = ( new \RoosterLMS\Admin\MA\Tables\GradebookTable() )->with_context(
				array(
					'course' => $course_id,
					'host'   => 1,
				)
			);
			return array( $opts, $html . \RoosterLMS\Admin\MA\GradebookPage::grid_html( $grid, self::PAGE, 'grades' ) );
		}
		return array( $opts, $html . self::learners_html( $course_id, $manage ) );
	}

	private static function statistics_html( int $course_id ): string {
		$period  = CourseStats::period( Request::key( 'period' ), Request::key( 'from' ), Request::key( 'to' ) );
		$figures = CourseStats::tiles( $course_id, $period['start'], $period['end'] );
		$options = '';
		foreach ( CourseStats::periods() as $key => $label ) {
			$options .= '<option value="' . esc_attr( $key ) . '"' . selected( $key, $period['period'], false ) . '>' . esc_html( $label ) . '</option>';
		}
		$window = $period['window'];
		$kit    = Ui::kit_markup();
		$field  = static fn( string $label, string $id, string $control ): string => $kit
			? Ui::filter_start( $label, $id ) . $control . Ui::filter_end()
			: '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>' . $control . '</p>';
		$show   = Ui::button( __( 'Show', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) );
		$form   = '<form method="get" action="' . esc_url( admin_url( AdminModule::PARENT ) ) . '" class="' . ( $kit ? 'rooster-admin-filters' : 'rooster-lms-course-learners__period' ) . '">'
			. AdminPost::hidden_get( self::SLUG ) . '<input type="hidden" name="course" value="' . esc_attr( (string) $course_id ) . '" /><input type="hidden" name="tab" value="statistics" />'
			. $field( __( 'Period', 'rooster-lms' ), 'rooster-lms-cl-period', '<select id="rooster-lms-cl-period" name="period" class="' . esc_attr( Ui::select_class() ) . '">' . $options . '</select>' )
			. $field( __( 'From', 'rooster-lms' ), 'rooster-lms-cl-from', '<input type="date" id="rooster-lms-cl-from" name="from" class="' . esc_attr( Ui::input_class() ) . '" value="' . esc_attr( 'custom' === $period['period'] && null !== $window ? $window->from : '' ) . '" />' )
			. $field( __( 'To', 'rooster-lms' ), 'rooster-lms-cl-to', '<input type="date" id="rooster-lms-cl-to" name="to" class="' . esc_attr( Ui::input_class() ) . '" value="' . esc_attr( 'custom' === $period['period'] && null !== $window ? $window->to : '' ) . '" />' )
			. ( $kit ? Ui::filter_actions( $show ) : '<p class="rooster-lms-field">' . $show . '</p>' ) . '</form>';
		$html   = Card::open_html( self::PAGE, 'period' ) . $form . Card::close_html();
		$tiles  = '';
		foreach ( CourseStats::tile_list( $course_id, $figures, $period ) as $tile ) {
			$tiles .= Ui::stat( (string) $tile['value'], (string) $tile['label'], (string) $tile['key'], (string) $tile['hint'] );
		}
		$actions = '';
		if ( defined( 'ROOSTER_LMS_PRO_VERSION' ) && current_user_can( 'rooster_lms_pro_view_engagement' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster LMS Pro's capability.
			$actions = Ui::button(
				__( 'Engagement by lesson', 'rooster-lms' ),
				'outline',
				array(
					'href' => AdminModule::page_url(
						'rooster-lms-pro-engagement',
						array(
							'view'   => 'course',
							'course' => $course_id,
						)
					),
					'size' => 'sm',
				)
			);
		}
		$html  .= Card::open_html( self::PAGE, 'figures', array( 'actions' => $actions ) ) . '<div class="' . ( Ui::kit_markup() ? 'rooster-admin-stats' : 'rooster-lms-stats rooster-lms-course-learners__tiles' ) . '">' . $tiles . '</div>' . Card::close_html();
		$chart  = CourseStats::chart_window( $period, $figures['first_at'] );
		$series = CourseStats::series( $course_id, $chart );
		$titles = match ( $series['bucket'] ) {
			'day' => array( __( 'Enrolments per day', 'rooster-lms' ), __( 'Completions per day', 'rooster-lms' ) ),
			'week' => array( __( 'Enrolments per week', 'rooster-lms' ), __( 'Completions per week', 'rooster-lms' ) ),
			default => array( __( 'Enrolments per month', 'rooster-lms' ), __( 'Completions per month', 'rooster-lms' ) ),
		};
		$html  .= Card::open_html( self::PAGE, 'charts' )
			/* translators: 1: first day, 2: last day. */
			. Card::desc_html( sprintf( __( 'From %1$s to %2$s.', 'rooster-lms' ), Format::date( $chart->start_utc() ), Format::date( gmdate( 'Y-m-d H:i:s', (int) strtotime( $chart->end_utc() . ' UTC' ) - 1 ) ) ) )
			. '<div class="rooster-lms-course-learners__charts">'
			. \RoosterLMS\Account\Charts::bars( $titles[0], $series['labels'], $series['enrolments'], 1 )
			. \RoosterLMS\Account\Charts::bars( $titles[1], $series['labels'], $series['completions'], 3 )
			. '</div>' . Card::close_html();
		return $html;
	}

	private static function learners_html( int $course_id, bool $manage ): string {
		$html   = '';
		$run_id = Request::int( 'run' );
		$run    = $run_id > 0 ? Services::runs()->get( $run_id ) : null;
		if ( $run instanceof Run && 'bulk_enrol' === $run->kind && $run->actor_id === get_current_user_id() ) {
			$html .= Card::open_html( self::PAGE, 'run', array( 'pin' => false ) ) . RunView::html( $run, self::SLUG, array( 'course' => $course_id ) ) . Card::close_html();
		}
		$sum    = Learners::summary( $course_id );
		$html  .= Card::open_html( self::PAGE, 'summary' )
			. '<div class="' . ( Ui::kit_markup() ? 'rooster-admin-stats' : 'rooster-lms-stats rooster-lms-course-learners__tiles' ) . '">'
			. Ui::stat( Format::number( $sum['learners'] ), __( 'Learners', 'rooster-lms' ), 'learners' )
			. Ui::stat( Format::number( $sum['completed'] ), __( 'Completed', 'rooster-lms' ), 'completed' )
			. Ui::stat( Format::number( $sum['in_progress'] ), __( 'In progress', 'rooster-lms' ), 'in_progress' )
			. Ui::stat( Format::number( $sum['not_started'] ), __( 'Not started', 'rooster-lms' ), 'not_started' )
			. Ui::stat( Format::number( $sum['certificates'] ), __( 'Certificates', 'rooster-lms' ), 'certificates' )
			. '</div>' . Card::close_html();

		$view  = Request::key( self::VIEW_ARG );
		$items = array(
			'current' => array(
				'label' => __( 'Learners', 'rooster-lms' ),
				'count' => $sum['learners'],
			),
			'former'  => array(
				'label' => __( 'Former learners', 'rooster-lms' ),
				'count' => $sum['former'],
			),
		);
		$used    = EnrolRequests::used();
		$pending = $used ? EnrolRequests::pending_count( $course_id ) : 0;
		$asks    = $pending > 0 || \RoosterLMS\Content\EnrolPolicy::APPROVAL === Services::course_repo()->get( $course_id )?->enrol_policy
			|| ( $used && null !== \RoosterLMS\Data\Db::value( 'SELECT 1 FROM %i WHERE course_id = %d LIMIT 1', EnrolRequests::table(), $course_id ) );
		if ( $asks ) {
			$items[ self::REQUESTS_VIEW ] = array(
				'label' => __( 'Requests', 'rooster-lms' ),
				'count' => $pending,
			);
		}
		$current = isset( $items[ $view ] ) ? $view : 'current';
		$views   = new TableViews( self::VIEW_ARG, $items, $current, self::url( $course_id ), __( 'Learners shown', 'rooster-lms' ) );
		if ( self::REQUESTS_VIEW === $current ) {
			$table = ( new \RoosterLMS\Admin\Tables\EnrolRequestsTable() )->with_context( array( 'course' => $course_id ) )->with_views( $views );
		} else {
			$table = ( new CourseLearnersTable() )->with_context(
				array(
					'course' => $course_id,
					'former' => 'former' === $current ? 1 : 0,
				)
			)->with_views( $views );
		}
		$html .= Card::open_html( self::PAGE, 'list', array( 'flush' => true ) ) . DataTable::render( $table ) . Card::close_html();
		$panel = Request::key( 'panel' );
		if ( $manage ) {
			$html .= self::add_dialog( $course_id, 'add' === $panel ) . self::import_dialog( $course_id, 'import' === $panel );
		}
		if ( self::REQUESTS_VIEW === $current && 'decide' === $panel ) {
			$html .= self::decide_dialog( $course_id, Request::key( 'op' ), Request::ints( 'ids' ) );
		}
		return $html;
	}

	private static function learner_html( int $course_id, int $user_id ): string {
		$user = get_userdata( $user_id );
		/* translators: %d: user ID. */
		$name    = $user instanceof \WP_User ? (string) $user->display_name : sprintf( __( 'Deleted user #%d', 'rooster-lms' ), $user_id );
		$actions = '';
		if ( defined( 'ROOSTER_LMS_PRO_VERSION' ) && current_user_can( 'rooster_lms_pro_view_engagement' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster LMS Pro's capability.
			$actions = Ui::button(
				__( 'Engagement', 'rooster-lms' ),
				'outline',
				array(
					'href' => AdminModule::page_url(
						'rooster-lms-pro-engagement',
						array(
							'view'    => 'learners',
							'course'  => $course_id,
							'learner' => $user_id,
						)
					),
					'size' => 'sm',
				)
			);
		}
		$view = LearnerProgress::view( $course_id, $user_id );
		return Card::open_html(
			self::PAGE,
			'learner',
			array(
				/* translators: %s: learner name. */
				'title'   => sprintf( __( 'Progress of %s', 'rooster-lms' ), $name ),
				'actions' => $actions . $view['menu'],
				'pin'     => false,
			)
		) . $view['body'] . Card::close_html();
	}

	private static function add_dialog( int $course_id, bool $open ): string {
		$url  = add_query_arg(
			array(
				'search'   => '{q}',
				'per_page' => 20,
				'context'  => 'edit',
				'_fields'  => 'id,name,email',
			),
			rest_url( 'wp/v2/users' )
		);
		$select = '<select id="rooster-lms-cl-users" name="users[]" multiple class="rooster-lms-multiselect" aria-describedby="rooster-lms-cl-users-help"'
			. ' data-placeholder="' . esc_attr__( 'Search users by name or e-mail…', 'rooster-lms' ) . '"'
			. Ui::search_attr( $url, array( 'meta' => 'email' ) ) . '></select>';
		/* translators: %s: the most learners one request may add. */
		$help = sprintf( __( 'Each person gets the course at site level, as Bulk enrol gives it; people already enrolled are left as they are. Up to %s at a time.', 'rooster-lms' ), Format::number( Learners::MAX_ADD ) );
		$kit  = Ui::kit_field(
			__( 'Learners', 'rooster-lms' ),
			$select,
			array(
				'for'  => 'rooster-lms-cl-users',
				'help' => $help,
			)
		);
		$body = null !== $kit ? Ui::kit_fields( $kit ) : '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-cl-users">' . esc_html__( 'Learners', 'rooster-lms' ) . '</label>' . $select . '</p>'
			. '<p class="rooster-lms-field__help" id="rooster-lms-cl-users-help">' . esc_html( $help ) . '</p>';
		return self::dialog( 'rooster-lms-cl-add', __( 'Add learners', 'rooster-lms' ), AdminPost::fields( self::ADD, $course_id ), $body, __( 'Add to the course', 'rooster-lms' ), $open );
	}

	private static function import_dialog( int $course_id, bool $open ): string {
		$upload = array(
			'id'       => 'rooster-lms-cl-file',
			'accept'   => '.csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'types'    => __( 'CSV or Excel', 'rooster-lms' ),
			'max'      => self::MAX_FILE,
			'required' => true,
		);
		/* translators: %s: the most rows a list may hold. */
		$help = sprintf( __( 'One learner per row, in the first column: their e-mail address, login or user ID (a header row is fine). Up to %s rows; the accounts must exist. The enrolment runs in the background, as Bulk enrol does, and its progress shows here.', 'rooster-lms' ), Format::number( Learners::MAX_IMPORT ) );
		$kit  = Ui::kit_field(
			__( 'List of learners', 'rooster-lms' ),
			Upload::field_html( 'file', $upload + array( 'describedby' => 'rooster-lms-cl-file-help' ) ),
			array(
				'for'  => 'rooster-lms-cl-file',
				'help' => $help,
			)
		);
		$body = null !== $kit ? Ui::kit_fields( $kit ) : Upload::field_html( 'file', $upload + array( 'label' => __( 'List of learners', 'rooster-lms' ) ) )
			. '<p class="rooster-lms-field__help">' . esc_html( $help ) . '</p>';
		return self::dialog( 'rooster-lms-cl-import', __( 'Import learners', 'rooster-lms' ), AdminPost::fields( self::IMPORT, $course_id ), $body, __( 'Import and enrol', 'rooster-lms' ), $open, true );
	}

	public static function decide_url( int $course_id, string $op, array $ids ): string {
		return self::url(
			$course_id,
			array(
				self::VIEW_ARG => self::REQUESTS_VIEW,
				'panel'        => 'decide',
				'op'           => \RoosterLMS\Admin\Tables\EnrolRequestsTable::REJECT === $op ? \RoosterLMS\Admin\Tables\EnrolRequestsTable::REJECT : \RoosterLMS\Admin\Tables\EnrolRequestsTable::APPROVE,
				'ids'          => implode( ',', array_map( 'intval', $ids ) ),
			)
		);
	}

	private static function decidable( int $course_id, array $ids ): array {
		$user = get_current_user_id();
		return array_filter(
			EnrolRequests::get_many( array_slice( $ids, 0, EnrolRequests::MAX ) ),
			static fn( array $row ): bool => (int) $row['course_id'] === $course_id && \RoosterLMS\Enrolment\RequestStatus::PENDING->value === (int) $row['status'] && EnrolRequests::can_decide( $user, $row )
		);
	}

	private static function decide_dialog( int $course_id, string $op, array $ids ): string {
		$rows = self::decidable( $course_id, $ids );
		if ( array() === $rows ) {
			return Ui::notice( __( 'None of the chosen requests is waiting any more, or you may not decide them.', 'rooster-lms' ), 'warning' );
		}
		$approve = \RoosterLMS\Admin\Tables\EnrolRequestsTable::REJECT !== $op;
		$n       = count( $rows );
		$title   = $approve
			/* translators: %s: number of requests. */
			? sprintf( _n( 'Approve %s request', 'Approve %s requests', $n, 'rooster-lms' ), Format::number( $n ) )
			/* translators: %s: number of requests. */
			: sprintf( _n( 'Reject %s request', 'Reject %s requests', $n, 'rooster-lms' ), Format::number( $n ) );
		cache_users( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) );
		$list = '';
		foreach ( $rows as $row ) {
			$user = get_userdata( (int) $row['user_id'] );
			/* translators: %d: user ID. */
			$name  = $user instanceof \WP_User ? (string) $user->display_name : sprintf( __( 'Deleted user #%d', 'rooster-lms' ), (int) $row['user_id'] );
			$list .= '<li><strong>' . esc_html( $name ) . '</strong>' . ( '' !== (string) $row['note'] ? ': ' . esc_html( wp_html_excerpt( (string) $row['note'], 200, '…' ) ) : '' ) . '</li>';
		}
		$help  = $approve
			? __( 'Each learner is enrolled in the course and gets an e-mail with your note.', 'rooster-lms' )
			: __( 'Each learner gets an e-mail saying the request could not be accepted, with your note; they may ask again.', 'rooster-lms' );
		$field = '<textarea id="rooster-lms-cl-decision-note" name="note" rows="3" maxlength="' . esc_attr( (string) EnrolRequests::NOTE_MAX ) . '" class="' . esc_attr( Ui::input_class() ) . '" aria-describedby="rooster-lms-cl-decision-note-help"></textarea>';
		$kit   = Ui::kit_field(
			__( 'Note to the learners (optional)', 'rooster-lms' ),
			$field,
			array(
				'for'  => 'rooster-lms-cl-decision-note',
				'help' => $help,
			)
		);
		$full  = $approve ? implode( '', array_map( static fn( string $text ): string => Ui::notice( $text, 'warning' ), EnrolRequests::capacity_warnings( $rows ) ) ) : '';
		$body  = $full . '<ul class="rooster-lms-course-learners__decide-list">' . $list . '</ul>'
			. ( null !== $kit ? Ui::kit_fields( $kit ) : '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-cl-decision-note">' . esc_html__( 'Note to the learners (optional)', 'rooster-lms' ) . '</label>' . $field . '</p><p class="rooster-lms-field__help" id="rooster-lms-cl-decision-note-help">' . esc_html( $help ) . '</p>' );
		$extra = array(
			'op'  => $approve ? \RoosterLMS\Admin\Tables\EnrolRequestsTable::APPROVE : \RoosterLMS\Admin\Tables\EnrolRequestsTable::REJECT,
			'ids' => implode( ',', array_keys( $rows ) ),
		);
		return self::dialog( 'rooster-lms-cl-decide', $title, AdminPost::fields( self::DECIDE, $course_id, $extra ), $body, $title, true );
	}

	private static function dialog( string $id, string $title, string $fields, string $body, string $submit, bool $open, bool $multipart = false ): string {
		if ( Ui::kit_markup() ) {
			return \Rooster\Admin\Ui::dialog(
				$id,
				$title,
				$fields . $body,
				array(
					'confirm'      => $submit,
					'form'         => array(
						'action' => admin_url( 'admin-post.php' ),
						'method' => 'post',
					),
					'class'        => 'rooster-lms-course-learners__dialog',
					'dialog_attrs' => array( 'open' => $open ),
					'cancel_attrs' => array( 'data-rl-cl-close' => '1' ),
					'attrs'        => $multipart ? array( 'formenctype' => 'multipart/form-data' ) : array(),
				)
			);
		}
		return '<dialog class="rooster-lms rooster-lms-dialog rooster-lms-course-learners__dialog" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id . '-title' ) . '"' . ( $open ? ' open' : '' ) . '>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $multipart ? ' enctype="multipart/form-data"' : '' ) . '>' . $fields
			. '<div class="rooster-lms-dialog__header"><h2 id="' . esc_attr( $id . '-title' ) . '">' . esc_html( $title ) . '</h2></div>'
			. '<div class="rooster-lms-dialog__body">' . $body . '</div>'
			. '<div class="rooster-lms-dialog__footer">'
			. Ui::button(
				__( 'Cancel', 'rooster-lms' ),
				'outline',
				array(
					'type'             => 'button',
					'data-rl-cl-close' => '1',
				)
			)
			. Ui::button( $submit, 'primary', array( 'type' => 'submit' ) )
			. '</div></form></dialog>';
	}

	private static function require_course( int $course_id ): int {
		if ( $course_id <= 0 || null === Services::course_repo()->get( $course_id ) ) {
			wp_die( esc_html__( 'That course does not exist.', 'rooster-lms' ), '', array( 'response' => 404 ) );
		}
		return $course_id;
	}

	public function add(): void {
		$course = self::require_course( AdminPost::verify( self::ADD, AdminModule::ORGS_CAP ) );
		$users  = Request::posted_ints( 'users' );
		$counts = Learners::add( $course, $users, AdminPost::actor() );
		AdminPost::redirect( self::url( $course ), 'cs_learners_added', $counts );
	}

	public function remove(): void {
		$user   = AdminPost::verify( self::REMOVE, AdminModule::ORGS_CAP );
		$course = self::require_course( Request::posted_int( 'course' ) );
		$done   = 0;
		$failed = 0;
		try {
			$done = Learners::remove( $course, $user, AdminPost::actor() ) > 0 ? 1 : 0;
		} catch ( DomainError | \RoosterLMS\Data\DbError $e ) {
			unset( $e );
			$failed = 1;
		}
		AdminPost::redirect( AdminPost::back( self::url( $course ) ), 'cs_learners_removed', array( $done, 0, $failed ) );
	}

	public function bulk(): void {
		$read   = Bulk::read( self::BULK, AdminModule::ORGS_CAP );
		$course = self::require_course( Request::posted_int( 'course' ) );
		$done   = 0;
		$failed = 0;
		if ( CourseLearnersTable::REMOVE === $read['op'] ) {
			foreach ( $read['ids'] as $user ) {
				try {
					$done += Learners::remove( $course, $user, AdminPost::actor() ) > 0 ? 1 : 0;
				} catch ( DomainError | \RoosterLMS\Data\DbError $e ) {
					unset( $e );
					++$failed;
				}
			}
		}
		AdminPost::redirect( AdminPost::back( self::url( $course ) ), 'cs_learners_removed', array( $done, 0, $failed ) );
	}

	public function pick(): void {
		$read   = Bulk::read( self::PICK, 'read', EnrolRequests::MAX );
		$course = self::require_course( Request::posted_int( 'course' ) );
		if ( ! self::can_view( $course, get_current_user_id() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$op = \RoosterLMS\Admin\Tables\EnrolRequestsTable::REJECT === $read['op'] ? \RoosterLMS\Admin\Tables\EnrolRequestsTable::REJECT : \RoosterLMS\Admin\Tables\EnrolRequestsTable::APPROVE;
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( self::decide_url( $course, $op, $read['ids'] ) ) );
		exit;
	}

	public function decide(): void {
		$course = self::require_course( AdminPost::verify( self::DECIDE, 'read' ) );
		$op     = Request::posted_key( 'op' );
		$ids    = Request::posted_id_list( 'ids' );
		$rows   = self::decidable( $course, $ids );
		$to     = \RoosterLMS\Admin\Tables\EnrolRequestsTable::REJECT === $op ? \RoosterLMS\Enrolment\RequestStatus::REJECTED : \RoosterLMS\Enrolment\RequestStatus::APPROVED;
		$note   = Request::posted_textarea( 'note', EnrolRequests::NOTE_MAX );
		$counts = array() === $rows ? array( 0, count( $ids ), 0 ) : EnrolRequests::decide( array_keys( $rows ), $to, get_current_user_id(), $note );
		if ( array() !== $rows ) {
			$counts[1] += count( $ids ) - count( $rows );
		}
		$key = \RoosterLMS\Enrolment\RequestStatus::REJECTED === $to ? 'cl_requests_rejected' : 'cl_requests_approved';
		AdminPost::redirect( self::url( $course, array( self::VIEW_ARG => self::REQUESTS_VIEW ) ), $key, $counts );
	}

	public function import(): void {
		$course = self::require_course( AdminPost::verify( self::IMPORT, AdminModule::ORGS_CAP ) );
		$back   = self::url( $course );
		$file   = Request::posted_upload( 'file' );
		$tmp    = (string) ( $file['tmp_name'] ?? '' );
		$name   = strtolower( (string) ( $file['name'] ?? '' ) );
		if ( '' === $tmp || ! is_uploaded_file( $tmp ) || (int) ( $file['size'] ?? 0 ) > self::MAX_FILE || ! preg_match( '/\.(csv|xlsx)$/', $name ) ) {
			AdminPost::redirect( $back, 'cs_import_bad_file' );
		}
		try {
			$sheet = str_ends_with( $name, '.xlsx' ) ? XlsxReader::open( $tmp, Learners::MAX_IMPORT + 1 ) : CsvReader::open( $tmp, Learners::MAX_IMPORT + 1 );
			$found = Learners::users_of( $sheet );
		} catch ( \Throwable $e ) {
			unset( $e );
			AdminPost::redirect( $back, 'cs_import_bad_file' );
		}
		if ( array() === $found['users'] ) {
			AdminPost::redirect( $back, 'cs_import_nobody', array( 0, $found['missing'] ) );
		}
		$run    = 0;
		$result = AdminPost::attempt(
			static function () use ( $course, $found, &$run ): array {
				$run = Learners::enrol_list( $course, $found['users'], AdminPost::actor() );
				return array( 'cs_import_started', array( count( $found['users'] ), $found['missing'] ) );
			}
		);
		AdminPost::redirect( $run > 0 ? self::url( $course, array( 'run' => $run ) ) : $back, $result[0], $result[1] );
	}

	public function export(): void {
		$course = self::require_course( AdminPost::verify( self::EXPORT, 'read' ) );
		if ( ! self::can_view( $course, get_current_user_id() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$format = ExportFormat::tryFrom( Request::key( 'format' ) ) ?? ExportFormat::XLSX;
		Services::report_export()->stream_rows( 'course_learners', self::export_rows( $course, 'former' === Request::key( self::VIEW_ARG ), self::chosen( 'status' ), self::chosen( 'org' ), Request::search() ), $format );
		exit;
	}

	public static function export_rows( int $course_id, bool $former, array $status, array $org, string $search ): \Generator {
		$table   = ( new CourseLearnersTable() )->with_context(
			array(
				'course' => $course_id,
				'former' => $former ? 1 : 0,
			)
		);
		$filters = array_filter(
			array(
				'status' => $status,
				'org'    => $org,
			)
		);
		$page    = 1;
		$total   = null;
		do {
			$q     = new TableQuery( $page, self::BATCH, 'learner', 'asc', $search, $filters, '', $table->context(), $total );
			$rows  = $table->page( $q );
			$total = $rows->total;
			$orgs  = $table->orgs();
			foreach ( $rows->rows as $row ) {
				$user = (int) $row['user_id'];
				yield array(
					'learner_name'  => (string) ( $row['display_name'] ?? '' ),
					'learner_email' => (string) ( $row['user_email'] ?? '' ),
					'account_id'    => $user,
					'org_name'      => implode( ', ', $orgs[ $user ] ?? array() ),
					'enrolled_at'   => Format::date( (string) $row['enrolled_at'] ),
					'last_activity' => Format::date( null === $row['last_activity_at'] ? null : (string) $row['last_activity_at'] ),
					'percent'       => (int) ( $row['percent'] ?? 0 ),
					'status'        => CourseLearnersTable::status_of( $row )->label(),
					'completed_at'  => Format::date( null === $row['completed_at'] ? null : (string) $row['completed_at'] ),
					'certificate'   => (string) ( $row['code'] ?? '' ),
				);
			}
			++$page;
		} while ( count( $rows->rows ) >= self::BATCH );
	}
}
