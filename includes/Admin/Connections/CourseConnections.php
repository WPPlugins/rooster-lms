<?php

namespace RoosterLMS\Admin\Connections;

use RoosterLMS\Admin\UnitCoursesBox;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\LinkKind;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Feedback\FeedbackForm;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Plans\Plan;
use RoosterLMS\Plans\PlanKind;

defined( 'ABSPATH' ) || exit;

final class CourseConnections {

	public const FORM_LIMIT = 200;

	public const PLAN_LIMIT = 500;

	public const ORG_LIMIT = 10;

	public const RUN_LIMIT = 10;

	public const COURSE_LIMIT = 200;

	public const COURSE_ARG  = UnitCoursesBox::COURSE_ARG;
	public const SECTION_ARG = UnitCoursesBox::SECTION_ARG;

	private ?array $forms = null;

	private ?array $plans = null;

	private ?array $reach = null;

	public function __construct( public readonly int $course_id ) {}

	public static function new_unit_url( string $post_type, int $course_id, string $section = 'last' ): string {
		return add_query_arg(
			array(
				'post_type'       => $post_type,
				self::COURSE_ARG  => $course_id,
				self::SECTION_ARG => $section,
			),
			admin_url( 'post-new.php' )
		);
	}

	public function feedback_forms(): array {
		if ( null === $this->forms ) {
			$this->forms = array();
			$rows        = Db::rows(

					'SELECT f.* FROM %i f WHERE f.course_id = %d OR ( f.course_id = 0 AND f.state = %d ) ORDER BY f.course_id DESC, f.position, f.id LIMIT %d',
					Db::table( 'feedback_forms' ),
					$this->course_id,
					FeedbackForm::ACTIVE,
					self::FORM_LIMIT

			);
			foreach ( $rows as $row ) {
				$this->forms[] = FeedbackForm::from_row( $row );
			}
		}
		return $this->forms;
	}

	public function plans( string $lang = '' ): array {
		if ( null === $this->plans ) {
			global $wpdb;
			$lang    = '' !== $lang ? $lang : Switcher::current();
			$default = Providers::current()->default_language();
			$rows    = Db::rows(

					'SELECT p.*, pc.course_id AS rl_course, pc.category_id AS rl_category, ct.lang AS rl_lang, t.name AS rl_name
					FROM %i p
					LEFT JOIN %i pc ON pc.plan_id = p.id AND ( pc.course_id = %d OR ( pc.course_id = 0 AND pc.category_id IN (
						SELECT cp.ancestor_id FROM %i co
						JOIN %i c ON c.id = co.category_id AND c.state = 1 AND c.taxonomy = %d
						JOIN %i cp ON cp.descendant_id = co.category_id
						WHERE co.object_type = %d AND co.object_id = %d
					) ) )
					LEFT JOIN %i ct ON ct.category_id = pc.category_id AND pc.category_id > 0
					LEFT JOIN %i t ON t.term_id = ct.term_id
					WHERE p.kind = %d
					ORDER BY p.sort, p.id, pc.category_id
					LIMIT %d',
					Db::table( 'plans' ),
					Db::table( 'plan_courses' ),
					$this->course_id,
					Db::table( 'category_objects' ),
					Db::table( 'categories' ),
					CategoryTaxonomy::COURSE->value,
					Db::table( 'category_paths' ),
					ObjectType::COURSE->value,
					$this->course_id,
					Db::table( 'category_terms' ),
					$wpdb->terms,
					PlanKind::INDIVIDUAL->value,
					self::PLAN_LIMIT

			);
			$out     = array(
				'plans'      => array(),
				'direct'     => array(),
				'via'        => array(),
				'categories' => array(),
			);
			$rank    = array();
			foreach ( $rows as $row ) {
				$course   = (int) $row['rl_course'];
				$category = (int) $row['rl_category'];
				$row_lang = (string) $row['rl_lang'];
				$name     = (string) $row['rl_name'];
				unset( $row['rl_course'], $row['rl_category'], $row['rl_lang'], $row['rl_name'] );
				$plan = $out['plans'][ (int) $row['id'] ] ?? Plan::from_row( $row );

				$out['plans'][ $plan->id ] = $plan;
				if ( $course === $this->course_id && $course > 0 ) {
					if ( ! in_array( $plan->id, $out['direct'], true ) ) {
						$out['direct'][] = $plan->id;
					}
				} elseif ( 0 === $course && $category > 0 ) {
					if ( ! in_array( $category, $out['via'][ $plan->id ] ?? array(), true ) ) {
						$out['via'][ $plan->id ][] = $category;
					}
					$score = $row_lang === $lang ? 3 : ( $row_lang === $default ? 2 : ( '' !== $name ? 1 : 0 ) );
					if ( $score > ( $rank[ $category ] ?? -1 ) ) {
						$rank[ $category ]              = $score;
						$out['categories'][ $category ] = html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					}
				}
			}
			$this->plans = $out;
		}
		return $this->plans;
	}

	public function plan_titles( array $plan_ids, string $lang, array $also_prime = array() ): array {
		$plan_ids = array_values( array_unique( array_filter( array_map( 'intval', $plan_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$lang     = '' !== $lang ? $lang : Language::site_language();
		$posts    = array();
		if ( array() !== $plan_ids ) {
			$rows = Db::rows( 'SELECT object_id, post_id, lang FROM %i WHERE object_type = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $plan_ids ), '%d' ) ) . ') ORDER BY object_id, post_id', array_merge( array( Db::table( 'object_posts' ), ObjectType::PLAN->value ), $plan_ids ) );
			foreach ( $rows as $row ) {
				$plan = (int) $row['object_id'];
				if ( (string) $row['lang'] === $lang || ! isset( $posts[ $plan ] ) ) {
					$posts[ $plan ] = (int) $row['post_id'];
				}
			}
			foreach ( $this->plans()['plans'] as $plan ) {
				if ( ! isset( $posts[ $plan->id ] ) && $plan->home_post_id > 0 && in_array( $plan->id, $plan_ids, true ) ) {
					$posts[ $plan->id ] = $plan->home_post_id;
				}
			}
		}
		$prime = array_values( array_unique( array_filter( array_merge( array_values( $posts ), array_map( 'intval', $also_prime ) ) ) ) );
		if ( array() !== $prime ) {
			_prime_post_caches( $prime, false, false );
		}
		$out = array();
		foreach ( $plan_ids as $id ) {
			$title      = isset( $posts[ $id ] ) ? Services::posts()->title( $posts[ $id ] ) : '';
			$out[ $id ] = '' !== trim( $title ) ? $title : sprintf(
				/* translators: %d: plan ID. */
				__( 'Plan %d', 'rooster-lms' ),
				$id
			);
		}
		return $out;
	}

	public function reach(): array {
		if ( null === $this->reach ) {
			$id   = $this->course_id;
			$rows = Db::rows(

					'(SELECT 1 AS k, COUNT(*) AS n, 0 AS id, 0 AS org_id, 0 AS seq, \'\' AS name, NULL AS starts_at, NULL AS ends_at, 0 AS state FROM %i WHERE course_id = %d)
					UNION ALL (SELECT 2, 0, org_id, org_id, org_id, \'\', NULL, NULL, 0 FROM %i WHERE course_id = %d ORDER BY org_id LIMIT %d)
					UNION ALL (SELECT 3, COUNT(*), 0, 0, 0, \'\', NULL, NULL, 0 FROM %i WHERE course_id = %d)
					UNION ALL (SELECT 4, 0, id, org_id, id, name, starts_at, ends_at, state FROM %i WHERE course_id = %d ORDER BY starts_at DESC, id DESC LIMIT %d)
					UNION ALL (SELECT 5, 0, course_id, 0, course_id, \'\', NULL, NULL, 0 FROM %i WHERE requires_course_id = %d ORDER BY course_id LIMIT %d)
					UNION ALL (SELECT 6, 0, linked_id, 0, sort, \'\', NULL, NULL, kind FROM %i WHERE course_id = %d ORDER BY sort, linked_id LIMIT %d)
					UNION ALL (SELECT 7, COUNT(*), 0, 0, 0, \'\', NULL, NULL, 0 FROM %i WHERE requires_course_id = %d)',
					Db::table( 'org_catalogue' ),
					$id,
					Db::table( 'org_catalogue' ),
					$id,
					self::ORG_LIMIT,
					Db::table( 'offerings' ),
					$id,
					Db::table( 'offerings' ),
					$id,
					self::RUN_LIMIT,
					Db::table( 'course_prereqs' ),
					$id,
					self::COURSE_LIMIT,
					Db::table( 'course_links' ),
					$id,
					self::COURSE_LIMIT,
					Db::table( 'course_prereqs' ),
					$id

			);
			$by   = array_fill_keys( array( 2, 4, 5, 6 ), array() );
			$out  = array(
				'org_count'      => 0,
				'org_ids'        => array(),
				'run_count'      => 0,
				'runs'           => array(),
				'required_count' => 0,
				'required_by'    => array(),
				'links'          => array(),
			);
			foreach ( $rows as $row ) {
				$k = (int) $row['k'];
				if ( 1 === $k ) {
					$out['org_count'] = (int) $row['n'];
				} elseif ( 3 === $k ) {
					$out['run_count'] = (int) $row['n'];
				} elseif ( 7 === $k ) {
					$out['required_count'] = (int) $row['n'];
				} elseif ( isset( $by[ $k ] ) ) {
					$by[ $k ][] = $row;
				}
			}
			usort( $by[2], static fn( array $a, array $b ): int => (int) $a['seq'] <=> (int) $b['seq'] );
			usort( $by[4], static fn( array $a, array $b ): int => array( (string) $b['starts_at'], (int) $b['seq'] ) <=> array( (string) $a['starts_at'], (int) $a['seq'] ) );
			usort( $by[5], static fn( array $a, array $b ): int => (int) $a['seq'] <=> (int) $b['seq'] );
			usort( $by[6], static fn( array $a, array $b ): int => array( (int) $a['seq'], (int) $a['id'] ) <=> array( (int) $b['seq'], (int) $b['id'] ) );
			foreach ( $by[2] as $row ) {
				$out['org_ids'][] = (int) $row['id'];
			}
			foreach ( $by[4] as $row ) {
				$out['runs'][] = array(
					'id'        => (int) $row['id'],
					'org_id'    => (int) $row['org_id'],
					'name'      => (string) $row['name'],
					'starts_at' => (string) $row['starts_at'],
					'ends_at'   => (string) $row['ends_at'],
					'state'     => (int) $row['state'],
				);
			}
			foreach ( $by[5] as $row ) {
				$out['required_by'][] = (int) $row['id'];
			}
			foreach ( $by[6] as $row ) {
				$out['links'][] = array(
					'linked_id' => (int) $row['id'],
					'kind'      => LinkKind::tryFrom( (int) $row['state'] ) ?? LinkKind::RELATED,
				);
			}
			$this->reach = $out;
		}
		return $this->reach;
	}
}
