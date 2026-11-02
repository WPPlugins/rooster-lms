<?php

namespace RoosterLMS\Demo;

use RoosterLMS\Assessment\Delivery;
use RoosterLMS\Assessment\PolicyValues;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\QuizSettings;
use RoosterLMS\Assessment\ReviewMode;
use RoosterLMS\Content\CompletionRule;
use RoosterLMS\Content\CourseSettings;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Core\Settings;
use RoosterLMS\CourseBuilder\Lessons\UnitFactory;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Feedback\FeedbackForm;
use RoosterLMS\Feedback\FeedbackPrivacy;
use RoosterLMS\Feedback\FeedbackScope;
use RoosterLMS\H5P\Engine;
use RoosterLMS\I18n\Language;
use RoosterLMS\Import\Lms\Undo;

defined( 'ABSPATH' ) || exit;

final class Demo {

	public const OPTION = 'rooster_lms_demo';

	public const VERSION = 1;

	public const IMAGE = 'assets/demo/hotel-room.webp';

	public const PLUGIN_PAGES = '_rooster_plugin_pages';

	public static function record(): array {
		$record = get_option( self::OPTION, array() );
		return is_array( $record ) ? $record : array();
	}

	public static function installed(): bool {
		$record = self::record();
		return ! empty( $record['course'] ) && null !== Services::course_repo()->get( (int) $record['course'] );
	}

	public static function page_url(): string {
		$page = (int) ( self::record()['page'] ?? 0 );
		return $page > 0 && self::installed() ? (string) get_permalink( $page ) : '';
	}

	public static function course_url(): string {
		$post = (int) ( self::record()['course_post'] ?? 0 );
		return $post > 0 && self::installed() ? (string) get_permalink( $post ) : '';
	}

	public static function install( Actor $actor, bool $hub = false ): array {
		if ( self::installed() ) {
			DomainError::raise( \RoosterLMS\Domain\ErrorCode::INVALID, array( 'reason' => 'installed' ) );
		}
		$switched = function_exists( 'switch_to_locale' ) && determine_locale() !== get_locale() && switch_to_locale( get_locale() );
		try {
			$record                  = array(
				'version'      => self::VERSION,
				'lang'         => Language::site_language(),
				'installed_at' => gmdate( 'Y-m-d H:i:s' ),
				'course'       => 0,
				'course_post'  => 0,
				'sections'     => 0,
				'posts'        => array(),
				'units'        => array(),
				'quizzes'      => array(),
				'h5p'          => array(),
				'attachments'  => array(),
				'skipped'      => array(),
				'keys'         => array(),
				'page'         => 0,
				'forms'        => array(),
				'hub'          => array(),
			);
			$image                   = self::image();
			$record['attachments'][] = $image;
			self::save( $record );
			$contents      = self::contents( $actor, $record, $hub );
			$record['h5p'] = array_values( $contents );
			self::save( $record );
			self::course( $actor, $record, $image, $contents );
			self::feedback( $actor, $record );
			self::page( $record );
			return $record;
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	public static function remove( Actor $actor ): array {
		$record = self::record();
		$out    = array(
			'courses'     => 0,
			'units'       => 0,
			'posts'       => 0,
			'h5p'         => 0,
			'attachments' => 0,
		);
		if ( array() === $record ) {
			return $out;
		}
		foreach ( array_map( 'intval', (array) ( $record['forms'] ?? array() ) ) as $form ) {
			self::delete_form( $form );
		}
		$course = (int) ( $record['course'] ?? 0 );
		if ( $course > 0 ) {
			$out['courses'] = count( Undo::delete_courses( array( $course ) ) );
		}
		$quizzes = array_map( 'intval', (array) ( $record['quizzes'] ?? array() ) );
		$units   = array_values( array_diff( array_map( 'intval', (array) ( $record['units'] ?? array() ) ), $quizzes ) );
		if ( array() !== $quizzes ) {
			Undo::delete_quizzes( $quizzes );
		}
		if ( array() !== $units ) {
			Undo::delete_units( $units );
		}
		$out['units'] = count( $quizzes ) + count( $units );
		foreach ( array_map( 'intval', (array) ( $record['posts'] ?? array() ) ) as $post_id ) {
			if ( $post_id > 0 && null !== get_post( $post_id ) && false !== wp_delete_post( $post_id, true ) ) {
				++$out['posts'];
			}
		}
		foreach ( array_map( 'intval', (array) ( $record['h5p'] ?? array() ) ) as $content_id ) {
			try {
				Engine::delete_with_results( $content_id, $actor );
				++$out['h5p'];
			} catch ( DomainError $e ) {
				unset( $e );
			}
		}
		foreach ( array_map( 'intval', (array) ( $record['attachments'] ?? array() ) ) as $attachment ) {
			if ( $attachment > 0 && false !== wp_delete_attachment( $attachment, true ) ) {
				++$out['attachments'];
			}
		}
		delete_option( self::OPTION );
		Settings::update( array( 'demo_page' => 0 ) );
		Services::reset();
		return $out;
	}

	private static function save( array $record ): void {
		update_option( self::OPTION, $record, false );
	}

	private static function image(): int {
		$source = ROOSTER_LMS_DIR . self::IMAGE;
		$bits   = is_readable( $source ) ? wp_upload_bits( 'rooster-lms-demo-hotel-room.webp', null, (string) file_get_contents( $source ) ) : array( 'error' => 'missing' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of the plugin.
		if ( ! empty( $bits['error'] ) ) {
			return 0;
		}
		$id = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/webp',
				'post_title'     => __( 'Hotel room seen from above', 'rooster-lms' ),
				'post_content'   => __( 'A hotel room seen from above: a bed, an armchair, a desk, a wardrobe and a bathroom.', 'rooster-lms' ),
				'post_status'    => 'inherit',
			),
			$bits['file']
		);
		if ( ! is_int( $id ) || $id <= 0 ) {
			return 0;
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $bits['file'] ) );
		return $id;
	}

	private static function contents( Actor $actor, array &$record, bool $hub ): array {
		if ( ! Engine::available() ) {
			$record['skipped'][] = 'h5p';
			return array();
		}
		$plan    = DemoContent::contents();
		$bundled = array_flip( array_column( \RoosterLMS\H5P\Libraries::bundled(), 'name' ) );
		foreach ( $plan as $content ) {
			if ( isset( $bundled[ $content['library'] ] ) && '' === Engine::installed_library( $content['library'] ) ) {
				try {
					Engine::install_bundled( Actor::system() );
				} catch ( DomainError $e ) {
					unset( $e );
				}
				break;
			}
		}
		self::quiz_set( $actor, $record );
		if ( $hub ) {
			self::from_hub( $actor, $record );
		}
		$out = array();
		foreach ( $plan as $key => $content ) {
			$library = Engine::installed_library( $content['library'] );
			if ( '' === $library ) {
				$record['skipped'][] = $content['library'];
				continue;
			}
			$files = array();
			$param = self::media_params( $content['params'], $files );
			try {
				$out[ $key ] = Engine::save_completed( $library, $param, $content['title'], $actor, (string) $record['lang'] );
				self::copy_media( $out[ $key ], $files );
			} catch ( DomainError $e ) {
				$record['skipped'][] = $content['library'];
			}
		}
		$record['skipped'] = array_values( array_unique( $record['skipped'] ) );
		return $out;
	}

	public static function hub_types(): array {
		$bundled = array();
		foreach ( \RoosterLMS\H5P\Libraries::bundled() as $library ) {
			$bundled[ $library['name'] ] = true;
		}
		$installed = \RoosterLMS\H5P\Libraries::installed_versions();
		$out       = array();
		foreach ( DemoContent::contents() as $content ) {
			if ( ! isset( $bundled[ $content['library'] ] ) && ! isset( $installed[ $content['library'] ] ) ) {
				$out[ $content['library'] ] = true;
			}
		}
		return array_keys( $out );
	}

	private static function quiz_set( Actor $actor, array &$record ): void {
		if ( ! Engine::available() || array() === array_intersect( self::hub_types(), Engine::quiz_set_status()['missing'] ) ) {
			return;
		}
		try {
			$done               = Engine::install_quiz_set( $actor );
			$record['quiz_set'] = (int) $done['version'];
		} catch ( DomainError $e ) {
			unset( $e );
		}
	}

	private static function from_hub( Actor $actor, array &$record ): void {
		$types = self::hub_types();
		if ( array() === $types || ! Engine::available() ) {
			return;
		}
		try {
			if ( ! \RoosterLMS\H5P\Libraries::hub_enabled() ) {
				\RoosterLMS\Core\Settings::update( array( 'h5p_hub_enabled' => true ) );
			}
			$status = Engine::hub_status();
			if ( ! $status['registered'] ) {
				Engine::hub_register( $actor );
			}
			if ( 0 === (int) $status['types'] ) {
				Engine::hub_refresh( $actor );
			}
		} catch ( DomainError $e ) {
			unset( $e );
			return;
		}
		foreach ( $types as $type ) {
			try {
				Engine::install_from_hub( $type, $actor );
				$record['hub'][] = $type;
			} catch ( DomainError $e ) {
				unset( $e );
			}
		}
		self::save( $record );
	}

	private static function media_params( array $params, array &$files ): array {
		$list = array_is_list( $params );
		foreach ( $params as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}
			if ( is_string( $value['demo_media'] ?? null ) ) {
				$file = self::media_file( $value['demo_media'] );
				if ( null === $file ) {
					unset( $params[ $key ] );
					continue;
				}
				$files[ $file['path'] ] = basename( $value['demo_media'] );
				$params[ $key ]         = $file;
				continue;
			}
			$params[ $key ] = self::media_params( $value, $files );
		}
		return $list ? array_values( $params ) : $params;
	}

	private static function media_file( string $name ): ?array {
		$types  = array(
			'png' => array( 'image/png', 'images' ),
			'jpg' => array( 'image/jpeg', 'images' ),
			'mp4' => array( 'video/mp4', 'videos' ),
			'mp3' => array( 'audio/mpeg', 'audios' ),
		);
		$name   = basename( $name );
		$source = ROOSTER_LMS_DIR . 'assets/demo/' . $name;
		$kind   = $types[ strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ] ?? null;
		if ( null === $kind || ! is_readable( $source ) ) {
			return null;
		}
		$out = array(
			'path'      => $kind[1] . '/' . $name,
			'mime'      => $kind[0],
			'copyright' => array( 'license' => 'U' ),
		);
		if ( 'images' === $kind[1] ) {
			$size = wp_getimagesize( $source );
			if ( is_array( $size ) ) {
				$out['width']  = (int) $size[0];
				$out['height'] = (int) $size[1];
			}
		}
		return $out;
	}

	private static function copy_media( int $content, array $files ): void {
		foreach ( $files as $path => $name ) {
			$target = \RoosterLMS\H5P\Paths::dir( 'content/' . $content . '/' . $path );
			if ( wp_mkdir_p( dirname( $target ) ) ) {
				copy( ROOSTER_LMS_DIR . 'assets/demo/' . $name, $target );
			}
		}
	}

	private static function course( Actor $actor, array &$record, int $image, array $contents ): void {
		$plan                  = DemoContent::course();
		$post_id               = self::post( PostTypes::COURSE, (string) $plan['title'], (string) $plan['content'], (string) $plan['excerpt'] );
		$record['posts'][]     = $post_id;
		$record['course_post'] = $post_id;
		self::save( $record );
		$course = Services::courses()->ensure_course_for_post( $post_id );
		Services::courses()->sync_post_state( $post_id );
		$record['course'] = $course;
		self::save( $record );
		Services::courses()->update_settings( $course, new CourseSettings( CourseVisibility::PUBLIC, EnrolPolicy::OPEN, CompletionRule::ALL_REQUIRED, 100 ), $actor );
		if ( $image > 0 ) {
			set_post_thumbnail( $post_id, $image );
		}
		foreach ( $plan['sections'] as $section ) {
			$section_id = Services::curriculum()->add_section( $course, (string) $section['title'], $actor )->id;
			++$record['sections'];
			foreach ( $section['lessons'] as $lesson ) {
				$unit = self::lesson( $actor, $record, $lesson, $image, $contents );
				if ( $unit > 0 ) {
					foreach ( Services::curriculum()->add_units( $course, array( $unit ), $section_id, $actor ) as $item ) {
						Services::curriculum()->set_item_flags( (int) $item, null, true, $actor );
					}
				}
				self::save( $record );
			}
		}
		Services::reset();
	}

	private static function feedback( Actor $actor, array &$record ): void {
		$plan              = DemoContent::feedback();
		$unit              = self::lesson( $actor, $record, $plan, 0, array() );
		$form              = Services::feedback()->set_form( new FeedbackForm( 0, $unit, 0, (int) $record['course'], FeedbackScope::COURSE_END->value, FeedbackPrivacy::CONFIDENTIAL, false, 0, FeedbackForm::ACTIVE ), Actor::system() );
		$record['forms'][] = $form->id;
		self::save( $record );
	}

	private static function delete_form( int $form ): void {
		global $wpdb;
		if ( $form <= 0 ) {
			return;
		}
		$responses = array_map( 'intval', \RoosterLMS\Data\Db::col( SqlPart::of( 'SELECT id FROM %i WHERE form_id = %d', \RoosterLMS\Data\Db::table( 'feedback_responses' ), $form ) ) );
		if ( array() !== $responses ) {
			\RoosterLMS\Data\Db::query( SqlPart::of( 'DELETE FROM %i WHERE response_id IN (' . implode( ',', array_fill( 0, count( $responses ), '%d' ) ) . ')', array_merge( array( \RoosterLMS\Data\Db::table( 'feedback_answers' ) ), $responses ) ) );
			\RoosterLMS\Data\Db::query( SqlPart::of( 'DELETE FROM %i WHERE form_id = %d', \RoosterLMS\Data\Db::table( 'feedback_responses' ), $form ) );
		}
		try {
			Services::feedback()->delete_form( $form, Actor::system() );
		} catch ( DomainError $e ) {
			unset( $e );
		}
	}

	private static function page( array &$record ): void {
		$texts   = DemoContent::page();
		$course  = (int) $record['course_post'];
		$content = '<!-- wp:paragraph --><p>' . esc_html( $texts['intro'] ) . '</p><!-- /wp:paragraph -->';
		foreach ( array( 'all', 'case', 'survey' ) as $key ) {
			$quiz = (int) ( $record['keys'][ $key ] ?? 0 );
			if ( $quiz <= 0 ) {
				continue;
			}
			$content .= "\n\n<!-- wp:heading --><h2 class=\"wp-block-heading\">" . esc_html( $texts[ $key ] ) . '</h2><!-- /wp:heading -->';
			if ( 'all' === $key ) {
				$content .= "\n\n<!-- wp:paragraph --><p>" . esc_html( $texts['all_text'] ) . '</p><!-- /wp:paragraph -->'
					. "\n\n<!-- wp:buttons --><div class=\"wp-block-buttons\"><!-- wp:button --><div class=\"wp-block-button\"><a class=\"wp-block-button__link wp-element-button\" href=\"" . esc_url( (string) get_permalink( $quiz ) ) . '">' . esc_html( $texts['all_open'] ) . '</a></div><!-- /wp:button --></div><!-- /wp:buttons -->';
				continue;
			}
			$content .= "\n\n" . serialize_block(
				array(
					'blockName'    => 'rooster-lms/quiz',
					'attrs'        => array(
						'quizPost'   => $quiz,
						'coursePost' => $course,
					),
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array(),
				)
			);
		}
		$content          .= "\n\n<!-- wp:heading --><h2 class=\"wp-block-heading\">" . esc_html( $texts['links'] ) . '</h2><!-- /wp:heading -->'
			. "\n\n<!-- wp:shortcode -->[" . DemoLinks::SHORTCODE . ']<!-- /wp:shortcode -->';
		$record['page']    = self::post( 'page', $texts['title'], $content );
		$record['posts'][] = $record['page'];
		update_post_meta( (int) $record['page'], self::PLUGIN_PAGES, array( 'rooster-lms' ) );
		self::save( $record );
		Settings::update( array( 'demo_page' => (int) $record['page'] ) );
	}

	private static function lesson( Actor $actor, array &$record, array $lesson, int $image, array $contents ): int {
		$title = (string) $lesson['title'];
		switch ( $lesson['kind'] ) {
			case 'h5p':
				$content = (int) ( $contents[ (string) $lesson['h5p'] ] ?? 0 );
				if ( $content <= 0 ) {
					return 0;
				}
				list( $unit, $post_id ) = UnitFactory::standalone( 'h5p', $title, $actor );
				wp_update_post(
					array(
						'ID'          => $post_id,
						'post_status' => 'publish',
					)
				);
				$record['posts'][] = $post_id;
				$record['units'][] = $unit;
				Services::courses()->set_unit_settings( $unit, array( 'content_id' => $content ), $actor );
				return $unit;
			case 'quiz':
				$post_id             = self::post( PostTypes::QUIZ, $title, DemoBuilder::quiz( $lesson, $image, $contents ) );
				$record['posts'][]   = $post_id;
				$unit                = Services::courses()->ensure_unit_for_post( $post_id );
				$record['units'][]   = $unit;
				$record['quizzes'][] = $unit;
				Services::courses()->sync_post_state( $post_id );
				Services::quizzes()->update_settings( $unit, self::quiz_settings( $lesson ), $actor );
				Services::quiz_sync()->sync_post( $post_id, $actor );
				if ( ! empty( $lesson['key'] ) ) {
					$record['keys'][ (string) $lesson['key'] ] = $post_id;
				}
				return $unit;
			default:
				$post_id           = self::post( PostTypes::LESSON, $title, (string) $lesson['content'] );
				$record['posts'][] = $post_id;
				$unit              = Services::courses()->ensure_unit_for_post( $post_id );
				$record['units'][] = $unit;
				Services::courses()->sync_post_state( $post_id );
				return $unit;
		}
	}

	private static function quiz_settings( array $lesson ): QuizSettings {
		return new QuizSettings(
			pass_percent: 50,
			review: ReviewMode::FULL,
			retake_after_pass: true,
			shuffle_options: ! empty( $lesson['shuffle_options'] ),
			mode: empty( $lesson['survey'] ) ? QuizMode::GRADED : QuizMode::SURVEY,
			policy: empty( $lesson['sequential'] ) ? new PolicyValues() : new PolicyValues( delivery: Delivery::SEQUENTIAL, allow_back: true ),
			widgets: true
		);
	}

	private static function post( string $type, string $title, string $content, string $excerpt = '' ): int {
		$id = wp_insert_post(
			array(
				'post_type'    => $type,
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_content' => wp_slash( $content ),
				'post_excerpt' => $excerpt,
			),
			true
		);
		if ( ! is_int( $id ) || $id <= 0 ) {
			DomainError::raise( \RoosterLMS\Domain\ErrorCode::INVALID, array( 'reason' => 'post' ) );
		}
		return $id;
	}
}
