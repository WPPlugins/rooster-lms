<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- local files the engine owns (the plugin's content folders copied into ours).

final class Importer {

	private static function plugin_table( string $short ): string {
		global $wpdb;
		return $wpdb->prefix . 'h5p_' . $short;
	}

	public static function plugin_dir(): string {
		$uploads = wp_upload_dir( null, false, true );
		return rtrim( str_replace( '\\', '/', (string) $uploads['basedir'] ), '/' ) . '/h5p';
	}

	public static function plugin_present(): bool {
		global $wpdb;
		foreach ( array( 'libraries', 'contents' ) as $short ) {
			if ( null === Db::value( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::plugin_table( $short ) ) ) ) {
				return false;
			}
		}
		return true;
	}

	public static function plugin_counts(): array {
		if ( ! self::plugin_present() ) {
			return array(
				'present'    => false,
				'libraries'  => 0,
				'contents'   => 0,
				'imported'   => 0,
				'user_data'  => 0,
				'results'    => 0,
				'shortcodes' => 0,
			);
		}
		$count = static fn( string $short ): int => (int) Db::value( 'SELECT COUNT(*) FROM %i', self::plugin_table( $short ) );
		return array(
			'present'    => true,
			'libraries'  => $count( 'libraries' ),
			'contents'   => $count( 'contents' ),
			'imported'   => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE imported_from LIKE %s', Db::table( 'h5p_contents' ), 'plugin:%' ),
			'user_data'  => self::table_exists( 'contents_user_data' ) ? $count( 'contents_user_data' ) : 0,
			'results'    => self::table_exists( 'results' ) ? $count( 'results' ) : 0,
			'shortcodes' => count( self::posts_with_shortcodes() ),
		);
	}

	private static function table_exists( string $short ): bool {
		global $wpdb;
		return null !== Db::value( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::plugin_table( $short ) ) );
	}

	public static function posts_with_shortcodes(): array {
		global $wpdb;
		return array_map( 'intval', Db::col( "SELECT ID FROM %i WHERE post_type IN (%s, %s, %s) AND post_status <> 'trash' AND post_content LIKE %s ORDER BY ID", $wpdb->posts, 'rooster_lesson', 'page', 'post', '%' . $wpdb->esc_like( '[h5p ' ) . '%' ) );
	}

	public static function from_plugin( Actor $actor, bool $dry_run = false ): array {
		if ( ! self::plugin_present() ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'reason' => 'plugin_tables' ) );
		}
		$out = array(
			'libraries' => array(
				'installed' => 0,
				'updated'   => 0,
			),
			'contents'  => 0,
			'skipped'   => 0,
			'user_data' => 0,
			'results'   => 0,
			'posts'     => 0,
			'map'       => array(),
			'messages'  => array(),
		);
		if ( $dry_run ) {
			$counts           = self::plugin_counts();
			$out['contents']  = max( 0, $counts['contents'] - $counts['imported'] );
			$out['skipped']   = $counts['imported'];
			$out['user_data'] = $counts['user_data'];
			$out['results']   = $counts['results'];
			$out['posts']     = $counts['shortcodes'];
			return $out;
		}
		$folders = array();
		$dir     = self::plugin_dir() . '/libraries';
		if ( is_dir( $dir ) ) {
			foreach ( (array) scandir( $dir ) as $folder ) {
				if ( '.' !== $folder[0] && is_dir( $dir . '/' . $folder ) && is_readable( $dir . '/' . $folder . '/library.json' ) ) {
					$folders[ $folder ] = $dir . '/' . $folder;
				}
			}
		}
		if ( array() !== $folders ) {
			$temp = Paths::dir( 'temp' );
			wp_mkdir_p( $temp );
			$zip = $temp . '/import-' . uniqid() . '.h5p';
			try {
				Packages::zip_folders( $folders, $zip );
				$result                        = Libraries::install_from_package( $zip, $actor, true, Framework::SOURCE_IMPORT );
				$out['libraries']['installed'] = $result['installed'];
				$out['libraries']['updated']   = $result['updated'];
				$out['messages']               = array_merge( $out['messages'], $result['messages'] );
			} finally {
				if ( file_exists( $zip ) ) {
					wp_delete_file( $zip );
				}
			}
		}
		$map = self::imported_map();
		foreach ( Db::rows( 'SELECT c.*, l.name AS library_name, l.major_version, l.minor_version FROM %i c JOIN %i l ON l.id = c.library_id ORDER BY c.id', self::plugin_table( 'contents' ), self::plugin_table( 'libraries' ) ) as $row ) {
			$old = (int) $row['id'];
			if ( isset( $map[ $old ] ) ) {
				++$out['skipped'];
				continue;
			}
			$new = self::import_content( $row, $actor );
			if ( null === $new ) {
				$out['messages'][] = sprintf( 'content %d: library %s %d.%d is not installed', $old, (string) $row['library_name'], (int) $row['major_version'], (int) $row['minor_version'] );
				continue;
			}
			$map[ $old ] = $new;
			++$out['contents'];
		}
		$out['map'] = $map;
		if ( self::table_exists( 'contents_user_data' ) ) {
			foreach ( Db::rows( 'SELECT content_id, user_id, sub_content_id, data_id, data, preload, invalidate FROM %i', self::plugin_table( 'contents_user_data' ) ) as $row ) {
				$new = $map[ (int) $row['content_id'] ] ?? 0;
				if ( $new > 0 && UserData::set( $new, (int) $row['user_id'], 0, 1, (string) $row['data_id'], (int) $row['sub_content_id'], (string) $row['data'], 1 === (int) $row['preload'], 1 === (int) $row['invalidate'] ) ) {
					++$out['user_data'];
				}
			}
		}
		if ( self::table_exists( 'results' ) ) {
			foreach ( Db::rows( 'SELECT id, content_id, user_id, score, max_score, opened, finished, time FROM %i ORDER BY id', self::plugin_table( 'results' ) ) as $row ) {
				$new = $map[ (int) $row['content_id'] ] ?? 0;
				if ( $new > 0 && self::import_result( $row, $new ) ) {
					++$out['results'];
				}
			}
		}
		$out['posts'] = self::rewrite_shortcodes( $map );
		return $out;
	}

	private static function imported_map(): array {
		$map = array();
		foreach ( Db::rows( 'SELECT id, imported_from FROM %i WHERE imported_from LIKE %s', Db::table( 'h5p_contents' ), 'plugin:%' ) as $row ) {
			$map[ (int) substr( (string) $row['imported_from'], 7 ) ] = (int) $row['id'];
		}
		return $map;
	}

	private static function import_content( array $row, Actor $actor ): ?int {
		$fw      = Runtime::framework();
		$core    = Runtime::core();
		$library = $fw->loadLibrary( (string) $row['library_name'], (int) $row['major_version'], (int) $row['minor_version'] );
		if ( null === $library || empty( $library['libraryId'] ) ) {
			return null;
		}
		$lang = '' !== (string) ( $row['default_language'] ?? '' ) ? substr( (string) $row['default_language'], 0, 16 ) : 'en';
		$fw->install_context( Framework::SOURCE_IMPORT, $actor, $lang );
		$metadata = array( 'title' => (string) $row['title'] );
		foreach ( array(
			'authors'          => 'authors',
			'source'           => 'source',
			'year_from'        => 'yearFrom',
			'year_to'          => 'yearTo',
			'license'          => 'license',
			'license_version'  => 'licenseVersion',
			'license_extras'   => 'licenseExtras',
			'author_comments'  => 'authorComments',
			'changes'          => 'changes',
			'default_language' => 'defaultLanguage',
			'a11y_title'       => 'a11yTitle',
		) as $column => $key ) {
			if ( isset( $row[ $column ] ) && '' !== (string) $row[ $column ] ) {
				$metadata[ $key ] = in_array( $column, array( 'authors', 'changes' ), true ) ? json_decode( (string) $row[ $column ] ) : $row[ $column ];
			}
		}
		$id = (int) $core->saveContent(
			array(
				'library'  => array(
					'libraryId'    => (int) $library['libraryId'],
					'machineName'  => (string) $library['machineName'],
					'majorVersion' => (int) $library['majorVersion'],
					'minorVersion' => (int) $library['minorVersion'],
				),
				'params'   => (string) $row['parameters'],
				'metadata' => $metadata,
				'disable'  => 0,
				'slug'     => (string) $row['slug'],
			)
		);
		Db::query( 'UPDATE %i SET imported_from = %s, created_by = %d, created_at = %s WHERE id = %d', Db::table( 'h5p_contents' ), 'plugin:' . (int) $row['id'], (int) $row['user_id'], self::datetime( (string) ( $row['created_at'] ?? '' ) ), $id );
		$source = self::plugin_dir() . '/content/' . (int) $row['id'];
		if ( is_dir( $source ) ) {
			self::copy_tree( $source, Paths::dir( 'content' ) . '/' . $id );
		}
		Contents::refilter( $id );
		( new EventWriter() )->record( new Event( Verb::H5P_CONTENT_CREATED, $actor, 0, 0, 0, 0, 0, null, $id ) );
		return $id;
	}

	private static function import_result( array $row, int $content_id ): bool {
		$statement = 'import:plugin:' . (int) $row['id'];
		if ( null !== Db::value( 'SELECT id FROM %i WHERE statement_id = %s', Db::table( 'h5p_results' ), $statement ) ) {
			return false;
		}
		$content = Contents::row( $content_id );
		$user    = (int) $row['user_id'];
		$attempt = 1 + (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE content_id = %d AND user_id = %d AND unit_id = 0', Db::table( 'h5p_results' ), $content_id, $user );
		$score   = (float) $row['score'];
		$max     = (float) $row['max_score'];
		$opened  = (int) $row['opened'];
		$done    = (int) $row['finished'];
		Db::query(

				'INSERT INTO %i (user_id, unit_id, cycle, content_id, params_hash, library_name, library_version, attempt_no, score, max_score, scaled, completed, success, duration_sec, started_at, finished_at, statement_id, payload) VALUES (%d, 0, 1, %d, %s, %s, %s, %d, %f, %f, NULLIF(%s, %s), 1, NULL, %d, NULLIF(%s, %s), %s, %s, NULL)',
				Db::table( 'h5p_results' ),
				$user,
				$content_id,
				(string) ( $content['params_hash'] ?? '' ),
				(string) ( $content['library_name'] ?? '' ),
				(int) ( $content['major_version'] ?? 0 ) . '.' . (int) ( $content['minor_version'] ?? 0 ) . '.' . (int) ( $content['patch_version'] ?? 0 ),
				$attempt,
				$score,
				$max,
				$max > 0 ? (string) round( $score / $max, 5 ) : '',
				'',
				max( 0, $done - $opened ),
				$opened > 0 ? gmdate( 'Y-m-d H:i:s', $opened ) : '',
				'',
				gmdate( 'Y-m-d H:i:s', $done > 0 ? $done : time() ),
				$statement

		);
		return true;
	}

	public static function rewrite_shortcodes( array $map ): int {
		$changed = 0;
		foreach ( self::posts_with_shortcodes() as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				continue;
			}
			$lesson  = 'rooster_lesson' === (string) $post->post_type;
			$content = (string) preg_replace_callback(
				'/\[h5p\s+id\s*=\s*["\']?(\d+)["\']?[^\]]*\]/i',
				static function ( array $m ) use ( $map, $lesson ): string {
					$new = $map[ (int) $m[1] ] ?? 0;
					if ( $new <= 0 ) {
						return $m[0];
					}
					return $lesson ? '<!-- wp:rooster-lms/h5p {"contentId":' . $new . '} /-->' : '[rooster_lms_h5p content="' . $new . '"]';
				},
				(string) $post->post_content
			);
			if ( $content !== (string) $post->post_content ) {
				wp_update_post(
					array(
						'ID'           => $post_id,
						'post_content' => $content,
					)
				);
				++$changed;
			}
		}
		return $changed;
	}

	public static function from_package( string $path, Actor $actor, string $lang = 'en' ): array {
		return Libraries::install_from_package( $path, $actor, false, Framework::SOURCE_IMPORT, $lang );
	}

	private static function datetime( string $value ): string {
		$time = '' !== $value && '0000-00-00 00:00:00' !== $value ? strtotime( $value . ' UTC' ) : false;
		return false === $time ? \RoosterLMS\Data\Transaction::now() : gmdate( 'Y-m-d H:i:s', $time );
	}

	private static function copy_tree( string $source, string $target ): void {
		wp_mkdir_p( $target );
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $source, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $it as $file ) {
			$rel = substr( $file->getPathname(), strlen( $source ) + 1 );
			if ( $file->isDir() ) {
				wp_mkdir_p( $target . '/' . $rel );
			} else {
				copy( $file->getPathname(), $target . '/' . $rel );
			}
		}
	}
}
