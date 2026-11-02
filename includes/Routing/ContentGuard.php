<?php

namespace RoosterLMS\Routing;

use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Learner;
use RoosterLMS\Blocks\Locks;
use RoosterLMS\Blocks\PathMarkup;
use RoosterLMS\Blocks\Render\EnrolButton;
use RoosterLMS\Content\Item;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\AccessDecision;
use RoosterLMS\Enrolment\AccessReason;
use RoosterLMS\Enrolment\StaffAccess;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class ContentGuard {

	private static bool $staff_notice = false;

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'the_content', array( $this, 'content' ), 8, 1 );
		add_filter( 'get_the_excerpt', array( $this, 'excerpt' ), 11, 2 );
		add_filter( 'the_content_feed', array( $this, 'feed_content' ), 10, 1 );
		add_filter( 'the_excerpt_rss', array( $this, 'feed_excerpt' ), 10, 1 );
		add_filter( 'the_excerpt_embed', array( $this, 'feed_excerpt' ), 10, 1 );
		add_filter( 'posts_search', array( $this, 'search_sql' ), 10, 1 );
		add_filter( 'posts_search_orderby', array( $this, 'search_sql' ), 10, 1 );
		add_action( 'template_redirect', array( $this, 'staff_enrolment' ), 5 );
	}

	public function staff_enrolment(): void {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || is_feed() || is_embed() || is_preview() || ! is_singular( array( PostTypes::LESSON, PostTypes::QUIZ ) ) ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$item_id = self::route_item( $post );
		if ( $item_id > 0 && StaffAccess::would_enrol( $user_id, $item_id ) ) {
			StaffAccess::ensure_for_item( $user_id, $item_id );
		}
	}

	public function search_sql( $sql ) {
		if ( ! is_string( $sql ) || '' === $sql || ! str_contains( $sql, 'post_content' ) ) {
			return $sql;
		}
		$types = array();
		if ( ! current_user_can( 'edit_others_rooster_lessons' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster post-type capability (Core\Capabilities).
			$types[] = PostTypes::LESSON;
		}
		if ( ! current_user_can( 'edit_others_rooster_quizzes' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster post-type capability (Core\Capabilities).
			$types[] = PostTypes::QUIZ;
		}
		if ( array() === $types ) {
			return $sql;
		}
		global $wpdb;
		$list    = "('" . implode( "','", array_map( 'esc_sql', $types ) ) . "')";
		$in      = $wpdb->posts . '.post_type IN ' . $list;
		$not_in  = $wpdb->posts . '.post_type NOT IN ' . $list;
		$user_id = get_current_user_id();
		$own     = $user_id > 0 ? ' OR ' . $wpdb->posts . '.post_author = ' . (int) $user_id : '';
		$pattern = '/' . preg_quote( $wpdb->posts . '.post_content', '/' ) . '\s+(NOT\s+)?LIKE\s+\'(?:[^\'\\\\]|\\\\.)*\'/i';
		$guarded = preg_replace_callback(
			$pattern,
			static function ( array $m ) use ( $in, $not_in, $own ): string {
				return isset( $m[1] ) && '' !== $m[1]
					? '(' . $m[0] . ' OR ' . $in . ')'
					: '(' . $m[0] . ' AND (' . $not_in . $own . '))';
			},
			$sql
		);
		return is_string( $guarded ) ? $guarded : $sql;
	}

	public static function decision( $post ): ?AccessDecision {
		$post = $post instanceof \WP_Post ? $post : get_post( is_numeric( $post ) ? (int) $post : null );
		if ( ! $post instanceof \WP_Post || ! Context::is_unit_post( $post ) ) {
			return null;
		}
		$post_id = (int) $post->ID;
		Services::courses()->resolve_unit_post( $post_id );
		return Services::gate()->can_open_post( get_current_user_id(), $post_id );
	}

	public function content( $content ) {
		$post     = get_post();
		$decision = self::decision( $post );
		if ( null === $decision ) {
			return $content;
		}
		$own = is_singular( array( PostTypes::LESSON, PostTypes::QUIZ ) ) && $post instanceof \WP_Post && (int) get_queried_object_id() === (int) $post->ID
			&& ! self::thrown_away();
		if ( $decision->allowed ) {
			if ( $own && AccessReason::PREVIEW === $decision->reason && is_string( $content ) ) {
				$content .= null !== $decision->lock
					? self::preview_note( $decision->lock, self::route_item( $post ) )
					: self::enrol_after( $post );
			}
			return $own && is_string( $content ) ? self::staff_notice( $post ) . $content : $content;
		}
		$html = self::locked_message( $decision, $own ? self::route_item( $post ) : 0 );
		if ( $own ) {
			$html .= BlockRegistry::is_registered( 'enrol-button' )
				? "\n<!-- wp:rooster-lms/enrol-button /-->\n"
				: EnrolButton::render( array() );
		}
		return $html;
	}

	private static function enrol_after( \WP_Post $post ): string {
		$item_id = self::route_item( $post );
		$item    = $item_id > 0 ? ( Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null ) : null;
		$user_id = get_current_user_id();
		if ( null === $item || ( $user_id > 0 && Learner::is_enrolled( $user_id, $item->course_id ) ) ) {
			return '';
		}
		return "\n" . \RoosterLMS\Blocks\Markup::notice( __( 'This is a free preview. Enrol in the course to continue.', 'rooster-lms' ), 'info' )
			. ( BlockRegistry::is_registered( 'enrol-button' ) ? "\n<!-- wp:rooster-lms/enrol-button /-->\n" : EnrolButton::render( array() ) );
	}

	private static function staff_notice( \WP_Post $post ): string {
		$user_id = get_current_user_id();
		if ( self::$staff_notice || $user_id <= 0 ) {
			return '';
		}
		$item_id = self::route_item( $post );
		$item    = $item_id > 0 ? ( Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null ) : null;
		$notice  = null === $item ? '' : StaffAccess::notice( $user_id, $item->course_id );
		if ( '' === $notice ) {
			return '';
		}
		self::$staff_notice = true;
		return '<div class="rooster-lms rooster-lms-staff"' . \RoosterLMS\Blocks\Markup::ui_attr( 'content-guard/staff' ) . '>' . $notice . '</div>' . "\n";
	}

	public static function reset(): void {
		self::$staff_notice = false;
	}

	private static function thrown_away(): bool {
		return doing_filter( 'get_the_excerpt' ) || doing_filter( 'wp_trim_excerpt' ) || doing_action( 'wp_head' );
	}

	public function excerpt( $excerpt, $post = null ) {
		$post     = $post instanceof \WP_Post ? $post : get_post();
		$decision = self::decision( $post );
		if ( null === $decision || $decision->allowed || ! $post instanceof \WP_Post || has_excerpt( $post ) ) {
			return $excerpt;
		}
		return '';
	}

	public function feed_content( $content ) {
		$decision = self::decision( get_post() );
		return null === $decision || $decision->allowed ? $content : self::locked_message( $decision );
	}

	public function feed_excerpt( $excerpt ) {
		$post     = get_post();
		$decision = self::decision( $post );
		if ( null === $decision || $decision->allowed || ( $post instanceof \WP_Post && has_excerpt( $post ) ) ) {
			return $excerpt;
		}
		return '';
	}

	private static function route_item( \WP_Post $post ): int {
		if ( RouteContext::item_id() > 0 ) {
			return RouteContext::item_id();
		}
		$item = Context::single_placement( (int) $post->ID );
		return null === $item ? 0 : $item->id;
	}

	private static function preview_note( AccessReason $lock, int $item_id ): string {
		$user_id = get_current_user_id();
		if ( $item_id <= 0 || $user_id <= 0 ) {
			return '';
		}
		$lang        = Switcher::current();
		$explanation = Services::prerequisite_paths()->for_item( $user_id, $item_id, $lang );
		$html        = PathMarkup::item_full( $explanation, $lang );
		return '' === $html ? '' : "\n" . '<div class="rooster-lms-preview-lock" data-reason="' . esc_attr( $lock->value ) . '">' . $html . '</div>' . "\n";
	}

	public static function locked_message( AccessDecision $decision, int $item_id = 0 ): string {
		if ( in_array( $decision->reason, array( AccessReason::LOCKED_PREREQUISITE, AccessReason::LOCKED_SEQUENCE, AccessReason::LOCKED_DATE ), true ) ) {
			$user_id = get_current_user_id();
			if ( $item_id > 0 && $user_id > 0 ) {
				$lang        = Switcher::current();
				$explanation = Services::prerequisite_paths()->for_item( $user_id, $item_id, $lang );
				if ( $explanation->locked && PathMarkup::item_rendered( $item_id ) ) {
					return '<div class="rooster-lms-locked" data-reason="' . esc_attr( $decision->reason->value ) . '"><p>' . esc_html__( 'This lesson is not open yet.', 'rooster-lms' )
						. ' <a class="rooster-lms-why__link" href="#' . esc_attr( 'rooster-lms-unlock-' . $item_id ) . '">' . esc_html__( 'How to unlock this lesson', 'rooster-lms' ) . '</a></p></div>';
				}
				if ( $explanation->locked ) {
					$units = array_values( array_unique( array_map( static fn( Item $item ): int => $item->unit_id, Learner::outline( $explanation->course_id )->items ) ) );
					if ( array() !== $units ) {
						Services::posts()->for_objects( ObjectType::UNIT, $units, $lang );
					}
					return '<div class="rooster-lms-locked" data-reason="' . esc_attr( $decision->reason->value ) . '"><p>' . esc_html__( 'This lesson is not open yet.', 'rooster-lms' ) . '</p>'
						. PathMarkup::item_full( $explanation, $lang ) . '</div>';
				}
			}
			return '<div class="rooster-lms-locked" data-reason="' . esc_attr( $decision->reason->value ) . '"><p>' . esc_html__( 'This lesson is not open yet. The course outline shows what to do first.', 'rooster-lms' ) . '</p></div>';
		}
		if ( AccessReason::NOT_LAUNCHED === $decision->reason ) {
			$item = $item_id > 0 ? ( Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null ) : null;
			$when = null === $item ? '' : ' ' . Locks::launch_reason( $item->course_id );
			return '<div class="rooster-lms-locked" data-reason="' . esc_attr( $decision->reason->value ) . '"><p>' . esc_html( __( 'This lesson is not open yet.', 'rooster-lms' ) . $when ) . '</p></div>';
		}
		$text = AccessReason::NOT_LOGGED_IN === $decision->reason
			? __( 'This lesson is for enrolled learners. Log in to continue.', 'rooster-lms' )
			: __( 'This lesson is for learners enrolled in its course.', 'rooster-lms' );
		return '<div class="rooster-lms-locked">' . \RoosterLMS\Blocks\Markup::notice( $text, 'info' ) . '</div>';
	}
}
