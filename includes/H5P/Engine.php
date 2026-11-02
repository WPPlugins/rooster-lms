<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;

defined( 'ABSPATH' ) || exit;

final class Engine {

	public static function available(): bool {
		return LoaderStatus::READY === Loader::status();
	}

	public static function status(): LoaderStatus {
		return Loader::status();
	}

	public static function version(): string {
		return Loader::PLUGIN_VERSION;
	}

	public static function api_version(): string {
		return Loader::CORE_API['major'] . '.' . Loader::CORE_API['minor'];
	}

	public static function libraries( array $filter = array() ): array {
		return Libraries::rows( $filter );
	}

	public static function install_from_package( string $path, Actor $actor, bool $only_libraries = false, string $lang = 'en' ): array {
		return Libraries::install_from_package( $path, $actor, $only_libraries, Framework::SOURCE_UPLOAD, $lang );
	}

	public static function install_bundled( Actor $actor ): array {
		return Libraries::install_bundled( $actor );
	}

	public static function quiz_set_status(): array {
		return QuizSet::status();
	}

	public static function install_quiz_set( Actor $actor, string $url = '' ): array {
		return QuizSet::install( $actor, $url );
	}

	public static function delete_library( int $library_id, Actor $actor ): void {
		Libraries::delete( $library_id, $actor );
	}

	public static function hub_status(): array {
		return Libraries::hub_status();
	}

	public static function hub_register( Actor $actor ): string {
		return Libraries::hub_register( $actor );
	}

	public static function hub_refresh( Actor $actor ): int {
		return Libraries::hub_refresh( $actor );
	}

	public static function hub_types(): array {
		return Libraries::hub_types();
	}

	public static function install_from_hub( string $machine_name, Actor $actor ): array {
		return Libraries::install_from_hub( $machine_name, $actor );
	}

	public static function save( ?int $content_id, string $library, array|string $parameters, array $metadata, Actor $actor, string $lang ): int {
		return Contents::save( $content_id, $library, $parameters, $metadata, $actor, $lang );
	}

	public static function delete( int $content_id, Actor $actor ): void {
		Contents::delete( $content_id, $actor );
	}

	public static function duplicate( int $content_id, Actor $actor ): int {
		return Contents::duplicate( $content_id, $actor );
	}

	public static function export( int $content_id ): string {
		return Exports::build( $content_id );
	}

	public static function upgrade_content( int $content_id, int $to_library_id, Actor $actor ): bool {
		return Upgrades::upgrade_content( $content_id, $to_library_id, $actor );
	}

	public static function contents( array $filter = array(), int $page = 1, int $per_page = 25 ): array {
		return Contents::rows( $filter, $page, $per_page );
	}

	public static function content( int $content_id ): ?array {
		return Contents::find( $content_id );
	}

	public static function archive_content( int $content_id, Actor $actor, bool $archive = true ): void {
		Contents::archive( $content_id, $actor, $archive );
	}

	public static function upgrades( int $library_id ): array {
		return Upgrades::available( $library_id );
	}

	public static function upgrade_info( string $name, int $major, int $minor ): array {
		return Upgrades::library_info( $name, $major, $minor );
	}

	public static function upgrade_progress( int $library_id, int $to_library_id, ?array $params, array $skipped, Actor $actor ): array {
		return Upgrades::progress( $library_id, $to_library_id, $params, $skipped, $actor );
	}

	public static function import_counts(): array {
		return Importer::plugin_counts();
	}

	public static function import_from_plugin( Actor $actor, bool $dry_run = false ): array {
		return Importer::from_plugin( $actor, $dry_run );
	}

	public static function import_package( string $path, Actor $actor, string $lang = 'en' ): array {
		return Importer::from_package( $path, $actor, $lang );
	}

	public static function render( int $content_id, int $user_id, string $lang, array $display = array() ): string {
		return Player::render( $content_id, $user_id, $lang, $display );
	}

	public static function player_assets( int $content_id, string $lang ): array {
		unset( $lang );
		$core = Player::core_assets();
		$deps = Player::assets( $content_id );
		return array(
			'scripts' => array_merge( $core['scripts'], $deps['scripts'] ),
			'styles'  => array_merge( Player::core_styles(), $deps['styles'] ),
		);
	}

	public static function editor_assets( string $lang ): array {
		return Editor::assets( $lang );
	}

	public static function editor_integration( ?int $content_id, string $lang ): array {
		return Editor::integration( $content_id, $lang );
	}

	public static function editor_save( ?int $content_id, string $library, array|string $parameters, array $metadata, Actor $actor, string $lang ): int {
		return Editor::save( $content_id, $library, $parameters, $metadata, $actor, $lang );
	}

	public static function editor_content( int $content_id ): ?array {
		$row = Contents::row( $content_id );
		return null === $row || null !== $row['archived_at'] ? null : Editor::content_for_editor( $row );
	}

	public static function question_widget( \RoosterLMS\Assessment\QuestionView $question, string $field, array $value ): ?array {
		return QuestionWidgets::markup( $question, $field, $value );
	}

	public static function question_widgets_wanted( \RoosterLMS\Assessment\QuestionView $question, bool $quiz_default ): bool {
		return QuestionWidgets::wanted( $question, $quiz_default );
	}

	public static function question_widget_libraries( array $types ): array {
		return QuestionWidgets::libraries_for_types( $types );
	}

	public static function enqueue_question_widgets( array $libraries ): void {
		QuestionWidgets::enqueue( $libraries );
	}

	public static function may_edit_content( int $content_id, int $user_id ): bool {
		return Contents::may_edit( $content_id, $user_id );
	}

	public static function catalogue(): array {
		return array(
			'a'    => Catalogue::list_a(),
			'b'    => Catalogue::list_b(),
			'more' => Catalogue::more(),
		);
	}

	public static function question_content( int $content_id ): ?array {
		$row = Contents::row( $content_id );
		if ( null === $row || null !== $row['archived_at'] ) {
			return null;
		}
		return array(
			'id'      => (int) $row['id'],
			'title'   => (string) $row['title'],
			'library' => (string) $row['library_name'] . ' ' . (int) $row['major_version'] . '.' . (int) $row['minor_version'],
			'hash'    => (string) $row['params_hash'],
			'params'  => '' !== (string) $row['filtered'] ? (string) $row['filtered'] : (string) $row['parameters'],
		);
	}

	public static function question_player( int $content_id, string $field, string $state = '', string $mode = 'question', ?array $pinned = null ): string {
		return Player::markup(
			$content_id,
			array(
				'mode'   => 'review' === $mode ? 'review' : 'question',
				'field'  => $field,
				'state'  => $state,
				'post'   => false,
				'pinned' => $pinned,
			)
		);
	}

	public static function question_version( int $version_id ): ?array {
		if ( $version_id <= 0 ) {
			return null;
		}
		$row = \RoosterLMS\Domain\Services::quiz_repo()->versions( array( $version_id ) )[ $version_id ] ?? null;
		return is_array( $row ) && isset( $row['key'] ) && is_array( $row['key']->h5p ) ? $row['key']->h5p : null;
	}

	public static function enqueue_contents( array $content_ids ): void {
		Player::enqueue_contents( $content_ids );
	}

	public static function clean_question_answer( $raw ): array {
		return QuestionAnswer::clean( $raw );
	}

	public static function question_answer_from_fact( array $fact ): array {
		return QuestionAnswer::from_fact( $fact );
	}

	public static function describe_question_answer( array $h ): string {
		return QuestionAnswer::describe( $h );
	}

	public static function describe_question_pattern( array $h ): string {
		return QuestionAnswer::describe_pattern( $h );
	}

	public static function verify_question_answer( ?array $h5p, array $h ): array {
		return Verify::apply( $h5p, $h );
	}

	public static function verified_share( ?array $h5p, array $h ): ?float {
		return Verify::share( $h5p, $h );
	}

	public static function save_completed( string $library, array $params, string $title, Actor $actor, string $lang ): int {
		return self::save(
			null,
			$library,
			ContentDefaults::fill( $library, $params, $lang ),
			array(
				'title'           => $title,
				'defaultLanguage' => $lang,
			),
			$actor,
			$lang
		);
	}

	public static function installed_library( string $machine_name ): string {
		$version = Libraries::installed_versions()[ $machine_name ] ?? null;
		return null === $version ? '' : $machine_name . ' ' . (int) $version[0] . '.' . (int) $version[1];
	}

	public static function delete_with_results( int $content_id, Actor $actor ): void {
		global $wpdb;
		foreach ( array( 'h5p_results', 'h5p_user_data' ) as $table ) {
			\RoosterLMS\Data\Db::query( SqlPart::of( 'DELETE FROM %i WHERE content_id = %d', \RoosterLMS\Data\Db::table( $table ), $content_id ) );
		}
		Contents::delete( $content_id, $actor );
	}

	public static function record_verification( array $pinned ): void {
		Verify::record( $pinned );
	}
}
