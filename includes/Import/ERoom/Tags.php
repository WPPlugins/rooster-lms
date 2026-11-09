<?php

namespace RoosterLMS\Import\ERoom;

use RoosterLMS\Domain\Services;
use RoosterLMS\Import\Ledger;
use RoosterLMS\Live\ERoom\ERoom;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\SessionState;

defined( 'ABSPATH' ) || exit;

final class Tags {

	public const SINGLE = array( 'stm_zoom_conference', 'stm_zoom_webinar', 'stm_google_meet_conference', 'stm_google_meet_webinar', 'stm_microsoft_teams_conference', 'stm_microsoft_teams_webinar' );

	public const GRID = array( 'stm_zoom_conference_grid', 'stm_google_conference_grid', 'stm_teams_conference_grid' );

	public const WPBAKERY = 'stm_zoom_meeting';

	public const WIDGETS = array(
		'stm_zoom_meeting'       => 'meeting_id',
		'stm_zoom_webinar'       => 'webinar_id',
		'stm_zoom_meetings_grid' => '',
	);

	public const WIDGET_ONE  = 'rooster-lms-live-session';
	public const WIDGET_GRID = 'rooster-lms-live-sessions';

	public const OPTION = 'rooster_lms_eroom_tags';

	public const SOURCES = array( ERoomSource::ID, \RoosterLMS\Import\MasterStudy\Schema::SOURCE );

	private static bool $registered = false;

	private static array $sessions = array();

	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'init', array( self::class, 'add_shortcodes' ), 99 );
		add_action( 'rooster_lms_import_finished', array( self::class, 'import_finished' ), 10, 3 );
	}

	public static function imported(): bool {
		$all = wp_load_alloptions();
		return ! empty( $all[ self::OPTION ] );
	}

	public static function import_finished( $run_id, $source, $status ): void {
		if ( ! in_array( $source, self::SOURCES, true ) ) {
			return;
		}
		if ( 'done' === $status || ( 'failed' === $status && true === Services::runs()->get( (int) $run_id )?->ended_with_errors() ) ) {
			if ( ! self::imported() ) {
				update_option( self::OPTION, 1, true );
			}
			return;
		}
		if ( 'undone' !== $status ) {
			return;
		}
		foreach ( self::SOURCES as $id ) {
			if ( null !== Services::imports()->finished( $id ) ) {
				return;
			}
		}
		delete_option( self::OPTION );
	}

	public static function add_shortcodes(): array {
		if ( ! self::imported() || ERoom::active() ) {
			return array();
		}
		$added = array();
		foreach ( array_merge( self::SINGLE, self::GRID ) as $tag ) {
			if ( ! shortcode_exists( $tag ) ) {
				add_shortcode( $tag, array( self::class, 'render' ) );
				$added[] = $tag;
			}
		}
		return $added;
	}

	public static function remove_shortcodes(): void {
		global $shortcode_tags;
		foreach ( array_merge( self::SINGLE, self::GRID ) as $tag ) {
			if ( isset( $shortcode_tags[ $tag ] ) && array( self::class, 'render' ) === $shortcode_tags[ $tag ] ) {
				remove_shortcode( $tag );
			}
		}
		self::$sessions = array();
	}

	public static function render( $atts, $content = '', $tag = '' ): string {
		unset( $content );
		$replacement = self::replacement( (string) $tag, is_array( $atts ) ? $atts : array() );
		return null === $replacement ? '' : (string) do_shortcode( $replacement );
	}

	public static function replacement( string $tag, array $atts ): ?string {
		if ( in_array( $tag, self::GRID, true ) ) {
			return self::grid( $atts['count'] ?? 3 );
		}
		if ( ! in_array( $tag, self::SINGLE, true ) ) {
			return null;
		}
		$session = self::session_of( (int) ( $atts['post_id'] ?? 0 ) );
		return $session > 0 ? '[rooster_lms_live_session id="' . $session . '"]' : null;
	}

	private static function grid( $count ): string {
		$count = max( 1, min( 50, is_numeric( $count ) ? (int) $count : 3 ) );
		return '[rooster_lms_live_sessions layout="grid" scope="all" count="' . $count . '"]';
	}

	public static function session_of( int $post_id ): int {
		if ( $post_id <= 0 ) {
			return 0;
		}
		if ( isset( self::$sessions[ $post_id ] ) ) {
			return self::$sessions[ $post_id ];
		}
		$repo    = Services::live_session_repo();
		$entry   = ( new Ledger( ERoomSource::ID ) )->get_many( 'meeting', array( (string) $post_id ) )[ (string) $post_id ] ?? null;
		$session = null !== $entry ? $repo->get( $entry->object_id ) : null;
		if ( null === $session ) {
			$session = $repo->by_eroom_post( $post_id );
		}
		$id                         = null !== $session && SessionState::TRASHED !== $session->state && ProviderKey::EROOM !== $session->provider ? $session->id : 0;
		self::$sessions[ $post_id ] = $id;
		return $id;
	}

	public static function forget(): void {
		self::$sessions = array();
	}

	public static function has_any( string $text ): bool {
		foreach ( array_merge( self::SINGLE, self::GRID, array( self::WPBAKERY ) ) as $tag ) {
			if ( str_contains( $text, '[' . $tag ) ) {
				return true;
			}
		}
		return false;
	}

	public static function transform( string $text, array &$stats ): string {
		if ( ! self::has_any( $text ) ) {
			return $text;
		}
		$tags  = array_merge( self::SINGLE, self::GRID, array( self::WPBAKERY ) );
		$regex = get_shortcode_regex( $tags );
		$out   = preg_replace_callback(
			'/' . $regex . '/',
			static function ( array $m ) use ( &$stats ): string {
				if ( '[' === $m[1] && ']' === $m[6] ) {
					return $m[0];
				}
				$tag = (string) $m[2];
				if ( self::WPBAKERY === $tag ) {
					$stats['wpbakery'] = ( $stats['wpbakery'] ?? 0 ) + 1;
					return $m[0];
				}
				$atts        = shortcode_parse_atts( (string) $m[3] );
				$replacement = self::replacement( $tag, is_array( $atts ) ? $atts : array() );
				if ( null === $replacement ) {
					$stats['kept'] = ( $stats['kept'] ?? 0 ) + 1;
					return $m[0];
				}
				$key           = in_array( $tag, self::GRID, true ) ? 'grids' : 'replaced';
				$stats[ $key ] = ( $stats[ $key ] ?? 0 ) + 1;
				return $m[1] . $replacement . $m[6];
			},
			$text
		);
		return is_string( $out ) ? $out : $text;
	}

	public static function elementor( string $json, array &$stats ): string {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return $json;
		}
		$changed = false;
		$data    = self::walk( $data, $stats, $changed );
		if ( ! $changed ) {
			return $json;
		}
		$out = wp_json_encode( $data );
		return is_string( $out ) ? $out : $json;
	}

	private static function walk( array $node, array &$stats, bool &$changed ): array {
		if ( isset( $node['widgetType'] ) && is_string( $node['widgetType'] ) && array_key_exists( $node['widgetType'], self::WIDGETS ) ) {
			$settings = is_array( $node['settings'] ?? null ) ? $node['settings'] : array();
			$field    = self::WIDGETS[ $node['widgetType'] ];
			if ( '' === $field ) {
				$node['widgetType'] = self::WIDGET_GRID;
				$node['settings']   = array(
					'layout' => 'grid',
					'scope'  => 'all',
					'count'  => max( 1, min( 50, is_numeric( $settings['count'] ?? null ) ? (int) $settings['count'] : 3 ) ),
				);
				$stats['widgets']   = ( $stats['widgets'] ?? 0 ) + 1;
				$changed            = true;
			} else {
				$session = self::session_of( is_numeric( $settings[ $field ] ?? null ) ? (int) $settings[ $field ] : 0 );
				if ( $session > 0 ) {
					$node['widgetType'] = self::WIDGET_ONE;
					$node['settings']   = array(
						'sessionId' => $session,
						'show'      => 'session',
					);
					$stats['widgets']   = ( $stats['widgets'] ?? 0 ) + 1;
					$changed            = true;
				} else {
					$stats['widgets_kept'] = ( $stats['widgets_kept'] ?? 0 ) + 1;
				}
			}
			return $node;
		}
		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) ) {
				$node[ $key ] = self::walk( $value, $stats, $changed );
			} elseif ( is_string( $value ) && self::has_any( $value ) ) {
				$new = self::transform( $value, $stats );
				if ( $new !== $value ) {
					$node[ $key ] = $new;
					$changed      = true;
				}
			}
		}
		return $node;
	}

	public static function widgets_in( string $json ): array {
		$out = array();
		foreach ( array_keys( self::WIDGETS ) as $type ) {
			$n = substr_count( $json, '"widgetType":"' . $type . '"' );
			if ( $n > 0 ) {
				$out[ $type ] = $n;
			}
		}
		return $out;
	}
}
