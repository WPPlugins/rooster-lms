<?php

namespace RoosterLMS\Earlier;

use RoosterLMS\Account\Announcement;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Live\PhaseService;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\SessionState;

defined( 'ABSPATH' ) || exit;

final class EarlierMessages {

	public const SUBJECT_MAX = 190;

	public const BODY_MAX = 5000;

	public const PLACEHOLDERS = array( '{first_name}', '{title}', '{course}', '{when}', '{site}' );

	public static function defaults( Target $target, string $lang ): array {
		return Switcher::with(
			$lang,
			static function () use ( $target ): array {
				if ( $target->is_lesson() ) {
					return array(
						/* translators: {title} is replaced with the lesson's title: keep it as it is. */
						'subject' => __( 'A new lesson: {title}', 'rooster-lms' ),
						/* translators: {first_name}, {course}, {title} and {when} are replaced with the recipient's first name, the course, the lesson and its date: keep them as they are. */
						'body'    => __( "Hello {first_name},\n\nA new lesson of {course} is open: {title}.\nWhen: {when}\n\nBook your place while there is room.", 'rooster-lms' ),
					);
				}
				return array(
					/* translators: {title} is replaced with the course's title: keep it as it is. */
					'subject' => __( 'A new course for you: {title}', 'rooster-lms' ),
					/* translators: {first_name} and {title} are replaced with the recipient's first name and the course: keep them as they are. */
					'body'    => __( "Hello {first_name},\n\nA new course related to the ones you attended is open: {title}.\n\nHave a look and book your place.", 'rooster-lms' ),
				);
			}
		);
	}

	public static function languages(): array {
		$all = Names::languages();
		return Providers::current()->supports_strings() && count( $all ) > 1 ? $all : array( Names::default_language() );
	}

	public static function clean( Target $target, $texts ): array {
		$texts = is_array( $texts ) ? $texts : array();
		$langs = self::languages();
		$out   = array();
		foreach ( $langs as $lang ) {
			$out[ $lang ] = self::defaults( $target, $lang );
		}
		foreach ( $texts as $code => $text ) {
			$lang = Names::match( (string) $code );
			$lang = in_array( $lang, $langs, true ) ? $lang : $langs[0];
			if ( ! is_array( $text ) ) {
				continue;
			}
			$subject = mb_substr( trim( sanitize_text_field( (string) ( $text['subject'] ?? '' ) ) ), 0, self::SUBJECT_MAX );
			$body    = mb_substr( trim( str_replace( "\r", '', sanitize_textarea_field( (string) ( $text['body'] ?? '' ) ) ) ), 0, self::BODY_MAX );
			if ( '' !== $subject ) {
				$out[ $lang ]['subject'] = $subject;
			}
			if ( '' !== $body ) {
				$out[ $lang ]['body'] = $body;
			}
		}
		return $out;
	}

	public static function store_translations( Announcement $a, Target $target, array $texts ): void {
		$strings = Services::strings();
		$done    = false;
		foreach ( $texts as $lang => $text ) {
			if ( $lang === $a->lang || Strings::writes_stored( $lang ) || self::same( $text, self::defaults( $target, $lang ) ) ) {
				continue;
			}
			if ( ! $done ) {
				$strings->register( TextObject::ANNOUNCEMENT, $a->id, $a->title, 'title' );
				$strings->register( TextObject::ANNOUNCEMENT, $a->id, $a->body, 'body' );
				$done = true;
			}
			$strings->save_translation( TextObject::ANNOUNCEMENT, $a->id, $a->title, $lang, $text['subject'], Actor::system(), 'title', true );
			$strings->save_translation( TextObject::ANNOUNCEMENT, $a->id, $a->body, $lang, $text['body'], Actor::system(), 'body', true );
		}
	}

	public static function for_language( Announcement $a, Target $target, string $lang ): array {
		$base = array(
			'subject' => $a->title,
			'body'    => $a->body,
		);
		if ( $lang !== $a->lang && Strings::via_plugin( TextObject::ANNOUNCEMENT, 'body' ) && Providers::current()->supports_strings() ) {
			$found = Services::strings()->translate_fields(
				TextObject::ANNOUNCEMENT,
				$a->id,
				array(
					'title' => $a->title,
					'body'  => $a->body,
				),
				$lang
			);
			if ( $found['title'] !== $a->title || $found['body'] !== $a->body ) {
				return array(
					'subject' => $found['title'],
					'body'    => $found['body'],
				);
			}
		}
		if ( $lang !== $a->lang && self::same( $base, self::defaults( $target, '' !== $a->lang ? $a->lang : Names::default_language() ) ) ) {
			return self::defaults( $target, $lang );
		}
		return $base;
	}

	public static function values( Target $target, \WP_User $user, string $lang ): array {
		$course = (string) ( Services::posts()->titles( ObjectType::COURSE, array( $target->course_id() ), $lang )[ $target->course_id() ]['title'] ?? '' );
		$title  = $course;
		$when   = '';
		if ( $target->is_lesson() ) {
			$title = (string) ( Services::posts()->titles( ObjectType::UNIT, array( $target->unit_id ), $lang )[ $target->unit_id ]['title'] ?? $course );
			$when  = self::when( $target );
		}
		return array(
			'{first_name}' => \RoosterLMS\I18n\Greeting::name( '' !== (string) $user->first_name ? (string) $user->first_name : (string) $user->display_name, $lang ),
			'{title}'      => $title,
			'{course}'     => $course,
			'{when}'       => '' !== $when ? $when : __( 'Date to be announced', 'rooster-lms' ),
			'{site}'       => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
		);
	}

	public static function fill( string $text, array $values ): string {
		$out = strtr( $text, $values );
		return '' === ( $values['{first_name}'] ?? 'x' ) ? (string) preg_replace( '/[ \t]+([,!.])/u', '$1', $out ) : $out;
	}

	public static function when( Target $target ): string {
		$now = PhaseService::now();
		foreach ( Services::live_session_repo()->for_unit( $target->unit_id ) as $session ) {
			if ( Placement::LESSON !== $session->placement || SessionState::ACTIVE !== $session->state ) {
				continue;
			}
			$next = Services::live_session_repo()->next_occurrences( array( $session->id ), $now )[ $session->id ] ?? null;
			if ( null !== $next ) {
				return LiveMarkup::when( $session, $next->start() );
			}
		}
		return '';
	}

	public static function same( array $a, array $b ): bool {
		$norm = static fn( string $s ): string => trim( str_replace( "\r", '', $s ) );
		return $norm( (string) $a['subject'] ) === $norm( (string) $b['subject'] ) && $norm( (string) $a['body'] ) === $norm( (string) $b['body'] );
	}
}
