<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class AccountPageStep extends BaseStep {

	public const BLOCK = '<!-- wp:rooster-lms/account /-->';

	public function key(): string {
		return 'account_page';
	}

	public static function pages(): array {
		$page = SettingsStep::account_page();
		if ( $page <= 0 ) {
			return array();
		}
		$out = array( $page );
		foreach ( Providers::current()->post_translations( $page ) as $translation ) {
			$translation = (int) $translation;
			if ( $translation > 0 && 'page' === get_post_type( $translation ) && 'publish' === get_post_status( $translation ) ) {
				$out[] = $translation;
			}
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		return $out;
	}

	private static function elementor( int $page ): bool {
		global $wpdb;
		return 'builder' === (string) Db::value( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s LIMIT 1', $wpdb->postmeta, $page, '_elementor_edit_mode' );
	}

	public function count( ImportContext $c ): StepCount {
		$pages     = self::pages();
		$elementor = 0;
		$has       = 0;
		foreach ( $pages as $page ) {
			$elementor += self::elementor( $page ) ? 1 : 0;
			$has       += str_contains( (string) get_post_field( 'post_content', $page, 'raw' ), 'wp:rooster-lms/account ' ) ? 1 : 0;
		}
		return new StepCount(
			count( $pages ),
			array(
				'pages'     => count( $pages ),
				'elementor' => $elementor,
				'has_block' => $has,
			)
		);
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$sum = array();
		foreach ( self::pages() as $page ) {
			$content = (string) get_post_field( 'post_content', $page, 'raw' );
			$entry   = $this->entry( 'account_page', (string) $page );
			if ( str_contains( $content, 'wp:rooster-lms/account ' ) ) {
				$sum['unchanged'] = ( $sum['unchanged'] ?? 0 ) + 1;
				continue;
			}
			$new = self::BLOCK . ( '' !== trim( $content ) ? "\n\n" . $content : '' );
			global $wpdb;
			Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, $new, $page );
			clean_post_cache( $page );
			Transaction::run(
				static function () use ( $c, $page, $content, $new ): void {
					$c->ledger->put( 'account_page', (string) $page, ImportObject::PAGE, $page, self::checksum( $new ), LedgerMode::ADOPTED, array( 'content' => $content ), $c->run->id );
				}
			);
			$key         = null === $entry ? 'created' : 'updated';
			$sum[ $key ] = ( $sum[ $key ] ?? 0 ) + 1;
			if ( self::elementor( $page ) ) {
				$sum['elementor'] = ( $sum['elementor'] ?? 0 ) + 1;
			}
		}
		$this->totals( $c, $sum );
		return null;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return $this->walk(
			$c,
			ImportObject::PAGE,
			$cursor,
			$deadline,
			static function ( array $entries ): array {
				global $wpdb;
				$done = array();
				foreach ( $entries as $entry ) {
					if ( 'account_page' !== $entry->source_type || ! is_array( $entry->prev ) ) {
						continue;
					}
					Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, (string) ( $entry->prev['content'] ?? '' ), $entry->object_id );
					clean_post_cache( $entry->object_id );
					$done[] = $entry->object_id;
				}
				return $done;
			}
		);
	}
}
