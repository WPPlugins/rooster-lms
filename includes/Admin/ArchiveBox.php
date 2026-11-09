<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Courses\CourseStatus;
use RoosterLMS\Admin\Lessons\LessonStatus;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class ArchiveBox {

	public const ID = 'rooster-lms-archive';

	public const ACTION = 'rooster_lms_archive';

	private const OPS = array( 'archive', 'unarchive' );

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'add_meta_boxes_' . PostTypes::COURSE, array( $this, 'add_course' ), 10, 0 );
		add_action( 'add_meta_boxes_' . PostTypes::LESSON, array( $this, 'add_lesson' ), 10, 0 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	public function add_course(): void {
		add_meta_box( self::ID, __( 'Archive', 'rooster-lms' ), array( $this, 'render' ), PostTypes::COURSE, 'side', 'low' );
	}

	public function add_lesson(): void {
		add_meta_box( self::ID, __( 'Archive', 'rooster-lms' ), array( $this, 'render' ), PostTypes::LESSON, 'side', 'low' );
	}

	public function render( $post ): void {
		$post_id = $post instanceof \WP_Post ? (int) $post->ID : 0;
		$course  = $post instanceof \WP_Post && PostTypes::COURSE === $post->post_type;
		$id      = $course ? Services::course_repo()->id_for_post( $post_id ) : Services::unit_repo()->id_for_post( $post_id );
		$row     = $id > 0 ? Db::row( 'SELECT state, archived_at FROM %i WHERE id = %d', Db::table( $course ? 'courses' : 'units' ), $id ) : null;
		if ( null === $row ) {
			echo '<p class="description">' . esc_html( $course ? __( 'Save the course first.', 'rooster-lms' ) : __( 'Save the lesson first.', 'rooster-lms' ) ) . '</p>';
			return;
		}
		$state = (int) $row['state'];
		if ( ObjectState::TRASHED->value === $state ) {
			echo '<p class="description">' . esc_html__( 'In the trash: restore it to archive it.', 'rooster-lms' ) . '</p>';
			return;
		}
		$archived = ObjectState::ARCHIVED->value === $state;
		if ( $archived ) {
			$when = Format::date( (string) $row['archived_at'] );
			$text = $course
				/* translators: %s: date and time. */
				? sprintf( __( 'Archived on %s. The course is out of the catalogue and takes no new learners; its learners keep it, read only.', 'rooster-lms' ), $when )
				/* translators: %s: date and time. */
				: sprintf( __( 'Archived on %s. The lesson is out of every course it is in and does not count towards progress.', 'rooster-lms' ), $when );
		} else {
			$text = $course
				? __( 'Archiving takes the course out of the catalogue, search, the sitemap and the shop and closes it to new learners. The learners already enrolled keep it, read only, with their progress, certificates and grades. Unarchive it at any time to restore it as it was.', 'rooster-lms' )
				: __( 'Archiving takes the lesson out of every course it is in: learners can no longer open it and it no longer counts towards their progress. Their records of it (progress, attempts, grades) stay. Unarchive it at any time to put it back.', 'rooster-lms' );
		}
		echo '<div class="rooster-lms-archive-box" data-rl-archived="' . ( $archived ? '1' : '0' ) . '">';
		echo '<p class="description">' . esc_html( $text ) . '</p>';
		if ( current_user_can( 'edit_post', $post_id ) ) {
			$op    = $archived ? 'unarchive' : 'archive';
			$label = match ( true ) {
				$archived && $course => __( 'Unarchive this course', 'rooster-lms' ),
				$archived => __( 'Unarchive this lesson', 'rooster-lms' ),
				$course => __( 'Archive this course', 'rooster-lms' ),
				default => __( 'Archive this lesson', 'rooster-lms' ),
			};
			echo '<p>' . wp_kses(
				Ui::button(
					$label,
					'outline',
					array(
						'href' => self::url( $course ? 'course' : 'lesson', $id, $op ),
						'size' => 'sm',
					)
				),
				Kses::admin()
			) . '</p>';
		}
		echo '</div>';
	}

	public static function url( string $type, int $id, string $op ): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'type'     => $type,
				'id'       => $id,
				'op'       => $op,
				'_wpnonce' => wp_create_nonce( self::ACTION . '_' . $op ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	public static function handle(): void {
		$op   = substr( Request::check_referer_any( array_map( static fn( string $o ): string => self::ACTION . '_' . $o, self::OPS ) ), strlen( self::ACTION ) + 1 );
		$type = Request::posted_key( 'type' );
		$id   = Request::posted_int( 'id' );
		if ( ! in_array( $op, self::OPS, true ) || Request::posted_key( 'op' ) !== $op || ! in_array( $type, array( 'course', 'lesson' ), true ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$key = 'course' === $type ? 'course_' . $op . 'd' : 'lesson_' . $op . 'd';
		try {
			if ( 'course' === $type ) {
				CourseStatus::apply( $id, $op );
			} else {
				LessonStatus::archive( $id, 'archive' === $op );
			}
		} catch ( DomainError $e ) {
			if ( 'trashed' !== ( $e->data['reason'] ?? '' ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => \RoosterLMS\Domain\ErrorCode::NOT_FOUND === $e->error ? 404 : 403 ) );
			}
			$key = 'course_archive_trashed';
		}
		$back = wp_validate_redirect( (string) wp_get_referer(), admin_url() );
		$back = remove_query_arg( array_merge( array( Notices::ARG ), Request::COUNT_ARGS ), $back );
		wp_safe_redirect( Notices::url( $back, $key ), 302 );
		exit;
	}
}
