<?php

namespace RoosterLMS\Admin\Questions;

use RoosterLMS\Assessment\Lineage;
use RoosterLMS\Assessment\QuestionParser;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\QuizSync;
use RoosterLMS\Content\Unit;
use RoosterLMS\Content\UnitType;
use RoosterLMS\CourseBuilder\Rev;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class QuestionStore {

	public const BLOCK = QuestionParser::BLOCK;

	public const FIELDS = array( 'qtype', 'points', 'text', 'explanation', 'options', 'pairs', 'gaps', 'answers', 'number', 'fold', 'partial', 'revision', 'timeLimit', 'required', 'scale', 'lowLabel', 'highLabel', 'self', 'hint', 'image', 'category', 'gapSelect', 'gapExtra', 'interactive', 'media', 'unitLabel', 'slider', 'nps', 'many', 'h5pContent', 'h5pLibrary', 'zones', 'passage', 'difficulty', 'skill', 'expectedTime', 'family', 'extra' );

	public const FAMILY_FIELDS = array( 'difficulty', 'skill' );

	public const TEXT_MAX = 20000;

	public const LABEL_MAX = 2000;

	public const LIST_MAX = 100;

	public readonly Unit $unit;

	public readonly int $post_id;

	private ?array $blocks = null;

	private array $cascaded = array();

	private function __construct( Unit $unit ) {
		$this->unit    = $unit;
		$this->post_id = (int) $unit->home_post_id;
	}

	public static function open( int $unit_id, ?Actor $actor = null ): self {
		$unit = $unit_id > 0 ? ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null ) : null;
		if ( null === $unit || UnitType::QUIZ !== $unit->type || (int) $unit->home_post_id <= 0 || ! get_post( (int) $unit->home_post_id ) instanceof \WP_Post ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( null !== $actor ) {
			Authorize::edit_post( $actor, (int) $unit->home_post_id );
		}
		return new self( $unit );
	}

	public function is_bank(): bool {
		return QuizMode::BANK->value === $this->unit->quiz_mode;
	}

	public function is_survey(): bool {
		return QuizMode::SURVEY->value === $this->unit->quiz_mode;
	}

	public function questions(): array {
		$out = array();
		$this->walk(
			$this->blocks(),
			static function ( array $block ) use ( &$out ): void {
				$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				$uuid  = QuestionParser::uuid( $attrs['uuid'] ?? null );
				if ( '' !== $uuid && ! isset( $out[ $uuid ] ) ) {
					$out[ $uuid ] = self::normalise( $attrs );
				}
			}
		);
		return $out;
	}

	public function order(): array {
		return array_keys( $this->questions() );
	}

	public function get( string $uuid ): array {
		$all = $this->questions();
		if ( ! isset( $all[ $uuid ] ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $all[ $uuid ];
	}

	public static function rev( array $attrs ): string {
		return Rev::of( self::normalise( $attrs ) );
	}

	public static function check_rev( array $attrs, string $rev ): void {
		if ( Rev::is_stale( $rev, self::rev( $attrs ) ) ) {
			$stale = StaleQuestion::of( $attrs );
			throw $stale;
		}
	}

	public function patch( string $uuid, array $fields, string $rev, Actor $actor, bool $new_epoch = false ): array {
		$current = $this->get( $uuid );
		self::check_rev( $current, $rev );
		$next = $current;
		foreach ( $fields as $field => $value ) {
			if ( ! in_array( $field, self::FIELDS, true ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'field' ) );
			}
			$next[ $field ] = $value;
		}
		if ( $new_epoch ) {
			$next['revision'] = max( (int) $current['revision'] + 1, is_numeric( $next['revision'] ?? null ) ? (int) $next['revision'] : 0 );
		}
		$next = self::clean( $next, $this->is_survey() );
		$this->check_metadata( $uuid, $next, $fields );
		$this->replace( $uuid, $next );
		$this->enforce_families();
		if ( ! $new_epoch ) {
			$this->write( $actor );
			return $this->get( $uuid );
		}
		QuizSync::expect_new_epoch( $this->unit->id, $uuid );
		try {
			$this->write( $actor );
		} finally {
			QuizSync::drop_new_epochs( $this->unit->id );
		}
		return $this->get( $uuid );
	}

	public function cascaded(): array {
		return $this->cascaded;
	}

	private function check_metadata( string $uuid, array $attrs, array $fields ): void {
		if ( array_key_exists( 'skill', $fields ) && (int) $attrs['skill'] > 0 && ! isset( QuestionRows::skills( array( (int) $attrs['skill'] ) )[ (int) $attrs['skill'] ] ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'skill' ) );
		}
		$sent = $fields['family'] ?? null;
		if ( null !== $sent && '' !== $sent ) {
			$family = QuestionParser::uuid( $sent );
			if ( '' === $family || $family === $uuid || ! isset( $this->questions()[ $family ] ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'family' ) );
			}
		}
	}

	private function enforce_families(): void {
		$this->cascaded = array();
		$all            = $this->questions();
		$heads          = QuizSync::heads_of( array_map( static fn( array $a ): string => (string) $a['family'], $all ) );
		foreach ( $all as $uuid => $attrs ) {
			$head           = $heads[ $uuid ] ?? '';
			$next           = $attrs;
			$next['family'] = '' !== $head && $head !== $uuid ? $head : '';
			if ( '' !== $next['family'] ) {
				foreach ( self::FAMILY_FIELDS as $field ) {
					$next[ $field ] = $all[ $head ][ $field ];
				}
			}
			if ( $next !== $attrs ) {
				$this->replace( (string) $uuid, $next );
				$this->cascaded[] = (string) $uuid;
			}
		}
	}

	public function add( array $attrs, string $after, int $position, Actor $actor ): array {
		$attrs = self::clean( self::with_uuids( $attrs ), $this->is_survey() );
		$all   = $this->questions();
		if ( isset( $all[ $attrs['uuid'] ] ) ) {
			$attrs = self::renew_uuids( $attrs );
		}
		$blocks = $this->blocks();
		$at     = count( $blocks );
		if ( '' !== $after && isset( $all[ $after ] ) ) {
			$at = $this->top_index( $after ) + 1;
		} elseif ( $position > 0 ) {
			$order = array_keys( $all );
			if ( isset( $order[ $position - 1 ] ) ) {
				$at = $this->top_index( $order[ $position - 1 ] );
			}
		}
		array_splice( $blocks, $at, 0, array( self::block( $attrs ) ) );
		$this->blocks = $blocks;
		$this->enforce_families();
		$this->write( $actor );
		return $this->questions()[ $attrs['uuid'] ] ?? $attrs;
	}

	public function remove( string $uuid, string $rev, Actor $actor ): array {
		$attrs = $this->get( $uuid );
		self::check_rev( $attrs, $rev );
		$position = array_search( $uuid, $this->order(), true );
		$blocks   = $this->blocks();
		$this->drop( $blocks, $uuid );
		$this->blocks = $blocks;
		$this->write( $actor );
		return array(
			'attrs'    => $attrs,
			'position' => false === $position ? 0 : (int) $position + 1,
		);
	}

	public function move( string $uuid, string $after, string $before, ?int $category, Actor $actor ): array {
		$attrs = $this->get( $uuid );
		$all   = $this->questions();
		if ( null !== $category ) {
			if ( $category > 0 && ! isset( Services::question_categories()->all( true )[ $category ] ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'category' ) );
			}
			$attrs['category'] = $category;
		}
		$blocks = $this->blocks();
		$this->drop( $blocks, $uuid );
		$this->blocks = $blocks;
		if ( '' !== $after && $after !== $uuid && isset( $all[ $after ] ) ) {
			$at = $this->top_index( $after ) + 1;
		} elseif ( '' !== $before && $before !== $uuid && isset( $all[ $before ] ) ) {
			$at = $this->top_index( $before );
		} else {
			$at = (int) array_search( $uuid, array_keys( $all ), true );
			$at = $this->top_index_of_position( $at );
		}
		array_splice( $blocks, $at, 0, array( self::block( $attrs ) ) );
		$this->blocks = $blocks;
		$this->write( $actor );
		return $attrs;
	}

	public function duplicate( string $uuid, Actor $actor ): array {
		$copy             = self::renew_uuids( $this->get( $uuid ) );
		$copy['revision'] = 0;
		$added            = $this->add( $copy, $uuid, 0, $actor );
		Lineage::record_copies( $this->unit->id, $this->unit->id, array( $uuid => (string) $copy['uuid'] ) );
		return $added;
	}

	public function copy_to( string $uuid, int $to_unit, bool $move, Actor $actor, string $after = '', string $before = '' ): array {
		if ( $to_unit === $this->unit->id ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'same_quiz' ) );
		}
		$attrs = $this->get( $uuid );
		$to    = self::open( $to_unit, $actor );
		$copy  = $move ? $attrs : self::renew_uuids( $attrs );
		if ( $move ) {
			$copy['revision'] = 0;
		}
		$position = 0;
		if ( '' === $after && '' !== $before ) {
			$at       = array_search( $before, $to->order(), true );
			$position = false === $at ? 0 : (int) $at + 1;
		}
		$question = $to->add( $copy, $after, $position, $actor );
		if ( $move ) {
			$this->remove( $uuid, '', $actor );
		} else {
			Lineage::record_copies( $this->unit->id, $to_unit, array( $uuid => (string) $copy['uuid'] ) );
		}
		return array(
			'question' => $question,
			'to'       => $to,
		);
	}

	public function patch_many( array $patches, Actor $actor ): array {
		$all  = $this->questions();
		$done = array();
		foreach ( $patches as $uuid => $fields ) {
			if ( ! isset( $all[ $uuid ] ) ) {
				continue;
			}
			$next = $all[ $uuid ];
			foreach ( (array) $fields as $field => $value ) {
				if ( in_array( $field, self::FIELDS, true ) ) {
					$next[ $field ] = $value;
				}
			}
			$this->replace( (string) $uuid, self::clean( $next, $this->is_survey() ) );
			$done[] = (string) $uuid;
		}
		if ( array() !== $done ) {
			$this->enforce_families();
			$this->write( $actor );
		}
		return $done;
	}

	public function import( array $patches, array $adds, Actor $actor ): array {
		$all     = $this->questions();
		$patched = array();
		$added   = array();
		foreach ( $patches as $uuid => $fields ) {
			if ( ! isset( $all[ $uuid ] ) ) {
				continue;
			}
			$next = $all[ $uuid ];
			foreach ( (array) $fields as $field => $value ) {
				if ( in_array( $field, self::FIELDS, true ) ) {
					$next[ $field ] = $value;
				}
			}
			$this->replace( (string) $uuid, self::clean( $next, $this->is_survey() ) );
			$patched[] = (string) $uuid;
		}
		$blocks = $this->blocks();
		foreach ( $adds as $attrs ) {
			$attrs = self::clean( self::with_uuids( $attrs ), $this->is_survey() );
			if ( isset( $all[ $attrs['uuid'] ] ) || in_array( $attrs['uuid'], $added, true ) ) {
				$attrs = self::renew_uuids( $attrs );
			}
			$blocks[] = self::block( $attrs );
			$added[]  = (string) $attrs['uuid'];
		}
		$this->blocks = $blocks;
		if ( array() !== $patched || array() !== $added ) {
			$this->enforce_families();
			$this->write( $actor );
		}
		return array(
			'patched' => $patched,
			'added'   => $added,
		);
	}

	public function revert( array $restore, array $remove, Actor $actor ): void {
		$all = $this->questions();
		$any = false;
		foreach ( $restore as $uuid => $attrs ) {
			if ( isset( $all[ $uuid ] ) ) {
				$this->replace( (string) $uuid, self::clean( $attrs, $this->is_survey() ) );
				$any = true;
			}
		}
		$blocks = $this->blocks();
		foreach ( $remove as $uuid ) {
			if ( isset( $all[ $uuid ] ) ) {
				$this->drop( $blocks, (string) $uuid );
				$any = true;
			}
		}
		$this->blocks = $blocks;
		if ( $any ) {
			$this->enforce_families();
			$this->write( $actor );
		}
	}

	public function remove_many( array $uuids, Actor $actor ): array {
		$all    = $this->questions();
		$order  = array_keys( $all );
		$blocks = $this->blocks();
		$gone   = array();
		foreach ( $uuids as $uuid ) {
			if ( ! isset( $all[ $uuid ] ) ) {
				continue;
			}
			$gone[] = array(
				'attrs'    => $all[ $uuid ],
				'position' => (int) array_search( $uuid, $order, true ) + 1,
			);
			$this->drop( $blocks, $uuid );
		}
		if ( array() !== $gone ) {
			$this->blocks = $blocks;
			$this->write( $actor );
		}
		return $gone;
	}

	public function copy_many( array $uuids, int $to_unit, bool $move, Actor $actor ): array {
		if ( $to_unit === $this->unit->id ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'same_quiz' ) );
		}
		$all    = $this->questions();
		$to     = self::open( $to_unit, $actor );
		$theirs = $to->questions();
		$blocks = $to->blocks();
		$copies = array();
		foreach ( $uuids as $uuid ) {
			if ( ! isset( $all[ $uuid ] ) ) {
				continue;
			}
			$copy = $move && ! isset( $theirs[ $uuid ] ) ? $all[ $uuid ] : self::renew_uuids( $all[ $uuid ] );
			if ( $move ) {
				$copy['revision'] = 0;
			}
			$copy['family'] = '';
			$copy           = self::clean( $copy, $to->is_survey() );
			$blocks[]       = self::block( $copy );
			$copies[]       = $copy;
		}
		if ( array() !== $copies ) {
			$to->blocks = $blocks;
			$to->write( $actor );
			if ( $move ) {
				$this->remove_many( $uuids, $actor );
			}
		}
		return array(
			'copies' => $copies,
			'to'     => $to,
		);
	}

	public static function defaults( string $type ): array {
		if ( null === QuestionType::from_slug( $type ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type' ) );
		}
		$attrs = array(
			'uuid'   => wp_generate_uuid4(),
			'qtype'  => $type,
			'points' => 'rating' === $type ? 0 : 1,
			'text'   => '',
		);
		switch ( $type ) {
			case 'truefalse':
				$attrs['options'] = array(
					array(
						'uuid'    => wp_generate_uuid4(),
						'label'   => __( 'True', 'rooster-lms' ),
						'correct' => true,
					),
					array(
						'uuid'    => wp_generate_uuid4(),
						'label'   => __( 'False', 'rooster-lms' ),
						'correct' => false,
					),
				);
				break;
			case 'single':
			case 'multiple':
			case 'order':
				$attrs['options'] = array(
					array(
						'uuid'    => wp_generate_uuid4(),
						'label'   => '',
						'correct' => 'single' === $type,
					),
					array(
						'uuid'    => wp_generate_uuid4(),
						'label'   => '',
						'correct' => 'multiple' === $type,
					),
				);
				break;
			case 'match':
				$attrs['pairs'] = array(
					array(
						'uuid'       => wp_generate_uuid4(),
						'label'      => '',
						'matchUuid'  => wp_generate_uuid4(),
						'matchLabel' => '',
					),
				);
				break;
			case 'gaps':
				$attrs['text'] = '[[1]]';
				$attrs['gaps'] = array(
					array(
						'uuid'    => wp_generate_uuid4(),
						'answers' => array(),
						'number'  => null,
					),
				);
				break;
		}
		return self::normalise( $attrs );
	}

	public static function renew_uuids( array $attrs ): array {
		$attrs['uuid'] = wp_generate_uuid4();
		foreach ( array( 'options', 'gaps' ) as $list ) {
			foreach ( (array) ( $attrs[ $list ] ?? array() ) as $i => $row ) {
				if ( is_array( $row ) ) {
					$attrs[ $list ][ $i ]['uuid'] = wp_generate_uuid4();
				}
			}
		}
		foreach ( (array) ( $attrs['pairs'] ?? array() ) as $i => $row ) {
			if ( is_array( $row ) ) {
				$attrs['pairs'][ $i ]['uuid']      = wp_generate_uuid4();
				$attrs['pairs'][ $i ]['matchUuid'] = wp_generate_uuid4();
			}
		}
		return $attrs;
	}

	public static function with_uuids( array $attrs ): array {
		if ( '' === QuestionParser::uuid( $attrs['uuid'] ?? null ) ) {
			$attrs['uuid'] = wp_generate_uuid4();
		}
		foreach ( array( 'options', 'gaps' ) as $list ) {
			foreach ( (array) ( $attrs[ $list ] ?? array() ) as $i => $row ) {
				if ( is_array( $row ) && '' === QuestionParser::uuid( $row['uuid'] ?? null ) ) {
					$attrs[ $list ][ $i ]['uuid'] = wp_generate_uuid4();
				}
			}
		}
		foreach ( (array) ( $attrs['pairs'] ?? array() ) as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( '' === QuestionParser::uuid( $row['uuid'] ?? null ) ) {
				$attrs['pairs'][ $i ]['uuid'] = wp_generate_uuid4();
			}
			if ( '' === QuestionParser::uuid( $row['matchUuid'] ?? null ) ) {
				$attrs['pairs'][ $i ]['matchUuid'] = wp_generate_uuid4();
			}
		}
		return $attrs;
	}

	public static function clean( array $attrs, bool $survey ): array {
		$type = QuestionType::from_slug( (string) ( $attrs['qtype'] ?? 'single' ) );
		if ( null === $type || ( $type->survey_only() && ! $survey ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type' ) );
		}
		$attrs              = self::with_uuids( $attrs );
		$out                = array(
			'uuid'  => $attrs['uuid'],
			'qtype' => $type->slug(),
		);
		$out['points']      = QuestionType::RATING === $type ? 0 : round( max( 0.0, min( 100.0, is_numeric( $attrs['points'] ?? null ) ? (float) $attrs['points'] : 1.0 ) ), 2 );
		$out['text']        = self::rich( $attrs['text'] ?? '' );
		$out['explanation'] = self::rich( $attrs['explanation'] ?? '' );
		$out['hint']        = self::rich( $attrs['hint'] ?? '' );
		$seen               = array( $out['uuid'] => true );
		$fresh              = static function ( $value ) use ( &$seen ): string {
			$id = QuestionParser::uuid( $value );
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				$id = wp_generate_uuid4();
			}
			$seen[ $id ] = true;
			return $id;
		};
		$options            = array();
		foreach ( array_slice( array_values( (array) ( $attrs['options'] ?? array() ) ), 0, self::LIST_MAX ) as $row ) {
			$row    = is_array( $row ) ? $row : array();
			$option = array(
				'uuid'    => $fresh( $row['uuid'] ?? null ),
				'label'   => self::label( $row['label'] ?? '' ),
				'correct' => ! empty( $row['correct'] ),
			);
			$image  = QuestionParser::image_id( $row['image'] ?? null );
			if ( $image > 0 ) {
				$option['image'] = $image;
			}
			$feedback = self::rich( $row['feedback'] ?? '' );
			if ( '' !== trim( wp_strip_all_tags( $feedback ) ) ) {
				$option['feedback'] = $feedback;
			}
			$options[] = $option;
		}
		$out['options'] = $options;
		$pairs          = array();
		$many           = QuestionType::MATCH === $type && ! empty( $attrs['many'] );
		$groups         = array();
		foreach ( array_slice( array_values( (array) ( $attrs['pairs'] ?? array() ) ), 0, self::LIST_MAX ) as $row ) {
			$row   = is_array( $row ) ? $row : array();
			$named = self::label( $row['matchLabel'] ?? '' );
			$fold  = \RoosterLMS\Assessment\Normaliser::fold( trim( wp_strip_all_tags( $named ) ), true, true );
			$group = $many && '' !== $fold && isset( $groups[ $fold ] ) ? $groups[ $fold ] : $fresh( $row['matchUuid'] ?? null );
			if ( $many && '' !== $fold && ! isset( $groups[ $fold ] ) ) {
				$groups[ $fold ] = $group;
			}
			$pair = array(
				'uuid'       => $fresh( $row['uuid'] ?? null ),
				'label'      => self::label( $row['label'] ?? '' ),
				'matchUuid'  => $group,
				'matchLabel' => $named,
			);
			foreach ( array( 'image', 'matchImage' ) as $key ) {
				$image = QuestionParser::image_id( $row[ $key ] ?? null );
				if ( $image > 0 ) {
					$pair[ $key ] = $image;
				}
			}
			$pairs[] = $pair;
		}
		$out['pairs'] = $pairs;
		$gaps         = array();
		foreach ( array_slice( array_values( (array) ( $attrs['gaps'] ?? array() ) ), 0, self::LIST_MAX ) as $row ) {
			$row    = is_array( $row ) ? $row : array();
			$gaps[] = array(
				'uuid'    => $fresh( $row['uuid'] ?? null ),
				'answers' => self::answers( $row['answers'] ?? array() ),
				'number'  => self::number( $row['number'] ?? null ),
			);
		}
		$out['gaps']      = $gaps;
		$out['gapSelect'] = ! array_key_exists( 'gapSelect', $attrs ) || ! empty( $attrs['gapSelect'] );
		$out['gapExtra']  = self::answers( $attrs['gapExtra'] ?? array() );
		$out['answers']   = self::answers( $attrs['answers'] ?? array() );
		$out['number']    = self::number( $attrs['number'] ?? null );
		$fold             = is_array( $attrs['fold'] ?? null ) ? $attrs['fold'] : array();
		$accents          = (string) ( $fold['accents'] ?? 'caps' );
		$out['fold']      = array(
			'accents'    => in_array( $accents, array( 'caps', 'always', 'never' ), true ) ? $accents : 'caps',
			'homoglyphs' => ! isset( $fold['homoglyphs'] ) || (bool) $fold['homoglyphs'],
		);
		$out['partial']   = is_bool( $attrs['partial'] ?? null ) ? $attrs['partial'] : null;
		$out['revision']  = max( 0, (int) ( $attrs['revision'] ?? 0 ) );
		$limit            = $attrs['timeLimit'] ?? null;
		$out['timeLimit'] = $type->is_timeable() && is_numeric( $limit ) && (int) $limit > 0 ? max( QuestionParser::TIME_LIMIT_MIN, min( QuestionParser::TIME_LIMIT_MAX, (int) $limit ) ) : null;
		$out['required']  = ! empty( $attrs['required'] );
		$scale            = is_array( $attrs['scale'] ?? null ) ? $attrs['scale'] : array();
		$min              = max( 1, min( 9, (int) ( $scale['min'] ?? 1 ) ) );
		$max              = max( $min + 1, min( 10, (int) ( $scale['max'] ?? 5 ) ) );
		$out['nps']       = QuestionType::RATING === $type && ! empty( $attrs['nps'] );
		$out['many']      = $many;
		$out['scale']     = $out['nps'] ? array(
			'min' => 0,
			'max' => 10,
		) : array(
			'min' => $min,
			'max' => $max,
		);
		$out['lowLabel']  = self::label( $attrs['lowLabel'] ?? '' );
		$out['highLabel'] = self::label( $attrs['highLabel'] ?? '' );
		$out['self']      = ! empty( $attrs['self'] );
		$out['image']     = QuestionParser::image_id( $attrs['image'] ?? null );
		$out['category']  = QuestionParser::image_id( $attrs['category'] ?? null );
		$out['interactive'] = in_array( $attrs['interactive'] ?? '', array( 'on', 'off' ), true ) ? (string) $attrs['interactive'] : '';
		$out['media']       = QuestionParser::image_id( $attrs['media'] ?? null );
		$out['unitLabel']   = self::label( $attrs['unitLabel'] ?? '' );
		$out['slider']      = QuestionParser::slider( $attrs['slider'] ?? null );

		$out['h5pContent'] = QuestionParser::image_id( $attrs['h5pContent'] ?? null );
		$out['h5pLibrary'] = self::label( $attrs['h5pLibrary'] ?? '' );

		$zones = array();
		foreach ( array_slice( array_values( (array) ( $attrs['zones'] ?? array() ) ), 0, \RoosterLMS\Assessment\Zones::MAX ) as $row ) {
			$row   = is_array( $row ) ? $row : array();
			$shape = \RoosterLMS\Assessment\Zones::clean( $row['shape'] ?? null, $row['coords'] ?? null );
			if ( null === $shape ) {
				continue;
			}
			$zone = array(
				'uuid'  => $fresh( $row['uuid'] ?? null ),
				'label' => self::label( $row['label'] ?? '' ),
			) + $shape;
			if ( QuestionType::LABEL === $type ) {
				$zone['matchUuid']  = $fresh( $row['matchUuid'] ?? null );
				$zone['matchLabel'] = self::label( $row['matchLabel'] ?? '' );
			} else {
				$zone['correct'] = ! empty( $row['correct'] );
			}
			$zones[] = $zone;
		}
		$out['zones']   = $zones;
		$passage        = is_string( $attrs['passage'] ?? null ) ? wp_check_invalid_utf8( str_replace( array( "\r\n", "\r" ), "\n", $attrs['passage'] ) ) : '';
		$out['passage'] = mb_substr( $passage, 0, \RoosterLMS\Assessment\MarkWords::MAX_CHARS );
		$aq                  = QuestionParser::metadata( $attrs, (string) $out['uuid'] );
		$out['difficulty']   = $aq['difficulty'];
		$out['skill']        = $aq['skill'];
		$out['expectedTime'] = $aq['expectedTime'];
		$out['family']       = $aq['family'];
		$out['extra']        = QuestionMetadata::clean( $attrs['extra'] ?? null );
		return self::normalise( $out );
	}

	public static function normalise( array $attrs ): array {
		$defaults = array(
			'uuid'         => '',
			'qtype'        => 'single',
			'points'       => 1,
			'text'         => '',
			'explanation'  => '',
			'options'      => array(),
			'pairs'        => array(),
			'gaps'         => array(),
			'answers'      => array(),
			'number'       => null,
			'fold'         => array(
				'accents'    => 'caps',
				'homoglyphs' => true,
			),
			'partial'      => null,
			'revision'     => 0,
			'timeLimit'    => null,
			'required'     => false,
			'scale'        => array(
				'min' => 1,
				'max' => 5,
			),
			'lowLabel'     => '',
			'highLabel'    => '',
			'self'         => false,
			'hint'         => '',
			'image'        => 0,
			'category'     => 0,
			'gapSelect'    => true,
			'gapExtra'     => array(),
			'interactive'  => '',
			'media'        => 0,
			'unitLabel'    => '',
			'slider'       => null,
			'nps'          => false,
			'many'         => false,
			'h5pContent'   => 0,
			'h5pLibrary'   => '',
			'zones'        => array(),
			'passage'      => '',
			'difficulty'   => 0,
			'skill'        => 0,
			'expectedTime' => null,
			'family'       => '',
			'extra'        => array(),
		);
		$out = array();
		foreach ( $defaults as $key => $default ) {
			$out[ $key ] = array_key_exists( $key, $attrs ) ? $attrs[ $key ] : $default;
		}
		foreach ( array( 'options', 'pairs', 'gaps', 'answers', 'gapExtra' ) as $list ) {
			$out[ $list ] = array_values( is_array( $out[ $list ] ) ? $out[ $list ] : array() );
		}
		$out['zones'] = array_values( is_array( $out['zones'] ) ? $out['zones'] : array() );
		$out['extra'] = is_array( $out['extra'] ) ? $out['extra'] : array();
		return $out;
	}

	public static function block( array $attrs ): array {
		return array(
			'blockName'    => self::BLOCK,
			'attrs'        => self::compact( $attrs ),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}

	private static function compact( array $attrs ): array {
		$defaults = self::normalise( array() );
		$out      = array();
		foreach ( self::normalise( $attrs ) as $key => $value ) {
			if ( 'uuid' === $key || 'qtype' === $key || $value !== $defaults[ $key ] ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	private function write( Actor $actor ): void {
		unset( $actor );
		$content = serialize_blocks( $this->blocks() );
		Services::question_parser()->forget( $this->post_id );
		$result = wp_update_post(
			wp_slash(
				array(
					'ID'           => $this->post_id,
					'post_content' => $content,
				)
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'save' ) );
		}
		clean_post_cache( $this->post_id );
		$this->blocks = null;
		Services::quiz_repo()->forget( $this->unit->id );
	}

	private function blocks(): array {
		if ( null === $this->blocks ) {
			$this->blocks = parse_blocks( (string) get_post_field( 'post_content', $this->post_id, 'raw' ) );
		}
		return $this->blocks;
	}

	private function walk( array $blocks, callable $fn ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( self::BLOCK === ( $block['blockName'] ?? null ) ) {
				$fn( $block );
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$this->walk( $block['innerBlocks'], $fn );
			}
		}
	}

	private function replace( string $uuid, array $attrs ): void {
		$blocks = $this->blocks();
		self::replace_in( $blocks, $uuid, $attrs );
		$this->blocks = $blocks;
	}

	private static function replace_in( array &$blocks, string $uuid, array $attrs ): bool {
		foreach ( $blocks as $i => $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( self::BLOCK === ( $block['blockName'] ?? null ) && QuestionParser::uuid( $block['attrs']['uuid'] ?? null ) === $uuid ) {
				$blocks[ $i ]['attrs'] = self::compact( $attrs );
				return true;
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) && self::replace_in( $blocks[ $i ]['innerBlocks'], $uuid, $attrs ) ) {
				return true;
			}
		}
		return false;
	}

	private function drop( array &$blocks, string $uuid ): bool {
		foreach ( $blocks as $i => $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( self::BLOCK === ( $block['blockName'] ?? null ) && QuestionParser::uuid( $block['attrs']['uuid'] ?? null ) === $uuid ) {
				array_splice( $blocks, $i, 1 );
				return true;
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) && $this->drop( $blocks[ $i ]['innerBlocks'], $uuid ) ) {
				return true;
			}
		}
		return false;
	}

	private function top_index( string $uuid ): int {
		$blocks = $this->blocks();
		foreach ( $blocks as $i => $block ) {
			$found = false;
			$this->walk(
				array( $block ),
				static function ( array $b ) use ( &$found, $uuid ): void {
					if ( QuestionParser::uuid( $b['attrs']['uuid'] ?? null ) === $uuid ) {
						$found = true;
					}
				}
			);
			if ( $found ) {
				return (int) $i;
			}
		}
		return count( $blocks );
	}

	private function top_index_of_position( int $position ): int {
		$order = $this->order();
		if ( isset( $order[ $position ] ) ) {
			return $this->top_index( $order[ $position ] );
		}
		if ( array() !== $order ) {
			return $this->top_index( (string) end( $order ) ) + 1;
		}
		return count( $this->blocks() );
	}

	private static function rich( $value ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		$value = mb_substr( $value, 0, self::TEXT_MAX );
		return trim(
			wp_kses(
				$value,
				array(
					'p'      => array(),
					'ul'     => array(),
					'ol'     => array(),
					'li'     => array(),
					'h3'     => array(),
					'h4'     => array(),
					'strong' => array(),
					'b'      => array(),
					'em'     => array(),
					'i'      => array(),
					'sub'    => array(),
					'sup'    => array(),
					'br'     => array(),
					'code'   => array(),
					'a'      => array(
						'href'   => true,
						'target' => true,
						'rel'    => true,
					),
				)
			)
		);
	}

	private static function label( $value ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		return mb_substr( trim( wp_kses( $value, array() ) ), 0, self::LABEL_MAX );
	}

	private static function answers( $values ): array {
		$out = array();
		foreach ( (array) $values as $value ) {
			if ( is_scalar( $value ) ) {
				$value = mb_substr( trim( wp_strip_all_tags( (string) $value ) ), 0, self::LABEL_MAX );
				if ( '' !== $value && ! in_array( $value, $out, true ) ) {
					$out[] = $value;
				}
			}
		}
		return array_slice( $out, 0, self::LIST_MAX );
	}

	private static function number( $value ): ?array {
		if ( ! is_array( $value ) || ! is_numeric( $value['value'] ?? null ) ) {
			return null;
		}
		return array(
			'value'     => (float) $value['value'],
			'tolerance' => is_numeric( $value['tolerance'] ?? null ) ? abs( (float) $value['tolerance'] ) : 0.0,
		);
	}
}
