<?php

namespace RoosterLMS\Media;

use RoosterLMS\Content\AttachmentAccess;
use RoosterLMS\Content\LessonKind;
use RoosterLMS\Content\Unit;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\I18n\Language;

defined( 'ABSPATH' ) || exit;

final class MediaService {

	public const MAX_TRACKS = 50;

	private const KIND_SOURCES = array(
		1 => array( 1, 2, 3, 4, 5, 6, 7, 8 ),
		2 => array( 1, 4, 5, 6, 7 ),
		3 => array( 1, 4 ),
	);

	public function set( MediaOwner $owner, int $owner_id, MediaRole $role, array $input, Actor $actor, ?int $author = null ): Media {
		$this->authorize( $owner, $owner_id, $actor );
		$row = $this->validate( $owner, $role, $input, $actor, $author );
		Transaction::run(
			static function () use ( $owner, $owner_id, $role, $row ): void {
			$now  = Transaction::now();
				$old  = Db::row( 'SELECT id, kind, source, attachment_id, url, embed, ref FROM %i WHERE owner_type = %d AND owner_id = %d AND role = %d FOR UPDATE', Db::table( 'media' ), $owner->value, $owner_id, $role->value );
				$id   = (int) ( $old['id'] ?? 0 );
				$cols = array(
					'kind'             => array( '%d', $row['kind'] ),
					'source'           => array( '%d', $row['source'] ),
					'attachment_id'    => array( '%d', $row['attachment_id'] ),
					'url'              => array( '%s', $row['url'] ),
					'embed'            => array( '%s', $row['embed'] ),
					'ref'              => array( '%s', $row['ref'] ),
					'poster_id'        => array( '%d', $row['poster_id'] ),
					'width'            => array( '%d', $row['width'] ),
					'duration_sec'     => array( '%d', $row['duration_sec'] ),
					'pages'            => array( '%d', $row['pages'] ),
					'required_percent' => array( '%d', $row['required_percent'] ),
					'flags'            => array( '%d', $row['flags'] ),
					'updated_at'       => array( '%s', $now ),
				);
				$set  = array();
				$args = array( Db::table( 'media' ) );
				foreach ( $cols as $col => $spec ) {
					if ( null === $spec[1] ) {
						$set[] = $col . ' = NULL';
						continue;
					}
					$set[]  = $col . ' = ' . $spec[0];
					$args[] = $spec[1];
				}
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $set is built above from constant column names and placeholders; every value is a replacement.
				if ( $id > 0 ) {
					$same = (int) $old['kind'] === $row['kind'] && (int) $old['source'] === $row['source'] && (int) ( $old['attachment_id'] ?? 0 ) === (int) ( $row['attachment_id'] ?? 0 )
						&& (string) ( $old['url'] ?? '' ) === (string) ( $row['url'] ?? '' ) && (string) ( $old['embed'] ?? '' ) === (string) ( $row['embed'] ?? '' ) && (string) $old['ref'] === $row['ref'];
					if ( ! $same ) {
						Db::query( 'DELETE FROM %i WHERE media_id = %d', Db::table( 'media_progress' ), $id );
					}
					$args[] = $id;
					Db::query( 'UPDATE %i SET ' . implode( ', ', $set ) . ' WHERE id = %d', $args );
				} else {
					$args = array_merge( $args, array( $owner->value, $owner_id, $role->value ) );
					Db::query( 'INSERT INTO %i SET ' . implode( ', ', $set ) . ', owner_type = %d, owner_id = %d, role = %d', $args );
				}
				// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				if ( MediaOwner::UNIT === $owner && MediaRole::PRIMARY === $role ) {
					self::sync_lesson_kind( $owner_id, self::lesson_kind_of( MediaKind::from( $row['kind'] ) ) );
				}
			}
		);
		$this->forget( $owner, $owner_id );
		if ( MediaOwner::UNIT === $owner && (int) ( $row['required_percent'] ?? 0 ) > 0 && ! MediaSettings::required_in_use() ) {
			\RoosterLMS\Core\Settings::update( array( 'media_required_in_use' => true ) );
		}
		self::changed( $owner, $owner_id, $role, 'set' );
		$media = Services::media_repo()->for_owner( $owner, $owner_id, $role );
		if ( null === $media ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $media;
	}

	public function remove( MediaOwner $owner, int $owner_id, MediaRole $role, Actor $actor ): bool {
		$this->authorize( $owner, $owner_id, $actor );
		$media = Services::media_repo()->for_owner( $owner, $owner_id, $role );
		if ( null === $media ) {
			return false;
		}
		Transaction::run(
			static function () use ( $media, $owner, $owner_id, $role ): void {
				self::delete_rows( array( $media->id ) );
				if ( MediaOwner::UNIT === $owner && MediaRole::PRIMARY === $role ) {
					self::sync_lesson_kind( $owner_id, LessonKind::TEXT );
				}
			}
		);
		$this->forget( $owner, $owner_id );
		self::changed( $owner, $owner_id, $role, 'removed' );
		return true;
	}

	public function add_track( int $media_id, int $attachment_id, string $lang, TrackKind $kind, string $label, Actor $actor ): MediaTrack {
		$media = Services::media_repo()->get( $media_id );
		if ( null === $media ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$this->authorize( $media->owner_type, $media->owner_id, $actor );
		list( $lang, $label ) = self::track_fields( $attachment_id, $lang, $label, $actor->is_trusted() ? null : $actor->user_id );

		$id = (int) Transaction::run(
			static function () use ( $media_id, $attachment_id, $lang, $kind, $label ): int {
			Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'media' ), $media_id );
				$sorts = array_map( 'intval', Db::col( 'SELECT sort FROM %i WHERE media_id = %d', Db::table( 'media_tracks' ), $media_id ) );
				if ( count( $sorts ) >= self::MAX_TRACKS ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'limit' ) );
				}
				$sort = array() === $sorts ? 0 : max( $sorts ) + 1;
				Db::query( 'INSERT INTO %i (media_id, attachment_id, lang, kind, label, sort) VALUES (%d, %d, %s, %d, %s, %d)', Db::table( 'media_tracks' ), $media_id, $attachment_id, $lang, $kind->value, $label, $sort );
				return Db::insert_id();
			}
		);
		$this->forget( $media->owner_type, $media->owner_id );
		self::changed( $media->owner_type, $media->owner_id, $media->role, 'tracks' );
		foreach ( Services::media_repo()->tracks( $media_id ) as $track ) {
			if ( $track->id === $id ) {
				return $track;
			}
		}
		DomainError::raise( ErrorCode::NOT_FOUND );
	}

	public function remove_track( int $track_id, Actor $actor ): bool {
		global $wpdb;
		$media_id = (int) Db::value( 'SELECT media_id FROM %i WHERE id = %d', Db::table( 'media_tracks' ), $track_id );
		$media    = Services::media_repo()->get( $media_id );
		if ( null === $media ) {
			return false;
		}
		$this->authorize( $media->owner_type, $media->owner_id, $actor );
		Transaction::run(
			static function () use ( $track_id ): void {
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'media_tracks' ), $track_id );
			}
		);
		$this->forget( $media->owner_type, $media->owner_id );
		self::changed( $media->owner_type, $media->owner_id, $media->role, 'tracks' );
		return true;
	}

	public function replace_tracks( int $media_id, array $tracks, Actor $actor, ?int $author = null ): array {
		$media = Services::media_repo()->get( $media_id );
		if ( null === $media ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$this->authorize( $media->owner_type, $media->owner_id, $actor );
		$rows    = array();
		$skipped = array();
		foreach ( array_slice( $tracks, 0, self::MAX_TRACKS ) as $track ) {
			$attachment = (int) ( $track['attachment_id'] ?? 0 );
			try {
				list( $lang, $label ) = self::track_fields( $attachment, (string) ( $track['lang'] ?? '' ), (string) ( $track['label'] ?? '' ), $actor->is_trusted() ? $author : $actor->user_id );
			} catch ( DomainError $e ) {
				$skipped[] = $attachment;
				continue;
			}
			$rows[] = array( $attachment, $lang, ( TrackKind::tryFrom( (int) ( $track['kind'] ?? 1 ) ) ?? TrackKind::CAPTIONS )->value, $label );
		}
		Transaction::run(
			static function () use ( $media_id, $rows ): void {
			Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'media' ), $media_id );
				Db::query( 'DELETE FROM %i WHERE media_id = %d', Db::table( 'media_tracks' ), $media_id );
				foreach ( $rows as $sort => $r ) {
					Db::query( 'INSERT INTO %i (media_id, attachment_id, lang, kind, label, sort) VALUES (%d, %d, %s, %d, %s, %d)', Db::table( 'media_tracks' ), $media_id, $r[0], $r[1], $r[2], $r[3], $sort );
				}
			}
		);
		$this->forget( $media->owner_type, $media->owner_id );
		return $skipped;
	}

	public function update_lesson( int $unit_id, array $fields, Actor $actor ): Unit {
		$unit = Services::unit_repo()->lesson_fields( array( $unit_id ) )[ $unit_id ] ?? null;
		if ( null === $unit ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		\RoosterLMS\Domain\Authorize::edit_post( $actor, (int) $unit->home_post_id );
		$kind = $unit->lesson_kind ?? LessonKind::TEXT;
		if ( array_key_exists( 'kind', $fields ) ) {
			$kind = $fields['kind'] instanceof LessonKind ? $fields['kind'] : LessonKind::from_slug( (string) $fields['kind'] );
			if ( null === $kind || ( UnitType::LESSON !== $unit->type && LessonKind::TEXT !== $kind ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'kind' ) );
			}
		}
		$seconds = $unit->duration_sec;
		$label   = $unit->duration_label;
		if ( array_key_exists( 'duration_sec', $fields ) ) {
			$seconds = null === $fields['duration_sec'] ? null : max( 0, min( DurationParser::MAX, (int) $fields['duration_sec'] ) );
			$seconds = 0 === $seconds ? null : $seconds;
			$label   = null === $seconds ? $label : '';
		}
		if ( array_key_exists( 'duration_label', $fields ) ) {
			$label = mb_substr( trim( sanitize_text_field( (string) $fields['duration_label'] ) ), 0, 60 );
		}
		Transaction::run(
			static function () use ( $unit_id, $kind, $seconds, $label ): void {
			Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'units' ), $unit_id );
				if ( null === $seconds ) {
					Db::query( 'UPDATE %i SET lesson_kind = %d, duration_sec = NULL, duration_label = %s, updated_at = %s WHERE id = %d', Db::table( 'units' ), $kind->value, $label, Transaction::now(), $unit_id );
				} else {
					Db::query( 'UPDATE %i SET lesson_kind = %d, duration_sec = %d, duration_label = %s, updated_at = %s WHERE id = %d', Db::table( 'units' ), $kind->value, $seconds, $label, Transaction::now(), $unit_id );
				}
			}
		);
		Services::unit_repo()->forget( array( $unit_id ) );
		Services::curriculum_repo()->forget();
		return Services::unit_repo()->lesson_fields( array( $unit_id ) )[ $unit_id ];
	}

	public function usable( Media $media ): bool {
		$ok = match ( $media->source ) {
			MediaSource::PRESTO => defined( 'PRESTO_PLAYER_PLUGIN_FILE' ) || class_exists( '\\PrestoPlayer\\Plugin' ),
			MediaSource::VDOCIPHER => function_exists( 'vdo_shortcode' ) || defined( 'VDOCIPHER_PLUGIN_VERSION' ),
			MediaSource::SHORTCODE => self::shortcode_tag_registered( $media->embed ) && EmbedPolicy::user_staff( $this->owner_author( $media->owner_type, $media->owner_id ) ),
			default => true,
		};
		return (bool) apply_filters( 'rooster_lms_media_source_available', $ok, $media );
	}

	public function can_manage( MediaOwner $owner, int $owner_id, int $user_id ): bool {
		$post = $this->owner_post( $owner, $owner_id );
		return $user_id > 0 && $post > 0 && Users::can( $user_id, 'edit_post', $post );
	}

	public function owner_post( MediaOwner $owner, int $owner_id ): int {
		if ( MediaOwner::COURSE === $owner ) {
			return (int) ( Services::course_repo()->get( $owner_id )?->home_post_id ?? 0 );
		}
		$unit_id = $owner_id;
		if ( MediaOwner::QUESTION === $owner ) {
			$unit_id = (int) Db::value( 'SELECT unit_id FROM %i WHERE id = %d', Db::table( 'questions' ), $owner_id );
		}
		$unit = $unit_id > 0 ? ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null ) : null;
		return (int) ( $unit?->home_post_id ?? 0 );
	}

	public function purge_owners( MediaOwner $owner, array $owner_ids ): int {
		$owner_ids = array_values( array_unique( array_filter( array_map( 'intval', $owner_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $owner_ids ) {
			return 0;
		}
		$ids = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE owner_type = %d AND owner_id IN (' . implode( ',', array_fill( 0, count( $owner_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'media' ), $owner->value ), $owner_ids ) ) );
		if ( array() === $ids ) {
			return 0;
		}
		Transaction::run(
			static function () use ( $ids ): void {
				self::delete_rows( $ids );
			}
		);
		Services::media_repo()->forget();
		return count( $ids );
	}

	private static function delete_rows( array $ids ): void {
		foreach ( array( 'media_progress', 'media_tracks' ) as $table ) {
			Db::query( 'DELETE FROM %i WHERE media_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( $table ) ), $ids ) );
		}
		Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'media' ) ), $ids ) );
	}

	public static function lesson_kind_of( MediaKind $kind ): LessonKind {
		return match ( $kind ) {
			MediaKind::VIDEO => LessonKind::VIDEO,
			MediaKind::AUDIO => LessonKind::AUDIO,
			MediaKind::PDF => LessonKind::PDF,
		};
	}

	private static function sync_lesson_kind( int $unit_id, LessonKind $kind ): void {
		Db::query( 'UPDATE %i SET lesson_kind = %d WHERE id = %d AND unit_type = %d AND lesson_kind <> %d', Db::table( 'units' ), $kind->value, $unit_id, UnitType::LESSON->value, $kind->value );
	}

	private function validate( MediaOwner $owner, MediaRole $role, array $input, Actor $actor, ?int $author ): array {
		$expected = MediaOwner::COURSE === $owner ? MediaRole::INTRO : MediaRole::PRIMARY;
		if ( $role !== $expected ) {
			self::invalid( 'role' );
		}
		$kind   = $input['kind'] ?? null;
		$kind   = $kind instanceof MediaKind ? $kind : ( is_string( $kind ) ? MediaKind::from_slug( $kind ) : ( is_int( $kind ) ? MediaKind::tryFrom( $kind ) : null ) );
		$source = $input['source'] ?? null;
		$source = $source instanceof MediaSource ? $source : ( is_string( $source ) ? MediaSource::from_slug( $source ) : ( is_int( $source ) ? MediaSource::tryFrom( $source ) : null ) );
		if ( null === $kind || ( MediaOwner::COURSE === $owner && MediaKind::VIDEO !== $kind ) ) {
			self::invalid( 'kind' );
		}
		if ( null === $source || ! in_array( $source->value, self::KIND_SOURCES[ $kind->value ], true ) ) {
			self::invalid( 'source' );
		}
		if ( ! $actor->is_trusted() && ! MediaSettings::allows( $source ) ) {
			self::invalid( 'source_off' );
		}
		$out        = array(
			'kind'             => $kind->value,
			'source'           => $source->value,
			'attachment_id'    => null,
			'url'              => null,
			'embed'            => null,
			'ref'              => '',
			'poster_id'        => null,
			'width'            => null,
			'duration_sec'     => null,
			'pages'            => null,
			'required_percent' => null,
			'flags'            => max( 0, (int) ( $input['flags'] ?? 0 ) ) & ( Media::FLAG_DOWNLOAD | Media::FLAG_AUTOPLAY_NEXT ),
		);
		$trusted_db = $actor->is_trusted() && null === $author;
		$user       = $actor->is_trusted() ? (int) $author : $actor->user_id;
		$att_user   = $trusted_db ? null : $user;
		switch ( $source ) {
			case MediaSource::FILE:
				$attachment = (int) ( $input['attachment_id'] ?? 0 );
				if ( ! self::attachment_of( $attachment, $kind ) || ! AttachmentAccess::can_use( $att_user, $attachment ) ) {
					self::invalid( 'attachment' );
				}
				$out['attachment_id'] = $attachment;
				break;
			case MediaSource::YOUTUBE:
				$out['url'] = EmbedPolicy::youtube( (string) ( $input['url'] ?? '' ) );
				break;
			case MediaSource::VIMEO:
				$out['url'] = EmbedPolicy::vimeo( (string) ( $input['url'] ?? '' ) );
				break;
			case MediaSource::EXTERNAL:
				$out['url'] = EmbedPolicy::url( (string) ( $input['url'] ?? '' ) );
				break;
			case MediaSource::EMBED:
				$out['embed'] = EmbedPolicy::embed( (string) ( $input['embed'] ?? '' ), $trusted_db || EmbedPolicy::user_raw_ok( $user ) );
				if ( null === $out['embed'] ) {
					self::invalid( 'embed' );
				}
				break;
			case MediaSource::SHORTCODE:
				$out['embed'] = EmbedPolicy::shortcode( (string) ( $input['embed'] ?? '' ), $trusted_db || EmbedPolicy::user_staff( $user ) );
				if ( null === $out['embed'] ) {
					self::invalid( 'shortcode' );
				}
				break;
			case MediaSource::PRESTO:
			case MediaSource::VDOCIPHER:
				$ref = trim( (string) ( $input['ref'] ?? '' ) );
				$ok  = MediaSource::PRESTO === $source ? 1 === preg_match( '/^\d{1,19}$/', $ref ) : 1 === preg_match( '/^[A-Za-z0-9_-]{6,64}$/', $ref );
				if ( ! $ok ) {
					self::invalid( 'ref' );
				}
				$out['ref'] = $ref;
				break;
		}
		if ( in_array( $source, array( MediaSource::YOUTUBE, MediaSource::VIMEO, MediaSource::EXTERNAL ), true ) && null === $out['url'] ) {
			self::invalid( 'url' );
		}
		$poster = (int) ( $input['poster_id'] ?? 0 );
		if ( $poster > 0 ) {
			if ( 'attachment' !== get_post_type( $poster ) || ! str_starts_with( (string) get_post_mime_type( $poster ), 'image/' ) || ! AttachmentAccess::can_use( $att_user, $poster ) ) {
				self::invalid( 'poster' );
			}
			$out['poster_id'] = $poster;
		}
		$width                   = (int) ( $input['width'] ?? 0 );
		$out['width']            = $width > 0 ? min( 4000, $width ) : null;
		$duration = (int) ( $input['duration_sec'] ?? 0 );
		if ( $duration <= 0 && null !== $out['attachment_id'] && MediaKind::PDF !== $kind ) {
			$meta     = wp_get_attachment_metadata( $out['attachment_id'] );
			$duration = is_array( $meta ) ? (int) ( $meta['length'] ?? 0 ) : 0;
		}
		$out['duration_sec'] = $duration > 0 ? min( DurationParser::MAX, $duration ) : null;
		if ( MediaKind::PDF === $kind ) {
			$out['duration_sec'] = null;
			$out['pages']        = null === $out['attachment_id'] ? null : PdfPages::of_attachment( $out['attachment_id'] );
		}
		$required                = (int) ( $input['required_percent'] ?? 0 );
		$out['required_percent'] = $required > 0 ? min( 100, $required ) : null;
		return $out;
	}

	public static function attachment_of( int $attachment, MediaKind $kind ): bool {
		if ( $attachment <= 0 || 'attachment' !== get_post_type( $attachment ) ) {
			return false;
		}
		$mime = (string) get_post_mime_type( $attachment );
		return match ( $kind ) {
			MediaKind::VIDEO => str_starts_with( $mime, 'video/' ),
			MediaKind::AUDIO => str_starts_with( $mime, 'audio/' ),
			MediaKind::PDF => 'application/pdf' === $mime,
		};
	}

	private static function track_fields( int $attachment_id, string $lang, string $label, ?int $user_id ): array {
		if ( ! AttachmentAccess::can_use( $user_id, $attachment_id ) || ! self::is_vtt( $attachment_id ) ) {
			self::invalid( 'attachment' );
		}
		$lang  = substr( Language::normalize( $lang ), 0, 12 );
		$label = trim( sanitize_text_field( $label ) );
		if ( '' === $label ) {
			$label = trim( (string) get_post_field( 'post_title', $attachment_id, 'raw' ) );
		}
		if ( '' === $label ) {
			$label = (string) pathinfo( (string) get_attached_file( $attachment_id, true ), PATHINFO_FILENAME );
		}
		return array( $lang, mb_substr( $label, 0, 60 ) );
	}

	private static function is_vtt( int $attachment_id ): bool {
		return 'text/vtt' === (string) get_post_mime_type( $attachment_id ) || 'vtt' === strtolower( (string) pathinfo( (string) get_attached_file( $attachment_id, true ), PATHINFO_EXTENSION ) );
	}

	private function authorize( MediaOwner $owner, int $owner_id, Actor $actor ): void {
		$exists = match ( $owner ) {
			MediaOwner::COURSE => null !== Services::course_repo()->get( $owner_id ),
			MediaOwner::UNIT => array() !== Services::unit_repo()->get_many( array( $owner_id ) ),
			MediaOwner::QUESTION => self::question_exists( $owner_id ),
		};
		if ( ! $exists ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || ! $this->can_manage( $owner, $owner_id, $actor->user_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	private static function question_exists( int $id ): bool {
		return $id > 0 && null !== Db::value( 'SELECT id FROM %i WHERE id = %d', Db::table( 'questions' ), $id );
	}

	private function owner_author( MediaOwner $owner, int $owner_id ): int {
		$post = $this->owner_post( $owner, $owner_id );
		return $post > 0 ? (int) get_post_field( 'post_author', $post, 'raw' ) : 0;
	}

	private static function shortcode_tag_registered( string $text ): bool {
		return 1 === preg_match( '/^\[([A-Za-z0-9_-]+)/', trim( $text ), $m ) && shortcode_exists( $m[1] );
	}

	private static function invalid( string $reason ): never {
		DomainError::raise( ErrorCode::INVALID, array( 'reason' => $reason ) );
	}

	private function forget( MediaOwner $owner, int $owner_id ): void {
		Services::media_repo()->forget();
		if ( MediaOwner::UNIT === $owner ) {
			Services::unit_repo()->forget( array( $owner_id ) );
		}
	}

	private static function changed( MediaOwner $owner, int $owner_id, MediaRole $role, string $what ): void {
		do_action( 'rooster_lms_media_changed', $owner->value, $owner_id, $role->value, $what );
	}
}
