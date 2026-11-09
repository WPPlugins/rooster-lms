<?php

namespace RoosterLMS\Admin\Courses;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\CourseLearners\CourseLearnersPage;
use RoosterLMS\Admin\TranslationLinks;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Categories\CourseOrder;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Core\InstructorCaps;
use RoosterLMS\CourseBuilder\EditorPreference;
use RoosterLMS\CourseBuilder\Lessons\Kinds;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\SessionState;
use RoosterLMS\UI\KindIcon;

defined( 'ABSPATH' ) || exit;

final class CoursesTree {

	public const CATEGORY = 'category';
	public const COURSE   = 'course';
	public const SECTION  = 'section';
	public const ITEM     = 'item';

	public const VIEWS = array( 'all', 'published', 'draft', 'archived', 'trash', 'uncategorised' );

	public const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	public const BUILDER_SLUG = 'rooster-lms-course';

	public static function builder_url( int $course_id ): string {
		return add_query_arg(
			array(
				'page'   => self::BUILDER_SLUG,
				'course' => $course_id,
			),
			admin_url( 'admin.php' )
		);
	}

	public static function parse( string $row ): ?array {
		if ( 1 === preg_match( '/^k(\d{1,19})$/', $row, $m ) ) {
			return array(
				'kind'     => self::CATEGORY,
				'category' => (int) $m[1],
				'course'   => 0,
				'id'       => (int) $m[1],
			);
		}
		if ( 1 !== preg_match( '/^k(\d{1,19})-c(\d{1,19})(?:-([si])(\d{1,19}))?$/', $row, $m ) || (int) $m[2] <= 0 ) {
			return null;
		}
		$kind = self::COURSE;
		if ( isset( $m[3] ) && '' !== $m[3] ) {
			$kind = 's' === $m[3] ? self::SECTION : self::ITEM;
		}
		return array(
			'kind'     => $kind,
			'category' => (int) $m[1],
			'course'   => (int) $m[2],
			'id'       => self::COURSE === $kind ? (int) $m[2] : (int) $m[4],
		);
	}

	public static function columns(): array {
		$out = array(
			array(
				'key'    => 'title',
				'label'  => __( 'Title', 'rooster-lms' ),
				'sticky' => true,
				'edit'   => true,
				'sort'   => 'text',
			),
			array(
				'key'      => 'status',
				'label'    => __( 'Status', 'rooster-lms' ),
				'hideable' => true,
				'sort'     => 'text',
			),
		);
		if ( array() !== Names::other_languages() ) {
			$out[] = array(
				'key'      => 'languages',
				'label'    => __( 'Languages', 'rooster-lms' ),
				'class'    => 'rooster-lms-courses__wide',
				'hideable' => true,
			);
		}
		$out[] = array(
			'key'      => 'lessons',
			'label'    => __( 'Lessons', 'rooster-lms' ),
			'hideable' => true,
			'sort'     => 'number',
		);
		$out[] = array(
			'key'      => 'learners',
			'label'    => __( 'Learners', 'rooster-lms' ),
			'class'    => 'rooster-lms-courses__wide',
			'hideable' => true,
			'sort'     => 'number',
		);
		$out[] = array(
			'key'      => 'created',
			'label'    => __( 'Created', 'rooster-lms' ),
			'class'    => 'rooster-lms-courses__wide',
			'hideable' => true,
			'sort'     => 'date',
		);
		$out[] = array(
			'key'      => 'updated',
			'label'    => __( 'Updated', 'rooster-lms' ),
			'class'    => 'rooster-lms-courses__wide',
			'hideable' => true,
			'sort'     => 'date',
		);
		$out[] = array(
			'key'      => 'editor',
			'label'    => __( 'Last edited by', 'rooster-lms' ),
			'class'    => 'rooster-lms-courses__wide',
			'hideable' => true,
			'sort'     => 'text',
		);
		return $out;
	}

	public static function load( int $user_id, string $lang ): array {
		global $wpdb;
		$lang    = Language::normalize( $lang );
		$default = Names::default_language();
		$out     = array(
			'categories' => array(),
			'courses'    => array(),
			'filings'    => array(),
			'shown_in'   => array(),
			'positions'  => array(),
			'authors'    => array(),
			'names'      => array(),
			'lang'       => $lang,
			'default'    => $default,
		);
		$rows = Db::rows(

				'SELECT c.id, c.parent_id, c.depth, c.tree_rank, c.course_order, ct.lang, ct.term_id, t.name
				FROM %i c
				LEFT JOIN %i ct ON ct.category_id = c.id
				LEFT JOIN %i t ON t.term_id = ct.term_id
				WHERE c.taxonomy = %d AND c.state = 1
				ORDER BY c.tree_rank, c.id',
				Db::table( 'categories' ),
				Db::table( 'category_terms' ),
				$wpdb->terms,
				CategoryTaxonomy::COURSE->value

		);
		foreach ( $rows as $row ) {
			$id   = (int) $row['id'];
			$rank = null === $row['lang'] ? 9 : ( Language::normalize( (string) $row['lang'] ) === $lang ? 0 : ( Language::normalize( (string) $row['lang'] ) === $default ? 1 : 2 ) );
			if ( ! isset( $out['categories'][ $id ] ) ) {
				$out['categories'][ $id ] = array(
					'id'     => $id,
					'parent' => (int) $row['parent_id'],
					'depth'  => (int) $row['depth'],
					'order'  => CourseOrder::tryFrom( (int) $row['course_order'] ) ?? CourseOrder::MANUAL,
					'name'   => '',
					'term'   => 0,
					'rank'   => 99,
				);
			}
			if ( null !== $row['name'] && $rank < $out['categories'][ $id ]['rank'] ) {
				$out['categories'][ $id ]['name'] = html_entity_decode( (string) $row['name'], ENT_QUOTES, 'UTF-8' );
				$out['categories'][ $id ]['term'] = (int) $row['term_id'];
				$out['categories'][ $id ]['rank'] = $rank;
			}
		}
		$scope = InstructorCaps::admin_list_scope( PostTypes::COURSE, $user_id );
		if ( null !== $scope && array() === $scope ) {
			return $out;
		}
		foreach ( Db::rows( 'SELECT category_id, object_id FROM %i WHERE object_type = %d ORDER BY category_id, position = 0, position, object_id DESC', Db::table( 'category_objects' ), ObjectType::COURSE->value ) as $row ) {
			$out['filings'][ (int) $row['object_id'] ][] = (int) $row['category_id'];
			$out['positions'][ (int) $row['category_id'] ][] = (int) $row['object_id'];
		}
		foreach ( $out['filings'] as $course_id => $cats ) {
			$out['shown_in'][ $course_id ] = self::deepest( $cats, $out['categories'] );
		}
		$sql = SqlPart::of(
			'SELECT c.id, c.state, c.home_post_id, c.created_by, c.updated_at, COALESCE(cs.learners, 0) AS learners, op.post_id, op.lang,
				p.post_title, p.post_status, p.post_author, p.post_name, p.post_modified_gmt, p.post_date_gmt, p.post_date, pm.meta_value AS edit_last
			FROM %i c
			JOIN %i op ON op.object_type = %d AND op.object_id = c.id
			JOIN %i p ON p.ID = op.post_id
			LEFT JOIN %i cs ON cs.course_id = c.id
			LEFT JOIN %i pm ON pm.post_id = p.ID AND pm.meta_key = %s',
			Db::table( 'courses' ),
			Db::table( 'object_posts' ),
			ObjectType::COURSE->value,
			$wpdb->posts,
			Db::table( 'course_stats' ),
			$wpdb->postmeta,
			'_edit_last'
		);
		if ( null !== $scope ) {
			$sql = $sql->add( SqlPart::of( ' WHERE 1 = 1' )->add( SqlPart::and_in( 'op.post_id', $scope ) ) );
		}
		$authors = array();
		$editors = array();
		foreach ( Db::rows( $sql->add( ' ORDER BY c.id, op.post_id' ) ) as $row ) {
			$id = (int) $row['id'];
			if ( ! isset( $out['courses'][ $id ] ) ) {
				$out['courses'][ $id ] = array(
					'id'       => $id,
					'state'    => ObjectState::tryFrom( (int) $row['state'] ) ?? ObjectState::DRAFT,
					'home'     => (int) $row['home_post_id'],
					'learners' => (int) $row['learners'],
					'updated'  => (string) $row['updated_at'],
					'posts'    => array(),
					'author'   => 0,
					'items'    => 0,
					'children' => 0,
				);
			}
			$post                             = array(
				'id'       => (int) $row['post_id'],
				'lang'     => Language::normalize( (string) $row['lang'] ),
				'title'    => (string) $row['post_title'],
				'status'   => (string) $row['post_status'],
				'author'   => (int) $row['post_author'],
				'slug'     => (string) $row['post_name'],
				'modified' => (string) $row['post_modified_gmt'],
				'created'  => TimeRules::from_utc( $row['post_date_gmt'] ) ?? TimeRules::from_local( $row['post_date'] ) ?? '',
				'editor'   => (int) ( $row['edit_last'] ?? 0 ) > 0 ? (int) $row['edit_last'] : (int) $row['post_author'],
			);
			$out['courses'][ $id ]['posts'][] = $post;
			if ( $post['id'] === $out['courses'][ $id ]['home'] ) {
				$out['courses'][ $id ]['author'] = $post['author'];
			}
			$authors[ $post['author'] ] = true;
			$editors[ $post['editor'] ] = true;
		}
		if ( array() === $out['courses'] ) {
			return $out;
		}
		$ids = array_keys( $out['courses'] );
		foreach ( Db::rows(
			SqlPart::of( 'SELECT course_id, COUNT(*) AS n, SUM(section_id IS NULL) AS loose, 0 AS s FROM %i WHERE state = 1', Db::table( 'items' ) )->add( SqlPart::and_in( 'course_id', $ids ) )->add( ' GROUP BY course_id' )->add( SqlPart::of( ' UNION ALL SELECT course_id, 0, 0, COUNT(*) FROM %i WHERE 1 = 1', Db::table( 'sections' ) ) )->add( SqlPart::and_in( 'course_id', $ids ) )->add( ' GROUP BY course_id' )
		) as $row ) {
			$id = (int) $row['course_id'];
			if ( isset( $out['courses'][ $id ] ) ) {
				$out['courses'][ $id ]['items']    += (int) $row['n'];
				$out['courses'][ $id ]['children'] += (int) $row['loose'] + (int) $row['s'];
			}
		}
		$users = array_values( array_filter( array_map( 'intval', array_keys( $authors + $editors ) ) ) );
		if ( array() !== $users ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT ID, display_name FROM %i WHERE 1 = 1', $wpdb->users )->add( SqlPart::and_in( 'ID', $users ) ) ) as $row ) {
				$out['names'][ (int) $row['ID'] ] = (string) $row['display_name'];
				if ( isset( $authors[ (int) $row['ID'] ] ) ) {
					$out['authors'][ (int) $row['ID'] ] = (string) $row['display_name'];
				}
			}
			asort( $out['authors'], SORT_NATURAL | SORT_FLAG_CASE );
		}
		return $out;
	}

	public static function shown_post( array $course, string $lang, string $def, bool $trash = false ): array {
		$posts = $course['posts'];
		if ( ! $trash ) {
			$live  = array_values( array_filter( $posts, static fn( array $p ): bool => 'trash' !== $p['status'] ) );
			$posts = array() !== $live ? $live : $posts;
		}
		foreach ( array( $lang, $def ) as $want ) {
			foreach ( $posts as $post ) {
				if ( '' !== $want && $post['lang'] === $want ) {
					return $post;
				}
			}
		}
		foreach ( $posts as $post ) {
			if ( $post['id'] === $course['home'] ) {
				return $post;
			}
		}
		return $posts[0];
	}

	public static function view_counts( array $data ): array {
		$out = array_fill_keys( self::VIEWS, 0 );
		foreach ( $data['courses'] as $id => $course ) {
			if ( ObjectState::TRASHED === $course['state'] ) {
				++$out['trash'];
				continue;
			}
			if ( ObjectState::ARCHIVED === $course['state'] ) {
				++$out['archived'];
				continue;
			}
			++$out['all'];
			if ( ObjectState::ACTIVE === $course['state'] ) {
				++$out['published'];
			} elseif ( ObjectState::DRAFT === $course['state'] ) {
				++$out['draft'];
			}
			if ( empty( $data['filings'][ $id ] ) ) {
				++$out['uncategorised'];
			}
		}
		return $out;
	}

	public static function filter( array $data, array $filters ): array {
		$view    = (string) ( $filters['view'] ?? 'all' );
		$trash   = 'trash' === $view;
		$subtree = array();
		$cat     = (int) ( $filters['category'] ?? 0 );
		if ( $cat > 0 ) {
			foreach ( $data['categories'] as $id => $c ) {
				for ( $at = $id, $guard = 0; $at > 0 && $guard < 64; $at = (int) ( $data['categories'][ $at ]['parent'] ?? 0 ), ++$guard ) {
					if ( $at === $cat ) {
						$subtree[ $id ] = true;
						break;
					}
				}
			}
		}
		$out = array();
		foreach ( $data['courses'] as $id => $course ) {
			$state = $course['state'];
			$ok    = match ( $view ) {
				'published' => ObjectState::ACTIVE === $state,
				'draft' => ObjectState::DRAFT === $state,
				'trash' => ObjectState::TRASHED === $state,
				'archived' => ObjectState::ARCHIVED === $state,
				'uncategorised' => ObjectState::TRASHED !== $state && ObjectState::ARCHIVED !== $state && empty( $data['filings'][ $id ] ),
				default => ObjectState::TRASHED !== $state && ObjectState::ARCHIVED !== $state,
			};
			if ( ! $ok ) {
				continue;
			}
			if ( $cat > 0 && array() === array_intersect_key( array_flip( $data['filings'][ $id ] ?? array() ), $subtree ) ) {
				continue;
			}
			$post = self::shown_post( $course, $data['lang'], $data['default'], $trash );
			if ( ! empty( $filters['status'] ) && $post['status'] !== $filters['status'] ) {
				continue;
			}
			if ( ! empty( $filters['author'] ) && (int) $filters['author'] !== $course['author'] ) {
				continue;
			}
			if ( ! empty( $filters['language'] ) && ! in_array( (string) $filters['language'], array_column( $course['posts'], 'lang' ), true ) ) {
				continue;
			}
			$out[ $id ] = $post;
		}
		return $out;
	}

	public static function facets( array $course, array $post, array $data ): array {
		$cats = array();
		foreach ( $data['filings'][ (int) $course['id'] ] ?? array() as $cid ) {
			for ( $at = (int) $cid, $guard = 0; $at > 0 && $guard < 64; $at = (int) ( $data['categories'][ $at ]['parent'] ?? 0 ), ++$guard ) {
				$cats[ $at ] = (string) $at;
			}
		}
		return array(
			CoursesPage::CATEGORY_ARG => array_values( $cats ),
			CoursesPage::STATUS_ARG   => array( (string) ( $post['status'] ?? '' ) ),
			CoursesPage::AUTHOR_ARG   => array( (string) (int) $course['author'] ),
			CoursesPage::LANG_ARG     => array_values( array_unique( array_map( 'strval', array_column( (array) $course['posts'], 'lang' ) ) ) ),
		);
	}

	public static function rows( array $data, array $shown, array $filters, int $user_id ): array {
		$view     = (string) ( $filters['view'] ?? 'all' );
		$filtered = 'all' !== $view || ! empty( $filters['category'] ) || ! empty( $filters['status'] ) || ! empty( $filters['author'] ) || ! empty( $filters['language'] );
		$rights   = self::rights( $user_id );
		$by_cat   = array();
		$loose    = array();
		foreach ( $shown as $id => $post ) {
			$cats = $data['shown_in'][ $id ] ?? array();
			if ( array() === $cats ) {
				$loose[] = $id;
			}
			foreach ( $cats as $cat ) {
				$by_cat[ $cat ][] = $id;
			}
		}
		$keep = array();
		foreach ( $data['categories'] as $cid => $c ) {
			if ( $filtered && empty( $by_cat[ $cid ] ) ) {
				continue;
			}
			for ( $at = $cid, $guard = 0; $at > 0 && $guard < 64 && isset( $data['categories'][ $at ] ); $at = (int) $data['categories'][ $at ]['parent'], ++$guard ) {
				$keep[ $at ] = true;
			}
		}
		$rows = array();
		foreach ( $data['categories'] as $cid => $c ) {
			if ( ! isset( $keep[ $cid ] ) ) {
				continue;
			}
			$rows[] = self::category_row( $c, $data['categories'], $rights, 'trash' === $view );
		}
		foreach ( $data['categories'] as $cid => $c ) {
			if ( empty( $by_cat[ $cid ] ) ) {
				continue;
			}
			foreach ( self::ordered( self::manual( $data, $cid, $by_cat[ $cid ] ), $c['order'], $data, $shown ) as $id ) {
				$rows[] = self::course_row( $cid, $data['courses'][ $id ], $shown[ $id ], $data, $rights, 'trash' === $view );
			}
		}
		if ( array() !== $loose ) {
			$rows[] = array(
				'id'         => 'k0',
				'kind'       => self::CATEGORY,
				'title'      => __( 'Uncategorised', 'rooster-lms' ),
				'edit'       => false,
				'selectable' => false,
				'open'       => true,
				'class'      => 'is-uncategorised',
				'cells'      => array( 'status' => __( 'Courses filed in no category', 'rooster-lms' ) ),
			);
			usort( $loose, static fn( int $a, int $b ): int => self::by_title( $shown, $a, $b ) );
			foreach ( $loose as $id ) {
				$rows[] = self::course_row( 0, $data['courses'][ $id ], $shown[ $id ], $data, $rights, 'trash' === $view );
			}
		}
		return $rows;
	}

	private static function ordered( array $ids, CourseOrder $order, array $data, array $shown ): array {
		switch ( $order ) {
			case CourseOrder::TITLE:
				usort( $ids, static fn( int $a, int $b ): int => self::by_title( $shown, $a, $b ) );
				break;
			case CourseOrder::NEWEST:
				rsort( $ids );
				break;
			case CourseOrder::POPULARITY:
				usort( $ids, static fn( int $a, int $b ): int => array( $data['courses'][ $b ]['learners'], $b ) <=> array( $data['courses'][ $a ]['learners'], $a ) );
				break;
			default:
				break;
		}
		return $ids;
	}

	private static function by_title( array $shown, int $a, int $b ): int {
		$by = strnatcasecmp( remove_accents( (string) $shown[ $a ]['title'] ), remove_accents( (string) $shown[ $b ]['title'] ) );
		return 0 !== $by ? $by : $a <=> $b;
	}

	public static function rights( int $user_id ): array {
		$lesson = get_post_type_object( PostTypes::LESSON );
		$quiz   = get_post_type_object( PostTypes::QUIZ );
		return array(
			'others'     => user_can( $user_id, 'edit_others_rooster_courses' ), // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course post type's primitive.
			'mine'       => array_fill_keys( Services::course_staff()->instructed_course_ids( $user_id ), true ),
			'user'       => $user_id,
			'categories' => user_can( $user_id, AdminModule::CATEGORIES_CAP ),
			'create'     => user_can( $user_id, InstructorCaps::CREATE_COURSES ),
			'lesson'     => null !== $lesson && user_can( $user_id, (string) $lesson->cap->create_posts ),
			'quiz'       => null !== $quiz && user_can( $user_id, (string) $quiz->cap->create_posts ),
			'publish'    => user_can( $user_id, 'publish_rooster_courses' ), // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course post type's primitive.
			'reports'    => user_can( $user_id, AdminModule::REPORT_CAP ), // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability.
		);
	}

	public static function can_edit( array $rights, array $course ): bool {
		return $rights['others'] || isset( $rights['mine'][ $course['id'] ] ) || $course['author'] === $rights['user'];
	}

	private static function category_row( array $c, array $all, array $rights = array(), bool $trash = false ): array {
		$name    = '' !== $c['name'] ? $c['name'] : sprintf( /* translators: %d: category ID. */ __( 'Category #%d', 'rooster-lms' ), $c['id'] );
		$manage  = ! empty( $rights['categories'] ) && ! $trash;
		$actions = array();
		if ( $manage ) {
			$actions[] = array(
				'id'    => 'course-order',
				'label' => __( 'Order of courses…', 'rooster-lms' ),
			);
		}
		if ( ! empty( $rights['create'] ) && ! $trash ) {
			$actions[] = array(
				'id'    => 'add-course',
				'label' => __( 'Add a course here', 'rooster-lms' ),
				'href'  => CoursesPage::new_course_url( (int) ( $c['term'] ?? 0 ) ),
			);
		}
		if ( ! empty( $rights['categories'] ) ) {
			$actions[] = array(
				'id'    => 'open-tree',
				'label' => __( 'Open in the Category tree', 'rooster-lms' ),
				'href'  => AdminModule::page_url(
					AdminModule::CATEGORIES_SLUG,
					array(
						'tab'      => 'course',
						'category' => (int) $c['id'],
					)
				),
			);
		}
		return array(
			'id'         => 'k' . $c['id'],
			'parent'     => $c['parent'] > 0 && isset( $all[ $c['parent'] ] ) ? 'k' . $c['parent'] : '',
			'kind'       => self::CATEGORY,
			'title'      => $name,
			'edit'       => $manage && (int) ( $c['term'] ?? 0 ) > 0 ? array( 'title' ) : false,
			'movable'    => $manage,
			'selectable' => false,
			'open'       => true,
			'cells'      => array(
				'status' => self::order_text( $c['order'] ),
			),
			'actions'    => $actions,
			'data'       => array(
				'category' => $c['id'],
				'order'    => $c['order']->slug(),
			),
		);
	}

	public static function order_text( CourseOrder $order ): string {
		/* translators: %s: how the category orders its courses, e.g. "Manual order". */
		return sprintf( __( 'Order: %s', 'rooster-lms' ), $order->label() );
	}

	public static function category_course_rows( int $category_id, int $user_id, string $lang ): array {
		$data = self::load( $user_id, $lang );
		if ( ! isset( $data['categories'][ $category_id ] ) ) {
			return array();
		}
		$shown = self::filter( $data, array( 'view' => 'all' ) );
		$ids   = array();
		foreach ( $shown as $id => $post ) {
			if ( in_array( $category_id, $data['shown_in'][ $id ] ?? array(), true ) ) {
				$ids[] = (int) $id;
			}
		}
		return array_map( static fn( int $id ): string => 'k' . $category_id . '-c' . $id, self::ordered( self::manual( $data, $category_id, $ids ), $data['categories'][ $category_id ]['order'], $data, $shown ) );
	}

	public static function deepest( array $cats, array $categories ): array {
		$cats     = array_values( array_unique( array_filter( array_map( 'intval', $cats ), static fn( int $c ): bool => isset( $categories[ $c ] ) ) ) );
		$ancestor = array();
		foreach ( $cats as $cat ) {
			for ( $at = (int) $categories[ $cat ]['parent'], $guard = 0; $at > 0 && $guard < 64 && isset( $categories[ $at ] ); $at = (int) $categories[ $at ]['parent'], ++$guard ) {
				$ancestor[ $at ] = true;
			}
		}
		return array_values( array_filter( $cats, static fn( int $c ): bool => ! isset( $ancestor[ $c ] ) ) );
	}

	private static function manual( array $data, int $category_id, array $ids ): array {
		$want = array_flip( $ids );
		$out  = array();
		foreach ( $data['positions'][ $category_id ] ?? array() as $id ) {
			if ( isset( $want[ $id ] ) ) {
				$out[] = $id;
				unset( $want[ $id ] );
			}
		}
		return array_merge( $out, array_keys( $want ) );
	}

	private static function course_row( int $cat, array $course, array $post, array $data, array $rights, bool $trash ): array {
		$id    = (int) $course['id'];
		$can   = self::can_edit( $rights, $course );
		$title = '' !== trim( $post['title'] ) ? html_entity_decode( $post['title'], ENT_QUOTES, 'UTF-8' ) : __( '(no title)', 'rooster-lms' );
		$also  = array();
		foreach ( $data['shown_in'][ $id ] ?? array() as $other ) {
			if ( $other !== $cat && isset( $data['categories'][ $other ] ) ) {
				$also[] = (string) $data['categories'][ $other ]['name'];
			}
		}
		$status = \RoosterLMS\UI\Ui::kit_markup()
			? \RoosterLMS\UI\Ui::badge(
				self::status_label( $post['status'] ),
				match ( $post['status'] ) {
					'publish' => 'success',
					'draft', 'pending', 'future' => 'warning',
					default => 'secondary',
				} . ' sm'
			)
			: '<span class="rooster-lms-badge rooster-lms-badge--sm rooster-lms-courses__status is-' . esc_attr( $post['status'] ) . '">' . esc_html( self::status_label( $post['status'] ) ) . '</span>';
		if ( ObjectState::ARCHIVED === $course['state'] ) {
			$status = \RoosterLMS\UI\Ui::badge( __( 'Archived', 'rooster-lms' ), 'secondary sm' );
		}
		if ( array() !== $also ) {
			/* translators: %s: other category names, comma separated. */
			$also_text = sprintf( __( 'Also in %s', 'rooster-lms' ), implode( ', ', $also ) );
			$status   .= ' <span class="rooster-lms-courses__also" title="' . esc_attr( $also_text ) . '">' . esc_html( $also_text ) . '</span>';
		}
		$modified = max( (string) $post['modified'], (string) $course['updated'] );
		$editor   = (string) ( $data['names'][ (int) ( $post['editor'] ?? 0 ) ] ?? '' );
		$cells    = array(
			'status'   => array(
				'html' => $status,
				'sort' => ObjectState::ARCHIVED === $course['state'] ? __( 'Archived', 'rooster-lms' ) : self::status_label( $post['status'] ),
			),
			'lessons'  => array(
				'text' => Format::number( (int) $course['items'] ),
				'sort' => (int) $course['items'],
			),
			'learners' => self::learners_cell( $id, (int) $course['learners'], ( $can || ! empty( $rights['reports'] ) ) && ! $trash ),
			'created'  => array(
				'text' => Format::date( (string) ( $post['created'] ?? '' ) ),
				'sort' => (string) ( $post['created'] ?? '' ),
			),
			'updated'  => array(
				'text' => Format::date( $modified ),
				'sort' => $modified,
			),
			'editor'   => array(
				'text' => $editor,
				'sort' => $editor,
			),
		);
		if ( array() !== Names::other_languages() ) {
			$cells['languages'] = array( 'html' => self::languages_cell( $course['posts'], $post, $can && ! $trash ) );
		}
		$row = array(
			'id'      => 'k' . $cat . '-c' . $id,
			'parent'  => 'k' . $cat,
			'kind'    => self::COURSE,
			'title'   => $title,
			'href'    => $trash ? '' : ( $can ? EditorPreference::url( (int) $rights['user'], EditorPreference::block_url( (int) $post['id'] ), self::builder_url( $id ) ) : self::view_url( $post['id'] ) ),
			'cells'   => $cells,
			'movable' => $cat > 0 && $rights['categories'] && ! $trash,
			'selectable' => $can && ! $trash,
			'lazy'    => $course['children'] > 0 && ! $trash,
			'count'   => $trash ? 0 : (int) $course['children'],
			'edit'    => $can && ! $trash ? array( 'title' ) : false,
			'actions' => self::course_actions( $id, $post, $can, $rights, $trash, ObjectState::ARCHIVED === $course['state'] ),
			'search'  => trim( $post['slug'] . ' ' . ( $data['authors'][ $course['author'] ] ?? '' ) . ' ' . implode( ' ', $also ) ),
			'data'    => array(
				'course'   => $id,
				'post'     => (int) $post['id'],
				'category' => $cat,
			),
			'facets'  => self::facets( $course, $post, $data ),
		);
		if ( '' !== $data['lang'] && '' !== (string) ( $post['lang'] ?? '' ) && $post['lang'] !== $data['lang'] && array() !== Names::other_languages() ) {
			$row['lang'] = array(
				'code' => (string) $post['lang'],
				/* translators: %s: language name, e.g. "English". */
				'tip'  => sprintf( __( 'No %s version yet', 'rooster-lms' ), Names::native_name( $data['lang'] ) ),
			);
		}
		if ( $trash && $can ) {
			$row['data']['delete'] = CoursesPage::status_url( $id, 'delete' );
		}
		return $row;
	}

	private static function learners_cell( int $course_id, int $learners, bool $link ): array {
		if ( ! $link ) {
			return array(
				'text' => Format::number( $learners ),
				'sort' => $learners,
			);
		}
		/* translators: %s: number of learners. */
		$label = sprintf( _n( '%s learner: open the course\'s learners', '%s learners: open the course\'s learners', $learners, 'rooster-lms' ), Format::number( $learners ) );
		return array(
			'html' => '<a class="rooster-lms-courses__learners" href="' . esc_url( CourseLearnersPage::url( $course_id ) ) . '" aria-label="' . esc_attr( $label ) . '">' . esc_html( Format::number( $learners ) ) . '</a>',
			'sort' => $learners,
		);
	}

	public static function post_action_url( int $post_id, string $action ): string {
		return add_query_arg(
			array(
				'post'     => $post_id,
				'action'   => $action,
				'_wpnonce' => wp_create_nonce( $action . '-post_' . $post_id ),
			),
			admin_url( 'post.php' )
		);
	}

	public static function status_label( string $status ): string {
		return match ( $status ) {
			'publish' => __( 'Published', 'rooster-lms' ),
			'draft' => __( 'Draft', 'rooster-lms' ),
			'pending' => __( 'Pending review', 'rooster-lms' ),
			'private' => __( 'Private', 'rooster-lms' ),
			'future' => __( 'Scheduled', 'rooster-lms' ),
			'trash' => __( 'In the trash', 'rooster-lms' ),
			default => $status,
		};
	}

	public static function view_url( int $post_id ): string {
		return add_query_arg(
			array(
				'post_type' => PostTypes::COURSE,
				'p'         => $post_id,
			),
			home_url( '/' )
		);
	}

	private static function languages_cell( array $posts, array $shown, bool $can ): string {
		$by   = array();
		$html = '';
		foreach ( $posts as $post ) {
			$by[ $post['lang'] ] = $post;
		}
		foreach ( Names::languages() as $lang ) {
			if ( $lang === $shown['lang'] ) {
				continue;
			}
			$name = Names::native_name( $lang );
			if ( isset( $by[ $lang ] ) ) {
				/* translators: %s: language name, e.g. "English". */
				$label = sprintf( __( 'Edit the %s version', 'rooster-lms' ), $name );
				$html .= $can
					? '<a class="rooster-lms-courses__lang has-version" href="' . esc_url( admin_url( 'post.php?post=' . (int) $by[ $lang ]['id'] . '&action=edit' ) ) . '" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '" data-lang="' . esc_attr( $lang ) . '">' . esc_html( strtoupper( Language::primary( $lang ) ) ) . '</a> '
					: '<span class="rooster-lms-courses__lang has-version" title="' . esc_attr( $name ) . '">' . esc_html( strtoupper( Language::primary( $lang ) ) ) . '</span> ';
			} elseif ( $can && TranslationLinks::can_create( PostTypes::COURSE ) ) {
				$html .= TranslationLinks::chip( (int) $shown['id'], $lang, 'rooster-lms-courses__lang' ) . ' ';
			} else {
				/* translators: %s: language name. */
				$html .= '<span class="rooster-lms-courses__lang is-missing" title="' . esc_attr( sprintf( __( 'No %s version', 'rooster-lms' ), $name ) ) . '">' . esc_html( strtoupper( Language::primary( $lang ) ) ) . '</span> ';
			}
		}
		return trim( $html );
	}

	private static function course_actions( int $id, array $post, bool $can, array $rights, bool $trash, bool $archived = false ): array {
		$post_id = (int) $post['id'];
		if ( $trash ) {
			return $can ? array(
				array(
					'id'    => 'restore',
					'label' => __( 'Restore', 'rooster-lms' ),
					'href'  => CoursesPage::status_url( $id, 'untrash' ),
				),
				array(
					'id'     => 'delete',
					'label'  => __( 'Delete permanently…', 'rooster-lms' ),
					'danger' => true,
				),
			) : array();
		}
		$out = array();
		if ( $can ) {
			foreach ( EditorPreference::actions( (int) $rights['user'], EditorPreference::block_url( $post_id ), self::builder_url( $id ) ) as $action ) {
				$out[] = $action;
			}
			if ( self::elementor_active() ) {
				$out[] = array(
					'id'    => 'elementor',
					'label' => __( 'Edit with Elementor', 'rooster-lms' ),
					'href'  => admin_url( 'post.php?post=' . $post_id . '&action=elementor' ),
				);
			}
			$out[] = array(
				'id'    => 'quick-edit',
				'label' => __( 'Quick edit…', 'rooster-lms' ),
			);
		}
		$out[] = array(
			'id'    => 'view',
			'label' => 'publish' === $post['status'] ? __( 'View', 'rooster-lms' ) : __( 'Preview', 'rooster-lms' ),
			'href'  => 'publish' === $post['status'] ? self::view_url( $post_id ) : add_query_arg( 'preview', 'true', self::view_url( $post_id ) ),
		);
		if ( $can || ! empty( $rights['reports'] ) ) {
			foreach ( array(
				'learners'   => __( 'Learners', 'rooster-lms' ),
				'statistics' => __( 'Statistics', 'rooster-lms' ),
				'grades'     => __( 'Grades', 'rooster-lms' ),
			) as $tab => $label ) {
				$out[] = array(
					'id'    => $tab,
					'label' => $label,
					'href'  => CourseLearnersPage::url( $id, 'learners' === $tab ? array() : array( 'tab' => $tab ) ),
				);
			}
		}
		if ( $can ) {
			if ( $rights['lesson'] || $rights['quiz'] ) {
				$out[] = array(
					'id'    => 'new-lesson',
					'label' => __( 'Add a lesson…', 'rooster-lms' ),
				);
			}
			$out[] = array(
				'id'    => 'new-section',
				'label' => __( 'New section…', 'rooster-lms' ),
			);
			$out[] = array(
				'id'    => 'add-existing',
				'label' => __( 'Add an existing lesson…', 'rooster-lms' ),
			);
			if ( $rights['create'] ) {
				$out[] = array(
					'id'    => 'duplicate',
					'label' => __( 'Duplicate', 'rooster-lms' ),
				);
			}
			$out[] = $archived
				? array(
					'id'    => 'unarchive',
					'label' => __( 'Unarchive', 'rooster-lms' ),
					'href'  => CoursesPage::status_url( $id, 'unarchive' ),
				)
				: array(
					'id'    => 'archive',
					'label' => __( 'Archive', 'rooster-lms' ),
					'href'  => CoursesPage::status_url( $id, 'archive' ),
				);
			$out[] = array(
				'id'     => 'trash',
				'label'  => __( 'Move to the trash', 'rooster-lms' ),
				'href'   => CoursesPage::status_url( $id, 'trash' ),
				'danger' => true,
			);
		}
		return $out;
	}

	public static function elementor_active(): bool {
		if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
			return false;
		}
		$types = get_option( 'elementor_cpt_support', array( 'page', 'post' ) );
		return is_array( $types ) && in_array( PostTypes::COURSE, $types, true );
	}

	public static function children( int $course_id, string $prefix, string $lang, bool $can ): array {
		global $wpdb;
		$lang     = Language::normalize( $lang );
		$default  = Names::default_language();
		$items    = Db::rows(

				'SELECT i.id, i.section_id, i.unit_id, i.position, i.is_required, i.is_preview, u.unit_type, u.lesson_kind, u.home_post_id,
					pl.ID AS lang_post, pl.post_title AS lang_title, pl.post_status AS lang_status,
					ph.post_title AS home_title, ph.post_status AS home_status,
					(SELECT MAX(ls.provider) FROM %i ls WHERE ls.unit_id = u.id AND ls.placement = %d AND ls.state <> %d) AS provider,
					(SELECT co.post_id FROM %i co JOIN %i cp ON cp.ID = co.post_id AND cp.post_status <> %s WHERE co.object_type = %d AND co.object_id = i.course_id AND co.lang = %s LIMIT 1) AS course_lang_post,
					c.home_post_id AS course_home_post
				FROM %i i
				JOIN %i u ON u.id = i.unit_id
				JOIN %i c ON c.id = i.course_id
				LEFT JOIN %i op ON op.object_type = %d AND op.object_id = i.unit_id AND op.lang = %s
				LEFT JOIN %i pl ON pl.ID = op.post_id AND pl.post_status <> %s
				LEFT JOIN %i ph ON ph.ID = u.home_post_id
				WHERE i.course_id = %d AND i.state = 1
				ORDER BY i.section_id IS NOT NULL, i.position, i.id',
				Db::table( 'live_sessions' ),
				Placement::LESSON->value,
				SessionState::TRASHED->value,
				Db::table( 'object_posts' ),
				$wpdb->posts,
				'trash',
				ObjectType::COURSE->value,
				'' !== $lang ? $lang : $default,
				Db::table( 'items' ),
				Db::table( 'units' ),
				Db::table( 'courses' ),
				Db::table( 'object_posts' ),
				ObjectType::UNIT->value,
				'' !== $lang ? $lang : $default,
				$wpdb->posts,
				'trash',
				$wpdb->posts,
				$course_id

		);
		$sections = Db::rows( 'SELECT id, position, title FROM %i WHERE course_id = %d ORDER BY position, id', Db::table( 'sections' ), $course_id );
		$titles   = array();
		foreach ( $sections as $s ) {
			$titles[ (int) $s['id'] ] = (string) $s['title'];
		}
		if ( array() !== $titles && ! Strings::writes_stored( $lang ) ) {
			$titles = array_replace( $titles, array_filter( Services::strings()->translate_many( TextObject::SECTION, $titles, Strings::edit_language( $lang ) ), 'strlen' ) );
		}
		$rows  = array();
		$count = array();
		foreach ( $items as $item ) {
			if ( null !== $item['section_id'] ) {
				$count[ (int) $item['section_id'] ] = ( $count[ (int) $item['section_id'] ] ?? 0 ) + 1;
			}
		}
		$course_post = array() !== $items ? (int) ( $items[0]['course_lang_post'] ?? 0 ) : 0;
		if ( $course_post <= 0 && array() !== $items ) {
			$course_post = (int) $items[0]['course_home_post'];
		}
		if ( array() !== $items ) {
			_prime_post_caches( array_values( array_filter( array_merge( array( $course_post ), array_map( static fn( array $i ): int => null !== $i['lang_post'] ? (int) $i['lang_post'] : (int) $i['home_post_id'], $items ) ) ) ), false, false );
		}
		$by_section = array();
		foreach ( $items as $item ) {
			$row = self::item_row( $item, $prefix, $can, $course_id, $course_post );
			if ( null === $item['section_id'] ) {
				$rows[] = $row;
			} else {
				$by_section[ (int) $item['section_id'] ][] = $row;
			}
		}
		foreach ( $sections as $s ) {
			$sid    = (int) $s['id'];
			$rows[] = array(
				'id'         => $prefix . '-s' . $sid,
				'parent'     => $prefix,
				'kind'       => self::SECTION,
				'title'      => '' !== $titles[ $sid ] ? $titles[ $sid ] : __( '(untitled section)', 'rooster-lms' ),
				'movable'    => $can,
				'edit'       => $can ? array( 'title' ) : false,
				'selectable' => false,
				'open'       => true,
				'cells'      => array( 'status' => __( 'Section', 'rooster-lms' ) ),
				'actions'    => self::section_actions( $can ),
				'data'       => array( 'section' => $sid ),
			);
			foreach ( $by_section[ $sid ] ?? array() as $row ) {
				$row['parent'] = $prefix . '-s' . $sid;
				$rows[]        = $row;
			}
		}
		return $rows;
	}

	private static function section_actions( bool $can ): array {
		if ( ! $can ) {
			return array();
		}
		return array(
			array(
				'id'    => 'new-lesson',
				'label' => __( 'Add a lesson here…', 'rooster-lms' ),
			),
			array(
				'id'    => 'add-existing',
				'label' => __( 'Add an existing lesson here…', 'rooster-lms' ),
			),
		);
	}

	private static function item_row( array $item, string $prefix, bool $can, int $course_id = 0, int $course_post = 0 ): array {
		$post_id = null !== $item['lang_post'] ? (int) $item['lang_post'] : (int) $item['home_post_id'];
		$title   = null !== $item['lang_post'] ? (string) $item['lang_title'] : (string) $item['home_title'];
		$status  = null !== $item['lang_post'] ? (string) $item['lang_status'] : (string) $item['home_status'];
		$title   = '' !== trim( $title ) ? html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) : __( '(no title)', 'rooster-lms' );
		$flags   = array( self::status_label( $status ) );
		if ( 1 !== (int) $item['is_required'] ) {
			$flags[] = __( 'Optional', 'rooster-lms' );
		}
		if ( 1 === (int) $item['is_preview'] ) {
			$flags[] = __( 'Free preview', 'rooster-lms' );
		}
		$kind     = Kinds::of_row( (int) $item['unit_type'], isset( $item['lesson_kind'] ) ? (int) $item['lesson_kind'] : null, isset( $item['provider'] ) ? (int) $item['provider'] : null );
		$editor   = $can ? EditorPreference::block_url( $post_id ) : '';
		$designer = $can && $course_id > 0 ? add_query_arg( 'lesson', (int) $item['unit_id'], self::builder_url( $course_id ) ) : '';
		$user     = get_current_user_id();
		$actions = $can ? EditorPreference::actions( $user, $editor, $designer ) : array();
		$view = $post_id > 0 ? \RoosterLMS\Admin\Lessons\LessonRows::view_action( $post_id, $status, $course_post ) : null;
		if ( null !== $view ) {
			$actions[] = $view;
		}
		if ( $can ) {
			$actions[] = array(
				'id'    => 'flags',
				'label' => __( 'Required and preview…', 'rooster-lms' ),
			);
		}
		return array(
			'id'         => $prefix . '-i' . (int) $item['id'],
			'parent'     => $prefix,
			'kind'       => self::ITEM,
			'title'      => $title,
			'href'       => $can ? EditorPreference::url( $user, $editor, $designer ) : '',
			'movable'    => $can,
			'edit'       => $can && $post_id > 0 ? array( 'title' ) : false,
			'selectable' => false,
			'cells'      => array(
				'status'  => implode( ' · ', $flags ),
				'lessons' => array(
					'html' => KindIcon::labelled( $kind, Kinds::label( $kind ) ),
					'sort' => Kinds::label( $kind ),
				),
			),
			'actions'    => $actions,
			'data'       => array(
				'item'     => (int) $item['id'],
				'post'     => $post_id,
				'required' => (int) $item['is_required'],
				'preview'  => (int) $item['is_preview'],
			),
		);
	}

	public static function screen_language(): string {
		$lang = Language::normalize( \RoosterLMS\I18n\Switcher::current() );
		return '' !== $lang ? $lang : Language::normalize( Providers::current()->default_language() );
	}
}
