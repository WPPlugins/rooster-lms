<?php

namespace RoosterLMS\Admin\Questions;

use RoosterLMS\Assessment\AnswerVerdict;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuestionView;
use RoosterLMS\Assessment\QuizView;
use RoosterLMS\Assessment\ReviewRenderer;
use RoosterLMS\Assessment\Seeded;
use RoosterLMS\Blocks\QuizMarkup;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;

defined( 'ABSPATH' ) || exit;

final class QuestionPreview {

	public const VERSIONS = 50;

	public const HANDLE = 'rooster-lms-question-preview';

	public static function enqueue_styles(): void {
		$handle = generate_block_asset_handle( 'rooster-lms/quiz', 'style' );
		if ( wp_style_is( $handle, 'registered' ) ) {
			wp_enqueue_style( $handle );
		}
		\RoosterLMS\H5P\Engine::enqueue_question_widgets( \RoosterLMS\H5P\Engine::question_widget_libraries( array( 'single', 'truefalse', 'gaps', 'order', 'match' ) ) );
	}

	public static function enqueue(): void {
		self::enqueue_styles();
		$dir  = \RoosterLMS\Admin\CategoryTreePage::build_dir();
		$root = untrailingslashit( wp_normalize_path( ROOSTER_LMS_DIR ) );
		if ( '' === $dir || ! str_starts_with( $dir . '/', $root . '/' ) || ! is_readable( $dir . '/question-preview.js' ) || ! is_readable( $dir . '/question-preview.asset.php' ) ) {
			return;
		}
		$meta    = include $dir . '/question-preview.asset.php';
		$meta    = is_array( $meta ) ? $meta : array();
		$version = is_string( $meta['version'] ?? null ) ? $meta['version'] : ROOSTER_LMS_VERSION;
		$url     = plugins_url( ltrim( substr( $dir, strlen( $root ) ), '/' ) . '/', ROOSTER_LMS_FILE );
		wp_enqueue_script( self::HANDLE, $url . 'question-preview.js', array_values( array_filter( (array) ( $meta['dependencies'] ?? array() ), 'is_string' ) ), $version, array( 'in_footer' => true ) );
		wp_set_script_translations( self::HANDLE, 'rooster-lms', ROOSTER_LMS_DIR . 'languages' );
		if ( is_readable( $dir . '/question-preview.css' ) ) {
			wp_enqueue_style( self::HANDLE, $url . 'question-preview.css', array( \RoosterLMS\UI\Assets::UI ), $version );
			wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		}
	}

	private static function question( QuestionStore $store, string $uuid ): array {
		$row = Db::row( 'SELECT id, version_id FROM %i WHERE unit_id = %d AND uuid = %s', Db::table( 'questions' ), $store->unit->id, strtolower( $uuid ) );
		if ( null === $row || (int) $row['version_id'] <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'reason' => 'not_saved' ) );
		}
		return array(
			'id'         => (int) $row['id'],
			'version_id' => (int) $row['version_id'],
		);
	}

	public static function render( QuestionStore $store, string $uuid, int $version, string $lang, string $shuffle ): array {
		$q        = self::question( $store, $uuid );
		$versions = array();
		foreach ( Db::rows( 'SELECT id, version_no, created_at FROM %i WHERE question_id = %d ORDER BY version_no DESC LIMIT %d', Db::table( 'question_versions' ), $q['id'], self::VERSIONS ) as $row ) {
			$versions[] = array(
				'id'      => (int) $row['id'],
				'no'      => (int) $row['version_no'],
				'at'      => Format::date( (string) $row['created_at'] ),
				'current' => (int) $row['id'] === $q['version_id'],
			);
		}
		$vid   = in_array( $version, array_column( $versions, 'id' ), true ) ? $version : $q['version_id'];
		$langs = self::languages( $store );
		$lang  = isset( $langs[ $lang ] ) ? $lang : '';
		$view  = Services::quiz_repo()->view( $store->unit->id, $lang, wp_generate_password( 16, false ), array( $q['id'] ), array( $q['id'] => $vid ) );
		$shown = $view->questions[0] ?? null;
		if ( ! $shown instanceof QuestionView ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'reason' => 'not_saved' ) );
		}
		$settings = Services::quizzes()->settings( $store->unit->id );
		$want     = '' === $shuffle ? (bool) $settings->shuffle_options : '1' === $shuffle;
		$display  = Services::quiz_repo()->displays( $store->unit->id, array( $q['id'] => $vid ), $lang )[ $q['id'] ] ?? null;
		$shown    = self::shuffled( $shown, $want, null === $display ? array() : $display->uuids( 0 ) );
		$one      = new QuizView( $store->unit->id, array( $shown ), $shown->points );
		$form     = QuizMarkup::form(
			$one,
			QuizMarkup::gap_uuids( $one, array( $q['id'] => $vid ) ),
			false,
			array(
				'total'   => 1,
				'prefix'  => 'preview',
				'widgets' => $settings->widgets,
			)
		);
		return array(
			'question'         => $shown->uuid,
			'type'             => $shown->type->slug(),
			'max'              => $shown->points,
			'html'             => $form['html'],
			'order'            => (object) $form['order'],
			'version'          => $vid,
			'versions'         => $versions,
			'lang'             => $lang,
			'langs'            => array_values( $langs ),
			'shuffle'          => $want,
			'shuffle_default'  => (bool) $settings->shuffle_options,
			'explanation_html' => null === $display ? '' : wp_kses_post( $display->explanation ),
		);
	}

	private static function shuffled( QuestionView $q, bool $shuffle, array $order ): QuestionView {
		if ( QuestionType::ORDER === $q->type || array() === $q->options ) {
			return $q;
		}
		$options = $q->options;
		if ( $shuffle ) {
			$options = Seeded::shuffle( $options, wp_generate_password( 16, false ) . '|' . $q->uuid );
		} else {
			$at = array_flip( $order );
			usort( $options, static fn( $a, $b ): int => ( $at[ $a->uuid ] ?? PHP_INT_MAX ) <=> ( $at[ $b->uuid ] ?? PHP_INT_MAX ) );
		}
		return new QuestionView( $q->id, $q->uuid, $q->type, $q->points, $q->text, $options, $q->targets, $q->gap_count, $q->gaps, $q->meta );
	}

	private static function languages( QuestionStore $store ): array {
		$out = array(
			'' => array(
				'code' => '',
				'name' => Names::native_name( Names::default_language() ),
			),
		);
		foreach ( Providers::current()->post_translations( $store->post_id ) as $code => $post_id ) {
			$code = (string) $code;
			if ( (int) $post_id !== $store->post_id && (int) $post_id > 0 && '' !== $code && Names::default_language() !== $code ) {
				$out[ $code ] = array(
					'code' => $code,
					'name' => Names::native_name( $code ),
				);
			}
		}
		return $out;
	}

	public static function check( QuestionStore $store, string $uuid, int $version, array $response ): array {
		$row = Db::row(

				"SELECT v.id, v.question_id, v.version_no, v.points, v.answer_key, s.display, s.exact FROM %i q JOIN %i v ON v.question_id = q.id AND v.id = IF( %d > 0, %d, q.version_id ) LEFT JOIN %i s ON s.version_id = v.id AND s.lang = '' WHERE q.unit_id = %d AND q.uuid = %s",
				Db::table( 'questions' ),
				Db::table( 'question_versions' ),
				$version,
				$version,
				Db::table( 'question_snapshots' ),
				$store->unit->id,
				strtolower( $uuid )

		);
		if ( null === $row ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'reason' => 'not_saved' ) );
		}
		$vid = (int) $row['id'];
		Services::quiz_repo()->prime_version( $row );
		if ( null !== $row['display'] ) {
			Services::snapshots()->prime( $vid, '', (string) $row['display'], 1 === (int) $row['exact'] );
		}
		$v       = Services::quiz_repo()->versions( array( $vid ) )[ $vid ];
		$display = null === $row['display'] ? null : ( Services::snapshots()->home( array( $vid ) )[ $vid ] ?? null );
		$graded  = Services::grader()->grade( $v['key'], (float) $v['points'], $response );
		$essay   = AnswerVerdict::PENDING === $graded->verdict;
		return array(
			'version'          => $vid,
			'verdict'          => $graded->verdict->slug(),
			'label'            => \RoosterLMS\Assessment\QuizTry::verdict_label( $graded->verdict ),
			'points'           => $graded->points,
			'max'              => $graded->max_points,
			'points_text'      => ReviewRenderer::points_label( $graded ),
			'options'          => (object) $graded->option_verdicts,
			'gaps'             => (object) $graded->gap_verdicts,
			'correct'          => ReviewRenderer::public_key( $v['key'] ),
			'explanation_html' => null === $display ? '' : wp_kses_post( $display->explanation ),
			'essay'            => $essay,
		);
	}
}
