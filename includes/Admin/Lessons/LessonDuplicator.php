<?php

namespace RoosterLMS\Admin\Lessons;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;

defined( 'ABSPATH' ) || exit;

final class LessonDuplicator {

	public static function can_copy( int $unit_type ): bool {
		return UnitType::LESSON->value === $unit_type || UnitType::ASSIGNMENT->value === $unit_type;
	}

	public static function copy_title( string $title ): string {
		/* translators: %s: title of the lesson that was copied. */
		return sprintf( __( '%s (copy)', 'rooster-lms' ), $title );
	}

	public function duplicate( int $unit_id, Actor $actor ): array {
		$unit = LessonPlacements::lesson( $unit_id, $actor );
		if ( ! self::can_copy( $unit->type->value ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'copy' ) );
		}
		$type = get_post_type_object( PostTypes::LESSON );
		if ( null === $type || ! user_can( $actor->user_id, (string) $type->cap->create_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the lesson type's own create capability.
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$home     = (int) $unit->home_post_id;
		$provider = Providers::current();
		$versions = array();
		foreach ( $provider->post_translations( $home ) as $lang => $post_id ) {
			$post_id = (int) $post_id;
			if ( $post_id > 0 && $post_id !== $home && 'trash' !== get_post_status( $post_id ) ) {
				$versions[ Language::normalize( (string) $lang ) ] = $post_id;
			}
		}
		$home_lang = Language::normalize( $provider->post_language( $home ) );
		$copy      = $this->copy_post( $home, $home_lang, 0, $actor );
		$new_unit  = Services::courses()->ensure_unit_for_post( $copy );
		if ( $new_unit <= 0 ) {
			wp_delete_post( $copy, true );
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'map' ) );
		}
		$count = 1;
		foreach ( $versions as $lang => $post_id ) {
			$translation = $this->copy_post( $post_id, $lang, $copy, $actor );
			Services::courses()->ensure_unit_for_post( $translation );
			Services::courses()->reconcile_translation( $translation );
			Services::courses()->sync_post_state( $translation );
			++$count;
		}
		Services::courses()->sync_post_state( $copy );
		if ( UnitType::ASSIGNMENT === $unit->type ) {
			Services::courses()->set_unit_type( $new_unit, UnitType::ASSIGNMENT, Actor::system() );
			$settings = Services::assignments()->settings( $unit_id );
			Services::assignments()->save_settings( $new_unit, $settings['tries'], $settings['time_limit_sec'], $settings['pass_percent'], (bool) $settings['retake_reset'], $actor );
		}
		Services::unit_repo()->forget( array( $new_unit ) );
		$skipped = $this->copy_parts( $unit_id, $new_unit, $actor );
		return array(
			'unit'      => $new_unit,
			'post'      => $copy,
			'title'     => (string) get_post_field( 'post_title', $copy, 'raw' ),
			'languages' => $count,
			'skipped'   => $skipped,
		);
	}

	private function copy_post( int $source, string $lang, int $translation_of, Actor $actor ): int {
		$post = get_post( $source );
		if ( ! $post instanceof \WP_Post ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$provider = Providers::current();
		$linked   = 0;
		$setter   = static function ( $post_id ) use ( $provider, $lang, $translation_of, &$linked ): void {
			if ( '' !== $lang ) {
				$provider->set_post_language( (int) $post_id, $lang, $translation_of );
			}
			if ( 0 === $linked ) {
				$linked = (int) $post_id;
			}
		};
		add_action( 'save_post_' . PostTypes::LESSON, $setter, 1 );
		$native = static function ( $is_native, $post_id = 0 ) use ( &$linked ) {
			return $linked > 0 && (int) $post_id === $linked ? true : $is_native;
		};
		$mark   = $translation_of > 0 && 'wpml' === $provider->id();
		if ( $mark ) {
			add_filter( 'wpml_pb_is_editing_translation_with_native_editor', $native, 10, 2 );
		}
		try {
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_type'      => PostTypes::LESSON,
						'post_status'    => 'draft',
						'post_title'     => self::copy_title( (string) $post->post_title ),
						'post_content'   => (string) $post->post_content,
						'post_excerpt'   => (string) $post->post_excerpt,
						'post_author'    => $actor->user_id > 0 ? $actor->user_id : (int) $post->post_author,
						'menu_order'     => (int) $post->menu_order,
						'comment_status' => (string) $post->comment_status,
					)
				),
				true
			);
		} finally {
			remove_action( 'save_post_' . PostTypes::LESSON, $setter, 1 );
			if ( $mark ) {
				remove_filter( 'wpml_pb_is_editing_translation_with_native_editor', $native, 10 );
			}
		}
		if ( is_wp_error( $id ) || (int) $id <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'post' ) );
		}
		$terms = wp_get_object_terms( $source, Taxonomies::LESSON_CATEGORY, array( 'fields' => 'ids' ) );
		if ( is_array( $terms ) && array() !== $terms ) {
			wp_set_object_terms( (int) $id, array_map( 'intval', $terms ), Taxonomies::LESSON_CATEGORY );
		}
		return (int) $id;
	}

	private function copy_parts( int $from, int $to, Actor $actor ): int {
		$skipped = 0;
		$source  = Services::unit_repo()->lesson_fields( array( $from ) )[ $from ] ?? null;
		if ( null !== $source ) {
			Services::media()->update_lesson(
				$to,
				array(
					'kind'           => $source->lesson_kind ?? \RoosterLMS\Content\LessonKind::TEXT,
					'duration_sec'   => $source->duration_sec,
					'duration_label' => $source->duration_label,
				),
				$actor
			);
		}
		$media = Services::media_repo()->for_owner( MediaOwner::UNIT, $from, MediaRole::PRIMARY );
		if ( null !== $media ) {
			try {
				$copy   = Services::media()->set(
					MediaOwner::UNIT,
					$to,
					MediaRole::PRIMARY,
					array(
						'kind'             => $media->kind,
						'source'           => $media->source,
						'attachment_id'    => $media->attachment_id,
						'url'              => $media->url,
						'embed'            => $media->embed,
						'ref'              => $media->ref,
						'poster_id'        => $media->poster_id,
						'width'            => $media->width,
						'duration_sec'     => $media->duration_sec,
						'required_percent' => $media->required_percent,
						'flags'            => $media->flags,
					),
					$actor
				);
				$tracks = array();
				foreach ( Services::media_repo()->tracks( $media->id ) as $track ) {
					$tracks[] = array(
						'attachment_id' => $track->attachment_id,
						'lang'          => $track->lang,
						'kind'          => $track->kind->value,
						'label'         => $track->label,
					);
				}
				if ( array() !== $tracks ) {
					$skipped += count( Services::media()->replace_tracks( $copy->id, $tracks, $actor ) );
				}
			} catch ( DomainError $e ) {
				unset( $e );
				++$skipped;
			}
		}
		$materials = Services::materials()->for_unit( $from );
		foreach ( $materials as $m ) {
			try {
				Services::materials()->add( $to, $m->attachment_id, $m->attachment_id > 0 ? '' : $m->url, $m->title, $m->release, $actor );
			} catch ( DomainError $e ) {
				unset( $e );
				++$skipped;
			}
		}
		return $skipped;
	}
}
