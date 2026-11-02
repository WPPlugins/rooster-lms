<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\Unit;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\NoneProvider;
use RoosterLMS\I18n\Providers;

defined( 'ABSPATH' ) || exit;

final class QuizRepository {

	private array $questions = array();

	private array $versions = array();

	public function questions( int $unit_id, bool $active_only = true ): array {
		if ( ! isset( $this->questions[ $unit_id ] ) ) {
			$this->load( $unit_id );
		}
		if ( ! $active_only ) {
			return $this->questions[ $unit_id ];
		}
		return array_values( array_filter( $this->questions[ $unit_id ], static fn( array $q ): bool => 1 === $q['state'] && $q['version_id'] > 0 ) );
	}

	public function load( int $unit_id ): void {
		$rows      = $unit_id > 0 ? Db::rows(

				"SELECT u.pass_percent, u.max_attempts, u.time_limit_sec, u.settings, u.quiz_mode, q.id, q.uuid, q.position, q.qtype, q.version_id, q.state, q.time_limit_sec AS q_time_limit, q.is_required, q.category_id, v.question_id, v.version_no, v.points, v.answer_key, s.display AS s_display, s.exact AS s_exact FROM %i u LEFT JOIN %i q ON q.unit_id = u.id LEFT JOIN %i v ON v.id = q.version_id LEFT JOIN %i s ON s.version_id = q.version_id AND s.lang = '' WHERE u.id = %d ORDER BY q.position, q.id",
				Db::table( 'units' ),
				Db::table( 'questions' ),
				Db::table( 'question_versions' ),
				Db::table( 'question_snapshots' ),
				$unit_id

		) : array();
		$questions = array();
		foreach ( $rows as $row ) {
			if ( null === $row['id'] ) {
				continue;
			}
			$questions[] = $row;
			if ( null !== $row['question_id'] && (int) $row['version_id'] > 0 ) {
				$this->versions[ (int) $row['version_id'] ] = self::version( $row );
				if ( null === $row['s_display'] ) {
					Services::snapshots()->prime_missing( (int) $row['version_id'] );
				} else {
					Services::snapshots()->prime( (int) $row['version_id'], '', (string) $row['s_display'], 1 === (int) $row['s_exact'] );
				}
			}
		}
		$this->prime( $unit_id, $questions );
		Services::quizzes()->prime( $unit_id, array() === $rows ? new QuizSettings() : QuizService::from_row( $rows[0] ) );
	}

	public function prime( int $unit_id, array $rows ): void {
		$list = array();
		foreach ( $rows as $row ) {
			$list[] = array(
				'id'         => (int) $row['id'],
				'uuid'       => (string) $row['uuid'],
				'position'   => (int) $row['position'],
				'type'       => QuestionType::tryFrom( (int) $row['qtype'] ) ?? QuestionType::SINGLE,
				'version_id' => (int) $row['version_id'],
				'state'      => (int) $row['state'],
				'time_limit' => isset( $row['q_time_limit'] ) ? (int) $row['q_time_limit'] : null,
				'required'   => ! empty( $row['is_required'] ),
				'category'   => isset( $row['category_id'] ) ? (int) $row['category_id'] : 0,
				'unit_id'    => $unit_id,
			);
		}
		$this->questions[ $unit_id ] = $list;
	}

	public function prime_version( array $row ): void {
		$this->versions[ (int) $row['id'] ] = self::version( $row );
	}

	public function versions( array $version_ids ): array {
		$version_ids = CourseRepository::ids( $version_ids );
		$miss        = array_values( array_diff( $version_ids, array_keys( $this->versions ) ) );
		if ( array() !== $miss ) {
			$rows = Db::rows(

					'SELECT id, question_id, version_no, points, answer_key FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'question_versions' ) ), $miss )

			);
			foreach ( $rows as $row ) {
				$this->versions[ (int) $row['id'] ] = self::version( $row );
			}
		}
		$out = array();
		foreach ( $version_ids as $id ) {
			if ( isset( $this->versions[ $id ] ) ) {
				$out[ $id ] = $this->versions[ $id ];
			}
		}
		return $out;
	}

	public function view( int $unit_id, string $lang, string $seed, array $question_ids = array(), array $pinned = array(), bool $with_feedback = false ): QuizView {
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		if ( null === $unit ) {
			return new QuizView( $unit_id, array(), 0.0 );
		}
		$pinned = array_filter( array_map( 'intval', $pinned ), static fn( int $v ): bool => $v > 0 );
		$list   = $this->listed( $unit_id, $question_ids, $pinned );
		$shown  = $this->resolve( $unit, $list, $pinned, $lang );
		if ( count( $shown ) < count( $list ) ) {
			return $this->legacy_view( $unit, $list, $lang, $seed, $pinned );
		}
		$settings = Services::quizzes()->settings( $unit_id );
		$secret   = self::shuffle_seed( $seed );
		$versions = $this->versions( array_map( static fn( array $q ): int => $pinned[ $q['id'] ] ?? $q['version_id'], $list ) );
		$views    = array();
		$max      = 0.0;
		foreach ( $list as $q ) {
			$d       = $shown[ $q['id'] ];
			$type    = $d->type;
			$options = array();
			$targets = array();
			foreach ( $d->options as $option ) {
				$label = $d->exact ? wp_kses_post( (string) $option['label'] ) : esc_html( (string) $option['label'] );
				$view  = new OptionView( (string) $option['uuid'], $label, (int) ( $option['image'] ?? 0 ), $with_feedback && isset( $option['feedback'] ) ? wp_kses_post( (string) $option['feedback'] ) : '' );
				if ( 1 === (int) $option['side'] ) {
					$targets[] = $view;
				} else {
					$options[] = $view;
				}
			}
			if ( QuestionType::ORDER === $type || ( $settings->shuffle_options && ( $type->uses_options() || QuestionType::MATCH === $type ) ) ) {
				$options = Seeded::shuffle( $options, $secret . '|' . $q['uuid'] );
			}
			if ( QuestionType::MATCH === $type || QuestionType::LABEL === $type ) {
				$targets = Seeded::shuffle( $targets, $secret . '|t|' . $q['uuid'] );
			}
			if ( QuestionType::HOTSPOT === $type ) {
				$options = Seeded::shuffle( $options, $secret . '|' . $q['uuid'] );
			}
			$vid     = $pinned[ $q['id'] ] ?? $q['version_id'];
			$points  = (float) ( $versions[ $vid ]['points'] ?? $d->points );
			$points  = QuestionType::H5P === $type && ! $settings->h5p_counts ? 0.0 : $points;
			$max    += $points;
			$views[] = new QuestionView( $q['id'], $q['uuid'], $type, $points, wp_kses_post( $d->text ), $options, $targets, count( QuestionParser::markers( $d->text ) ), QuestionType::GAPS === $type ? array_values( $d->gaps ) : array(), self::view_meta( $d, $versions[ $vid ]['key'] ?? null, $settings->require_all || ! empty( $q['required'] ), (int) $vid ) );
		}
		if ( $settings->shuffle_questions ) {
			$views = self::shuffle_groups( $views, $secret );
		}
		return new QuizView( $unit_id, $views, round( $max, 2 ), $settings->mode->slug(), $settings->mode->decides_result() ? $settings->pass_percent : null );
	}

	public function displays( int $unit_id, array $pinned, string $lang ): array {
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		if ( null === $unit ) {
			return array();
		}
		$pinned = array_filter( array_map( 'intval', $pinned ), static fn( int $v ): bool => $v > 0 );
		return $this->resolve( $unit, $this->listed( $unit_id, array(), $pinned ), $pinned, $lang );
	}

	private function listed( int $unit_id, array $question_ids, array $pinned ): array {
		if ( array() === $question_ids && array() !== $pinned ) {
			$question_ids = array_keys( $pinned );
		}
		if ( array() === $question_ids ) {
			return $this->questions( $unit_id );
		}
		$want = array_flip( CourseRepository::ids( $question_ids ) );
		$list = array_values( array_filter( $this->questions( $unit_id, false ), static fn( array $q ): bool => isset( $want[ $q['id'] ] ) ) );
		if ( count( $list ) < count( $want ) ) {
			$list = array_merge( $list, $this->drawn( $unit_id, array_keys( array_diff_key( $want, array_flip( array_column( $list, 'id' ) ) ) ) ) );
		}
		if ( array() !== $pinned ) {
			$order = array_flip( array_map( 'intval', array_keys( $pinned ) ) );
			usort(
				$list,
				static function ( array $a, array $b ) use ( $order ): int {
					return array( $order[ $a['id'] ] ?? PHP_INT_MAX, $a['position'], $a['id'] ) <=> array( $order[ $b['id'] ] ?? PHP_INT_MAX, $b['position'], $b['id'] );
				}
			);
		}
		return $list;
	}

	private function drawn( int $unit_id, array $question_ids ): array {
		$question_ids = CourseRepository::ids( $question_ids );
		if ( array() === $question_ids ) {
			return array();
		}
		$units = array_map( 'intval', Db::col( 'SELECT DISTINCT unit_id FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $question_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'questions' ) ), $question_ids ) ) );
		$want  = array_flip( $question_ids );
		$out   = array();
		foreach ( $units as $bank ) {
			if ( $bank === $unit_id ) {
				continue;
			}
			foreach ( $this->questions( $bank, false ) as $q ) {
				if ( isset( $want[ $q['id'] ] ) ) {
					$out[] = $q;
				}
			}
		}
		return $out;
	}

	private function resolve( Unit $unit, array $questions, array $pinned, string $lang ): array {
		$list = $questions;
		$vid  = static fn( array $q ): int => $pinned[ $q['id'] ] ?? $q['version_id'];
		$home = Services::snapshots()->home( array_map( $vid, $list ) );
		$out  = array();
		foreach ( $list as $q ) {
			if ( isset( $home[ $vid( $q ) ] ) ) {
				$out[ $q['id'] ] = $home[ $vid( $q ) ];
			}
		}
		if ( array() === $out || Providers::current() instanceof NoneProvider ) {
			return $out;
		}
		$unit_of = static fn( array $q ): int => (int) ( $q['unit_id'] ?? $unit->id );
		$ids     = array_values( array_unique( array_merge( array( $unit->id ), array_map( $unit_of, $list ) ) ) );
		$units   = count( $ids ) > 1 ? Services::unit_repo()->get_many( $ids ) : array( $unit->id => $unit );
		$posts   = Services::posts()->for_objects( ObjectType::UNIT, $ids, $lang );
		$homes   = array();
		$langs   = array();
		foreach ( $ids as $id ) {
			$homes[ $id ] = (int) ( isset( $units[ $id ] ) ? $units[ $id ]->home_post_id : 0 );
			$langs[ $id ] = (int) ( $posts[ $id ] ?? $homes[ $id ] );
		}
		$lang_post = $langs[ $unit->id ];
		$home_post = $homes[ $unit->id ];
		if ( $lang_post <= 0 || $lang_post === $home_post ) {
			return $out;
		}
		$live   = array();
		$frozen = array();
		foreach ( $list as $q ) {
			if ( ! isset( $out[ $q['id'] ] ) ) {
				continue;
			}
			if ( 1 === $q['state'] && $vid( $q ) === $q['version_id'] ) {
				$live[ $unit_of( $q ) ][] = $q;
			} else {
				$frozen[ $q['id'] ] = $vid( $q );
			}
		}
		foreach ( $live as $owner => $questions ) {
			$post = $langs[ $owner ] ?? 0;
			if ( $post <= 0 || ( $homes[ $owner ] ?? 0 ) === $post ) {
				continue;
			}
			$texts = Services::question_parser()->texts( $post );
			foreach ( $questions as $q ) {
				if ( isset( $texts[ $q['uuid'] ] ) ) {
					$out[ $q['id'] ] = $out[ $q['id'] ]->with_texts( QuestionDisplay::texts_of_post( $texts[ $q['uuid'] ] ) );
				}
			}
		}
		if ( array() !== $frozen ) {
			$code  = Services::unit_repo()->langs_for_posts( array( $lang_post ) )[ $lang_post ] ?? $lang;
			$texts = Services::snapshots()->translated( array_values( $frozen ), $code );
			foreach ( $frozen as $question_id => $version_id ) {
				if ( isset( $texts[ $version_id ] ) ) {
					$out[ $question_id ] = $out[ $question_id ]->with_texts( $texts[ $version_id ] );
				}
			}
		}
		return $out;
	}

	private function legacy_view( Unit $unit, array $questions, string $lang, string $seed, array $pinned ): QuizView {
		$list     = $questions;
		$unit_id  = $unit->id;
		$settings = Services::quizzes()->settings( $unit_id );
		$home     = (int) $unit->home_post_id;
		$lang_post = Providers::current() instanceof NoneProvider ? $home : ( Services::posts()->for_objects( ObjectType::UNIT, array( $unit_id ), $lang )[ $unit_id ] ?? $home );
		$parser    = Services::question_parser();
		$home_txt  = $home > 0 ? $parser->texts( $home ) : array();
		$lang_txt  = $lang_post > 0 && $lang_post !== $home ? $parser->texts( $lang_post ) : $home_txt;
		$vid       = static fn( array $q ): int => $pinned[ $q['id'] ] ?? $q['version_id'];
		$versions  = $this->versions( array_map( $vid, $list ) );
		$secret    = self::shuffle_seed( $seed );
		$built = array();
		$need  = array();
		foreach ( $list as $q ) {
			$h       = $home_txt[ $q['uuid'] ] ?? null;
			$l       = $lang_txt[ $q['uuid'] ] ?? $h;
			$key     = $versions[ $vid( $q ) ]['key'] ?? null;
			$type    = isset( $pinned[ $q['id'] ] ) && $key instanceof QuestionKey ? $key->type : $q['type'];
			$options = array();
			$targets = array();
			if ( null !== $h ) {
				foreach ( $h['options'] as $uuid => $label ) {
					$options[ (string) $uuid ] = wp_kses_post( (string) ( $l['options'][ $uuid ] ?? $label ) );
				}
				foreach ( $h['targets'] as $uuid => $label ) {
					$targets[ (string) $uuid ] = wp_kses_post( (string) ( $l['targets'][ $uuid ] ?? $label ) );
				}
			}
			$want_o = array();
			$want_t = array();
			if ( isset( $pinned[ $q['id'] ] ) && $key instanceof QuestionKey ) {
				list( $want_o, $want_t ) = self::key_options( $key );
			}
			if ( null === $h || array() !== array_diff( $want_o, array_keys( $options ) ) || array() !== array_diff( $want_t, array_keys( $targets ) ) ) {
				$need[] = $q['id'];
			}
			$built[ $q['id'] ] = array(
				'h'       => $h,
				'l'       => $l,
				'key'     => $key,
				'type'    => $type,
				'options' => $options,
				'targets' => $targets,
				'want_o'  => $want_o,
				'want_t'  => $want_t,
			);
		}
		$stored = $this->stored_options( $need );
		$views  = array();
		$max    = 0.0;
		foreach ( $list as $q ) {
			$b       = $built[ $q['id'] ];
			$options = $b['options'];
			$targets = $b['targets'];
			foreach ( $stored[ $q['id'] ] ?? array() as $option ) {
				$target = 1 === $option['side'];
				if ( null !== $b['h'] && ! in_array( $option['uuid'], $target ? $b['want_t'] : $b['want_o'], true ) ) {
					continue;
				}
				if ( $target && ! isset( $targets[ $option['uuid'] ] ) ) {
					$targets[ $option['uuid'] ] = esc_html( $option['label'] );
				} elseif ( ! $target && ! isset( $options[ $option['uuid'] ] ) ) {
					$options[ $option['uuid'] ] = esc_html( $option['label'] );
				}
			}
			$type = $b['type'];
			if ( ( QuestionType::ORDER === $type || QuestionType::MATCH === $type ) && array() !== $b['want_o'] ) {
				$options = array_intersect_key( $options, array_flip( $b['want_o'] ) );
			}
			$options = array_map( static fn( string $uuid, string $label ): OptionView => new OptionView( $uuid, $label ), array_map( 'strval', array_keys( $options ) ), array_values( $options ) );
			$targets = array_map( static fn( string $uuid, string $label ): OptionView => new OptionView( $uuid, $label ), array_map( 'strval', array_keys( $targets ) ), array_values( $targets ) );
			if ( QuestionType::ORDER === $type || ( $settings->shuffle_options && ( $type->uses_options() || QuestionType::MATCH === $type ) ) ) {
				$options = Seeded::shuffle( $options, $secret . '|' . $q['uuid'] );
			}
			if ( QuestionType::MATCH === $type || QuestionType::LABEL === $type ) {
				$targets = Seeded::shuffle( $targets, $secret . '|t|' . $q['uuid'] );
			}
			if ( QuestionType::HOTSPOT === $type ) {
				$options = Seeded::shuffle( $options, $secret . '|' . $q['uuid'] );
			}
			$h      = $b['h'];
			$l      = $b['l'];
			$text   = '' !== (string) ( $l['text'] ?? '' ) ? (string) $l['text'] : (string) ( $h['text'] ?? '' );
			$points = (float) ( $versions[ $vid( $q ) ]['points'] ?? 0.0 );
			$max   += $points;
			$key    = $b['key'];
			$gaps    = QuestionType::GAPS === $type && $key instanceof QuestionKey ? array_map( static fn( array $gap ): string => (string) $gap['uuid'], $key->gaps ) : array();
			$views[] = new QuestionView( $q['id'], $q['uuid'], $type, $points, wp_kses_post( $text ), $options, $targets, count( QuestionParser::markers( $text ) ), $gaps );
		}
		if ( $settings->shuffle_questions ) {
			$views = Seeded::shuffle( $views, $secret );
		}
		return new QuizView( $unit_id, $views, round( $max, 2 ), $settings->mode->slug(), $settings->mode->decides_result() ? $settings->pass_percent : null );
	}

	public static function shuffle_groups( array $views, string $secret ): array {
		$groups = array();
		$last   = null;
		foreach ( $views as $view ) {
			$id = is_array( $view->meta['stimulus'] ?? null ) ? (string) ( $view->meta['stimulus']['id'] ?? '' ) : '';
			if ( '' !== $id && $id === $last ) {
				$groups[ count( $groups ) - 1 ][] = $view;
			} else {
				$groups[] = array( $view );
			}
			$last = '' !== $id ? $id : null;
		}
		$out = array();
		foreach ( Seeded::shuffle( $groups, $secret ) as $group ) {
			foreach ( $group as $view ) {
				$out[] = $view;
			}
		}
		return $out;
	}

	private static function view_meta( QuestionDisplay $d, ?QuestionKey $key, bool $required = false, int $version = 0 ): array {
		$meta = array();
		if ( $required || ! empty( $d->meta['required'] ) ) {
			$meta['required'] = true;
		}
		if ( isset( $d->meta['hint'] ) && '' !== trim( (string) $d->meta['hint'] ) ) {
			$meta['hint'] = wp_kses_post( (string) $d->meta['hint'] );
		}
		if ( isset( $d->meta['image'] ) && (int) $d->meta['image'] > 0 ) {
			$meta['image'] = (int) $d->meta['image'];
		}
		if ( in_array( $d->meta['interactive'] ?? '', array( 'on', 'off' ), true ) ) {
			$meta['interactive'] = (string) $d->meta['interactive'];
		}
		if ( isset( $d->meta['media'] ) && (int) $d->meta['media'] > 0 ) {
			$meta['media'] = (int) $d->meta['media'];
		}
		if ( ! empty( $d->meta['numeric'] ) ) {
			$meta['numeric'] = true;
			if ( isset( $d->meta['unit'] ) && '' !== (string) $d->meta['unit'] ) {
				$meta['unit'] = esc_html( (string) $d->meta['unit'] );
			}
			if ( is_array( $d->meta['slider'] ?? null ) ) {
				$meta['slider'] = $d->meta['slider'];
			}
		}
		if ( is_array( $d->meta['stimulus'] ?? null ) ) {
			$meta['stimulus'] = array(
				'id'    => (string) ( $d->meta['stimulus']['id'] ?? '' ),
				'text'  => wp_kses_post( (string) ( $d->meta['stimulus']['text'] ?? '' ) ),
				'media' => (int) ( $d->meta['stimulus']['media'] ?? 0 ),
			);
		}
		if ( QuestionType::GAPS === $d->type && is_array( $d->meta['choices'] ?? null ) && count( $d->meta['choices'] ) >= 2 ) {
			$meta['choices'] = array_values( array_map( 'strval', $d->meta['choices'] ) );
			if ( is_array( $d->meta['gap_inputs'] ?? null ) && array() !== $d->meta['gap_inputs'] ) {
				$meta['gap_inputs'] = array_values( array_map( 'strval', $d->meta['gap_inputs'] ) );
			}
			if ( null !== $key && self::gap_reuse( $key ) ) {
				$meta['gap_reuse'] = true;
			}
		}
		if ( QuestionType::MATCH === $d->type && ! empty( $d->meta['many'] ) ) {
			$meta['many'] = true;
		}
		if ( QuestionType::H5P === $d->type && is_array( $d->meta['h5p'] ?? null ) ) {
			$meta['h5p'] = $d->meta['h5p'] + ( $version > 0 ? array( 'version' => $version ) : array() );
		}
		if ( $d->type->is_zoned() && isset( $d->meta['stage'] ) && (int) $d->meta['stage'] > 0 ) {
			$meta['stage'] = (int) $d->meta['stage'];
		}
		if ( QuestionType::HOTSPOT === $d->type && ! empty( $d->meta['multi'] ) ) {
			$meta['multi'] = true;
		}
		if ( QuestionType::LABEL === $d->type && is_array( $d->meta['zones'] ?? null ) ) {
			$meta['zones'] = $d->meta['zones'];
		}
		if ( QuestionType::MARK === $d->type && is_array( $d->meta['words'] ?? null ) ) {
			$meta['words'] = array_values( array_map( 'strval', $d->meta['words'] ) );
		}
		if ( QuestionType::RATING === $d->type ) {
			$scale = QuestionKey::scale(
				$key?->scale ?? array(
					'min' => $d->meta['min'] ?? 1,
					'max' => $d->meta['max'] ?? 5,
					'nps' => ! empty( $d->meta['nps'] ),
				)
			);
			$meta  = array_merge(
				$meta,
				$scale,
				array(
					'low'  => esc_html( (string) ( $d->meta['low'] ?? '' ) ),
					'high' => esc_html( (string) ( $d->meta['high'] ?? '' ) ),
					'self' => ! empty( $d->meta['self'] ),
				)
			);
		}
		return $meta;
	}

	private static function gap_reuse( QuestionKey $key ): bool {
		$seen = array();
		foreach ( $key->gaps as $gap ) {
			if ( null !== $gap['number'] || array() === $gap['answers'] ) {
				continue;
			}
			$word = Normaliser::fold( trim( (string) $gap['answers'][0] ), true, true );
			if ( isset( $seen[ $word ] ) ) {
				return true;
			}
			$seen[ $word ] = true;
		}
		return false;
	}

	public static function shuffle_seed( string $seed ): string {
		return hash_hmac( 'sha256', 'rooster-lms-shuffle|' . $seed, wp_salt( 'nonce' ) );
	}

	private static function key_options( QuestionKey $key ): array {
		return match ( $key->type ) {
			QuestionType::ORDER => array( array_values( $key->order ), array() ),
			QuestionType::MATCH => array( array_map( 'strval', array_keys( $key->pairs ) ), array_values( array_unique( array_map( 'strval', $key->pairs ) ) ) ),
			QuestionType::SINGLE, QuestionType::TRUE_FALSE, QuestionType::MULTIPLE => array( array_values( $key->correct ), array() ),
			QuestionType::HOTSPOT => array( array_map( static fn( array $zone ): string => $zone['uuid'], Zones::list( $key->zones ) ), array() ),
			QuestionType::LABEL => array( array_map( 'strval', array_keys( $key->pairs ) ), array_values( array_unique( array_map( 'strval', $key->pairs ) ) ) ),
			default => array( array(), array() ),
		};
	}

	public function forget( ?int $unit_id = null ): void {
		if ( null === $unit_id ) {
			$this->questions = array();
			$this->versions  = array();
			return;
		}
		unset( $this->questions[ $unit_id ] );
	}

	public static function version( array $row ): array {
		return array(
			'question_id' => (int) $row['question_id'],
			'version_no'  => (int) $row['version_no'],
			'points'      => (float) $row['points'],
			'key'         => QuestionKey::from_json( (string) $row['answer_key'] ),
		);
	}

	private function stored_options( array $question_ids ): array {
		$question_ids = CourseRepository::ids( $question_ids );
		if ( array() === $question_ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT question_id, uuid, label, side FROM %i WHERE question_id IN (' . implode( ',', array_fill( 0, count( $question_ids ), '%d' ) ) . ') ORDER BY question_id, position, id', array_merge( array( Db::table( 'question_options' ) ), $question_ids ) ) as $row ) {
			$out[ (int) $row['question_id'] ][] = array(
				'uuid'  => (string) $row['uuid'],
				'label' => (string) $row['label'],
				'side'  => (int) $row['side'],
			);
		}
		return $out;
	}
}
