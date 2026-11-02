<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

defined( 'ABSPATH' ) || exit;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Group;
use RoosterLMS\Import\MasterStudy\LessonPlan;
use RoosterLMS\Import\MasterStudy\PackageSource;
use RoosterLMS\Import\MasterStudy\ProBridge;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;

final class PackagesStep extends BaseStep {

	public const CARRIER_CONTENT = '<!-- wp:rooster-lms-pro/package-player /-->';

	public const PREVIEW_NAMES = 5;

	public const PREVIEW_ROWS = 500;

	public const DROPPED = 'dropped';

	private ?PackageSource $sources = null;

	private function sources(): PackageSource {
		if ( null === $this->sources ) {
			$this->sources = new PackageSource( (string) wp_upload_dir( null, false )['basedir'] );
		}
		return $this->sources;
	}

	public function key(): string {
		return 'packages';
	}

	public static function relative( string $path ): string {
		$path = str_replace( '\\', '/', trim( $path ) );
		$at   = strpos( $path, 'wp-content/uploads/' );
		if ( false === $at ) {
			return '';
		}
		$rel = trim( rawurldecode( (string) strtok( substr( $path, $at + strlen( 'wp-content/uploads/' ) ), '?#' ) ), '/' );
		foreach ( explode( '/', $rel ) as $part ) {
			if ( '' === $part || '.' === $part || '..' === $part ) {
				return '';
			}
		}
		return $rel;
	}

	public static function folders( Group $group, array $meta ): array {
		$out = array();
		foreach ( $group->members as $lang => $post_id ) {
			$raw = $meta[ $post_id ][ Schema::COURSE_SCORM ] ?? null;
			$pkg = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
			if ( ! is_array( $pkg ) ) {
				continue;
			}
			$rel = self::relative( (string) ( $pkg['path'] ?? '' ) );
			$rel = '' !== $rel ? $rel : self::relative( (string) ( $pkg['url'] ?? '' ) );
			if ( '' !== $rel ) {
				$out[ $lang ] = $rel;
			}
		}
		ksort( $out );
		return $out;
	}

	private static function dir( string $rel ): string {
		return trailingslashit( (string) wp_upload_dir( null, false )['basedir'] ) . $rel;
	}

	public function count( ImportContext $c ): StepCount {
		$groups = $this->site->courses();
		$ids    = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$meta    = Reader::post_meta( $ids, array( Schema::COURSE_SCORM ) );
		$folders = array();
		$courses = 0;
		$missing = 0;
		$zips    = 0;
		$checked = array();
		$details = array();
		$short   = 0;
		$files   = 0;
		$lessons = array(
			'lessons_two_level' => 0,
			'lessons_only'      => 0,
			'lessons_fallback'  => 0,
			'lessons_mismatch'  => 0,
			'lesson_items'      => 0,
		);
		foreach ( $groups as $group ) {
			$f = self::folders( $group, $meta );
			if ( array() !== $f ) {
				++$courses;
			}
			$course_short = false;
			foreach ( array_unique( array_values( $f ) ) as $rel ) {
				$folders[ $rel ] = true;
				$source          = $this->sources()->choose( $rel );
				if ( ! array_key_exists( $rel, $checked ) ) {
					$checked[ $rel ] = PackageSource::assets( $source );
				}
				$assets       = $checked[ $rel ];
				$lacking      = null === $assets ? 0 : $assets['missing_count'];
				$course_short = $course_short || $lacking > 0;
				$files       += $lacking;
				if ( ( $lacking > 0 || 'zip' === $source['kind'] ) && count( $details ) < self::PREVIEW_ROWS ) {
					$details[] = array(
						'course'  => (int) $group->home,
						'folder'  => basename( $rel ),
						'source'  => $source['kind'],
						'refs'    => null === $assets ? 0 : $assets['refs'],
						'missing' => $lacking,
						'files'   => null === $assets ? '' : implode( ', ', array_slice( $assets['missing'], 0, self::PREVIEW_NAMES ) ),
					);
				}
			}
			$short += $course_short ? 1 : 0;
			$plans = array();
			foreach ( $f as $lang => $rel ) {
				$source = $this->sources()->choose( $rel );
				if ( 'dir' === $source['kind'] ) {
					$plans[ $lang ] = ProBridge::lessons_of_dir( (string) $source['path'], (string) $lang );
				}
			}
			if ( array() !== array_filter( $plans ) ) {
				$plan                         = LessonPlan::build( $plans, (string) array_search( $group->home, $group->members, true ), array() );
				$name                         = 'lessons_' . self::kind_total( $plan['kind'] );
				$lessons[ $name ]             = ( $lessons[ $name ] ?? 0 ) + 1;
				$lessons['lesson_items']     += count( $plan['lessons'] );
				$lessons['lessons_mismatch'] += $plan['mismatch'] ? 1 : 0;
			}
		}
		foreach ( array_keys( $folders ) as $rel ) {
			$kind     = $this->sources()->choose( $rel )['kind'];
			$missing += 'none' === $kind ? 1 : 0;
			$zips    += 'zip' === $kind ? 1 : 0;
		}
		return new StepCount(
			$courses,
			array(
				'folders'                => count( $folders ),
				'folder_missing'         => $missing,
				'zip_sources'            => $zips,
				'courses_assets_missing' => $short,
				'assets_missing'         => $files,
				'pro_absent'             => ProBridge::available() ? 0 : 1,
			) + $lessons,
			$details
		);
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		if ( ! ProBridge::available() ) {
			if ( '' === $after ) {
				$this->finding( $c, 'pro_absent', ImportObject::PACKAGE, 0 );
				$this->totals( $c, array( 'skipped_pro_absent' => 1 ) );
			}
			return null;
		}
		$page = Site::page( $this->site->courses(), $after, min( $limit, 10 ) );
		if ( array() === $page ) {
			return null;
		}
		$ids = array();
		foreach ( $page as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$meta = Reader::post_meta( $ids, array( Schema::COURSE_SCORM ) );
		$sum  = array();
		$last = null;
		foreach ( $page as $group ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$folders = self::folders( $group, $meta );
			$outcome = array() === $folders ? 'none' : $this->one( $c, $group, $folders );
			if ( 'none' !== $outcome ) {
				$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
			}
			$last = $group->home;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function one( ImportContext $c, Group $group, array $folders ): string {
		$course_entry = $this->entry( 'course_group', (string) $group->home );
		$course_id    = null === $course_entry ? 0 : $course_entry->object_id;
		if ( $course_id <= 0 || null === Services::course_repo()->get( $course_id ) ) {
			return 'skipped';
		}
		$key = (string) $group->home;
		$sum = self::checksum( $folders );
		$packages = array();
		foreach ( array_unique( array_values( $folders ) ) as $rel ) {
			$package = $this->package( $c, $rel, $course_id, $group );
			if ( $package > 0 ) {
				$packages[ $rel ] = $package;
			}
		}
		$by_lang = array();
		foreach ( $folders as $lang => $rel ) {
			if ( isset( $packages[ $rel ] ) ) {
				$by_lang[ $lang ] = $packages[ $rel ];
			}
		}
		if ( array() === $by_lang ) {
			return 'skipped';
		}
		$titles   = CoursesStep::post_rows( array_values( $group->members ) );
		$fallback = array();
		foreach ( $group->members as $lang => $post_id ) {
			$fallback[ $lang ] = (string) ( $titles[ $post_id ]['title'] ?? '' );
		}
		$plans = array();
		foreach ( $by_lang as $lang => $package ) {
			$plans[ $lang ] = ProBridge::lessons( $package, (string) $lang );
		}
		$home_lang = (string) array_search( $group->home, $group->members, true );
		$plan      = LessonPlan::build( $plans, $home_lang, $fallback );
		if ( $plan['mismatch'] ) {
			$this->finding( $c, 'package_lessons_mismatch', ImportObject::COURSE, $course_id );
		} elseif ( 'rise_unreadable' === $plan['reason'] ) {
			$this->finding( $c, 'package_lessons_unreadable', ImportObject::COURSE, $course_id );
		}
		$this->cross_check( $c, $group, $plan, $home_lang, $course_id );
		$plan_sum = sha1( $sum . LessonPlan::signature( $plan ) . (string) wp_json_encode( $by_lang ) );
		$count    = count( $plan['lessons'] );
		$entries  = $this->entries( 'pkg_lesson', array_map( static fn( int $k ): string => $key . ':' . $k, range( 0, $count ) ) );
		if ( $this->unchanged( $entries, $key, $count, $plan_sum ) ) {
			return 'unchanged';
		}
		$fresh = array() === $entries;
		$section_ids = array();
		foreach ( $plan['sections'] as $j => $row ) {
			$section_ids[ $j ] = $this->section( $c, $key . ':' . $j, $row, $home_lang, $course_id );
		}
		$this->drop_sections( $c, $key, count( $plan['sections'] ) );
		$distinct = array_values( array_unique( array_values( $by_lang ) ) );
		$lead     = 0;
		foreach ( $plan['lessons'] as $k => $lesson ) {
			$unit_id = $this->lesson_unit( $c, $key . ':' . $k, $lesson['titles'], array_keys( $by_lang ), (int) ( $titles[ $group->home ]['author'] ?? 0 ), $course_id );
			if ( $unit_id <= 0 ) {
				continue;
			}
			$lead = 0 === $lead ? $unit_id : $lead;
			try {
				if ( 1 === count( $distinct ) ) {
					$lang_key = (string) ( $lesson['keys'][ $home_lang ] ?? reset( $lesson['keys'] ) );
					self::bind_one( $unit_id, '', $distinct[0], $lang_key, $lead, (int) $lesson['flags'], $c );
				} else {
					foreach ( $by_lang as $lang => $package ) {
						self::bind_one( $unit_id, (string) $lang, $package, (string) ( $lesson['keys'][ $lang ] ?? '' ), $lead, (int) $lesson['flags'], $c );
					}
				}
			} catch ( \Throwable $e ) {
				$this->finding( $c, 'bind_failed', ImportObject::UNIT, $unit_id, array( 'course' => $course_id ) );
			}
			$this->publish( $c, $key . ':' . $k, array_keys( $by_lang ) );
			$section = $lesson['section'] >= 0 ? ( $section_ids[ $lesson['section'] ] ?? null ) : null;
			$items   = Services::curriculum()->add_units( $course_id, array( $unit_id ), $section, $c->actor );
			$item_id = (int) ( $items[ $unit_id ] ?? 0 );
			if ( $item_id > 0 ) {
				$lesson_key = $key . ':' . $k;
				Transaction::run(
					static function () use ( $c, $lesson_key, $item_id, $plan_sum ): void {
						$c->ledger->put( 'pkg_lesson', $lesson_key, ImportObject::ITEM, $item_id, $plan_sum, LedgerMode::COPIED, null, $c->run->id );
					}
				);
			}
		}
		$this->totals(
			$c,
			array(
				'lesson_items' => $count,
				'lessons_' . self::kind_total( $plan['kind'] ) => 1,
			)
		);
		$this->drop_lessons( $c, $key, $count );
		$this->replace_package_item( $c, $key );
		return $fresh ? 'created' : 'updated';
	}

	private function unchanged( array $entries, string $key, int $count, string $plan_sum ): bool {
		if ( isset( $entries[ $key . ':' . $count ] ) && self::DROPPED !== $entries[ $key . ':' . $count ]->checksum ) {
			return false;
		}
		$ids = array();
		for ( $k = 0; $k < $count; $k++ ) {
			$entry = $entries[ $key . ':' . $k ] ?? null;
			if ( null === $entry || $entry->checksum !== $plan_sum ) {
				return false;
			}
			$ids[] = $entry->object_id;
		}
		$items = Services::curriculum_repo()->items( $ids );
		foreach ( $ids as $id ) {
			if ( null === ( $items[ $id ] ?? null ) ) {
				return false;
			}
		}
		return true;
	}

	private static function kind_total( string $kind ): string {
		return match ( $kind ) {
			LessonPlan::SECTIONS => 'two_level',
			LessonPlan::SINGLE => 'fallback',
			default => 'only',
		};
	}

	private static function bind_one( int $unit_id, string $lang, int $package, string $key, int $lead, int $flags, ImportContext $c ): void {
		if ( ProBridge::has_lessons() ) {
			ProBridge::bind_lesson( $unit_id, $lang, $package, $key, str_starts_with( $key, 'rise:' ) ? $lead : 0, $flags, $c->actor );
		} else {
			ProBridge::bind( $unit_id, $lang, $package, $c->actor );
		}
	}

	private function section( ImportContext $c, string $skey, array $row, string $home_lang, int $course_id ): int {
		$title = (string) ( $row[ $home_lang ] ?? reset( $row ) );
		$title = '' !== $title ? $title : '—';
		$entry = $this->entry( 'pkg_section', $skey );
		$id    = null !== $entry && self::section_exists( $entry->object_id, $course_id ) ? $entry->object_id : 0;
		if ( 0 === $id ) {
			$id = Services::curriculum()->add_section( $course_id, $title, $c->actor )->id;
			Transaction::run(
				static function () use ( $c, $skey, $id ): void {
					$c->ledger->put( 'pkg_section', $skey, ImportObject::SECTION, $id, '', LedgerMode::COPIED, null, $c->run->id );
				}
			);
		} else {
			Services::curriculum()->rename_section( $id, $title, $c->actor );
		}
		foreach ( $row as $lang => $text ) {
			if ( $lang !== $home_lang && '' !== $text ) {
				Services::strings()->set( TextObject::SECTION, $id, 'title', (string) $lang, $text, $c->actor );
			}
		}
		return $id;
	}

	private function drop_sections( ImportContext $c, string $key, int $count ): void {
		for ( $j = $count; ; $j++ ) {
			$entry = $this->entry( 'pkg_section', $key . ':' . $j );
			if ( null === $entry ) {
				return;
			}
			if ( null !== Db::value( 'SELECT id FROM %i WHERE id = %d', Db::table( 'sections' ), $entry->object_id ) ) {
				Services::curriculum()->remove_section( $entry->object_id, $c->actor );
			}
		}
	}

	private static function section_exists( int $section_id, int $course_id ): bool {
		return $section_id > 0 && null !== Db::value( 'SELECT id FROM %i WHERE id = %d AND course_id = %d', Db::table( 'sections' ), $section_id, $course_id );
	}

	private function lesson_unit( ImportContext $c, string $lkey, array $titles, array $langs, int $author, int $course_id ): int {
		$carriers = array();
		$first    = 0;
		foreach ( $langs as $lang ) {
			$ckey    = $lkey . ':' . $lang;
			$title   = (string) ( $titles[ $lang ] ?? reset( $titles ) );
			$found   = $this->entry( 'pkg_lesson_post', $ckey );
			$post_id = null !== $found && get_post( $found->object_id ) instanceof \WP_Post ? $found->object_id : 0;
			if ( $post_id > 0 ) {
				if ( get_the_title( $post_id ) !== $title && (string) get_post_field( 'post_title', $post_id, 'raw' ) !== $title ) {
					wp_update_post(
						array(
							'ID'         => $post_id,
							'post_title' => $title,
						)
					);
				}
			} else {
				$post_id = (int) wp_insert_post(
					array(
						'post_type'    => PostTypes::LESSON,
						'post_title'   => $title,
						'post_status'  => 'draft',
						'post_content' => self::CARRIER_CONTENT,
						'post_author'  => $author,
					),
					false
				);
				if ( $post_id <= 0 ) {
					$this->finding( $c, 'carrier_not_created', ImportObject::COURSE, $course_id );
					continue;
				}
				Providers::current()->set_post_language( $post_id, (string) $lang, $first );
				Transaction::run(
					static function () use ( $c, $ckey, $post_id ): void {
						$c->ledger->put( 'pkg_lesson_post', $ckey, ImportObject::CARRIER, $post_id, '', LedgerMode::COPIED, null, $c->run->id );
					}
				);
			}
			$first             = 0 === $first ? $post_id : $first;
			$carriers[ $lang ] = $post_id;
		}
		if ( array() === $carriers ) {
			return 0;
		}
		$entry = $this->entry( 'pkg_lesson_unit', $lkey );
		if ( null !== $entry && null !== ( Services::unit_repo()->get_many( array( $entry->object_id ) )[ $entry->object_id ] ?? null ) ) {
			return $entry->object_id;
		}
		$unit_id = (int) Transaction::run(
			function () use ( $c, $carriers, $first, $lkey ): int {
				self::unmap_fresh( $carriers, $first );
				$unit_id = Services::courses()->register_group( ObjectType::UNIT, $carriers, $first, $c->actor );
				$c->ledger->put( 'pkg_lesson_unit', $lkey, ImportObject::UNIT, $unit_id, '', LedgerMode::COPIED, null, $c->run->id );
				return $unit_id;
			}
		);
		Services::unit_repo()->forget( array( $unit_id ), array_values( $carriers ) );
		Services::courses()->set_unit_type( $unit_id, UnitType::PACKAGE, $c->actor );
		return $unit_id;
	}

	private function publish( ImportContext $c, string $lkey, array $langs ): void {
		unset( $c );
		foreach ( $this->entries( 'pkg_lesson_post', array_map( static fn( $lang ): string => $lkey . ':' . $lang, $langs ) ) as $entry ) {
			if ( get_post( $entry->object_id ) instanceof \WP_Post && 'publish' !== get_post_status( $entry->object_id ) ) {
				wp_update_post(
					array(
						'ID'          => $entry->object_id,
						'post_status' => 'publish',
					)
				);
			}
		}
	}

	private function drop_lessons( ImportContext $c, string $key, int $count ): void {
		for ( $k = $count; ; $k++ ) {
			$entry = $this->entry( 'pkg_lesson', $key . ':' . $k );
			if ( null === $entry ) {
				return;
			}
			if ( null !== ( Services::curriculum_repo()->items( array( $entry->object_id ) )[ $entry->object_id ] ?? null ) ) {
				Services::curriculum()->remove_item( $entry->object_id, $c->actor );
			}
			if ( self::DROPPED !== $entry->checksum ) {
				$lesson_key = $key . ':' . $k;
				$item_id    = $entry->object_id;
				Transaction::run(
					static function () use ( $c, $lesson_key, $item_id ): void {
						$c->ledger->put( 'pkg_lesson', $lesson_key, ImportObject::ITEM, $item_id, self::DROPPED, LedgerMode::COPIED, null, $c->run->id );
					}
				);
			}
		}
	}

	private function replace_package_item( ImportContext $c, string $key ): void {
		$old = $this->entry( 'package_item', $key );
		if ( null === $old || null === ( Services::curriculum_repo()->items( array( $old->object_id ) )[ $old->object_id ] ?? null ) ) {
			return;
		}
		Services::curriculum()->remove_item( $old->object_id, $c->actor );
		if ( null === $this->entry( 'pkg_replaced', $key ) ) {
			$item_id = $old->object_id;
			Transaction::run(
				static function () use ( $c, $key, $item_id ): void {
					$c->ledger->put( 'pkg_replaced', $key, ImportObject::ITEM, $item_id, '', LedgerMode::COPIED, null, $c->run->id );
				}
			);
		}
		$this->totals( $c, array( 'package_items_replaced' => 1 ) );
	}

	private function cross_check( ImportContext $c, Group $group, array $plan, string $home_lang, int $course_id ): void {
		if ( ! $this->site->has( Schema::SECTIONS ) ) {
			return;
		}
		$rows = array_map( static fn( $t ): string => Fold::fold( GreekEntities::decode( (string) $t ) ), Db::col( 'SELECT title FROM %i WHERE course_id = %d ORDER BY `order`, id', Schema::table( Schema::SECTIONS ), $group->home ) );
		if ( array() === array_filter( $rows ) ) {
			return;
		}
		$ours = array_map( static fn( array $row ): string => Fold::fold( (string) ( $row[ $home_lang ] ?? reset( $row ) ) ), $plan['sections'] );
		$same = count( $rows ) === count( $ours );
		foreach ( $rows as $j => $title ) {
			$same = $same && ( '' === $title || ( $ours[ $j ] ?? null ) === $title );
		}
		if ( ! $same ) {
			$this->finding(
				$c,
				'package_sections_differ',
				ImportObject::COURSE,
				$course_id,
				array(
					'masterstudy' => count( $rows ),
					'package'     => count( $ours ),
				)
			);
		}
	}

	private function package( ImportContext $c, string $rel, int $course_id, Group $group ): int {
		$key    = sha1( $rel );
		$entry  = $this->entry( 'scorm_folder', $key );
		$known  = null !== $entry && $entry->object_id > 0 ? $entry->object_id : 0;
		$stored = null === $entry ? '' : $entry->checksum;
		$source = $this->sources()->choose( $rel );
		if ( 'none' === $source['kind'] ) {
			if ( 0 === $known ) {
				$this->finding( $c, 'package_folder_missing', ImportObject::COURSE, $course_id );
			}
			return $known;
		}
		$assets = PackageSource::assets( $source );
		if ( null !== $assets && $assets['missing_count'] > 0 ) {
			$this->finding(
				$c,
				'package_assets_missing',
				ImportObject::COURSE,
				$course_id,
				array(
					'source'  => $source['kind'],
					'refs'    => $assets['refs'],
					'missing' => $assets['missing_count'],
				)
			);
			$this->totals( $c, array( 'assets_missing' => $assets['missing_count'] ) );
		}
		if ( $known > 0 && $stored === $source['fingerprint'] ) {
			return $known;
		}
		$result = $this->send( $c, $source, $rel, $known, $course_id, $group );
		if ( null === $result && 'zip' === $source['kind'] && $source['folder'] ) {
			$source = array(
				'kind'        => 'dir',
				'path'        => self::dir( $rel ),
				'fingerprint' => PackageSource::fingerprint( PackageSource::files( self::dir( $rel ) ) ?? array() ),
			);
			if ( $known > 0 && $stored === $source['fingerprint'] ) {
				return $known;
			}
			$result = $this->send( $c, $source, $rel, $known, $course_id, $group );
		}
		if ( null === $result ) {
			return $known;
		}
		$this->totals( $c, array( 'package_' . $result['outcome'] => 1 ) );
		$fingerprint = (string) $source['fingerprint'];
		Transaction::run(
			static function () use ( $c, $key, $result, $fingerprint ): void {
				$c->ledger->put( 'scorm_folder', $key, ImportObject::PACKAGE, (int) $result['package_id'], $fingerprint, LedgerMode::EXTERNAL, null, $c->run->id );
			}
		);
		return (int) $result['package_id'];
	}

	private function send( ImportContext $c, array $source, string $rel, int $known, int $course_id, Group $group ): ?array {
		$zip = 'zip' === $source['kind'];
		try {
			$result = $zip
				? ProBridge::import_zip( (string) $source['path'], $rel, '', $c->run->id, $c->actor, $known )
				: ProBridge::import_folder( (string) $source['path'], $rel, '', $c->run->id, $c->actor, $known );
		} catch ( \Throwable $e ) {
			$this->finding( $c, $zip ? 'package_zip_failed' : 'package_import_failed', ImportObject::COURSE, $course_id, array( 'home' => $group->home ) );
			return null;
		}
		if ( 'refused' === $result['outcome'] || $result['package_id'] <= 0 ) {
			$this->finding(
				$c,
				$zip ? 'package_zip_refused' : 'package_refused',
				ImportObject::COURSE,
				$course_id,
				array( 'problems' => $result['problems'] )
			);
			return null;
		}
		return $result;
	}

	private static function unmap_fresh( array $carriers, int $first ): void {
		$ids  = Reader::ids( array_values( $carriers ) );
		$rows = Db::rows( 'SELECT post_id, object_id FROM %i WHERE object_type = %d AND post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY post_id FOR UPDATE', array_merge( array( Db::table( 'object_posts' ), ObjectType::UNIT->value ), $ids ) );
		$keep = 0;
		foreach ( $rows as $row ) {
			if ( (int) $row['post_id'] === $first ) {
				$keep = (int) $row['object_id'];
			}
		}
		foreach ( $rows as $row ) {
			$unit = (int) $row['object_id'];
			if ( $unit === $keep ) {
				continue;
			}
			Db::query( 'DELETE FROM %i WHERE post_id = %d', Db::table( 'object_posts' ), (int) $row['post_id'] );
			$left   = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE object_type = %d AND object_id = %d FOR UPDATE', Db::table( 'object_posts' ), ObjectType::UNIT->value, $unit );
			$placed = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE unit_id = %d FOR UPDATE', Db::table( 'items' ), $unit );
			if ( 0 === $left && 0 === $placed ) {
				Db::query( 'DELETE FROM %i WHERE object_type = %d AND object_id = %d', Db::table( 'category_objects' ), ObjectType::UNIT->value, $unit );
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'units' ), $unit );
			}
		}
		Services::unit_repo()->forget( array(), $ids );
	}

	private static function restore_item( int $item_id, ImportContext $c ): void {
		$row = Db::row( 'SELECT i.course_id, i.unit_id FROM %i i JOIN %i u ON u.id = i.unit_id WHERE i.id = %d', Db::table( 'items' ), Db::table( 'units' ), $item_id );
		if ( null !== $row ) {
			Services::curriculum()->add_units( (int) $row['course_id'], array( (int) $row['unit_id'] ), null, $c->actor );
		}
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::CARRIER,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = Reader::ids( array_map( static fn( $e ): int => $e->object_id, $entries ) );
						foreach ( $ids as $post_id ) {
							if ( get_post( $post_id ) instanceof \WP_Post ) {
								wp_delete_post( $post_id, true );
							}
						}
						if ( array() !== $ids && Schema::exists( Schema::ICL ) ) {
							Db::query( 'DELETE FROM %i WHERE element_type = %s AND element_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Schema::table( Schema::ICL ), Schema::element_type( PostTypes::LESSON ) ), $ids ) );
						}
						return $ids;
					},
					20
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::UNIT,
					$cur,
					$deadline,
					function ( array $entries ) use ( $c ): array {
						$ids = array();
						foreach ( $entries as $entry ) {
							if ( in_array( $entry->source_type, array( 'carrier_unit', 'pkg_lesson_unit' ), true ) ) {
								$ids[] = $entry->object_id;
							}
						}
						$left = array_sum( ProBridge::bindings_of( $ids ) );
						if ( $left > 0 ) {
							$this->finding( $c, 'pro_bindings_left', ImportObject::UNIT, 0, array( 'count' => $left ) );
						}
						LessonsStep::delete_units( $ids );
						return $ids;
					},
					50
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::ITEM,
					$cur,
					$deadline,
					static function ( array $entries ) use ( $c ): array {
						$ids = array();
						foreach ( $entries as $entry ) {
							if ( in_array( $entry->source_type, array( 'package_item', 'pkg_lesson' ), true ) ) {
								$ids[] = $entry->object_id;
							} elseif ( 'pkg_replaced' === $entry->source_type ) {
								self::restore_item( $entry->object_id, $c );
								$ids[] = $entry->object_id;
							}
						}
						return $ids;
					},
					500
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::SECTION,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = array();
						foreach ( $entries as $entry ) {
							if ( 'pkg_section' === $entry->source_type ) {
								$ids[] = $entry->object_id;
							}
						}
						$ids = Reader::ids( $ids );
						if ( array() !== $ids ) {
							Services::strings()->delete_objects( TextObject::SECTION, $ids );
							Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'sections' ) ), $ids ) );
						}
						return $ids;
					},
					200
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::PACKAGE,
					$cur,
					$deadline,
					function ( array $entries ) use ( $c ): array {
						$this->finding( $c, 'pro_packages_left', ImportObject::PACKAGE, 0, array( 'count' => count( $entries ) ) );
						return array_map( static fn( $e ): int => $e->object_id, $entries );
					},
					500
				),
			)
		);
	}
}
