<?php

namespace RoosterLMS\CourseBuilder;

use RoosterLMS\Admin\Request;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\CourseBuilder\Lessons\Kinds;
use RoosterLMS\CourseBuilder\Lessons\PickerScript;
use RoosterLMS\CourseBuilder\Lessons\UnitFactory;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class NewItem {

	public const ARG = 'new';

	public const ACTION = 'rooster_lms_designer_new';

	public const KEEP_BLOCK = 'rl_editor';

	public const ERROR_ARG = 'rl_new_error';

	public const TYPES = array(
		'course' => PostTypes::COURSE,
		'lesson' => PostTypes::LESSON,
		'quiz'   => PostTypes::QUIZ,
	);

	public static function register(): void {
		add_action( 'load-post-new.php', array( self::class, 'redirect' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	public static function kind( string $value ): string {
		return isset( self::TYPES[ $value ] ) ? $value : '';
	}

	public static function may( string $kind, int $user_id ): bool {
		if ( 'lesson' === $kind || 'quiz' === $kind ) {
			return Kinds::can_create( $kind, $user_id );
		}
		$type = get_post_type_object( PostTypes::COURSE );
		$cap  = null === $type ? '' : (string) ( $type->cap->create_posts ?? $type->cap->edit_posts );
		return 'course' === $kind && '' !== $cap && $user_id > 0 && user_can( $user_id, $cap ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the course post type's create capability.
	}

	public const KIND_ARG = 'kind';

	public static function url( string $kind, string $unit_kind = '' ): string {
		$args = array(
			'page'    => BuilderPage::SLUG,
			self::ARG => $kind,
		);
		if ( 'lesson' === $kind && '' !== self::preset( $unit_kind ) ) {
			$args[ self::KIND_ARG ] = $unit_kind;
		}
		return \RoosterLMS\Admin\View::link( add_query_arg( $args, admin_url( 'admin.php' ) ) );
	}

	public static function preset( string $unit_kind ): string {
		return 'quiz' !== $unit_kind && in_array( $unit_kind, Kinds::ALL, true ) ? $unit_kind : '';
	}

	public static function block_url( string $kind ): string {
		return \RoosterLMS\Admin\View::url(
			add_query_arg(
				array(
					'post_type'      => self::TYPES[ $kind ] ?? PostTypes::COURSE,
					self::KEEP_BLOCK => EditorPreference::BLOCK,
				),
				admin_url( 'post-new.php' )
			)
		);
	}

	public static function target( array $query, int $user_id ): string {
		$type = is_string( $query['post_type'] ?? null ) ? $query['post_type'] : 'post';
		$kind = (string) array_search( $type, self::TYPES, true );
		if ( '' === $kind || $user_id <= 0 ) {
			return '';
		}
		$lang = is_string( $query['lang'] ?? null ) ? strtolower( $query['lang'] ) : '';
		unset( $query['post_type'], $query['lang'] );
		if ( array() !== $query || ( '' !== $lang && 'all' !== $lang && Names::default_language() !== $lang ) ) {
			return '';
		}
		if ( EditorPreference::DESIGNER !== EditorPreference::for_user( $user_id ) || ! self::may( $kind, $user_id ) ) {
			return '';
		}
		return self::url( $kind );
	}

	public static function redirect(): void {
		$query = array( 'post_type' => Request::post_type() );
		$lang  = apply_filters( 'wpml_current_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own filter.
		if ( is_string( $lang ) && '' !== $lang ) {
			$query['lang'] = $lang;
		}
		if ( Request::has( self::KEEP_BLOCK ) ) {
			$query['other'] = '1';
		}
		$url = self::target( $query, get_current_user_id() );
		if ( '' !== $url ) {
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( $url ) );
			exit;
		}
	}

	public static function enqueue( string $kind ): void {
		if ( 'lesson' !== $kind || ! PickerScript::enqueue() ) {
			return;
		}
		$facts = Kinds::picker( get_current_user_id(), false );
		wp_add_inline_script(
			PickerScript::HANDLE,
			'(function(){var f=document.getElementById("rl-cb-new-form");if(!f){return;}var k=f.querySelector("input[name=kind]");'
			. 'f.addEventListener("submit",function(e){if(k.value||!window.roosterLms||!window.roosterLms.lessonPicker){return;}e.preventDefault();'
			. 'window.roosterLms.lessonPicker.open({courseId:0,facts:' . wp_json_encode( $facts ) . ',sections:[],onPick:function(kind){k.value=kind;f.submit();}});});})();'
		);
	}

	public static function html( string $kind, int $user_id ): string {
		$html = Card::open_html( BuilderPage::PAGE, 'new_' . $kind, array( 'pin' => false ) );
		if ( ! self::may( $kind, $user_id ) ) {
			return $html . Ui::notice( __( 'You may not create this.', 'rooster-lms' ), 'warning' ) . Card::close_html();
		}
		$error = Request::key( self::ERROR_ARG );
		if ( '' !== $error ) {
			$html .= Ui::notice( 'kind_unavailable' === $error ? __( 'This lesson type is not available on this site. Choose another one.', 'rooster-lms' ) : __( 'It could not be created. Try again.', 'rooster-lms' ), 'error' );
		}
		$preset = 'lesson' === $kind ? self::preset( Request::key( self::KIND_ARG ) ) : '';
		$label  = match ( $kind ) {
			'lesson' => 'assignment' === $preset ? __( 'Assignment title', 'rooster-lms' ) : __( 'Lesson title', 'rooster-lms' ),
			'quiz' => __( 'Quiz title', 'rooster-lms' ),
			default => __( 'Course title', 'rooster-lms' ),
		};
		$button = match ( $kind ) {
			'lesson' => 'assignment' === $preset ? __( 'Create the assignment', 'rooster-lms' ) : ( '' !== $preset ? __( 'Create the lesson', 'rooster-lms' ) : __( 'Choose the type and create', 'rooster-lms' ) ),
			'quiz' => __( 'Create the quiz', 'rooster-lms' ),
			default => __( 'Create the course', 'rooster-lms' ),
		};
		$html .= '<form id="rl-cb-new-form" class="rl-cb-new" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">'
			. '<input type="hidden" name="' . esc_attr( self::ARG ) . '" value="' . esc_attr( $kind ) . '">'
			. ( 'lesson' === $kind ? '<input type="hidden" name="kind" value="' . esc_attr( $preset ) . '">' : '' )
			. wp_nonce_field( self::ACTION, '_wpnonce', true, false )
			. Card::rows_html(
				array(
					Field::row(
						$label,
						'<input type="text" class="' . esc_attr( Ui::input_class( 'rooster-lms-input regular-text' ) ) . '" id="rl-cb-new-title" name="title" maxlength="200" autocomplete="off" required autofocus>',
						'',
						array(
							'for'      => 'rl-cb-new-title',
							'required' => true,
						)
					),
				)
			)
			. '</form>'
			. Card::footer_html()
			. Ui::button(
				$button,
				'primary',
				array(
					'type' => 'submit',
					'form' => 'rl-cb-new-form',
				)
			) . ' '
			. Ui::button(
				__( 'Use the block editor instead', 'rooster-lms' ),
				'ghost',
				array( 'href' => self::block_url( $kind ) )
			);
		return $html . Card::close_html();
	}

	public static function create( string $kind, string $title, string $unit_kind, int $user_id ): string {
		if ( '' === self::kind( $kind ) || ! self::may( $kind, $user_id ) ) {
			DomainError::raise( \RoosterLMS\Domain\ErrorCode::FORBIDDEN );
		}
		$actor = Actor::admin( $user_id );
		if ( 'course' !== $kind ) {
			list( $unit ) = UnitFactory::standalone( 'quiz' === $kind ? 'quiz' : ( '' !== $unit_kind ? $unit_kind : 'text' ), $title, $actor );
			return add_query_arg(
				array(
					'page'   => BuilderPage::SLUG,
					'lesson' => $unit,
				),
				admin_url( 'admin.php' )
			);
		}
		$title   = trim( sanitize_text_field( $title ) );
		$post_id = (int) Switcher::with(
			Names::default_language(),
			static fn() => wp_insert_post(
				array(
					'post_type'   => PostTypes::COURSE,
					'post_title'  => '' !== $title ? mb_substr( $title, 0, 200 ) : __( 'New course', 'rooster-lms' ),
					'post_status' => 'draft',
					'post_author' => $user_id,
				),
				false,
				false
			),
			false
		);
		$course  = $post_id > 0 ? Services::courses()->ensure_course_for_post( $post_id ) : 0;
		if ( $course <= 0 ) {
			if ( $post_id > 0 ) {
				wp_delete_post( $post_id, true );
			}
			DomainError::raise( \RoosterLMS\Domain\ErrorCode::INVALID, array( 'reason' => 'create' ) );
		}
		return BuilderPage::url( $course, 'curriculum' );
	}

	public static function handle(): void {
		if ( ! Request::posted_nonce_valid( '_wpnonce', self::ACTION ) ) {
			wp_die( esc_html__( 'The link has expired. Go back and try again.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$kind = self::kind( Request::posted_key( self::ARG ) );
		if ( '' === $kind ) {
			wp_die( esc_html__( 'The link has expired. Go back and try again.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		try {
			$url = self::create( $kind, Request::posted_text( 'title', 200 ), Request::posted_key( 'kind' ), get_current_user_id() );
		} catch ( DomainError $e ) {
			$reason = (string) ( $e->data['reason'] ?? '' );
			$url    = add_query_arg( self::ERROR_ARG, '' !== $reason ? sanitize_key( $reason ) : 'create', self::url( $kind ) );
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( $url ) );
		exit;
	}
}
