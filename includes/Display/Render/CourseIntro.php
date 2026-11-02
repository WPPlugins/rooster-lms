<?php

namespace RoosterLMS\Display\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Display\CoursePage;
use RoosterLMS\Display\View;
use RoosterLMS\Domain\Services;
use RoosterLMS\Media\EmbedPolicy;
use RoosterLMS\Media\Media;
use RoosterLMS\Media\MediaKind;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;
use RoosterLMS\Media\MediaSource;
use RoosterLMS\Media\TrackKind;

defined( 'ABSPATH' ) || exit;

final class CourseIntro {

	public const NAME = 'course-intro';

	public const SHORTCODE = 'rooster_lms_course_intro';

	public const SHORTCODE_ATTRS = array(
		'course' => array( 'coursePost', 'int' ),
		'image'  => array( 'fallbackImage', 'bool' ),
		'size'   => array( 'imageSize', 'key' ),
	);

	public static function attributes( array $raw ): array {
		$size = isset( $raw['imageSize'] ) && is_string( $raw['imageSize'] ) ? sanitize_key( $raw['imageSize'] ) : '';
		return array(
			'coursePost'    => View::course_post( $raw ),
			'fallbackImage' => View::flag( $raw, 'fallbackImage', true ),
			'imageSize'     => '' !== $size ? $size : 'large',
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a  = self::attributes( $attributes );
		$id = Context::course_id( $a, $block );
		if ( $id <= 0 || ! Services::gate()->can_view_course( get_current_user_id(), $id )->allowed ) {
			return View::editor_empty( self::NAME, $block, __( 'The course\'s intro video or image shows on a course page.', 'rooster-lms' ) );
		}
		$page   = CoursePage::for( $id );
		$player = '';
		if ( null !== $page && $page->has_intro ) {
			$media = Services::media_repo()->for_owner( MediaOwner::COURSE, $id, MediaRole::INTRO );
			if ( null !== $media ) {
				$player = self::player( $media, self::title( $id, $block ) );
			}
		}
		if ( '' !== $player ) {
			View::enqueue();
			return '<div ' . Markup::wrapper( self::NAME, $block, array( 'class' => 'has-video' ) ) . '>' . $player . '</div>';
		}
		if ( ! $a['fallbackImage'] ) {
			return View::editor_empty( self::NAME, $block, __( 'This course has no intro video.', 'rooster-lms' ) );
		}
		$post  = self::post( $id, $block );
		$thumb = $post > 0 ? (int) get_post_thumbnail_id( $post ) : 0;
		if ( $thumb <= 0 ) {
			return View::editor_empty( self::NAME, $block, __( 'This course has no intro video and no featured image.', 'rooster-lms' ) );
		}
		return '<div ' . Markup::wrapper( self::NAME, $block, array( 'class' => 'has-image' ) ) . '><figure class="rooster-lms-course-intro__image">'
			. wp_get_attachment_image( $thumb, $a['imageSize'], false, array( 'alt' => '' ) ) . '</figure></div>';
	}

	public static function player( Media $media, string $title ): string {
		$html = apply_filters( 'rooster_lms_intro_player', '', $media, $title );
		if ( is_string( $html ) && '' !== $html ) {
			return $html;
		}
		if ( ! Services::media()->usable( $media ) ) {
			return '';
		}
		/* translators: %s: course title. */
		$label = sprintf( __( 'Intro video: %s', 'rooster-lms' ), $title );
		switch ( $media->source ) {
			case MediaSource::FILE:
			case MediaSource::EXTERNAL:
				$src = MediaSource::FILE === $media->source ? (string) wp_get_attachment_url( (int) $media->attachment_id ) : $media->url;
				return '' === $src ? '' : self::native( $media, $src, $label );
			case MediaSource::YOUTUBE:
				$embed = self::youtube_embed( $media->url );
				return null === $embed ? '' : self::frame( $embed, $label );
			case MediaSource::VIMEO:
				$embed = self::vimeo_embed( $media->url );
				return null === $embed ? '' : self::frame( $embed, $label );
			case MediaSource::EMBED:
				$frames = EmbedPolicy::iframes( $media->embed );
				return '' === $frames ? '' : '<div class="rooster-lms-course-intro__frame">' . $frames . '</div>';
			case MediaSource::SHORTCODE:
				return '<div class="rooster-lms-course-intro__frame">' . do_shortcode( $media->embed ) . '</div>';
			case MediaSource::PRESTO:
				return '<div class="rooster-lms-course-intro__frame">' . do_shortcode( '[presto_player id="' . absint( $media->ref ) . '"]' ) . '</div>';
			case MediaSource::VDOCIPHER:
				return '<div class="rooster-lms-course-intro__frame">' . do_shortcode( '[vdo id="' . esc_attr( $media->ref ) . '"]' ) . '</div>';
		}
		return '';
	}

	private static function native( Media $media, string $src, string $label ): string {
		$tag    = MediaKind::AUDIO === $media->kind ? 'audio' : 'video';
		$poster = null !== $media->poster_id ? (string) wp_get_attachment_image_url( $media->poster_id, 'large' ) : '';
		$tracks = '';
		$list   = Services::media_repo()->tracks( $media->id );
		if ( array() !== $list ) {
			_prime_post_caches( array_map( static fn( $t ): int => $t->attachment_id, $list ), false, false );
		}
		foreach ( $list as $i => $track ) {
			$url = (string) wp_get_attachment_url( $track->attachment_id );
			if ( '' === $url ) {
				continue;
			}
			$kind    = TrackKind::CHAPTERS === $track->kind ? 'chapters' : ( TrackKind::SUBTITLES === $track->kind ? 'subtitles' : 'captions' );
			$tracks .= '<track kind="' . esc_attr( $kind ) . '" src="' . esc_url( $url ) . '" srclang="' . esc_attr( $track->lang ) . '" label="' . esc_attr( '' !== $track->label ? $track->label : $track->lang ) . '"' . ( 0 === $i ? ' default' : '' ) . '>';
		}
		$download = 0 === ( $media->flags & Media::FLAG_DOWNLOAD ) ? ' controlslist="nodownload"' : '';
		return '<' . $tag . ' class="rooster-lms-course-intro__player" controls preload="metadata" playsinline src="' . esc_url( $src ) . '"'
			. ( '' !== $poster && 'video' === $tag ? ' poster="' . esc_url( $poster ) . '"' : '' ) . $download . ' aria-label="' . esc_attr( $label ) . '">'
			. $tracks . '</' . $tag . '>';
	}

	private static function frame( string $src, string $label ): string {
		return '<div class="rooster-lms-course-intro__frame"><iframe src="' . esc_url( $src, array( 'https' ) ) . '" title="' . esc_attr( $label ) . '" loading="lazy" allow="autoplay; fullscreen; picture-in-picture; encrypted-media" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe></div>';
	}

	public static function youtube_embed( string $url ): ?string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return null;
		}
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		$path  = (string) ( $parts['path'] ?? '' );
		$video = '';
		if ( str_ends_with( $host, 'youtu.be' ) ) {
			$video = trim( $path, '/' );
		} else {
			parse_str( (string) ( $parts['query'] ?? '' ), $query );
			if ( isset( $query['v'] ) && is_string( $query['v'] ) ) {
				$video = $query['v'];
			} elseif ( 1 === preg_match( '#/(?:embed|shorts|live|v)/([^/?]+)#', $path, $m ) ) {
				$video = $m[1];
			}
		}
		return 1 === preg_match( '/^[A-Za-z0-9_-]{6,20}$/', $video ) ? 'https://www.youtube-nocookie.com/embed/' . $video : null;
	}

	public static function vimeo_embed( string $url ): ?string {
		if ( 1 !== preg_match( '#vimeo\.com/(?:video/|channels/[^/]+/|groups/[^/]+/videos/)?(\d{3,12})(?:/([0-9a-f]{6,20}))?#i', $url, $m ) ) {
			return null;
		}
		return 'https://player.vimeo.com/video/' . $m[1] . ( isset( $m[2] ) && '' !== $m[2] ? '?h=' . strtolower( $m[2] ) : '' );
	}

	private static function post( int $course_id, ?\WP_Block $block ): int {
		$post_id = null !== $block && isset( $block->context['postId'] ) ? absint( $block->context['postId'] ) : (int) get_the_ID();
		if ( $post_id > 0 && PostTypes::COURSE === get_post_type( $post_id ) && Services::courses()->resolve_post( $post_id ) === $course_id ) {
			return $post_id;
		}
		$course = Services::course_repo()->get( $course_id );
		return null === $course ? 0 : $course->home_post_id;
	}

	private static function title( int $course_id, ?\WP_Block $block ): string {
		$post = self::post( $course_id, $block );
		return $post > 0 ? wp_strip_all_tags( get_the_title( $post ) ) : '';
	}

	public static function shortcode( $atts = array() ): string {
		return \RoosterLMS\Display\DisplayModule::shortcode( self::NAME, self::SHORTCODE, self::SHORTCODE_ATTRS, $atts );
	}
}
