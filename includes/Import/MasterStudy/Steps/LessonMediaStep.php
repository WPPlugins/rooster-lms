<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Content\AttachmentAccess;
use RoosterLMS\Content\LessonKind;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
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
use RoosterLMS\Materials\MaterialRelease;
use RoosterLMS\Media\DurationParser;
use RoosterLMS\Media\MediaKind;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;
use RoosterLMS\Media\MediaSettings;
use RoosterLMS\Media\TrackKind;

defined( 'ABSPATH' ) || exit;

final class LessonMediaStep extends BaseStep {

	public const LESSON_META = array( 'type', 'duration', 'lesson_excerpt', 'preview', 'lesson_files', 'video_type', 'audio_type', 'lesson_youtube_url', 'lesson_vimeo_url', 'lesson_ext_link_url', 'lesson_embed_ctx', 'lesson_shortcode', 'lesson_video', 'file', 'lesson_video_poster', 'lesson_video_width', 'presto_player_idx', 'vdocipher_id', 'video_required_progress', 'audio_required_progress', 'video_captions_ids', 'pdf_file_ids', 'pdf_read_all', '_wpb_vc_js_status' );

	public const COURSE_META = array( 'video_type', 'youtube_url', 'vimeo_url', 'external_url', 'embed_ctx', 'shortcode', 'video', 'file', 'video_poster', 'video_width', 'presto_player_idx', 'vdocipher_id', 'video_required_progress' );

	public const SETTINGS_OBJECT = PHP_INT_MAX;

	public const LIVE_TYPES = array( 'stream', 'zoom_conference' );

	private const KINDS = array(
		'text'  => 1,
		'video' => 2,
		'audio' => 3,
		'pdf'   => 4,
	);

	public function key(): string {
		return 'lesson_media';
	}

	public function count( ImportContext $c ): StepCount {
		unset( $c );
		$groups  = $this->site->lessons();
		$homes   = array_map( static fn( Group $g ): int => $g->home, $groups );
		$entries = $this->entries( 'lesson', $homes );
		$out     = array(
			'create'        => 0,
			'unchanged'     => 0,
			'text'          => 0,
			'video'         => 0,
			'audio'         => 0,
			'pdf'           => 0,
			'live'          => 0,
			'empty_type'    => 0,
			'unknown_type'  => 0,
			'durations'     => 0,
			'unparsed'      => 0,
			'excerpts'      => 0,
			'previews'      => 0,
			'files'         => 0,
			'wpbakery'      => 0,
			'course_intros' => 0,
		);
		$meta    = Reader::post_meta( $homes, self::LESSON_META );
		foreach ( $groups as $group ) {
			++$out[ isset( $entries[ (string) $group->home ] ) ? 'unchanged' : 'create' ];
			$m    = $meta[ $group->home ] ?? array();
			$type = Reader::str( $m['type'] ?? '' );
			if ( '' === $type ) {
				++$out['empty_type'];
			} elseif ( in_array( $type, self::LIVE_TYPES, true ) ) {
				++$out['live'];
			} elseif ( isset( self::KINDS[ $type ] ) ) {
				++$out[ $type ];
			} else {
				++$out['unknown_type'];
			}
			$duration = Reader::str( $m['duration'] ?? '' );
			if ( '' !== $duration ) {
				++$out['durations'];
				if ( null === DurationParser::parse( $duration ) ) {
					++$out['unparsed'];
				}
			}
			$out['previews'] += Reader::flag( $m['preview'] ?? '' ) ? 1 : 0;
			$out['files']    += array() !== self::material_ids( $m ) ? 1 : 0;
			$out['wpbakery'] += '' !== Reader::str( $m['_wpb_vc_js_status'] ?? '' ) ? 1 : 0;
		}
		$members = array();
		foreach ( $groups as $group ) {
			$members = array_merge( $members, $group->ids() );
		}
		foreach ( Reader::post_meta( $members, array( 'lesson_excerpt' ) ) as $row ) {
			$out['excerpts'] += '' !== Reader::str( $row['lesson_excerpt'] ?? '' ) ? 1 : 0;
		}
		$courses = $this->site->courses();
		foreach ( Reader::post_meta( array_map( static fn( Group $g ): int => $g->home, $courses ), array( 'video_type' ) ) as $row ) {
			$out['course_intros'] += self::has_video( $row['video_type'] ?? '' ) ? 1 : 0;
		}
		return new StepCount( count( $groups ), $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$page = Site::page( $this->site->lessons(), $after, min( $limit, 50 ) );
		if ( array() === $page ) {
			return null;
		}
		$homes   = array_map( static fn( Group $g ): int => $g->home, $page );
		$members = array();
		foreach ( $page as $group ) {
			$members = array_merge( $members, $group->ids() );
		}
		$meta     = Reader::post_meta( $homes, self::LESSON_META );
		$excerpts = Reader::post_meta( $members, array( 'lesson_excerpt' ) );
		$units    = Site::objects_of( ObjectType::UNIT, $homes );
		$items    = self::items_of( array_values( $units ) );
		$sum      = array();
		$last     = null;
		foreach ( $page as $group ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last    = $group->home;
			$unit_id = $units[ $group->home ] ?? 0;
			if ( 0 === $unit_id ) {
				$this->finding( $c, 'lesson_not_imported', ImportObject::POST, $group->home );
				$sum['skipped'] = ( $sum['skipped'] ?? 0 ) + 1;
				continue;
			}
			$m     = $meta[ $group->home ] ?? array();
			$texts = array();
			foreach ( $group->members as $lang => $post_id ) {
				$texts[ (string) $lang ] = Reader::str( $excerpts[ $post_id ]['lesson_excerpt'] ?? '' );
			}
			$unit_items = $items[ $unit_id ] ?? array();
			$checksum   = self::checksum( array( $m, $texts, $unit_id, array_keys( $unit_items ) ) );
			$entry      = $this->entry( 'lesson', (string) $group->home );
			if ( null !== $entry && $entry->checksum === $checksum && array() !== Services::unit_repo()->get_many( array( $unit_id ) ) ) {
				$sum['unchanged'] = ( $sum['unchanged'] ?? 0 ) + 1;
				continue;
			}
			$this->lesson( $c, $group, $unit_id, $m, $texts, $unit_items, $checksum );
			$out         = null === $entry ? 'created' : 'updated';
			$sum[ $out ] = ( $sum[ $out ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function lesson( ImportContext $c, Group $group, int $unit_id, array $m, array $texts, array $items, string $checksum ): void {
		$home   = $group->home;
		$type   = Reader::str( $m['type'] ?? '' );
		$unit   = Services::unit_repo()->lesson_fields( array( $unit_id ) )[ $unit_id ] ?? null;
		$prev   = array(
			'lesson_kind'    => ( $unit?->lesson_kind ?? LessonKind::TEXT )->value,
			'duration_sec'   => $unit?->duration_sec,
			'duration_label' => (string) ( $unit?->duration_label ?? '' ),
		);
		$author = (int) get_post_field( 'post_author', $home, 'raw' );
		if ( '' === $type ) {
			$this->finding( $c, 'lesson_type_empty', ImportObject::POST, $home );
		} elseif ( ! isset( self::KINDS[ $type ] ) && ! in_array( $type, self::LIVE_TYPES, true ) ) {
			$this->finding( $c, 'lesson_type_unknown', ImportObject::POST, $home );
		}
		if ( '' !== Reader::str( $m['_wpb_vc_js_status'] ?? '' ) ) {
			$this->finding( $c, 'wpbakery_lesson', ImportObject::POST, $home );
		}
		Transaction::run(
			function () use ( $c, $group, $unit_id, $unit, $m, $texts, $items, $checksum, $home, $type, $prev, $author ): void {
				$kind = LessonKind::TEXT;
				if ( null !== $unit && UnitType::LESSON === $unit->type && isset( self::KINDS[ $type ] ) && 'text' !== $type ) {
					$kind = $this->media( $c, $home, $unit_id, $m, $type, $author ) ? LessonKind::from( self::KINDS[ $type ] ) : LessonKind::TEXT;
				}
				$fields   = array();
				$duration = Reader::str( $m['duration'] ?? '' );
				if ( '' !== $duration && ! in_array( $type, self::LIVE_TYPES, true ) ) {
					$text    = trim( GreekEntities::decode( $duration ) );
					$seconds = DurationParser::parse( $text );
					if ( null === $seconds ) {
						$this->finding( $c, 'duration_unparsed', ImportObject::POST, $home );
					}
					$fields['duration_sec']   = $seconds;
					$fields['duration_label'] = null === $seconds ? mb_substr( $text, 0, 60 ) : '';
				}
				if ( null !== $unit && UnitType::LESSON === $unit->type ) {
					$fields['kind'] = $kind;
				}
				if ( array() !== $fields ) {
					Services::media()->update_lesson( $unit_id, $fields, $c->actor );
				}
				$this->excerpts( $c, $group, $texts );
				if ( Reader::flag( $m['preview'] ?? '' ) ) {
					$this->previews( $c, $items );
				}
				$this->materials( $c, $home, $unit_id, $m );
				$c->ledger->put( 'lesson', (string) $home, ImportObject::LESSON_FIELDS, $unit_id, $checksum, LedgerMode::ADOPTED, $prev, $c->run->id );
			}
		);
		Services::unit_repo()->forget( array( $unit_id ) );
	}

	private function media( ImportContext $c, int $home, int $unit_id, array $m, string $type, int $author ): bool {
		$plan = self::plan( $m, $type, false );
		if ( '' !== $plan['note'] ) {
			$this->finding( $c, $plan['note'], ImportObject::POST, $home );
		}
		$entry    = $this->entry( 'lesson_media', (string) $home );
		$existing = Services::media_repo()->for_owner( MediaOwner::UNIT, $unit_id, MediaRole::PRIMARY );
		if ( null !== $existing && ( null === $entry || $entry->object_id !== $existing->id ) ) {
			$this->finding( $c, 'media_exists_kept', ImportObject::MEDIA, $existing->id, array( 'post' => $home ) );
			return true;
		}
		if ( null === $plan['input'] ) {
			if ( null !== $existing ) {
				Services::media()->remove( MediaOwner::UNIT, $unit_id, MediaRole::PRIMARY, $c->actor );
			}
			return false;
		}
		if ( $author <= 0 ) {
			$this->finding( $c, 'lesson_without_author', ImportObject::POST, $home );
		}
		try {
			$media = Services::media()->set( MediaOwner::UNIT, $unit_id, MediaRole::PRIMARY, $plan['input'], $c->actor, max( 0, $author ) );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'media_refused', ImportObject::POST, $home, array( 'reason' => is_string( $e->data['reason'] ?? null ) ? $e->data['reason'] : $e->error->value ) );
			return false;
		}
		if ( 'video' === $type ) {
			$tracks = array();
			foreach ( self::ids_of( $m['video_captions_ids'] ?? null ) as $attachment ) {
				$tracks[] = array(
					'attachment_id' => $attachment,
					'lang'          => '',
					'kind'          => TrackKind::CAPTIONS->value,
					'label'         => '',
				);
			}
			foreach ( Services::media()->replace_tracks( $media->id, $tracks, $c->actor, max( 0, $author ) ) as $missing ) {
				$this->finding( $c, 'caption_missing', ImportObject::POST, $home, array( 'attachment' => $missing ) );
			}
		}
		$c->ledger->put( 'lesson_media', (string) $home, ImportObject::MEDIA, $media->id, self::checksum( $plan['input'] ), LedgerMode::COPIED, null, $c->run->id );
		return true;
	}

	public static function plan( array $m, string $type, bool $course ): array {
		$none = static fn( string $note ): array => array(
			'input' => null,
			'note'  => $note,
		);
		$key  = static fn( string $k ): string => $course ? str_replace( 'lesson_', '', $k ) : $k;
		if ( 'pdf' === $type ) {
			$pdf = self::ids_of( $m['pdf_file_ids'] ?? null );
			if ( array() === $pdf ) {
				return $none( 'pdf_without_file' );
			}
			return array(
				'input' => array(
					'kind'             => MediaKind::PDF,
					'source'           => 'file',
					'attachment_id'    => $pdf[0],
					'required_percent' => Reader::flag( $m['pdf_read_all'] ?? '' ) ? 100 : 0,
				),
				'note'  => count( $pdf ) > 1 ? 'pdf_extra_files' : '',
			);
		}
		$audio  = 'audio' === $type;
		$source = Reader::str( $m[ $audio ? 'audio_type' : 'video_type' ] ?? '' );
		$input  = array( 'kind' => $audio ? MediaKind::AUDIO : MediaKind::VIDEO );
		switch ( $source ) {
			case 'youtube':
				$input += array(
					'source' => 'youtube',
					'url'    => Reader::str( $m[ $key( 'lesson_youtube_url' ) ] ?? '' ),
				);
				break;
			case 'vimeo':
				$input += array(
					'source' => 'vimeo',
					'url'    => Reader::str( $m[ $key( 'lesson_vimeo_url' ) ] ?? '' ),
				);
				break;
			case 'ext_link':
				$input += array(
					'source' => 'external',
					'url'    => Reader::str( $m[ $course ? 'external_url' : 'lesson_ext_link_url' ] ?? '' ),
				);
				break;
			case 'embed':
				$input += array(
					'source' => 'embed',
					'embed'  => is_string( $m[ $key( 'lesson_embed_ctx' ) ] ?? null ) ? (string) $m[ $key( 'lesson_embed_ctx' ) ] : '',
				);
				break;
			case 'shortcode':
				$input += array(
					'source' => 'shortcode',
					'embed'  => Reader::str( $m[ $key( 'lesson_shortcode' ) ] ?? '' ),
				);
				break;
			case 'html':
				$input += array(
					'source'        => 'file',
					'attachment_id' => Reader::int( $m[ $key( 'lesson_video' ) ] ?? 0 ),
				);
				break;
			case 'file':
				$input += array(
					'source'        => 'file',
					'attachment_id' => Reader::int( $m['file'] ?? 0 ),
				);
				break;
			case 'presto_player':
				$input += array(
					'source' => 'presto',
					'ref'    => Reader::str( $m['presto_player_idx'] ?? '' ),
				);
				break;
			case 'vdocipher':
				$input += array(
					'source' => 'vdocipher',
					'ref'    => Reader::str( $m['vdocipher_id'] ?? '' ),
				);
				break;
			case '':
			case 'none':
				return $none( 'media_without_source' );
			default:
				return $none( 'media_source_unknown' );
		}
		$note = '';
		if ( ! $audio ) {
			$poster = Reader::int( $m[ $key( 'lesson_video_poster' ) ] ?? 0 );
			if ( $poster > 0 && 'attachment' === get_post_type( $poster ) && str_starts_with( (string) get_post_mime_type( $poster ), 'image/' ) ) {
				$input['poster_id'] = $poster;
			} elseif ( $poster > 0 ) {
				$note = 'poster_missing';
			}
			$input['width'] = Reader::int( $m[ $key( 'lesson_video_width' ) ] ?? 0 );
		}
		$input['required_percent'] = min( 100, Reader::int( $m[ $audio ? 'audio_required_progress' : 'video_required_progress' ] ?? 0 ) );
		if ( ! $course && 'file' !== $input['source'] ) {
			$seconds = DurationParser::parse( trim( GreekEntities::decode( Reader::str( $m['duration'] ?? '' ) ) ) );
			if ( null !== $seconds ) {
				$input['duration_sec'] = $seconds;
			}
		}
		return array(
			'input' => $input,
			'note'  => $note,
		);
	}

	private function excerpts( ImportContext $c, Group $group, array $texts ): void {
		global $wpdb;
		foreach ( $group->members as $lang => $post_id ) {
			$text = trim( str_replace( '&amp;', '&', wp_kses_post( GreekEntities::decode( wp_unslash( $texts[ (string) $lang ] ?? '' ) ) ) ) );
			if ( '' === $text ) {
				continue;
			}
			$old = (string) get_post_field( 'post_excerpt', $post_id, 'raw' );
			if ( $old === $text ) {
				continue;
			}
			Db::query( 'UPDATE %i SET post_excerpt = %s WHERE ID = %d', $wpdb->posts, $text, $post_id );
			clean_post_cache( $post_id );
			$c->ledger->put( 'lesson_excerpt', (string) $post_id, ImportObject::EXCERPT, $post_id, self::checksum( $text ), LedgerMode::ADOPTED, array( 'post_excerpt' => $old ), $c->run->id );
		}
	}

	private function previews( ImportContext $c, array $items ): void {
		foreach ( $items as $item_id => $preview ) {
			if ( 1 === $preview ) {
				continue;
			}
			Services::curriculum()->set_item_flags( $item_id, null, true, $c->actor );
			$c->ledger->put( 'lesson_preview', (string) $item_id, ImportObject::ITEM_PREVIEW, $item_id, '1', LedgerMode::ADOPTED, array( 'is_preview' => 0 ), $c->run->id );
		}
	}

	private function materials( ImportContext $c, int $home, int $unit_id, array $m ): void {
		$ids = self::material_ids( $m );
		if ( array() === $ids ) {
			return;
		}
		$have = array();
		foreach ( Services::materials()->for_unit( $unit_id ) as $material ) {
			$have[ (int) $material->attachment_id ] = $material->id;
		}
		foreach ( $ids as $attachment ) {
			$key = $unit_id . ':' . $attachment;
			if ( isset( $have[ $attachment ] ) ) {
				continue;
			}
			if ( 'attachment' !== get_post_type( $attachment ) ) {
				$this->finding( $c, 'lesson_file_missing', ImportObject::POST, $home, array( 'attachment' => $attachment ) );
				continue;
			}
			if ( ! AttachmentAccess::can_use( max( 0, (int) get_post_field( 'post_author', $home, 'raw' ) ), $attachment ) ) {
				$this->finding( $c, 'lesson_file_refused', ImportObject::POST, $home, array( 'attachment' => $attachment ) );
				continue;
			}
			try {
				$title    = trim( (string) get_post_field( 'post_title', $attachment, 'raw' ) );
				$title    = '' !== $title ? $title : (string) pathinfo( (string) get_attached_file( $attachment, true ), PATHINFO_FILENAME );
				$material = Services::materials()->add( $unit_id, $attachment, '', $title, MaterialRelease::BEFORE, $c->actor );
			} catch ( DomainError $e ) {
				$this->finding( $c, 'lesson_file_refused', ImportObject::POST, $home, array( 'attachment' => $attachment ) );
				continue;
			}
			$c->ledger->put( 'lesson_file', $key, ImportObject::MATERIAL, $material->id, (string) $attachment, LedgerMode::COPIED, null, $c->run->id );
		}
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run ) {
			return null;
		}
		if ( empty( $cursor['settings'] ) ) {
			$this->settings( $c );
			return array(
				'settings' => 1,
				'after'    => '',
			);
		}
		$page = Site::page( $this->site->courses(), (string) ( $cursor['after'] ?? '' ), 25 );
		if ( array() === $page ) {
			return null;
		}
		$homes   = array_map( static fn( Group $g ): int => $g->home, $page );
		$meta    = Reader::post_meta( $homes, self::COURSE_META );
		$courses = Site::objects_of( ObjectType::COURSE, $homes );
		$last    = null;
		foreach ( $page as $group ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last      = $group->home;
			$m         = $meta[ $group->home ] ?? array();
			$course_id = $courses[ $group->home ] ?? 0;
			if ( 0 === $course_id || ! self::has_video( $m['video_type'] ?? '' ) ) {
				continue;
			}
			$this->intro( $c, $group->home, $course_id, $m );
		}
		return null === $last ? null : array(
			'settings' => 1,
			'after'    => (string) $last,
		);
	}

	private function intro( ImportContext $c, int $home, int $course_id, array $m ): void {
		$plan     = self::plan( $m, 'video', true );
		$checksum = self::checksum( array( $plan, $course_id ) );
		$entry    = $this->entry( 'course_intro', (string) $home );
		$existing = Services::media_repo()->for_owner( MediaOwner::COURSE, $course_id, MediaRole::INTRO );
		if ( null !== $entry && null !== $existing && $entry->object_id === $existing->id && $entry->checksum === $checksum ) {
			return;
		}
		if ( '' !== $plan['note'] ) {
			$this->finding( $c, $plan['note'], ImportObject::COURSE, $course_id );
		}
		if ( null !== $existing && ( null === $entry || $entry->object_id !== $existing->id ) ) {
			$this->finding( $c, 'intro_exists_kept', ImportObject::MEDIA, $existing->id, array( 'course' => $course_id ) );
			return;
		}
		if ( null === $plan['input'] ) {
			return;
		}
		$author = max( 0, (int) get_post_field( 'post_author', $home, 'raw' ) );
		if ( 0 === $author ) {
			$this->finding( $c, 'course_without_author', ImportObject::COURSE, $course_id );
		}
		try {
			Transaction::run(
				function () use ( $c, $course_id, $plan, $checksum, $home, $author ): void {
					$media = Services::media()->set( MediaOwner::COURSE, $course_id, MediaRole::INTRO, $plan['input'], $c->actor, $author );
					$c->ledger->put( 'course_intro', (string) $home, ImportObject::MEDIA, $media->id, $checksum, LedgerMode::COPIED, null, $c->run->id );
				}
			);
		} catch ( DomainError $e ) {
			$this->finding( $c, 'intro_refused', ImportObject::COURSE, $course_id, array( 'reason' => is_string( $e->data['reason'] ?? null ) ? $e->data['reason'] : $e->error->value ) );
		}
	}

	private function settings( ImportContext $c ): void {
		$ms     = get_option( Schema::OPT_MS_SETTINGS, array() );
		$wanted = self::wanted_settings( is_array( $ms ) ? $ms : array() );
		if ( array() === $wanted ) {
			return;
		}
		$exists = false !== get_option( MediaSettings::OPTION, false );
		$before = MediaSettings::all();
		$after  = MediaSettings::sanitize( array_merge( $before, $wanted ) );
		if ( $after === $before && $exists ) {
			return;
		}
		$value = get_option( MediaSettings::OPTION, null );
		Transaction::run(
			static function () use ( $c, $after, $exists, $value ): void {
				$c->ledger->put(
					'media_settings',
					Schema::OPT_MS_SETTINGS,
					ImportObject::MEDIA,
					self::SETTINGS_OBJECT,
					self::checksum( $after ),
					LedgerMode::ADOPTED,
					array(
						'exists' => $exists,
						'value'  => $value,
					),
					$c->run->id
				);
			}
		);
		MediaSettings::update( $after );
	}

	public static function wanted_settings( array $ms ): array {
		$map     = array(
			'course_lesson_video_type_html'      => 'file',
			'course_lesson_video_type_youtube'   => 'youtube',
			'course_lesson_video_type_vimeo'     => 'vimeo',
			'course_lesson_video_type_ext_link'  => 'external',
			'course_lesson_video_type_embed'     => 'embed',
			'course_lesson_video_type_shortcode' => 'shortcode',
			'course_lesson_video_type_vdocipher' => 'vdocipher',
			'course_allow_presto_player'         => 'presto',
			'course_lesson_audio_type_file'      => 'file',
			'course_lesson_audio_type_ext_link'  => 'external',
			'course_lesson_audio_type_embed'     => 'embed',
			'course_lesson_audio_type_shortcode' => 'shortcode',
		);
		$out     = array();
		$sources = array();
		$seen    = false;
		foreach ( $map as $key => $source ) {
			if ( array_key_exists( $key, $ms ) ) {
				$seen = true;
				if ( Reader::flag( $ms[ $key ] ) ) {
					$sources[ $source ] = true;
				}
			}
		}
		if ( $seen && array() !== $sources ) {
			$out['sources'] = array_keys( $sources );
		}
		if ( array_key_exists( 'course_player_video_strict_mode', $ms ) ) {
			$out['strict'] = Reader::flag( $ms['course_player_video_strict_mode'] );
		}
		return $out;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::MEDIA,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$done  = array();
						$media = array();
						foreach ( $entries as $entry ) {
							if ( 'media_settings' === $entry->source_type && is_array( $entry->prev ) ) {
								if ( ! empty( $entry->prev['exists'] ) ) {
									update_option( MediaSettings::OPTION, $entry->prev['value'], true );
								} else {
									delete_option( MediaSettings::OPTION );
								}
								MediaSettings::forget();
								$done[] = $entry->object_id;
							} elseif ( in_array( $entry->source_type, array( 'lesson_media', 'course_intro' ), true ) ) {
								$media[] = $entry->object_id;
								$done[]  = $entry->object_id;
							}
						}
						self::delete_media( $media );
						return $done;
					},
					100
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::MATERIAL,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = Reader::ids( array_map( static fn( $e ): int => $e->object_id, $entries ) );
						Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'unit_materials' ) ), $ids ) );
						Services::strings()->delete_objects( TextObject::MATERIAL, $ids );
						Services::materials()->forget();
						return $ids;
					},
					200
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::ITEM_PREVIEW,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$done = array();
						foreach ( $entries as $entry ) {
							Db::query( 'UPDATE %i SET is_preview = %d WHERE id = %d', Db::table( 'items' ), (int) ( $entry->prev['is_preview'] ?? 0 ), $entry->object_id );
							$done[] = $entry->object_id;
						}
						Services::curriculum_repo()->forget();
						return $done;
					},
					200
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::EXCERPT,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						global $wpdb;
						$done = array();
						foreach ( $entries as $entry ) {
							Db::query( 'UPDATE %i SET post_excerpt = %s WHERE ID = %d', $wpdb->posts, (string) ( $entry->prev['post_excerpt'] ?? '' ), $entry->object_id );
							clean_post_cache( $entry->object_id );
							$done[] = $entry->object_id;
						}
						return $done;
					},
					200
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::LESSON_FIELDS,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$done = array();
						foreach ( $entries as $entry ) {
							$p = is_array( $entry->prev ) ? $entry->prev : array();
							if ( null === ( $p['duration_sec'] ?? null ) ) {
								Db::query( 'UPDATE %i SET lesson_kind = %d, duration_sec = NULL, duration_label = %s WHERE id = %d', Db::table( 'units' ), max( 1, (int) ( $p['lesson_kind'] ?? 1 ) ), (string) ( $p['duration_label'] ?? '' ), $entry->object_id );
							} else {
								Db::query( 'UPDATE %i SET lesson_kind = %d, duration_sec = %d, duration_label = %s WHERE id = %d', Db::table( 'units' ), max( 1, (int) ( $p['lesson_kind'] ?? 1 ) ), (int) $p['duration_sec'], (string) ( $p['duration_label'] ?? '' ), $entry->object_id );
							}
							$done[] = $entry->object_id;
						}
						Services::unit_repo()->forget( $done );
						return $done;
					},
					200
				),
			)
		);
	}

	private static function delete_media( array $ids ): void {
		$ids = Reader::ids( $ids );
		if ( array() === $ids ) {
			return;
		}
		Transaction::run(
			static function () use ( $ids ): void {
			foreach ( array( 'media_progress', 'media_tracks' ) as $table ) {
					Db::query( 'DELETE FROM %i WHERE media_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( $table ) ), $ids ) );
				}
				Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'media' ) ), $ids ) );
			}
		);
		Services::media_repo()->forget();
	}

	private static function items_of( array $unit_ids ): array {
		$unit_ids = Reader::ids( $unit_ids );
		$out      = array();
		if ( array() === $unit_ids ) {
			return $out;
		}
		foreach ( array_chunk( $unit_ids, Reader::CHUNK ) as $chunk ) {
			$rows = Db::rows( 'SELECT id, unit_id, is_preview FROM %i WHERE state = 1 AND unit_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY id', array_merge( array( Db::table( 'items' ) ), $chunk ) );
			foreach ( $rows as $row ) {
				$out[ (int) $row['unit_id'] ][ (int) $row['id'] ] = (int) $row['is_preview'];
			}
		}
		return $out;
	}

	public static function ids_of( $value ): array {
		if ( is_string( $value ) ) {
			$value = trim( $value );
			$json  = '' !== $value && ( '[' === $value[0] || '{' === $value[0] ) ? json_decode( $value, true ) : null;
			$value = is_array( $json ) ? $json : explode( ',', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$ids = array();
		foreach ( $value as $v ) {
			$id = is_array( $v ) ? Reader::int( $v['id'] ?? 0 ) : Reader::int( $v );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return Reader::ordered_ids( $ids );
	}

	public static function material_ids( array $m ): array {
		$skip = self::ids_of( $m['video_captions_ids'] ?? null );
		$pdf  = self::ids_of( $m['pdf_file_ids'] ?? null );
		if ( 'pdf' === Reader::str( $m['type'] ?? '' ) && array() !== $pdf ) {
			$skip[] = $pdf[0];
		}
		return array_values( array_diff( self::ids_of( $m['lesson_files'] ?? null ), $skip ) );
	}

	private static function has_video( $type ): bool {
		$type = Reader::str( $type );
		return '' !== $type && 'none' !== $type;
	}
}
