<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Account\AccountViewer;
use RoosterLMS\Admin\Request;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\UI\Avatar;

defined( 'ABSPATH' ) || exit;

final class SelfProfile {

	public const ACTION = 'rooster_lms_self_profile';

	public const MAX_BYTES = 5242880;

	private const MIMES = array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' );

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'save' ) );
	}

	public static function shows( AccountViewer $viewer ): bool {
		return array() !== $viewer->staff_courses || array() !== $viewer->scope->org_ids( MemberRole::MANAGER->value );
	}

	public static function eligible( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( array() !== Services::person_repo()->for_users( array( $user_id ) ) ) {
			return true;
		}
		if ( array() !== \RoosterLMS\Orgs\OrgScope::for_user( $user_id )->org_ids( MemberRole::MANAGER->value ) ) {
			return true;
		}
		global $wpdb;
		return null !== \RoosterLMS\Data\Db::value( SqlPart::of( 'SELECT 1 FROM %i WHERE user_id = %d LIMIT 1', \RoosterLMS\Data\Db::table( 'course_staff' ), $user_id ) );
	}

	public static function form( AccountViewer $viewer ): string {
		$user_id                = $viewer->id();
		$person                 = Services::person_repo()->for_users( array( $user_id ) )[ $user_id ] ?? null;
		list( $given, $family ) = null !== $person ? array( $person->given_name, $person->family_name ) : StaffPersons::names( $viewer->user );
		$notice                 = '';
		$status                 = \RoosterLMS\Blocks\Request::key( 'rl_profile' );
		if ( 'saved' === $status ) {
			$notice = '<p class="rooster-lms-notice rooster-lms-notice--success" role="status">' . esc_html__( 'Your public profile is saved.', 'rooster-lms' ) . '</p>';
		} elseif ( '' !== $status ) {
			$notice = '<p class="rooster-lms-notice rooster-lms-notice--danger" role="alert">' . esc_html( self::error_text( $status ) ) . '</p>';
		}
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::UI_FORM );
		$field   = static fn( string $name, string $label, string $value, string $attrs = '' ): string => '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-pp-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label>'
			. '<input type="text" class="rooster-lms-input" id="rooster-lms-pp-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . $attrs . ' /></p>';
		$posts   = null !== $person ? Services::person_repo()->post_ids( $person->id ) : array();
		$post    = array() !== $posts ? get_post( (int) reset( $posts ) ) : null;
		$summary = $post instanceof \WP_Post ? (string) $post->post_excerpt : '';
		$html    = $notice
			. '<form class="rooster-lms-account-page__public-profile" method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />'
			. wp_nonce_field( self::ACTION, '_rl_pp_nonce', true, false )
			. '<div class="rooster-lms-account-page__photo">' . Avatar::html( $user_id, 96, 'rooster-lms-account-page__photo-img', false, null !== $person ? (int) $person->photo_id : 0 )
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-pp-photo">' . esc_html__( 'Photo', 'rooster-lms' ) . '</label>'
			. '<input type="file" id="rooster-lms-pp-photo" name="rl_photo" accept="image/jpeg,image/png,image/webp,image/gif" aria-describedby="rooster-lms-pp-photo-help" />'
			. '<span class="rooster-lms-field__help" id="rooster-lms-pp-photo-help">' . esc_html__( 'JPEG, PNG, WebP or GIF, up to 5 MB. A square photo looks best.', 'rooster-lms' ) . '</span></p>'
			. ( null !== $person && (int) $person->photo_id > 0 ? '<p class="rooster-lms-field">' . \RoosterLMS\UI\Ui::check( '<input type="checkbox" name="rl_photo_remove" value="1" />', esc_html__( 'Remove the photo', 'rooster-lms' ), array( 'markup' => 'lms' ) ) . '</p>' : '' )
			. '</div>'
			. '<div class="rooster-lms-account-page__grid">'
			. $field( 'honorific', __( 'Title (Dr, Prof.)', 'rooster-lms' ), null !== $person ? $person->honorific : '', ' maxlength="60"' )
			. $field( 'headline', __( 'Headline', 'rooster-lms' ), null !== $person ? $person->headline : '', ' maxlength="255"' )
			. $field( 'given_name', __( 'Given name', 'rooster-lms' ), $given, ' maxlength="190"' )
			. $field( 'family_name', __( 'Family name', 'rooster-lms' ), $family, ' maxlength="190" required' )
			. '</div>'
			. '<p class="rooster-lms-field"><label class="rooster-lms-field__label" for="rooster-lms-pp-summary">' . esc_html__( 'Short bio', 'rooster-lms' ) . '</label>'
			. '<textarea class="rooster-lms-textarea" id="rooster-lms-pp-summary" name="summary" rows="4" maxlength="500">' . esc_textarea( $summary ) . '</textarea></p>'
			. '<p class="rooster-lms-field__help">' . esc_html__( 'Your photo shows beside your name on your courses. Whether your profile has a public page is decided by the site\'s persons managers.', 'rooster-lms' ) . '</p>'
			. '<p><button type="submit" class="rooster-lms-button rooster-lms-button--primary">' . esc_html__( 'Save public profile', 'rooster-lms' ) . '</button></p>'
			. '</form>';
		return $html;
	}

	public static function save(): void {
		$user_id = get_current_user_id();
		$back    = wp_get_referer();
		$back    = is_string( $back ) && '' !== $back ? $back : home_url( '/' );
		if ( $user_id <= 0 || ! Request::posted_nonce_valid( '_rl_pp_nonce', self::ACTION ) || ! self::eligible( $user_id ) ) {
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( add_query_arg( 'rl_profile', 'forbidden', $back ) ) );
			exit;
		}
		$text   = static fn( string $key, int $max ): string => Request::posted_text( $key, $max );
		$patch  = array(
			'honorific'   => $text( 'honorific', 60 ),
			'given_name'  => $text( 'given_name', 190 ),
			'family_name' => $text( 'family_name', 190 ),
			'headline'    => $text( 'headline', 255 ),
			'summary'     => Request::posted_textarea( 'summary', 500 ),
		);
		$status = 'saved';
		if ( '' === $patch['family_name'] ) {
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( add_query_arg( 'rl_profile', 'family_name', $back ) ) );
			exit;
		}
		$file = Request::posted_upload( 'rl_photo' );
		if ( null !== $file && '' !== (string) ( $file['name'] ?? '' ) ) {
			$photo = self::upload( $file, $user_id );
			if ( is_string( $photo ) ) {
				wp_safe_redirect( \RoosterLMS\Admin\View::sign( add_query_arg( 'rl_profile', $photo, $back ) ) );
				exit;
			}
			$patch['photo_id'] = $photo;
		} elseif ( Request::posted_flag( 'rl_photo_remove' ) ) {
			$patch['photo_id'] = 0;
		}
		try {
			$person = Services::person_repo()->for_users( array( $user_id ) )[ $user_id ] ?? null;
			if ( null === $person ) {
				$user    = get_userdata( $user_id );
				$names   = $user instanceof \WP_User ? StaffPersons::names( $user ) : array( '', '' );
				$matches = StaffPersons::unlinked_matches( $user instanceof \WP_User ? (string) $user->user_email : '', ( '' !== $patch['given_name'] ? $patch['given_name'] : $names[0] ), $patch['family_name'] );
				if ( count( $matches ) > 1 ) {
					wp_safe_redirect( \RoosterLMS\Admin\View::sign( add_query_arg( 'rl_profile', 'ambiguous', remove_query_arg( 'rl_profile', $back ) ) ) );
					exit;
				}
				if ( 1 === count( $matches ) ) {
					Services::persons()->update( $matches[0], $patch + array( 'user_id' => $user_id ), Actor::system() );
				} else {
					Services::persons()->create( $patch + array( 'user_id' => $user_id ), Actor::system() );
				}
			} else {
				Services::persons()->update( $person->id, $patch, Actor::system() );
			}
		} catch ( DomainError $e ) {
			$status = 'invalid';
		}
		Avatar::reset();
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( add_query_arg( 'rl_profile', $status, remove_query_arg( 'rl_profile', $back ) ) ) );
		exit;
	}

	private static function upload( array $file, int $user_id ) {
		$size = (int) ( $file['size'] ?? 0 );
		if ( $size <= 0 || $size > self::MAX_BYTES ) {
			return 'size';
		}
		$type = wp_check_filetype_and_ext( (string) ( $file['tmp_name'] ?? '' ), (string) ( $file['name'] ?? '' ) );
		if ( ! in_array( (string) ( $type['type'] ?? '' ), self::MIMES, true ) ) {
			return 'type';
		}
		if ( ! function_exists( 'wp_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}
		$id = media_handle_sideload(
			array(
				'name'     => sanitize_file_name( (string) ( $file['name'] ?? '' ) ),
				'tmp_name' => (string) ( $file['tmp_name'] ?? '' ),
				'type'     => (string) ( $type['type'] ?? '' ),
				'size'     => $size,
				'error'    => (int) ( $file['error'] ?? 0 ),
			),
			0,
			null,
			array( 'post_author' => $user_id )
		);
		return is_wp_error( $id ) ? 'upload' : (int) $id;
	}

	private static function error_text( string $key ): string {
		$texts = array(
			'size'        => __( 'The photo is larger than 5 MB.', 'rooster-lms' ),
			'type'        => __( 'The photo must be a JPEG, PNG, WebP or GIF image.', 'rooster-lms' ),
			'upload'      => __( 'The photo could not be uploaded. Try again.', 'rooster-lms' ),
			'family_name' => __( 'Enter your family name.', 'rooster-lms' ),
			'forbidden'   => __( 'Your session expired. Reload the page and try again.', 'rooster-lms' ),
			'ambiguous'   => __( 'The site has more than one person with your name. Ask the site\'s persons manager to link your account to your profile.', 'rooster-lms' ),
		);
		return $texts[ $key ] ?? __( 'Your public profile could not be saved. Check the fields and try again.', 'rooster-lms' );
	}
}
