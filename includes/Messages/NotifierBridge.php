<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Live\Notices\NoticeMail;
use RoosterLMS\Notify\NotificationKey;

defined( 'ABSPATH' ) || exit;

final class NotifierBridge {

	public static function template_for( NotificationKey $key ): ?Template {
		if ( $key->is_offer() ) {
			return null;
		}
		if ( $key->is_staff() ) {
			return TemplateRepository::default_row( $key->value, Side::STAFF );
		}
		$row = TemplateRepository::default_row( $key->value, Side::LEARNER );
		return null === $row || Renderer::is_default_text( $row ) ? null : $row;
	}

	public static function generic( Template $t, \WP_User $user, int $org_id, string $lang, array $payload, string $subject, string $details ): array {
		$courses = array_values( array_map( 'intval', (array) ( $payload['course_ids'] ?? array() ) ) );
		$ctx     = new Context(
			(int) $user->ID,
			$lang,
			(int) $user->ID,
			$courses[0] ?? 0,
			(int) ( $payload['unit_id'] ?? 0 ),
			0,
			$org_id,
			(int) ( $payload['assignment_id'] ?? 0 ),
			0,
			0,
			array(
				'message.details' => $details,
				'message.subject' => $subject,
			)
		);
		$out     = Renderer::render( $t, $ctx );
		return array(
			'subject' => $out['subject'],
			'html'    => $out['html'],
		);
	}

	public static function live( Template $t, string $key, \WP_User $user, string $lang, array $parts, array $attachments ): array {
		return Switcher::with(
			$lang,
			static function () use ( $t, $key, $user, $lang, $parts, $attachments ): array {
				$subject = '';
				$bodies  = array();
				foreach ( $parts as $part ) {
					list( $s, $o, $payload ) = $part;
					$ctx                     = new Context(
						(int) $user->ID,
						$lang,
						(int) $user->ID,
						$s->course_id,
						$s->unit_id,
						$o->id,
						0,
						0,
						0,
						0,
						array(
							'message.details' => NoticeMail::details( $key, $user, $s, $o, $payload, $lang ),
							'message.subject' => NoticeMail::subject( $key, $user, $s, $o, $payload, $lang ),
						),
						array( 'old_start' => (string) ( $payload['old_start'] ?? '' ) )
					);
					$out                     = Renderer::resolve( Renderer::texts( $t, $lang ), $ctx );
					$subject                 = '' === $subject ? $out['subject'] : $subject;
					$bodies[]                = $out['body'];
				}
				if ( count( $parts ) > 1 ) {
					$subject = match ( $key ) {
						'live_reminder_24h' => __( 'Your live lessons tomorrow', 'rooster-lms' ),
						'live_reminder_1h' => __( 'Your live lessons start soon', 'rooster-lms' ),
						'live_changed' => __( 'New times for your live lessons', 'rooster-lms' ),
						'live_cancelled' => __( 'Live lessons cancelled', 'rooster-lms' ),
						default => __( 'Recordings available', 'rooster-lms' ),
					};
				}
				$html = implode( '<hr style="border:0;border-top:1px solid #dcdcde;margin:16px 0;" />', $bodies );
				return array(
					'subject'     => $subject,
					'html'        => Services::branded_renderer()->render( 0, $lang, $subject, $html ),
					'attachments' => $attachments,
				);
			}
		);
	}

	public static function staff_digest( Template $t, NotificationKey $key, \WP_User $user, string $lang, array $payload ): ?array {
		unset( $key );
		$courses  = array_values( array_map( 'intval', (array) ( $payload['course_ids'] ?? array() ) ) );
		$learners = array_values( array_map( 'intval', (array) ( $payload['learner_ids'] ?? array() ) ) );
		if ( array() === $courses || array() === $learners ) {
			return null;
		}
		return Switcher::with(
			$lang,
			static function () use ( $t, $user, $lang, $courses, $learners ): array {
				$titles = Services::posts()->titles( ObjectType::COURSE, $courses, $lang );
				cache_users( array_slice( $learners, 0, 200 ) );
				$names = array();
				foreach ( array_slice( $learners, 0, 20 ) as $id ) {
					$u = get_userdata( $id );
					if ( $u instanceof \WP_User ) {
						$names[] = '' !== trim( (string) $u->first_name . ' ' . (string) $u->last_name ) ? trim( (string) $u->first_name . ' ' . (string) $u->last_name ) : (string) $u->display_name;
					}
				}
				$more = count( $learners ) - count( $names );
				$font = 'font-family:Arial,Helvetica,sans-serif;';
				$list = '<ul style="' . $font . 'margin:0 0 18px;padding-inline-start:22px;font-size:14px;line-height:1.5;">';
				foreach ( $courses as $course ) {
					$title = (string) ( $titles[ $course ]['title'] ?? '' );
					if ( '' !== $title ) {
						$list .= '<li><a href="' . esc_url( \RoosterLMS\Routing\Urls::course_url( $course, $lang ) ) . '" style="color:#2a69b8;text-decoration:none;">' . esc_html( $title ) . '</a></li>';
					}
				}
				$list .= '</ul><p style="' . $font . 'margin:0 0 18px;font-size:14px;color:#3c434a;">' . esc_html( implode( ', ', $names ) );
				if ( $more > 0 ) {
					/* translators: %s: number of further learners. */
					$list .= ' ' . esc_html( sprintf( _n( 'and %s other', 'and %s others', $more, 'rooster-lms' ), number_format_i18n( $more ) ) );
				}
				$list .= '</p>';
				$one = 1 === count( array_unique( $learners ) ) ? $learners[0] : 0;
				$ctx = new Context( (int) $user->ID, $lang, $one, $courses[0], 0, 0, 0, 0, 0, 0, array( 'message.details' => $list ) );
				$out = Renderer::render( $t, $ctx );
				return array(
					'subject' => $out['subject'],
					'html'    => $out['html'],
				);
			}
		);
	}
}
