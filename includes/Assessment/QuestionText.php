<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class QuestionText {

	public static function of( QuestionBlock $q ): array {
		$question = self::plain( $q->text );
		$answers  = array();
		$correct  = '';
		$sides    = self::sides( $q->options );
		switch ( $q->type ) {
			case QuestionType::SINGLE:
			case QuestionType::MULTIPLE:
			case QuestionType::TRUE_FALSE:
				$right = array();
				foreach ( $sides[0] as $uuid => $label ) {
					$is        = in_array( $uuid, $q->key->correct, true );
					$answers[] = array(
						'text'    => $label,
						'correct' => $is,
					);
					if ( $is ) {
						$right[] = $label;
					}
				}
				$correct = implode( '; ', $right );
				break;
			case QuestionType::ORDER:
				foreach ( $sides[0] as $label ) {
					$answers[] = array(
						'text'    => $label,
						'correct' => false,
					);
				}
				$steps = array();
				foreach ( array_values( $q->key->order ) as $i => $uuid ) {
					$steps[] = Format::number( $i + 1 ) . '. ' . ( $sides[0][ $uuid ] ?? '' );
				}
				$correct = implode( '; ', $steps );
				break;
			case QuestionType::MATCH:
			case QuestionType::LABEL:
				$pairs = array();
				foreach ( $sides[0] as $uuid => $label ) {
					$target    = $sides[1][ (string) ( $q->key->pairs[ $uuid ] ?? '' ) ] ?? '';
					$text      = $label . ' → ' . $target;
					$answers[] = array(
						'text'    => $text,
						'correct' => '' !== $target,
					);
					$pairs[]   = $text;
				}
				$correct = implode( '; ', $pairs );
				break;
			case QuestionType::GAPS:
				$question = self::plain( (string) preg_replace( '/\[\[\d{1,3}\]\]/', ' ____ ', $q->text ) );
				$choices  = array_map( array( self::class, 'plain' ), array_map( 'strval', array_filter( (array) ( $q->meta['choices'] ?? array() ), 'is_scalar' ) ) );
				if ( array() !== $choices ) {
					/* translators: %s: the words of the gaps' drop-down lists. */
					$question .= "\n" . sprintf( __( 'Choices: %s', 'rooster-lms' ), implode( ', ', $choices ) );
				}
				$lines = array();
				foreach ( array_values( $q->key->gaps ) as $i => $gap ) {
					$accepted = array_map( array( self::class, 'plain' ), (array) $gap['answers'] );
					if ( null !== $gap['number'] ) {
						$accepted[] = self::number( $gap['number'], '' );
					}
					$line = sprintf(
						/* translators: 1: the gap's number, 2: its accepted answers. */
						__( 'Gap %1$s: %2$s', 'rooster-lms' ),
						Format::number( $i + 1 ),
						implode( ' / ', array_filter( $accepted, 'strlen' ) )
					);
					$answers[] = array(
						'text'    => $line,
						'correct' => true,
					);
					$lines[]   = $line;
				}
				$correct = implode( '; ', $lines );
				break;
			case QuestionType::SHORT:
				$accepted = array_map( array( self::class, 'plain' ), $q->key->answers );
				if ( null !== $q->key->number ) {
					$accepted[] = self::number( $q->key->number, (string) ( $q->meta['unit'] ?? '' ) );
				}
				foreach ( $accepted as $text ) {
					$answers[] = array(
						'text'    => $text,
						'correct' => true,
					);
				}
				$correct = implode( ' / ', $accepted );
				break;
			case QuestionType::MARK:
				$parts    = array_map( 'strval', (array) ( $q->meta['words'] ?? array() ) );
				$question = '' !== $question ? $question : self::plain( implode( '', $parts ) );
				if ( '' !== trim( self::plain( $q->text ) ) ) {
					$question .= "\n" . self::plain( implode( '', $parts ) );
				}
				$marked = array();
				foreach ( (array) ( $q->key->mark['words'] ?? array() ) as $index ) {
					$word = $parts[ 2 * (int) $index + 1 ] ?? '';
					if ( '' !== $word ) {
						$marked[]  = $word;
						$answers[] = array(
							'text'    => $word,
							'correct' => true,
						);
					}
				}
				$correct = implode( ', ', $marked );
				break;
			case QuestionType::RATING:
				$min = (int) ( $q->meta['min'] ?? 1 );
				$max = (int) ( $q->meta['max'] ?? 5 );
				for ( $n = $min; $n <= $max; $n++ ) {
					$label     = $n === $min ? (string) ( $q->meta['low'] ?? '' ) : ( $n === $max ? (string) ( $q->meta['high'] ?? '' ) : '' );
					$answers[] = array(
						'text'    => Format::number( $n ) . ( '' !== trim( $label ) ? ' (' . self::plain( $label ) . ')' : '' ),
						'correct' => false,
					);
				}
				break;
			case QuestionType::ESSAY:
				$correct = __( 'Graded by staff', 'rooster-lms' );
				break;
			case QuestionType::HOTSPOT:
				$count = count( $q->key->correct );
				/* translators: %s: number of areas of the image. */
				$correct = sprintf( _n( '%s area of the image', '%s areas of the image', $count, 'rooster-lms' ), Format::number( $count ) );
				break;
			case QuestionType::H5P:
				$library = (string) ( $q->meta['h5p']['library'] ?? '' );
				/* translators: %s: the H5P content type, e.g. H5P.MultiChoice. */
				$correct = '' !== $library ? sprintf( __( 'Interactive content (%s)', 'rooster-lms' ), $library ) : __( 'Interactive content', 'rooster-lms' );
				break;
		}
		return array(
			'question'    => $question,
			'answers'     => $answers,
			'correct'     => $correct,
			'explanation' => self::plain( $q->explanation ),
		);
	}

	public static function answers_cell( array $answers ): string {
		$lines = array();
		foreach ( $answers as $answer ) {
			$lines[] = ( $answer['correct'] ? '✓ ' : '' ) . $answer['text'];
		}
		return implode( "\n", $lines );
	}

	public static function plain( string $html ): string {
		$text = (string) preg_replace( '#<\s*(br|/p|/li|/div|/h[1-6])\b[^>]*>#i', "\n", $html );
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = (string) preg_replace( "/[ \t\x{00A0}]+/u", ' ', $text );
		return trim( (string) preg_replace( "/\s*\n\s*/", "\n", $text ) );
	}

	private static function sides( array $options ): array {
		$out = array(
			0 => array(),
			1 => array(),
		);
		foreach ( $options as $option ) {
			if ( ! is_array( $option ) || ! is_string( $option['uuid'] ?? null ) ) {
				continue;
			}
			$side                            = 1 === (int) ( $option['side'] ?? 0 ) ? 1 : 0;
			$out[ $side ][ $option['uuid'] ] = self::plain( (string) ( $option['label'] ?? '' ) );
		}
		return $out;
	}

	private static function number( array $n, string $unit ): string {
		Format::ensure_locale();
		$text = number_format_i18n( $n['value'], self::decimals( $n['value'] ) );
		if ( $n['tolerance'] > 0 ) {
			$text .= ' ± ' . number_format_i18n( $n['tolerance'], self::decimals( $n['tolerance'] ) );
		}
		return '' !== trim( $unit ) ? $text . ' ' . self::plain( $unit ) : $text;
	}

	private static function decimals( float $value ): int {
		$text = rtrim( rtrim( sprintf( '%.4F', $value ), '0' ), '.' );
		$dot  = strpos( $text, '.' );
		return false === $dot ? 0 : strlen( $text ) - $dot - 1;
	}
}
