<?php

namespace RoosterLMS\Persons;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum SocialKind: string {
	case WEBSITE        = 'website';
	case LINKEDIN       = 'linkedin';
	case ORCID          = 'orcid';
	case GOOGLE_SCHOLAR = 'google_scholar';
	case RESEARCHGATE   = 'researchgate';
	case X              = 'x';
	case BLUESKY        = 'bluesky';
	case MASTODON       = 'mastodon';
	case FACEBOOK       = 'facebook';
	case INSTAGRAM      = 'instagram';
	case YOUTUBE        = 'youtube';
	case GITHUB         = 'github';
	case OTHER          = 'other';

	public const MAX = 12;

	public const URL_MAX = 2048;

	public function label(): string {
		return match ( $this ) {
			self::WEBSITE => __( 'Website', 'rooster-lms' ),
			self::LINKEDIN => 'LinkedIn',
			self::ORCID => 'ORCID',
			self::GOOGLE_SCHOLAR => 'Google Scholar',
			self::RESEARCHGATE => 'ResearchGate',
			self::X => 'X',
			self::BLUESKY => 'Bluesky',
			self::MASTODON => 'Mastodon',
			self::FACEBOOK => 'Facebook',
			self::INSTAGRAM => 'Instagram',
			self::YOUTUBE => 'YouTube',
			self::GITHUB => 'GitHub',
			self::OTHER => __( 'Other link', 'rooster-lms' ),
		};
	}

	public static function values(): array {
		return array_map( static fn( self $k ): string => $k->value, self::cases() );
	}

	public static function normalize( $links ): array {
		if ( is_string( $links ) ) {
			$links = '' === trim( $links ) ? array() : json_decode( $links, true );
		}
		if ( ! is_array( $links ) ) {
			return array();
		}
		$out = array();
		foreach ( $links as $link ) {
			if ( ! is_array( $link ) || ! is_string( $link['kind'] ?? null ) || ! is_string( $link['url'] ?? null ) ) {
				continue;
			}
			$kind = self::tryFrom( $link['kind'] );
			$url  = esc_url_raw( trim( $link['url'] ), array( 'http', 'https' ) );
			if ( null === $kind || '' === $url || strlen( $url ) > self::URL_MAX ) {
				continue;
			}
			$out[] = array(
				'kind' => $kind->value,
				'url'  => $url,
			);
			if ( count( $out ) >= self::MAX ) {
				break;
			}
		}
		return $out;
	}

	public static function encode( $links ): string {
		$links = self::normalize( $links );
		return array() === $links ? '' : (string) wp_json_encode( $links, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
}
