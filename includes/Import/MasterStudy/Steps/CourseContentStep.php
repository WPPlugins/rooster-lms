<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Content\AttachmentAccess;
use RoosterLMS\Core\Settings;
use RoosterLMS\CourseInfo\ComingSoonFlag;
use RoosterLMS\CourseInfo\CourseDetails;
use RoosterLMS\CourseInfo\CoursePointKind;
use RoosterLMS\CourseInfo\CourseTextKind;
use RoosterLMS\CourseInfo\FileAccess;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Group;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class CourseContentStep extends BaseStep {

	public const TEXTS = array(
		'basic_info'          => CourseTextKind::ABOUT,
		'announcement'        => CourseTextKind::NOTICE,
		'coming_soon_message' => CourseTextKind::COMING_SOON,
		'certificate_info'    => CourseTextKind::CERTIFICATE_INFO,
		'access_devices'      => CourseTextKind::ACCESS_DEVICES,
	);

	public const POINTS = array(
		'requirements'      => CoursePointKind::REQUIREMENT,
		'intended_audience' => CoursePointKind::AUDIENCE,
	);

	public const COMING_SOON = array( 'coming_soon_status', 'coming_soon_date', 'coming_soon_time', 'coming_soon_show_course_price', 'coming_soon_show_course_details', 'coming_soon_preordering', 'coming_soon_email_notification' );

	public const SETTINGS = array(
		'course_premoderation' => array( 1, 'course_premoderation' ),
		'guest_preview'        => array( 2, 'shareware_guest_trial' ),
	);

	public function key(): string {
		return 'course_content';
	}

	public static function keys(): array {
		return array_merge( array_keys( self::TEXTS ), array_keys( self::POINTS ), array( 'course_files' ), self::COMING_SOON );
	}

	public static function describe( Group $group, array $meta, string $zone ): array {
		$texts  = array();
		$points = array();
		foreach ( $group->members as $lang => $id ) {
			foreach ( self::TEXTS as $key => $kind ) {
				$html = self::html( $meta[ $id ][ $key ] ?? '' );
				if ( '' !== $html ) {
					$texts[ $kind->value ][ (string) $lang ] = $html;
				}
			}
			foreach ( self::POINTS as $key => $kind ) {
				$list = self::split( self::html( $meta[ $id ][ $key ] ?? '' ) );
				if ( array() !== $list ) {
					$points[ $kind->value ][ (string) $lang ] = $list;
				}
			}
		}
		$home  = $meta[ $group->home ] ?? array();
		$files = array();
		$raw   = $home['course_files'] ?? '';
		$list  = is_array( $raw ) ? $raw : json_decode( Reader::str( $raw ), true );
		if ( ! is_array( $list ) ) {
			$list = preg_split( '/[\s,]+/', Reader::str( $raw ) );
		}
		foreach ( (array) $list as $value ) {
			$file = Reader::int( is_array( $value ) ? ( $value['id'] ?? 0 ) : $value );
			if ( $file > 0 && ! in_array( $file, $files, true ) ) {
				$files[] = $file;
			}
		}
		$flags  = 0;
		$launch = null;
		if ( Reader::flag( $home['coming_soon_status'] ?? '' ) ) {
			$flags  = ComingSoonFlag::ON->value;
			$flags |= Reader::flag( $home['coming_soon_show_course_price'] ?? '' ) ? ComingSoonFlag::SHOW_PRICE->value : 0;
			$flags |= Reader::flag( $home['coming_soon_show_course_details'] ?? '' ) ? ComingSoonFlag::SHOW_DETAILS->value : 0;
			$flags |= Reader::flag( $home['coming_soon_preordering'] ?? '' ) ? ComingSoonFlag::PRE_ORDER->value : 0;
			$flags |= Reader::flag( $home['coming_soon_email_notification'] ?? '' ) ? ComingSoonFlag::NOTIFY->value : 0;
			$launch = self::launch( $home['coming_soon_date'] ?? '', Reader::str( $home['coming_soon_time'] ?? '' ), $zone );
			$flags |= null !== $launch ? ComingSoonFlag::COUNTDOWN->value : 0;
		}
		return array(
			'home_lang' => (string) $group->home_lang(),
			'texts'     => $texts,
			'points'    => $points,
			'files'     => $files,
			'flags'     => $flags,
			'launch'    => $launch,
		);
	}

	public static function html( $value ): string {
		$text = is_scalar( $value ) ? (string) $value : '';
		return mb_substr( trim( wp_kses_post( GreekEntities::decode( wp_unslash( $text ) ) ) ), 0, CourseDetails::TEXT_MAX );
	}

	public static function split( string $html ): array {
		if ( '' === trim( $html ) ) {
			return array();
		}
		if ( 1 <= preg_match_all( '#<li\b[^>]*>(.*?)</li>#is', $html, $m ) ) {
			$parts = $m[1];
		} else {
			$parts = preg_split( '#<br\s*/?>|</p>|<p\b[^>]*>#i', $html );
		}
		$out = array();
		foreach ( (array) $parts as $part ) {
			$text = trim( html_entity_decode( wp_strip_all_tags( (string) $part ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
			if ( '' !== $text ) {
				$out[] = $text;
			}
		}
		return CourseDetails::clean_points( $out );
	}

	public static function launch( $date, string $time, string $zone ): ?string {
		$ms = Reader::int( $date );
		if ( $ms <= 0 ) {
			return null;
		}
		$day  = gmdate( 'Y-m-d', intdiv( $ms, 1000 ) );
		$time = 1 === preg_match( '/^(\d{1,2}):(\d{2})/', $time, $hm ) ? sprintf( '%02d:%02d', min( 23, (int) $hm[1] ), min( 59, (int) $hm[2] ) ) : '00:00';
		try {
			$local = new \DateTimeImmutable( $day . ' ' . $time . ':00', new \DateTimeZone( '' !== $zone ? $zone : 'UTC' ) );
		} catch ( \Exception $e ) {
			unset( $e );
			return null;
		}
		return $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	private static function describe_many( array $groups ): array {
		$ids = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$meta = Reader::post_meta( $ids, self::keys() );
		$zone = wp_timezone_string();
		$out  = array();
		foreach ( $groups as $group ) {
			$out[ $group->home ] = self::describe( $group, $meta, $zone );
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		$groups  = $this->site->courses();
		$info    = self::describe_many( $groups );
		$entries = $this->entries( 'course_content', array_map( static fn( Group $g ): string => (string) $g->home, $groups ) );
		$out     = array(
			'create'      => 0,
			'update'      => 0,
			'unchanged'   => 0,
			'texts'       => 0,
			'points'      => 0,
			'files'       => 0,
			'coming_soon' => 0,
		);
		$total   = 0;
		foreach ( $groups as $group ) {
			$item = $info[ $group->home ];
			if ( ! self::has_content( $item ) ) {
				continue;
			}
			++$total;
			$out['texts']       += count( $item['texts'] );
			$out['points']      += count( $item['points'] );
			$out['files']       += count( $item['files'] );
			$out['coming_soon'] += 0 !== $item['flags'] ? 1 : 0;
			$entry               = $entries[ (string) $group->home ] ?? null;
			++$out[ null === $entry ? 'create' : ( self::checksum( $item ) === $entry->checksum ? 'unchanged' : 'update' ) ];
		}
		return new StepCount( $total, $out );
	}

	private static function has_content( array $item ): bool {
		return array() !== $item['texts'] || array() !== $item['points'] || array() !== $item['files'] || 0 !== $item['flags'];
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
		$key    = (string) $group->home;
		$entry  = $this->entry( 'course_content', $key );
		$course = $this->entry( 'course_group', $key );
		if ( null === $course || null === Services::course_repo()->get( $course->object_id ) ) {
			return 'skipped';
		}
		$course_id = $course->object_id;
		$sum       = self::checksum( $item );
		if ( ! self::has_content( $item ) && null === $entry ) {
			return 'unchanged';
		}
		if ( null !== $entry && $entry->checksum === $sum ) {
			return 'unchanged';
		}
		$home    = (string) $item['home_lang'];
		$details = Services::course_details();
		$old     = Services::course_repo()->get( $course_id );
		$prev    = null === $entry ? array(
			'flags'  => $old->coming_soon_flags,
			'launch' => $old->available_from,
		) : null;
		$stored = array();
		foreach ( self::TEXTS as $kind ) {
			$all                    = (array) ( $item['texts'][ $kind->value ] ?? array() );
			$stored[ $kind->value ] = (string) ( $all[ $home ] ?? ( array() === $all ? '' : reset( $all ) ) );
			$details->write_text( $course_id, $kind, $stored[ $kind->value ] );
		}
		$point_ids = array();
		foreach ( self::POINTS as $kind ) {
			$all                       = (array) ( $item['points'][ $kind->value ] ?? array() );
			$list                      = array_values( (array) ( $all[ $home ] ?? ( array() === $all ? array() : reset( $all ) ) ) );
			$point_ids[ $kind->value ] = array( $list, $details->write_points( $course_id, $kind, $list ) );
		}
		Transaction::run(
			static function () use ( $course_id, $item ): void {
			if ( null === $item['launch'] ) {
					Db::query( 'UPDATE %i SET coming_soon_flags = %d WHERE id = %d', Db::table( 'courses' ), (int) $item['flags'], $course_id );
				} else {
					Db::query( 'UPDATE %i SET coming_soon_flags = %d, available_from = %s WHERE id = %d', Db::table( 'courses' ), (int) $item['flags'], (string) $item['launch'], $course_id );
				}
			}
		);
		Services::course_repo()->forget( array( $course_id ) );
		Services::gate()->forget();
		$this->files( $c, $group, $course_id, (array) $item['files'] );
		$this->translations( $c, $course_id, $item, $stored, $point_ids );
		$c->ledger->put( 'course_content', $key, ImportObject::COURSE_TEXT, $course_id, $sum, LedgerMode::COPIED, $prev, $c->run->id );
		return null === $entry ? 'created' : 'updated';
	}

	private function files( ImportContext $c, Group $group, int $course_id, array $files ): void {
		$keys    = array_map( static fn( int $a ): string => $group->home . ':' . $a, $files );
		$entries = $this->entries( 'course_file', $keys );
		foreach ( $files as $attachment ) {
			$key   = $group->home . ':' . $attachment;
			$entry = $entries[ $key ] ?? null;
			if ( null !== $entry && null !== Services::course_files()->get( $entry->object_id ) ) {
				continue;
			}
			if ( 'attachment' !== get_post_type( $attachment ) ) {
				$this->finding( $c, 'course_file_missing', ImportObject::COURSE, $course_id, array( 'attachment' => $attachment ) );
				continue;
			}
			$author = (int) get_post_field( 'post_author', $group->home, 'raw' );
			if ( ! AttachmentAccess::can_use( max( 0, $author ), $attachment ) ) {
				$this->finding( $c, 'course_file_refused', ImportObject::COURSE, $course_id, array( 'attachment' => $attachment ) );
				continue;
			}
			$title = mb_substr( trim( GreekEntities::decode( (string) get_post_field( 'post_title', $attachment, 'raw' ) ) ), 0, 190 );
			$title = '' !== $title ? $title : wp_basename( (string) get_attached_file( $attachment ) );
			$title = '' !== $title ? $title : (string) $attachment;
			$id    = Services::course_files()->insert( $course_id, $attachment, '', $title, FileAccess::ENROLLED, 0 );
			Services::strings()->register( TextObject::COURSE_FILE, $id, $title, 'title' );
			$c->ledger->put( 'course_file', $key, ImportObject::COURSE_FILE, $id, self::checksum( $attachment ), LedgerMode::COPIED, null, $c->run->id );
		}
	}

	private function translations( ImportContext $c, int $course_id, array $item, array $stored, array $points ): void {
		$home    = (string) $item['home_lang'];
		$strings = Services::strings();
		foreach ( self::TEXTS as $kind ) {
			$base = $stored[ $kind->value ];
			if ( '' === $base ) {
				continue;
			}
			$strings->register( TextObject::COURSE, $course_id, $base, $kind->field() );
			foreach ( (array) ( $item['texts'][ $kind->value ] ?? array() ) as $lang => $html ) {
				if ( (string) $lang !== $home && '' !== (string) $lang ) {
					$strings->import_translation( TextObject::COURSE, $course_id, $base, (string) $lang, (string) $html, true, $kind->field() );
				}
			}
		}
		foreach ( self::POINTS as $kind ) {
			list( $texts, $ids ) = $points[ $kind->value ];
			foreach ( $ids as $i => $id ) {
				$strings->register( TextObject::COURSE_POINT, $id, $texts[ $i ], 'text' );
			}
			foreach ( (array) ( $item['points'][ $kind->value ] ?? array() ) as $lang => $list ) {
				if ( (string) $lang === $home || '' === (string) $lang ) {
					continue;
				}
				if ( count( (array) $list ) !== count( $ids ) ) {
					$this->finding(
						$c,
						'points_count_differs',
						ImportObject::COURSE,
						$course_id,
						array(
							'lang' => (string) $lang,
							'kind' => $kind->value,
						)
					);
					continue;
				}
				foreach ( array_values( (array) $list ) as $i => $text ) {
					$strings->import_translation( TextObject::COURSE_POINT, $ids[ $i ], $texts[ $i ], (string) $lang, (string) $text, true, 'text' );
				}
			}
		}
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		unset( $cursor, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		$values = self::settings();
		if ( array() === $values ) {
			return null;
		}
		$all = Settings::all();
		$new = array();
		foreach ( $values as $ours => $value ) {
			$entry = $this->entry( 'setting_c', $ours );
			$c->ledger->put( 'setting_c', $ours, ImportObject::C_SETTING, self::SETTINGS[ $ours ][0], self::checksum( $value ), LedgerMode::ADOPTED, null === $entry ? array( 'value' => $all[ $ours ] ?? null ) : null, $c->run->id );
			$new[ $ours ] = $value;
		}
		Settings::update( $new );
		return null;
	}

	public static function settings(): array {
		$ms    = get_option( Schema::OPT_MS_SETTINGS, array() );
		$ms    = is_array( $ms ) ? $ms : array();
		$share = get_option( 'stm_lms_shareware_settings', array() );
		$share = is_array( $share ) ? $share : array();
		$out   = array();
		foreach ( self::SETTINGS as $ours => $def ) {
			$value = $ms[ $def[1] ] ?? null;
			if ( ( null === $value || '' === $value ) && 'shareware_guest_trial' === $def[1] ) {
				$value = $share[ $def[1] ] ?? null;
			}
			if ( null !== $value && '' !== $value ) {
				$out[ $ours ] = is_bool( $value ) ? $value : Reader::flag( $value );
			}
		}
		return $out;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::C_SETTING,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$back = array();
						foreach ( $entries as $entry ) {
							if ( is_array( $entry->prev ) && array_key_exists( 'value', $entry->prev ) && null !== $entry->prev['value'] ) {
								$back[ $entry->source_key ] = (bool) $entry->prev['value'];
							}
						}
						if ( array() !== $back ) {
							Settings::update( $back );
						}
						return array_map( static fn( $e ): int => $e->object_id, $entries );
					}
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::COURSE_FILE,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = array_map( static fn( $e ): int => $e->object_id, $entries );
						Services::course_files()->delete_rows( $ids );
						return $ids;
					},
					100
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::COURSE_TEXT,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						return (array) Transaction::run(
							static function () use ( $entries ): array {
						$done = array();
								foreach ( $entries as $entry ) {
									$course_id = $entry->object_id;
									$done[]    = $course_id;
									$points    = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE course_id = %d', Db::table( 'course_points' ), $course_id ) );
									Db::query( 'DELETE FROM %i WHERE course_id = %d', Db::table( 'course_points' ), $course_id );
									Db::query( 'DELETE FROM %i WHERE course_id = %d', Db::table( 'course_texts' ), $course_id );
									Services::strings()->delete_objects( TextObject::COURSE_POINT, $points );
									Services::strings()->unregister_fields( TextObject::COURSE, $course_id, array_map( static fn( CourseTextKind $k ): string => $k->field(), CourseTextKind::cases() ) );
									if ( is_array( $entry->prev ) ) {
										$launch = $entry->prev['launch'] ?? null;
										if ( null === $launch ) {
											Db::query( 'UPDATE %i SET coming_soon_flags = %d, available_from = NULL WHERE id = %d', Db::table( 'courses' ), (int) ( $entry->prev['flags'] ?? 0 ), $course_id );
										} else {
											Db::query( 'UPDATE %i SET coming_soon_flags = %d, available_from = %s WHERE id = %d', Db::table( 'courses' ), (int) ( $entry->prev['flags'] ?? 0 ), (string) $launch, $course_id );
										}
									}
								}
								return $done;
							}
						);
					}
				),
			)
		);
	}
}
