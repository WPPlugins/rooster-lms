<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class Renderer {

	private const RETIRED_GREETINGS = array(
		'<p>Γεια {{ recipient.first_name | fallback: "σας" }},</p>',
	);

	private static array $defaults = array();

	public static function reset(): void {
		self::$defaults = array();
	}

	public static function is_default_text( Template $t ): bool {
		if ( $t->is_custom() ) {
			return false;
		}
		$t = $t->id > 0 ? TemplateRepository::fresh( $t ) : $t;
		if ( null === $t ) {
			return true;
		}
		$lang    = Names::default_language();
		$default = self::default_text( $t->msg_key, $t->side, $lang );
		if ( ! self::same( $default['subject'], $t->subject ) ) {
			return false;
		}
		if ( self::same( $default['body'], $t->body ) ) {
			return true;
		}
		$greeting = Switcher::with( $lang, static fn(): string => Catalog::greeting() );
		foreach ( self::RETIRED_GREETINGS as $old ) {
			if ( $old !== $greeting && str_contains( $t->body, $old ) && self::same( $default['body'], str_replace( $old, $greeting, $t->body ) ) ) {
				return true;
			}
		}
		return false;
	}

	private static function same( string $a, string $b ): bool {
		return self::normal( $a ) === self::normal( $b );
	}

	public static function normal( string $text ): string {
		return (string) preg_replace( '/\s+/u', ' ', trim( $text ) );
	}

	public static function default_text( string $key, Side $side, string $lang ): array {
		$memo = $key . ':' . $side->value . ':' . $lang;
		if ( ! isset( self::$defaults[ $memo ] ) ) {
			$all = Switcher::with(
				$lang,
				static function (): array {
					$out = array();
					foreach ( Catalog::entries() as $k => $entry ) {
						foreach ( (array) $entry['sides'] as $side_value ) {
							$out[ $k . ':' . (int) $side_value ] = Catalog::default_text( (string) $k, Side::from( (int) $side_value ) );
						}
					}
					return $out;
				}
			);
			foreach ( $all as $k => $text ) {
				self::$defaults[ $k . ':' . $lang ] = $text;
			}
			if ( ! isset( self::$defaults[ $memo ] ) ) {
				self::$defaults[ $memo ] = Catalog::default_text_in( $key, $side, $lang );
			}
		}
		return self::$defaults[ $memo ];
	}

	public static function texts( Template $t, string $lang ): array {
		$lang = Language::normalize( $lang );
		$t    = $t->id > 0 ? ( TemplateRepository::fresh( $t ) ?? $t ) : $t;
		if ( self::is_default_text( $t ) ) {
			$text = self::default_text( $t->msg_key, $t->side, '' !== $lang ? $lang : Names::default_language() );
			return array(
				'subject' => $text['subject'],
				'body'    => $text['body'],
				'format'  => Template::HTML,
			);
		}
		$text = Services::strings()->translate_fields(
			TextObject::MESSAGE,
			$t->id,
			array(
				'subject' => $t->subject,
				'html'    => $t->body,
			),
			$lang
		);
		return array(
			'subject' => (string) $text['subject'],
			'body'    => (string) $text['html'],
			'format'  => $t->body_format,
		);
	}

	public static function render( Template $t, Context $ctx ): array {
		return Switcher::with(
			$ctx->lang,
			static function () use ( $t, $ctx ): array {
				$texts = self::texts( $t, $ctx->lang );
				$parts = self::resolve( $texts, $ctx );
				return array(
					'subject' => $parts['subject'],
					'body'    => $parts['body'],
					'html'    => Services::branded_renderer()->render( $ctx->org_id, $ctx->lang, $parts['subject'], $parts['body'], $ctx->recipient_id ),
				);
			}
		);
	}

	public static function resolve( array $texts, Context $ctx ): array {
		$resolver = $ctx->resolver();
		$subject  = trim( (string) preg_replace( '/[\r\n]+/', ' ', TemplateEngine::render( $texts['subject'], $resolver, 'text' ) ) );
		if ( Template::HTML === $texts['format'] ) {
			$body = TemplateEngine::render( $texts['body'], $resolver, 'html' );
		} else {
			$body = wpautop( esc_html( TemplateEngine::render( $texts['body'], $resolver, 'text' ) ) );
		}
		return array(
			'subject' => wp_specialchars_decode( $subject, ENT_QUOTES ),
			'body'    => '<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#3c434a;">' . $body . '</div>',
		);
	}
}
