<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Content\LinkKind;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class CourseLinksBox {

	public const ID = 'rooster-lms-course-links';

	private const NONCE = 'rooster_lms_links_nonce';

	private const LIMIT = 1000;

	public const NEXT_EDITION = 'rooster_lms_next_edition';

	private array $notices = array();

	public function add(): void {
		add_meta_box( self::ID, __( 'Related and next', 'rooster-lms' ), array( $this, 'render' ), PostTypes::COURSE, 'side', 'default' );
	}

	public function render( $post ): void {
		$post_id   = $post instanceof \WP_Post ? (int) $post->ID : 0;
		$course_id = Services::course_repo()->id_for_post( $post_id );
		$course    = $course_id > 0 ? Services::course_repo()->get( $course_id ) : null;
		if ( null === $course ) {
			echo '<p class="description">' . esc_html__( 'Save the course first.', 'rooster-lms' ) . '</p>';
			return;
		}
		$editable = current_user_can( 'edit_post', $course->home_post_id );
		$links    = Services::course_links()->links( $course->id );
		$next     = 0;
		$related  = array();
		foreach ( $links as $link ) {
			if ( LinkKind::CONTINUES === $link['kind'] && 0 === $next ) {
				$next = (int) $link['linked_id'];
			} elseif ( LinkKind::RELATED === $link['kind'] ) {
				$related[] = (int) $link['linked_id'];
			}
		}
		$later   = Services::course_links()->later_editions( $course->id );
		$choices = self::choices( $course->id, array_merge( array( $course->edition_of, $next ), $related, $later ) );
		$off     = $editable ? '' : ' disabled';
		wp_nonce_field( self::NONCE . $course->id, self::NONCE );
		echo '<div class="rooster-lms-admin rooster-lms-links-box">';
		self::single( 'rooster_lms_edition_of', __( 'New edition of', 'rooster-lms' ), $choices, $course->edition_of, $off, __( 'The earlier run of this course: its learners hear about this one, and the course page lists the earlier editions.', 'rooster-lms' ) );
		if ( array() !== $later ) {
			echo '<p><strong>' . esc_html__( 'Later editions', 'rooster-lms' ) . '</strong><br />';
			$names = array();
			foreach ( $later as $id ) {
				$names[] = $choices[ $id ] ?? '#' . $id;
			}
			echo esc_html( implode( ', ', $names ) ) . '</p>';
		}
		if ( $editable && current_user_can( 'edit_rooster_courses' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course post type's primitive (Core\Capabilities).
			echo '<p>' . wp_kses(
				\RoosterLMS\UI\Ui::button(
					__( 'Create the next edition', 'rooster-lms' ),
					'secondary',
					array(
						'href'                     => self::next_edition_url( $course->id ),
						'data-rooster-lms-confirm' => __( 'Create a draft copy of this course as its next edition?', 'rooster-lms' ),
					)
				),
				\RoosterLMS\UI\Kses::admin()
			) . '<br />'
				. '<span class="description">' . esc_html__( 'A draft copy with the same settings, lessons and staff; its live lessons are copied without dates.', 'rooster-lms' ) . '</span></p>';
		}
		self::single( 'rooster_lms_continues', __( 'Next course (continues into)', 'rooster-lms' ), $choices, $next, $off, __( 'Shown on the course page as "Next: …".', 'rooster-lms' ) );
		echo '<p><label for="rooster-lms-related"><strong>' . esc_html__( 'Related courses', 'rooster-lms' ) . '</strong></label><br />';
		echo '<select id="rooster-lms-related" name="rooster_lms_related[]" multiple size="5" class="widefat rooster-lms-multiselect" data-placeholder="' . esc_attr__( 'Search courses…', 'rooster-lms' ) . '"' . esc_attr( $off ) . '>';
		foreach ( $choices as $id => $title ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( in_array( (int) $id, $related, true ), true, false ) . '>' . esc_html( $title ) . '</option>';
		}
		echo '</select></p>';
		echo '<input type="hidden" name="rooster_lms_links_box" value="1" />';
		echo '</div>';
	}

	public static function next_edition_url( int $course_id ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::NEXT_EDITION,
					'course' => $course_id,
				),
				admin_url( 'admin-post.php' )
			),
			self::NEXT_EDITION
		);
	}

	public static function next_edition(): void {
		AdminPost::require_cap( 'edit_rooster_courses' );
		Request::check_referer( self::NEXT_EDITION );
		$course_id = Request::posted_int( 'course' );
		$url       = self::create_next_edition( $course_id, Actor::admin( get_current_user_id() ) );
		if ( '' === $url ) {
			$post = Services::course_repo()->get( $course_id )?->home_post_id ?? 0;
			$url  = $post > 0 ? (string) get_edit_post_link( $post, 'url' ) : admin_url();
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( $url ) );
		exit;
	}

	public static function create_next_edition( int $course_id, Actor $actor ): string {
		try {
			$copy = \RoosterLMS\Live\Lesson\Editions::next( $course_id, '', 0, $actor );
		} catch ( DomainError $e ) {
			unset( $e );
			return '';
		}
		$url = (string) get_edit_post_link( $copy['post_id'], 'url' );
		return '' !== $url ? $url : admin_url( 'post.php?post=' . (int) $copy['post_id'] . '&action=edit' );
	}

	public function save( $post_id ): void {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$course_id = Services::course_repo()->id_for_post( $post_id );
		if ( $course_id <= 0 || ! Request::posted_nonce_valid( self::NONCE, self::NONCE . $course_id ) || ! Request::posted_has( 'rooster_lms_links_box' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		try {
			$refused = self::apply( $course_id, Request::posted_int( 'rooster_lms_edition_of' ), Request::posted_int( 'rooster_lms_continues' ), Request::posted_ints( 'rooster_lms_related' ), Actor::admin( get_current_user_id() ) );
			if ( array() !== $refused ) {
				$this->notices[ $post_id ] = 'course_links_refused';
			}
		} catch ( DomainError $e ) {
			unset( $e );
		}
	}

	public function redirect_location( $location, $post_id = 0 ): string {
		$location = is_string( $location ) ? $location : '';
		$key      = $this->notices[ (int) $post_id ] ?? '';
		return '' === $key || '' === $location ? $location : Notices::url( $location, $key );
	}

	public static function apply( int $course_id, int $edition_of, int $continues, array $related, Actor $actor ): array {
		$links   = Services::course_links();
		$course  = Services::course_repo()->get( $course_id );
		$refused = array();
		if ( null !== $course && $course->edition_of !== $edition_of ) {
			try {
				$links->set_edition_of( $course_id, max( 0, $edition_of ), $actor );
			} catch ( DomainError $e ) {
				if ( ErrorCode::FORBIDDEN !== $e->error ) {
					throw $e;
				}
				$refused[] = $edition_of;
			}
		}
		$want = array();
		foreach ( $related as $id ) {
			$id = (int) $id;
			if ( $id > 0 && $id !== $course_id ) {
				$want[ $id ] = LinkKind::RELATED;
			}
		}
		if ( $continues > 0 && $continues !== $course_id ) {
			$want[ $continues ] = LinkKind::CONTINUES;
		}
		$have = array();
		foreach ( $links->links( $course_id ) as $link ) {
			if ( ! isset( $want[ (int) $link['linked_id'] ] ) ) {
				$links->unlink( $course_id, (int) $link['linked_id'], $actor );
			} else {
				$have[ (int) $link['linked_id'] ] = $link['kind'];
			}
		}
		foreach ( $want as $id => $kind ) {
			if ( ( $have[ $id ] ?? null ) === $kind ) {
				continue;
			}
			try {
				$links->link( $course_id, $id, $kind, $actor );
			} catch ( DomainError $e ) {
				if ( ErrorCode::FORBIDDEN !== $e->error ) {
					throw $e;
				}
				$refused[] = $id;
			}
		}
		return $refused;
	}

	private static function single( string $name, string $label, array $choices, int $selected, string $off, string $help ): void {
		$id = 'rooster-lms-' . str_replace( '_', '-', $name );
		echo '<p><label for="' . esc_attr( $id ) . '"><strong>' . esc_html( $label ) . '</strong></label><br />';
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="widefat"' . esc_attr( $off ) . '><option value="0">' . esc_html__( 'None', 'rooster-lms' ) . '</option>';
		foreach ( $choices as $course => $title ) {
			echo '<option value="' . esc_attr( (string) $course ) . '"' . selected( (int) $course, $selected, false ) . '>' . esc_html( $title ) . '</option>';
		}
		echo '</select><br /><span class="description">' . esc_html( $help ) . '</span></p>';
	}

	private static function choices( int $course_id, array $keep ): array {
		$ids = array_values( array_diff( array_unique( array_merge( Services::course_repo()->active_ids( self::LIMIT ), array_filter( array_map( 'intval', $keep ) ) ) ), array( $course_id ) ) );
		$out = array();
		foreach ( Services::posts()->titles( ObjectType::COURSE, $ids, Switcher::current() ) as $id => $entry ) {
			$out[ (int) $id ] = (string) $entry['title'];
		}
		return Fold::sort_titles( $out );
	}
}
