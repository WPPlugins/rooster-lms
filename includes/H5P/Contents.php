<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Uses;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class Contents {

	public const PER_PAGE_MAX = 100;

	private const UNIT_TYPE_H5P = 7;

	public static function may_edit( int $content_id, int $user_id ): bool {
		$row = self::row( $content_id );
		if ( null === $row || $user_id <= 0 ) {
			return false;
		}
		if ( (int) $row['created_by'] === $user_id ) {
			return true;
		}
		$type = get_post_type_object( \RoosterLMS\Content\PostTypes::LESSON );
		return null !== $type && user_can( $user_id, (string) $type->cap->edit_others_posts );
	}

	private static function post_patterns( int $id ): array {
		global $wpdb;
		return array(
			'%' . $wpdb->esc_like( '"contentId":' . $id . ',' ) . '%',
			'%' . $wpdb->esc_like( '"contentId":' . $id . '}' ) . '%',
			'%' . $wpdb->esc_like( '[rooster_lms_h5p content="' . $id . '"' ) . '%',
			'%' . $wpdb->esc_like( '[rooster_lms_h5p content=' . $id . ']' ) . '%',
			'%' . $wpdb->esc_like( '[rooster_lms_h5p content=' . $id . ' ' ) . '%',
		);
	}

	public static function row( int $id ): ?array {
		return Db::row( 'SELECT c.*, l.name AS library_name, l.title AS library_title, l.major_version, l.minor_version, l.patch_version FROM %i c JOIN %i l ON l.id = c.library_id WHERE c.id = %d', Db::table( 'h5p_contents' ), Db::table( 'h5p_libraries' ), $id );
	}

	public static function find( int $id, bool $with_usage = true ): ?array {
		$row = self::row( $id );
		if ( null === $row ) {
			return null;
		}
		$out = self::shape( $row );
		if ( $with_usage ) {
			$usage        = self::usage( $id );
			$out['usage'] = array(
				'units'   => count( $usage['units'] ),
				'posts'   => count( $usage['posts'] ),
				'results' => $usage['results'],
			);
		}
		return $out;
	}

	public static function rows( array $filter = array(), int $page = 1, int $per_page = 25 ): array {
		global $wpdb;
		$per_page = max( 1, min( self::PER_PAGE_MAX, $per_page ) );
		$page     = max( 1, $page );
		$where    = array( ! empty( $filter['archived'] ) ? 'c.archived_at IS NOT NULL' : 'c.archived_at IS NULL' );
		$args     = array();
		if ( isset( $filter['search'] ) && '' !== trim( (string) $filter['search'] ) ) {
			$where[] = 'c.title LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( trim( (string) $filter['search'] ) ) . '%';
		}
		if ( ! empty( $filter['library'] ) ) {
			$where[] = 'l.name = %s';
			$args[]  = (string) $filter['library'];
		}
		if ( ! empty( $filter['language'] ) ) {
			$where[] = 'c.language = %s';
			$args[]  = (string) $filter['language'];
		}
		if ( ! empty( $filter['author'] ) ) {
			$where[] = 'c.created_by = %d';
			$args[]  = (int) $filter['author'];
		}
		$sql   = 'FROM %i c JOIN %i l ON l.id = c.library_id WHERE ' . implode( ' AND ', $where );
		$total = (int) Db::value( 'SELECT COUNT(*) ' . $sql, Db::table( 'h5p_contents' ), Db::table( 'h5p_libraries' ), ...$args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only, in a shared FROM/WHERE.
		$rows  = array();
		$raw   = Db::rows( 'SELECT c.*, l.name AS library_name, l.title AS library_title, l.major_version, l.minor_version, l.patch_version ' . $sql . ' ORDER BY c.updated_at DESC, c.id DESC LIMIT %d OFFSET %d', Db::table( 'h5p_contents' ), Db::table( 'h5p_libraries' ), ...array_merge( $args, array( $per_page, ( $page - 1 ) * $per_page ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only, in a shared FROM/WHERE.
		cache_users( array_values( array_unique( array_filter( array_map( 'intval', array_column( $raw, 'created_by' ) ) ) ) ) );
		foreach ( $raw as $row ) {
			$rows[] = self::shape( $row );
		}
		if ( array() !== $rows ) {
			$usage = self::usage_counts( array_column( $rows, 'id' ) );
			foreach ( $rows as &$r ) {
				$r['usage'] = $usage[ $r['id'] ] ?? array(
					'units'   => 0,
					'posts'   => 0,
					'results' => 0,
				);
			}
			unset( $r );
		}
		return array(
			'rows'     => $rows,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	private static function shape( array $row ): array {
		$author = (int) $row['created_by'];
		$user   = $author > 0 ? get_userdata( $author ) : false;
		return array(
			'id'            => (int) $row['id'],
			'title'         => (string) $row['title'],
			'slug'          => (string) $row['slug'],
			'library'       => array(
				'id'      => (int) $row['library_id'],
				'name'    => (string) $row['library_name'],
				'title'   => (string) $row['library_title'],
				'version' => (int) $row['major_version'] . '.' . (int) $row['minor_version'] . '.' . (int) $row['patch_version'],
				'string'  => (string) $row['library_name'] . ' ' . (int) $row['major_version'] . '.' . (int) $row['minor_version'],
			),
			'language'      => (string) $row['language'],
			'hash'          => (string) $row['params_hash'],
			'filtered'      => '' !== (string) $row['filtered'],
			'author'        => array(
				'id'   => $author,
				'name' => $user ? (string) $user->display_name : '',
			),
			'created_at'    => (string) $row['created_at'],
			'updated_at'    => (string) $row['updated_at'],
			'archived_at'   => null === $row['archived_at'] ? null : (string) $row['archived_at'],
			'imported_from' => (string) $row['imported_from'],
		);
	}

	public static function usage( int $id ): array {
		global $wpdb;
		return array(
			'units'     => array_map( 'intval', Db::col( "SELECT id FROM %i WHERE unit_type = %d AND settings IS NOT NULL AND JSON_VALID(settings) AND CAST(JSON_UNQUOTE(JSON_EXTRACT(settings, '$.content_id')) AS UNSIGNED) = %d", Db::table( 'units' ), self::UNIT_TYPE_H5P, $id ) ),
			'posts'     => array_map( 'intval', Db::col( "SELECT ID FROM %i WHERE post_type IN (%s, %s, %s) AND post_status <> 'trash' AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s)", $wpdb->posts, 'rooster_lesson', 'page', 'post', ...self::post_patterns( $id ) ) ), // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- five patterns through the spread.
			'results'   => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE content_id = %d', Db::table( 'h5p_results' ), $id ),
			'questions' => array_map( 'intval', Db::col( "SELECT q.id FROM %i q JOIN %i v ON v.id = q.version_id WHERE q.state = 1 AND q.qtype = %d AND JSON_VALID(v.answer_key) AND CAST(JSON_UNQUOTE(JSON_EXTRACT(v.answer_key, '$.h5p.content_id')) AS UNSIGNED) = %d", Db::table( 'questions' ), Db::table( 'question_versions' ), \RoosterLMS\Assessment\QuestionType::H5P->value, $id ) ),
		);
	}

	private static function usage_counts( array $ids ): array {
		global $wpdb;
		$out = array();
		foreach ( $ids as $id ) {
			$out[ (int) $id ] = array(
				'units'   => 0,
				'posts'   => 0,
				'results' => 0,
			);
		}
		if ( array() === $ids ) {
			return $out;
		}
		$in = implode( ',', array_map( 'intval', $ids ) );
		foreach ( Db::rows( "SELECT CAST(JSON_UNQUOTE(JSON_EXTRACT(settings, '$.content_id')) AS UNSIGNED) AS content_id, COUNT(*) AS n FROM %i WHERE unit_type = %d AND settings IS NOT NULL AND JSON_VALID(settings) AND CAST(JSON_UNQUOTE(JSON_EXTRACT(settings, '$.content_id')) AS UNSIGNED) IN (" . $in . ') GROUP BY content_id', Db::table( 'units' ), self::UNIT_TYPE_H5P ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integers.
			$out[ (int) $row['content_id'] ]['units'] = (int) $row['n'];
		}
		foreach ( Db::rows( 'SELECT content_id, COUNT(*) AS n FROM %i WHERE content_id IN (' . $in . ') GROUP BY content_id', Db::table( 'h5p_results' ) ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integers.
			$out[ (int) $row['content_id'] ]['results'] = (int) $row['n'];
		}
		$sums = array();
		$args = array();
		foreach ( $ids as $id ) {
			$sums[] = 'SUM( post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s ) AS c' . (int) $id;
			array_push( $args, ...self::post_patterns( (int) $id ) );
		}
		$args[] = $wpdb->posts;
		$args[] = 'rooster_lesson';
		$args[] = 'page';
		$args[] = 'post';
		$row    = Db::row( 'SELECT ' . implode( ', ', $sums ) . " FROM %i WHERE post_type IN (%s, %s, %s) AND post_status <> 'trash'", ...$args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the placeholders and their arguments are built together.
		foreach ( $ids as $id ) {
			$out[ (int) $id ]['posts'] = (int) ( $row[ 'c' . (int) $id ] ?? 0 );
		}
		return $out;
	}

	public static function hash( int $id ): string {
		return (string) Db::value( 'SELECT params_hash FROM %i WHERE id = %d', Db::table( 'h5p_contents' ), $id );
	}

	public static function save( ?int $content_id, string $library, array|string $parameters, array $metadata, Actor $actor, string $lang ): int {
		$fw   = Runtime::framework();
		$core = Runtime::core();
		$spec = \H5PCore::libraryFromString( trim( $library ) );
		if ( false === $spec ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'  => 'library',
					'library' => $library,
				)
			);
		}
		$row = $fw->loadLibrary( $spec['machineName'], (int) $spec['majorVersion'], (int) $spec['minorVersion'] );
		if ( null === $row || empty( $row['libraryId'] ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'library' => $library ) );
		}
		if ( empty( $row['runnable'] ) ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'  => 'not_runnable',
					'library' => $library,
				)
			);
		}
		if ( Libraries::is_restricted( (int) $row['libraryId'] ) && ! ( $actor->is_trusted() || ( $actor->user_id > 0 && user_can( $actor->user_id, Framework::CAP_LIBRARIES ) ) ) ) {
			DomainError::raise(
				ErrorCode::FORBIDDEN,
				array(
					'reason'  => 'restricted_library',
					'library' => $library,
				)
			);
		}
		$params  = is_array( $parameters ) ? Text::json( $parameters ) : trim( $parameters );
		$decoded = json_decode( $params );
		if ( '' === $params || ! is_object( $decoded ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'parameters' ) );
		}
		$params   = Text::json( $decoded );
		$existing = null;
		if ( null !== $content_id ) {
			$existing = self::row( $content_id );
			if ( null === $existing ) {
				DomainError::raise( ErrorCode::NOT_FOUND, array( 'content' => $content_id ) );
			}
			if ( null !== $existing['archived_at'] ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason'  => 'archived',
						'content' => $content_id,
					)
				);
			}
		}
		$title = isset( $metadata['title'] ) ? trim( wp_strip_all_tags( (string) $metadata['title'] ) ) : '';
		if ( '' === $title ) {
			$title = null !== $existing ? (string) $existing['title'] : __( 'Interactive content', 'rooster-lms' );
		}
		$metadata['title'] = mb_substr( $title, 0, 255 );
		$fw->install_context( Framework::SOURCE_UPLOAD, $actor, $lang );
		$content = array(
			'library'  => array(
				'libraryId'    => (int) $row['libraryId'],
				'machineName'  => (string) $row['machineName'],
				'majorVersion' => (int) $row['majorVersion'],
				'minorVersion' => (int) $row['minorVersion'],
			),
			'params'   => $params,
			'metadata' => $metadata,
			'disable'  => 0,
		);
		if ( null !== $content_id ) {
			$content['id']   = $content_id;
			$content['slug'] = (string) $existing['slug'];
		}
		$id = (int) $core->saveContent( $content );
		self::refilter( $id );
		( new EventWriter() )->record( new Event( null === $content_id ? Verb::H5P_CONTENT_CREATED : Verb::H5P_CONTENT_UPDATED, $actor, 0, 0, 0, 0, 0, null, $id ) );
		do_action( 'rooster_lms_h5p_content_saved', $id, $actor );
		return $id;
	}

	public static function refilter( int $content_id ): bool {
		$core    = Runtime::core();
		$content = $core->loadContent( $content_id );
		if ( null === $content ) {
			return false;
		}
		$content['filtered'] = '';
		return null !== $core->filterParameters( $content );
	}

	public static function duplicate( int $content_id, Actor $actor, string $title = '' ): int {
		$core = Runtime::core();
		$src  = $core->loadContent( $content_id );
		if ( null === $src ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'content' => $content_id ) );
		}
		$row = self::row( $content_id );
		if ( '' === trim( $title ) ) {
			/* translators: %s: the original content's title. */
			$title = sprintf( __( 'Copy of %s', 'rooster-lms' ), (string) $src['title'] );
		}
		$metadata          = (array) ( $src['metadata'] ?? array() );
		$metadata['title'] = mb_substr( $title, 0, 255 );
		Runtime::framework()->install_context( Framework::SOURCE_UPLOAD, $actor, (string) ( $row['language'] ?? 'en' ) );
		$copy = array(
			'library'  => array(
				'libraryId'    => (int) $src['library']['id'],
				'machineName'  => (string) $src['library']['name'],
				'majorVersion' => (int) $src['library']['majorVersion'],
				'minorVersion' => (int) $src['library']['minorVersion'],
			),
			'params'   => (string) $src['params'],
			'metadata' => $metadata,
			'disable'  => (int) ( $src['disable'] ?? 0 ),
		);
		$id   = (int) $core->saveContent( $copy );
		Runtime::storage()->copyPackage( $id, $content_id );
		self::refilter( $id );
		( new EventWriter() )->record( new Event( Verb::H5P_CONTENT_CREATED, $actor, 0, 0, 0, 0, 0, (float) $content_id, $id ) );
		return $id;
	}

	public static function archive( int $content_id, Actor $actor, bool $archive = true ): void {
		if ( null === self::row( $content_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'content' => $content_id ) );
		}
		if ( $archive ) {
			$usage = self::usage( $content_id );
			$lines = array();
			if ( array() !== $usage['units'] ) {
				/* translators: %d: number of interactive-content lessons. */
				$lines[] = Uses::line( sprintf( _n( 'used by %d interactive lesson', 'used by %d interactive lessons', count( $usage['units'] ), 'rooster-lms' ), count( $usage['units'] ) ), count( $usage['units'] ) );
			}
			if ( array() !== $usage['posts'] ) {
				/* translators: %d: number of lessons or pages. */
				$lines[] = Uses::line( sprintf( _n( 'placed in %d lesson or page', 'placed in %d lessons or pages', count( $usage['posts'] ), 'rooster-lms' ), count( $usage['posts'] ) ), count( $usage['posts'] ) );
			}
			Uses::refuse( (string) self::row( $content_id )['title'], $lines );
			Db::query( 'UPDATE %i SET archived_at = %s, updated_by = %d WHERE id = %d', Db::table( 'h5p_contents' ), \RoosterLMS\Data\Transaction::now(), $actor->user_id, $content_id );
		} else {
			Db::query( 'UPDATE %i SET archived_at = NULL, updated_by = %d WHERE id = %d', Db::table( 'h5p_contents' ), $actor->user_id, $content_id );
		}
		( new EventWriter() )->record( new Event( Verb::H5P_CONTENT_UPDATED, $actor, 0, 0, 0, 0, 0, $archive ? 1.0 : 0.0, $content_id ) );
	}

	public static function delete( int $content_id, Actor $actor ): void {
		$row = self::row( $content_id );
		if ( null === $row ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'content' => $content_id ) );
		}
		$usage = self::usage( $content_id );
		$lines = array();
		if ( array() !== $usage['units'] ) {
			/* translators: %d: number of lessons. */
			$lines[] = Uses::line( sprintf( _n( 'used by %d interactive lesson', 'used by %d interactive lessons', count( $usage['units'] ), 'rooster-lms' ), count( $usage['units'] ) ), count( $usage['units'] ) );
		}
		if ( array() !== $usage['posts'] ) {
			/* translators: %d: number of lessons. */
			$lines[] = Uses::line( sprintf( _n( 'placed in %d lesson', 'placed in %d lessons', count( $usage['posts'] ), 'rooster-lms' ), count( $usage['posts'] ) ), count( $usage['posts'] ) );
		}
		if ( $usage['results'] > 0 ) {
			/* translators: %d: number of learner results. */
			$lines[] = Uses::line( sprintf( _n( 'answered by learners (%d result)', 'answered by learners (%d results)', $usage['results'], 'rooster-lms' ), $usage['results'] ), $usage['results'] );
		}
		if ( array() !== ( $usage['questions'] ?? array() ) ) {
			/* translators: %d: number of quiz questions. */
			$lines[] = Uses::line( sprintf( _n( 'used by %d quiz question', 'used by %d quiz questions', count( $usage['questions'] ), 'rooster-lms' ), count( $usage['questions'] ) ), count( $usage['questions'] ) );
		}
		Uses::refuse( (string) $row['title'], $lines );
		Runtime::framework()->install_context( Framework::SOURCE_UPLOAD, $actor );
		Exports::purge( $content_id );
		Runtime::storage()->deletePackage(
			array(
				'id'   => $content_id,
				'slug' => (string) $row['slug'],
			)
		);
		( new EventWriter() )->record( new Event( Verb::H5P_CONTENT_DELETED, $actor, 0, 0, 0, 0, 0, null, $content_id ) );
	}
}
