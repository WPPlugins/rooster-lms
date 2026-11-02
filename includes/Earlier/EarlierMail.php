<?php

namespace RoosterLMS\Earlier;

use RoosterLMS\Account\Announcement;
use RoosterLMS\Account\AnnouncementAudience;
use RoosterLMS\Account\AnnouncementRepository;
use RoosterLMS\Account\AccountUrls;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Live\Lesson\Links;
use RoosterLMS\Routing\Urls;

defined( 'ABSPATH' ) || exit;

final class EarlierMail {

	public static function message( \WP_User $user, string $lang, array $payload, bool $preview = false ): ?array {
		$ids = array_map( 'intval', (array) ( $payload['announcement_ids'] ?? array() ) );
		if ( array() === $ids && $preview ) {
			$ids = array_filter( array( self::latest() ) );
		}
		$notices = array();
		foreach ( AnnouncementRepository::published( $ids ) as $a ) {
			if ( AnnouncementAudience::EARLIER_LEARNERS->value === $a->audience ) {
				try {
					$notices[] = array( $a, Target::of( $a->target_course_id, $a->course_id ) );
				} catch ( DomainError $e ) {
					unset( $e );
				}
			}
		}
		if ( array() === $notices ) {
			return null;
		}
		return Switcher::with(
			$lang,
			static function () use ( $user, $lang, $notices ): array {
				$font  = 'font-family:Arial,Helvetica,sans-serif;';
				$parts = array();
				foreach ( $notices as $n => $notice ) {
					$parts[] = self::part( $notice[0], $notice[1], $user, $lang, $n > 0 );
				}
				$subject = 1 === count( $parts ) ? $parts[0]['subject'] : __( 'New lessons related to yours', 'rooster-lms' );
				$html    = implode( '<hr style="border:0;border-top:1px solid #dcdcde;margin:16px 0;" />', array_column( $parts, 'html' ) );
				$html   .= self::footer( (int) $user->ID );
				$html   .= '<p style="' . $font . 'margin:16px 0 0;font-size:14px;color:#3c434a;">' . esc_html( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ) . '</p>';
				return array(
					'subject' => $subject,
					'html'    => Services::branded_renderer()->render( 0, $lang, $subject, $html ),
					'headers' => Unsubscribe::headers( (int) $user->ID ),
				);
			}
		);
	}

	private static function part( Announcement $a, Target $target, \WP_User $user, string $lang, bool $no_greet ): array {
		$font   = 'font-family:Arial,Helvetica,sans-serif;';
		$text   = EarlierMessages::for_language( $a, $target, $lang );
		$values = EarlierMessages::values( $target, $user, $lang );
		$body   = EarlierMessages::fill( $text['body'], $values );
		$paras  = preg_split( '/\n{2,}/', trim( $body ) );
		$paras  = is_array( $paras ) ? $paras : array( $body );
		if ( $no_greet && count( $paras ) > 1 && str_contains( $text['body'], '{first_name}' ) && str_contains( (string) strtok( $text['body'], "\n" ), '{first_name}' ) ) {
			array_shift( $paras );
		}
		$html = '';
		foreach ( $paras as $para ) {
			$html .= '<p style="' . $font . 'margin:0 0 12px;font-size:15px;line-height:1.5;color:#3c434a;">' . nl2br( esc_html( trim( $para ) ) ) . '</p>';
		}
		$url = $target->is_lesson() ? Links::unit( $target->unit_id, $target->course_id() ) : Urls::course_url( $target->course_id(), $lang );
		if ( '' !== $url ) {
			$label = $target->is_lesson() ? __( 'See the lesson', 'rooster-lms' ) : __( 'See the course', 'rooster-lms' );
			$html .= '<p style="margin:16px 0;"><a href="' . esc_url( $url ) . '" style="' . $font . 'display:inline-block;padding:10px 18px;background:#2a69b8;color:#ffffff;text-decoration:none;border-radius:6px;font-size:15px;">' . esc_html( $label ) . '</a></p>';
		}
		$reason = self::reason( (int) $user->ID, $target, $lang );
		if ( '' !== $reason ) {
			$html .= '<p style="' . $font . 'margin:12px 0 0;font-size:13px;color:#646970;">' . esc_html( $reason ) . '</p>';
		}
		return array(
			'subject' => EarlierMessages::fill( $text['subject'], $values ),
			'html'    => $html,
		);
	}

	public static function reason( int $user_id, Target $target, string $lang ): string {
		$taken = EarlierService::attended( $user_id, Audience::courses( $target ) );
		if ( array() === $taken ) {
			return '';
		}
		$titles = array();
		foreach ( Services::posts()->titles( ObjectType::COURSE, $taken, $lang ) as $entry ) {
			$titles[] = (string) $entry['title'];
		}
		return sprintf(
			/* translators: %s: the courses the person attended, separated by commas. */
			_n( 'You receive this e-mail because you attended %s.', 'You receive this e-mail because you attended these courses: %s.', count( $titles ), 'rooster-lms' ),
			wp_sprintf( '%l', $titles )
		);
	}

	private static function footer( int $user_id ): string {
		$font = 'font-family:Arial,Helvetica,sans-serif;';
		$html = '<p style="' . $font . 'margin:20px 0 0;font-size:12px;color:#646970;">' . esc_html__( 'You get these e-mails because you agreed to hear about new lessons related to yours.', 'rooster-lms' )
			. ' <a href="' . esc_url( Unsubscribe::url( $user_id ) ) . '" style="color:#2a69b8;">' . esc_html__( 'Stop these e-mails', 'rooster-lms' ) . '</a>';
		if ( AccountUrls::has_page() ) {
			$html .= ' · <a href="' . esc_url( AccountUrls::url( \RoosterLMS\Account\Render\Notifications::SLUG, 'learner' ) ) . '" style="color:#2a69b8;">' . esc_html__( 'Your notification settings', 'rooster-lms' ) . '</a>';
		}
		return $html . '</p>';
	}

	private static function latest(): int {
		return (int) Db::value( 'SELECT /* outside-tx */ id FROM %i WHERE audience = %d AND status = %d ORDER BY id DESC LIMIT 1', Db::table( 'announcements' ), AnnouncementAudience::EARLIER_LEARNERS->value, Announcement::PUBLISHED );
	}
}
