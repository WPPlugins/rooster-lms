<?php

namespace RoosterLMS\Admin\Connections;

use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\CertificateTemplatesPage;
use RoosterLMS\Admin\CurriculumMetaBox;
use RoosterLMS\Admin\LivePage;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Certificates\CertificateRenderer;
use RoosterLMS\Certificates\CertTemplateKind;
use RoosterLMS\Admin\Notices;
use RoosterLMS\Admin\Request;
use RoosterLMS\Content\Course;
use RoosterLMS\Content\CourseSettings;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Live\Visibility;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class CertificateTemplateCoursesBox {

	public const ID = 'rooster-lms-tpl-courses';

	public const KIND_ID = 'rooster-lms-tpl-kind';

	public const SESSIONS_ID = 'rooster-lms-tpl-sessions';

	public const NONCE_FIELD = 'rooster_lms_tpl_courses_nonce';

	public const KIND_NONCE = 'rooster_lms_tpl_kind_nonce';
	public const KIND_FIELD = 'rooster_lms_tpl_kind';

	public const FIELD = 'rooster_lms_tpl_courses';

	public const RESULT_ARG = 'rooster_lms_tpl_courses';

	public const LIMIT = 500;

	public const CHOICE_LIMIT = 50;

	private array $results = array();

	private array $done = array();

	public function register(): void {
		add_action( 'add_meta_boxes_' . PostTypes::CERTIFICATE_TPL, array( $this, 'add' ), 10, 1 );
		add_action( 'save_post_' . PostTypes::CERTIFICATE_TPL, array( $this, 'save' ), 20, 1 );
		add_filter( 'redirect_post_location', array( $this, 'redirect_location' ), 10, 2 );
	}

	public static function nonce_action( int $post_id ): string {
		return 'rooster_lms_tpl_courses_' . $post_id;
	}

	public function add( $post = null ): void {
		$kind = self::kind_of( $post instanceof \WP_Post ? (int) $post->ID : 0 );
		add_meta_box( self::KIND_ID, __( 'Certificate type', 'rooster-lms' ), array( $this, 'render_kind' ), PostTypes::CERTIFICATE_TPL, 'side', 'high' );
		if ( CertTemplateKind::ATTENDANCE === $kind ) {
			add_meta_box( self::SESSIONS_ID, __( 'Live sessions using this template', 'rooster-lms' ), array( $this, 'render_sessions' ), PostTypes::CERTIFICATE_TPL, 'normal', 'high' );
			return;
		}
		add_meta_box( self::ID, __( 'Courses using this template', 'rooster-lms' ), array( $this, 'render' ), PostTypes::CERTIFICATE_TPL, 'normal', 'high' );
	}

	public static function kind_of( int $post_id ): CertTemplateKind {
		$kind = $post_id > 0 ? Services::cert_templates()->kind_of( $post_id, false ) : null;
		return $kind ?? CertTemplateKind::from_slug( Request::key( CertificateTemplatesPage::KIND_ARG ) ) ?? CertTemplateKind::COURSE;
	}

	public function render_kind( $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$current = self::kind_of( (int) $post->ID );
		$help    = array(
			CertTemplateKind::COURSE->value     => __( 'Issued when a learner completes a course. Placeholders:', 'rooster-lms' ),
			CertTemplateKind::ATTENDANCE->value => __( 'Issued when a learner attends a live session (one date, or the series). Placeholders:', 'rooster-lms' ),
		);
		$tags    = array(
			CertTemplateKind::COURSE->value     => CertificateRenderer::PLACEHOLDERS,
			CertTemplateKind::ATTENDANCE->value => array_merge( CertificateRenderer::PLACEHOLDERS, CertificateRenderer::ATTENDANCE_PLACEHOLDERS ),
		);
		echo '<div class="rooster-lms rooster-lms-tpl-kind" data-kind="' . esc_attr( (string) $current->value ) . '">';
		wp_nonce_field( self::nonce_action( (int) $post->ID ), self::KIND_NONCE, false );
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Certificate type', 'rooster-lms' ) . '</legend>';
		foreach ( CertTemplateKind::cases() as $kind ) {
			$id = self::KIND_ID . '-' . $kind->slug();
			printf(
				'<p><label for="%1$s"><input type="radio" id="%1$s" name="%2$s" value="%3$s"%4$s /> %5$s</label></p>',
				esc_attr( $id ),
				esc_attr( self::KIND_FIELD ),
				esc_attr( $kind->slug() ),
				checked( $current->value, $kind->value, false ),
				esc_html( $kind->label() )
			);
			echo '<p class="description rooster-lms-tpl-kind__help" data-kind="' . esc_attr( (string) $kind->value ) . '">' . esc_html( $help[ $kind->value ] ) . ' <code>' . esc_html( '{{' . implode( '}} {{', $tags[ $kind->value ] ) . '}}' ) . '</code></p>';
		}
		echo '</fieldset>';
		echo '<p class="description">' . esc_html__( 'Course templates are offered in the course box, attendance templates on a live session. The type is shared by every language of the template.', 'rooster-lms' ) . '</p>';
		echo '</div>';
	}

	private static function posted_kind( int $post_id ): ?CertTemplateKind {
		if ( ! Request::posted_nonce_valid( self::KIND_NONCE, self::nonce_action( $post_id ) ) ) {
			return null;
		}
		return CertTemplateKind::from_slug( Request::posted_key( self::KIND_FIELD ) );
	}

	public function render_sessions( $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$templates = self::template_ids( (int) $post->ID );
		$sessions  = 'auto-draft' === $post->post_status || array() === $templates ? array() : Services::live_session_repo()->prime(
			Db::rows(

					'SELECT * FROM %i WHERE certificate_tpl_id IN (' . implode( ',', array_fill( 0, count( $templates ), '%d' ) ) . ') AND state <> %d ORDER BY id DESC LIMIT %d',
					array_merge( array( Db::table( 'live_sessions' ) ), $templates, array( SessionState::TRASHED->value, self::LIMIT ) )

			)
		);
		echo '<div class="rooster-lms rooster-lms-tpl-sessions" data-sessions="' . esc_attr( (string) count( $sessions ) ) . '">';
		if ( array() === $sessions ) {
			echo '<p class="rooster-lms-tpl-sessions__empty">' . esc_html__( 'No live session uses this template yet. Choose it in the "Certificate of attendance" card of a session.', 'rooster-lms' ) . '</p></div>';
			return;
		}
		$titles = Services::live_session_repo()->titles( $sessions, Switcher::current() );
		$can    = current_user_can( Visibility::SCREEN_CAP ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the course writers' capability (Live\Visibility).
		$body   = '';
		foreach ( $sessions as $session ) {
			$label = esc_html( (string) ( $titles[ $session->id ] ?? '' ) );
			if ( $can ) {
				$label = '<a href="' . esc_url( LivePage::edit_url( $session->id ) ) . '">' . $label . '</a>';
			}
			$when  = null !== $session->starts_at ? LiveMarkup::when( $session, new \DateTimeImmutable( $session->starts_at, new \DateTimeZone( 'UTC' ) ) ) : __( 'Not scheduled', 'rooster-lms' );
			$body .= '<tr data-session="' . esc_attr( (string) $session->id ) . '"><td>' . $label . '</td><td>' . esc_html( $when ) . '</td></tr>';
		}
		echo '<p><strong>' . esc_html(
			sprintf(
				/* translators: %s: number of live sessions. */
				_n( 'Used by %s live session', 'Used by %s live sessions', count( $sessions ), 'rooster-lms' ),
				number_format_i18n( count( $sessions ) )
			)
		) . '</strong></p>';
		DataTable::display_bare(
			array( __( 'Live session', 'rooster-lms' ), __( 'First date', 'rooster-lms' ) ),
			$body,
			'rooster-lms-tpl-session-list',
			__( 'Live sessions using this template', 'rooster-lms' )
		);
		echo '<p class="description">' . esc_html__( 'A session chooses its template in its own "Certificate of attendance" card.', 'rooster-lms' ) . '</p>';
		echo '</div>';
	}

	public static function template_ids( int $post_id ): array {
		$ids = array_map( 'intval', array_values( Providers::current()->post_translations( $post_id ) ) );
		$ids = array_values( array_unique( array_filter( array_merge( array( $post_id ), $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		sort( $ids );
		return $ids;
	}

	public static function courses_using( array $template_ids ): array {
		if ( array() === $template_ids ) {
			return array();
		}
		$rows = Db::rows(

				'SELECT * FROM %i WHERE certificate_tpl_id IN (' . implode( ',', array_fill( 0, count( $template_ids ), '%d' ) ) . ') AND state <> %d ORDER BY id DESC LIMIT %d',
				array_merge( array( Db::table( 'courses' ) ), $template_ids, array( ObjectState::TRASHED->value, self::LIMIT ) )

		);
		return self::remember( $rows );
	}

	private static function candidates( array $template_ids ): array {
		global $wpdb;
		$own  = ! current_user_can( 'edit_others_rooster_courses' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- a Rooster post-type capability (Core\Capabilities::post_type_capabilities()).
		$sql  = 'SELECT c.* FROM %i c JOIN %i p ON p.ID = c.home_post_id WHERE c.state <> %d AND ( c.certificate_tpl_id IS NULL OR c.certificate_tpl_id NOT IN (' . implode( ',', array_fill( 0, count( $template_ids ), '%d' ) ) . ') )'
			. " AND p.post_type = %s AND p.post_status IN ('publish', 'draft', 'pending', 'future', 'private')"
			. ( $own ? ' AND p.post_author = %d' : '' )
			. ' ORDER BY p.post_date DESC, p.ID DESC LIMIT %d';
		$args = array_merge( array( Db::table( 'courses' ), $wpdb->posts, ObjectState::TRASHED->value ), $template_ids, array( PostTypes::COURSE ) );
		if ( $own ) {
			$args[] = get_current_user_id();
		}
		$args[] = self::CHOICE_LIMIT;
		return self::remember( Db::rows( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholders only; every value is a replacement.
	}

	private static function remember( array $rows ): array {
		$by_id = array();
		$out   = array();
		foreach ( $rows as $row ) {
			$course               = Course::from_row( $row );
			$by_id[ $course->id ] = $row;
			$out[]                = $course;
		}
		Services::course_repo()->prime( $by_id );
		return $out;
	}

	public function render( $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$templates = self::template_ids( (int) $post->ID );
		$using     = 'auto-draft' === $post->post_status ? array() : self::courses_using( $templates );
		$usable    = in_array( $post->post_status, array( 'publish', 'private' ), true );
		$choices   = $usable ? self::candidates( $templates ) : array();
		$homes     = array_values( array_unique( array_map( static fn( Course $c ): int => $c->home_post_id, array_merge( $using, $choices ) ) ) );
		if ( array() !== $homes ) {
			_prime_post_caches( $homes, false, false );
		}
		$choices = array_values( array_filter( $choices, static fn( Course $c ): bool => current_user_can( 'edit_post', $c->home_post_id ) ) );
		$titles  = Services::posts()->titles( ObjectType::COURSE, array_map( static fn( Course $c ): int => $c->id, array_merge( $using, $choices ) ), Switcher::current() );

		echo '<div class="rooster-lms rooster-lms-tpl-courses" data-courses="' . esc_attr( (string) count( $using ) ) . '">';
		echo wp_kses( self::result_html( (int) $post->ID ), Kses::admin() );
		wp_nonce_field( self::nonce_action( (int) $post->ID ), self::NONCE_FIELD, false );
		$this->render_list( $using, $titles );
		echo '<h4 class="rooster-lms-tpl-courses__add-title">' . esc_html__( 'Use for a course…', 'rooster-lms' ) . '</h4>';
		if ( ! $usable ) {
			echo '<p class="rooster-lms-muted">' . esc_html__( 'Publish the template to use it for courses.', 'rooster-lms' ) . '</p>';
		} elseif ( array() === $choices ) {
			echo '<p class="rooster-lms-muted">' . esc_html__( 'No other courses you can edit.', 'rooster-lms' ) . '</p>';
		} else {
			$names = array();
			foreach ( $choices as $course ) {
				$names[ $course->id ] = (string) ( $titles[ $course->id ]['title'] ?? '#' . $course->id );
			}
			echo '<p><label class="screen-reader-text" for="rooster-lms-tpl-use">' . esc_html__( 'Use for a course…', 'rooster-lms' ) . '</label>';
			echo '<select id="rooster-lms-tpl-use" class="rooster-lms-select" name="' . esc_attr( self::FIELD ) . '[use]">';
			echo '<option value="0">' . esc_html__( '— Choose a course —', 'rooster-lms' ) . '</option>';
			foreach ( Fold::sort_titles( $names ) as $id => $name ) {
				echo '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $name ) . '</option>';
			}
			echo '</select></p>';
			echo '<p class="description">' . esc_html__( 'The course\'s learners get this certificate when they complete it; certificates already issued keep their template.', 'rooster-lms' ) . '</p>';
		}
		echo '<p class="description">' . esc_html__( 'Course changes are saved when you save the template.', 'rooster-lms' ) . '</p>';
		echo '</div>';
	}

	private function render_list( array $using, array $titles ): void {
		if ( array() === $using ) {
			echo '<p class="rooster-lms-tpl-courses__empty">' . esc_html__( 'No course uses this template yet.', 'rooster-lms' ) . '</p>';
			return;
		}
		echo '<p><strong>' . esc_html(
			sprintf(
				/* translators: %s: number of courses. */
				_n( 'Used by %s course', 'Used by %s courses', count( $using ), 'rooster-lms' ),
				number_format_i18n( count( $using ) )
			)
		) . '</strong></p>';
		$body = '';
		$any  = false;
		foreach ( $using as $course ) {
			$entry = $titles[ $course->id ] ?? array(
				'title'   => '#' . $course->id,
				'post_id' => 0,
			);
			$can   = current_user_can( 'edit_post', $course->home_post_id );
			$any   = $any || $can;
			$label = esc_html( $entry['title'] );
			if ( $can ) {
				$link = (string) get_edit_post_link( $course->home_post_id, 'raw' );
				if ( '' !== $link ) {
					$label = '<a href="' . esc_url( $link . '#' . CurriculumMetaBox::CERTIFICATE_ID ) . '">' . $label . '</a>';
				}
			}
			if ( ObjectState::ACTIVE !== $course->state ) {
				$label .= ' <span class="rooster-lms-muted">' . esc_html( ObjectState::ARCHIVED === $course->state ? __( '(archived)', 'rooster-lms' ) : __( '(not published)', 'rooster-lms' ) ) . '</span>';
			}
			$stop = $can
				? sprintf(
					'<input type="checkbox" name="%1$s[stop][%2$d]" value="1" aria-label="%3$s" />',
					esc_attr( self::FIELD ),
					(int) $course->id,
					esc_attr(
						sprintf(
							/* translators: %s: course title. */
							__( 'Stop using it for %s (the course gets the built-in certificate)', 'rooster-lms' ),
							$entry['title']
						)
					)
				)
				: '<span aria-hidden="true">—</span>';
			$body .= '<tr data-course="' . esc_attr( (string) $course->id ) . '"><td>' . $label . '</td><td>' . $stop . '</td></tr>';
		}
		DataTable::display_bare(
			array( __( 'Course', 'rooster-lms' ), new Column( 'stop', __( 'Stop using', 'rooster-lms' ), false, 'center' ) ),
			$body,
			'rooster-lms-tpl-course-list',
			__( 'Courses using this template', 'rooster-lms' )
		);
		if ( $any ) {
			echo '<p class="description">' . esc_html__( 'A course that stops using it gets the built-in certificate. Certificates already issued are kept.', 'rooster-lms' ) . '</p>';
		}
	}

	private static function result_html( int $post_id ): string {
		if ( Request::has( self::RESULT_ARG ) ) {
			$value = Request::key( self::RESULT_ARG );
		} else {
			$kept = BoxResult::take( $post_id, self::ID );
			if ( null === $kept ) {
				return '';
			}
			$value = (string) $kept;
		}
		if ( ctype_digit( $value ) ) {
			$n = (int) $value;
			return Notices::message_html(
				0 === $n ? 'info' : 'success',
				0 === $n
					? __( 'Nothing changed.', 'rooster-lms' )
					: sprintf(
						/* translators: %s: number of courses. */
						_n( 'The certificate of %s course was changed.', 'The certificates of %s courses were changed.', $n, 'rooster-lms' ),
						number_format_i18n( $n )
					)
			);
		}
		$notice = Notices::get( $value );
		return null === $notice ? '' : Notices::message_html( (string) $notice['type'], (string) $notice['message'] );
	}

	public function redirect_location( $location, $post_id = 0 ): string {
		$location = is_string( $location ) ? $location : '';
		$result   = $this->results[ (int) $post_id ] ?? null;
		return null === $result || '' === $location ? $location : add_query_arg( self::RESULT_ARG, (string) $result, $location );
	}

	public function result( int $post_id ): int|string|null {
		return $this->results[ $post_id ] ?? null;
	}

	public function save( $post_id ): void {
		$post_id = (int) $post_id;
		$this->save_kind( $post_id );
		$this->save_post( $post_id );
		if ( isset( $this->results[ $post_id ] ) ) {
			BoxResult::keep( $post_id, self::ID, $this->results[ $post_id ] );
		}
	}

	private function save_kind( int $post_id ): void {
		if ( $post_id <= 0 || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || PostTypes::CERTIFICATE_TPL !== $post->post_type || 'auto-draft' === $post->post_status || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$kind = self::posted_kind( $post_id );
		if ( null !== $kind && Services::cert_templates()->kind_of( $post_id, false ) !== $kind ) {
			Services::cert_templates()->set_kind( $post_id, $kind );
		}
	}

	private function save_post( int $post_id ): void {
		if ( $post_id <= 0 || isset( $this->done[ $post_id ] ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
			|| wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$in = $this->input( $post_id );
		if ( null === $in || ( array() === $in['stop'] && $in['use'] <= 0 ) ) {
			return;
		}
		$this->done[ $post_id ] = true;
		if ( PostTypes::CERTIFICATE_TPL !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			$this->results[ $post_id ] = ErrorCode::FORBIDDEN->value;
			return;
		}
		$templates = self::template_ids( $post_id );
		$courses   = Services::course_repo()->get_many( array_merge( $in['stop'], $in['use'] > 0 ? array( $in['use'] ) : array() ) );
		$changes   = array();
		foreach ( $in['stop'] as $course_id ) {
			$course = $courses[ $course_id ] ?? null;
			if ( null !== $course && null !== $course->certificate_tpl_id && in_array( $course->certificate_tpl_id, $templates, true ) ) {
				$changes[ $course_id ] = 0;
			}
		}
		if ( $in['use'] > 0 ) {
			$course = $courses[ $in['use'] ] ?? null;
			if ( null === $course || ObjectState::TRASHED === $course->state ) {
				$this->results[ $post_id ] = ErrorCode::NOT_FOUND->value;
				return;
			}
			if ( null === $course->certificate_tpl_id || ! in_array( $course->certificate_tpl_id, $templates, true ) ) {
				$changes[ $course->id ] = $post_id;
			}
		}
		foreach ( array_keys( $changes ) as $course_id ) {
			if ( ! current_user_can( 'edit_post', $courses[ $course_id ]->home_post_id ) ) {
				$this->results[ $post_id ] = ErrorCode::FORBIDDEN->value;
				return;
			}
		}
		if ( array() === $changes ) {
			$this->results[ $post_id ] = 0;
			return;
		}
		$actor = Actor::admin( get_current_user_id() );
		try {
			Transaction::run(
				static function () use ( $changes, $courses, $actor ): void {
					foreach ( $changes as $course_id => $template ) {
						$c = $courses[ $course_id ];
						Services::courses()->update_settings( $course_id, new CourseSettings( $c->visibility, $c->enrol_policy, $c->completion_rule, $c->completion_percent, $c->sequential, $template ), $actor );
					}
				}
			);
			$this->results[ $post_id ] = count( $changes );
		} catch ( DomainError $e ) {
			$this->results[ $post_id ] = AdminPost::error_key( $e );
		} catch ( DbError $e ) {
			$this->results[ $post_id ] = ErrorCode::DB->value;
		}
	}

	private function input( int $post_id ): ?array {
		if ( ! Request::posted_nonce_valid( self::NONCE_FIELD, self::nonce_action( $post_id ) ) ) {
			return null;
		}
		$raw  = Request::posted_array( self::FIELD );
		$stop = array();
		foreach ( is_array( $raw['stop'] ?? null ) ? $raw['stop'] : array() as $id => $flag ) {
			if ( absint( $id ) > 0 && ! empty( $flag ) ) {
				$stop[] = absint( $id );
			}
		}
		return array(
			'stop' => array_values( array_unique( $stop ) ),
			'use'  => is_scalar( $raw['use'] ?? null ) ? absint( $raw['use'] ) : 0,
		);
	}
}
