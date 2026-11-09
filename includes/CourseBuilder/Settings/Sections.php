<?php

namespace RoosterLMS\CourseBuilder\Settings;

defined( 'ABSPATH' ) || exit;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Connections\CourseConnections;
use RoosterLMS\Admin\Connections\CourseConnectionsBox;
use RoosterLMS\Admin\LivePage;
use RoosterLMS\Admin\Plans\PlansPage;
use RoosterLMS\Admin\PolicyForm;
use RoosterLMS\Admin\Tables\CertTemplatesTable;
use RoosterLMS\Admin\Venues\VenuesPage;
use RoosterLMS\Assessment\PolicyLevel;
use RoosterLMS\Assessment\PolicyValues;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Certificates\CertTemplateKind;
use RoosterLMS\Community\CommunitySettings;
use RoosterLMS\Content\Course;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\LinkKind;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\PrereqRule;
use RoosterLMS\Content\StaffRole;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Core\InstructorCaps;
use RoosterLMS\CourseBuilder\Rev;
use RoosterLMS\CourseInfo\PageTemplates;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Names;
use RoosterLMS\Live\LiveSettings;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;
use RoosterLMS\Persons\LinkService;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\Persons\Vocabulary;
use RoosterLMS\Plans\PlanKind;
use RoosterLMS\Plans\PlanService;
use RoosterLMS\Plans\PlanStatus;
use RoosterLMS\Points\CoursePoints;
use RoosterLMS\Points\PointsEvent;
use RoosterLMS\Rest\PersonShapes;

final class Sections {

	public const KEYS = array( 'main', 'access', 'prerequisites', 'certificate', 'page', 'staff', 'links', 'live', 'exams', 'connections' );

	public const COURSE_LIMIT = 500;

	public const CHOICE_LIMIT = 300;

	public static function read( Course $course, string $section, string $lang, int $user_id ): array {
		$data = match ( $section ) {
			'main'          => self::main( $course, $lang, $user_id ),
			'access'        => self::access( $course, $lang, $user_id ),
			'prerequisites' => self::prerequisites( $course, $lang, $user_id ),
			'certificate'   => self::certificate( $course, $lang ),
			'page'          => self::page( $course ),
			'staff'         => self::staff( $course, $lang, $user_id ),
			'links'         => self::links( $course, $lang ),
			'live'          => self::live( $course, $lang, $user_id ),
			'exams'         => self::exams( $course, $lang ),
			'connections'   => self::connections( $course, $lang, $user_id ),
			default         => array(),
		};
		$data = apply_filters( 'rooster_lms_course_builder_section_data', $data, $section, $course, $lang, $user_id );
		return is_array( $data ) ? $data : array();
	}

	public static function shown_post( Course $course, string $lang ): int {
		if ( $lang === Names::default_language() ) {
			return $course->home_post_id;
		}
		$titles = Services::posts()->titles( ObjectType::COURSE, array( $course->id ), $lang );
		$shown  = (int) ( $titles[ $course->id ]['post_id'] ?? 0 );
		return $shown > 0 ? $shown : $course->home_post_id;
	}

	public static function post_values( \WP_Post $post, array $categories ): array {
		sort( $categories );
		return array(
			'title'      => \RoosterLMS\CourseBuilder\Lessons\UnitPane::plain_title( (string) $post->post_title ),
			'slug'       => (string) $post->post_name,
			'excerpt'    => (string) $post->post_excerpt,
			'image'      => (int) get_post_thumbnail_id( $post ),
			'categories' => array_values( array_map( 'intval', $categories ) ),
		);
	}

	public static function category_ids( int $post_id ): array {
		$terms = get_the_terms( $post_id, Taxonomies::COURSE_CATEGORY );
		return is_array( $terms ) ? array_values( array_map( static fn( \WP_Term $t ): int => (int) $t->term_id, $terms ) ) : array();
	}

	private static function main( Course $course, string $lang, int $user_id ): array {
		$shown = self::shown_post( $course, $lang );
		$post  = get_post( $shown );
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}
		update_meta_cache( 'post', array( $shown ) );
		$cats   = self::category_ids( $course->home_post_id );
		$values = self::post_values( $post, $cats );
		$image  = null;
		if ( $values['image'] > 0 ) {
			$url   = wp_get_attachment_image_url( $values['image'], 'medium' );
			$image = array(
				'id'    => $values['image'],
				'url'   => is_string( $url ) ? $url : '',
				'title' => get_the_title( $values['image'] ),
			);
		}
		$terms   = get_terms(
			array(
				'taxonomy'               => Taxonomies::COURSE_CATEGORY,
				'hide_empty'             => false,
				'number'                 => self::CHOICE_LIMIT,
				'update_term_meta_cache' => false,
			)
		);
		$choices = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof \WP_Term ) {
				$choices[] = array(
					'value'  => (int) $term->term_id,
					'label'  => html_entity_decode( (string) $term->name, ENT_QUOTES ),
					'parent' => (int) $term->parent,
				);
			}
		}
		$intro = Services::media_repo()->for_owner( MediaOwner::COURSE, $course->id, MediaRole::INTRO );
		$tax   = get_taxonomy( Taxonomies::COURSE_CATEGORY );
		return array(
			'post'       => array(
				'id'      => $shown,
				'home'    => $course->home_post_id,
				'title'   => $values['title'],
				'slug'    => $values['slug'],
				'excerpt' => $values['excerpt'],
				'status'  => (string) $post->post_status,
				'link'    => (string) get_permalink( $post ),
			),
			'image'      => $image,
			'categories' => array(
				'ids'     => $cats,
				'choices' => $choices,
				'can'     => false !== $tax && user_can( $user_id, (string) $tax->cap->assign_terms ),
			),
			'intro'      => null === $intro ? null : array(
				'id'            => $intro->id,
				'kind'          => $intro->kind->slug(),
				'source'        => $intro->source->slug(),
				'attachment_id' => $intro->attachment_id,
				'url'           => null !== $intro->attachment_id ? (string) wp_get_attachment_url( (int) $intro->attachment_id ) : (string) $intro->url,
				'poster_id'     => $intro->poster_id,
				'duration_sec'  => $intro->duration_sec,
			),
			'revs'       => Revs::of( $values + array( 'intro' => RevGuard::intro_value( $course->id ) ) ),
		);
	}

	private static function access( Course $course, string $lang, int $user_id ): array {
		$details   = Services::course_details()->shape( $course, $lang );
		$current   = Services::audience_repo()->for_courses( array( $course->id ) )[ $course->id ] ?? array();
		$audiences = array_values( array_filter( Services::audience_repo()->all(), static fn( $a ): bool => $a->is_active() || in_array( $a->id, $current, true ) ) );
		$labels    = array() === $audiences ? array() : Services::audience_repo()->names( array_map( static fn( $a ): int => $a->id, $audiences ), Names::display_language() );
		$revs      = Revs::of( Revs::setting_values( $course ) + Revs::pick( Revs::detail_values( $course, $lang ), array( 'launch', 'coming_soon', 'texts.coming_soon' ) ) );
		$offered   = array( EnrolPolicy::GRANTED, EnrolPolicy::OPEN, EnrolPolicy::APPROVAL );
		return array(
			'visibility'    => $course->visibility->slug(),
			'enrol_policy'  => $course->enrol_policy->slug(),
			'enrol_offered' => array_map( static fn( EnrolPolicy $p ): string => $p->slug(), $offered ),
			'completion'    => array(
				'rule'    => strtolower( $course->completion_rule->name ),
				'percent' => $course->completion_percent,
			),
			'delivery'      => $course->delivery->slug(),
			'coming_soon'   => array(
				'flags'   => $details['coming_soon']['flags'],
				'launch'  => $details['coming_soon']['launch'],
				'active'  => $details['coming_soon']['active'],
				'message' => $details['coming_soon']['message'],
			),
			'preorder'      => defined( 'ROOSTER_LMS_PRO_VERSION' ),
			'waitlist'      => Services::waitlist()->counts( $course->id ),
			'audiences'     => array(
				'ids'     => array_values( array_map( 'intval', $current ) ),
				'choices' => array_map(
					static fn( $a ): array => array(
						'value'    => $a->id,
						'label'    => (string) ( $labels[ $a->id ] ?? $a->name ),
						'archived' => ! $a->is_active(),
					),
					$audiences
				),
				'can'     => user_can( $user_id, 'edit_post', $course->home_post_id ),
			),
			'qa_mode'       => $course->qa_mode,
			'qa_private'    => $course->qa_private,
			'reviews_mode'  => $course->reviews_mode,
			'defaults'      => array(
				'qa_enabled'      => (bool) CommunitySettings::get( 'qa_enabled' ),
				'qa_mode'         => (int) CommunitySettings::get( 'qa_mode' ),
				'qa_private'      => (bool) CommunitySettings::get( 'qa_private' ),
				'reviews_enabled' => (bool) CommunitySettings::get( 'reviews_enabled' ),
			),
			'revs'          => $revs,
		);
	}

	private static function prerequisites( Course $course, string $lang, int $user_id ): array {
		$list    = Services::prerequisite_repo()->for_courses( array( $course->id ) )[ $course->id ] ?? array();
		$ids     = array_map( static fn( $p ): int => $p->requires_course_id, $list );
		$choices = self::course_choices( $course->id, $ids, $lang, $user_id );
		$cycle   = Services::prerequisite_paths()->cycle_through( $course->id );
		$rows    = array_map(
			static fn( $p ): array => array(
				'course_id' => $p->requires_course_id,
				'rule'      => PrereqRule::PERCENT === $p->rule ? 'percent' : 'completed',
				'min'       => $p->min_percent,
			),
			$list
		);
		return array(
			'items'   => $rows,
			'choices' => $choices,
			'cycle'   => array_map( static fn( int $id ): string => self::title_of( $choices, $id ), $cycle ),
			'revs'    => array( 'prerequisites' => Rev::of( self::prereq_value( $list ) ) ),
		);
	}

	public static function prereq_value( array $list ): array {
		$out = array();
		foreach ( $list as $p ) {
			$out[] = array( (int) $p->requires_course_id, (int) $p->rule->value, (int) $p->min_percent );
		}
		usort( $out, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		return $out;
	}

	private static function certificate( Course $course, string $lang ): array {
		$choices = array(
			array(
				'value' => -1,
				'label' => __( 'No certificate', 'rooster-lms' ),
			),
			array(
				'value' => 0,
				'label' => __( 'Built-in certificate', 'rooster-lms' ),
			),
		);
		$seen    = array();
		foreach ( Services::cert_templates()->choices( CertTemplateKind::COURSE, $lang, 100 ) as $id => $title ) {
			$choices[]           = array(
				'value' => (int) $id,
				'label' => (string) $title,
			);
			$seen[ (int) $id ] = true;
		}
		$current = null === $course->certificate_tpl_id ? -1 : $course->certificate_tpl_id;
		if ( $current > 0 && ! isset( $seen[ $current ] ) ) {
			$choices[] = array(
				'value' => $current,
				/* translators: %d: template post ID. */
				'label' => sprintf( __( 'Template #%d (not published or deleted)', 'rooster-lms' ), $current ),
			);
		}
		$scales = array();
		foreach ( Services::grade_scales()->all() as $scale ) {
			$scales[] = array(
				'value' => (int) $scale->id,
				'label' => (string) $scale->name,
			);
		}
		$type   = get_post_type_object( PostTypes::CERTIFICATE_TPL );
		$texts  = Services::course_details()->texts_in( $course->id, $lang );
		$points = CoursePoints::of( $course->id );
		return array(
			'template'    => $current,
			'choices'     => $choices,
			'info'        => (string) ( $texts['certificate_info'] ?? '' ),
			'grade_scale' => array(
				'id'      => $course->grade_scale_id,
				'choices' => $scales,
			),
			'links'       => array(
				'templates' => current_user_can( 'edit_rooster_certificate_tpls' ) ? AdminModule::page_url( AdminModule::CERT_TEMPLATES_SLUG ) : '', // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the certificate template type's primitive.
				'new'       => null !== $type && current_user_can( (string) $type->cap->create_posts ) ? CertTemplatesTable::new_url( CertTemplateKind::COURSE ) : '', // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the template type's own create capability.
			),
			'points'      => array(
				'enabled'     => true === \RoosterLMS\Core\Settings::get( 'points_enabled' ),
				'certificate' => $points[ PointsEvent::CERTIFICATE_ISSUED->value ],
				'attendance'  => $points[ PointsEvent::ATTENDANCE_CERTIFICATE->value ],
				'site'        => array(
					'certificate' => CoursePoints::site( PointsEvent::CERTIFICATE_ISSUED ),
					'attendance'  => CoursePoints::site( PointsEvent::ATTENDANCE_CERTIFICATE ),
				),
				'max'         => \RoosterLMS\Points\PointsService::MAX_POINTS,
			),
			'revs'        => array(
				'certificate'            => Rev::of( $course->certificate_tpl_id ),
				'texts.certificate_info' => Rev::of( (string) ( $texts['certificate_info'] ?? '' ) ),
				'certificate_points'     => Rev::of( $points[ PointsEvent::CERTIFICATE_ISSUED->value ] ),
				'attendance_points'      => Rev::of( $points[ PointsEvent::ATTENDANCE_CERTIFICATE->value ] ),
			),
		);
	}

	private static function page( Course $course ): array {
		$choices = array(
			array(
				'value' => 'single-rooster_course',
				'label' => __( 'Rooster LMS course page (ours)', 'rooster-lms' ),
				'group' => 'ours',
			),
		);
		if ( did_action( 'elementor/loaded' ) || defined( 'ELEMENTOR_VERSION' ) ) {
			$posts = get_posts(
				array(
					'post_type'              => 'elementor_library',
					'post_status'            => 'publish',
					'numberposts'            => self::CHOICE_LIMIT,
					'orderby'                => 'title',
					'order'                  => 'ASC',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
					'suppress_filters'       => false,
				)
			);
			foreach ( $posts as $p ) {
				$choices[] = array(
					'value' => 'elementor-' . (int) $p->ID,
					'label' => '' !== trim( (string) $p->post_title ) ? (string) $p->post_title : '#' . (int) $p->ID,
					'group' => 'elementor',
				);
			}
		}
		if ( wp_is_block_theme() ) {
			foreach ( get_block_templates( array( 'post_type' => PostTypes::COURSE ), 'wp_template' ) as $tpl ) {
				if ( 'single-rooster_course' !== $tpl->slug && str_starts_with( (string) $tpl->slug, 'single-rooster_course-' ) ) {
					$choices[] = array(
						'value' => PageTemplates::clean( (string) $tpl->slug ),
						'label' => '' !== (string) $tpl->title ? (string) $tpl->title : (string) $tpl->slug,
						'group' => 'theme',
					);
				}
			}
		}
		return array(
			'template'  => $course->page_template,
			'inherited' => '' === $course->page_template ? PageTemplates::resolve( $course->id ) : '',
			'choices'   => $choices,
			'revs'      => array( 'page_template' => Rev::of( $course->page_template ) ),
		);
	}

	private static function staff( Course $course, string $lang, int $user_id ): array {
		$staff = Services::course_staff()->for_course( $course->id );
		if ( array() !== $staff ) {
			cache_users( array_map( 'intval', array_keys( $staff ) ) );
			\RoosterLMS\UI\Avatar::prime( array_keys( $staff ) );
		}
		$rows      = array();
		$principal = false;
		foreach ( $staff as $id => $role ) {
			$user = get_userdata( (int) $id );
			if ( ! $user instanceof \WP_User ) {
				continue;
			}
			$is_principal = ! $principal && $role->is_instructor();
			$principal    = $principal || $is_principal;
			$rows[]       = array(
				'user_id'   => (int) $id,
				'name'      => (string) $user->display_name,
				'avatar'    => \RoosterLMS\UI\Avatar::url( (int) $id, 48 ),
				'role'      => ( StaffRole::PRINCIPAL === $role ? StaffRole::INSTRUCTOR : $role )->slug(),
				'principal' => $is_principal,
			);
		}
		$persons = null;
		if ( user_can( $user_id, 'rooster_lms_link_persons', PersonTarget::COURSE->value, $course->id ) ) {
			$links   = Services::person_repo()->links_to( PersonTarget::COURSE, array( $course->id ), null );
			$roles   = array();
			$vocab   = Services::person_vocabularies()->all( Vocabulary::ROLE );
			$names   = array() === $vocab ? array() : Services::person_vocabularies()->names( Vocabulary::ROLE, array_map( static fn( $v ): int => (int) $v->id, $vocab ), $lang );
			foreach ( $vocab as $item ) {
				$roles[] = array(
					'value' => (int) $item->id,
					'label' => (string) ( $names[ $item->id ] ?? '' ),
				);
			}
			$persons = PersonShapes::set(
				array(
					'links' => $links,
					'hash'  => LinkService::hash( $links ),
				),
				$lang,
				array(
					'target_type' => PersonTarget::COURSE->slug(),
					'target_id'   => $course->id,
				)
			) + array( 'roles' => $roles );
		}
		return array(
			'staff'   => $rows,
			'roles'   => array_map(
				static fn( StaffRole $r ): array => array(
					'value' => $r->slug(),
					'label' => $r->label(),
				),
				StaffRole::assignable()
			),
			'can'     => user_can( $user_id, InstructorCaps::MANAGE_STAFF, $course->id ),
			'persons' => $persons,
			'revs'    => array( 'staff' => Rev::of( self::staff_value( $staff ) ) ),
		);
	}

	public static function staff_value( array $staff ): array {
		$out = array();
		foreach ( $staff as $id => $role ) {
			$out[] = array( (int) $id, $role->value );
		}
		return $out;
	}

	private static function links( Course $course, string $lang ): array {
		$value   = self::links_value( $course );
		$later   = Services::course_links()->later_editions( $course->id );
		$choices = self::course_choices( $course->id, array_merge( array( $course->edition_of, $value['continues'] ), $value['related'], $later ), $lang, 0 );
		return array(
			'edition_of' => $value['edition_of'],
			'continues'  => $value['continues'],
			'related'    => $value['related'],
			'later'      => array_map(
				static fn( int $id ): array => array(
					'id'    => $id,
					'title' => self::title_of( $choices, $id ),
				),
				$later
			),
			'choices'    => $choices,
			'can_copy'   => current_user_can( 'edit_rooster_courses' ), // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course post type's primitive.
			'revs'       => array( 'links' => Rev::of( $value ) ),
		);
	}

	public static function links_value( Course $course ): array {
		$next    = 0;
		$related = array();
		foreach ( Services::course_links()->links( $course->id ) as $link ) {
			if ( LinkKind::CONTINUES === $link['kind'] && 0 === $next ) {
				$next = (int) $link['linked_id'];
			} elseif ( LinkKind::RELATED === $link['kind'] ) {
				$related[] = (int) $link['linked_id'];
			}
		}
		sort( $related );
		return array(
			'edition_of' => $course->edition_of,
			'continues'  => $next,
			'related'    => $related,
		);
	}

	private static function live( Course $course, string $lang, int $user_id ): array {
		$venues = Services::venue_repo()->all( \RoosterLMS\Venues\Venue::ACTIVE );
		$ids    = array_map( static fn( $v ): int => (int) $v->id, $venues );
		if ( $course->venue_id > 0 && ! in_array( $course->venue_id, $ids, true ) ) {
			$kept = Services::venue_repo()->get( $course->venue_id );
			if ( null !== $kept ) {
				$venues[] = $kept;
			}
		}
		$repo     = Services::live_session_repo();
		$sessions = $repo->for_course( $course->id );
		$titles   = array() === $sessions ? array() : $repo->titles( $sessions, $lang );
		$next     = array() === $sessions ? array() : $repo->next_occurrences( array_map( static fn( $s ): int => (int) $s->id, $sessions ), new \DateTimeImmutable( '@' . Clock::timestamp() ) );
		$can      = Services::live_visibility()->can_edit_course( $course->id, $user_id );
		$rows     = array();
		foreach ( $sessions as $s ) {
			$rows[] = array(
				'id'        => (int) $s->id,
				'title'     => (string) ( $titles[ $s->id ] ?? '' ),
				'placement' => \RoosterLMS\Live\Placement::LESSON === $s->placement ? 'lesson' : 'activity',
				'provider'  => LivePage::provider_label( $s->provider ),
				'when'      => trim( wp_strip_all_tags( LivePage::when_html( $s, $next[ $s->id ] ?? null ) ) ),
				'cancelled' => SessionState::CANCELLED === $s->state,
				'edit_url'  => $can && Services::live_visibility()->can_edit( $s, $user_id ) ? LivePage::edit_url( $s->id ) : '',
			);
		}
		$late    = $can ? \RoosterLMS\Live\SyncStatus::out_of_sync( $sessions ) : array();
		$presets = array( 'course' => $course->id );
		return array(
			'delivery'      => $course->delivery->slug(),
			'venue_id'      => $course->venue_id,
			'venues'        => array_map(
				static fn( $v ): array => array(
					'value' => (int) $v->id,
					'label' => $v->name . ( '' !== $v->city ? ' · ' . $v->city : '' ) . ( $v->is_active() ? '' : ' (' . __( 'archived', 'rooster-lms' ) . ')' ),
				),
				$venues
			),
			'venues_url'    => current_user_can( VenuesPage::CAP ) ? VenuesPage::url( array( 'action' => 'new' ) ) : '', // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- AdminModule::SETTINGS_CAP.
			'capacity'      => $course->capacity,
			'places_left'   => Services::capacity()->remaining( $course->id ),
			'attendance'    => $course->attendance_required,
			'meeting_links' => $course->meeting_links,
			'links_default' => LiveSettings::hide_ended_links(),
			'links_ended'   => Services::live_session_repo()->course_ended( $course->id, new \DateTimeImmutable( '@' . Clock::timestamp() ) ),
			'sessions'      => $rows,
			'out_of_sync'   => count( $late ),
			'providers'     => array_values( array_map( static fn( $p ): string => $p->label(), Services::live_providers()->available() ) ),
			'can'           => $can,
			'add'           => $can ? array(
				'lesson'   => LivePage::new_url( array( 'placement' => 'lesson' ) + $presets ),
				'activity' => LivePage::new_url( array( 'placement' => 'activity' ) + $presets ),
			) : null,
			'revs'          => Revs::of( Revs::pick( Revs::setting_values( $course ), array( 'venue', 'capacity', 'attendance', 'delivery', 'meeting_links' ) ) ),
		);
	}

	private static function exams( Course $course, string $lang ): array {
		$placements = Services::curriculum_repo()->placements_of_course( $course->id );
		$units      = Services::unit_repo()->get_many( array_map( static fn( $p ): int => (int) $p->item->unit_id, $placements ) );
		$quizzes    = array();
		foreach ( $placements as $p ) {
			$unit = $units[ $p->item->unit_id ] ?? null;
			if ( null !== $unit && UnitType::QUIZ === $unit->type ) {
				$quizzes[] = array( $p, $unit );
			}
		}
		$titles = array() === $quizzes ? array() : Services::posts()->titles( ObjectType::UNIT, array_map( static fn( array $q ): int => (int) $q[1]->id, $quizzes ), $lang );
		$items  = array_map( static fn( array $q ): int => (int) $q[0]->item->id, $quizzes );
		if ( array() !== $items ) {
			Services::policy_repo()->placements( $items );
		}
		$sealed = array() === $quizzes ? array() : \RoosterLMS\Admin\PlacementPolicyBox::sealed( $course->id );
		$tz     = wp_timezone();
		$rows   = array();
		foreach ( $quizzes as $q ) {
			list( $placement, $unit ) = $q;
			$item                     = $placement->item;
			$mode                     = QuizMode::tryFrom( $unit->quiz_mode ) ?? QuizMode::GRADED;
			$eff                      = Services::policy_resolver()->for_scope( $item->id, 0, 0 );
			$held                     = $sealed[ $item->id ] ?? null;
			$rows[]                   = array(
				'item_id' => (int) $item->id,
				'unit_id' => (int) $unit->id,
				'title'   => (string) ( $titles[ $unit->id ]['title'] ?? '' ),
				'scores'  => $mode->scores(),
				'summary' => PolicyForm::window_text( $eff->window, $tz ) . ' · ' . $eff->disclosure->label(),
				'sealed'  => null === $held ? 0 : (int) $held['count'],
				'links'   => array(
					'results' => AdminModule::page_url( AdminModule::RELEASE_SLUG, array( 'item' => $item->id ) ),
					'timing'  => AdminModule::page_url( AdminModule::TIMING_SLUG, array( 'item' => $item->id ) ),
				),
			);
		}
		$warnings = array();
		foreach ( array( 'release_falls_back', 'per_learner_release', 'retake_reveals_keys', 'if_passed_reveals', 'set_pass_mark' ) as $code ) {
			$warnings[ $code ] = PolicyForm::warning_text( $code );
		}
		return array(
			'quizzes'  => $rows,
			'fields'   => array() === $rows ? array() : self::policy_fields(),
			'warnings' => $warnings,
			'zone'     => $tz->getName(),
			'notes'    => array( 'adaptive' => wp_strip_all_tags( PolicyForm::adaptive_note() ) ),
		);
	}

	public static function policy_fields(): array {
		$labels = PolicyForm::field_labels();
		$out    = array();
		foreach ( PolicyForm::PLACEMENT_FIELDS as $field ) {
			$def = array(
				'key'      => $field,
				'label'    => (string) ( $labels[ $field ] ?? $field ),
				'lockable' => in_array( $field, PolicyValues::ORG_FIELDS, true ),
			);
			if ( 'window' === $field ) {
				$def['type']    = 'window';
				$def['anchors'] = self::pairs( PolicyForm::anchor_labels() );
			} elseif ( 'question_time_sec' === $field || 'max_attempts' === $field ) {
				$def['type'] = 'number';
				$def['min']  = 'question_time_sec' === $field ? PolicyValues::QUESTION_TIME_MIN : 0;
				$def['max']  = 'question_time_sec' === $field ? PolicyValues::QUESTION_TIME_MAX : 65535;
			} else {
				$def['type']    = in_array( $field, array( 'allow_back', 'timed', 'retake_after_pass' ), true ) ? 'bool' : ( 'time_factor' === $field ? 'int' : 'choice' );
				$def['options'] = self::pairs( PolicyForm::options( $field ) );
			}
			$out[] = $def;
		}
		return array_merge( $out, self::extra_fields() );
	}

	public static function extra_fields(): array {
		$fields = PolicyValues::extra_fields();
		$org    = PolicyForm::org_extras();
		$out    = array();
		foreach ( PolicyValues::extras_at( PolicyLevel::PLACEMENT ) as $key ) {
			$f = $fields[ $key ];
			if ( $f['hidden'] ) {
				continue;
			}
			$def = array(
				'key'      => $key,
				'label'    => $f['label'],
				'extra'    => true,
				'help'     => $f['help'],
				'group'    => '' !== $f['group'] ? $f['group'] : __( 'More settings', 'rooster-lms' ),
				'lockable' => in_array( $key, $org, true ),
			);
			if ( 'bool' === $f['type'] ) {
				$def['type']    = 'bool';
				$def['options'] = self::pairs(
					array(
						'1' => __( 'Yes', 'rooster-lms' ),
						'0' => __( 'No', 'rooster-lms' ),
					)
				);
			} elseif ( 'enum' === $f['type'] || 'set' === $f['type'] ) {
				$labels = array();
				foreach ( $f['values'] as $value ) {
					$labels[ $value ] = $f['labels'][ $value ] ?? $value;
				}
				$def['type']    = 'enum' === $f['type'] ? 'choice' : 'set';
				$def['options'] = self::pairs( $labels );
			} else {
				$def['type'] = 'number';
				$def['min']  = $f['min'];
				$def['max']  = $f['max'];
				$def['step'] = 'int' === $f['type'] ? '1' : 'any';
			}
			$out[] = $def;
		}
		return $out;
	}

	private static function connections( Course $course, string $lang, int $user_id ): array {
		$model   = new CourseConnections( $course->id );
		$lessons = 0;
		$quizzes = 0;
		$placed  = array_map( static fn( $p ): int => (int) $p->item->unit_id, Services::curriculum_repo()->placements_of_course( $course->id ) );
		foreach ( Services::unit_repo()->get_many( $placed ) as $unit ) {
			if ( UnitType::QUIZ === $unit->type ) {
				++$quizzes;
			} else {
				++$lessons;
			}
		}
		$forms    = $model->feedback_forms();
		$names    = array() === $forms ? array() : Services::posts()->titles( ObjectType::UNIT, array_map( static fn( $f ): int => (int) $f->unit_id, $forms ), $lang );
		$plans    = $model->plans( $lang );
		$plan_ids = array_values( array_unique( array_merge( $plans['direct'], array_keys( $plans['via'] ) ) ) );
		$ptitles  = array() === $plans['plans'] ? array() : $model->plan_titles( array_keys( $plans['plans'] ), $lang );
		$reach    = $model->reach();
		$see_orgs = user_can( $user_id, AdminModule::ORGS_CAP );
		$manage   = user_can( $user_id, 'edit_post', $course->home_post_id ) && user_can( $user_id, PlanService::CAP );
		$rows     = array();
		foreach ( $plan_ids as $id ) {
			$plan = $plans['plans'][ $id ] ?? null;
			if ( null === $plan ) {
				continue;
			}
			$via = array();
			foreach ( $plans['via'][ $id ] ?? array() as $category ) {
				$via[] = (string) ( $plans['categories'][ $category ] ?? '#' . $category );
			}
			$rows[] = array(
				'id'     => (int) $id,
				'title'  => (string) ( $ptitles[ $id ] ?? '#' . $id ),
				'direct' => in_array( $id, $plans['direct'], true ),
				'via'    => $via,
				'active' => PlanStatus::ACTIVE === $plan->status,
				'url'    => user_can( $user_id, PlanService::CAP ) ? PlansPage::edit_url( (int) $id ) : '',
			);
		}
		$choices = array();
		if ( $manage ) {
			foreach ( $plans['plans'] as $id => $plan ) {
				if ( PlanKind::INDIVIDUAL === $plan->kind && PlanStatus::ARCHIVED !== $plan->status && ! in_array( $id, $plans['direct'], true ) ) {
					$choices[ (int) $id ] = (string) ( $ptitles[ $id ] ?? '#' . $id );
				}
			}
		}
		$choices = Fold::sort_titles( $choices );
		$terms   = get_the_terms( $course->home_post_id, Taxonomies::COURSE_CATEGORY );
		$staff   = Services::course_staff()->for_course( $course->id );
		return array(
			'counts'   => array(
				'lessons'       => $lessons,
				'quizzes'       => $quizzes,
				'feedback'      => count( $forms ),
				'live'          => count( Services::live_session_repo()->for_course( $course->id ) ),
				'prerequisites' => $course->prereq_count,
				'required_by'   => (int) $reach['required_count'],
				'audiences'     => count( Services::audience_repo()->for_courses( array( $course->id ) )[ $course->id ] ?? array() ),
				'instructors'   => count( $staff ),
				'categories'    => is_array( $terms ) ? count( $terms ) : 0,
				'plans'         => count( $plan_ids ),
				'organisations' => (int) $reach['org_count'],
				'runs'          => (int) $reach['run_count'],
				'related'       => count( $reach['links'] ),
			),
			'categories' => is_array( $terms ) ? array_values( array_map( static fn( \WP_Term $t ): string => html_entity_decode( (string) $t->name, ENT_QUOTES ), $terms ) ) : array(),
			'feedback'   => array(
				'forms'  => array_map(
					static fn( $f ): array => array(
						'id'    => (int) $f->id,
						'title' => (string) ( $names[ $f->unit_id ]['title'] ?? '' ),
						'edit'  => (string) get_edit_post_link( (int) ( $names[ $f->unit_id ]['post_id'] ?? 0 ), 'raw' ),
					),
					$forms
				),
				'attach' => CourseConnectionsBox::attach_form_url( $course->id, $course->home_post_id ),
				'new'    => CourseConnectionsBox::new_survey_url( $course->id, $course->home_post_id ),
			),
			'plans'      => array(
				'rows'    => $rows,
				'choices' => array_map(
					static fn( int $id, string $title ): array => array(
						'value' => $id,
						'label' => $title,
					),
					array_keys( $choices ),
					array_values( $choices )
				),
				'can'     => $manage,
			),
			'see_orgs'   => $see_orgs,
			'revs'       => array( 'plans' => Rev::of( $plans['direct'] ) ),
		);
	}

	public static function course_choices( int $course_id, array $keep, string $lang, int $user_id ): array {
		$keep    = array_values( array_filter( array_map( 'intval', $keep ) ) );
		$ids     = array_values( array_diff( array_unique( array_merge( Services::course_repo()->active_ids( self::COURSE_LIMIT ), $keep ) ), array( $course_id ) ) );
		$courses = Services::course_repo()->get_many( $ids );
		$homes   = array();
		foreach ( $courses as $c ) {
			$homes[] = $c->home_post_id;
		}
		if ( array() !== $homes ) {
			_prime_post_caches( $homes, false, false );
		}
		$user     = $user_id > 0 ? $user_id : get_current_user_id();
		$readable = array();
		foreach ( $courses as $c ) {
			if ( in_array( (int) $c->id, $keep, true ) || user_can( $user, 'read_post', $c->home_post_id ) ) {
				$readable[] = (int) $c->id;
			}
		}
		$out = array();
		foreach ( Services::posts()->titles( ObjectType::COURSE, $readable, $lang ) as $id => $entry ) {
			$out[ (int) $id ] = (string) $entry['title'];
		}
		$list = array();
		foreach ( Fold::sort_titles( $out ) as $id => $title ) {
			$list[] = array(
				'value' => (int) $id,
				'label' => $title,
			);
		}
		return $list;
	}

	private static function title_of( array $choices, int $id ): string {
		foreach ( $choices as $c ) {
			if ( $c['value'] === $id ) {
				return $c['label'];
			}
		}
		return '#' . $id;
	}

	private static function pairs( array $map ): array {
		$out = array();
		foreach ( $map as $value => $label ) {
			$out[] = array(
				'value' => (string) $value,
				'label' => (string) $label,
			);
		}
		return $out;
	}
}
