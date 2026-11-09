<?php

namespace RoosterLMS\Admin\Lessons;

use RoosterLMS\Content\ItemRules;
use RoosterLMS\Content\ItemState;
use RoosterLMS\Content\LessonKind;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Core\InstructorCaps;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlName;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class LessonsQuery {

	public const PER_PAGE = 50;

	public const COURSE_LIMIT = 300;

	public const TYPES = array(
		'text'       => array( 1, 1 ),
		'video'      => array( 1, 2 ),
		'audio'      => array( 1, 3 ),
		'pdf'        => array( 1, 4 ),
		'live'       => array( 5, null ),
		'assignment' => array( 4, null ),
		'package'    => array( 3, null ),
		'external'   => array( 6, null ),
	);

	public const VIEWS = array(
		'all'       => array( 'publish', 'draft', 'pending', 'future', 'private' ),
		'published' => array( 'publish', 'private' ),
		'draft'     => array( 'draft', 'pending', 'future' ),
		'archived'  => array( 'publish', 'draft', 'pending', 'future', 'private' ),
		'trash'     => array( 'trash' ),
	);

	private ?array $lesson_scope;

	private ?array $course_scope;

	public function __construct( ?int $user_id = null ) {
		$user_id            = $user_id ?? get_current_user_id();
		$this->lesson_scope = InstructorCaps::admin_list_scope( PostTypes::LESSON, $user_id );
		$this->course_scope = InstructorCaps::admin_list_scope( PostTypes::COURSE, $user_id );
	}

	public function shows_lesson( int $home_post_id ): bool {
		return null === $this->lesson_scope || in_array( $home_post_id, $this->lesson_scope, true );
	}

	private static function scope_sql( ?array $scope, string $column ): array {
		if ( null === $scope ) {
			return array( '', array() );
		}
		if ( array() === $scope ) {
			return array( ' AND 1 = 0', array() );
		}
		return array( ' AND ' . SqlName::column( $column ) . ' IN (' . implode( ',', array_fill( 0, count( $scope ), '%d' ) ) . ')', $scope );
	}

	public static function type_slug( int $unit_type, int $lesson_kind ): string {
		if ( UnitType::LESSON->value === $unit_type ) {
			return ( LessonKind::tryFrom( $lesson_kind ) ?? LessonKind::TEXT )->slug();
		}
		foreach ( self::TYPES as $slug => $pair ) {
			if ( $pair[0] === $unit_type && null === $pair[1] ) {
				return $slug;
			}
		}
		return 'text';
	}

	public function page( LessonsFilter $f, string $lang, int $per_page = self::PER_PAGE ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- both statements are constant SQL with placeholders (where() and order_sql() return constant SQL); every value is a replacement.
		list( $where, $args ) = $this->where( $f );
		$from                 = 'FROM %i u JOIN %i p ON p.ID = u.home_post_id WHERE ' . $where;
		$base                 = array( Db::table( 'units' ), $wpdb->posts );
		$total                = (int) Db::value( 'SELECT COUNT(*) ' . $from, array_merge( $base, $args ) );
		if ( 0 === $total ) {
			return array(
				'total'      => 0,
				'lessons'    => array(),
				'placements' => array(),
			);
		}
		$per_page = max( 1, $per_page );
		$offset   = max( 0, $f->page - 1 ) * $per_page;
		$rows     = Db::rows(

				'SELECT u.id, u.unit_type, u.lesson_kind, u.home_post_id, u.state, p.post_title, p.post_status, p.post_author, p.post_date_gmt, p.post_date, p.post_modified_gmt, '
				. '(SELECT pm.meta_value FROM %i pm WHERE pm.post_id = p.ID AND pm.meta_key = %s LIMIT 1) AS rl_edit_last, '
				. '(SELECT GROUP_CONCAT(co.category_id ORDER BY c.tree_rank, c.id) FROM %i co JOIN %i c ON c.id = co.category_id AND c.state = 1 WHERE co.object_type = %d AND co.object_id = u.id) AS rl_cats, '
				. '(SELECT MIN(c2.tree_rank) FROM %i co2 JOIN %i c2 ON c2.id = co2.category_id AND c2.state = 1 WHERE co2.object_type = %d AND co2.object_id = u.id) AS rl_rank, '
				. '(SELECT MAX(ls.provider) FROM %i ls WHERE ls.unit_id = u.id AND ls.placement = %d AND ls.state <> %d) AS rl_provider '
				. $from . ' ORDER BY rl_rank IS NULL, rl_rank, ' . self::order_sql( $f ) . ', u.id ' . ( '' !== $f->orderby && 'desc' === $f->order ? 'DESC' : 'ASC' ) . ' LIMIT %d OFFSET %d',
				array_merge(
					array( $wpdb->postmeta, '_edit_last' ),
					array( Db::table( 'category_objects' ), Db::table( 'categories' ), ObjectType::UNIT->value ),
					array( Db::table( 'category_objects' ), Db::table( 'categories' ), ObjectType::UNIT->value ),
					array( Db::table( 'live_sessions' ), \RoosterLMS\Live\Placement::LESSON->value, \RoosterLMS\Live\SessionState::TRASHED->value ),
					$base,
					$args,
					array( $per_page, $offset )
				)

		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$lessons = array();
		foreach ( $rows as $row ) {
			$id             = (int) $row['id'];
			$lessons[ $id ] = array(
				'id'       => $id,
				'type'     => self::type_slug( (int) $row['unit_type'], (int) $row['lesson_kind'] ),
				'kind'     => \RoosterLMS\CourseBuilder\Lessons\Kinds::of_row( (int) $row['unit_type'], null === $row['lesson_kind'] ? null : (int) $row['lesson_kind'], null === $row['rl_provider'] ? null : (int) $row['rl_provider'] ),
				'unit'     => (int) $row['unit_type'],
				'home'     => (int) $row['home_post_id'],
				'state'    => (int) $row['state'],
				'title'    => (string) $row['post_title'],
				'status'   => (string) $row['post_status'],
				'author'   => (int) $row['post_author'],
				'created'  => TimeRules::from_utc( $row['post_date_gmt'] ) ?? TimeRules::from_local( $row['post_date'] ) ?? '',
				'modified' => (string) $row['post_modified_gmt'],
				'editor'   => (int) ( $row['rl_edit_last'] ?? 0 ) > 0 ? (int) $row['rl_edit_last'] : (int) $row['post_author'],
				'cats'     => null === $row['rl_cats'] || '' === (string) $row['rl_cats'] ? array() : array_map( 'intval', explode( ',', (string) $row['rl_cats'] ) ),
				'via'      => array(),
				'posts'    => array(),
				'post'     => (int) $row['home_post_id'],
			);
		}
		$this->languages( $lessons, $lang );
		$placements = $this->placements( array_keys( $lessons ), $lang );
		$this->via_courses( $lessons, $placements );
		$prime = array();
		foreach ( $lessons as $lesson ) {
			$prime[] = $lesson['home'];
			$prime[] = $lesson['post'];
		}
		foreach ( $placements as $list ) {
			foreach ( $list as $p ) {
				$prime[] = $p['course_home'];
				$prime[] = $p['course_post'];
			}
		}
		$prime = array_values( array_unique( array_filter( $prime ) ) );
		if ( array() !== $prime ) {
			_prime_post_caches( $prime, false, false );
		}
		$names = array();
		$users = array_values( array_unique( array_filter( array_map( static fn( array $l ): int => (int) $l['editor'], $lessons ) ) ) );
		if ( array() !== $users ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT ID, display_name FROM %i WHERE 1 = 1', $wpdb->users )->add( SqlPart::and_in( 'ID', $users ) ) ) as $row ) {
				$names[ (int) $row['ID'] ] = (string) $row['display_name'];
			}
		}
		foreach ( $lessons as $id => $lesson ) {
			$lessons[ $id ]['editor_name'] = $names[ (int) $lesson['editor'] ] ?? '';
		}
		return array(
			'total'      => $total,
			'lessons'    => $lessons,
			'placements' => $placements,
		);
	}

	public function facets( array $lessons ): array {
		$ids = array_values( array_filter( array_map( 'intval', array_keys( $lessons ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( $ids as $id ) {
			$out[ $id ] = array(
				LessonsFilter::TYPE     => array(),
				LessonsFilter::COURSE   => array(),
				LessonsFilter::CATEGORY => array(),
				LessonsFilter::ORPHANS  => array( '1' ),
			);
		}
		foreach ( Db::rows( SqlPart::of( 'SELECT id, unit_type, lesson_kind FROM %i WHERE 1 = 1', Db::table( 'units' ) )->add( SqlPart::and_in( 'id', $ids ) ) ) as $row ) {
			foreach ( self::TYPES as $slug => $pair ) {
				if ( (int) $row['unit_type'] === $pair[0] && ( null === $pair[1] || (int) $row['lesson_kind'] === $pair[1] ) ) {
					$out[ (int) $row['id'] ][ LessonsFilter::TYPE ][] = $slug;
				}
			}
		}
		$items = Db::rows(
			SqlPart::of( 'SELECT i.unit_id, i.course_id, c.state FROM %i i JOIN %i c ON c.id = i.course_id WHERE i.state = %d', Db::table( 'items' ), Db::table( 'courses' ), ItemState::ACTIVE->value )->add( SqlPart::and_in( 'i.unit_id', $ids ) )
		);
		foreach ( $items as $row ) {
			$unit                                    = (int) $row['unit_id'];
			$out[ $unit ][ LessonsFilter::COURSE ][] = (string) (int) $row['course_id'];
			if ( ObjectState::TRASHED->value !== (int) $row['state'] ) {
				$out[ $unit ][ LessonsFilter::ORPHANS ] = array();
			}
		}
		$cats = Db::rows(
			SqlPart::of( 'SELECT co.object_id, cp.ancestor_id FROM %i co JOIN %i cp ON cp.descendant_id = co.category_id WHERE co.object_type = %d', Db::table( 'category_objects' ), Db::table( 'category_paths' ), ObjectType::UNIT->value )->add( SqlPart::and_in( 'co.object_id', $ids ) )
		);
		foreach ( $cats as $row ) {
			$out[ (int) $row['object_id'] ][ LessonsFilter::CATEGORY ][] = (string) (int) $row['ancestor_id'];
		}
		foreach ( $lessons as $id => $lesson ) {
			if ( array() === ( $lesson['cats'] ?? array() ) ) {
				$out[ (int) $id ][ LessonsFilter::CATEGORY ][] = 'none';
			}
		}
		foreach ( $out as $id => $values ) {
			foreach ( $values as $key => $list ) {
				$out[ $id ][ $key ] = array_values( array_unique( $list ) );
			}
		}
		return $out;
	}

	private function via_courses( array &$lessons, array $placements ): void {
		global $wpdb;
		$courses = array();
		foreach ( $lessons as $id => $lesson ) {
			if ( array() !== $lesson['cats'] ) {
				continue;
			}
			foreach ( $placements[ $id ] ?? array() as $p ) {
				$courses[] = (int) $p['course'];
			}
		}
		$courses = array_values( array_unique( array_filter( $courses ) ) );
		if ( array() === $courses ) {
			return;
		}
		$by_course = array();
		foreach ( Db::rows(
			SqlPart::of( 'SELECT co.object_id, co.category_id FROM %i co JOIN %i c ON c.id = co.category_id AND c.state = 1 WHERE co.object_type = %d', Db::table( 'category_objects' ), Db::table( 'categories' ), ObjectType::COURSE->value )->add( SqlPart::and_in( 'co.object_id', $courses ) )->add( ' ORDER BY c.tree_rank, c.id' )
		) as $row ) {
			$by_course[ (int) $row['object_id'] ][] = (int) $row['category_id'];
		}
		foreach ( $lessons as $id => $lesson ) {
			if ( array() !== $lesson['cats'] ) {
				continue;
			}
			$via = array();
			foreach ( $placements[ $id ] ?? array() as $p ) {
				$via = array_merge( $via, $by_course[ (int) $p['course'] ] ?? array() );
			}
			$lessons[ $id ]['via'] = array_values( array_unique( $via ) );
		}
	}

	public function ranks( array $ids ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( LessonsFilter::ORDERS as $key ) {
			$sql = SqlPart::of(
				'SELECT u.id, (SELECT pm.meta_value FROM %i pm WHERE pm.post_id = p.ID AND pm.meta_key = %s LIMIT 1) AS rl_edit_last FROM %i u JOIN %i p ON p.ID = u.home_post_id WHERE 1 = 1',
				$wpdb->postmeta,
				'_edit_last',
				Db::table( 'units' ),
				$wpdb->posts
			)->add( SqlPart::and_in( 'u.id', $ids ) )->add( ' ORDER BY ' . self::order_sql( new LessonsFilter( orderby: $key, order: 'asc' ) ) . ', u.id ASC' );
			foreach ( array_values( Db::rows( $sql ) ) as $i => $row ) {
				$out[ (int) $row['id'] ][ $key ] = $i + 1;
			}
		}
		return $out;
	}

	private static function order_sql( LessonsFilter $f ): string {
		global $wpdb;
		$dir = 'desc' === $f->order ? 'DESC' : 'ASC';
		return match ( $f->orderby ) {
			'created' => 'p.post_date ' . $dir,
			'updated' => 'p.post_modified_gmt ' . $dir,
			'editor' => '(SELECT eu.display_name FROM ' . esc_sql( $wpdb->users ) . ' eu WHERE eu.ID = COALESCE(rl_edit_last, p.post_author)) ' . $dir,
			default => 'p.post_title ' . ( 'title' === $f->orderby ? $dir : 'ASC' ),
		};
	}

	private function where( LessonsFilter $f ): array {
		global $wpdb;
		$statuses = self::VIEWS[ $f->view ] ?? self::VIEWS['all'];
		$sql      = array( 'p.post_type = %s', 'u.unit_type <> %d', 'p.post_status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')' );
		$args     = array_merge( array( PostTypes::LESSON, UnitType::QUIZ->value ), $statuses );
		if ( 'trash' !== $f->view ) {
			$sql[]  = 'archived' === $f->view ? 'u.state = %d' : 'u.state <> %d';
			$args[] = ObjectState::ARCHIVED->value;
		}
		if ( '' !== $f->type && isset( self::TYPES[ $f->type ] ) ) {
			$pair   = self::TYPES[ $f->type ];
			$sql[]  = 'u.unit_type = %d';
			$args[] = $pair[0];
			if ( null !== $pair[1] ) {
				$sql[]  = 'u.lesson_kind = %d';
				$args[] = $pair[1];
			}
		}
		if ( $f->category > 0 ) {
			$sql[] = 'EXISTS (SELECT 1 FROM %i fco JOIN %i fcp ON fcp.descendant_id = fco.category_id WHERE fcp.ancestor_id = %d AND fco.object_type = %d AND fco.object_id = u.id)';
			array_push( $args, Db::table( 'category_objects' ), Db::table( 'category_paths' ), $f->category, ObjectType::UNIT->value );
		} elseif ( -1 === $f->category ) {
			$sql[] = 'NOT EXISTS (SELECT 1 FROM %i fco JOIN %i fc ON fc.id = fco.category_id AND fc.state = 1 WHERE fco.object_type = %d AND fco.object_id = u.id)';
			array_push( $args, Db::table( 'category_objects' ), Db::table( 'categories' ), ObjectType::UNIT->value );
		}
		if ( $f->course > 0 ) {
			$sql[] = 'EXISTS (SELECT 1 FROM %i fi WHERE fi.unit_id = u.id AND fi.course_id = %d AND fi.state = %d)';
			array_push( $args, Db::table( 'items' ), $f->course, ItemState::ACTIVE->value );
		}
		if ( $f->orphans ) {
			$sql[] = 'NOT EXISTS (SELECT 1 FROM %i oi JOIN %i oc ON oc.id = oi.course_id AND oc.state <> %d WHERE oi.unit_id = u.id AND oi.state = %d)';
			array_push( $args, Db::table( 'items' ), Db::table( 'courses' ), ObjectState::TRASHED->value, ItemState::ACTIVE->value );
		}
		if ( '' !== $f->search ) {
			$like  = '%' . $wpdb->esc_like( $f->search ) . '%';
			$sql[] = '(p.post_title LIKE %s OR EXISTS (SELECT 1 FROM %i sop JOIN %i sp ON sp.ID = sop.post_id WHERE sop.object_type = %d AND sop.object_id = u.id AND sp.post_title LIKE %s))';
			array_push( $args, $like, Db::table( 'object_posts' ), $wpdb->posts, ObjectType::UNIT->value, $like );
		}
		list( $scope, $scope_args ) = self::scope_sql( $this->lesson_scope, 'u.home_post_id' );
		return array( implode( ' AND ', $sql ) . $scope, array_merge( $args, $scope_args ) );
	}

	private function languages( array &$lessons, string $lang ): void {
		global $wpdb;
		$ids  = array_keys( $lessons );
		$rows = Db::rows(

				'SELECT op.object_id, op.lang, op.post_id, p.post_title, p.post_status FROM %i op JOIN %i p ON p.ID = op.post_id WHERE op.object_type = %d AND op.object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( Db::table( 'object_posts' ), $wpdb->posts, ObjectType::UNIT->value ), $ids )

		);
		$lang = Language::normalize( $lang );
		foreach ( $rows as $row ) {
			$id = (int) $row['object_id'];
			if ( ! isset( $lessons[ $id ] ) ) {
				continue;
			}
			$code                             = Language::normalize( (string) $row['lang'] );
			$lessons[ $id ]['posts'][ $code ] = array(
				'id'     => (int) $row['post_id'],
				'title'  => (string) $row['post_title'],
				'status' => (string) $row['post_status'],
			);
			$lessons[ $id ]['screen_lang']    = $lang;
			if ( (int) $row['post_id'] === $lessons[ $id ]['post'] ) {
				$lessons[ $id ]['title_lang'] = $code;
			}
			if ( '' !== $lang && $code === $lang && 'trash' !== $row['post_status'] ) {
				$lessons[ $id ]['post']       = (int) $row['post_id'];
				$lessons[ $id ]['title']      = (string) $row['post_title'];
				$lessons[ $id ]['title_lang'] = $code;
			}
		}
	}

	public function placements( array $unit_ids, string $lang ): array {
		$unit_ids = array_values( array_filter( array_map( 'intval', $unit_ids ) ) );
		if ( array() === $unit_ids ) {
			return array();
		}
		global $wpdb;
		$key                        = '(IF(%1$s.section_id IS NULL, 0, 1), COALESCE(%2$s.position, 0), COALESCE(%2$s.id, 0), %1$s.position, %1$s.id)';
		$mine                       = sprintf( $key, 'i', 's' );
		$other                      = sprintf( $key, 'x', 'xs' );
		$sql                        = 'SELECT i.*, c.state AS rl_course_state, c.home_post_id AS rl_course_home, hp.post_title AS rl_home_title, hp.post_author AS rl_course_author, lp.ID AS rl_lang_post, lp.post_title AS rl_lang_title, s.title AS rl_section_title,
			(SELECT COUNT(*) FROM %i x WHERE x.course_id = i.course_id AND x.state = %d) AS rl_total,
			(SELECT COUNT(*) FROM %i x LEFT JOIN %i xs ON xs.id = x.section_id WHERE x.course_id = i.course_id AND x.state = %d AND ' . $other . ' < ' . $mine . ') AS rl_before,
			(SELECT COUNT(DISTINCT ip.user_id) FROM %i ip WHERE ip.item_id = i.id) AS rl_learners,
			(SELECT COUNT(DISTINCT ip2.user_id) FROM %i ip2 WHERE ip2.item_id = i.id AND ip2.status = %d) AS rl_completed
			FROM %i i
			JOIN %i c ON c.id = i.course_id AND c.state <> %d
			JOIN %i hp ON hp.ID = c.home_post_id
			LEFT JOIN %i s ON s.id = i.section_id
			LEFT JOIN %i op ON op.object_type = %d AND op.object_id = c.id AND op.lang = %s
			LEFT JOIN %i lp ON lp.ID = op.post_id AND lp.post_status <> %s
			WHERE i.unit_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ') AND i.state = %d';
		list( $scope, $scope_args ) = self::scope_sql( $this->course_scope, 'c.home_post_id' );
		$sql                       .= $scope;
		$args                       = array_merge(
			array(
				Db::table( 'items' ),
				ItemState::ACTIVE->value,
				Db::table( 'items' ),
				Db::table( 'sections' ),
				ItemState::ACTIVE->value,
				Db::table( 'item_progress' ),
				Db::table( 'item_progress' ),
				ProgressStatus::COMPLETED->value,
				Db::table( 'items' ),
				Db::table( 'courses' ),
				ObjectState::TRASHED->value,
				$wpdb->posts,
				Db::table( 'sections' ),
				Db::table( 'object_posts' ),
				ObjectType::COURSE->value,
				Language::normalize( $lang ),
				$wpdb->posts,
				'trash',
			),
			$unit_ids,
			array( ItemState::ACTIVE->value ),
			$scope_args
		);
		$rows                       = Db::rows( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholders only; every value is a replacement.
		$out                        = array_fill_keys( $unit_ids, array() );
		foreach ( $rows as $row ) {
			$title                          = null !== $row['rl_lang_title'] && '' !== (string) $row['rl_lang_title'] ? (string) $row['rl_lang_title'] : (string) $row['rl_home_title'];
			$out[ (int) $row['unit_id'] ][] = array(
				'item'          => (int) $row['id'],
				'unit'          => (int) $row['unit_id'],
				'course'        => (int) $row['course_id'],
				'section'       => null === $row['section_id'] ? 0 : (int) $row['section_id'],
				'section_title' => null === $row['rl_section_title'] ? '' : (string) $row['rl_section_title'],
				'position'      => (int) $row['position'],
				'required'      => 1 === (int) $row['is_required'],
				'preview'       => 1 === (int) $row['is_preview'],
				'rules'         => ItemRules::from_row( $row ),
				'course_title'  => $title,
				'course_home'   => (int) $row['rl_course_home'],
				'course_post'   => null !== $row['rl_lang_post'] ? (int) $row['rl_lang_post'] : (int) $row['rl_course_home'],
				'course_state'  => ObjectState::tryFrom( (int) $row['rl_course_state'] ) ?? ObjectState::DRAFT,
				'course_author' => (int) $row['rl_course_author'],
				'index'         => (int) $row['rl_before'] + 1,
				'total'         => (int) $row['rl_total'],
				'learners'      => (int) $row['rl_learners'],
				'completed'     => (int) $row['rl_completed'],
			);
		}
		foreach ( $out as $unit => $list ) {
			usort( $list, static fn( array $a, array $b ): int => array( \RoosterLMS\I18n\Fold::fold( $a['course_title'] ), $a['item'] ) <=> array( \RoosterLMS\I18n\Fold::fold( $b['course_title'] ), $b['item'] ) );
			$out[ $unit ] = $list;
		}
		return $out;
	}

	public function categories( string $lang, CategoryTaxonomy $taxonomy = CategoryTaxonomy::LESSON ): array {
		global $wpdb;
		$rows    = Db::rows(

				'SELECT c.id, c.parent_id, c.depth, ct.lang, ct.term_id, t.name FROM %i c LEFT JOIN %i ct ON ct.category_id = c.id LEFT JOIN %i t ON t.term_id = ct.term_id WHERE c.taxonomy = %d AND c.state = 1 ORDER BY c.tree_rank, c.id, ct.term_id',
				Db::table( 'categories' ),
				Db::table( 'category_terms' ),
				$wpdb->terms,
				$taxonomy->value

		);
		$lang    = Language::normalize( $lang );
		$default = Language::normalize( Providers::current()->default_language() );
		$out     = array();
		$names   = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['id'];
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array(
					'id'     => $id,
					'parent' => (int) $row['parent_id'],
					'title'  => '',
					'depth'  => (int) $row['depth'],
				);
			}
			if ( null !== $row['name'] ) {
				$names[ $id ][ Language::normalize( (string) $row['lang'] ) ] = wp_specialchars_decode( (string) $row['name'], ENT_QUOTES );
			}
		}
		foreach ( $names as $id => $by_lang ) {
			$out[ $id ]['title'] = $by_lang[ $lang ] ?? $by_lang[ $default ] ?? (string) reset( $by_lang );
		}
		return $out;
	}

	public function courses( string $lang, string $search = '', int $limit = self::COURSE_LIMIT ): array {
		global $wpdb;
		$sql                        = 'SELECT c.id, c.state, hp.ID AS home_post, hp.post_author, hp.post_title AS home_title, lp.post_title AS lang_title FROM %i c JOIN %i hp ON hp.ID = c.home_post_id
			LEFT JOIN %i op ON op.object_type = %d AND op.object_id = c.id AND op.lang = %s
			LEFT JOIN %i lp ON lp.ID = op.post_id AND lp.post_status <> %s
			WHERE c.state <> %d AND hp.post_status <> %s';
		$args                       = array( Db::table( 'courses' ), $wpdb->posts, Db::table( 'object_posts' ), ObjectType::COURSE->value, Language::normalize( $lang ), $wpdb->posts, 'trash', ObjectState::TRASHED->value, 'trash' );
		list( $scope, $scope_args ) = self::scope_sql( $this->course_scope, 'hp.ID' );
		$sql                       .= $scope;
		$args                       = array_merge( $args, $scope_args );
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$sql .= ' AND (hp.post_title LIKE %s OR EXISTS (SELECT 1 FROM %i sop JOIN %i sp ON sp.ID = sop.post_id WHERE sop.object_type = %d AND sop.object_id = c.id AND sp.post_title LIKE %s))';
			$args = array_merge( $args, array( $like, Db::table( 'object_posts' ), $wpdb->posts, ObjectType::COURSE->value, $like ) );
		}
		$sql   .= ' ORDER BY hp.post_date DESC, c.id DESC LIMIT %d';
		$args[] = max( 1, $limit );
		$others = current_user_can( 'edit_others_rooster_courses' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- a Rooster post-type capability (Core\Capabilities::post_type_capabilities()).
		$own    = current_user_can( 'edit_rooster_courses' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- a Rooster post-type capability.
		$me     = get_current_user_id();
		$out    = array();
		foreach ( Db::rows( $sql, $args ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholders only; every value is a replacement.
			$out[] = array(
				'id'       => (int) $row['id'],
				'title'    => null !== $row['lang_title'] && '' !== (string) $row['lang_title'] ? (string) $row['lang_title'] : (string) $row['home_title'],
				'editable' => $others || ( $own && (int) $row['post_author'] === $me ),
				'state'    => (int) $row['state'],
				'home'     => (int) $row['home_post'],
			);
		}
		usort( $out, static fn( array $a, array $b ): int => array( \RoosterLMS\I18n\Fold::fold( $a['title'] ), $a['id'] ) <=> array( \RoosterLMS\I18n\Fold::fold( $b['title'] ), $b['id'] ) );
		return $out;
	}

	public function view_counts(): array {
		global $wpdb;
		$out                        = array_fill_keys( array_keys( self::VIEWS ), 0 );
		list( $scope, $scope_args ) = self::scope_sql( $this->lesson_scope, 'u.home_post_id' );
		foreach ( Db::rows( 'SELECT p.post_status, IF( u.state = %d, 1, 0 ) AS rl_archived, COUNT(*) AS n FROM %i u JOIN %i p ON p.ID = u.home_post_id WHERE p.post_type = %s AND u.unit_type <> %d' . $scope . ' GROUP BY p.post_status, rl_archived', array_merge( array( ObjectState::ARCHIVED->value, Db::table( 'units' ), $wpdb->posts, PostTypes::LESSON, UnitType::QUIZ->value ), $scope_args ) ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the scope is constant SQL with placeholders (scope_sql()); every value is a replacement (one merged array).
			$archived = 1 === (int) $row['rl_archived'] && 'trash' !== (string) $row['post_status'];
			foreach ( self::VIEWS as $view => $statuses ) {
				if ( in_array( (string) $row['post_status'], $statuses, true ) && ( 'trash' === $view || ( 'archived' === $view ) === $archived ) ) {
					$out[ $view ] += (int) $row['n'];
				}
			}
		}
		return $out;
	}
}
