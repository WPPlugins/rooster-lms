<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class QuestionParser {

	public const BLOCK = 'rooster-lms/question';

	public const DIFFICULTY_MAX = 5;

	public const EXPECTED_MIN = 1;

	public const EXPECTED_MAX = 7200;

	public const EXTRA_MAX_KEYS = 50;

	public const EXTRA_MAX_TEXT = 2000;

	public const STIMULUS = 'rooster-lms/stimulus';

	public const TIME_LIMIT_MIN = 5;

	public const TIME_LIMIT_MAX = 3600;

	private array $texts = array();

	public function parse( string $post_content, bool $survey = false ): array {
		$blocks   = array();
		$problems = array();
		$seen     = array();
		foreach ( self::find( parse_blocks( $post_content ) ) as $index => $attrs ) {
			$uuid = self::uuid( $attrs['uuid'] ?? null );
			if ( '' === $uuid ) {
				$problems[] = new ParseProblem( is_string( $attrs['uuid'] ?? null ) && '' !== trim( (string) $attrs['uuid'] ) ? 'bad_uuid' : 'missing_uuid', $index );
				continue;
			}
			if ( isset( $seen[ $uuid ] ) ) {
				$problems[] = new ParseProblem( 'duplicate_uuid', $index );
				continue;
			}
			$seen[ $uuid ] = true;
			$block         = self::block( $uuid, $attrs, $index, $survey );
			if ( $block instanceof ParseProblem ) {
				$problems[] = $block;
				continue;
			}
			$blocks[] = $block;
		}
		return array(
			'blocks'   => $blocks,
			'problems' => $problems,
		);
	}

	public function texts( int $post_id ): array {
		if ( isset( $this->texts[ $post_id ] ) ) {
			return $this->texts[ $post_id ];
		}
		$out = array();
		foreach ( self::find( parse_blocks( (string) get_post_field( 'post_content', $post_id, 'raw' ) ) ) as $attrs ) {
			$uuid = self::uuid( $attrs['uuid'] ?? null );
			if ( '' === $uuid || isset( $out[ $uuid ] ) ) {
				continue;
			}
			$options = array();
			$targets = array();
			foreach ( (array) ( $attrs['options'] ?? array() ) as $option ) {
				$id = is_array( $option ) ? self::uuid( $option['uuid'] ?? null ) : '';
				if ( '' !== $id ) {
					$options[ $id ] = self::str( $option['label'] ?? '' );
				}
			}
			foreach ( (array) ( $attrs['pairs'] ?? array() ) as $pair ) {
				$left  = is_array( $pair ) ? self::uuid( $pair['uuid'] ?? null ) : '';
				$right = is_array( $pair ) ? self::uuid( $pair['matchUuid'] ?? null ) : '';
				if ( '' !== $left ) {
					$options[ $left ] = self::str( $pair['label'] ?? '' );
				}
				if ( '' !== $right ) {
					$targets[ $right ] = self::str( $pair['matchLabel'] ?? '' );
				}
			}
			foreach ( (array) ( $attrs['zones'] ?? array() ) as $zone ) {
				$left  = is_array( $zone ) ? self::uuid( $zone['uuid'] ?? null ) : '';
				$right = is_array( $zone ) ? self::uuid( $zone['matchUuid'] ?? null ) : '';
				if ( '' !== $left ) {
					$options[ $left ] = self::str( $zone['label'] ?? '' );
				}
				if ( '' !== $right ) {
					$targets[ $right ] = self::str( $zone['matchLabel'] ?? '' );
				}
			}
			$feedback = array();
			foreach ( (array) ( $attrs['options'] ?? array() ) as $option ) {
				$id = is_array( $option ) ? self::uuid( $option['uuid'] ?? null ) : '';
				if ( '' !== $id && is_string( $option['feedback'] ?? null ) && '' !== $option['feedback'] ) {
					$feedback[ $id ] = self::str( $option['feedback'] );
				}
			}
			$out[ $uuid ] = array(
				'type'        => self::str( $attrs['qtype'] ?? 'single' ),
				'text'        => self::str( $attrs['text'] ?? '' ),
				'explanation' => self::str( $attrs['explanation'] ?? '' ),
				'options'     => $options,
				'targets'     => $targets,
				'low'         => self::str( $attrs['lowLabel'] ?? '' ),
				'high'        => self::str( $attrs['highLabel'] ?? '' ),
				'feedback'    => $feedback,
				'unit'        => self::str( $attrs['unitLabel'] ?? '' ),
				'stimulus'    => is_array( $attrs['_stimulus'] ?? null ) ? (string) ( $attrs['_stimulus']['text'] ?? '' ) : '',
			);
		}
		$this->texts[ $post_id ] = $out;
		return $out;
	}

	public function forget( ?int $post_id = null ): void {
		if ( null === $post_id ) {
			$this->texts = array();
			return;
		}
		unset( $this->texts[ $post_id ] );
	}

	public static function uuids( string $post_content ): array {
		$out = array();
		foreach ( self::find( parse_blocks( $post_content ) ) as $attrs ) {
			$uuid = self::uuid( $attrs['uuid'] ?? null );
			if ( '' !== $uuid ) {
				$out[] = $uuid;
			}
		}
		return $out;
	}

	private static function h5p_key( array $attrs ): ?array {
		$id = self::image_id( $attrs['h5pContent'] ?? null );
		if ( $id <= 0 ) {
			return null;
		}
		$content = \RoosterLMS\H5P\Engine::question_content( $id );
		if ( null === $content ) {
			return null;
		}
		return array(
			'content_id' => $id,
			'library'    => (string) $content['library'],
			'hash'       => (string) $content['hash'],
			'params'     => (string) $content['params'],
		);
	}

	public static function markers( string $text ): array {
		preg_match_all( '/\[\[(\d{1,3})\]\]/', $text, $m );
		return array_map( 'intval', $m[1] );
	}

	public static function uuid( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = strtolower( trim( $value ) );
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value ) ? $value : '';
	}

	private static function find( array $blocks, ?array &$stimulus = null ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$name = $block['blockName'] ?? null;
			if ( self::STIMULUS === $name ) {
				$stimulus = self::stimulus_of( is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array() );
				continue;
			}
			if ( self::BLOCK === $name ) {
				$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				if ( null !== $stimulus ) {
					$attrs['_stimulus'] = $stimulus;
				}
				$out[] = $attrs;
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$out = array_merge( $out, self::find( $block['innerBlocks'], $stimulus ) );
			}
		}
		return $out;
	}

	private static function stimulus_of( array $attrs ): ?array {
		$text  = self::str( $attrs['text'] ?? '' );
		$media = self::image_id( $attrs['media'] ?? null );
		if ( '' === trim( wp_strip_all_tags( $text ) ) && $media <= 0 ) {
			return null;
		}
		$id = self::uuid( $attrs['uuid'] ?? null );
		return array(
			'id'    => '' !== $id ? $id : substr( md5( $text . '|' . $media ), 0, 12 ),
			'text'  => $text,
			'media' => $media,
		);
	}

	public static function slider( $raw ): ?array {
		if ( ! is_array( $raw ) || ! is_numeric( $raw['min'] ?? null ) || ! is_numeric( $raw['max'] ?? null ) ) {
			return null;
		}
		$min  = (float) $raw['min'];
		$max  = (float) $raw['max'];
		$step = is_numeric( $raw['step'] ?? null ) ? (float) $raw['step'] : 1.0;
		if ( $min >= $max || $step <= 0 ) {
			return null;
		}
		return array(
			'min'  => $min,
			'max'  => $max,
			'step' => $step,
		);
	}

	private static function block( string $uuid, array $attrs, int $index, bool $survey = false ): QuestionBlock|ParseProblem {
		$type = QuestionType::from_slug( self::str( $attrs['qtype'] ?? 'single' ) );
		if ( null === $type ) {
			return new ParseProblem( 'bad_type', $index );
		}
		if ( $type->survey_only() && ! $survey ) {
			return new ParseProblem( 'survey_only', $index );
		}
		$points  = isset( $attrs['points'] ) && is_numeric( $attrs['points'] ) ? round( max( 0.0, min( 100.0, (float) $attrs['points'] ) ), 2 ) : 1.0;
		$fold    = FoldOptions::from_array( is_array( $attrs['fold'] ?? null ) ? $attrs['fold'] : array() );
		$partial = isset( $attrs['partial'] ) && is_bool( $attrs['partial'] ) ? $attrs['partial'] : $type->partial_by_default();
		$text    = self::str( $attrs['text'] ?? '' );
		$ids     = array( $uuid => true );
		$options = array();
		$correct = array();
		$order   = array();
		$pairs   = array();
		$gaps    = array();
		$answers = array();
		$number  = null;
		$h5p     = null;
		$zones   = null;
		$mark    = null;
		$words   = array();

		$check = static function ( $value ) use ( &$ids ): string {
			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				return 'missing_uuid';
			}
			$id = self::uuid( $value );
			if ( '' === $id ) {
				return 'bad_uuid';
			}
			if ( isset( $ids[ $id ] ) ) {
				return 'duplicate_uuid';
			}
			$ids[ $id ] = true;
			return '';
		};

		if ( $type->uses_options() ) {
			foreach ( (array) ( $attrs['options'] ?? array() ) as $option ) {
				$option = is_array( $option ) ? $option : array();
				$code   = $check( $option['uuid'] ?? null );
				if ( '' !== $code ) {
					return new ParseProblem( $code, $index );
				}
				$id  = self::uuid( $option['uuid'] );
				$row = self::with_image(
					array(
						'uuid'  => $id,
						'label' => self::str( $option['label'] ?? '' ),
						'side'  => 0,
					),
					$option['image'] ?? null
				);
				$feedback = self::str( $option['feedback'] ?? '' );
				if ( '' !== trim( wp_strip_all_tags( $feedback ) ) ) {
					$row['feedback'] = $feedback;
				}
				$options[] = $row;
				$order[]   = $id;
				if ( ! empty( $option['correct'] ) ) {
					$correct[] = $id;
				}
			}
			$count = count( $options );
			if ( ( QuestionType::TRUE_FALSE === $type && 2 !== $count ) || $count < 2 ) {
				return new ParseProblem( 'bad_type', $index );
			}
			if ( QuestionType::ORDER !== $type ) {
				$need_one = QuestionType::SINGLE === $type || QuestionType::TRUE_FALSE === $type;
				if ( ! $survey && ( ( $need_one && 1 !== count( $correct ) ) || ( ! $need_one && array() === $correct ) ) ) {
					return new ParseProblem( 'no_correct', $index );
				}
			}
			if ( QuestionType::ORDER !== $type ) {
				$order = array();
			} else {
				$correct = array();
			}
		} elseif ( QuestionType::MATCH === $type ) {
			$many   = ! empty( $attrs['many'] );
			$groups = array();
			foreach ( (array) ( $attrs['pairs'] ?? array() ) as $pair ) {
				$pair  = is_array( $pair ) ? $pair : array();
				$right = self::uuid( $pair['matchUuid'] ?? null );
				$named = Normaliser::fold( trim( wp_strip_all_tags( self::str( $pair['matchLabel'] ?? '' ) ) ), true, true );
				if ( $many && '' !== $named && isset( $groups[ $named ] ) ) {
					$right = $groups[ $named ];
				}
				$known = $many && '' !== $right && in_array( $right, $groups, true );
				foreach ( $known ? array( 'uuid' ) : array( 'uuid', 'matchUuid' ) as $field ) {
					$code = $check( 'matchUuid' === $field ? $right : ( $pair[ $field ] ?? null ) );
					if ( '' !== $code ) {
						return new ParseProblem( $code, $index );
					}
				}
				$left           = self::uuid( $pair['uuid'] );
				$pairs[ $left ] = $right;
				if ( $many && '' !== $named && ! isset( $groups[ $named ] ) ) {
					$groups[ $named ] = $right;
				}
				$options[] = self::with_image(
					array(
						'uuid'  => $left,
						'label' => self::str( $pair['label'] ?? '' ),
						'side'  => 0,
					),
					$pair['image'] ?? null
				);
				if ( $known ) {
					continue;
				}
				$options[] = self::with_image(
					array(
						'uuid'  => $right,
						'label' => self::str( $pair['matchLabel'] ?? '' ),
						'side'  => 1,
					),
					$pair['matchImage'] ?? null
				);
			}
			if ( array() === $pairs ) {
				return new ParseProblem( 'no_correct', $index );
			}
		} elseif ( QuestionType::GAPS === $type ) {
			$list    = array_values( (array) ( $attrs['gaps'] ?? array() ) );
			$markers = self::markers( $text );
			$sorted  = $markers;
			sort( $sorted );
			if ( array() === $list || range( 1, count( $list ) ) !== $sorted ) {
				return new ParseProblem( 'gap_count', $index );
			}
			foreach ( $list as $gap ) {
				$gap  = is_array( $gap ) ? $gap : array();
				$code = $check( $gap['uuid'] ?? null );
				if ( '' !== $code ) {
					return new ParseProblem( $code, $index );
				}
				$accepted = self::answers( (array) ( $gap['answers'] ?? array() ) );
				$num      = QuestionKey::number( $gap['number'] ?? null );
				if ( ! $survey && array() === $accepted && null === $num ) {
					return new ParseProblem( 'no_correct', $index );
				}
				$gaps[] = array(
					'uuid'    => self::uuid( $gap['uuid'] ),
					'answers' => $accepted,
					'number'  => $num,
				);
			}
		} elseif ( QuestionType::H5P === $type ) {
			$h5p = self::h5p_key( $attrs );
			if ( null === $h5p ) {
				return new ParseProblem( 'no_content', $index );
			}
		} elseif ( QuestionType::SHORT === $type ) {
			$answers = self::answers( (array) ( $attrs['answers'] ?? array() ) );
			$number  = QuestionKey::number( $attrs['number'] ?? null );
			if ( ! $survey && array() === $answers && null === $number ) {
				return new ParseProblem( 'no_correct', $index );
			}
		} elseif ( $type->is_zoned() ) {
			if ( self::image_id( $attrs['image'] ?? null ) <= 0 ) {
				return new ParseProblem( 'no_image', $index );
			}
			$zones = array();
			foreach ( array_slice( array_values( (array) ( $attrs['zones'] ?? array() ) ), 0, Zones::MAX ) as $zone ) {
				$zone = is_array( $zone ) ? $zone : array();
				$code = $check( $zone['uuid'] ?? null );
				if ( '' !== $code ) {
					return new ParseProblem( $code, $index );
				}
				$shape = Zones::clean( $zone['shape'] ?? null, $zone['coords'] ?? null );
				if ( null === $shape ) {
					return new ParseProblem( 'bad_zone', $index );
				}
				$id        = self::uuid( $zone['uuid'] );
				$zones[]   = array( 'uuid' => $id ) + $shape;
				$options[] = array(
					'uuid'  => $id,
					'label' => self::str( $zone['label'] ?? '' ),
					'side'  => 0,
				);
				if ( QuestionType::HOTSPOT === $type ) {
					if ( ! empty( $zone['correct'] ) ) {
						$correct[] = $id;
					}
					continue;
				}
				$code = $check( $zone['matchUuid'] ?? null );
				if ( '' !== $code ) {
					return new ParseProblem( $code, $index );
				}
				$target       = self::uuid( $zone['matchUuid'] );
				$pairs[ $id ] = $target;
				$options[]    = array(
					'uuid'  => $target,
					'label' => self::str( $zone['matchLabel'] ?? '' ),
					'side'  => 1,
				);
			}
			if ( array() === $zones ) {
				return new ParseProblem( 'no_zones', $index );
			}
			if ( QuestionType::HOTSPOT === $type && ! $survey && array() === $correct ) {
				return new ParseProblem( 'no_correct', $index );
			}
		} elseif ( QuestionType::MARK === $type ) {
			$passage = self::str( $attrs['passage'] ?? '' );
			$tokens  = mb_strlen( $passage ) <= MarkWords::MAX_CHARS ? MarkWords::tokens( $passage ) : null;
			$count   = null === $tokens ? 0 : MarkWords::count( $tokens['parts'] );
			if ( null === $tokens || $count < 1 || $count > MarkWords::MAX_WORDS ) {
				return new ParseProblem( 'no_words', $index );
			}
			if ( ! $survey && array() === $tokens['marked'] ) {
				return new ParseProblem( 'no_correct', $index );
			}
			$mark  = array(
				'count' => $count,
				'words' => $tokens['marked'],
			);
			$words = $tokens['parts'];
		}
		$scale = null;
		$meta  = array(
			'required'    => ! empty( $attrs['required'] ),
			'hint'        => self::str( $attrs['hint'] ?? '' ),
			'image'       => self::image_id( $attrs['image'] ?? null ),
			'interactive' => in_array( $attrs['interactive'] ?? '', array( 'on', 'off' ), true ) ? (string) $attrs['interactive'] : '',
			'media'       => self::image_id( $attrs['media'] ?? null ),
			'stimulus'    => is_array( $attrs['_stimulus'] ?? null ) ? $attrs['_stimulus'] : null,
		);
		if ( QuestionType::SHORT === $type && null !== $number && array() === $answers ) {
			$meta['numeric'] = true;
			$meta['unit']    = self::str( $attrs['unitLabel'] ?? '' );
			$meta['slider']  = self::slider( $attrs['slider'] ?? null );
		}
		if ( QuestionType::GAPS === $type ) {
			$meta['choices'] = self::gap_choices( $attrs );
			if ( array() !== $meta['choices'] ) {
				$meta['gap_inputs'] = self::numeric_gaps( $attrs );
			}
		}
		if ( QuestionType::MATCH === $type && ! empty( $attrs['many'] ) ) {
			$meta['many'] = true;
		}
		if ( QuestionType::RATING === $type ) {
			$raw = is_array( $attrs['scale'] ?? null ) ? $attrs['scale'] : array();
			if ( ! empty( $attrs['nps'] ) ) {
				$raw = array( 'nps' => true );
			}
			if ( array() !== $raw && empty( $raw['nps'] ) ) {
				$min = $raw['min'] ?? 1;
				$max = $raw['max'] ?? 5;
				if ( ! is_numeric( $min ) || ! is_numeric( $max ) || (int) $min < 1 || (int) $max > 10 || (int) $min >= (int) $max ) {
					return new ParseProblem( 'bad_scale', $index );
				}
			}
			$scale  = QuestionKey::scale( $raw );
			$meta   = array_merge(
				$meta,
				$scale,
				array(
					'self' => ! empty( $attrs['self'] ) && empty( $attrs['nps'] ),
					'low'  => self::str( $attrs['lowLabel'] ?? '' ),
					'high' => self::str( $attrs['highLabel'] ?? '' ),
				)
			);
			$points = 0.0;
		}
		$limit = null;
		if ( $type->is_timeable() && isset( $attrs['timeLimit'] ) && is_numeric( $attrs['timeLimit'] ) && (int) $attrs['timeLimit'] > 0 ) {
			$limit = max( self::TIME_LIMIT_MIN, min( self::TIME_LIMIT_MAX, (int) $attrs['timeLimit'] ) );
		}
		if ( null !== $h5p ) {
			$meta['h5p'] = array(
				'content_id' => $h5p['content_id'],
				'library'    => $h5p['library'],
			);
		}
		if ( $type->is_zoned() ) {
			$meta['stage'] = $meta['image'];
			$meta['image'] = 0;
			$meta['multi'] = QuestionType::HOTSPOT === $type && 1 !== count( $correct );
			if ( QuestionType::LABEL === $type ) {
				$meta['zones'] = $zones;
				$zones         = null;
			}
		}
		if ( array() !== $words ) {
			$meta['words'] = $words;
		}
		sort( $correct, SORT_STRING );
		$key      = new QuestionKey( $type, $correct, $order, $pairs, $gaps, $answers, $number, $fold, $partial, $scale, $h5p, $zones, $mark );
		$revision = isset( $attrs['revision'] ) && is_numeric( $attrs['revision'] ) ? max( 0, (int) $attrs['revision'] ) : 0;
		$category = self::image_id( $attrs['category'] ?? null );
		$aq       = self::metadata( $attrs, $uuid );
		return new QuestionBlock( $uuid, $type, $points, $key, $options, $text, self::str( $attrs['explanation'] ?? '' ), $revision, $limit, QuestionDisplay::clean_meta( $meta ), $category > 0 ? $category : null, $aq['difficulty'], $aq['skill'] > 0 ? $aq['skill'] : null, $aq['expectedTime'], $aq['family'], $aq['extra'] );
	}

	public static function metadata( array $attrs, string $uuid = '' ): array {
		$difficulty = isset( $attrs['difficulty'] ) && is_numeric( $attrs['difficulty'] ) ? max( 0, min( self::DIFFICULTY_MAX, (int) $attrs['difficulty'] ) ) : 0;
		$expected   = $attrs['expectedTime'] ?? null;
		$family     = self::uuid( $attrs['family'] ?? null );
		return array(
			'difficulty'   => $difficulty,
			'skill'        => self::image_id( $attrs['skill'] ?? null ),
			'expectedTime' => is_numeric( $expected ) && (int) $expected > 0 ? max( self::EXPECTED_MIN, min( self::EXPECTED_MAX, (int) $expected ) ) : null,
			'family'       => $family !== $uuid ? $family : '',
			'extra'        => self::extra( $attrs['extra'] ?? null ),
		);
	}

	public static function extra( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$scalar = static function ( $v ) {
			if ( is_bool( $v ) || is_int( $v ) || is_float( $v ) ) {
				return $v;
			}
			return is_string( $v ) ? mb_substr( wp_strip_all_tags( $v ), 0, self::EXTRA_MAX_TEXT ) : null;
		};
		$out    = array();
		foreach ( $value as $key => $v ) {
			if ( count( $out ) >= self::EXTRA_MAX_KEYS || ! is_string( $key ) || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $key ) ) {
				continue;
			}
			if ( is_array( $v ) ) {
				$list = array();
				foreach ( array_slice( array_values( $v ), 0, 100 ) as $item ) {
					$item = $scalar( $item );
					if ( null !== $item ) {
						$list[] = $item;
					}
				}
				$out[ $key ] = $list;
				continue;
			}
			$v = $scalar( $v );
			if ( null !== $v ) {
				$out[ $key ] = $v;
			}
		}
		return $out;
	}

	public static function gap_choices( array $attrs ): array {
		if ( array_key_exists( 'gapSelect', $attrs ) && empty( $attrs['gapSelect'] ) ) {
			return array();
		}
		$words = array();
		$add   = static function ( string $word ) use ( &$words ): void {
			$word = trim( $word );
			$fold = Normaliser::fold( $word, true, true );
			if ( '' !== $word && ! isset( $words[ $fold ] ) ) {
				$words[ $fold ] = $word;
			}
		};
		foreach ( array_values( (array) ( $attrs['gaps'] ?? array() ) ) as $gap ) {
			$gap      = is_array( $gap ) ? $gap : array();
			$accepted = self::answers( (array) ( $gap['answers'] ?? array() ) );
			if ( array() !== $accepted && null === QuestionKey::number( $gap['number'] ?? null ) ) {
				$add( $accepted[0] );
			}
		}
		foreach ( self::answers( (array) ( $attrs['gapExtra'] ?? array() ) ) as $word ) {
			$add( $word );
		}
		if ( count( $words ) < 2 ) {
			return array();
		}
		ksort( $words, SORT_STRING );
		return array_values( $words );
	}

	public static function numeric_gaps( array $attrs ): array {
		$out = array();
		foreach ( array_values( (array) ( $attrs['gaps'] ?? array() ) ) as $gap ) {
			$gap = is_array( $gap ) ? $gap : array();
			if ( null !== QuestionKey::number( $gap['number'] ?? null ) ) {
				$id = self::uuid( $gap['uuid'] ?? null );
				if ( '' !== $id ) {
					$out[] = $id;
				}
			}
		}
		return $out;
	}

	public static function image_id( $value ): int {
		if ( is_array( $value ) ) {
			$value = $value['id'] ?? null;
		}
		return is_numeric( $value ) && (int) $value > 0 ? (int) $value : 0;
	}

	private static function with_image( array $option, $image ): array {
		$id = self::image_id( $image );
		if ( $id > 0 ) {
			$option['image'] = $id;
		}
		return $option;
	}

	private static function answers( array $values ): array {
		$out = array();
		foreach ( $values as $value ) {
			if ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) {
				$value = trim( wp_strip_all_tags( (string) $value ) );
				if ( '' !== $value && ! in_array( $value, $out, true ) ) {
					$out[] = $value;
				}
			}
		}
		return $out;
	}

	private static function str( $value ): string {
		return is_string( $value ) ? $value : ( is_int( $value ) || is_float( $value ) ? (string) $value : '' );
	}
}
