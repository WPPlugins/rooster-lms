<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

defined( 'ABSPATH' ) || exit;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\CompletionRule;
use RoosterLMS\Content\CourseSettings;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\StaffRole;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Adopter;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Group;
use RoosterLMS\Import\MasterStudy\LmsRm;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Orgs\OrgService;

final class CoursesStep extends BaseStep {

	private ?array $unnamed = null;

	private const META = array(
		Schema::COURSE_AUDIENCES,
		Schema::COURSE_SORTING,
		Schema::COURSE_CO_TEACHERS,
		Schema::COURSE_CO_TEACHER,
		Schema::COURSE_ACCESS,
		Schema::COURSE_END_TIME,
		Schema::COURSE_PREREQ,
	);

	public const MA_META = array( 'level', 'status', 'status_dates_start', 'status_dates_end', 'featured', 'is_featured', 'duration_info', 'video_duration', 'lock_lesson', 'is_lock_lesson' );

	public function key(): string {
		return 'courses';
	}

	public static function taxonomies(): array {
		return array( Schema::TAXONOMY, Taxonomies::COURSE_CATEGORY );
	}

	public static function post_rows( array $ids ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( Reader::ids( $ids ), Reader::CHUNK ) as $chunk ) {
			$rows = Db::rows( 'SELECT ID, post_title, post_content, post_excerpt, post_status, post_author, menu_order FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $chunk ) );
			foreach ( $rows as $row ) {
				$out[ (int) $row['ID'] ] = array(
					'title'   => (string) $row['post_title'],
					'content' => (string) $row['post_content'],
					'excerpt' => (string) $row['post_excerpt'],
					'status'  => (string) $row['post_status'],
					'author'  => (int) $row['post_author'],
					'order'   => (int) $row['menu_order'],
				);
			}
		}
		return $out;
	}

	private static function describe( Group $group, array $posts, array $meta ): array {
		$texts     = array();
		$audiences = array();
		$teachers  = array();
		$access    = 0;
		$prereq    = 0;
		foreach ( $group->members as $lang => $id ) {
			$p              = $posts[ $id ] ?? array();
			$texts[ $lang ] = sha1( GreekEntities::decode( (string) ( $p['title'] ?? '' ) ) . "\0" . GreekEntities::decode( (string) ( $p['content'] ?? '' ) ) . "\0" . GreekEntities::decode( (string) ( $p['excerpt'] ?? '' ) ) . "\0" . ( $p['status'] ?? '' ) );
			foreach ( (array) ( $meta[ $id ][ Schema::COURSE_AUDIENCES ] ?? array() ) as $slug ) {
				$slug = OrgService::slug( (string) $slug );
				if ( '' !== $slug ) {
					$audiences[] = $slug;
				}
			}
			$access = max( $access, Reader::int( $meta[ $id ][ Schema::COURSE_ACCESS ] ?? 0 ), Reader::int( $meta[ $id ][ Schema::COURSE_END_TIME ] ?? 0 ) );
			$req    = $meta[ $id ][ Schema::COURSE_PREREQ ] ?? '';
			$prereq = max( $prereq, ( is_array( $req ) ? count( array_filter( $req ) ) : ( '' !== Reader::str( $req ) ? 1 : 0 ) ) );
		}
		$audiences = array_values( array_unique( $audiences ) );
		sort( $audiences );
		$members = array_values( array_unique( array_merge( array( $group->home ), array_values( $group->members ) ) ) );
		foreach ( $members as $id ) {
			$list = $meta[ $id ][ Schema::COURSE_CO_TEACHERS ] ?? array();
			foreach ( is_array( $list ) ? $list : array( $list ) as $user ) {
				$teachers[] = Reader::int( $user );
			}
			$teachers[] = Reader::int( $meta[ $id ][ Schema::COURSE_CO_TEACHER ] ?? 0 );
		}
		$teachers = Reader::ordered_ids( $teachers );
		$home     = $posts[ $group->home ] ?? array();
		$sorting  = Reader::str( $meta[ $group->home ][ Schema::COURSE_SORTING ] ?? '' );
		return array(
			'members'   => $group->members,
			'texts'     => $texts,
			'author'    => (int) ( $home['author'] ?? 0 ),
			'teachers'  => $teachers,
			'audiences' => $audiences,
			'sorting'   => is_numeric( $sorting ) ? (int) $sorting : null,
			'order'     => (int) ( $home['order'] ?? 0 ),
			'access'    => $access,
			'prereq'    => $prereq,
			'listing'   => 'public',
			'ma'        => self::describe_ma( $group, $meta ),
		);
	}

	public static function locked_site_wide(): bool {
		$ms = get_option( Schema::OPT_MS_SETTINGS, array() );
		return is_array( $ms ) && Reader::flag( $ms['locked'] ?? '' );
	}

	private static function describe_ma( Group $group, array $meta ): array {
		$home      = $meta[ $group->home ] ?? array();
		$durations = array();
		foreach ( $group->members as $lang => $id ) {
			foreach ( array( 'duration_info' => 'duration_label', 'video_duration' => 'video_duration_label' ) as $key => $field ) {
				$text = mb_substr( trim( sanitize_text_field( GreekEntities::decode( Reader::str( $meta[ $id ][ $key ] ?? '' ) ) ) ), 0, 100 );
				if ( '' !== $text ) {
					$durations[ $field ][ (string) $lang ] = $text;
				}
			}
		}
		$ms = static fn( $value ): ?string => Reader::int( $value ) > 0 ? gmdate( 'Y-m-d H:i:s', intdiv( Reader::int( $value ), 1000 ) ) : null;
		return array(
			'level'      => sanitize_key( Reader::str( $home['level'] ?? '' ) ),
			'badge'      => sanitize_key( Reader::str( $home['status'] ?? '' ) ),
			'from'       => $ms( $home['status_dates_start'] ?? 0 ),
			'until'      => $ms( $home['status_dates_end'] ?? 0 ),
			'featured'   => Reader::flag( $home['featured'] ?? '' ) || Reader::flag( $home['is_featured'] ?? '' ),
			'sequential' => Reader::flag( $home['lock_lesson'] ?? '' ) || Reader::flag( $home['is_lock_lesson'] ?? '' ) || self::locked_site_wide(),
			'durations'  => $durations,
			'home_lang'  => (string) $group->home_lang(),
		);
	}

	private static function describe_many( array $groups ): array {
		$ids = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$posts = self::post_rows( $ids );
		$meta  = Reader::post_meta( $ids, array_merge( self::META, self::MA_META ) );
		$out   = array();
		foreach ( $groups as $group ) {
			$out[ $group->home ] = self::describe( $group, $posts, $meta );
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		$groups  = $this->site->courses();
		$info    = self::describe_many( $groups );
		$entries = $this->entries( 'course_group', array_map( static fn( Group $g ): string => (string) $g->home, $groups ) );
		$ids     = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$out = array(
			'create'       => 0,
			'update'       => 0,
			'unchanged'    => 0,
			'posts'        => count( $ids ),
			'decoded'      => 0,
			'access_days'  => 0,
			'prerequisite' => 0,
			'own_courses'  => LmsRm::feature( Schema::OPT_COURSE_VISIBILITY ) ? 1 : 0,
		);
		foreach ( self::post_rows( $ids ) as $row ) {
			$out['decoded'] += ( GreekEntities::affects( $row['title'] ) || GreekEntities::affects( $row['content'] ) || GreekEntities::affects( $row['excerpt'] ) ) ? 1 : 0;
		}
		foreach ( $groups as $group ) {
			$item                 = $info[ $group->home ];
			$entry                = $entries[ (string) $group->home ] ?? null;
			$out['access_days']  += $item['access'] > 0 ? 1 : 0;
			$out['prerequisite'] += $item['prereq'] > 0 ? 1 : 0;
			++$out[ null === $entry ? 'create' : ( self::checksum( $item ) === $entry->checksum ? 'unchanged' : 'update' ) ];
		}
		return new StepCount( count( $groups ), $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$page = Site::page( $this->site->courses(), $after, min( $limit, 25 ) );
		if ( array() === $page ) {
			return null;
		}
		$info = self::describe_many( $page );
		$sum  = array();
		$last = null;
		foreach ( $page as $group ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$outcome         = $this->one( $c, $group, $info[ $group->home ] );
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
			$last            = $group->home;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function one( ImportContext $c, Group $group, array $item ): string {
		$key   = (string) $group->home;
		$sum   = self::checksum( $item );
		$entry = $this->entry( 'course_group', $key );
		if ( null !== $entry && $entry->checksum === $sum && null !== Services::course_repo()->get( $entry->object_id ) ) {
			return 'unchanged';
		}
		$filed     = 0;
		$course_id = (int) Transaction::run(
			function () use ( $c, $group, $key, &$filed ): int {
				Transaction::after_commit(
					function () use ( $c, $group, &$filed ): void {
						if ( $filed > 0 ) {
							$this->prefile( $c, $filed, $group );
						}
					}
				);
				$prev = Adopter::adopt_posts( $group->ids(), PostTypes::COURSE, self::taxonomies(), $this->site->has_icl() );
				foreach ( $prev as $post_id => $values ) {
					$c->ledger->put( 'post', (string) $post_id, ImportObject::POST, $post_id, self::checksum( $values ), LedgerMode::ADOPTED, $values, $c->run->id );
				}
				$course_id = Services::courses()->register_group( ObjectType::COURSE, $group->members, $group->home, $c->actor );
				$c->ledger->put( 'course_group', $key, ImportObject::COURSE, $course_id, '', LedgerMode::COPIED, null, $c->run->id );
				$filed = $course_id;
				return $course_id;
			}
		);
		foreach ( $group->ids() as $post_id ) {
			clean_post_cache( $post_id );
		}
		Services::course_repo()->forget( array( $course_id ), $group->ids() );
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			$this->finding( $c, 'course_not_created', ImportObject::POST, $group->home );
			return 'skipped';
		}
		Services::courses()->update_settings( $course_id, new CourseSettings( CourseVisibility::PUBLIC, EnrolPolicy::GRANTED, CompletionRule::ALL_REQUIRED, 100, (bool) ( $item['ma']['sequential'] ?? false ) ), $c->actor );
		$ma = $this->ma_columns( $c, $course_id, (array) ( $item['ma'] ?? array() ) );
		if ( $item['access'] > 0 ) {
			$this->finding( $c, 'access_days_not_applied', ImportObject::COURSE, $course_id );
		}
		$audiences = array();
		foreach ( $this->entries( 'audience', (array) $item['audiences'] ) as $audience ) {
			$audiences[] = $audience->object_id;
		}
		if ( count( $audiences ) < count( (array) $item['audiences'] ) ) {
			$this->finding( $c, 'unknown_audience', ImportObject::COURSE, $course_id );
		}
		$staff  = array_values( array_unique( array_filter( array_merge( array( (int) $item['author'] ), (array) $item['teachers'] ) ) ) );
		$exists = Reader::existing_users( $staff );
		$staff  = array_values( array_filter( $staff, static fn( int $id ): bool => isset( $exists[ $id ] ) ) );
		Transaction::run(
			static function () use ( $c, $course_id, $audiences, $staff, $key, $sum, $ma ): void {
				global $wpdb;
				Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'courses' ), $course_id );
				Db::query(

						"UPDATE %i SET level_id = NULLIF(%d, 0), badge_id = NULLIF(%d, 0), badge_from = NULLIF(%s, ''), badge_until = NULLIF(%s, ''), is_featured = %d, duration_label = %s, video_duration_label = %s WHERE id = %d",
						Db::table( 'courses' ),
						$ma['level_id'],
						$ma['badge_id'],
						$ma['badge_from'],
						$ma['badge_until'],
						$ma['is_featured'],
						$ma['duration_label'],
						$ma['video_duration_label'],
						$course_id

				);
				Db::query( 'DELETE FROM %i WHERE course_id = %d', Db::table( 'course_audiences' ), $course_id );
				$values = array();
				foreach ( Reader::ids( $audiences ) as $audience ) {
					$values[] = SqlPart::of( '(%d, %d)', $course_id, $audience );
				}
				if ( array() !== $values ) {
					Db::query( SqlPart::of( 'INSERT IGNORE INTO %i (course_id, audience_id) VALUES ', Db::table( 'course_audiences' ) )->add( SqlPart::join( ', ', $values ) ) );
				}
				Db::query( 'DELETE FROM %i WHERE course_id = %d AND role IN (%d, %d)', Db::table( 'course_staff' ), $course_id, StaffRole::PRINCIPAL->value, StaffRole::INSTRUCTOR->value );
				\RoosterLMS\Content\CourseStaffService::invalidate_staff_users();
				$values = array();
				foreach ( $staff as $index => $user_id ) {
					$values[] = SqlPart::of( '(%d, %d, %d, %d)', $course_id, $user_id, ( 0 === $index ? StaffRole::PRINCIPAL : StaffRole::INSTRUCTOR )->value, $index + 1 );
				}
				if ( array() !== $values ) {
					Db::query( SqlPart::of( 'INSERT INTO %i (course_id, user_id, role, position) VALUES ', Db::table( 'course_staff' ) )->add( SqlPart::join( ', ', $values )->add( ' ON DUPLICATE KEY UPDATE role = VALUES(role), position = VALUES(position)' ) ) );
					\RoosterLMS\Content\CourseStaffService::invalidate_staff_users();
				}
				Services::course_staff()->repair( array( $course_id ) );
				$c->ledger->put( 'course_group', $key, ImportObject::COURSE, $course_id, $sum, LedgerMode::COPIED, null, $c->run->id );
			}
		);
		Services::audience_repo()->forget();
		Services::course_repo()->forget( array( $course_id ) );
		$this->ma_translations( $course_id, (array) ( $item['ma'] ?? array() ), $ma );
		return null === $entry ? 'created' : 'updated';
	}

	private function ma_columns( ImportContext $c, int $course_id, array $ma ): array {
		$level = '' !== (string) ( $ma['level'] ?? '' ) ? $this->entry( 'level', (string) $ma['level'] ) : null;
		$badge = '' !== (string) ( $ma['badge'] ?? '' ) ? $this->entry( 'badge', (string) $ma['badge'] ) : null;
		$this->unnamed ??= array(
			'level' => ( new LevelsStep( $this->site ) )->unnamed(),
			'badge' => ( new BadgesStep( $this->site ) )->unnamed(),
		);
		if ( '' !== (string) ( $ma['level'] ?? '' ) && null === $level && ! isset( $this->unnamed['level'][ (string) $ma['level'] ] ) ) {
			$this->finding( $c, 'level_unmapped', ImportObject::COURSE, $course_id );
		}
		if ( '' !== (string) ( $ma['badge'] ?? '' ) && null === $badge && ! isset( $this->unnamed['badge'][ (string) $ma['badge'] ] ) ) {
			$this->finding( $c, 'badge_unmapped', ImportObject::COURSE, $course_id );
		}
		if ( null !== $badge && ( null === ( $ma['from'] ?? null ) ) !== ( null === ( $ma['until'] ?? null ) ) ) {
			$this->finding( $c, 'badge_one_date', ImportObject::COURSE, $course_id );
		}
		$home   = (string) ( $ma['home_lang'] ?? '' );
		$labels = array();
		foreach ( array( 'duration_label', 'video_duration_label' ) as $field ) {
			$all              = (array) ( $ma['durations'][ $field ] ?? array() );
			$labels[ $field ] = (string) ( $all[ $home ] ?? ( array() === $all ? '' : reset( $all ) ) );
		}
		return array(
			'level_id'             => null === $level ? 0 : $level->object_id,
			'badge_id'             => null === $badge ? 0 : $badge->object_id,
			'badge_from'           => null === $badge ? '' : (string) ( $ma['from'] ?? '' ),
			'badge_until'          => null === $badge ? '' : (string) ( $ma['until'] ?? '' ),
			'is_featured'          => ! empty( $ma['featured'] ) ? 1 : 0,
			'duration_label'       => $labels['duration_label'],
			'video_duration_label' => $labels['video_duration_label'],
		);
	}

	private function ma_translations( int $course_id, array $ma, array $columns ): void {
		$home = (string) ( $ma['home_lang'] ?? '' );
		foreach ( array( 'duration_label', 'video_duration_label' ) as $field ) {
			$base = (string) $columns[ $field ];
			if ( '' === $base ) {
				continue;
			}
			Services::strings()->register( \RoosterLMS\I18n\TextObject::COURSE, $course_id, $base, $field );
			foreach ( (array) ( $ma['durations'][ $field ] ?? array() ) as $lang => $text ) {
				if ( (string) $lang !== $home && '' !== (string) $lang ) {
					Services::strings()->import_translation( \RoosterLMS\I18n\TextObject::COURSE, $course_id, $base, (string) $lang, (string) $text, true, $field );
				}
			}
		}
	}

	private function prefile( ImportContext $c, int $course_id, Group $group ): void {
		global $wpdb;
		$ids  = $group->ids();
		$cats = array_map(
			'intval',
			Db::col(

					'SELECT DISTINCT ct.category_id FROM %i tr
					JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
					JOIN %i ct ON ct.term_id = tt.term_id
					JOIN %i cat ON cat.id = ct.category_id AND cat.state = 1
					WHERE tr.object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY ct.category_id',
					array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, Taxonomies::COURSE_CATEGORY, Db::table( 'category_terms' ), Db::table( 'categories' ) ), $ids )

			)
		);
		if ( array() === $cats ) {
			return;
		}
		try {
			Services::categories()->set_filing( ObjectType::COURSE, $course_id, $cats, $c->actor );
		} catch ( \RoosterLMS\Domain\DomainError $e ) {
			$this->finding( $c, 'filing_failed', ImportObject::COURSE, $course_id, array( 'code' => $e->error->value ) );
		}
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run ) {
			return null;
		}
		$groups  = $this->site->courses();
		$entries = $this->entries( 'course_group', array_map( static fn( Group $g ): string => (string) $g->home, $groups ) );
		$keys    = array();
		$homes   = array();
		foreach ( $groups as $group ) {
			$entry = $entries[ (string) $group->home ] ?? null;
			if ( null !== $entry ) {
				$homes[ $entry->object_id ] = $group->home;
			}
		}
		if ( array() === $homes ) {
			return null;
		}
		$posts = self::post_rows( array_values( $homes ) );
		$meta  = Reader::post_meta( array_values( $homes ), array( Schema::COURSE_SORTING ) );
		foreach ( $homes as $course_id => $home ) {
			$sorting            = Reader::str( $meta[ $home ][ Schema::COURSE_SORTING ] ?? '' );
			$keys[ $course_id ] = array(
				is_numeric( $sorting ) ? 0 : 1,
				is_numeric( $sorting ) ? (int) $sorting : 0,
				(int) ( $posts[ $home ]['order'] ?? 0 ),
				Fold::fold( GreekEntities::decode( (string) ( $posts[ $home ]['title'] ?? '' ) ) ),
				$course_id,
			);
		}
		$ids        = array_keys( $homes );
		$categories = array();
		foreach ( array_chunk( $ids, Reader::CHUNK ) as $chunk ) {
			$categories = array_merge( $categories, array_map( 'intval', Db::col( 'SELECT DISTINCT category_id FROM %i WHERE object_type = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Db::table( 'category_objects' ), ObjectType::COURSE->value ), $chunk ) ) ) );
		}
		$categories = Reader::ids( $categories );
		$after      = (int) ( $cursor['after'] ?? 0 );
		foreach ( $categories as $category_id ) {
			if ( $category_id <= $after ) {
				continue;
			}
			if ( ! self::in_time( $deadline ) && $after > 0 ) {
				return array( 'after' => $after );
			}
			$current  = array_map( 'intval', Db::col( 'SELECT object_id FROM %i WHERE category_id = %d AND object_type = %d ORDER BY position = 0, position, object_id DESC', Db::table( 'category_objects' ), $category_id, ObjectType::COURSE->value ) );
			$imported = array_values( array_filter( $current, static fn( int $id ): bool => isset( $keys[ $id ] ) ) );
			usort( $imported, static fn( int $a, int $b ): int => $keys[ $a ] <=> $keys[ $b ] );
			$order = array_merge( $imported, array_values( array_diff( $current, $imported ) ) );
			$cat   = Services::category_repo()->get( $category_id );
			if ( null !== $cat && $cat->is_active() && CategoryTaxonomy::COURSE === $cat->taxonomy && array() !== $order ) {
				Services::categories()->reorder_objects( $category_id, $order, $c->actor );
			}
			$after = $category_id;
		}
		return null;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk( $c, ImportObject::COURSE, $cur, $deadline, array( self::class, 'delete_courses' ), 10 ),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::POST,
					$cur,
					$deadline,
					static fn( array $entries ): array => self::restore_posts( $entries, Schema::COURSE, PostTypes::COURSE, self::taxonomies() ),
					100
				),
			)
		);
	}

	public static function restore_posts( array $entries, string $source_type, string $new_type, array $taxonomies ): array {
		$done = array();
		Transaction::run(
			static function () use ( $entries, $source_type, $new_type, $taxonomies, &$done ): void {
				foreach ( $entries as $entry ) {
					if ( LedgerMode::ADOPTED !== $entry->mode || ! is_array( $entry->prev ) || ( $entry->prev['post_type'] ?? '' ) !== $source_type ) {
						continue;
					}
					Adopter::restore_post( $entry->object_id, $entry->prev, $new_type, $taxonomies );
					$done[] = $entry->object_id;
				}
			}
		);
		foreach ( $done as $post_id ) {
			clean_post_cache( $post_id );
		}
		Services::course_repo()->forget( array(), $done );
		Services::unit_repo()->forget( array(), $done );
		return $done;
	}

	public static function delete_courses( array $entries ): array {
		$ids = Reader::ids( array_map( static fn( $e ): int => $e->object_id, $entries ) );
		foreach ( $ids as $course_id ) {
			Transaction::run(
				static function () use ( $course_id ): void {
				$items = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE course_id = %d ORDER BY id FOR UPDATE', Db::table( 'items' ), $course_id ) );
					$posts = array_map( 'intval', Db::col( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d', Db::table( 'object_posts' ), ObjectType::COURSE->value, $course_id ) );
					$attempts = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE course_id = %d ORDER BY id FOR UPDATE', Db::table( 'attempts' ), $course_id ) );
					foreach ( array_chunk( $attempts, Reader::CHUNK ) as $chunk ) {
						foreach ( array( 'attempt_answers', 'regrades' ) as $table ) {
							Db::query( 'DELETE FROM %i WHERE attempt_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Db::table( $table ) ), $chunk ) );
						}
					}
					$dependants = array_map( 'intval', Db::col( 'SELECT course_id FROM %i WHERE requires_course_id = %d AND course_id <> %d ORDER BY course_id', Db::table( 'course_prereqs' ), $course_id, $course_id ) );
					Db::query( 'DELETE FROM %i WHERE course_id = %d OR requires_course_id = %d', Db::table( 'course_prereqs' ), $course_id, $course_id );
					foreach ( $dependants as $dependant ) {
						Db::query( 'UPDATE %i SET prereq_count = (SELECT COUNT(*) FROM %i WHERE course_id = %d) WHERE id = %d', Db::table( 'courses' ), Db::table( 'course_prereqs' ), $dependant, $dependant );
					}
					foreach ( array( 'item_progress', 'progress', 'enrolments', 'grants', 'course_stats', 'org_course_stats', 'course_audiences', 'course_staff', 'org_catalogue', 'attempts', 'certificates', 'items', 'sections', 'events' ) as $table ) {
						Db::query( 'DELETE FROM %i WHERE course_id = %d', Db::table( $table ), $course_id );
					}
					\RoosterLMS\Content\CourseStaffService::invalidate_staff_users();
					\RoosterLMS\CourseInfo\Cleanup::course_deleted( $course_id );
					Db::query( 'DELETE FROM %i WHERE object_type = %d AND object_id = %d', Db::table( 'category_objects' ), ObjectType::COURSE->value, $course_id );
					Db::query( 'DELETE FROM %i WHERE object_type = %d AND object_id = %d', Db::table( 'object_posts' ), ObjectType::COURSE->value, $course_id );
					if ( array() !== $items ) {
						Db::query( 'DELETE FROM %i WHERE item_id IN (' . implode( ',', array_fill( 0, count( $items ), '%d' ) ) . ')', array_merge( array( Db::table( 'access_rules' ) ), $items ) );
					}
					Db::query( 'DELETE FROM %i WHERE course_id = %d', Db::table( 'access_rules' ), $course_id );
					Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'courses' ), $course_id );
					Services::course_repo()->forget( array( $course_id ), $posts );
				}
			);
		}
		Services::curriculum_repo()->forget();
		Services::prerequisite_repo()->forget();
		Services::gate()->forget();
		Services::visibility()->forget();
		Services::visibility()->bump( true );
		return $ids;
	}
}
