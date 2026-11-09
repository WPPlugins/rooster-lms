<?php

namespace RoosterLMS\Admin\Connections;

defined( 'ABSPATH' ) || exit;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\CourseScheduleBox;
use RoosterLMS\Admin\CurriculumMetaBox;
use RoosterLMS\Admin\FeedbackFormsPage;
use RoosterLMS\Admin\InstructorsBox;
use RoosterLMS\Admin\LivePage;
use RoosterLMS\Admin\Notices;
use RoosterLMS\Admin\OrgOfferings;
use RoosterLMS\Admin\Plans\PlansPage;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\Venues\VenuesPage;
use RoosterLMS\Content\Course;
use RoosterLMS\Content\LinkKind;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Feedback\FeedbackForm;
use RoosterLMS\Feedback\FeedbackScope;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Plans\PlanKind;
use RoosterLMS\Plans\PlanService;
use RoosterLMS\Plans\PlanStatus;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

final class CourseConnectionsBox {

	public const ID = 'rooster-lms-connections';

	public const FEEDBACK_ANCHOR = 'rooster-lms-connections-feedback';
	public const PLANS_ANCHOR    = 'rooster-lms-connections-plans';

	public const NONCE_FIELD = 'rooster_lms_connections_nonce';

	public const REMOVE_FIELD = 'rooster_lms_plan_remove';
	public const ADD_FIELD    = 'rooster_lms_plan_add';

	public const NAMES = 5;

	public const MORE_NAMES = 50;

	private static bool $registered = false;

	private array $notices = array();

	private array $done = array();

	public static function nonce_action( int $post_id ): string {
		return 'rooster_lms_connections_' . $post_id;
	}

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'add_meta_boxes_' . PostTypes::COURSE, array( $this, 'add' ), 5, 0 );
		add_action( 'save_post_' . PostTypes::COURSE, array( $this, 'save' ), 23, 1 );
		add_filter( 'redirect_post_location', array( $this, 'redirect_location' ), 10, 2 );
	}

	public function add(): void {
		add_meta_box( self::ID, __( 'Connections', 'rooster-lms' ), array( $this, 'render' ), PostTypes::COURSE, 'normal', 'high' );
	}

	public function notice( int $post_id ): string {
		return $this->notices[ $post_id ] ?? '';
	}

	public function redirect_location( $location, $post_id = 0 ): string {
		$location = is_string( $location ) ? $location : '';
		$key      = $this->notice( (int) $post_id );
		return '' === $key || '' === $location ? $location : Notices::url( $location, $key );
	}

	public function render( $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$result = BoxResult::take( (int) $post->ID, self::ID );
		if ( is_string( $result ) && '' !== $result ) {
			echo wp_kses( Notices::html( $result ), Kses::admin() );
		}
		$course_id = Services::course_repo()->id_for_post( (int) $post->ID );
		$course    = $course_id > 0 ? Services::course_repo()->get( $course_id ) : null;
		if ( null === $course ) {
			echo '<p class="description">' . esc_html__( 'Save the course to see and set what it is connected to.', 'rooster-lms' ) . '</p>';
			return;
		}
		try {
			$html = $this->html( $course, $post );
		} catch ( DbError $e ) {
			unset( $e );
			$html = Notices::html( ErrorCode::DB->value );
		}
		echo wp_kses( $html, Kses::admin() );
	}

	private function html( Course $course, \WP_Post $post ): string {
		$editable = current_user_can( 'edit_post', $course->home_post_id );
		$model    = new CourseConnections( $course->id );
		$names    = Names::display_language();
		$lang     = Switcher::current();

		$lessons = array();
		$quizzes = array();
		$types   = array();
		$placed  = array();
		foreach ( Services::curriculum_repo()->placements_of_course( $course->id ) as $placement ) {
			$placed[] = $placement->item->unit_id;
		}
		$units = Services::unit_repo()->get_many( $placed );
		foreach ( $placed as $unit_id ) {
			$unit = $units[ $unit_id ] ?? null;
			if ( null !== $unit && UnitType::QUIZ === $unit->type ) {
				$quizzes[] = $unit_id;
			} elseif ( null !== $unit ) {
				$lessons[]         = $unit_id;
				$types[ $unit_id ] = $unit->type;
			}
		}
		$forms    = $model->feedback_forms();
		$plans    = $model->plans( $lang );
		$reach    = $model->reach();
		$sessions = Services::live_session_repo()->for_course( $course->id );
		$prereqs  = array_map( static fn( $p ): int => $p->requires_course_id, Services::prerequisite_repo()->for_courses( array( $course->id ) )[ $course->id ] ?? array() );
		$auds     = Services::audience_repo()->for_courses( array( $course->id ) )[ $course->id ] ?? array();
		$staff    = array_keys( Services::course_staff()->for_course( $course->id ) );
		$terms    = get_the_terms( $post, Taxonomies::COURSE_CATEGORY );
		$terms    = is_array( $terms ) ? $terms : array();

		$related = array();
		$next    = 0;
		foreach ( $reach['links'] as $link ) {
			if ( LinkKind::CONTINUES === $link['kind'] && 0 === $next ) {
				$next = $link['linked_id'];
			} elseif ( LinkKind::RELATED === $link['kind'] ) {
				$related[] = $link['linked_id'];
			}
		}
		$linked       = array_values( array_filter( array_merge( array( $next ), $related ) ) );
		$course_names = Services::posts()->titles( ObjectType::COURSE, array_merge( $prereqs, array_slice( $reach['required_by'], 0, self::MORE_NAMES ), array_slice( $linked, 0, self::NAMES ) ), $lang );
		$unit_names   = Services::posts()->titles( ObjectType::UNIT, array_merge( array_slice( $lessons, 0, self::NAMES ), array_slice( $quizzes, 0, self::NAMES ), array_map( static fn( FeedbackForm $f ): int => $f->unit_id, $forms ) ), $names );
		$plan_ids     = array_values( array_unique( array_merge( $plans['direct'], array_keys( $plans['via'] ) ) ) );
		$template     = (int) $course->certificate_tpl_id;
		$plan_names   = $model->plan_titles( array_keys( $plans['plans'] ), $lang, $template > 0 ? array( $template ) : array() );
		$see_orgs  = current_user_can( AdminModule::ORGS_CAP ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
		$org_names = array();
		if ( $see_orgs ) {
			$org_ids   = array_merge( $reach['org_ids'], array_map( static fn( array $r ): int => $r['org_id'], $reach['runs'] ), array_map( static fn( FeedbackForm $f ): int => $f->org_id, $forms ) );
			$org_names = Services::org_repo()->names( array_values( array_unique( array_filter( $org_ids ) ) ), $names );
		}

		$html       = '<div class="rooster-lms rooster-lms-connections" data-course="' . esc_attr( (string) $course->id ) . '">';
		$html      .= '<p class="description">' . esc_html__( 'The main things this course is connected to. Open an item, or use Manage to change it where it is set.', 'rooster-lms' ) . '</p>';
		$html      .= '<ul class="rooster-lms-connections__tiles">';
		$activities = array() !== array_filter( $types, static fn( UnitType $t ): bool => UnitType::LESSON !== $t );
		$html      .= $this->units_tile( 'lessons', $activities ? __( 'Lessons and activities', 'rooster-lms' ) : __( 'Lessons', 'rooster-lms' ), $lessons, $unit_names, $course, $editable ? PostTypes::LESSON : '', $types );
		$html      .= $this->units_tile( 'quizzes', __( 'Quizzes', 'rooster-lms' ), $quizzes, $unit_names, $course, $editable ? PostTypes::QUIZ : '' );
		$html      .= $this->feedback_tile( $forms, $unit_names, $course, $post, $editable );
		$html      .= $this->certificate_tile( $course, $editable );
		$html      .= self::schedule_tile( $course, $editable );
		$html      .= $this->live_tile( $sessions, $course, $post, $editable );
		$html      .= self::courses_tile( 'prerequisites', __( 'Prerequisites', 'rooster-lms' ), $prereqs, count( $prereqs ), $course_names, $editable ? '#' . CurriculumMetaBox::PREREQS_ID : '', __( 'No prerequisites: learners can open it at once.', 'rooster-lms' ) );
		$html      .= self::courses_tile( 'required-by', __( 'Required by', 'rooster-lms' ), $reach['required_by'], $reach['required_count'], $course_names, '', __( 'No course requires this one.', 'rooster-lms' ), 0, true );
		$html      .= $this->audiences_tile( $auds, $editable );
		$html      .= $this->instructors_tile( $staff, $editable );
		$html      .= self::categories_tile( $terms, $editable );
		$html      .= $this->plans_tile( $plans, $plan_ids, $plan_names );
		$html      .= $this->orgs_tile( $reach, $org_names, $see_orgs );
		$html      .= $this->runs_tile( $reach, $org_names, $see_orgs );
		$html      .= self::courses_tile( 'related', __( 'Related and next', 'rooster-lms' ), $linked, count( $linked ), $course_names, $editable ? '#' . \RoosterLMS\Admin\CourseLinksBox::ID : '', __( 'No related or next courses.', 'rooster-lms' ), $next );
		$html .= (string) apply_filters( 'rooster_lms_connections_tiles', '', $course, $editable );
		$html .= '</ul>';
		$html .= $this->feedback_part( $forms, $unit_names, $org_names, $see_orgs, $course, $post, $editable );
		$html .= $this->plans_part( $plans, $plan_names, $post, $editable );
		$html .= (string) apply_filters( 'rooster_lms_connections_parts', '', $course, $post, $editable );
		$html .= '</div>';
		return $html;
	}

	private static function tile( string $key, string $title, ?int $count, array $names, string $empty_line, array $actions, string $more = '', int $limit = self::NAMES, string $hint = '', bool $details = false, bool $part = false ): string {
		$html  = '<li class="rooster-lms-card rooster-lms-connections__tile" data-tile="' . esc_attr( $key ) . '">';
		$html .= '<div class="rooster-lms-card__header"><h3 class="rooster-lms-card__title">' . esc_html( $title ) . '</h3>';
		if ( null !== $count ) {
			$html .= '<span class="rooster-lms-badge rooster-lms-badge--secondary rooster-lms-connections__count" data-count="' . esc_attr( (string) $count ) . '">' . esc_html( Format::number( $count ) ) . '</span>';
		}
		$html .= '</div><div class="rooster-lms-card__body"' . ( $part ? ' data-rooster-lms-curriculum-part="1"' : '' ) . '>';
		if ( array() === $names ) {
			$html .= '<p class="rooster-lms-muted">' . esc_html( $empty_line ) . '</p>';
		} else {
			$html .= self::names_list( array_slice( $names, 0, $limit ) );
			$rest  = max( count( $names ), (int) $count ) - min( count( $names ), $limit );
			if ( $rest > 0 ) {
				/* translators: %s: number of further items. */
				$text = sprintf( _n( 'and %s other', 'and %s others', $rest, 'rooster-lms' ), Format::number( $rest ) );
				if ( $details && count( $names ) > $limit ) {
					$html .= '<details class="rooster-lms-connections__more"><summary>' . esc_html( $text ) . '</summary>' . self::names_list( array_slice( $names, $limit ) );
					$left  = (int) $count - count( $names );
					if ( $left > 0 ) {
						/* translators: %s: number of further items. */
						$html .= '<p class="rooster-lms-muted">' . esc_html( sprintf( _n( 'and %s other', 'and %s others', $left, 'rooster-lms' ), Format::number( $left ) ) ) . '</p>';
					}
					$html .= '</details>';
				} else {
					$html .= '<p class="rooster-lms-connections__more">' . ( '' !== $more ? '<a href="' . esc_url( $more ) . '">' . esc_html( $text ) . '</a>' : esc_html( $text ) ) . '</p>';
				}
			}
		}
		if ( '' !== $hint ) {
			$html .= '<p class="description rooster-lms-connections__hint">' . esc_html( $hint ) . '</p>';
		}
		$html .= '</div>';
		if ( array() !== $actions ) {
			$html .= '<div class="rooster-lms-card__footer rooster-lms-connections__actions">';
			foreach ( $actions as $action ) {
				$html .= Ui::button(
					$action['label'],
					$action['variant'] ?? 'ghost',
					array(
						'href' => $action['url'],
						'size' => 'sm',
					)
				);
			}
			$html .= '</div>';
		}
		return $html . '</li>';
	}

	private static function names_list( array $names ): string {
		$html = '<ul class="rooster-lms-connections__names">';
		foreach ( $names as $name ) {
			$label = esc_html( $name['label'] );
			$html .= '<li>' . ( '' !== $name['url'] ? '<a href="' . esc_url( $name['url'] ) . '">' . $label . '</a>' : $label );
			if ( '' !== ( $name['note'] ?? '' ) ) {
				$html .= ' <span class="rooster-lms-muted">' . esc_html( (string) $name['note'] ) . '</span>';
			}
			$html .= '</li>';
		}
		return $html . '</ul>';
	}

	private static function manage( string $url ): array {
		return '' === $url ? array() : array(
			array(
				'label' => __( 'Manage', 'rooster-lms' ),
				'url'   => $url,
			),
		);
	}

	private static function edit_link( int $post_id, string $anchor = '' ): string {
		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			return '';
		}
		$link = (string) get_edit_post_link( $post_id, 'raw' );
		return '' === $link || '' === $anchor ? $link : $link . '#' . $anchor;
	}

	private static function can_create( string $post_type ): bool {
		$object = get_post_type_object( $post_type );
		return null !== $object && current_user_can( (string) $object->cap->create_posts ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the post type's own create capability.
	}

	private function units_tile( string $key, string $title, array $units, array $titles, Course $course, string $create, array $types = array() ): string {
		$names = array();
		foreach ( array_slice( $units, 0, self::NAMES ) as $unit_id ) {
			$names[] = array(
				'label' => (string) ( $titles[ $unit_id ]['title'] ?? '#' . $unit_id ),
				'url'   => self::edit_link( (int) ( $titles[ $unit_id ]['post_id'] ?? 0 ) ),
				'note'  => isset( $types[ $unit_id ] ) ? self::type_note( $types[ $unit_id ] ) : '',
			);
		}
		$actions = '' === $create ? array() : self::manage( '#' . CurriculumMetaBox::ITEMS_ID );
		if ( '' !== $create && self::can_create( $create ) ) {
			$actions[] = array(
				'label'   => PostTypes::QUIZ === $create ? __( '+ New quiz in this course', 'rooster-lms' ) : __( '+ New lesson in this course', 'rooster-lms' ),
				'url'     => CourseConnections::new_unit_url( $create, $course->id ),
				'variant' => 'secondary',
			);
		}
		$empty_line = PostTypes::QUIZ === $create || 'quizzes' === $key ? __( 'No quizzes yet.', 'rooster-lms' ) : __( 'No lessons yet.', 'rooster-lms' );
		return self::tile( $key, $title, count( $units ), $names, $empty_line, $actions, '' === $create ? '' : '#' . CurriculumMetaBox::ITEMS_ID, self::NAMES, '', false, true );
	}

	private static function type_note( UnitType $type ): string {
		return match ( $type ) {
			UnitType::PACKAGE    => __( '(package)', 'rooster-lms' ),
			UnitType::ASSIGNMENT => __( '(assignment)', 'rooster-lms' ),
			UnitType::LIVE       => __( '(live)', 'rooster-lms' ),
			UnitType::EXTERNAL   => __( '(external tool)', 'rooster-lms' ),
			default              => '',
		};
	}

	private static function schedule_tile( Course $course, bool $editable ): string {
		/* translators: 1: a field name (Delivery, Venue, Capacity), 2: its value. */
		$line  = static fn( string $field, string $value ): string => sprintf( __( '%1$s: %2$s', 'rooster-lms' ), $field, $value );
		$names = array(
			array(
				'label' => $line( __( 'Delivery', 'rooster-lms' ), CourseScheduleBox::label( $course->delivery ) ),
				'url'   => '',
			),
		);
		$venue = $course->venue_id > 0 ? Services::venue_repo()->get( $course->venue_id ) : null;
		if ( null !== $venue ) {
			$names[] = array(
				'label' => $line( __( 'Venue', 'rooster-lms' ), (string) ( Services::venue_repo()->names( array( $venue->id ) )[ $venue->id ]['name'] ?? $venue->name ) . ( '' !== $venue->city ? ' · ' . $venue->city : '' ) ),
				'url'   => current_user_can( VenuesPage::CAP ) ? VenuesPage::url( // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- AdminModule::SETTINGS_CAP.
					array(
						'action' => 'edit',
						'venue'  => $venue->id,
					)
				) : '',
			);
		}
		$names[] = array(
			'label' => $line( __( 'Capacity', 'rooster-lms' ), $course->capacity > 0 ? Format::number( $course->capacity ) : __( 'Unlimited', 'rooster-lms' ) ),
			'url'   => '',
		);
		return self::tile( 'schedule', __( 'Schedule and venue', 'rooster-lms' ), null, $names, '', self::manage( $editable ? '#' . CourseScheduleBox::ID : '' ) );
	}

	private static function feedback_actions( bool $editable ): bool {
		return $editable && current_user_can( FeedbackFormsPage::CAP ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
	}

	public static function attach_form_url( int $course_id, int $post_id ): string {
		return FeedbackFormsPage::attach_url(
			array(
				'course'                      => $course_id,
				FeedbackFormsPage::RETURN_ARG => $post_id,
			)
		);
	}

	public static function new_survey_url( int $course_id, int $post_id ): string {
		return FeedbackFormsPage::new_survey_url( $course_id, $post_id );
	}

	private function feedback_tile( array $forms, array $titles, Course $course, \WP_Post $post, bool $editable ): string {
		$names = array();
		$count = 0;
		foreach ( $forms as $f ) {
			if ( ! $f->is_active() ) {
				continue;
			}
			++$count;
			$names[] = array(
				'label' => (string) ( $titles[ $f->unit_id ]['title'] ?? '#' . $f->unit_id ),
				'url'   => self::edit_link( (int) ( $titles[ $f->unit_id ]['post_id'] ?? 0 ) ),
				'note'  => 0 === $f->course_id ? __( '(every course)', 'rooster-lms' ) : '',
			);
		}
		$actions = array(
			array(
				'label' => __( 'Manage', 'rooster-lms' ),
				'url'   => '#' . self::FEEDBACK_ANCHOR,
			),
		);
		if ( self::feedback_actions( $editable ) ) {
			$actions[] = array(
				'label'   => __( '+ Attach a feedback form', 'rooster-lms' ),
				'url'     => self::attach_form_url( $course->id, (int) $post->ID ),
				'variant' => 'secondary',
			);
		}
		return self::tile( 'feedback', __( 'Feedback forms', 'rooster-lms' ), $count, $names, __( 'No feedback form is asked in this course.', 'rooster-lms' ), $actions, '#' . self::FEEDBACK_ANCHOR );
	}

	private function certificate_tile( Course $course, bool $editable ): string {
		$tpl = $course->certificate_tpl_id;
		if ( null === $tpl || $tpl < 0 ) {
			$names = array(
				array(
					'label' => __( 'No certificate', 'rooster-lms' ),
					'url'   => '',
				),
			);
		} elseif ( 0 === $tpl ) {
			$names = array(
				array(
					'label' => __( 'Built-in certificate', 'rooster-lms' ),
					'url'   => '',
				),
			);
		} else {
			$exists = get_post( $tpl ) instanceof \WP_Post && PostTypes::CERTIFICATE_TPL === get_post_type( $tpl );
			$title  = $exists ? wp_strip_all_tags( Services::posts()->title( $tpl ) ) : '';
			$names  = array(
				array(
					/* translators: %d: template post ID. */
					'label' => '' !== trim( $title ) ? $title : sprintf( __( 'Template #%d (not published or deleted)', 'rooster-lms' ), $tpl ),
					'url'   => $exists ? self::edit_link( $tpl ) : '',
				),
			);
		}
		$actions = array();
		if ( $editable ) {
			$actions[] = array(
				'label' => __( 'Change', 'rooster-lms' ),
				'url'   => '#' . CurriculumMetaBox::CERTIFICATE_ID,
			);
			if ( self::can_create( PostTypes::CERTIFICATE_TPL ) ) {
				$actions[] = array(
					'label'   => __( '+ New template', 'rooster-lms' ),
					'url'     => admin_url( 'post-new.php?post_type=' . PostTypes::CERTIFICATE_TPL ),
					'variant' => 'secondary',
				);
			}
		}
		return self::tile( 'certificate', __( 'Certificate', 'rooster-lms' ), null, $names, '', $actions );
	}

	private function live_tile( array $sessions, Course $course, \WP_Post $post, bool $editable ): string {
		$live   = $editable && Services::live_visibility()->can_edit_course( $course->id, get_current_user_id() );
		$titles = array() === $sessions ? array() : Services::live_session_repo()->titles( array_slice( $sessions, 0, self::NAMES ), Switcher::current() );
		$names  = array();
		foreach ( array_slice( $sessions, 0, self::NAMES ) as $s ) {
			$names[] = array(
				'label' => (string) ( $titles[ $s->id ] ?? '' ),
				'url'   => $live ? add_query_arg( 'return_post', (int) $post->ID, LivePage::edit_url( $s->id ) ) : '',
				'note'  => \RoosterLMS\Live\SessionState::CANCELLED === $s->state ? __( '(cancelled)', 'rooster-lms' ) : '',
			);
		}
		$actions = array();
		if ( $live ) {
			$actions   = self::manage( '#' . LivePage::COURSE_ANCHOR );
			$actions[] = array(
				'label'   => __( '+ Add live session', 'rooster-lms' ),
				'url'     => LivePage::new_url(
					array(
						'placement'   => 'lesson',
						'course'      => $course->id,
						'return_post' => (int) $post->ID,
					)
				),
				'variant' => 'secondary',
			);
		}
		return self::tile( 'live', __( 'Live sessions', 'rooster-lms' ), count( $sessions ), $names, __( 'No live sessions in this course yet.', 'rooster-lms' ), $actions, $live ? '#' . LivePage::COURSE_ANCHOR : '' );
	}

	private static function courses_tile( string $key, string $title, array $ids, int $count, array $titles, string $manage, string $empty_line, int $next = 0, bool $details = false ): string {
		$names = array();
		foreach ( array_slice( $ids, 0, $details ? self::MORE_NAMES : self::NAMES ) as $id ) {
			$names[] = array(
				'label' => (string) ( $titles[ $id ]['title'] ?? '#' . $id ),
				'url'   => self::edit_link( (int) ( $titles[ $id ]['post_id'] ?? 0 ), self::ID ),
				'note'  => $id === $next && $next > 0 ? __( '(next)', 'rooster-lms' ) : '',
			);
		}
		return self::tile( $key, $title, $count, $names, $empty_line, self::manage( $manage ), $manage, self::NAMES, '', $details );
	}

	private function audiences_tile( array $ids, bool $editable ): string {
		$labels = array() === $ids ? array() : Services::audience_repo()->names( $ids, Names::display_language() );
		$open   = current_user_can( AdminModule::ORGS_CAP ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
		$names  = array();
		foreach ( $ids as $id ) {
			$names[] = array(
				'label' => (string) ( $labels[ $id ] ?? '#' . $id ),
				'url'   => $open ? AdminModule::page_url( AdminModule::AUDIENCES_SLUG, array( 'edit' => $id ) ) : '',
			);
		}
		return self::tile( 'audiences', __( 'Audiences', 'rooster-lms' ), count( $ids ), $names, __( 'Not addressed to any audience.', 'rooster-lms' ), self::manage( $editable ? '#' . CurriculumMetaBox::AUDIENCES_ID : '' ), $editable ? '#' . CurriculumMetaBox::AUDIENCES_ID : '' );
	}

	private function instructors_tile( array $user_ids, bool $editable ): string {
		$shown = array_slice( $user_ids, 0, self::NAMES );
		$users = array();
		if ( array() !== $shown ) {
			foreach ( get_users(
				array(
					'include'     => $shown,
					'fields'      => array( 'ID', 'display_name' ),
					'count_total' => false,
				)
			) as $user ) {
				$users[ (int) $user->ID ] = (string) $user->display_name;
			}
		}
		$names = array();
		foreach ( $shown as $user_id ) {
			if ( isset( $users[ $user_id ] ) ) {
				$names[] = array(
					'label' => $users[ $user_id ],
					'url'   => '',
				);
			}
		}
		return self::tile( 'instructors', __( 'Instructors', 'rooster-lms' ), count( $user_ids ), $names, __( 'No instructors yet.', 'rooster-lms' ), self::manage( $editable ? '#' . InstructorsBox::ID : '' ), $editable ? '#' . InstructorsBox::ID : '' );
	}

	private static function categories_tile( array $terms, bool $editable ): string {
		$names = array();
		foreach ( $terms as $term ) {
			$link    = current_user_can( 'edit_term', $term->term_id ) ? (string) get_edit_term_link( $term, Taxonomies::COURSE_CATEGORY ) : '';
			$names[] = array(
				'label' => html_entity_decode( (string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'url'   => $link,
			);
		}
		return self::tile( 'categories', __( 'Categories', 'rooster-lms' ), count( $terms ), $names, __( 'Not filed in any category.', 'rooster-lms' ), array(), '', self::NAMES, $editable ? __( 'Set them in the Categories panel of the editor.', 'rooster-lms' ) : '' );
	}

	private function plans_tile( array $plans, array $plan_ids, array $titles ): string {
		$open  = current_user_can( PlanService::CAP ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
		$names = array();
		foreach ( $plan_ids as $id ) {
			$names[] = array(
				'label' => (string) ( $titles[ $id ] ?? '#' . $id ),
				'url'   => $open ? PlansPage::edit_url( $id ) : '',
				'note'  => in_array( $id, $plans['direct'], true ) ? '' : __( '(through a category)', 'rooster-lms' ),
			);
		}
		return self::tile( 'plans', __( 'Plans', 'rooster-lms' ), count( $plan_ids ), $names, __( 'In no individual plan.', 'rooster-lms' ), self::manage( '#' . self::PLANS_ANCHOR ), '#' . self::PLANS_ANCHOR );
	}

	private function orgs_tile( array $reach, array $labels, bool $open ): string {
		$names = array();
		foreach ( $open ? $reach['org_ids'] : array() as $org_id ) {
			$names[] = array(
				'label' => (string) ( $labels[ $org_id ] ?? '#' . $org_id ),
				'url'   => $open ? AdminModule::page_url(
					AdminModule::ORGS_SLUG,
					array(
						'action' => 'edit',
						'org'    => $org_id,
						'tab'    => 'catalogue',
					)
				) : '',
			);
		}
		return self::tile( 'organisations', __( 'Organisations offering it', 'rooster-lms' ), $reach['org_count'], $names, self::hidden_line( $reach['org_count'], __( 'No organisation has it in its catalogue.', 'rooster-lms' ) ), array(), '', CourseConnections::ORG_LIMIT );
	}

	private function runs_tile( array $reach, array $labels, bool $open ): string {
		$names = array();
		foreach ( $open ? $reach['runs'] : array() as $run ) {
			$org     = (string) ( $labels[ $run['org_id'] ] ?? '#' . $run['org_id'] );
			$name    = '' !== trim( $run['name'] ) ? $run['name'] : __( 'Course run', 'rooster-lms' );
			$names[] = array(
				/* translators: 1: organisation name, 2: name of the run. */
				'label' => sprintf( __( '%1$s: %2$s', 'rooster-lms' ), $org, $name ),
				'url'   => $open ? OrgOfferings::url( $run['org_id'], array( 'offering' => $run['id'] ) ) : '',
				'note'  => trim( Format::date( $run['starts_at'] ) . ' – ' . Format::date( $run['ends_at'] ) . ' · ' . \RoosterLMS\Orgs\Offering::label( $run['state'] ) ),
			);
		}
		return self::tile( 'runs', __( 'Course runs', 'rooster-lms' ), $reach['run_count'], $names, self::hidden_line( $reach['run_count'], __( 'No course runs yet.', 'rooster-lms' ) ), array(), '', CourseConnections::RUN_LIMIT );
	}

	private static function hidden_line( int $count, string $empty_line ): string {
		return $count > 0 ? __( 'Only organisation managers see which ones.', 'rooster-lms' ) : $empty_line;
	}

	private function feedback_part( array $forms, array $titles, array $orgs, bool $see_orgs, Course $course, \WP_Post $post, bool $editable ): string {
		$actions = self::feedback_actions( $editable );
		$html    = '<div class="rooster-lms-connections__part" id="' . esc_attr( self::FEEDBACK_ANCHOR ) . '">';
		$html   .= '<h3>' . esc_html__( 'Feedback forms', 'rooster-lms' ) . '</h3>';
		$html   .= '<p class="description">' . esc_html__( 'Questionnaires learners answer in this course: the forms attached to it and the forms for every course. Answering never holds up progress or completion.', 'rooster-lms' ) . '</p>';
		if ( array() === $forms ) {
			$html .= '<p class="rooster-lms-muted">' . esc_html__( 'No feedback form is asked in this course.', 'rooster-lms' ) . '</p>';
		} else {
			$rows = '';
			foreach ( $forms as $f ) {
				$title = (string) ( $titles[ $f->unit_id ]['title'] ?? '' );
				$shown = '' !== $title ? $title : __( '(no title)', 'rooster-lms' );
				$link  = self::edit_link( (int) ( $titles[ $f->unit_id ]['post_id'] ?? 0 ) );
				$cell  = '' !== $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $shown ) . '</a>' : esc_html( $shown );
				$own   = $f->course_id === $course->id;
				if ( $own && $actions ) {
					$cell .= RowActions::html(
						array(
							RowActions::edit(
								AdminModule::page_url(
									AdminModule::FEEDBACK_FORMS_SLUG,
									array(
										'form' => $f->id,
										FeedbackFormsPage::RETURN_ARG => (int) $post->ID,
									)
								) . '#' . FeedbackFormsPage::FORM_ID
							),
							$f->is_active() ? RowActions::archive( 'rooster_lms_feedback_form_archive', $f->id ) : RowActions::restore( 'rooster_lms_feedback_form_restore', $f->id ),
							RowActions::delete( 'rooster_lms_feedback_form_delete', $f->id, $shown ),
						)
					);
				}
				$where = FeedbackScope::where( $f->scope );
				$org   = 0 === $f->org_id ? __( 'Every organisation', 'rooster-lms' ) : ( $see_orgs ? (string) ( $orgs[ $f->org_id ] ?? '#' . $f->org_id ) : __( 'One organisation', 'rooster-lms' ) );
				$state = $own
					? Ui::badge( $f->is_active() ? __( 'Active', 'rooster-lms' ) : __( 'Archived', 'rooster-lms' ), ( $f->is_active() ? 'success' : 'secondary' ) . ' sm' )
					: Ui::badge( __( 'Every course', 'rooster-lms' ), 'info sm' );
				$rows .= sprintf(
					'<tr data-form="%1$d" data-own="%2$s"><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td></tr>',
					(int) $f->id,
					$own ? '1' : '0',
					$cell,
					esc_html( $where ),
					esc_html( $org ),
					esc_html( $f->privacy->label() ),
					$state
				);
			}
			$html .= DataTable::bare(
				array( __( 'Questionnaire', 'rooster-lms' ), __( 'Asked at', 'rooster-lms' ), __( 'Organisation', 'rooster-lms' ), __( 'Privacy', 'rooster-lms' ), __( 'Status', 'rooster-lms' ) ),
				$rows,
				'rooster-lms-connections-feedback',
				__( 'Feedback forms of this course', 'rooster-lms' )
			);
			if ( count( $forms ) >= CourseConnections::FORM_LIMIT ) {
				$html .= '<p class="rooster-lms-muted"><a href="' . esc_url( FeedbackFormsPage::list_url() ) . '">' . esc_html__( 'See every feedback form', 'rooster-lms' ) . '</a></p>';
			}
		}
		if ( $actions ) {
			$html .= '<p class="rooster-lms-connections__buttons">' . Ui::button( __( '+ Attach a feedback form', 'rooster-lms' ), 'secondary', array( 'href' => self::attach_form_url( $course->id, (int) $post->ID ) ) );
			if ( FeedbackFormsPage::can_create_survey() ) {
				$html .= ' ' . Ui::button( __( '+ New questionnaire', 'rooster-lms' ), 'secondary', array( 'href' => self::new_survey_url( $course->id, (int) $post->ID ) ) );
			}
			$html .= '</p>';
		}
		return $html . '</div>';
	}

	private function plans_part( array $plans, array $titles, \WP_Post $post, bool $editable ): string {
		$manage = $editable && current_user_can( PlanService::CAP ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
		$open   = current_user_can( PlanService::CAP ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
		$html   = '<div class="rooster-lms-connections__part" id="' . esc_attr( self::PLANS_ANCHOR ) . '">';
		$html  .= '<h3>' . esc_html__( 'Plans', 'rooster-lms' ) . '</h3>';
		$html  .= '<p class="description">' . esc_html__( 'Individual plans give this course to the people who hold them, directly or through one of its categories.', 'rooster-lms' ) . '</p>';
		if ( $manage ) {
			$html .= '<input type="hidden" name="' . esc_attr( self::NONCE_FIELD ) . '" value="' . esc_attr( wp_create_nonce( self::nonce_action( (int) $post->ID ) ) ) . '" />';
		}
		$rows = '';
		foreach ( $plans['plans'] as $id => $plan ) {
			$direct = in_array( $id, $plans['direct'], true );
			if ( ! $direct && ! isset( $plans['via'][ $id ] ) ) {
				continue;
			}
			$title = (string) ( $titles[ $id ] ?? '#' . $id );
			$name  = $open ? '<a href="' . esc_url( PlansPage::edit_url( $id ) ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
			if ( PlanStatus::ACTIVE !== $plan->status ) {
				$name .= ' ' . Ui::badge( PlansPage::status_label( $plan->status ), 'secondary sm' );
			}
			$how = array();
			if ( $direct ) {
				$how[] = __( 'Directly', 'rooster-lms' );
			}
			foreach ( $plans['via'][ $id ] ?? array() as $category_id ) {
				/* translators: %s: category name. */
				$how[] = sprintf( __( 'Through “%s”', 'rooster-lms' ), '' !== ( $plans['categories'][ $category_id ] ?? '' ) ? $plans['categories'][ $category_id ] : '#' . $category_id );
			}
			$remove = '<span aria-hidden="true">—</span>';
			if ( $manage && $direct ) {
				$remove = sprintf(
					'<input type="checkbox" name="%1$s[]" value="%2$d" aria-label="%3$s" />',
					esc_attr( self::REMOVE_FIELD ),
					(int) $id,
					/* translators: %s: plan name. */
					esc_attr( sprintf( __( 'Remove from plan %s', 'rooster-lms' ), $title ) )
				);
			}
			$rows .= '<tr data-plan="' . esc_attr( (string) $id ) . '"><td>' . $name . '</td><td>' . esc_html( implode( '; ', $how ) ) . '</td>' . ( $manage ? '<td>' . $remove . '</td>' : '' ) . '</tr>';
		}
		if ( '' === $rows ) {
			$html .= '<p class="rooster-lms-muted">' . esc_html__( 'In no individual plan.', 'rooster-lms' ) . '</p>';
		} else {
			$heads = array( __( 'Plan', 'rooster-lms' ), __( 'How', 'rooster-lms' ) );
			if ( $manage ) {
				$heads[] = new Column( 'remove', __( 'Remove from plan', 'rooster-lms' ), false, 'center' );
			}
			$html .= DataTable::bare( $heads, $rows, 'rooster-lms-connections-plans', __( 'Plans that hold this course', 'rooster-lms' ) );
		}
		if ( $manage ) {
			$choices = array();
			foreach ( $plans['plans'] as $id => $plan ) {
				if ( PlanKind::INDIVIDUAL === $plan->kind && PlanStatus::ARCHIVED !== $plan->status && ! in_array( $id, $plans['direct'], true ) ) {
					$choices[ $id ] = (string) ( $titles[ $id ] ?? '#' . $id );
				}
			}
			if ( array() !== $choices ) {
				$html .= '<p><label for="rooster-lms-plan-add">' . esc_html__( 'Add to plan…', 'rooster-lms' ) . '</label> <select id="rooster-lms-plan-add" name="' . esc_attr( self::ADD_FIELD ) . '"><option value="0">' . esc_html__( '— Choose a plan —', 'rooster-lms' ) . '</option>';
				foreach ( \RoosterLMS\I18n\Fold::sort_titles( $choices ) as $id => $title ) {
					$html .= '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $title ) . '</option>';
				}
				$html .= '</select></p>';
			}
			$html .= '<p class="description">' . esc_html__( 'Plan changes are saved when you save the course.', 'rooster-lms' ) . '</p>';
		}
		return $html . '</div>';
	}

	public function save( $post_id ): void {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || isset( $this->done[ $post_id ] ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! Request::posted_nonce_valid( self::NONCE_FIELD, self::nonce_action( $post_id ) ) ) {
			return;
		}
		$remove = Request::posted_ints( self::REMOVE_FIELD );
		$add    = Request::posted_int( self::ADD_FIELD );
		if ( array() === $remove && $add <= 0 ) {
			return;
		}
		$this->done[ $post_id ] = true;
		$course_id              = Services::course_repo()->id_for_post( $post_id );
		$course                 = $course_id > 0 ? Services::course_repo()->get( $course_id ) : null;
		if ( null === $course ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $course->home_post_id ) || ! current_user_can( PlanService::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			$this->notices[ $post_id ] = ErrorCode::FORBIDDEN->value;
		} else {
			try {
				self::apply( $course->id, $remove, $add, Actor::admin( get_current_user_id() ) );
			} catch ( DomainError $e ) {
				$this->notices[ $post_id ] = AdminPost::error_key( $e );
			} catch ( DbError $e ) {
				$this->notices[ $post_id ] = ErrorCode::DB->value;
			}
		}
		BoxResult::keep( $post_id, self::ID, $this->notice( $post_id ) );
	}

	public static function apply( int $course_id, array $remove, int $add, Actor $actor ): array {
		$want = array();
		foreach ( array_values( array_unique( array_filter( array_map( 'intval', $remove ) ) ) ) as $plan_id ) {
			$want[ $plan_id ] = false;
		}
		if ( $add > 0 ) {
			$want[ $add ] = true;
		}
		$changed = array();
		Transaction::run(
			static function () use ( $course_id, $want, $actor, &$changed ): void {
				$changed = array();
				foreach ( $want as $plan_id => $in ) {
					if ( Services::plans()->set_course_membership( (int) $plan_id, $course_id, $in, $actor ) ) {
						$changed[] = (int) $plan_id;
					}
				}
			}
		);
		return $changed;
	}
}
