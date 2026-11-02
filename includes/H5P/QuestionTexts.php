<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Assessment\QuestionText;
use RoosterLMS\Data\Db;
use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class QuestionTexts {

	public const OPTION = 'rooster_lms_h5p_texts';

	public const ITEMS_MAX = 200;

	public const CHOICES_MAX = 100;

	public const TEXT_MAX = 2000;

	private static ?array $memo = null;

	public static function key( int $content_id, string $hash ): string {
		return $content_id . ':' . ( '' !== $hash ? $hash : 'current' );
	}

	public static function items( string $key ): ?array {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ]['items'] : null;
	}

	public static function save( array $read, array $asked ): int {
		$all   = self::all();
		$saved = 0;
		foreach ( $read as $key => $entry ) {
			$key = (string) $key;
			if ( ! in_array( $key, $asked, true ) || ! is_array( $entry ) ) {
				continue;
			}
			$items = array();
			foreach ( array_slice( array_values( (array) ( $entry['items'] ?? array() ) ), 0, self::ITEMS_MAX ) as $item ) {
				if ( is_array( $item ) ) {
					$items[] = self::clean_item( $item );
				}
			}
			$all[ $key ] = array(
				'library' => self::line( $entry['library'] ?? '' ),
				'items'   => $items,
				'at'      => time(),
			);
			++$saved;
		}
		if ( $saved > 0 ) {
			update_option( self::OPTION, $all, false );
			self::$memo = $all;
		}
		return $saved;
	}

	public static function titles( array $content_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $content_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, title FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'h5p_contents' ) ), $ids ) ) as $row ) {
			$out[ (int) $row['id'] ] = (string) $row['title'];
		}
		return $out;
	}

	public static function forget(): void {
		self::$memo = null;
	}

	public static function texts( array $items ): array {
		$out = array();
		foreach ( $items as $i => $item ) {
			$container = in_array( $item['type'], array( 'compound', '' ), true ) && array() === $item['pattern'];
			if ( $container && count( $items ) > 1 ) {
				continue;
			}
			$out[] = self::text( $item ) + array( 'library' => (string) $item['library'] );
			unset( $i );
		}
		return $out;
	}

	public static function text( array $item ): array {
		$pattern = array_values( array_map( 'strval', (array) $item['pattern'] ) );
		$first   = (string) ( $pattern[0] ?? '' );
		$choices = array();
		foreach ( (array) $item['choices'] as $choice ) {
			$choices[ (string) $choice['id'] ] = (string) $choice['text'];
		}
		$targets = array();
		foreach ( (array) $item['targets'] as $target ) {
			$targets[ (string) $target['id'] ] = (string) $target['text'];
		}
		$answers = array();
		$correct = '';
		switch ( (string) $item['type'] ) {
			case 'choice':
				$right = '' === $first ? array() : explode( '[,]', $first );
				foreach ( $choices as $id => $text ) {
					$answers[] = array(
						'text'    => $text,
						'correct' => in_array( (string) $id, $right, true ),
					);
				}
				$words   = array_map( static fn( string $id ): string => $choices[ $id ] ?? $id, $right );
				$correct = implode( '; ', array_filter( array_map( 'trim', array() === $choices ? explode( ',', $first ) : $words ), 'strlen' ) );
				break;
			case 'true-false':
				$true    = 'true' === strtolower( $first );
				$answers = array(
					array(
						'text'    => __( 'True', 'rooster-lms' ),
						'correct' => '' !== $first && $true,
					),
					array(
						'text'    => __( 'False', 'rooster-lms' ),
						'correct' => '' !== $first && ! $true,
					),
				);
				$correct = '' === $first ? '' : ( $true ? __( 'True', 'rooster-lms' ) : __( 'False', 'rooster-lms' ) );
				break;
			case 'fill-in':
				$gaps  = '' === $first ? array() : explode( '[,]', (string) preg_replace( '/^\{[^}]*\}/', '', $first ) );
				$lines = array();
				foreach ( $gaps as $n => $gap ) {
					$lines[] = sprintf(
						/* translators: 1: the gap's number, 2: its accepted answers. */
						__( 'Gap %1$s: %2$s', 'rooster-lms' ),
						Format::number( $n + 1 ),
						str_replace( '/', ' / ', $gap )
					);
					$answers[] = array(
						'text'    => end( $lines ),
						'correct' => true,
					);
				}
				$correct = implode( '; ', $lines );
				break;
			case 'matching':
				foreach ( '' === $first ? array() : explode( '[,]', $first ) as $pair ) {
					$parts     = explode( '[.]', $pair );
					$text      = ( $choices[ $parts[0] ] ?? $parts[0] ) . ' → ' . ( $targets[ $parts[1] ?? '' ] ?? ( $parts[1] ?? '' ) );
					$answers[] = array(
						'text'    => $text,
						'correct' => true,
					);
				}
				$correct = implode( '; ', array_column( $answers, 'text' ) );
				break;
			case 'sequencing':
				foreach ( $choices as $text ) {
					$answers[] = array(
						'text'    => $text,
						'correct' => false,
					);
				}
				$steps = array();
				foreach ( '' === $first ? array() : explode( '[,]', $first ) as $n => $id ) {
					$steps[] = Format::number( $n + 1 ) . '. ' . ( $choices[ $id ] ?? $id );
				}
				$correct = implode( '; ', $steps );
				break;
			case 'long-fill-in':
				$correct = __( 'A written answer', 'rooster-lms' );
				break;
		}
		return array(
			'question' => (string) $item['question'],
			'answers'  => $answers,
			'correct'  => $correct,
		);
	}

	private static function all(): array {
		if ( null === self::$memo ) {
			$stored     = get_option( self::OPTION, array() );
			self::$memo = is_array( $stored ) ? $stored : array();
		}
		return self::$memo;
	}

	private static function clean_item( array $item ): array {
		$list    = static function ( $raw ): array {
			$out = array();
			foreach ( array_slice( array_values( is_array( $raw ) ? $raw : array() ), 0, self::CHOICES_MAX ) as $one ) {
				if ( is_array( $one ) ) {
					$out[] = array(
						'id'   => self::line( $one['id'] ?? '' ),
						'text' => self::plain( $one['text'] ?? '' ),
					);
				}
			}
			return $out;
		};
		$pattern = array();
		foreach ( array_slice( array_values( is_array( $item['pattern'] ?? null ) ? $item['pattern'] : array() ), 0, 10 ) as $one ) {
			if ( is_scalar( $one ) ) {
				$pattern[] = mb_substr( (string) $one, 0, self::TEXT_MAX );
			}
		}
		$type = self::line( $item['type'] ?? '' );
		return array(
			'question' => self::plain( $item['question'] ?? '' ),
			'type'     => in_array( $type, array( 'choice', 'true-false', 'fill-in', 'long-fill-in', 'matching', 'sequencing', 'likert', 'numeric', 'performance', 'other', 'compound' ), true ) ? $type : '',
			'library'  => self::line( $item['library'] ?? '' ),
			'choices'  => $list( $item['choices'] ?? null ),
			'targets'  => $list( $item['targets'] ?? null ),
			'pattern'  => $pattern,
		);
	}

	private static function plain( $value ): string {
		return is_scalar( $value ) ? mb_substr( QuestionText::plain( (string) $value ), 0, self::TEXT_MAX ) : '';
	}

	private static function line( $value ): string {
		return is_scalar( $value ) ? mb_substr( sanitize_text_field( (string) $value ), 0, 190 ) : '';
	}
}
