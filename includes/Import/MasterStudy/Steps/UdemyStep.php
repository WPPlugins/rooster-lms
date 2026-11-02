<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\CourseInfo\CourseDetails;
use RoosterLMS\CourseInfo\CoursePointKind;
use RoosterLMS\CourseInfo\CourseTextKind;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\External\ExternalCourses;
use RoosterLMS\External\ExternalOrigin;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Group;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Media\MediaKind;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;

defined( 'ABSPATH' ) || exit;

final class UdemyStep extends BaseStep {

	public const KEYS = array( 'udemy_course_id', 'udemy_headline', 'udemy_objectives', 'udemy_objectives_summary', 'udemy_prerequisites', 'udemy_target_audiences', 'udemy_curriculum', 'udemy_avg_rating', 'udemy_num_reviews', 'udemy_rating_distribution', 'udemy_content_length_video', 'udemy_num_article_assets', 'udemy_num_additional_assets', 'udemy_has_certificate', 'udemy_caption_languages', 'udemy_visible_instructors', 'udemy_promo_asset', 'affiliate_course', 'affiliate_course_link', 'affiliate_course_text', 'affiliate_course_price', 'pricing_mode', 'price', 'sale_price', 'current_students', 'video_type', 'requirements', 'intended_audience' );

	private const POINTS = array(
		1 => array( 'udemy_objectives', 'udemy_objectives_summary', '' ),
		2 => array( 'udemy_prerequisites', '', 'requirements' ),
		3 => array( 'udemy_target_audiences', '', 'intended_audience' ),
	);

	private const LANGUAGE_NAMES = array(
		'arabic'     => 'ar',
		'bulgarian'  => 'bg',
		'chinese'    => 'zh',
		'czech'      => 'cs',
		'danish'     => 'da',
		'dutch'      => 'nl',
		'english'    => 'en',
		'finnish'    => 'fi',
		'french'     => 'fr',
		'german'     => 'de',
		'greek'      => 'el',
		'hebrew'     => 'he',
		'hindi'      => 'hi',
		'hungarian'  => 'hu',
		'indonesian' => 'id',
		'italian'    => 'it',
		'japanese'   => 'ja',
		'korean'     => 'ko',
		'norwegian'  => 'no',
		'polish'     => 'pl',
		'portuguese' => 'pt',
		'romanian'   => 'ro',
		'russian'    => 'ru',
		'spanish'    => 'es',
		'swedish'    => 'sv',
		'thai'       => 'th',
		'turkish'    => 'tr',
		'ukrainian'  => 'uk',
		'vietnamese' => 'vi',
	);

	private const SYMBOLS = array(
		'$' => 'USD',
		'€' => 'EUR',
		'£' => 'GBP',
		'¥' => 'JPY',
		'₹' => 'INR',
	);

	public function key(): string {
		return 'udemy';
	}

	public static function describe( Group $group, array $meta, string $currency, ?string $synced = null ): ?array {
		$m        = $meta[ $group->home ] ?? array();
		$udemy    = Reader::str( $m['udemy_course_id'] ?? '' );
		$raw_link = Reader::str( $m['affiliate_course_link'] ?? '' );
		$link     = ExternalCourses::url( $raw_link );
		$flagged  = Reader::flag( $m['affiliate_course'] ?? '' ) || 'affiliate' === Reader::str( $m['pricing_mode'] ?? '' );
		if ( '' === $udemy && ! $flagged ) {
			return null;
		}
		$item = array(
			'skip'      => '',
			'home_lang' => $group->home_lang(),
		);
		if ( '' === $link ) {
			$item['skip'] = '' === $udemy ? 'affiliate_without_link' : 'udemy_without_link';
			return $item;
		}
		$host   = strtolower( (string) wp_parse_url( $link, PHP_URL_HOST ) );
		$on_udm = 'udemy.com' === $host || str_ends_with( $host, '.udemy.com' );
		$fields = array(
			'provider'      => '' !== $udemy ? 'udemy' : 'other',
			'ref'           => mb_substr( $udemy, 0, 64 ),
			'url'           => $link,
			'affiliate_url' => '' !== $udemy && $on_udm ? null : $link,
			'button_label'  => self::plain( $m['affiliate_course_text'] ?? '', 100 ),
			'currency'      => $currency,
			'state'         => 'listed',
			'synced_at'     => $synced,
		);
		if ( '' !== $udemy ) {
			$fields['price_minor']      = self::minor( $m['price'] ?? '' );
			$fields['sale_price_minor'] = self::minor( $m['sale_price'] ?? '' );
			$fields['students']         = self::amount( $m['current_students'] ?? '' );
			$avg                        = is_scalar( $m['udemy_avg_rating'] ?? null ) && is_numeric( (string) $m['udemy_avg_rating'] ) ? (float) $m['udemy_avg_rating'] : null;
			$fields['rating_avg']       = null === $avg ? null : max( 0.0, min( 5.0, round( $avg, 2 ) ) );
			$fields['rating_count']     = self::amount( $m['udemy_num_reviews'] ?? '' );
			$fields['rating_dist']      = self::distribution( $m['udemy_rating_distribution'] ?? null );
			$fields['content_sec']      = self::amount( $m['udemy_content_length_video'] ?? '' );
			$fields['has_certificate']  = Reader::flag( $m['udemy_has_certificate'] ?? '' );
			$fields['caption_langs']    = self::languages( $m['udemy_caption_languages'] ?? null );
			$fields['instructors_label'] = self::instructors( $m['udemy_visible_instructors'] ?? null );
			list( $outline, $lectures, $quizzes ) = self::outline( $m['udemy_curriculum'] ?? null );
			$fields['outline']  = $outline;
			$fields['lectures'] = array() === $outline ? null : min( 65535, $lectures );
			$fields['quizzes']  = array() === $outline ? null : min( 65535, $quizzes );
		} else {
			$fields['price_minor'] = self::minor( $m['affiliate_course_price'] ?? '' );
		}
		$labels    = array();
		$subtitles = array();
		$points    = array();
		$own       = array();
		foreach ( self::POINTS as $kind => $keys ) {
			if ( '' !== $keys[2] && '' !== trim( wp_strip_all_tags( Reader::str( $m[ $keys[2] ] ?? '' ) ) ) ) {
				$own[] = $kind;
			}
		}
		foreach ( $group->members as $lang => $id ) {
			$lang = (string) $lang;
			$mm   = $meta[ $id ] ?? array();
			$text = self::plain( $mm['affiliate_course_text'] ?? '', 100 );
			if ( '' !== $text ) {
				$labels[ $lang ] = $text;
			}
			$sub = CourseDetails::subtitle( self::plain( $mm['udemy_headline'] ?? '', 255 ) );
			if ( '' !== $sub ) {
				$subtitles[ $lang ] = $sub;
			}
			foreach ( self::POINTS as $kind => $keys ) {
				if ( in_array( $kind, $own, true ) ) {
					continue;
				}
				$list = self::points( $mm[ $keys[0] ] ?? null );
				if ( array() === $list && '' !== $keys[1] ) {
					$list = self::points( $mm[ $keys[1] ] ?? null );
				}
				if ( array() !== $list ) {
					$points[ $kind ][ $lang ] = $list;
				}
			}
		}
		$item['fields']    = $fields;
		$item['labels']    = $labels;
		$item['subtitles'] = $subtitles;
		$item['points']    = $points;
		$item['own']       = $own;

		list( $item['promo'], $item['promo_note'] ) = '' !== $udemy && ! self::has_intro( $m['video_type'] ?? '' ) ? self::promo_url( $m['udemy_promo_asset'] ?? null ) : array( '', '' );
		return $item;
	}

	public static function outline( $value ): array {
		$list = is_array( $value ) && isset( $value['results'] ) && is_array( $value['results'] ) ? $value['results'] : ( is_array( $value ) && array_is_list( $value ) ? $value : array() );
		$out      = array();
		$section  = null;
		$lectures = 0;
		$quizzes  = 0;
		foreach ( $list as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$kind  = sanitize_key( Reader::str( $row['_class'] ?? '' ) );
			$title = self::plain( $row['title'] ?? '', 255 );
			if ( 'chapter' === $kind ) {
				if ( null !== $section ) {
					$out[] = $section;
				}
				$section = array(
					'section' => $title,
					'items'   => array(),
				);
				continue;
			}
			if ( '' === $title ) {
				continue;
			}
			$section          ??= array(
				'section' => '',
				'items'   => array(),
			);
			$section['items'][] = array(
				'title'        => $title,
				'kind'         => '' !== $kind ? $kind : 'lecture',
				'duration_sec' => self::duration( $row ),
			);
			$lectures += 'lecture' === $kind ? 1 : 0;
			$quizzes  += 'quiz' === $kind ? 1 : 0;
		}
		if ( null !== $section ) {
			$out[] = $section;
		}
		return array( ExternalCourses::clean_outline( $out ), $lectures, $quizzes );
	}

	public static function languages( $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : ( is_string( $value ) && '' !== trim( $value ) ? explode( ',', $value ) : array() ) as $name ) {
			$name = is_array( $name ) ? Reader::str( $name['locale'] ?? ( $name['title'] ?? '' ) ) : Reader::str( $name );
			$base = strtolower( trim( (string) preg_replace( '/\s*[\[(].*$/u', '', $name ) ) );
			$code = self::LANGUAGE_NAMES[ $base ] ?? Language::normalize( $name );
			if ( '' !== $code && ! in_array( $code, $out, true ) ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	public static function currency(): string {
		$woo = strtoupper( trim( (string) get_option( 'woocommerce_currency', '' ) ) );
		if ( 1 === preg_match( '/^[A-Z]{3}$/', $woo ) ) {
			return $woo;
		}
		$ms     = get_option( Schema::OPT_MS_SETTINGS, array() );
		$symbol = is_array( $ms ) ? trim( Reader::str( $ms['currency_symbol'] ?? '' ) ) : '';
		if ( 1 === preg_match( '/^[A-Za-z]{3}$/', $symbol ) ) {
			return strtoupper( $symbol );
		}
		return self::SYMBOLS[ $symbol ] ?? '';
	}

	public static function describe_many( array $groups ): array {
		$ids = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$meta     = Reader::post_meta( $ids, self::KEYS );
		$currency = self::currency();
		$homes    = array();
		foreach ( $groups as $group ) {
			$m = $meta[ $group->home ] ?? array();
			if ( isset( $m['udemy_course_id'] ) || isset( $m['affiliate_course'] ) || isset( $m['pricing_mode'] ) ) {
				$homes[] = $group->home;
			}
		}
		$modified = self::modified( $homes );
		$out      = array();
		foreach ( $groups as $group ) {
			$item = self::describe( $group, $meta, $currency, $modified[ $group->home ] ?? null );
			if ( null !== $item ) {
				$out[ $group->home ] = $item;
			}
		}
		return $out;
	}

	private static function modified( array $post_ids ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( Reader::ids( $post_ids ), Reader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT ID, post_modified_gmt FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $chunk ) ) as $row ) {
				$when = (string) $row['post_modified_gmt'];
				if ( '' !== $when && '0000-00-00 00:00:00' !== $when ) {
					$out[ (int) $row['ID'] ] = $when;
				}
			}
		}
		return $out;
	}

	private function with_learners( array $groups, array $courses ): array {
		$out     = array();
		$of_post = array();
		foreach ( $groups as $group ) {
			foreach ( $group->ids() as $id ) {
				$of_post[ $id ] = $group->home;
			}
		}
		if ( array() !== $of_post && $this->site->has( Schema::USER_COURSES ) ) {
			foreach ( array_chunk( array_keys( $of_post ), Reader::CHUNK ) as $chunk ) {
				foreach ( Db::col( 'SELECT DISTINCT course_id FROM %i WHERE course_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Schema::table( Schema::USER_COURSES ) ), $chunk ) ) as $post ) {
					$out[ $of_post[ (int) $post ] ?? 0 ] = true;
				}
			}
		}
		$by_course = array_flip( array_filter( $courses ) );
		if ( array() !== $by_course ) {
			foreach ( Db::col( 'SELECT DISTINCT course_id FROM %i WHERE revoked_at IS NULL AND course_id IN (' . implode( ',', array_fill( 0, count( $by_course ), '%d' ) ) . ')', array_merge( array( Db::table( 'grants' ) ), array_keys( $by_course ) ) ) as $course ) {
				$out[ $by_course[ (int) $course ] ?? 0 ] = true;
			}
		}
		unset( $out[0] );
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		unset( $c );
		$info    = self::describe_many( $this->site->courses() );
		$entries = $this->entries( 'udemy', array_map( static fn( int $home ): string => 'post:' . $home, array_keys( $info ) ) );
		$out     = array(
			'create'    => 0,
			'update'    => 0,
			'unchanged' => 0,
			'udemy'     => 0,
			'other'     => 0,
			'skipped'   => 0,
		);
		foreach ( $info as $home => $item ) {
			if ( '' !== $item['skip'] ) {
				++$out['skipped'];
				continue;
			}
			++$out[ 'udemy' === $item['fields']['provider'] ? 'udemy' : 'other' ];
			$entry = $entries[ 'post:' . $home ] ?? null;
			++$out[ null === $entry ? 'create' : ( self::checksum( $item ) === $entry->checksum ? 'unchanged' : 'update' ) ];
		}
		return new StepCount( count( $info ), $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$page = Site::page( $this->site->courses(), $after, min( $limit, 50 ) );
		if ( array() === $page ) {
			return null;
		}
		$info    = self::describe_many( $page );
		$homes   = array_keys( $info );
		$courses = array() === $homes ? array() : Site::objects_of( ObjectType::COURSE, $homes );
		$busy    = array() === $info ? array() : $this->with_learners( array_values( array_filter( $page, static fn( Group $g ): bool => isset( $info[ $g->home ] ) ) ), $courses );
		$entries = array() === $homes ? array() : $this->entries( 'udemy', array_map( static fn( int $home ): string => 'post:' . $home, $homes ) );
		$sum     = array();
		$last    = null;
		foreach ( $page as $group ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last = $group->home;
			if ( ! isset( $info[ $group->home ] ) ) {
				continue;
			}
			try {
				$outcome = $this->one( $c, $group, $info[ $group->home ], (int) ( $courses[ $group->home ] ?? 0 ), isset( $busy[ $group->home ] ), $entries[ 'post:' . $group->home ] ?? null );
			} catch ( DomainError $e ) {
				$this->finding( $c, 'external_refused', ImportObject::COURSE, (int) ( $courses[ $group->home ] ?? 0 ), array( 'reason' => is_string( $e->data['reason'] ?? null ) ? $e->data['reason'] : $e->error->value ) );
				$outcome = 'skipped';
			}
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function one( ImportContext $c, Group $group, array $item, int $course_id, bool $busy, ?LedgerEntry $entry ): string {
		$course = $course_id > 0 ? Services::course_repo()->get( $course_id ) : null;
		if ( null === $course ) {
			return 'skipped';
		}
		if ( '' !== $item['skip'] ) {
			$this->finding( $c, $item['skip'], ImportObject::COURSE, $course_id );
			return 'skipped';
		}
		$entry    = null !== $entry && $entry->object_id !== $course_id ? null : $entry;
		$external = Services::external_courses()->get( $course_id );
		if ( null === $external && ( $busy || null !== $entry ) ) {
			$this->finding( $c, $busy ? 'external_has_learners' : 'external_removed', ImportObject::COURSE, $course_id );
			return 'skipped';
		}
		$sum  = self::checksum( $item );
		$prev = null === $entry || ! is_array( $entry->prev ) ? array() : $entry->prev;
		if ( null !== $entry && $entry->checksum === $sum && null !== $external && EnrolPolicy::EXTERNAL === $course->enrol_policy && $this->alive( $course_id, $prev ) ) {
			return 'unchanged';
		}
		$home    = (string) $item['home_lang'];
		$details = Services::course_details();
		$strings = Services::strings();
		$fields  = $item['fields'];
		$labels  = (array) $item['labels'];
		$fields['button_label'] = (string) ( $labels[ $home ] ?? ( array() === $labels ? '' : reset( $labels ) ) );
		Services::external_courses()->import( $course_id, $fields, ExternalOrigin::MASTERSTUDY );
		if ( '' !== $fields['button_label'] ) {
			foreach ( $labels as $lang => $text ) {
				if ( (string) $lang !== $home && '' !== (string) $lang ) {
					$strings->import_translation( TextObject::COURSE, $course_id, $fields['button_label'], (string) $lang, (string) $text, true, ExternalCourses::BUTTON_FIELD );
				}
			}
		}
		$subs     = (array) $item['subtitles'];
		$subtitle = (string) ( $subs[ $home ] ?? ( array() === $subs ? '' : reset( $subs ) ) );
		if ( '' !== $subtitle || ! empty( $prev['subtitle'] ) ) {
			$details->write_text( $course_id, CourseTextKind::SUBTITLE, $subtitle );
			if ( '' === $subtitle ) {
				$strings->unregister_fields( TextObject::COURSE, $course_id, array( CourseTextKind::SUBTITLE->field() ) );
			} else {
				$strings->register( TextObject::COURSE, $course_id, $subtitle, CourseTextKind::SUBTITLE->field() );
				foreach ( $subs as $lang => $text ) {
					if ( (string) $lang !== $home && '' !== (string) $lang ) {
						$strings->import_translation( TextObject::COURSE, $course_id, $subtitle, (string) $lang, (string) $text, true, CourseTextKind::SUBTITLE->field() );
					}
				}
			}
		}
		$kinds = array_map( 'intval', array_keys( (array) $item['points'] ) );
		$own   = array_map( 'intval', (array) ( $item['own'] ?? array() ) );
		$have  = $details->points( $course_id );
		foreach ( array_map( 'intval', (array) ( $prev['kinds'] ?? array() ) ) as $kind ) {
			$case = CoursePointKind::tryFrom( $kind );
			if ( null !== $case && ! in_array( $kind, $kinds, true ) && ! in_array( $kind, $own, true ) && self::mine( $have[ $kind ] ?? array(), (string) ( $prev['points'][ $kind ] ?? '' ) ) ) {
				$details->write_points( $course_id, $case, array() );
			}
		}
		foreach ( $kinds as $kind ) {
			$case = CoursePointKind::from( $kind );
			$all  = (array) ( $item['points'][ $kind ] ?? array() );
			$list = array_values( (array) ( $all[ $home ] ?? ( array() === $all ? array() : reset( $all ) ) ) );
			$ids  = $details->write_points( $course_id, $case, $list );
			foreach ( $ids as $i => $id ) {
				$strings->register( TextObject::COURSE_POINT, $id, $list[ $i ], 'text' );
			}
			foreach ( $all as $lang => $other ) {
				if ( (string) $lang === $home || '' === (string) $lang ) {
					continue;
				}
				if ( count( (array) $other ) !== count( $ids ) ) {
					$this->finding(
						$c,
						'points_count_differs',
						ImportObject::COURSE,
						$course_id,
						array(
							'lang' => (string) $lang,
							'kind' => $kind,
						)
					);
					continue;
				}
				foreach ( array_values( (array) $other ) as $i => $text ) {
					$strings->import_translation( TextObject::COURSE_POINT, $ids[ $i ], $list[ $i ], (string) $lang, (string) $text, true, 'text' );
				}
			}
		}
		$media = $this->promo( $c, $group, $course_id, $item, (int) ( $prev['media'] ?? 0 ) );
		$after = $details->points( $course_id );
		sort( $kinds );
		$wrote = array();
		foreach ( $kinds as $kind ) {
			$wrote[ $kind ] = self::points_sum( $after[ $kind ] ?? array() );
		}
		$now = array(
			'enrol_policy' => null === $entry ? $course->enrol_policy->value : (int) ( $prev['enrol_policy'] ?? EnrolPolicy::GRANTED->value ),
			'kinds'        => $kinds,
			'points'       => $wrote,
			'subtitle'     => '' !== $subtitle || ! empty( $prev['subtitle'] ),
			'media'        => $media,
		);
		$key = 'post:' . $group->home;
		$c->ledger->put( 'udemy', $key, ImportObject::EXTERNAL_COURSE, $course_id, $sum, LedgerMode::COPIED, $now, $c->run->id );
		if ( null !== $entry && $now !== $prev ) {
			$c->ledger->refresh_prev( 'udemy', $key, $now, $entry->run_id );
		}
		return null === $entry ? 'created' : 'updated';
	}

	private function alive( int $course_id, array $prev ): bool {
		$points = Services::course_details()->points( $course_id );
		foreach ( (array) ( $prev['kinds'] ?? array() ) as $kind ) {
			if ( empty( $points[ (int) $kind ] ) ) {
				return false;
			}
		}
		return true;
	}

	private static function points_sum( array $points ): string {
		return sha1( (string) wp_json_encode( array_column( $points, 'text' ) ) );
	}

	private static function mine( array $points, string $sum ): bool {
		return '' !== $sum && array() !== $points && self::points_sum( $points ) === $sum;
	}

	private function promo( ImportContext $c, Group $group, int $course_id, array $item, int $mine ): int {
		if ( '' !== $item['promo_note'] ) {
			$this->finding( $c, (string) $item['promo_note'], ImportObject::COURSE, $course_id );
		}
		$existing = Services::media_repo()->for_owner( MediaOwner::COURSE, $course_id, MediaRole::INTRO );
		if ( null !== $existing && $existing->id !== $mine ) {
			return 0;
		}
		if ( '' === $item['promo'] ) {
			if ( null !== $existing ) {
				self::delete_media( $existing->id );
			}
			return 0;
		}
		$author = max( 0, (int) get_post_field( 'post_author', $group->home, 'raw' ) );
		try {
			$media = Services::media()->set(
				MediaOwner::COURSE,
				$course_id,
				MediaRole::INTRO,
				array(
					'kind'   => MediaKind::VIDEO,
					'source' => 'external',
					'url'    => (string) $item['promo'],
				),
				$c->actor,
				$author
			);
			return $media->id;
		} catch ( DomainError $e ) {
			$this->finding( $c, 'promo_refused', ImportObject::COURSE, $course_id, array( 'reason' => is_string( $e->data['reason'] ?? null ) ? $e->data['reason'] : $e->error->value ) );
			return 0;
		}
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk(
			$c,
			ImportObject::EXTERNAL_COURSE,
			$cursor,
			$deadline,
			static function ( array $entries ): array {
				$done = array();
				foreach ( $entries as $entry ) {
					if ( 'udemy' !== $entry->source_type ) {
						continue;
					}
					$course_id = $entry->object_id;
					$done[]    = $course_id;
					$prev      = is_array( $entry->prev ) ? $entry->prev : array();
					if ( null === Services::course_repo()->get( $course_id ) ) {
						continue;
					}
					Services::external_courses()->unimport( $course_id, EnrolPolicy::tryFrom( (int) ( $prev['enrol_policy'] ?? 0 ) ) ?? EnrolPolicy::GRANTED );
					$have = Services::course_details()->points( $course_id );
					foreach ( (array) ( $prev['kinds'] ?? array() ) as $kind ) {
						$case = CoursePointKind::tryFrom( (int) $kind );
						if ( null !== $case && self::mine( $have[ (int) $kind ] ?? array(), (string) ( $prev['points'][ (int) $kind ] ?? '' ) ) ) {
							Services::course_details()->write_points( $course_id, $case, array() );
						}
					}
					if ( ! empty( $prev['subtitle'] ) ) {
						Services::course_details()->write_text( $course_id, CourseTextKind::SUBTITLE, '' );
						Services::strings()->unregister_fields( TextObject::COURSE, $course_id, array( CourseTextKind::SUBTITLE->field() ) );
					}
					$media    = (int) ( $prev['media'] ?? 0 );
					$existing = Services::media_repo()->for_owner( MediaOwner::COURSE, $course_id, MediaRole::INTRO );
					if ( $media > 0 && null !== $existing && $existing->id === $media ) {
						self::delete_media( $media );
					}
				}
				return $done;
			}
		);
	}

	private static function delete_media( int $id ): void {
		Transaction::run(
			static function () use ( $id ): void {
			foreach ( array( 'media_progress', 'media_tracks' ) as $table ) {
					Db::query( 'DELETE FROM %i WHERE media_id = %d', Db::table( $table ), $id );
				}
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'media' ), $id );
			}
		);
		Services::media_repo()->forget();
	}

	private static function plain( $value, int $max ): string {
		$text = html_entity_decode( wp_strip_all_tags( GreekEntities::decode( wp_unslash( Reader::str( $value ) ) ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', $text ) ), 0, $max );
	}

	private static function points( $value ): array {
		if ( is_array( $value ) ) {
			return CourseDetails::clean_points( array_map( static fn( $v ): string => self::plain( is_array( $v ) ? ( $v['title'] ?? '' ) : $v, 500 ), array_values( $value ) ) );
		}
		return CourseContentStep::split( CourseContentStep::html( $value ) );
	}

	private static function minor( $value ): ?int {
		$text = (string) preg_replace( '/[^0-9.]/', '', Reader::str( $value ) );
		return '' === $text || ! is_numeric( $text ) ? null : (int) round( (float) $text * 100 );
	}

	private static function amount( $value ): ?int {
		return is_scalar( $value ) && is_numeric( (string) $value ) ? max( 0, (int) $value ) : null;
	}

	private static function distribution( $value ): array {
		$dist = array_fill( 1, 5, 0 );
		foreach ( is_array( $value ) ? $value : array() as $key => $row ) {
			$rating = is_array( $row ) ? (int) ( $row['rating'] ?? 0 ) : (int) $key;
			$count  = is_array( $row ) ? (int) ( $row['count'] ?? 0 ) : (int) $row;
			if ( isset( $dist[ $rating ] ) ) {
				$dist[ $rating ] += max( 0, $count );
			}
		}
		return 0 === array_sum( $dist ) ? array() : array_values( $dist );
	}

	private static function instructors( $value ): string {
		$names = array();
		foreach ( is_array( $value ) ? $value : array() as $row ) {
			$name = is_array( $row ) ? ( $row['display_name'] ?? ( $row['title'] ?? ( $row['name'] ?? '' ) ) ) : $row;
			$name = self::plain( $name, 100 );
			if ( '' !== $name && ! in_array( $name, $names, true ) ) {
				$names[] = $name;
			}
		}
		return mb_substr( implode( ', ', $names ), 0, 255 );
	}

	private static function duration( array $row ): int {
		$asset = is_array( $row['asset'] ?? null ) ? $row['asset'] : array();
		foreach ( array( 'time_estimation', 'length' ) as $key ) {
			if ( isset( $asset[ $key ] ) && is_numeric( $asset[ $key ] ) ) {
				return max( 0, (int) $asset[ $key ] );
			}
		}
		$summary = Reader::str( $row['content_summary'] ?? ( $asset['content_summary'] ?? '' ) );
		if ( 1 === preg_match( '/^(?:(\d+):)?(\d{1,2}):(\d{2})$/', $summary, $m ) ) {
			return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3];
		}
		return 0;
	}

	private static function promo_url( $value ): array {
		if ( ! is_array( $value ) ) {
			$url = ExternalCourses::url( Reader::str( $value ) );
			return '' === $url ? array( '', '' ) : ( self::signed( $url ) ? array( '', 'promo_expiring' ) : array( $url, '' ) );
		}
		$candidates = array();
		foreach ( array( 'download_urls', 'stream_urls' ) as $group ) {
			$files = $value[ $group ]['Video'] ?? array();
			if ( is_array( $files ) ) {
				usort( $files, static fn( $a, $b ): int => (int) ( is_array( $b ) ? ( $b['label'] ?? 0 ) : 0 ) <=> (int) ( is_array( $a ) ? ( $a['label'] ?? 0 ) : 0 ) );
				foreach ( $files as $file ) {
					$candidates[] = is_array( $file ) ? Reader::str( $file['file'] ?? '' ) : '';
				}
			}
		}
		$candidates[] = Reader::str( $value['url'] ?? '' );
		$signed       = false;
		foreach ( $candidates as $candidate ) {
			$url = ExternalCourses::url( $candidate );
			if ( '' === $url ) {
				continue;
			}
			if ( self::signed( $url ) ) {
				$signed = true;
				continue;
			}
			return array( $url, '' );
		}
		return array( '', $signed ? 'promo_expiring' : '' );
	}

	private static function signed( string $url ): bool {
		return 1 === preg_match( '/[?&](Expires|Signature|token|Key-Pair-Id|X-Amz-Signature)=/i', $url );
	}

	private static function has_intro( $type ): bool {
		$type = Reader::str( $type );
		return '' !== $type && 'none' !== $type;
	}
}
