<?php

namespace RoosterLMS\Admin\Questions;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\MA\BanksPage;
use RoosterLMS\Admin\Tables\QuizzesTable;
use RoosterLMS\Assessment\QuestionParser;
use RoosterLMS\Assessment\QuestionState;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\CourseBuilder\EditorPreference;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class QuestionRows {

	private static array $delivery = array();

	public const EXCERPT = 120;

	public static function url( int $unit_id ): string {
		return AdminModule::page_url(
			BanksPage::SLUG,
			array(
				'tab'  => QuestionsPage::TAB,
				'quiz' => $unit_id,
			)
		);
	}

	public static function columns( bool $bank ): array {
		$columns = array(
			array(
				'key'    => 'title',
				'label'  => __( 'Question', 'rooster-lms' ),
				'sticky' => true,
				'sort'   => 'text',
			),
			array(
				'key'   => 'position',
				'label' => _x( '#', 'position of a question in its quiz', 'rooster-lms' ),
				'class' => 'is-number',
				'sort'  => 'number',
			),
			array(
				'key'      => 'type',
				'label'    => __( 'Type', 'rooster-lms' ),
				'search'   => true,
				'hideable' => true,
				'sort'     => 'text',
			),
			array(
				'key'      => 'points',
				'label'    => __( 'Points', 'rooster-lms' ),
				'class'    => 'is-number',
				'hideable' => true,
				'sort'     => 'number',
			),
			array(
				'key'      => 'options',
				'label'    => __( 'Answers', 'rooster-lms' ),
				'hideable' => true,
				'sort'     => 'number',
			),
			array(
				'key'      => 'difficulty',
				'label'    => __( 'Difficulty', 'rooster-lms' ),
				'hideable' => true,
				'sort'     => 'number',
			),
			array(
				'key'      => 'skill',
				'label'    => __( 'Skill', 'rooster-lms' ),
				'search'   => true,
				'hideable' => true,
				'sort'     => 'text',
			),
			array(
				'key'      => 'time',
				'label'    => __( 'Time', 'rooster-lms' ),
				'class'    => 'is-number',
				'hideable' => true,
				'sort'     => 'number',
			),
		);
		if ( $bank ) {
			$columns[] = array(
				'key'      => 'used',
				'label'    => __( 'Used by', 'rooster-lms' ),
				'search'   => true,
				'hideable' => true,
			);
		}
		$columns[] = array(
			'key'      => 'version',
			'label'    => __( 'Version', 'rooster-lms' ),
			'hideable' => true,
			'sort'     => 'date',
		);
		return $columns;
	}

	public static function mirrored( int $unit_id ): array {
		$out = array();
		foreach ( Db::rows( "SELECT q.uuid, q.id, q.state, q.qtype, q.eff_skill_id, q.calib_epoch, q.expected_time_sec, c.skill_id AS cat_skill, k.default_time_sec, k.name AS skill_name, v.version_no, v.created_at, s.updated_at, s.word_count, EXISTS (SELECT 1 FROM %i aa WHERE aa.question_id = q.id) AS answered FROM %i q LEFT JOIN %i v ON v.id = q.version_id LEFT JOIN %i s ON s.version_id = q.version_id AND s.lang = '' LEFT JOIN %i c ON c.id = q.category_id LEFT JOIN %i k ON k.id = q.eff_skill_id WHERE q.unit_id = %d", Db::table( 'attempt_answers' ), Db::table( 'questions' ), Db::table( 'question_versions' ), Db::table( 'question_snapshots' ), Db::table( 'question_categories' ), Db::table( 'skills' ), $unit_id ) as $row ) {
			$out[ (string) $row['uuid'] ] = array(
				'id'         => (int) $row['id'],
				'state'      => (int) $row['state'],
				'version_no' => (int) ( $row['version_no'] ?? 0 ),
				'version_at' => (string) ( $row['created_at'] ?? '' ),
				'updated_at' => (string) ( $row['updated_at'] ?? '' ),
				'answered'   => 1 === (int) ( $row['answered'] ?? 0 ),
				'unit'       => $unit_id,
				'qtype'      => (int) $row['qtype'],
				'eff_skill'  => (int) $row['eff_skill_id'],
				'cat_skill'  => (int) ( $row['cat_skill'] ?? 0 ),
				'epoch'      => (int) $row['calib_epoch'],
				'words'      => (int) ( $row['word_count'] ?? 0 ),
				'skill_time' => null === ( $row['default_time_sec'] ?? null ) ? null : (int) $row['default_time_sec'],
				'expected'   => null === ( $row['expected_time_sec'] ?? null ) ? null : (int) $row['expected_time_sec'],
				'skill_name' => (string) ( $row['skill_name'] ?? '' ),
			);
		}
		return $out;
	}

	public static function skills( ?array $ids = null ): array {
		$ids = null === $ids ? null : array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$sql = SqlPart::of(
			"SELECT s.id, s.uuid, s.name, s.default_time_sec, (SELECT GROUP_CONCAT(a.name ORDER BY p.depth DESC SEPARATOR ' › ') FROM %i p JOIN %i a ON a.id = p.ancestor_id WHERE p.descendant_id = s.id AND p.depth > 0) AS path, (SELECT GROUP_CONCAT(c.id ORDER BY c.id) FROM %i c WHERE c.skill_id = s.id) AS cats FROM %i s WHERE s.state = 1",
			Db::table( 'skill_paths' ),
			Db::table( 'skills' ),
			Db::table( 'question_categories' ),
			Db::table( 'skills' )
		);
		if ( null !== $ids ) {
			$sql = $sql->add( SqlPart::of( ' AND s.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', ...$ids ) );
		}
		$out = array();
		foreach ( Db::rows( $sql ) as $row ) {
			$out[ (int) $row['id'] ] = array(
				'id'   => (int) $row['id'],
				'uuid' => (string) $row['uuid'],
				'name' => (string) $row['name'],
				'path' => (string) ( $row['path'] ?? '' ),
				'time' => null === $row['default_time_sec'] ? null : (int) $row['default_time_sec'],
				'cats' => array_values( array_filter( array_map( 'intval', explode( ',', (string) ( $row['cats'] ?? '' ) ) ) ) ),
			);
		}
		uasort(
			$out,
			static fn( array $a, array $b ): int => strnatcasecmp( ( '' !== $a['path'] ? $a['path'] . ' › ' : '' ) . $a['name'], ( '' !== $b['path'] ? $b['path'] . ' › ' : '' ) . $b['name'] )
		);
		return $out;
	}

	public static function draws( QuestionStore $store ): array {
		if ( $store->is_bank() || true !== \RoosterLMS\Core\Settings::get( 'question_draws_in_use' ) ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( Db::rows( 'SELECT q.settings AS quiz_settings, d.id, d.bank_unit_id, d.category_id, d.count, d.difficulty_min, d.difficulty_max, d.skill_id, d.kind, u.unit_type, u.quiz_mode, u.state, p.post_title FROM %i q LEFT JOIN %i d ON d.quiz_unit_id = q.id LEFT JOIN %i u ON u.id = d.bank_unit_id LEFT JOIN %i p ON p.ID = u.home_post_id WHERE q.id = %d ORDER BY d.position, d.id', Db::table( 'units' ), Db::table( 'question_draws' ), Db::table( 'units' ), $wpdb->posts, $store->unit->id ) as $row ) {
			if ( ! isset( self::$delivery[ $store->unit->id ] ) ) {
				$settings                           = json_decode( (string) ( $row['quiz_settings'] ?? '' ), true );
				$policy                             = is_array( $settings ) && is_array( $settings['policy'] ?? null ) ? $settings['policy'] : array();
				self::$delivery[ $store->unit->id ] = ( \RoosterLMS\Assessment\PolicyValues::from_array( $policy )->delivery ?? \RoosterLMS\Assessment\Delivery::ALL )->slug();
			}
			if ( null === $row['id'] ) {
				continue;
			}
			$title = html_entity_decode( wp_strip_all_tags( (string) ( $row['post_title'] ?? '' ) ), ENT_QUOTES, 'UTF-8' );
			$out[] = array(
				'id'             => (int) $row['id'],
				'bank'           => (int) $row['bank_unit_id'],
				'title'          => '' !== trim( $title ) ? $title : __( '(no title)', 'rooster-lms' ),
				'category'       => (int) ( $row['category_id'] ?? 0 ),
				'count'          => (int) $row['count'],
				'difficulty_min' => (int) $row['difficulty_min'],
				'difficulty_max' => (int) $row['difficulty_max'],
				'skill_id'       => null === $row['skill_id'] ? null : (int) $row['skill_id'],
				'kind'           => (int) $row['kind'],
				'available'      => UnitType::QUIZ->value === (int) $row['unit_type'] && QuizMode::BANK->value === (int) $row['quiz_mode'] && \RoosterLMS\Content\ObjectState::ACTIVE->value === (int) $row['state'],
			);
		}
		return $out;
	}

	public static function delivery( QuestionStore $store ): string {
		return self::$delivery[ $store->unit->id ] ?? '';
	}

	public static function drawers( QuestionStore $store ): array {
		if ( ! $store->is_bank() ) {
			return array();
		}
		global $wpdb;
		$by     = array();
		$posts  = array();
		$places = array();
		$sql = SqlPart::of( 'SELECT d.quiz_unit_id, COALESCE(d.category_id, 0) AS cat, u.home_post_id' )->add( self::place_columns() )->add( SqlPart::of( ' FROM %i d JOIN %i u ON u.id = d.quiz_unit_id', Db::table( 'question_draws' ), Db::table( 'units' ) ) )->add( self::place_joins( 'd', 'quiz_unit_id' ) )->add( SqlPart::of( ' WHERE d.bank_unit_id = %d ORDER BY d.quiz_unit_id, pi.course_id, ps.position, pi.position, pi.id', $store->unit->id ) );
		foreach ( Db::rows( $sql ) as $row ) {
			$unit = (int) $row['quiz_unit_id'];
			$cat  = (int) $row['cat'];
			if ( ! in_array( $unit, $by[ $cat ] ?? array(), true ) ) {
				$by[ $cat ][] = $unit;
			}
			$posts[ $unit ] = (int) $row['home_post_id'];
			$place          = self::place_of( $row );
			if ( null !== $place && ! isset( $places[ $unit ][ $place['item'] ] ) ) {
				$places[ $unit ][ $place['item'] ] = $place;
			}
		}
		if ( array() === $posts ) {
			return array();
		}
		_prime_post_caches( array_values( array_filter( $posts ) ), false, false );
		$out = array();
		foreach ( $by as $cat => $list ) {
			foreach ( $list as $unit ) {
				$title         = $posts[ $unit ] > 0 ? html_entity_decode( (string) get_the_title( $posts[ $unit ] ), ENT_QUOTES, 'UTF-8' ) : '';
				$out[ $cat ][] = array(
					'unit'   => $unit,
					'title'  => '' !== trim( $title ) ? $title : __( '(no title)', 'rooster-lms' ),
					'url'    => self::url( $unit ),
					'places' => array_values( $places[ $unit ] ?? array() ),
				);
			}
		}
		return $out;
	}

	public static function used_by( array $drawers, int $category ): array {
		$out  = array();
		$seen = array();
		foreach ( array_merge( $drawers[0] ?? array(), $category > 0 ? ( $drawers[ $category ] ?? array() ) : array() ) as $quiz ) {
			if ( ! isset( $seen[ $quiz['unit'] ] ) ) {
				$seen[ $quiz['unit'] ] = true;
				$out[]                 = $quiz;
			}
		}
		return $out;
	}

	public static function targets( int $except ): array {
		global $wpdb;
		$rows = Db::rows(
			SqlPart::of(
				'SELECT u.id, u.quiz_mode, u.home_post_id FROM %i u JOIN %i p ON p.ID = u.home_post_id WHERE u.unit_type = %d AND p.post_type = %s AND p.post_status IN (%s, %s, %s, %s) AND u.id <> %d',
				Db::table( 'units' ),
				$wpdb->posts,
				UnitType::QUIZ->value,
				PostTypes::QUIZ,
				'publish',
				'draft',
				'pending',
				'private',
				$except
			)->add( QuizzesTable::scope_sql( get_current_user_id() ) )->add( ' ORDER BY u.id DESC LIMIT 500' )
		);
		if ( array() === $rows ) {
			return array();
		}
		$titles = Services::posts()->titles( ObjectType::UNIT, array_map( static fn( array $r ): int => (int) $r['id'], $rows ), Names::display_language() );
		$out    = array();
		foreach ( $rows as $row ) {
			$mode  = QuizMode::tryFrom( (int) $row['quiz_mode'] ) ?? QuizMode::GRADED;
			$out[] = array(
				'unit'  => (int) $row['id'],
				'title' => (string) ( $titles[ (int) $row['id'] ]['title'] ?? '#' . (int) $row['id'] ),
				'mode'  => $mode->slug(),
				'bank'  => QuizMode::BANK === $mode,
				'url'   => self::url( (int) $row['id'] ),
			);
		}
		usort(
			$out,
			static function ( array $a, array $b ): int {
				$banks = $b['bank'] <=> $a['bank'];
				return 0 !== $banks ? $banks : strnatcasecmp( $a['title'], $b['title'] );
			}
		);
		return $out;
	}

	public static function payload( array $attrs, int $position, array $mirrored, array $drawers ): array {
		$attrs = QuestionStore::normalise( $attrs );
		$row   = $mirrored[ $attrs['uuid'] ] ?? null;
		$type  = QuestionType::from_slug( (string) $attrs['qtype'] ) ?? QuestionType::SINGLE;
		$state = QuestionState::tryFrom( null === $row ? QuestionState::ACTIVE->value : (int) $row['state'] ) ?? QuestionState::ACTIVE;
		return array(
			'id'              => null === $row ? 0 : (int) $row['id'],
			'position'        => $position,
			'type'            => $type->slug(),
			'excerpt'         => self::excerpt( (string) $attrs['text'] ),
			'version'         => array(
				'no' => null === $row ? 0 : (int) $row['version_no'],
				'at' => null === $row || '' === $row['version_at'] ? '' : Format::date( $row['version_at'] ),
			),
			'updated'         => null === $row || '' === $row['updated_at'] ? '' : Format::date( $row['updated_at'] ),
			'used_by'         => self::used_by( $drawers, (int) $attrs['category'] ),
			'answered'        => null !== $row && ! empty( $row['answered'] ),
			'regrade'         => null !== $row && ! empty( $row['answered'] ) ? \RoosterLMS\Assessment\QuizVersions::regrade_url( (int) ( $row['unit'] ?? 0 ), (int) $row['id'] ) : '',
			'eff_skill'       => null === $row ? 0 : (int) $row['eff_skill'],
			'inherited_skill' => null === $row ? 0 : (int) $row['cat_skill'],
			'state'           => $state->slug(),
			'epoch'           => null === $row ? 1 : (int) $row['epoch'],
			'derived_time'    => \RoosterLMS\Assessment\ExpectedTime::of(
				array(
					'id'                => null === $row ? 0 : (int) $row['id'],
					'qtype'             => $type,
					'expected_time_sec' => null,
					'skill_time_sec'    => null === $row ? null : $row['skill_time'],
					'words'             => array( '' => null === $row ? 0 : (int) $row['words'] ),
				),
				''
			),
			'rev'             => QuestionStore::rev( $attrs ),
		) + $attrs;
	}

	public static function rows( QuestionStore $store, array $questions, array $categories, array $mirrored, array $drawers ): array {
		$heads    = array();
		$rows     = array();
		$position = 0;
		foreach ( $questions as $uuid => $attrs ) {
			++$position;
			$cat = (int) ( $attrs['category'] ?? 0 );
			if ( $cat > 0 && ! isset( $categories[ $cat ] ) ) {
				$cat = 0;
			}
			$heads[ $cat ] = ( $heads[ $cat ] ?? 0 ) + 1;
			$rows[]        = self::question_row( $store, $attrs, $position, $mirrored, $drawers );
		}
		$out = array();
		foreach ( $categories as $id => $category ) {
			if ( isset( $heads[ $id ] ) ) {
				$out[] = self::head_row( (int) $id, (string) $category['name'], 3 === (int) $category['state'] );
			}
		}
		if ( isset( $heads[0] ) ) {
			$out[] = self::head_row( 0, __( 'No category', 'rooster-lms' ), false );
		}
		return array_merge( $out, $rows );
	}

	public static function head_row( int $id, string $name, bool $archived ): array {
		return array(
			'id'         => 'c' . $id,
			'kind'       => 'qcat',
			'title'      => $archived ? sprintf(
				/* translators: %s: category name. */
				__( '%s (archived)', 'rooster-lms' ),
				$name
			) : ( '' !== $name ? $name : __( '(no name)', 'rooster-lms' ) ),
			'open'       => true,
			'selectable' => false,
			'edit'       => false,
			'search'     => '',
			'class'      => 0 === $id ? 'is-uncategorised' : '',
			'data'       => array( 'category' => (string) $id ),
		);
	}

	public static function question_row( QuestionStore $store, array $attrs, int $position, array $mirrored, array $drawers ): array {
		$attrs = QuestionStore::normalise( $attrs );
		$type  = QuestionType::from_slug( (string) $attrs['qtype'] ) ?? QuestionType::SINGLE;
		$cat   = (int) $attrs['category'];
		$cats  = Services::question_categories()->all( true );
		if ( $cat > 0 && ! isset( $cats[ $cat ] ) ) {
			$cat = 0;
		}
		$row     = $mirrored[ $attrs['uuid'] ] ?? null;
		$excerpt = self::excerpt( (string) $attrs['text'] );
		$used    = $store->is_bank() ? self::used_by( $drawers, (int) $attrs['category'] ) : array();
		$summary = self::answers_summary( $type, $attrs );
		$limit   = $attrs['timeLimit'];
		$version = null === $row || 0 === (int) $row['version_no'] ? '' : sprintf(
			/* translators: 1: version number, 2: date. */
			__( 'v%1$s · %2$s', 'rooster-lms' ),
			Format::number( (int) $row['version_no'] ),
			'' !== $row['version_at'] ? Format::date( $row['version_at'] ) : ''
		);
		$cells = array(
			'position'   => array(
				'text' => Format::number( $position ),
				'sort' => (string) $position,
			),
			'type'       => array(
				'html' => self::type_badge( $type ) . ( null !== $row && QuestionState::SUSPENDED->value === (int) $row['state'] ? ' ' . Ui::badge( _x( 'Suspended', 'a question taken out of delivery', 'rooster-lms' ), 'warning sm' ) : '' ),
				'sort' => $type->label(),
			),
			'points'     => array(
				'text' => QuestionType::RATING === $type ? '—' : self::points_text( (float) $attrs['points'] ),
				'sort' => (string) $attrs['points'],
			),
			'options'    => array(
				'text' => $summary['text'],
				'sort' => (string) $summary['count'],
			),
			'difficulty' => array(
				'text' => (int) $attrs['difficulty'] > 0 ? Format::number( (int) $attrs['difficulty'] ) . ' · ' . self::difficulty_label( (int) $attrs['difficulty'] ) : '—',
				'sort' => (string) (int) $attrs['difficulty'],
			),
			'skill'      => array(
				'text' => self::skill_cell( $attrs, $row ),
				'sort' => null === $row ? '' : $row['skill_name'],
			),
			'time'       => array(
				'text' => null === $limit ? '—' : sprintf(
					/* translators: %s: seconds. */
					__( '%s s', 'rooster-lms' ),
					Format::number( (int) $limit )
				),
				'sort' => (string) ( $limit ?? 0 ),
			),
			'version'    => array(
				'text' => $version,
				'sort' => null === $row ? '' : (string) $row['version_at'],
			),
		);
		if ( $store->is_bank() ) {
			$cells['used'] = array( 'html' => self::used_html( $used ) );
		}
		$actions = array(
			array(
				'id'    => 'edit',
				'label' => __( 'Edit', 'rooster-lms' ),
			),
			array(
				'id'    => 'preview',
				'label' => __( 'Preview', 'rooster-lms' ),
			),
			array(
				'id'    => 'add-above',
				'label' => __( 'Add a question above', 'rooster-lms' ),
			),
			array(
				'id'    => 'add-below',
				'label' => __( 'Add a question below', 'rooster-lms' ),
			),
			array(
				'id'    => 'duplicate',
				'label' => __( 'Duplicate', 'rooster-lms' ),
			),
			array(
				'id'    => 'copy-to',
				'label' => __( 'Copy to another quiz…', 'rooster-lms' ),
			),
			array(
				'id'    => 'move-to-quiz',
				'label' => __( 'Move to another quiz…', 'rooster-lms' ),
			),
			array(
				'id'     => 'delete',
				'label'  => __( 'Delete', 'rooster-lms' ),
				'danger' => true,
			),
		);
		return array(
			'id'      => 'q' . $attrs['uuid'],
			'parent'  => 'c' . $cat,
			'kind'    => 'question',
			'title'   => '' !== $excerpt ? $excerpt : __( '(no text yet)', 'rooster-lms' ),
			'cells'   => $cells,
			'movable' => true,
			'edit'    => false,
			'actions' => $actions,
			'search'  => 'qtype-' . $type->slug() . ' ' . $type->label() . ' ' . implode( ' ', array_map( static fn( array $q ): string => $q['title'], $used ) ) . ' ' . wp_strip_all_tags( (string) $attrs['explanation'] ),
			'class'   => '' === $excerpt ? 'is-empty-text' : '',
			'data'    => array(
				'uuid'     => $attrs['uuid'],
				'type'     => $type->slug(),
				'category' => (string) $cat,
				'position' => (string) $position,
			),
		);
	}

	public static function difficulty_label( int $n ): string {
		return match ( $n ) {
			1 => __( 'Very easy', 'rooster-lms' ),
			2 => __( 'Easy', 'rooster-lms' ),
			3 => __( 'Medium', 'rooster-lms' ),
			4 => __( 'Hard', 'rooster-lms' ),
			5 => __( 'Very hard', 'rooster-lms' ),
			default => __( 'Not set', 'rooster-lms' ),
		};
	}

	private static function skill_cell( array $attrs, ?array $row ): string {
		$name = null === $row ? '' : (string) $row['skill_name'];
		if ( '' === $name ) {
			return '—';
		}
		return (int) $attrs['skill'] > 0 ? $name : sprintf(
			/* translators: %s: skill name. */
			__( '%s (from the category)', 'rooster-lms' ),
			$name
		);
	}

	public static function type_badge( QuestionType $type ): string {
		return Ui::badge(
			$type->label(),
			match ( $type ) {
				QuestionType::SINGLE, QuestionType::MULTIPLE, QuestionType::TRUE_FALSE => 'info sm',
				QuestionType::GAPS, QuestionType::SHORT => 'success sm',
				QuestionType::ORDER, QuestionType::MATCH => 'warning sm',
				QuestionType::ESSAY => 'secondary sm',
				QuestionType::RATING => 'primary sm',
				QuestionType::H5P => 'primary sm',
				QuestionType::HOTSPOT, QuestionType::LABEL, QuestionType::MARK => 'warning sm',
			}
		);
	}

	public static function answers_summary( QuestionType $type, array $attrs ): array {
		$options = (array) ( $attrs['options'] ?? array() );
		switch ( $type ) {
			case QuestionType::SINGLE:
			case QuestionType::MULTIPLE:
			case QuestionType::TRUE_FALSE:
				$correct = count( array_filter( $options, static fn( $o ): bool => is_array( $o ) && ! empty( $o['correct'] ) ) );
				return array(
					'text'  => sprintf(
						/* translators: 1: number of options, 2: number of correct options. */
						_n( '%1$s option · %2$s correct', '%1$s options · %2$s correct', count( $options ), 'rooster-lms' ),
						Format::number( count( $options ) ),
						Format::number( $correct )
					),
					'count' => count( $options ),
				);
			case QuestionType::ORDER:
				return array(
					/* translators: %s: number of items to order. */
					'text'  => sprintf( _n( '%s item in order', '%s items in order', count( $options ), 'rooster-lms' ), Format::number( count( $options ) ) ),
					'count' => count( $options ),
				);
			case QuestionType::MATCH:
				$n = count( (array) ( $attrs['pairs'] ?? array() ) );
				return array(
					/* translators: %s: number of pairs. */
					'text'  => sprintf( _n( '%s pair', '%s pairs', $n, 'rooster-lms' ), Format::number( $n ) ),
					'count' => $n,
				);
			case QuestionType::GAPS:
				$n = count( (array) ( $attrs['gaps'] ?? array() ) );
				return array(
					/* translators: %s: number of gaps. */
					'text'  => sprintf( _n( '%s gap', '%s gaps', $n, 'rooster-lms' ), Format::number( $n ) ) . ( array() !== QuestionParser::gap_choices( $attrs ) ? ' · ' . __( 'drop-down lists', 'rooster-lms' ) : '' ),
					'count' => $n,
				);
			case QuestionType::SHORT:
				$n = count( (array) ( $attrs['answers'] ?? array() ) ) + ( null !== ( $attrs['number'] ?? null ) ? 1 : 0 );
				return array(
					/* translators: %s: number of accepted answers. */
					'text'  => sprintf( _n( '%s accepted answer', '%s accepted answers', $n, 'rooster-lms' ), Format::number( $n ) ),
					'count' => $n,
				);
			case QuestionType::RATING:
				$scale = (array) ( $attrs['scale'] ?? array() );
				return array(
					/* translators: 1: lowest point, 2: highest point of a rating scale. */
					'text'  => sprintf( __( 'Scale %1$s–%2$s', 'rooster-lms' ), Format::number( (int) ( $scale['min'] ?? 1 ) ), Format::number( (int) ( $scale['max'] ?? 5 ) ) ),
					'count' => (int) ( $scale['max'] ?? 5 ),
				);
			default:
				return array(
					'text'  => __( 'Graded by staff', 'rooster-lms' ),
					'count' => 0,
				);
		}
	}

	public static function points_text( float $points ): string {
		return rtrim( rtrim( number_format_i18n( $points, 2 ), '0' ), ',.' );
	}

	public static function used_html( array $used ): string {
		if ( array() === $used ) {
			return '<span class="rooster-lms-muted">' . esc_html__( 'No quiz draws it yet', 'rooster-lms' ) . '</span>';
		}
		$html = '<span class="rooster-lms-qd-used">';
		foreach ( $used as $quiz ) {
			$places = (array) ( $quiz['places'] ?? array() );
			$where  = array() !== $places ? ' <span class="rooster-lms-muted">·</span> ' . self::place_links_html( $places[0] ) : '';
			$tip    = implode( '; ', array_map( array( self::class, 'place_path' ), $places ) );
			$html  .= '<span class="rooster-lms-chip rooster-lms-qd-used__chip"' . ( '' !== $tip ? ' title="' . esc_attr( $tip ) . '"' : '' ) . '><a class="rooster-lms-chip__link" href="' . esc_url( $quiz['url'] ) . '">' . esc_html( $quiz['title'] ) . '</a>' . $where . '</span> ';
		}
		return trim( $html ) . '</span>';
	}

	public static function excerpt( string $text ): string {
		$plain = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ?? '' );
		if ( mb_strlen( $plain ) > self::EXCERPT ) {
			return rtrim( mb_substr( $plain, 0, self::EXCERPT - 1 ) ) . '…';
		}
		return $plain;
	}

	public static function counts( array $units ): array {
		$units = array_values( array_unique( array_filter( array_map( 'intval', $units ) ) ) );
		if ( array() === $units ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT unit_id, COUNT(*) AS n FROM %i WHERE state = 1 AND unit_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ') GROUP BY unit_id', array_merge( array( Db::table( 'questions' ) ), $units ) ) as $row ) {
			$out[ (int) $row['unit_id'] ] = (int) $row['n'];
		}
		return $out;
	}

	private static function place_columns(): SqlPart {
		global $wpdb;
		return SqlPart::of(
			', pi.id AS place_item, pi.course_id AS place_course, COALESCE(pi.section_id, 0) AS place_section, ps.title AS place_section_title, pc.home_post_id AS place_course_post, pp.post_title AS place_course_title,'
			. ' (SELECT COUNT(*) FROM %i x WHERE x.course_id = pi.course_id AND x.state = 1 AND x.section_id <=> pi.section_id) AS place_in_section,'
			. ' (SELECT COUNT(*) FROM %i y WHERE y.course_id = pi.course_id AND y.state = 1 AND y.section_id <=> pi.section_id AND (y.position < pi.position OR (y.position = pi.position AND y.id <= pi.id))) AS place_at',
			Db::table( 'items' ),
			Db::table( 'items' )
		);
	}

	private static function place_joins( string $alias, string $column ): SqlPart {
		global $wpdb;
		return SqlPart::of(
			' LEFT JOIN %i pi ON pi.unit_id = %i.%i AND pi.state = 1 LEFT JOIN %i pc ON pc.id = pi.course_id AND pc.state <> %d LEFT JOIN %i ps ON ps.id = pi.section_id LEFT JOIN %i pp ON pp.ID = pc.home_post_id',
			Db::table( 'items' ),
			$alias,
			$column,
			Db::table( 'courses' ),
			\RoosterLMS\Content\ObjectState::TRASHED->value,
			Db::table( 'sections' ),
			$wpdb->posts
		);
	}

	private static function place_of( array $row ): ?array {
		if ( empty( $row['place_item'] ) || empty( $row['place_course_post'] ) ) {
			return null;
		}
		$title = trim( html_entity_decode( wp_strip_all_tags( (string) $row['place_course_title'] ), ENT_QUOTES, 'UTF-8' ) );
		return array(
			'item'          => (int) $row['place_item'],
			'course'        => (int) $row['place_course'],
			/* translators: %d: course ID. */
			'course_title'  => '' !== $title ? $title : sprintf( __( 'Course #%d', 'rooster-lms' ), (int) $row['place_course'] ),
			'course_url'    => \RoosterLMS\Admin\Lessons\LessonRows::course_url( (int) $row['place_course'] ),
			'course_post'   => (int) $row['place_course_post'],
			'section'       => (int) $row['place_section'],
			'section_title' => trim( wp_strip_all_tags( (string) ( $row['place_section_title'] ?? '' ) ) ),
			'at'            => (int) $row['place_at'],
			'of'            => (int) $row['place_in_section'],
		);
	}

	public static function placements( array $units ): array {
		$units = array_values( array_unique( array_filter( array_map( 'intval', $units ) ) ) );
		if ( array() === $units ) {
			return array();
		}
		global $wpdb;
		$out = array();
		$sql = SqlPart::of( 'SELECT u.id AS unit' )->add( self::place_columns() )->add( SqlPart::of( ' FROM %i u', Db::table( 'units' ) ) )->add( self::place_joins( 'u', 'id' ) )->add( SqlPart::of( ' WHERE u.id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ') AND pi.id IS NOT NULL ORDER BY u.id, pi.course_id, ps.position, pi.position, pi.id', $units ) );
		foreach ( Db::rows( $sql ) as $row ) {
			$place = self::place_of( $row );
			if ( null !== $place ) {
				$out[ (int) $row['unit'] ][] = $place;
			}
		}
		return $out;
	}

	public static function place_label( array $p ): string {
		if ( '' === $p['section_title'] ) {
			return $p['course_title'];
		}
		$label = sprintf(
			/* translators: 1: course title, 2: section title. */
			__( '%1$s › %2$s', 'rooster-lms' ),
			$p['course_title'],
			$p['section_title']
		);
		if ( $p['of'] > 1 ) {
			$label .= ' · ' . sprintf(
				/* translators: %s: the item's place in its section. */
				__( 'item %s', 'rooster-lms' ),
				Format::number( $p['at'] )
			);
		}
		return $label;
	}

	public static function course_links( int $course_id, int $post_id ): array {
		$user  = get_current_user_id();
		$block = EditorPreference::block_url( $post_id );
		$view  = '';
		if ( $post_id > 0 ) {
			$view = false !== wp_cache_get( $post_id, 'posts' )
				? Services::posts()->permalink( $post_id )
				: add_query_arg(
					array(
						'post_type' => PostTypes::COURSE,
						'p'         => $post_id,
					),
					home_url( '/' )
				);
		}
		return array(
			'admin'      => EditorPreference::url( $user, $block, \RoosterLMS\Admin\Courses\CoursesTree::builder_url( $course_id ) ),
			'curriculum' => EditorPreference::url( $user, $block, \RoosterLMS\Admin\Lessons\LessonRows::course_url( $course_id ) ),
			'view'       => $view,
		);
	}

	public static function place_links_html( array $p, string $after = '' ): string {
		$links = self::course_links( (int) $p['course'], (int) ( $p['course_post'] ?? 0 ) );
		$html  = '<a class="rooster-lms-place__course" href="' . esc_url( $links['admin'] ) . '">' . esc_html( (string) $p['course_title'] ) . '</a>';
		if ( '' !== (string) $p['section_title'] ) {
			$section = (string) $p['section_title'];
			if ( (int) $p['of'] > 1 ) {
				$section .= ' · ' . sprintf(
					/* translators: %s: the item's place in its section. */
					__( 'item %s', 'rooster-lms' ),
					Format::number( (int) $p['at'] )
				);
			}
			$html .= '<span class="rooster-lms-place__sep" aria-hidden="true"> › </span><a class="rooster-lms-place__section" href="' . esc_url( $links['curriculum'] ) . '">' . esc_html( $section ) . '</a>';
		}
		$html .= $after;
		if ( '' !== $links['view'] ) {
			/* translators: %s: course title. */
			$label = sprintf( __( 'View “%s” on the site (opens in a new tab)', 'rooster-lms' ), (string) $p['course_title'] );
			$html .= '<a class="rooster-lms-place__view" href="' . esc_url( $links['view'] ) . '" target="_blank" rel="noopener" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '">'
				. '<svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Zm10 3a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg></a>';
		}
		return '<span class="rooster-lms-place">' . $html . '</span>';
	}

	public static function place_path( array $p ): string {
		$where = sprintf(
			/* translators: 1: the item's place in its section (or course), 2: items there. */
			__( 'item %1$s of %2$s', 'rooster-lms' ),
			Format::number( $p['at'] ),
			Format::number( $p['of'] )
		);
		return '' === $p['section_title']
			/* translators: 1: course title, 2: "item 2 of 5". */
			? sprintf( __( '%1$s › %2$s', 'rooster-lms' ), $p['course_title'], $where )
			/* translators: 1: course title, 2: section title, 3: "item 2 of 5". */
			: sprintf( __( '%1$s › %2$s › %3$s', 'rooster-lms' ), $p['course_title'], $p['section_title'], $where );
	}

	public static function place_line( QuestionStore $store ): string {
		if ( $store->is_bank() ) {
			return '';
		}
		$places = self::placements( array( $store->unit->id ) )[ $store->unit->id ] ?? array();
		if ( array() === $places ) {
			return '<span class="rooster-lms-qd-place rooster-lms-muted">' . esc_html__( 'Not in any course', 'rooster-lms' ) . '</span>';
		}
		$parts = array();
		foreach ( array_slice( $places, 0, 3 ) as $p ) {
			$parts[] = '<span title="' . esc_attr( self::place_path( $p ) ) . '">' . self::place_links_html( $p ) . '</span>';
		}
		$extra = count( $places ) - 3;
		$more  = $extra > 0 ? ' ' . esc_html(
			sprintf(
				/* translators: %s: number of further courses. */
				_n( 'and %s other', 'and %s others', $extra, 'rooster-lms' ),
				Format::number( $extra )
			)
		) : '';
		/* translators: %s: where the quiz sits, e.g. "Housekeeping › Assessment" (links). */
		return '<span class="rooster-lms-qd-place">' . sprintf( esc_html__( 'In %s', 'rooster-lms' ), implode( '; ', $parts ) ) . $more . '</span>';
	}

	public static function question_url( int $unit_id, string $uuid ): string {
		return AdminModule::page_url(
			BanksPage::SLUG,
			array(
				'tab'      => QuestionsPage::TAB,
				'quiz'     => $unit_id,
				'question' => $uuid,
			)
		);
	}

	public static function type_counts( array $units ): array {
		$units = array_values( array_unique( array_filter( array_map( 'intval', $units ) ) ) );
		if ( array() === $units ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT q.unit_id, q.qtype, COUNT(*) AS n, COALESCE(SUM(v.points), 0) AS pts FROM %i q LEFT JOIN %i v ON v.id = q.version_id WHERE q.state = 1 AND q.version_id IS NOT NULL AND q.unit_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ') GROUP BY q.unit_id, q.qtype', array_merge( array( Db::table( 'questions' ), Db::table( 'question_versions' ) ), $units ) ) as $row ) {
			$type = QuestionType::tryFrom( (int) $row['qtype'] );
			if ( null === $type ) {
				continue;
			}
			$unit                                   = (int) $row['unit_id'];
			$out[ $unit ]                         ??= array(
				'types'  => array(),
				'total'  => 0,
				'points' => 0.0,
			);
			$out[ $unit ]['types'][ $type->slug() ] = (int) $row['n'];
			$out[ $unit ]['total']                 += (int) $row['n'];
			$out[ $unit ]['points']                += (float) $row['pts'];
		}
		return $out;
	}

	public static function types_html( array $types ): string {
		$out = '';
		foreach ( QuestionType::cases() as $type ) {
			$n = (int) ( $types[ $type->slug() ] ?? 0 );
			if ( $n <= 0 ) {
				continue;
			}
			$out .= Ui::badge(
				sprintf(
					/* translators: 1: question type, 2: number of questions of that type. */
					__( '%1$s: %2$s', 'rooster-lms' ),
					$type->label(),
					Format::number( $n )
				),
				match ( $type ) {
					QuestionType::SINGLE, QuestionType::MULTIPLE, QuestionType::TRUE_FALSE => 'info sm',
					QuestionType::GAPS, QuestionType::SHORT => 'success sm',
					QuestionType::ORDER, QuestionType::MATCH => 'warning sm',
					QuestionType::ESSAY => 'secondary sm',
					QuestionType::RATING => 'primary sm',
					QuestionType::H5P => 'primary sm',
					QuestionType::HOTSPOT, QuestionType::LABEL, QuestionType::MARK => 'warning sm',
				}
			) . ' ';
		}
		return '' !== $out ? '<span class="rooster-lms-qd-types">' . trim( $out ) . '</span>' : '<span class="rooster-lms-muted">—</span>';
	}

	public static function types_search( array $types ): string {
		$out = array();
		foreach ( array_keys( $types ) as $slug ) {
			$type = QuestionType::from_slug( (string) $slug );
			if ( null !== $type ) {
				$out[] = $type->label();
			}
		}
		return implode( ' ', $out );
	}

	public static function count_cells( ?array $counts ): array {
		$counts = $counts ?? array(
			'types'  => array(),
			'total'  => 0,
			'points' => 0.0,
		);
		return array(
			'types'  => array(
				'html' => self::types_html( $counts['types'] ),
				'sort' => sprintf( '%06d', $counts['total'] ),
			),
			'points' => array(
				'text' => $counts['total'] > 0 ? self::points_text( (float) $counts['points'] ) : '—',
				'sort' => (string) $counts['points'],
			),
		);
	}

	public static function group_row( int $unit_id, int $count ): array {
		return array(
			'id'         => 'g' . $unit_id,
			'parent'     => 'q' . $unit_id,
			'kind'       => 'qgroup',
			'title'      => __( 'Questions', 'rooster-lms' ),
			'href'       => self::url( $unit_id ),
			'lazy'       => $count > 0,
			'count'      => $count,
			'selectable' => false,
			'edit'       => false,
			'actions'    => array(
				array(
					'id'    => 'add-question',
					'label' => __( 'Add a question', 'rooster-lms' ),
				),
				array(
					'id'    => 'open-questions',
					'label' => __( 'Open in the questions designer', 'rooster-lms' ),
					'href'  => self::url( $unit_id ),
				),
			),
			'data'       => array( 'unit' => (string) $unit_id ),
		);
	}

	public static function list_rows( QuestionStore $store ): array {
		$cats = Services::question_categories()->all( true );
		$out  = array();
		foreach ( $store->questions() as $uuid => $attrs ) {
			$out[] = self::list_row( $store, (string) $uuid, $attrs, $cats );
		}
		return $out;
	}

	public static function list_row( QuestionStore $store, string $uuid, array $attrs, array $cats ): array {
		$attrs   = QuestionStore::normalise( $attrs );
		$type    = QuestionType::from_slug( (string) $attrs['qtype'] ) ?? QuestionType::SINGLE;
		$cat     = (int) $attrs['category'];
		$excerpt = self::excerpt( (string) $attrs['text'] );
		$summary = self::answers_summary( $type, $attrs );
		$url     = self::question_url( $store->unit->id, (string) $uuid );
		return array(
			'id'      => 'n' . $store->unit->id . '-' . $uuid,
			'kind'    => 'question',
			'title'   => '' !== $excerpt ? $excerpt : __( '(no text yet)', 'rooster-lms' ),
			'href'    => $url,
			'movable' => true,
			'edit'    => false,
			'cells'   => array(
				'types'    => array(
					'html' => self::type_badge( $type ),
					'sort' => $type->label(),
				),
				'points'   => array(
					'text' => QuestionType::RATING === $type ? '—' : self::points_text( (float) $attrs['points'] ),
					'sort' => (string) $attrs['points'],
				),
				'category' => $cat > 0 && isset( $cats[ $cat ] ) ? (string) $cats[ $cat ]['name'] : '',
				'answers'  => array(
					'text' => $summary['text'],
					'sort' => (string) $summary['count'],
				),
				'required' => $attrs['required'] ? __( 'Required', 'rooster-lms' ) : '—',
			),
			'actions' => array(
				array(
					'id'    => 'edit-question',
					'label' => __( 'Edit in the questions designer', 'rooster-lms' ),
					'href'  => $url,
				),
				array(
					'id'    => 'preview',
					'label' => __( 'Preview', 'rooster-lms' ),
				),
				array(
					'id'    => 'add-above',
					'label' => __( 'Add a question above', 'rooster-lms' ),
				),
				array(
					'id'    => 'add-below',
					'label' => __( 'Add a question below', 'rooster-lms' ),
				),
			),
			'search'  => $type->label() . ( $cat > 0 && isset( $cats[ $cat ] ) ? ' ' . $cats[ $cat ]['name'] : '' ),
			'class'   => '' === $excerpt ? 'is-empty-text' : '',
			'data'    => array(
				'uuid'     => (string) $uuid,
				'unit'     => (string) $store->unit->id,
				'designer' => $url,
			),
		);
	}

	public static function gaps_match( array $attrs ): bool {
		$markers = QuestionParser::markers( (string) ( $attrs['text'] ?? '' ) );
		sort( $markers );
		$n = count( (array) ( $attrs['gaps'] ?? array() ) );
		return $n > 0 && range( 1, $n ) === $markers;
	}
}
