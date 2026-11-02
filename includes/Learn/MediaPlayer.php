<?php

namespace RoosterLMS\Learn;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Learner;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Content\Item;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Media\EmbedPolicy;
use RoosterLMS\Media\Media;
use RoosterLMS\Media\MediaKind;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaProgressService;
use RoosterLMS\Media\MediaRole;
use RoosterLMS\Media\MediaSettings;
use RoosterLMS\Media\MediaSource;
use RoosterLMS\Media\MediaTrack;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\Routing\Urls;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class MediaPlayer {

	public const NAME = 'lesson-media';

	public const SHORTCODE = 'rooster_lms_lesson_media';

	public static function attributes( array $attributes ): array {
		return array( 'lessonPost' => isset( $attributes['lessonPost'] ) ? max( 0, (int) $attributes['lessonPost'] ) : 0 );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a       = self::attributes( $attributes );
		$item_id = Context::item_id( $a, $block );
		$item    = $item_id > 0 ? ( Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null ) : null;
		if ( null === $item ) {
			return '';
		}
		LessonExtras::rendered( self::NAME, $item->id );
		$media = Services::media_repo()->for_owner( MediaOwner::UNIT, $item->unit_id, MediaRole::PRIMARY );
		if ( null === $media ) {
			return '';
		}
		$user = get_current_user_id();
		$open = Services::gate()->can_open_item( $user, $item->id );
		if ( ! $open->allowed ) {
			return '';
		}
		return self::player( $item, $media, $user, $open->reason->is_staff(), $block );
	}

	public static function player( Item $item, Media $media, int $user, bool $staff, ?\WP_Block $block ): string {
		$attrs = array(
			'data-kind'   => $media->kind->slug(),
			'data-source' => $media->source->slug(),
		);
		$pro   = self::pro_player( $media, $user );
		if ( '' === $pro && ! Services::media()->usable( $media ) ) {
			$text = $staff
				? __( 'Learners cannot play this media: its player (a plugin or a shortcode) is not available on this site, or the lesson\'s author may not use shortcodes.', 'rooster-lms' )
				: __( 'This media is not available right now.', 'rooster-lms' );
			return '<div ' . Markup::wrapper( self::NAME, $block, $attrs + array( 'data-state' => 'unavailable' ) ) . '>' . Ui::notice( $text, $staff ? 'warning' : '' ) . '</div>';
		}
		$learner   = ! $staff && $user > 0 && Learner::is_enrolled( $user, $item->course_id );
		$trackable = MediaProgressService::trackable( $media );
		$measure   = Services::media_progress()->measure( $media );
		$progress  = array(
			'position_sec' => 0,
			'max_percent'  => 0,
			'pages_seen'   => 0,
		);
		$done      = false;
		if ( $learner ) {
			try {
				$progress = Services::media_progress()->get( $user, $item->id );
			} catch ( DomainError $e ) {
				$learner = false;
			}
			$done = ProgressStatus::COMPLETED === ( Learner::item_statuses( $user, $item->course_id )[ $item->id ] ?? ProgressStatus::NOT_STARTED );
		}
		$track  = $learner && $trackable;
		$player = '' !== $pro ? '<div class="rooster-lms-lesson-media__embed">' . $pro . '</div>' : self::markup( $media, self::title( $item ), (int) $progress['position_sec'] );
		if ( '' === $player ) {
			return '';
		}
		$required = $media->completes() ? (int) $media->required_percent : 0;
		$config   = Front::config(
			array(
				'item'         => $item->id,
				'kind'         => $media->kind->slug(),
				'source'       => $media->source->slug(),
				'track'        => $track,
				'beat'         => MediaSettings::HEARTBEAT_SEC,
				'position'     => (int) $progress['position_sec'],
				'percent'      => (int) $progress['max_percent'],
				'pagesSeen'    => (int) $progress['pages_seen'],
				'pages'        => MediaKind::PDF === $media->kind ? (int) ( $media->pages ?? 0 ) : 0,
				'required'     => $required,
				'lengthKnown'  => null !== $measure,
				'done'         => $done,
				'nextUrl'      => $learner && 0 !== ( $media->flags & Media::FLAG_AUTOPLAY_NEXT ) ? Urls::next_item_url( $item->course_id, $item->id ) : '',
				'i18n'         => self::texts(),
			)
		);
		Front::enqueue( self::NAME );
		$status = $learner ? self::status( $media, $trackable, null !== $measure, (int) $progress['max_percent'], (int) $progress['pages_seen'], $done ) : '';
		return '<div ' . Markup::wrapper( self::NAME, $block, $attrs + array( 'data-rl-media' => (string) wp_json_encode( $config ), 'data-state' => $done ? 'done' : 'ready' ) ) . '>'
			. $player . $status . '<span class="screen-reader-text" aria-live="polite" data-rl-media-say></span></div>';
	}

	public static function intro( $html, $media = null, $title = '' ) {
		if ( ( is_string( $html ) && '' !== $html ) || ! $media instanceof Media ) {
			return $html;
		}
		/* translators: %s: course title. */
		$label = sprintf( __( 'Intro video: %s', 'rooster-lms' ), is_string( $title ) ? $title : '' );
		$pro   = self::pro_player( $media, get_current_user_id() );
		if ( '' === $pro && ! Services::media()->usable( $media ) ) {
			return '';
		}
		$player = '' !== $pro ? '<div class="rooster-lms-lesson-media__embed">' . $pro . '</div>' : self::markup( $media, $label, 0, false );
		if ( '' === $player ) {
			return '';
		}
		Front::enqueue_style( self::NAME );
		return '<div class="rooster-lms rooster-lms-lesson-media rooster-lms-lesson-media--intro" data-kind="' . esc_attr( $media->kind->slug() ) . '" data-source="' . esc_attr( $media->source->slug() ) . '"' . Markup::ui_attr( 'lesson-media/intro' ) . '>' . $player . '</div>';
	}

	public static function pro_player( Media $media, int $user ): string {
		if ( ! in_array( $media->source, array( MediaSource::PRESTO, MediaSource::VDOCIPHER ), true ) ) {
			return '';
		}
		$html = apply_filters( 'rooster_lms_media_player_html', '', $media, $user );
		return is_string( $html ) ? trim( $html ) : '';
	}

	public static function status( Media $media, bool $trackable, bool $known, int $percent, int $pages, bool $done ): string {
		$required = $media->completes() ? (int) $media->required_percent : 0;
		if ( $done ) {
			$text = __( 'You have completed this lesson.', 'rooster-lms' );
		} elseif ( ! $trackable ) {
			$text = __( 'This player does not report your progress: mark the lesson as complete when you have finished.', 'rooster-lms' );
		} elseif ( ! $known ) {
			$text = MediaKind::PDF === $media->kind
				? __( 'The number of pages of this document is not known: mark the lesson as complete when you have read it.', 'rooster-lms' )
				: __( 'The length of this media is not known: mark the lesson as complete when you have finished.', 'rooster-lms' );
		} else {
			$text = self::progress_text( $media, $percent, $pages, $required );
		}
		$bar = $trackable && $known && ! $done
			? '<div class="rooster-lms-progress rooster-lms-lesson-media__bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . esc_attr( (string) $percent ) . '" aria-label="' . esc_attr__( 'Media progress', 'rooster-lms' ) . '" data-rl-media-bar><span class="rooster-lms-progress__fill" style="width:' . esc_attr( $percent . '%' ) . '"></span>'
				. ( $required > 0 && $required < 100 ? '<span class="rooster-lms-lesson-media__mark" style="left:' . esc_attr( $required . '%' ) . '" aria-hidden="true"></span>' : '' ) . '</div>'
			: '';
		return '<div class="rooster-lms-lesson-media__status">' . $bar . '<p class="rooster-lms-lesson-media__text" data-rl-media-status>' . esc_html( $text ) . '</p></div>';
	}

	public static function progress_text( Media $media, int $percent, int $pages, int $required ): string {
		if ( MediaKind::PDF === $media->kind ) {
			$total = (int) ( $media->pages ?? 0 );
			/* translators: 1: pages read, 2: pages of the document. */
			$text = sprintf( __( 'Read %1$s of %2$s pages.', 'rooster-lms' ), Format::number( min( $pages, $total ) ), Format::number( $total ) );
			if ( 100 <= $required ) {
				$text .= ' ' . __( 'Open every page to complete the lesson.', 'rooster-lms' );
			} elseif ( $required > 0 ) {
				/* translators: %s: a percentage. */
				$text .= ' ' . sprintf( __( 'Read %s of the pages to complete the lesson.', 'rooster-lms' ), Format::percent( $required ) );
			}
			return $text;
		}
		$text = MediaKind::AUDIO === $media->kind
			/* translators: %s: a percentage. */
			? sprintf( __( 'Listened to %s.', 'rooster-lms' ), Format::percent( $percent ) )
			/* translators: %s: a percentage. */
			: sprintf( __( 'Watched %s.', 'rooster-lms' ), Format::percent( $percent ) );
		if ( $required > 0 ) {
			/* translators: %s: a percentage. */
			$text .= ' ' . sprintf( __( '%s needed to complete the lesson.', 'rooster-lms' ), Format::percent( $required ) );
		}
		return $text;
	}

	public static function markup( Media $media, string $title, int $position, bool $api = true ): string {
		$download = 0 !== ( $media->flags & Media::FLAG_DOWNLOAD );
		$src      = self::src( $media );
		if ( MediaKind::PDF === $media->kind ) {
			return '' === $src ? '' : self::pdf( $media, $src, $title, $download );
		}
		switch ( $media->source ) {
			case MediaSource::FILE:
			case MediaSource::EXTERNAL:
				return '' === $src ? '' : self::native( $media, $src, $title, $download );
			case MediaSource::YOUTUBE:
				$id = self::youtube_id( $media->url );
				if ( '' === $id ) {
					return '';
				}
				$url = ! $api ? 'https://www.youtube-nocookie.com/embed/' . rawurlencode( $id ) : add_query_arg(
					array(
						'enablejsapi'    => 1,
						'rel'            => 0,
						'modestbranding' => 1,
						'playsinline'    => 1,
						'start'          => max( 0, $position ),
						'origin'         => rawurlencode( home_url() ),
					),
					'https://www.youtube-nocookie.com/embed/' . rawurlencode( $id )
				);
				return self::frame( $url, $title, 'youtube', $media );
			case MediaSource::VIMEO:
				list( $id, $hash ) = self::vimeo_id( $media->url );
				if ( '' === $id ) {
					return '';
				}
				$args = array( 'dnt' => 1 );
				if ( '' !== $hash ) {
					$args['h'] = $hash;
				}
				$url = add_query_arg( $args, 'https://player.vimeo.com/video/' . rawurlencode( $id ) ) . ( $position > 0 ? '#t=' . $position . 's' : '' );
				return self::frame( $url, $title, 'vimeo', $media );
			case MediaSource::EMBED:
				return '' === trim( $media->embed ) ? '' : '<div class="rooster-lms-lesson-media__embed">' . $media->embed . '</div>';
			case MediaSource::SHORTCODE:
				return '<div class="rooster-lms-lesson-media__embed">' . do_shortcode( $media->embed ) . '</div>';
			case MediaSource::PRESTO:
				return '<div class="rooster-lms-lesson-media__embed">' . do_shortcode( '[presto_player id="' . absint( $media->ref ) . '"]' ) . '</div>';
			case MediaSource::VDOCIPHER:
				return '<div class="rooster-lms-lesson-media__embed">' . do_shortcode( '[vdo id="' . esc_attr( sanitize_text_field( $media->ref ) ) . '"]' ) . '</div>';
		}
		return '';
	}

	private static function native( Media $media, string $src, string $title, bool $download ): string {
		$tag    = MediaKind::AUDIO === $media->kind ? 'audio' : 'video';
		$type   = self::mime( $media, $src );
		$attrs  = array(
			'controls'           => true,
			'preload'            => 'metadata',
			'class'              => 'rooster-lms-lesson-media__' . $tag,
			'aria-label'         => $title,
			'data-rl-media-el'   => '1',
			'controlslist'       => $download ? false : 'nodownload',
			'playsinline'        => 'video' === $tag ? true : false,
			'poster'             => 'video' === $tag && null !== $media->poster_id ? (string) wp_get_attachment_url( $media->poster_id ) : false,
			'crossorigin'        => false,
		);
		$tracks = '';
		foreach ( Services::media_repo()->tracks( $media->id ) as $t ) {
			$tracks .= self::track( $t );
		}
		$html  = '<' . $tag . Ui::attrs( $attrs ) . '>';
		$html .= '<source src="' . esc_url( $src ) . '"' . ( '' !== $type ? ' type="' . esc_attr( $type ) . '"' : '' ) . ' />';
		$html .= $tracks;
		$html .= '<p>' . esc_html__( 'Your browser cannot play this media.', 'rooster-lms' ) . ( $download ? ' <a href="' . esc_url( $src ) . '">' . esc_html__( 'Download it', 'rooster-lms' ) . '</a>' : '' ) . '</p>';
		$html .= '</' . $tag . '>';
		$frame = 'video' === $tag ? '<div class="rooster-lms-lesson-media__frame' . ( null !== $media->width ? '' : ' is-fluid' ) . '"' . ( null !== $media->width ? ' style="max-width:' . esc_attr( $media->width . 'px' ) . '"' : '' ) . '>' . $html . '</div>' : $html;
		if ( $download ) {
			$frame .= '<p class="rooster-lms-lesson-media__download"><a class="rooster-lms-button rooster-lms-button--outline rooster-lms-button--sm" href="' . esc_url( $src ) . '" download>' . esc_html__( 'Download', 'rooster-lms' ) . '</a></p>';
		}
		return $frame;
	}

	private static function track( MediaTrack $t ): string {
		$src = (string) wp_get_attachment_url( $t->attachment_id );
		if ( '' === $src ) {
			return '';
		}
		$label = '' !== $t->label ? $t->label : ( '' !== $t->lang ? $t->lang : __( 'Captions', 'rooster-lms' ) );
		return '<track' . Ui::attrs(
			array(
				'kind'    => $t->kind->slug(),
				'src'     => $src,
				'srclang' => '' !== $t->lang ? $t->lang : false,
				'label'   => $label,
			)
		) . ' />';
	}

	private static function frame( string $url, string $title, string $provider, Media $media ): string {
		return '<div class="rooster-lms-lesson-media__frame is-fluid"' . ( null !== $media->width ? ' style="max-width:' . esc_attr( $media->width . 'px' ) . '"' : '' ) . '><iframe' . Ui::attrs(
			array(
				'src'              => $url,
				'title'            => $title,
				'allow'            => 'autoplay; fullscreen; picture-in-picture; encrypted-media',
				'allowfullscreen'  => true,
				'loading'          => 'lazy',
				'referrerpolicy'   => 'strict-origin-when-cross-origin',
				'data-rl-media-el' => $provider,
			)
		) . '></iframe></div>';
	}

	private static function pdf( Media $media, string $src, string $title, bool $download ): string {
		$pages = (int) ( $media->pages ?? 0 );
		$max   = $pages > 0 ? $pages : MediaProgressService::MAX_PAGES;
		$id    = 'rl-pdf-' . $media->id;
		$bar   = '<div class="rooster-lms-lesson-media__pdfbar" role="toolbar" aria-label="' . esc_attr__( 'Pages', 'rooster-lms' ) . '" aria-controls="' . esc_attr( $id ) . '">'
			. Ui::button( __( 'Previous page', 'rooster-lms' ), 'outline', array( 'size' => 'sm', 'data-rl-pdf' => 'prev' ) )
			. '<label class="rooster-lms-lesson-media__page"><span>' . esc_html__( 'Page', 'rooster-lms' ) . '</span> <input class="rooster-lms-input" type="number" min="1" max="' . esc_attr( (string) $max ) . '" value="1" inputmode="numeric" data-rl-pdf="page" />'
			. ( $pages > 0
				/* translators: %s: number of pages. */
				? ' <span>' . esc_html( sprintf( __( 'of %s', 'rooster-lms' ), Format::number( $pages ) ) ) . '</span>'
				: '' )
			. '</label>'
			. Ui::button( __( 'Next page', 'rooster-lms' ), 'outline', array( 'size' => 'sm', 'data-rl-pdf' => 'next' ) )
			. ( $download ? '<a class="rooster-lms-button rooster-lms-button--ghost rooster-lms-button--sm" href="' . esc_url( $src ) . '" download>' . esc_html__( 'Download', 'rooster-lms' ) . '</a>' : '' )
			. '</div>';
		$frame = '<iframe' . Ui::attrs(
			array(
				'id'               => $id,
				'class'            => 'rooster-lms-lesson-media__pdf',
				'src'              => $src . '#page=1',
				'title'            => $title,
				'loading'          => 'lazy',
				'data-rl-media-el' => 'pdf',
				'data-src'         => $src,
			)
		) . '></iframe>';
		return $bar . '<div class="rooster-lms-lesson-media__frame is-pdf">' . $frame . '</div>'
			. '<p class="rooster-lms-field__help">' . esc_html__( 'Move through the document with the page buttons above: each page you open counts as read.', 'rooster-lms' ) . '</p>';
	}

	public static function src( Media $media ): string {
		if ( MediaSource::FILE === $media->source && null !== $media->attachment_id ) {
			return (string) wp_get_attachment_url( $media->attachment_id );
		}
		if ( MediaSource::EXTERNAL === $media->source ) {
			return (string) EmbedPolicy::url( $media->url );
		}
		return '';
	}

	private static function mime( Media $media, string $src ): string {
		if ( null !== $media->attachment_id ) {
			return (string) get_post_mime_type( $media->attachment_id );
		}
		$check = wp_check_filetype( (string) wp_parse_url( $src, PHP_URL_PATH ) );
		return is_string( $check['type'] ?? null ) ? $check['type'] : '';
	}

	public static function youtube_id( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		$path = (string) ( $parts['path'] ?? '' );
		$id   = '';
		if ( str_ends_with( $host, 'youtu.be' ) ) {
			$id = trim( $path, '/' );
		} else {
			parse_str( (string) ( $parts['query'] ?? '' ), $query );
			$id = is_string( $query['v'] ?? null ) ? $query['v'] : '';
			if ( '' === $id && preg_match( '#^/(?:embed|shorts|live|v)/([^/?]+)#', $path, $m ) ) {
				$id = $m[1];
			}
		}
		return 1 === preg_match( '/^[A-Za-z0-9_-]{6,20}$/', $id ) ? $id : '';
	}

	public static function vimeo_id( string $url ): array {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return array( '', '' );
		}
		$path = (string) ( $parts['path'] ?? '' );
		if ( ! preg_match( '#/(?:video/)?(\d{4,12})(?:/([0-9a-f]{6,20}))?#', $path, $m ) ) {
			return array( '', '' );
		}
		parse_str( (string) ( $parts['query'] ?? '' ), $query );
		$hash = $m[2] ?? '';
		if ( '' === $hash && is_string( $query['h'] ?? null ) && 1 === preg_match( '/^[0-9a-f]{6,20}$/', $query['h'] ) ) {
			$hash = $query['h'];
		}
		return array( $m[1], $hash );
	}

	private static function title( Item $item ): string {
		$post  = (int) ( Services::posts()->for_objects( \RoosterLMS\Content\ObjectType::UNIT, array( $item->unit_id ) )[ $item->unit_id ] ?? 0 );
		$title = $post > 0 ? wp_strip_all_tags( Services::posts()->title( $post ) ) : '';
		return '' !== $title ? $title : __( 'Lesson media', 'rooster-lms' );
	}

	public static function texts(): array {
		return array(
			/* translators: {p}: a percentage; keep the braces. */
			'watched'   => __( 'Watched {p}.', 'rooster-lms' ),
			/* translators: {p}: a percentage; keep the braces. */
			'listened'  => __( 'Listened to {p}.', 'rooster-lms' ),
			/* translators: {r}: a percentage; keep the braces. */
			'needed'    => __( '{r} needed to complete the lesson.', 'rooster-lms' ),
			/* translators: {n}: pages read, {t}: pages of the document; keep the braces. */
			'read'      => __( 'Read {n} of {t} pages.', 'rooster-lms' ),
			'readAll'   => __( 'Open every page to complete the lesson.', 'rooster-lms' ),
			/* translators: {r}: a percentage; keep the braces. */
			'readSome'  => __( 'Read {r} of the pages to complete the lesson.', 'rooster-lms' ),
			'completed' => __( 'You have completed this lesson.', 'rooster-lms' ),
			'done'      => __( 'Completed', 'rooster-lms' ),
			'failed'    => __( 'Your progress could not be saved. It will be sent again.', 'rooster-lms' ),
		);
	}
}
