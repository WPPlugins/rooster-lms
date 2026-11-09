<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionRepository;
use RoosterLMS\Live\SessionState;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class LiveCourseBox {

	public static function enqueue( $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) || ! function_exists( 'rooster_admin_table_assets' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null !== $screen && in_array( $screen->post_type, array( PostTypes::COURSE, PostTypes::LESSON ), true ) ) {
			rooster_admin_table_assets( array( 'cards' ) );
		}
	}

	public function render( $course_id = 0 ): void {
		$course_id = is_numeric( $course_id ) ? (int) $course_id : 0;
		$user      = get_current_user_id();
		if ( $course_id <= 0 || ! Services::live_visibility()->can_edit_course( $course_id, $user ) ) {
			return;
		}
		LivePage::enqueue();
		$post = (int) get_the_ID();
		printf(
			'<div class="rooster-lms-live-course" id="%1$s" data-rl-live-url="%2$s"><h4 class="rooster-lms-live-course__title">%3$s</h4>',
			esc_attr( LivePage::COURSE_ANCHOR ),
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_html__( 'Live sessions', 'rooster-lms' )
		);
		try {
			$sessions = Services::live_session_repo()->for_course( $course_id );
			echo wp_kses( self::sessions_html( $sessions, $post ), Kses::admin() );
		} catch ( DbError $e ) {
			unset( $e );
			echo wp_kses( Notices::html( ErrorCode::DB->value ), Kses::admin() );
		}
		$presets = array(
			'course'      => $course_id,
			'return_post' => $post,
		);
		echo wp_kses(
			'<p class="rooster-lms-live-course__add">' . \RoosterLMS\UI\Ui::button( __( 'Add live session', 'rooster-lms' ), 'secondary', array( 'href' => LivePage::new_url( array( 'placement' => 'lesson' ) + $presets ) ) )
				. ' ' . \RoosterLMS\UI\Ui::button( __( 'Add live activity', 'rooster-lms' ), 'secondary', array( 'href' => LivePage::new_url( array( 'placement' => 'activity' ) + $presets ) ) ) . '</p>',
			Kses::admin()
		);
		echo '<p class="description">' . esc_html__( 'A live session can be a lesson of its own (optional: it does not count towards completion) or an activity shown on one of the lessons.', 'rooster-lms' ) . '</p>';
		echo '</div>';
	}

	public static function sessions_html( array $sessions, int $post, bool $on_lesson = false ): string {
		if ( array() === $sessions ) {
			return '<p class="rooster-lms-muted rooster-lms-live-course__empty">' . esc_html( $on_lesson ? __( 'No live sessions on this lesson yet.', 'rooster-lms' ) : __( 'No live sessions in this course yet.', 'rooster-lms' ) ) . '</p>';
		}
		$repo       = Services::live_session_repo();
		$visibility = Services::live_visibility();
		$user       = get_current_user_id();
		$lang       = Switcher::current();
		$ids        = array_map( static fn( Session $s ): int => $s->id, $sessions );
		$titles     = $repo->titles( $sessions, $lang );
		$next       = $repo->next_occurrences( $ids, new \DateTimeImmutable( '@' . Clock::timestamp() ) );
		$names      = $on_lesson
			? Services::posts()->titles( ObjectType::COURSE, array_map( static fn( Session $s ): int => $s->course_id, $sessions ), $lang )
			: Services::posts()->titles( ObjectType::UNIT, array_map( static fn( Session $s ): int => $s->unit_id, array_filter( $sessions, static fn( Session $s ): bool => Placement::ACTIVITY === $s->placement ) ), $lang );
		$html       = '';
		foreach ( $sessions as $s ) {
			$title = $titles[ $s->id ] ?? SessionRepository::fallback_title();
			$html .= '<tr data-live-session="' . esc_attr( (string) $s->id ) . '"><td><strong>' . esc_html( $title ) . '</strong>';
			if ( SessionState::CANCELLED === $s->state ) {
				$html .= ' <span class="rooster-lms-badge rooster-lms-badge--sm rooster-lms-badge--destructive">' . esc_html__( 'Cancelled', 'rooster-lms' ) . '</span>';
			}
			$html .= '</td><td>' . esc_html( self::placement_text( $s, $on_lesson ? ( $names[ $s->course_id ]['title'] ?? '' ) : ( $names[ $s->unit_id ]['title'] ?? '' ), $on_lesson ) ) . '</td>';
			$html .= '<td>' . esc_html( LivePage::provider_label( $s->provider ) ) . '</td>';
			$html .= '<td>' . wp_kses_post( LivePage::when_html( $s, $next[ $s->id ] ?? null ) ) . '</td><td>';
			if ( ! $visibility->can_edit( $s, $user ) ) {
				$html .= '<span aria-hidden="true">—</span></td></tr>';
				continue;
			}
			$edit  = add_query_arg( 'return_post', $post, LivePage::edit_url( $s->id ) );
			$html .= \RoosterLMS\UI\Ui::button(
				__( 'Edit', 'rooster-lms' ),
				'secondary',
				array(
					'href' => $edit,
					'size' => 'sm',
				)
			) . ' ';
			$form  = array(
				'action'          => LivePage::TRASH,
				Request::ID_FIELD => $s->id,
				'return_post'     => $post,
				'_wpnonce'        => wp_create_nonce( AdminPost::nonce_action( LivePage::TRASH ) ),
			);
			$html .= \RoosterLMS\UI\Ui::button(
				__( 'Remove', 'rooster-lms' ),
				'dim',
				array(
					'size'                 => 'sm',
					'class'                => 'rooster-lms-button--destructive rooster-lms-live-remove',
					'data-rl-live-form'    => (string) wp_json_encode( $form ),
					'data-rl-live-confirm' => Placement::LESSON === $s->placement
						/* translators: %s: session title. */
						? sprintf( __( 'Remove "%s"? The live session goes to the trash and its lesson leaves the course.', 'rooster-lms' ), $title )
						/* translators: %s: session title. */
						: sprintf( __( 'Remove "%s"? The live session goes to the trash.', 'rooster-lms' ), $title ),
				)
			);
			$html .= '</td></tr>';
		}
		return DataTable::bare(
			array(
				new Column( 'session', __( 'Session', 'rooster-lms' ) ),
				new Column( 'placement', __( 'Placement', 'rooster-lms' ) ),
				new Column( 'provider', __( 'Provider', 'rooster-lms' ) ),
				new Column( 'when', __( 'When', 'rooster-lms' ) ),
				new Column( 'actions', __( 'Actions', 'rooster-lms' ) ),
			),
			$html,
			'rooster-lms-table--compact widefat striped rooster-lms-live-course__table',
			$on_lesson ? __( 'Live sessions on this lesson', 'rooster-lms' ) : __( 'Live sessions of this course', 'rooster-lms' ),
			array( 'cards' => true )
		);
	}

	private static function placement_text( Session $s, string $name, bool $on_lesson ): string {
		if ( ! $on_lesson ) {
			return Placement::LESSON === $s->placement
				? __( 'A lesson of its own', 'rooster-lms' )
				/* translators: %s: lesson title. */
				: sprintf( __( 'Activity of "%s"', 'rooster-lms' ), $name );
		}
		return Placement::LESSON === $s->placement
			/* translators: %s: course title. */
			? sprintf( __( 'A lesson of its own in "%s"', 'rooster-lms' ), $name )
			/* translators: %s: course title. */
			: sprintf( __( 'Activity in "%s"', 'rooster-lms' ), $name );
	}
}
