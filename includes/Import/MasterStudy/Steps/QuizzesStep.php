<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

defined( 'ABSPATH' ) || exit;

use RoosterLMS\Assessment\AnswerVerdict;
use RoosterLMS\Assessment\AttemptRule;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\Delivery;
use RoosterLMS\Assessment\FoldOptions;
use RoosterLMS\Assessment\Normaliser;
use RoosterLMS\Assessment\PolicyValues;
use RoosterLMS\Assessment\QuestionKey;
use RoosterLMS\Assessment\QuestionParser;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuizResult;
use RoosterLMS\Assessment\QuizService;
use RoosterLMS\Assessment\QuizSettings;
use RoosterLMS\Assessment\ReviewMode;
use RoosterLMS\Content\CurriculumLayout;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ArchiveRepository;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Adopter;
use RoosterLMS\Import\MasterStudy\GreekEntities;
use RoosterLMS\Import\MasterStudy\Group;
use RoosterLMS\Import\MasterStudy\QuestionMapper;
use RoosterLMS\Import\MasterStudy\QuizDecoder;
use RoosterLMS\Import\MasterStudy\QuizUuid;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Media\MediaKind;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;
use RoosterLMS\Progress\ImportedProgress;
use RoosterLMS\Progress\ProgressStatus;

final class QuizzesStep extends BaseStep {

	private const QUIZ_META = array(
		Schema::QUIZ_QUESTIONS,
		Schema::QUIZ_PASSING,
		Schema::QUIZ_ATTEMPTS_MODE,
		Schema::QUIZ_ATTEMPTS,
		Schema::QUIZ_DURATION,
		Schema::QUIZ_DURATION_MEASURE,
		Schema::QUIZ_RANDOM_QUESTIONS,
		Schema::QUIZ_RANDOM_ANSWERS,
		Schema::QUIZ_RETRY,
		Schema::QUIZ_SHOW_ANSWERS,
		self::QUIZ_STYLE,
		self::QUIZ_REQUIRED,
	);

	private const QUIZ_REQUIRED = 'required_answers_ids';

	public const QUESTION_MEDIA = array( 'question_hint', 'image', 'video_type', 'question_youtube_url', 'question_vimeo_url', 'question_ext_link_url', 'question_embed_ctx', 'question_shortcode', 'question_video', 'question_video_poster', 'presto_player_idx', 'vdocipher_id' );

	private const QUIZ_STYLE = 'quiz_style';

	private const QUESTION_META = array( Schema::QUESTION_TYPE, Schema::QUESTION_ANSWERS, Schema::QUESTION_EXPLANATION, Schema::QUESTION_EXPLAIN );

	private const ATTEMPT_VERBS = array( Verb::ATTEMPT_SUBMITTED, Verb::ATTEMPT_GRADED, Verb::PASSED, Verb::FAILED );

	private ?array $question_index = null;

	private array $answer_skips = array();

	public function key(): string {
		return 'quizzes';
	}

	private function question_index(): array {
		if ( null === $this->question_index ) {
			$this->question_index = array();
			foreach ( $this->site->questions() as $group ) {
				foreach ( $group->members as $post_id ) {
					$this->question_index[ $post_id ] = $group;
				}
			}
		}
		return $this->question_index;
	}

	private static function index( array $groups ): array {
		$out = array();
		foreach ( $groups as $group ) {
			foreach ( $group->members as $post_id ) {
				$out[ $post_id ] = $group;
			}
		}
		return $out;
	}

	public static function question_list( $value ): array {
		$value = is_array( $value ) ? implode( ',', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) : Reader::str( $value );
		$out   = array();
		foreach ( explode( ',', $value ) as $part ) {
			$id = (int) trim( $part );
			if ( $id > 0 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	private static function raw_posts( array $ids ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( Reader::ids( $ids ), Reader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT ID, post_type, post_title, post_content, post_excerpt, post_status FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $chunk ) ) as $row ) {
				$out[ (int) $row['ID'] ] = array(
					'type'    => (string) $row['post_type'],
					'title'   => (string) $row['post_title'],
					'content' => (string) $row['post_content'],
					'excerpt' => (string) $row['post_excerpt'],
					'status'  => (string) $row['post_status'],
				);
			}
		}
		return $out;
	}

	public static function question_data( array $ids ): array {
		$ids  = Reader::ids( $ids );
		$rows = self::raw_posts( $ids );
		$meta = Reader::post_meta( $ids, array_merge( self::QUESTION_META, self::QUESTION_MEDIA ) );
		$out  = array();
		foreach ( $rows as $id => $row ) {
			if ( Schema::QUESTION !== $row['type'] ) {
				continue;
			}
			$m          = $meta[ $id ] ?? array();
			$explain    = Reader::str( $m[ Schema::QUESTION_EXPLANATION ] ?? '' );
			$out[ $id ] = array(
				'title'       => $row['title'],
				'type'        => Reader::str( $m[ Schema::QUESTION_TYPE ] ?? '' ),
				'answers'     => QuestionMapper::answers( is_array( $m[ Schema::QUESTION_ANSWERS ] ?? null ) ? $m[ Schema::QUESTION_ANSWERS ] : array() ),
				'explanation' => '' !== $explain ? $explain : Reader::str( $m[ Schema::QUESTION_EXPLAIN ] ?? '' ),
				'hint'        => Reader::str( $m['question_hint'] ?? '' ),
				'image'       => $m['image'] ?? null,
				'video'       => array_intersect_key( $m, array_flip( array_slice( self::QUESTION_MEDIA, 2 ) ) ),
			);
		}
		return $out;
	}

	public static function settings( array $meta ): array {
		$style   = strtolower( trim( Reader::str( $meta[ self::QUIZ_STYLE ] ?? '' ) ) );
		$style   = '' === $style || 'global' === $style ? self::global_style() : $style;
		$policy  = 'pagination' === $style ? new PolicyValues( delivery: Delivery::SEQUENTIAL, allow_back: true ) : new PolicyValues();
		$pass    = $meta[ Schema::QUIZ_PASSING ] ?? '';
		$pass    = is_scalar( $pass ) && is_numeric( trim( (string) $pass ) ) ? max( 0, min( 100, (int) round( (float) $pass ) ) ) : null;
		$site    = self::site_quiz_defaults();
		$mode    = strtolower( Reader::str( $meta[ Schema::QUIZ_ATTEMPTS_MODE ] ?? '' ) );
		$mode    = '' !== $mode ? $mode : $site['quiz_attempts'];
		$count   = Reader::int( $meta[ Schema::QUIZ_ATTEMPTS ] ?? 0 );
		$count   = $count > 0 ? $count : $site['attempts'];
		$max     = 'limited' === $mode && $count > 0 ? min( 65535, $count ) : null;
		$measure = strtolower( Reader::str( $meta[ Schema::QUIZ_DURATION_MEASURE ] ?? '' ) );
		$seconds = Reader::int( $meta[ Schema::QUIZ_DURATION ] ?? 0 ) * match ( $measure ) {
			'hours' => 3600,
			'days' => 86400,
			default => 60,
		};
		$limit = $seconds > 0 ? min( QuizService::MAX_TIME_LIMIT, $seconds ) : null;
		return array(
			new QuizSettings(
				$pass,
				$max,
				$limit,
				Reader::flag( $meta[ Schema::QUIZ_RANDOM_QUESTIONS ] ?? false ),
				Reader::flag( $meta[ Schema::QUIZ_RANDOM_ANSWERS ] ?? false ),
				Reader::flag( $meta[ Schema::QUIZ_SHOW_ANSWERS ] ?? false ) ? ReviewMode::FULL : ReviewMode::ANSWERS,
				'' === Reader::str( $meta[ Schema::QUIZ_RETRY ] ?? '' ) ? $site['retry'] : Reader::flag( $meta[ Schema::QUIZ_RETRY ] ),
				policy: $policy
			),
			$seconds > QuizService::MAX_TIME_LIMIT,
		);
	}

	public static function video_of( array $v ): array {
		$type = strtolower( trim( Reader::str( $v['video_type'] ?? '' ) ) );
		$out  = array(
			'source'        => 0,
			'attachment_id' => 0,
			'url'           => '',
			'embed'         => '',
			'ref'           => '',
			'poster'        => QuestionMapper::attachment( $v['question_video_poster'] ?? null ),
		);
		$urls = array(
			'youtube'  => array( 2, 'question_youtube_url' ),
			'vimeo'    => array( 3, 'question_vimeo_url' ),
			'ext_link' => array( 4, 'question_ext_link_url' ),
		);
		if ( isset( $urls[ $type ] ) ) {
			$out['source'] = $urls[ $type ][0];
			$out['url']    = esc_url_raw( trim( Reader::str( $v[ $urls[ $type ][1] ] ?? '' ) ) );
		} elseif ( 'embed' === $type || 'shortcode' === $type ) {
			$out['source'] = 'embed' === $type ? 5 : 6;
			$out['embed']  = trim( Reader::str( $v[ 'embed' === $type ? 'question_embed_ctx' : 'question_shortcode' ] ?? '' ) );
		} elseif ( 'html' === $type ) {
			$out['source']        = 1;
			$out['attachment_id'] = QuestionMapper::attachment( $v['question_video'] ?? null );
		} elseif ( 'presto_player' === $type || 'vdocipher' === $type ) {
			$out['source'] = 'presto_player' === $type ? 7 : 8;
			$out['ref']    = mb_substr( trim( Reader::str( $v[ 'presto_player' === $type ? 'presto_player_idx' : 'vdocipher_id' ] ?? '' ) ), 0, 190 );
		}
		$filled = '' !== $out['url'] || '' !== $out['embed'] || '' !== $out['ref'] || $out['attachment_id'] > 0;
		return $out['source'] > 0 && $filled ? $out : array();
	}

	public static function site_quiz_defaults(): array {
		$options = get_option( Schema::OPT_MS_SETTINGS, array() );
		$options = is_array( $options ) ? $options : array();
		return array(
			'quiz_attempts' => strtolower( trim( Reader::str( $options['quiz_attempts'] ?? '' ) ) ),
			'attempts'      => Reader::int( $options['attempt_tries'] ?? 0 ),
			'retry'         => Reader::flag( $options['retry_after_passing'] ?? false ),
		);
	}

	private static function global_style(): string {
		$options = get_option( Schema::OPT_MS_SETTINGS, array() );
		$style   = is_array( $options ) ? strtolower( trim( Reader::str( $options[ self::QUIZ_STYLE ] ?? '' ) ) ) : '';
		return '' === $style ? 'default' : $style;
	}

	private static function original( array $post, ?LedgerEntry $entry ): string {
		if ( null !== $entry && is_array( $entry->prev ) && is_string( $entry->prev['post_content'] ?? null ) ) {
			return $entry->prev['post_content'];
		}
		return PostTypes::QUIZ !== $post['type'] ? $post['content'] : QuestionMapper::strip( $post['content'] );
	}

	private function describe_many( array $groups ): array {
		$ids = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$posts  = self::raw_posts( $ids );
		$prev   = $this->entries( 'post', $ids );
		$meta   = Reader::post_meta( $ids, self::QUIZ_META );
		$qindex = $this->question_index();
		$lists  = array();
		$wanted = array();
		foreach ( $ids as $id ) {
			$lists[ $id ] = self::question_list( $meta[ $id ][ Schema::QUIZ_QUESTIONS ] ?? '' );
			foreach ( $lists[ $id ] as $qpost ) {
				$wanted = array_merge( $wanted, isset( $qindex[ $qpost ] ) ? $qindex[ $qpost ]->ids() : array( $qpost ) );
			}
		}
		$qdata = self::question_data( $wanted );
		$out   = array();
		foreach ( $groups as $group ) {
			$info     = array(
				'members'     => $group->members,
				'raw'         => array(),
				'contents'    => array(),
				'questions'   => array(),
				'referenced'  => array(),
				'unsupported' => array(),
				'missing'     => array(),
				'decoded'     => 0,
				'videos'      => array(),
				'banks'       => array(),
			);
			$required = array();
			foreach ( self::question_list( $meta[ $group->home ][ self::QUIZ_REQUIRED ] ?? '' ) as $qpost ) {
				$required[ isset( $qindex[ $qpost ] ) ? $qindex[ $qpost ]->home : $qpost ] = true;
			}
			foreach ( $group->members as $post_id ) {
				$post = $posts[ $post_id ] ?? null;
				if ( null === $post ) {
					continue;
				}
				$original                = self::original( $post, $prev[ (string) $post_id ] ?? null );
				$info['raw'][ $post_id ] = $post['content'];
				$info['decoded']        += GreekEntities::affects( $original ) || GreekEntities::affects( $post['title'] ) ? 1 : 0;
				$blocks                  = array();
				$seen                    = array();
				foreach ( $lists[ $post_id ] ?? array() as $qpost ) {
					$qgroup = $qindex[ $qpost ] ?? null;
					$home   = null !== $qgroup ? $qgroup->home : $qpost;
					if ( ! isset( $qdata[ $qpost ] ) ) {
						$info['missing'][ $qpost ] = true;
						continue;
					}
					if ( isset( $seen[ $home ] ) ) {
						continue;
					}
					$seen[ $home ]               = true;
					$info['referenced'][ $home ] = true;
					$base                        = $qdata[ $home ] ?? $qdata[ $qpost ];
					$all                         = array();
					foreach ( null !== $qgroup ? $qgroup->ids() : array( $qpost ) as $member ) {
						if ( isset( $qdata[ $member ] ) && strtolower( $qdata[ $member ]['type'] ) === strtolower( $base['type'] ) ) {
							$all[] = $qdata[ $member ]['answers'];
						}
					}
					if ( 'question_bank' === strtolower( trim( (string) $base['type'] ) ) ) {
						$info['banks'][ $home ] = true;
						continue;
					}
					$attrs = QuestionMapper::attrs( $home, $qdata[ $qpost ], $base, $all );
					if ( null === $attrs ) {
						$info['unsupported'][ $home ] = sanitize_key( $base['type'] );
						continue;
					}
					if ( isset( $required[ $home ] ) ) {
						$attrs['required'] = true;
					}
					if ( $post_id === $group->home && array() !== self::video_of( $base['video'] ?? array() ) ) {
						$info['videos'][ $home ] = self::video_of( $base['video'] );
					}
					$blocks[] = QuestionMapper::block( $attrs );
					if ( $post_id === $group->home ) {
						$info['questions'][ $home ] = (string) $attrs['uuid'];
					}
				}
				$content = GreekEntities::decode( $original );
				if ( array() !== $blocks ) {
					$content = ( '' !== trim( $content ) ? rtrim( $content ) . "\n\n" : '' ) . implode( "\n\n", $blocks );
				}
				$info['contents'][ $post_id ] = $content;
			}
			list( $settings, $capped ) = self::settings( $meta[ $group->home ] ?? array() );
			$info['settings']          = $settings;
			$info['capped']            = $capped;
			$info['checksum']          = self::checksum(
				array(
					$group->members,
					array_map( 'sha1', $info['contents'] ),
					array( $settings->pass_percent, $settings->max_attempts, $settings->time_limit_sec, $settings->settings_array() ),
					$info['videos'],
				)
			);
			$out[ $group->home ]       = $info;
		}
		return $out;
	}

	private function curriculum( Group $course ): array {
		$quiz_types   = array( Schema::QUIZ, PostTypes::QUIZ );
		$lesson_types = array( Schema::LESSON, PostTypes::LESSON );
		$out          = array();
		if ( $this->site->has( Schema::SECTIONS ) ) {
			$ids  = $course->ids();
			$rows = Db::rows( 'SELECT id, title, course_id FROM %i WHERE course_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY course_id, `order`, id', array_merge( array( Schema::table( Schema::SECTIONS ) ), $ids ) );
			$by   = array();
			foreach ( $rows as $row ) {
				$by[ (int) $row['course_id'] ][] = $row;
			}
			$source = isset( $by[ $course->home ] ) ? $course->home : (int) ( array_key_first( $by ) ?? 0 );
			if ( $source > 0 ) {
				$sections  = $by[ $source ];
				$materials = array();
				if ( $this->site->has( Schema::MATERIALS ) ) {
					$sids = array_map( static fn( array $s ): int => (int) $s['id'], $sections );
					foreach ( Db::rows( 'SELECT id, post_id, post_type, section_id FROM %i WHERE section_id IN (' . implode( ',', array_fill( 0, count( $sids ), '%d' ) ) . ') ORDER BY section_id, `order`, id', array_merge( array( Schema::table( Schema::MATERIALS ) ), $sids ) ) as $m ) {
						$materials[ (int) $m['section_id'] ][] = $m;
					}
				}
				foreach ( $sections as $index => $section ) {
					$list = array();
					foreach ( $materials[ (int) $section['id'] ] ?? array() as $m ) {
						$quiz = in_array( (string) $m['post_type'], $quiz_types, true );
						if ( $quiz || in_array( (string) $m['post_type'], $lesson_types, true ) ) {
							$list[] = array(
								'id'   => (int) $m['id'],
								'post' => (int) $m['post_id'],
								'quiz' => $quiz,
							);
						}
					}
					$titles = array();
					foreach ( $course->members as $lang => $post_id ) {
						if ( $post_id !== $source && isset( $by[ $post_id ][ $index ] ) ) {
							$titles[ $lang ] = trim( GreekEntities::decode( (string) $by[ $post_id ][ $index ]['title'] ) );
						}
					}
					$out[] = array(
						'key'       => (string) (int) $section['id'],
						'id'        => (int) $section['id'],
						'title'     => trim( GreekEntities::decode( (string) $section['title'] ) ),
						'titles'    => array_filter( $titles ),
						'materials' => $list,
					);
				}
				return $out;
			}
		}
		$raw = Reader::str( Reader::post_meta( array( $course->home ), array( Schema::COURSE_CURRICULUM ) )[ $course->home ][ Schema::COURSE_CURRICULUM ] ?? '' );
		if ( '' === $raw ) {
			return $out;
		}
		$parts = array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ), static fn( string $p ): bool => '' !== $p ) );
		$types = array();
		foreach ( self::raw_posts( array_filter( $parts, 'ctype_digit' ) ) as $id => $post ) {
			$types[ $id ] = $post['type'];
		}
		$sections = array();
		$current  = null;
		foreach ( $parts as $part ) {
			if ( ctype_digit( $part ) ) {
				$current              ??= array(
					'title'     => '',
					'materials' => array(),
				);
				$current['materials'][] = array(
					'id'   => 0,
					'post' => (int) $part,
					'quiz' => in_array( $types[ (int) $part ] ?? '', $quiz_types, true ),
				);
				continue;
			}
			if ( null !== $current ) {
				$sections[] = $current;
			}
			$current = array(
				'title'     => trim( GreekEntities::decode( $part ) ),
				'materials' => array(),
			);
		}
		if ( null !== $current ) {
			$sections[] = $current;
		}
		foreach ( $sections as $index => $section ) {
			$out[] = array(
				'key'       => $course->home . ':legacy:' . $index,
				'id'        => 0,
				'title'     => $section['title'],
				'titles'    => array(),
				'materials' => $section['materials'],
			);
		}
		return $out;
	}

	private function placed_pairs(): array {
		$quizzes = self::index( $this->site->quizzes() );
		$out     = array();
		foreach ( $this->site->courses() as $course ) {
			foreach ( $this->curriculum( $course ) as $section ) {
				foreach ( $section['materials'] as $m ) {
					if ( $m['quiz'] && isset( $quizzes[ $m['post'] ] ) ) {
						$out[ $course->home . ':' . $quizzes[ $m['post'] ]->home ] = true;
					}
				}
			}
		}
		return $out;
	}

	private function language_gaps(): array {
		$groups = $this->site->quizzes();
		$ids    = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$meta   = Reader::post_meta( $ids, array( Schema::QUIZ_QUESTIONS ) );
		$qindex = $this->question_index();
		$langs  = array();
		foreach ( $groups as $group ) {
			foreach ( $group->members as $post_id ) {
				foreach ( self::question_list( $meta[ $post_id ][ Schema::QUIZ_QUESTIONS ] ?? '' ) as $qpost ) {
					$home = isset( $qindex[ $qpost ] ) ? $qindex[ $qpost ]->home : $qpost;
					foreach ( array_keys( $group->members ) as $lang ) {
						$langs[ $home ][ (string) $lang ] = true;
					}
				}
			}
		}
		$out = array();
		foreach ( $this->site->questions() as $qgroup ) {
			if ( ! isset( $langs[ $qgroup->home ] ) ) {
				continue;
			}
			foreach ( $qgroup->members as $lang => $post_id ) {
				if ( ! isset( $langs[ $qgroup->home ][ (string) $lang ] ) ) {
					$out[] = array(
						'home' => $qgroup->home,
						'lang' => (string) $lang,
						'post' => $post_id,
					);
				}
			}
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		$groups      = $this->site->quizzes();
		$out         = array(
			'create'                => 0,
			'update'                => 0,
			'unchanged'             => 0,
			'posts'                 => 0,
			'questions'             => 0,
			'unsupported'           => 0,
			'missing_questions'     => 0,
			'decoded'               => 0,
			'placements'            => 0,
			'not_in_curriculum'     => 0,
			'language_without_quiz' => 0,
			'attempts'              => 0,
			'answers'               => 0,
			'attempts_importable'   => 0,
			'attempts_archive'      => 0,
			'quizzes_paginated'     => 0,
		);
		$referenced  = array();
		$unsupported = array();
		foreach ( array_chunk( $groups, 50 ) as $chunk ) {
			$info    = $this->describe_many( $chunk );
			$entries = $this->entries( 'quiz', array_map( static fn( Group $g ): string => (string) $g->home, $chunk ) );
			foreach ( $chunk as $group ) {
				$item                      = $info[ $group->home ];
				$entry                     = $entries[ (string) $group->home ] ?? null;
				$out['posts']             += count( $group->members );
				$out['decoded']           += $item['decoded'];
				$out['missing_questions'] += count( $item['missing'] );
				$referenced               += $item['referenced'];
				$unsupported              += $item['unsupported'];
				$out['quizzes_paginated'] += Delivery::SEQUENTIAL === $item['settings']->policy->delivery ? 1 : 0;
				++$out[ null === $entry ? 'create' : ( $entry->checksum === $item['checksum'] ? 'unchanged' : 'update' ) ];
			}
		}
		$out['questions']   = count( $referenced );
		$out['unsupported'] = count( $unsupported );
		$pairs              = $this->placed_pairs();
		$placed             = array();
		foreach ( array_keys( $pairs ) as $pair ) {
			$placed[ (int) explode( ':', $pair )[1] ] = true;
		}
		$out['placements']            = count( $pairs );
		$out['not_in_curriculum']     = count( $groups ) - count( $placed );
		$out['language_without_quiz'] = count( $this->language_gaps() );
		if ( $this->site->has( Schema::USER_QUIZZES ) ) {
			$out['attempts']            = (int) Db::value( 'SELECT COUNT(*) FROM %i', Schema::table( Schema::USER_QUIZZES ) );
			$out['answers']             = $this->site->has( Schema::USER_ANSWERS ) ? (int) Db::value( 'SELECT COUNT(*) FROM %i', Schema::table( Schema::USER_ANSWERS ) ) : 0;
			$predicted                  = $this->predict_attempts( $pairs );
			$out['attempts_importable'] = $predicted[0];
			$out['attempts_archive']    = $predicted[1];
		}
		return new StepCount( count( $groups ), $out );
	}

	private function predict_attempts( array $pairs ): array {
		$quizzes = self::index( $this->site->quizzes() );
		$courses = self::index( $this->site->courses() );
		$yes     = 0;
		$no      = 0;
		$after   = 0;
		do {
			$users = array_map( 'intval', Db::col( 'SELECT DISTINCT user_id FROM %i WHERE user_id > %d ORDER BY user_id LIMIT %d', Schema::table( Schema::USER_QUIZZES ), $after, 500 ) );
			if ( array() === $users ) {
				break;
			}
			$after  = (int) end( $users );
			$rows   = Db::rows( 'SELECT user_id, course_id, quiz_id FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ')', array_merge( array( Schema::table( Schema::USER_QUIZZES ) ), $users ) );
			$exists = Reader::existing_users( $users );
			foreach ( $rows as $row ) {
				$user   = (int) $row['user_id'];
				$quiz   = $quizzes[ (int) $row['quiz_id'] ] ?? null;
				$course = $courses[ (int) $row['course_id'] ] ?? null;
				$ok     = isset( $exists[ $user ] ) && null !== $quiz && null !== $course && isset( $pairs[ $course->home . ':' . $quiz->home ] );
				$ok ? ++$yes : ++$no;
			}
		} while ( true );
		return array( $yes, $no );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$phase = '' === $after ? 'q' : substr( $after, 0, 1 );
		$key   = '' === $after ? 0 : (int) substr( $after, 2 );
		if ( 'q' === $phase ) {
			$next = $this->quiz_batch( $c, $key, $limit, $deadline );
			if ( null !== $next ) {
				return 'q:' . $next;
			}
			foreach ( $this->language_gaps() as $gap ) {
				$this->finding(
					$c,
					'question_language_without_quiz',
					ImportObject::QUESTION,
					$gap['home'],
					array(
						'post' => $gap['post'],
						'lang' => $gap['lang'],
					)
				);
			}
			return 'p:0';
		}
		if ( 'p' === $phase && array() === $this->site->quizzes() ) {
			return $this->site->has( Schema::USER_QUIZZES ) ? 'a:0' : null;
		}
		if ( 'p' === $phase ) {
			$next = $this->place_batch( $c, $key, $deadline );
			if ( null !== $next ) {
				return 'p:' . $next;
			}
			$this->unplaced_findings( $c );
			return $this->site->has( Schema::USER_QUIZZES ) ? 'a:0' : null;
		}
		$next = $this->attempt_batch( $c, $key, $limit, $deadline );
		return null === $next ? null : 'a:' . $next;
	}

	private function quiz_batch( ImportContext $c, int $after, int $limit, float $deadline ): ?int {
		$page = Site::page( $this->site->quizzes(), (string) $after, min( $limit, 25 ) );
		if ( array() === $page ) {
			return null;
		}
		$info = $this->describe_many( $page );
		$sum  = array();
		$last = null;
		foreach ( $page as $group ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$outcome         = $this->one_quiz( $c, $group, $info[ $group->home ], $sum );
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
			$last            = $group->home;
		}
		$this->totals( $c, $sum );
		return $last;
	}

	private function one_quiz( ImportContext $c, Group $group, array $info, array &$sum ): string {
		$key   = (string) $group->home;
		$entry = $this->entry( 'quiz', $key );
		if ( null !== $entry && $entry->checksum === $info['checksum'] && array() !== Services::unit_repo()->get_many( array( $entry->object_id ) ) ) {
			return 'unchanged';
		}
		foreach ( $info['unsupported'] as $home => $type ) {
			$this->finding( $c, 'question_unsupported', ImportObject::QUESTION, (int) $home, array( 'type' => (string) $type ) );
			$sum['unsupported'] = ( $sum['unsupported'] ?? 0 ) + 1;
		}
		foreach ( array_keys( $info['missing'] ) as $qpost ) {
			$this->finding( $c, 'question_missing', ImportObject::POST, (int) $qpost, array( 'quiz' => $group->home ) );
		}
		$unit_id = (int) Transaction::run(
			function () use ( $c, $group, $info ): int {
				global $wpdb;
				$prev = Adopter::adopt_posts( $group->ids(), PostTypes::QUIZ, array(), $this->site->has_icl() );
				foreach ( $prev as $post_id => $values ) {
					if ( ! array_key_exists( 'post_content', $values ) ) {
						$values['post_content'] = (string) ( $info['raw'][ $post_id ] ?? '' );
					}
					$c->ledger->put( 'post', (string) $post_id, ImportObject::POST, $post_id, self::checksum( $values ), LedgerMode::ADOPTED, $values, $c->run->id );
				}
				foreach ( $info['contents'] as $post_id => $content ) {
					$current = Db::value( 'SELECT post_content FROM %i WHERE ID = %d FOR UPDATE', $wpdb->posts, (int) $post_id );
					if ( null !== $current && $current !== $content ) {
						Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, $content, (int) $post_id );
					}
				}
				return Services::courses()->register_group( ObjectType::UNIT, $group->members, $group->home, $c->actor );
			}
		);
		foreach ( $group->ids() as $post_id ) {
			clean_post_cache( $post_id );
		}
		Services::unit_repo()->forget( array(), $group->ids() );
		Services::question_parser()->forget();
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		if ( null === $unit || UnitType::QUIZ !== $unit->type ) {
			$this->finding( $c, 'quiz_not_created', ImportObject::POST, $group->home );
			return 'skipped';
		}
		$sync = Services::quiz_sync()->sync_post( $group->home, $c->actor );
		$order  = array_keys( $info['questions'] );
		$offset = substr_count( (string) ( $info['contents'][ $group->home ] ?? '' ), '<!-- wp:rooster-lms/question ' ) - count( $order );
		foreach ( $sync['problems'] as $problem ) {
			$this->finding(
				$c,
				'question_problem',
				ImportObject::UNIT,
				$unit_id,
				array(
					'code'  => $problem->code,
					'index' => $problem->index,
					'post'  => (int) ( $order[ $problem->index - $offset ] ?? 0 ),
				)
			);
		}
		$sum['questions_refused'] = ( $sum['questions_refused'] ?? 0 ) + count( $sync['problems'] );
		$sum['questions']         = ( $sum['questions'] ?? 0 ) + (int) $sync['questions'];
		$sum['versions']          = ( $sum['versions'] ?? 0 ) + (int) $sync['versions_created'];
		try {
			Services::quizzes()->update_settings( $unit_id, $info['settings'], $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'quiz_settings_invalid', ImportObject::UNIT, $unit_id, array( 'code' => $e->error->value ) );
		}
		if ( $info['capped'] ) {
			$this->finding( $c, 'time_limit_capped', ImportObject::UNIT, $unit_id );
		}
		$ids = array();
		foreach ( Services::quiz_repo()->questions( $unit_id, false ) as $q ) {
			$ids[ (string) $q['uuid'] ] = (int) $q['id'];
		}
		$author = max( 0, (int) get_post_field( 'post_author', $group->home, 'raw' ) );
		Transaction::run(
			function () use ( $c, $group, $info, $ids, $key, $unit_id, $author ): void {
				foreach ( $info['questions'] as $home => $uuid ) {
					if ( isset( $ids[ $uuid ] ) ) {
						$c->ledger->put( 'question', $group->home . ':' . $home, ImportObject::QUESTION, $ids[ $uuid ], '', LedgerMode::COPIED, null, $c->run->id );
					}
					if ( isset( $ids[ $uuid ], $info['videos'][ $home ] ) ) {
						$media = $this->put_question_video( $c, $ids[ $uuid ], $info['videos'][ $home ], $author );
						if ( $media > 0 ) {
							$c->ledger->put( 'question_video', $group->home . ':' . $home, ImportObject::MEDIA, $media, self::checksum( $info['videos'][ $home ] ), LedgerMode::COPIED, null, $c->run->id );
						}
					}
				}
				$c->ledger->put( 'quiz', $key, ImportObject::UNIT, $unit_id, $info['checksum'], LedgerMode::COPIED, null, $c->run->id );
			}
		);
		return null === $entry ? 'created' : 'updated';
	}

	private function put_question_video( ImportContext $c, int $question_id, array $v, int $author ): int {
		$input = array(
			'kind'          => MediaKind::VIDEO,
			'source'        => (int) $v['source'],
			'attachment_id' => (int) $v['attachment_id'],
			'url'           => (string) $v['url'],
			'embed'         => (string) $v['embed'],
			'ref'           => (string) $v['ref'],
			'poster_id'     => (int) $v['poster'],
		);
		try {
			return Services::media()->set( MediaOwner::QUESTION, $question_id, MediaRole::PRIMARY, $input, $c->actor, $author )->id;
		} catch ( DomainError $e ) {
			$this->finding( $c, 'question_video_refused', ImportObject::QUESTION, $question_id, array( 'reason' => is_string( $e->data['reason'] ?? null ) ? $e->data['reason'] : $e->error->value ) );
			return 0;
		}
	}

	private function place_batch( ImportContext $c, int $after, float $deadline ): ?int {
		$page = Site::page( $this->site->courses(), (string) $after, 25 );
		if ( array() === $page ) {
			return null;
		}
		$placed = 0;
		$last   = null;
		foreach ( $page as $course ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$placed += $this->place( $c, $course );
			$last    = $course->home;
		}
		$this->totals( $c, array( 'placed' => $placed ) );
		return $last;
	}

	private function place( ImportContext $c, Group $course ): int {
		$entry = $this->entry( 'course_group', (string) $course->home );
		if ( null === $entry || null === Services::course_repo()->get( $entry->object_id ) ) {
			return 0;
		}
		$course_id = $entry->object_id;
		$plan      = $this->curriculum( $course );
		$posts     = array();
		$has_quiz  = false;
		foreach ( $plan as $section ) {
			foreach ( $section['materials'] as $m ) {
				$posts[]  = $m['post'];
				$has_quiz = $has_quiz || $m['quiz'];
			}
		}
		if ( ! $has_quiz ) {
			return 0;
		}
		$units    = Site::objects_of( ObjectType::UNIT, $posts );
		$sections = array();
		$placed   = 0;
		$changed  = false;
		foreach ( $plan as $index => $section ) {
			$quiz_units = array();
			foreach ( $section['materials'] as $m ) {
				if ( ! $m['quiz'] ) {
					continue;
				}
				if ( isset( $units[ $m['post'] ] ) ) {
					$quiz_units[] = $units[ $m['post'] ];
				} else {
					$this->finding( $c, 'quiz_not_imported', ImportObject::POST, $m['post'], array( 'course' => $course_id ) );
				}
			}
			$quiz_units = array_values( array_unique( $quiz_units ) );
			$s_entry    = $this->entry( 'section', $section['key'] );
			$section_id = null !== $s_entry && self::section_exists( $s_entry->object_id, $course_id ) ? $s_entry->object_id : 0;
			if ( 0 === $section_id && array() !== $quiz_units ) {
				$section_id = Services::curriculum()->add_section( $course_id, '' !== $section['title'] ? $section['title'] : (string) ( $index + 1 ), $c->actor )->id;
				foreach ( $section['titles'] as $lang => $title ) {
					Services::strings()->set( TextObject::SECTION, $section_id, 'title', (string) $lang, (string) $title, $c->actor );
				}
				$this->put( $c, 'section', $section['key'], ImportObject::SECTION, $section_id, '' );
				$changed = true;
			}
			if ( $section_id > 0 ) {
				$sections[ $index ] = $section_id;
			}
			if ( array() === $quiz_units ) {
				continue;
			}
			$items = Services::curriculum()->add_units( $course_id, $quiz_units, $section_id, $c->actor );
			foreach ( $section['materials'] as $m ) {
				$item = $m['quiz'] ? (int) ( $items[ $units[ $m['post'] ] ?? 0 ] ?? 0 ) : 0;
				if ( $item <= 0 ) {
					continue;
				}
				$key = $m['id'] > 0 ? (string) $m['id'] : $course->home . ':legacy:' . $index . ':' . $m['post'];
				$sum = self::checksum( array( $m['post'], $section_id ) );
				$old = $this->entry( 'quiz_material', $key );
				if ( null === $old || $old->object_id !== $item || $old->checksum !== $sum ) {
					$this->put( $c, 'quiz_material', $key, ImportObject::ITEM, $item, $sum );
					$changed = true;
					$placed += null === $old ? 1 : 0;
				}
			}
		}
		if ( $changed ) {
			$this->layout( $c, $course_id, $plan, $sections, $units );
		}
		return $placed;
	}

	private function layout( ImportContext $c, int $course_id, array $plan, array $sections, array $units ): void {
		$order = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE course_id = %d ORDER BY position, id', Db::table( 'sections' ), $course_id ) );
		$rows  = Db::rows( 'SELECT id, unit_id, section_id, position FROM %i WHERE course_id = %d AND state = 1 ORDER BY position, id', Db::table( 'items' ), $course_id );
		$rank  = array();
		foreach ( $plan as $index => $section ) {
			$sid = $sections[ $index ] ?? 0;
			foreach ( $section['materials'] as $position => $m ) {
				$unit = $units[ $m['post'] ] ?? 0;
				if ( $sid > 0 && $unit > 0 && ! isset( $rank[ $sid ][ $unit ] ) ) {
					$rank[ $sid ][ $unit ] = $position;
				}
			}
		}
		$by = array();
		foreach ( $rows as $row ) {
			$by[ null === $row['section_id'] ? 0 : (int) $row['section_id'] ][] = $row;
		}
		$items = array();
		foreach ( array_merge( array( 0 ), $order ) as $sid ) {
			$list = $by[ $sid ] ?? array();
			usort(
				$list,
				static function ( array $a, array $b ) use ( $rank, $sid ): int {
					$ra = $rank[ $sid ][ (int) $a['unit_id'] ] ?? null;
					$rb = $rank[ $sid ][ (int) $b['unit_id'] ] ?? null;
					return array( null === $ra ? 1 : 0, $ra ?? 0, (int) $a['position'], (int) $a['id'] ) <=> array( null === $rb ? 1 : 0, $rb ?? 0, (int) $b['position'], (int) $b['id'] );
				}
			);
			foreach ( $list as $row ) {
				$items[] = array(
					'item_id'    => (int) $row['id'],
					'section_id' => 0 === $sid ? null : $sid,
				);
			}
		}
		try {
			Services::curriculum()->apply_layout( $course_id, new CurriculumLayout( $order, $items ), $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'quiz_layout_failed', ImportObject::COURSE, $course_id, array( 'code' => $e->error->value ) );
		}
	}

	private function unplaced_findings( ImportContext $c ): void {
		$entries = $this->entries( 'quiz', array_map( static fn( Group $g ): string => (string) $g->home, $this->site->quizzes() ) );
		$units   = array();
		foreach ( $entries as $home => $entry ) {
			$units[ $entry->object_id ] = (int) $home;
		}
		$placed = array();
		foreach ( array_chunk( array_keys( $units ), Reader::CHUNK ) as $chunk ) {
			foreach ( Db::col( 'SELECT DISTINCT unit_id FROM %i WHERE state = 1 AND unit_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Db::table( 'items' ) ), $chunk ) ) as $id ) {
				$placed[ (int) $id ] = true;
			}
		}
		foreach ( $units as $unit_id => $home ) {
			if ( ! isset( $placed[ $unit_id ] ) ) {
				$this->finding( $c, 'quiz_not_in_curriculum', ImportObject::UNIT, $unit_id, array( 'post' => $home ) );
			}
		}
	}

	private function attempt_batch( ImportContext $c, int $after, int $limit, float $deadline ): ?int {
		if ( ! $this->site->has( Schema::USER_QUIZZES ) ) {
			return null;
		}
		$users = array_map( 'intval', Db::col( 'SELECT DISTINCT user_id FROM %i WHERE user_id > %d ORDER BY user_id LIMIT %d', Schema::table( Schema::USER_QUIZZES ), $after, max( 1, min( $limit, 100 ) ) ) );
		if ( array() === $users ) {
			return null;
		}
		$set  = $this->attempt_set( $users );
		$sum  = array();
		$last = null;

		$this->answer_skips = array();
		foreach ( $users as $user ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			foreach ( $set['rows'][ $user ] ?? array() as $row ) {
				foreach ( $this->one_attempt( $c, $row, $set ) as $counter => $n ) {
					$sum[ $counter ] = ( $sum[ $counter ] ?? 0 ) + $n;
				}
			}
			$last = $user;
		}
		foreach ( $sum as $counter => $n ) {
			if ( str_starts_with( (string) $counter, 'archive_' ) && 'archive_unchanged' !== $counter && $n > 0 ) {
				$this->finding(
					$c,
					'attempts_archived',
					ImportObject::ATTEMPT,
					0,
					array(
						'reason' => substr( (string) $counter, 8 ),
						'rows'   => $n,
					)
				);
			}
		}
		foreach ( $this->answer_skips as $quiz => $questions ) {
			foreach ( $questions as $qpost => $n ) {
				$sum['answers_skipped'] = ( $sum['answers_skipped'] ?? 0 ) + $n;
				$this->finding(
					$c,
					'answer_question_missing',
					ImportObject::QUESTION,
					(int) $qpost,
					array(
						'quiz' => (int) $quiz,
						'rows' => $n,
					)
				);
			}
		}
		$this->answer_skips = array();
		$this->totals( $c, $sum );
		return $last;
	}

	private function attempt_set( array $users ): array {
		$rows    = Db::rows( 'SELECT * FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') ORDER BY user_id, user_quiz_id', array_merge( array( Schema::table( Schema::USER_QUIZZES ) ), $users ) );
		$answers = array();
		if ( $this->site->has( Schema::USER_ANSWERS ) ) {
			foreach ( Db::rows( 'SELECT * FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') ORDER BY user_answer_id', array_merge( array( Schema::table( Schema::USER_ANSWERS ) ), $users ) ) as $a ) {
				$answers[ (int) $a['user_id'] . ':' . (int) $a['quiz_id'] . ':' . (int) $a['course_id'] . ':' . (int) $a['attempt_number'] ][] = $a;
			}
		}
		$exists  = Reader::existing_users( $users );
		$units   = Site::objects_of( ObjectType::UNIT, array_map( static fn( array $r ): int => (int) $r['quiz_id'], $rows ) );
		$courses = Site::objects_of( ObjectType::COURSE, array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) );
		$quizzes = Services::unit_repo()->get_many( Reader::ids( array_values( $units ) ) );
		$units   = array_filter( $units, static fn( int $unit ): bool => isset( $quizzes[ $unit ] ) && UnitType::QUIZ === $quizzes[ $unit ]->type );
		$u_ids   = Reader::ids( array_values( $units ) );
		$c_ids   = Reader::ids( array_values( $courses ) );
		$items   = array();
		$enrol   = array();
		if ( array() !== $u_ids && array() !== $c_ids ) {
			foreach ( Db::rows( 'SELECT id, course_id, unit_id FROM %i WHERE state = 1 AND course_id IN (' . implode( ',', array_fill( 0, count( $c_ids ), '%d' ) ) . ') AND unit_id IN (' . implode( ',', array_fill( 0, count( $u_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'items' ) ), $c_ids, $u_ids ) ) as $row ) {
				$items[ (int) $row['course_id'] . ':' . (int) $row['unit_id'] ] = (int) $row['id'];
			}
		}
		if ( array() !== $c_ids ) {
			foreach ( Db::rows( 'SELECT user_id, course_id, cycle FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') AND course_id IN (' . implode( ',', array_fill( 0, count( $c_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'enrolments' ) ), $users, $c_ids ) ) as $row ) {
				$enrol[ (int) $row['user_id'] . ':' . (int) $row['course_id'] ] = max( 1, (int) $row['cycle'] );
			}
		}
		$pinned  = array();
		$options = array();
		$qids    = array();
		foreach ( $u_ids as $unit_id ) {
			foreach ( Services::quiz_repo()->questions( $unit_id, true ) as $q ) {
				$pinned[ $unit_id ][ (string) $q['uuid'] ] = array( 'id' => (int) $q['id'] );
				$qids[]                                    = (int) $q['id'];
			}
		}
		if ( array() !== $qids ) {
			$versions = array();
			foreach ( Db::rows( 'SELECT id, question_id, points, answer_key FROM %i WHERE version_no = 1 AND question_id IN (' . implode( ',', array_fill( 0, count( $qids ), '%d' ) ) . ')', array_merge( array( Db::table( 'question_versions' ) ), $qids ) ) as $row ) {
				$versions[ (int) $row['question_id'] ] = array(
					'version' => (int) $row['id'],
					'points'  => (float) $row['points'],
					'key'     => QuestionKey::from_json( (string) $row['answer_key'] ),
				);
			}
			foreach ( Db::rows( 'SELECT question_id, uuid FROM %i WHERE question_id IN (' . implode( ',', array_fill( 0, count( $qids ), '%d' ) ) . ')', array_merge( array( Db::table( 'question_options' ) ), $qids ) ) as $row ) {
				$options[ (int) $row['question_id'] ][ (string) $row['uuid'] ] = true;
			}
			foreach ( $pinned as $unit_id => $list ) {
				foreach ( $list as $uuid => $q ) {
					if ( isset( $versions[ $q['id'] ] ) ) {
						$pinned[ $unit_id ][ $uuid ] = $q + $versions[ $q['id'] ];
					} else {
						unset( $pinned[ $unit_id ][ $uuid ] );
					}
				}
			}
		}
		$qposts = array();
		foreach ( $answers as $list ) {
			foreach ( $list as $a ) {
				$qposts[] = (int) $a['question_id'];
			}
		}
		$langs = array();
		foreach ( $this->site->quizzes() as $group ) {
			foreach ( $group->members as $lang => $post_id ) {
				$langs[ $post_id ] = (string) $lang;
			}
		}
		$by_user = array();
		$ms_no   = array();
		$no      = array();
		foreach ( $rows as $row ) {
			$user          = (int) $row['user_id'];
			$k             = $user . ':' . (int) $row['quiz_id'] . ':' . (int) $row['course_id'];
			$ms_no[ $k ]   = ( $ms_no[ $k ] ?? 0 ) + 1;
			$row['_ms_no'] = $ms_no[ $k ];
			$unit          = $units[ (int) $row['quiz_id'] ] ?? 0;
			$course        = $courses[ (int) $row['course_id'] ] ?? 0;
			$item          = $items[ $course . ':' . $unit ] ?? 0;
			$reason        = '';
			if ( ! isset( $exists[ $user ] ) ) {
				$reason = 'deleted_user';
			} elseif ( $unit <= 0 ) {
				$reason = 'quiz_missing';
			} elseif ( $course <= 0 ) {
				$reason = 'course_missing';
			} elseif ( $item <= 0 ) {
				$reason = 'not_placed';
			} elseif ( ! isset( $enrol[ $user . ':' . $course ] ) ) {
				$reason = 'not_enrolled';
			}
			$row['_map'] = array(
				'user'   => isset( $exists[ $user ] ) ? $user : 0,
				'unit'   => $unit,
				'course' => $course,
				'item'   => $item,
				'cycle'  => (int) ( $enrol[ $user . ':' . $course ] ?? 0 ),
				'reason' => $reason,
			);
			if ( '' === $reason ) {
				$n            = $user . ':' . $item;
				$no[ $n ]     = ( $no[ $n ] ?? 0 ) + 1;
				$row['_map'] += array( 'no' => $no[ $n ] );
			}
			$by_user[ $user ][] = $row;
		}
		return array(
			'rows'    => $by_user,
			'answers' => $answers,
			'pinned'  => $pinned,
			'options' => $options,
			'qdata'   => self::question_data( $qposts ),
			'langs'   => $langs,
		);
	}

	private function one_attempt( ImportContext $c, array $row, array $set ): array {
		$id      = (int) $row['user_quiz_id'];
		$key     = (string) $id;
		$map     = $row['_map'];
		$answers = $set['answers'][ (int) $row['user_id'] . ':' . (int) $row['quiz_id'] . ':' . (int) $row['course_id'] . ':' . (int) $row['_ms_no'] ] ?? array();
		$source  = $row;
		unset( $source['_ms_no'], $source['_map'] );
		$check = self::checksum( array( $source, $answers, $map, array_map( static fn( array $q ): int => (int) $q['version'], $set['pinned'][ $map['unit'] ] ?? array() ) ) );
		$entry = $this->entry( 'quiz_attempt', $key );
		$token = md5( 'ms:uq:' . $id );
		$known = self::attempt_by_token( $token );
		if ( '' !== $map['reason'] ) {
			if ( null !== $known ) {
				return array( 'attempts_kept' => 1 );
			}
			if ( null !== $entry && ImportObject::ARCHIVE === $entry->object_type && $entry->checksum === $check ) {
				return array( 'archive_unchanged' => 1 );
			}
			$payload = array(
				'reason'  => $map['reason'],
				'row'     => $source,
				'answers' => $answers,
			);
			Transaction::run(
				static function () use ( $c, $key, $id, $map, $payload, $check ): void {
					Services::archive()->put( $c->run->id, Schema::SOURCE, Schema::USER_QUIZZES, $key, $map['user'], $map['course'], ArchiveRepository::ORPHAN, $payload );
					$c->ledger->put( 'quiz_attempt', $key, ImportObject::ARCHIVE, $id, $check, LedgerMode::COPIED, null, $c->run->id );
				}
			);
			return array(
				'archived'                  => 1,
				'archive_' . $map['reason'] => 1,
			);
		}
		if ( null !== $entry && ImportObject::ATTEMPT === $entry->object_type && $entry->checksum === $check && null !== $known ) {
			return array( 'attempts_unchanged' => 1 );
		}
		$out = $this->write_attempt( $c, $row, $map, $answers, $set, $token, $check, $key );
		return $out;
	}

	private function write_attempt( ImportContext $c, array $row, array $map, array $answers, array $set, string $token, string $check, string $key ): array {
		$pinned = $set['pinned'][ $map['unit'] ] ?? array();
		$qindex = $this->question_index();
		$at     = self::utc( $row['created_at'] ?? null );
		$date   = $at ?? (string) ( $c->run->started_at ?? Clock::now() );
		$pct    = round( max( 0.0, min( 100.0, (float) $row['progress'] ) ), 2 );
		$result = match ( strtolower( trim( (string) $row['status'] ) ) ) {
			'passed' => QuizResult::PASSED,
			'failed' => QuizResult::FAILED,
			default => Services::quizzes()->settings( $map['unit'] )->result_of( $pct ),
		};
		$max = 0.0;
		foreach ( $pinned as $q ) {
			$max += (float) $q['points'];
		}
		$points    = round( $max * $pct / 100, 2 );
		$lang      = Language::normalize( (string) ( $set['langs'][ (int) $row['quiz_id'] ] ?? '' ) );
		$rows      = array();
		$ambiguous = array();
		foreach ( $answers as $a ) {
			$qpost = (int) $a['question_id'];
			$home  = isset( $qindex[ $qpost ] ) ? $qindex[ $qpost ]->home : $qpost;
			$q     = $pinned[ QuizUuid::question( $home ) ] ?? null;
			if ( null === $q ) {
				$this->answer_skips[ (int) $row['quiz_id'] ][ $qpost ] = ( $this->answer_skips[ (int) $row['quiz_id'] ][ $qpost ] ?? 0 ) + 1;
				continue;
			}
			if ( isset( $rows[ $q['id'] ] ) ) {
				continue;
			}
			$labels   = array();
			$targets  = array();
			$is_match = QuestionType::MATCH === $q['key']->type;
			$images   = 'image_match' === strtolower( (string) ( $set['qdata'][ $qpost ]['type'] ?? '' ) );
			foreach ( $set['qdata'][ $qpost ]['answers'] ?? array() as $answer ) {
				$labels[] = (string) ( $answer[ $is_match ? 'question' : 'text' ] ?? '' );
				$url      = is_array( $answer['text_image'] ?? null ) ? (string) ( $answer['text_image']['url'] ?? '' ) : '';
				$targets[] = (string) ( $answer['text'] ?? '' ) . ( $images && '' !== $url ? '|' . $url : '' );
			}
			$amb      = false;
			$response = self::response( $q['key'], $home, (string) $a['user_answer'], $labels, $set['options'][ $q['id'] ] ?? array(), $amb, $targets, (string) ( $a['questions_order'] ?? '' ), 1 === (int) $a['correct_answer'] );
			if ( $amb ) {
				$ambiguous[] = $qpost;
			}
			$right            = 1 === (int) $a['correct_answer'];
			$rows[ $q['id'] ] = array( $q['version'], (string) wp_json_encode( $response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), $right ? AnswerVerdict::CORRECT : AnswerVerdict::WRONG, $right ? (float) $q['points'] : 0.0 );
		}
		foreach ( $pinned as $q ) {
			if ( ! isset( $rows[ $q['id'] ] ) ) {
				$rows[ $q['id'] ] = array( $q['version'], '{"imported":1}', AnswerVerdict::WRONG, 0.0 );
			}
		}
		$pass    = AttemptRule::consistent_pass( Services::quizzes()->settings( $map['unit'] )->pass_percent, $result, (float) $pct );
		$created = (bool) Transaction::run(
			static function () use ( $c, $map, $rows, $token, $check, $key, $date, $pct, $result, $max, $points, $lang, $pass ): bool {
				global $wpdb;
				$user = (int) $map['user'];
				Services::people()->lock( $user );
				if ( QuizResult::PASSED === $result ) {
					Services::progress()->import_progress( $user, (int) $map['course'], new ImportedProgress( ProgressStatus::NOT_STARTED, 0, null, null, array( (int) $map['item'] => $date ), 0 ), $c->actor );
				}
				$existing = Db::row( 'SELECT id FROM %i WHERE token = %s FOR UPDATE', Db::table( 'attempts' ), $token );
				$created  = null === $existing;
				if ( null !== $existing ) {
					$attempt_id = (int) $existing['id'];
					Db::query(

							'UPDATE %i SET lang = %s, status = %d, started_at = %s, submitted_at = %s, points = %f, max_points = %f, score_pct = %f, result = %d, graded_at = %s, pass_percent = NULLIF(%d, -1) WHERE id = %d',
							Db::table( 'attempts' ),
							$lang,
							AttemptStatus::GRADED->value,
							$date,
							$date,
							$points,
							$max,
							$pct,
							$result->value,
							$date,
							$pass ?? -1,
							$attempt_id

					);
				} else {
					$taken = array_map( 'intval', Db::col( 'SELECT attempt_no FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d ORDER BY attempt_no FOR UPDATE', Db::table( 'attempts' ), $user, (int) $map['item'], (int) $map['cycle'] ) );
					$no    = (int) ( $map['no'] ?? 1 );
					if ( in_array( $no, $taken, true ) ) {
						$no = max( $taken ) + 1;
					}
					Db::query(

							'INSERT INTO %i (user_id, item_id, unit_id, course_id, cycle, attempt_no, token, lang, status, started_at, submitted_at, points, max_points, score_pct, result, graded_at, mode, pass_percent) VALUES (%d, %d, %d, %d, %d, %d, %s, %s, %d, %s, %s, %f, %f, %f, %d, %s, 1, NULLIF(%d, -1))',
							Db::table( 'attempts' ),
							$user,
							(int) $map['item'],
							(int) $map['unit'],
							(int) $map['course'],
							(int) $map['cycle'],
							$no,
							$token,
							$lang,
							AttemptStatus::GRADED->value,
							$date,
							$date,
							$points,
							$max,
							$pct,
							$result->value,
							$date,
							$pass ?? -1

					);
					$attempt_id = Db::insert_id();
				}
				if ( array() !== $rows ) {
					$values = array();
					foreach ( $rows as $question_id => $answer ) {
						$values[] = SqlPart::of( '(%d, %d, %d, %s, %d, %f, 0, %s, 1)', $attempt_id, (int) $question_id, (int) $answer[0], $answer[1], $answer[2]->value, $answer[3], $date );
					}
					Db::query(
						SqlPart::of( 'INSERT INTO %i (attempt_id, question_id, version_id, response, verdict, points, graded_by, graded_at, flags) VALUES ', Db::table( 'attempt_answers' ) )->add( SqlPart::join( ', ', $values )->add( ' ON DUPLICATE KEY UPDATE version_id = VALUES(version_id), response = VALUES(response), verdict = VALUES(verdict), points = VALUES(points), graded_at = VALUES(graded_at), flags = flags | 1' ) )
					);
					if ( ! $created ) {
						$keep = array_map( 'intval', array_keys( $rows ) );
						Db::query( 'DELETE FROM %i WHERE attempt_id = %d AND question_id NOT IN (' . implode( ',', array_fill( 0, count( $keep ), '%d' ) ) . ')', array_merge( array( Db::table( 'attempt_answers' ), $attempt_id ), $keep ) );
					}
				}
				if ( $created ) {
					( new EventWriter() )->record(
						new Event( Verb::ATTEMPT_SUBMITTED, $c->actor, $user, (int) $map['course'], (int) $map['item'], 0, (int) $map['cycle'], $pct, $attempt_id, $date ),
						new Event( QuizResult::PASSED === $result ? Verb::PASSED : Verb::FAILED, $c->actor, $user, (int) $map['course'], (int) $map['item'], 0, (int) $map['cycle'], $pct, $attempt_id, $date )
					);
				}
				Services::archive()->delete_key( Schema::SOURCE, Schema::USER_QUIZZES, $key );
				$c->ledger->put( 'quiz_attempt', $key, ImportObject::ATTEMPT, $attempt_id, $check, LedgerMode::COPIED, null, $c->run->id );
				return $created;
			}
		);
		foreach ( array_unique( $ambiguous ) as $qpost ) {
			$this->finding( $c, 'gap_answer_ambiguous', ImportObject::ATTEMPT, (int) $row['user_quiz_id'], array( 'question' => $qpost ) );
		}
		$out = array( $created ? 'attempts_created' : 'attempts_updated' => 1 );
		if ( null === $at ) {
			$out['no_date'] = 1;
		}
		if ( QuizResult::PASSED === $result ) {
			$out['completed_items'] = 1;
		}
		return $out;
	}

	public static function gap_word( string $typed, array $gap, array $words, ?FoldOptions $fold ): string {
		if ( array() === $words || null !== ( $gap['number'] ?? null ) || '' === trim( $typed ) ) {
			return $typed;
		}
		$fold ??= FoldOptions::from_array( array() );
		foreach ( $words as $word ) {
			if ( Normaliser::equivalent( $typed, $word, $fold ) ) {
				return $word;
			}
		}
		return $typed;
	}

	public static function response( QuestionKey $key, int $home, string $stored, array $labels, array $options, bool &$ambiguous, array $targets = array(), string $order = '', ?bool $right = null ): array {
		$out   = array(
			'raw'      => $stored,
			'imported' => 1,
		);
		$known = static fn( int $index ): bool => isset( $options[ QuizUuid::option( $home, $index ) ] );
		switch ( $key->type ) {
			case QuestionType::SINGLE:
			case QuestionType::TRUE_FALSE:
				$index = QuizDecoder::single( $stored, $labels );
				if ( null !== $index && $known( $index ) ) {
					$out['o'] = QuizUuid::option( $home, $index );
				} elseif ( null !== $right && '' !== trim( $stored ) ) {
					$near = QuizDecoder::near( $stored, $labels );
					if ( null !== $near && $known( $near ) && in_array( QuizUuid::option( $home, $near ), $key->correct, true ) === $right ) {
						$out['o']      = QuizUuid::option( $home, $near );
						$out['approx'] = 1;
					}
				}
				break;
			case QuestionType::MULTIPLE:
				$list = QuizDecoder::multiple( $stored, $labels );
				if ( null !== $list && count( array_filter( $list, $known ) ) === count( $list ) ) {
					$out['o'] = array_map( static fn( int $i ): string => QuizUuid::option( $home, $i ), $list );
				} elseif ( null !== $right && '' !== trim( $stored ) ) {
					$near = QuizDecoder::near_multiple( $stored, $labels );
					if ( null !== $near && count( array_filter( $near, $known ) ) === count( $near ) ) {
						$chosen = array_map( static fn( int $i ): string => QuizUuid::option( $home, $i ), $near );
						$sorted = $chosen;
						$keyset = $key->correct;
						sort( $sorted );
						sort( $keyset );
						if ( ( $sorted === $keyset ) === $right ) {
							$out['o']      = $chosen;
							$out['approx'] = 1;
						}
					}
				}
				break;
			case QuestionType::ORDER:
				$list = QuizDecoder::sequence( $stored, $labels );
				if ( null !== $list && count( array_filter( $list, $known ) ) === count( $list ) ) {
					$out['o'] = array_map( static fn( int $i ): string => QuizUuid::option( $home, $i ), $list );
				}
				break;
			case QuestionType::GAPS:
				$parts = QuizDecoder::gaps( $stored, count( $key->gaps ) );
				if ( null === $parts ) {
					$ambiguous = '' !== trim( $stored );
					break;
				}
				$g     = array();
				$words = QuestionParser::gap_choices( array( 'gaps' => $key->gaps ) );
				foreach ( array_values( $key->gaps ) as $i => $gap ) {
					$text = self::gap_word( (string) $parts[ $i ], $gap, $words, $key->fold );
					$own = (string) ( $gap['answers'][0] ?? '' );
					if ( true === $right && '' !== trim( $text ) && ! in_array( $text, $words, true ) && in_array( $own, $words, true ) && null === ( $gap['number'] ?? null ) ) {
						$text = $own;
					}
					$g[ (string) $gap['uuid'] ] = $text;
				}
				$out['g'] = $g;
				break;
			case QuestionType::SHORT:
				$out['t'] = QuizDecoder::text( $stored );
				break;
			case QuestionType::MATCH:
				$pairs = QuizDecoder::pairs( $stored, $labels, $targets, $order );
				if ( null === $pairs ) {
					$ambiguous = '' !== trim( $stored );
					break;
				}
				$m = array();
				foreach ( $pairs as $left => $right ) {
					if ( null !== $right && $known( $left ) ) {
						$m[ QuizUuid::option( $home, $left ) ] = QuizUuid::target( $home, $right );
					}
				}
				if ( array() !== $m ) {
					$out['m'] = $m;
				}
				break;
			default:
				break;
		}
		return $out;
	}

	private const REDECODE = 3;

	public static function redecode_answers( int $limit = 500 ): array {
		global $wpdb;
		$limit = max( 1, min( 2000, $limit ) );
		$types = array( QuestionType::SINGLE->value, QuestionType::TRUE_FALSE->value, QuestionType::MULTIPLE->value, QuestionType::ORDER->value, QuestionType::MATCH->value );
		$where = SqlPart::of(
			'a.response LIKE %s AND a.response NOT LIKE %s AND a.response NOT LIKE %s AND a.response NOT LIKE %s AND q.qtype IN (' . implode( ',', array_fill( 0, count( $types ), '%d' ) ) . ')',
			array_merge( array( '%"imported":1%', '%"o":%', '%"m":%', '%"redecoded":' . self::REDECODE . '%' ), $types )
		);
		$rows  = Db::rows( SqlPart::of( 'SELECT a.attempt_id, a.question_id, a.version_id, a.verdict, a.response, q.uuid, q.qtype FROM %i a JOIN %i q ON q.id = a.question_id WHERE ', Db::table( 'attempt_answers' ), Db::table( 'questions' ) )->add( $where )->add( SqlPart::of( ' ORDER BY a.attempt_id, a.question_id LIMIT %d', $limit ) ) );
		$fixed = 0;
		if ( array() !== $rows ) {
			$qids     = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['question_id'], $rows ) ) );
			$vids     = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['version_id'], $rows ) ) );
			$keys     = array();
			$options  = array();
			$posts    = array();
			foreach ( Db::rows( 'SELECT id, answer_key FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $vids ), '%d' ) ) . ')', array_merge( array( Db::table( 'question_versions' ) ), $vids ) ) as $v ) {
				$keys[ (int) $v['id'] ] = QuestionKey::from_json( (string) $v['answer_key'] );
			}
			foreach ( Db::rows( 'SELECT question_id, uuid FROM %i WHERE question_id IN (' . implode( ',', array_fill( 0, count( $qids ), '%d' ) ) . ')', array_merge( array( Db::table( 'question_options' ) ), $qids ) ) as $o ) {
				$options[ (int) $o['question_id'] ][ (string) $o['uuid'] ] = true;
			}
			foreach ( Db::rows( 'SELECT source_key, object_id FROM %i WHERE source_lms = %s AND source_type = %s AND object_id IN (' . implode( ',', array_fill( 0, count( $qids ), '%d' ) ) . ')', array_merge( array( Db::table( 'import_map' ), 'masterstudy', 'question' ), $qids ) ) as $m ) {
				$parts = explode( ':', (string) $m['source_key'] );
				$post  = (int) end( $parts );
				if ( $post > 0 ) {
					$posts[ (int) $m['object_id'] ][ $post ] = $post;
				}
			}
			$all   = array();
			foreach ( $posts as $list ) {
				$all = array_merge( $all, array_values( $list ) );
			}
			$qdata = array() === $all ? array() : self::question_data( array_values( array_unique( $all ) ) );
			foreach ( $rows as $row ) {
				$qid      = (int) $row['question_id'];
				$key      = $keys[ (int) $row['version_id'] ] ?? null;
				$response = json_decode( (string) $row['response'], true );
				if ( null === $key || ! is_array( $response ) || ! isset( $response['raw'] ) ) {
					$response = is_array( $response ) ? $response : array();
					$key      = null;
				}
				$decoded = null;
				foreach ( null === $key ? array() : ( $posts[ $qid ] ?? array() ) as $post ) {
					if ( QuizUuid::question( $post ) !== (string) $row['uuid'] ) {
						continue;
					}
					$is_match = QuestionType::MATCH === $key->type;
					$labels   = array();
					$targets  = array();
					foreach ( $qdata[ $post ]['answers'] ?? array() as $answer ) {
						$labels[]  = (string) ( $answer[ $is_match ? 'question' : 'text' ] ?? '' );
						$targets[] = (string) ( $answer['text'] ?? '' );
					}
					$amb  = false;
					$verdict = (int) $row['verdict'];
					$right   = AnswerVerdict::CORRECT->value === $verdict ? true : ( AnswerVerdict::WRONG->value === $verdict ? false : null );
					$next    = self::response( $key, $post, (string) $response['raw'], $labels, $options[ $qid ] ?? array(), $amb, $targets, '', $right );
					if ( isset( $next['o'] ) || isset( $next['m'] ) ) {
						$decoded = $next;
					}
					break;
				}
				$store = null !== $decoded ? $decoded + array( 'redecoded' => self::REDECODE ) : array( 'redecoded' => self::REDECODE ) + $response;
				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, one row.
					Db::table( 'attempt_answers' ),
					array( 'response' => (string) wp_json_encode( $store, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ),
					array(
						'attempt_id'  => (int) $row['attempt_id'],
						'question_id' => $qid,
					)
				);
				if ( null !== $decoded ) {
					++$fixed;
				}
			}
		}
		$left = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i a JOIN %i q ON q.id = a.question_id WHERE ', Db::table( 'attempt_answers' ), Db::table( 'questions' ) )->add( $where ) );
		return array(
			'checked' => count( $rows ),
			'fixed'   => $fixed,
			'left'    => $left,
		);
	}

	private static function attempt_by_token( string $token ): ?int {
		$id = Db::value( 'SELECT id FROM %i WHERE token = %s', Db::table( 'attempts' ), $token );
		return null === $id ? null : (int) $id;
	}

	public static function utc( $local ): ?string {
		$local = is_scalar( $local ) ? trim( (string) $local ) : '';
		if ( '' === $local || str_starts_with( $local, '0000-00-00' ) ) {
			return null;
		}
		try {
			$at = new \DateTimeImmutable( $local, wp_timezone() );
		} catch ( \Exception $e ) {
			return null;
		}
		return $at->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	private function put( ImportContext $c, string $type, string $key, ImportObject $kind, int $object_id, string $sum ): void {
		Transaction::run(
			static function () use ( $c, $type, $key, $kind, $object_id, $sum ): void {
				$c->ledger->put( $type, $key, $kind, $object_id, $sum, LedgerMode::COPIED, null, $c->run->id );
			}
		);
	}

	private static function section_exists( int $section_id, int $course_id ): bool {
		return null !== Db::value( 'SELECT id FROM %i WHERE id = %d AND course_id = %d', Db::table( 'sections' ), $section_id, $course_id );
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::MEDIA,
					$cur,
					$deadline,
					static function ( array $entries ): array {
					$ids = array();
						foreach ( $entries as $entry ) {
							if ( 'question_video' === $entry->source_type ) {
								$ids[] = $entry->object_id;
							}
						}
						if ( array() !== $ids ) {
							Db::query( 'DELETE FROM %i WHERE owner_type = 3 AND id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'media' ) ), $ids ) );
						}
						return $ids;
					},
					200
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::ATTEMPT,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = array();
						foreach ( $entries as $entry ) {
							if ( 'quiz_attempt' === $entry->source_type ) {
								$ids[] = $entry->object_id;
							}
						}
						self::delete_attempts( $ids );
						return $ids;
					},
					200
				),
				static function ( array $cur ) use ( $c, $deadline ): ?array {
					do {
						$n = Services::archive()->delete_run_table( $c->run->id, Schema::SOURCE, Schema::USER_QUIZZES, 500 ) + $c->ledger->forget_type( $c->run->id, 'quiz_attempt', 1000 );
						if ( 0 === $n ) {
							return null;
						}
					} while ( self::in_time( $deadline ) );
					return $cur + array( 'more' => 1 );
				},
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::UNIT,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = array();
						foreach ( $entries as $entry ) {
							if ( 'quiz' === $entry->source_type ) {
								$ids[] = $entry->object_id;
							}
						}
						self::delete_quizzes( $ids );
						return $ids;
					},
					20
				),
				static function ( array $cur ) use ( $c, $deadline ): ?array {
					do {
						$n = $c->ledger->forget_type( $c->run->id, 'quiz_material', 1000 ) + $c->ledger->forget_type( $c->run->id, 'question', 1000 );
						if ( 0 === $n ) {
							return null;
						}
					} while ( self::in_time( $deadline ) );
					return $cur + array( 'more' => 1 );
				},
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::POST,
					$cur,
					$deadline,
					static fn( array $entries ): array => CoursesStep::restore_posts( $entries, Schema::QUIZ, PostTypes::QUIZ, array() ),
					100
				),
			)
		);
	}

	public static function delete_attempts( array $attempt_ids ): void {
		$attempt_ids = Reader::ids( $attempt_ids );
		if ( array() === $attempt_ids ) {
			return;
		}
		Transaction::run(
			static function () use ( $attempt_ids ): void {
			$rows = Db::rows( 'SELECT id, user_id, course_id FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $attempt_ids ), '%d' ) ) . ') ORDER BY id FOR UPDATE', array_merge( array( Db::table( 'attempts' ) ), $attempt_ids ) );
				self::delete_attempt_rows( $rows );
			}
		);
	}

	public static function delete_quizzes( array $unit_ids ): void {
		$unit_ids = Reader::ids( $unit_ids );
		if ( array() === $unit_ids ) {
			return;
		}
		Transaction::run(
			static function () use ( $unit_ids ): void {
			$rows = Db::rows( 'SELECT id, user_id, course_id FROM %i WHERE unit_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ') ORDER BY id FOR UPDATE', array_merge( array( Db::table( 'attempts' ) ), $unit_ids ) );
				self::delete_attempt_rows( $rows );
				Db::query( 'DELETE FROM %i WHERE unit_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'regrades' ) ), $unit_ids ) );
				$questions = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE unit_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ') ORDER BY id FOR UPDATE', array_merge( array( Db::table( 'questions' ) ), $unit_ids ) ) );
				if ( array() !== $questions ) {
					Db::query( 'DELETE s FROM %i s JOIN %i v ON v.id = s.version_id WHERE v.question_id IN (' . implode( ',', array_fill( 0, count( $questions ), '%d' ) ) . ')', array_merge( array( Db::table( 'question_snapshots' ), Db::table( 'question_versions' ) ), $questions ) );
					foreach ( array( 'question_options', 'question_versions' ) as $table ) {
						Db::query( 'DELETE FROM %i WHERE question_id IN (' . implode( ',', array_fill( 0, count( $questions ), '%d' ) ) . ')', array_merge( array( Db::table( $table ) ), $questions ) );
					}
					Db::query( 'DELETE FROM %i WHERE user_id = 0 AND course_id = 0 AND verb IN (%d, %d) AND ref_id IN (' . implode( ',', array_fill( 0, count( $questions ), '%d' ) ) . ')', array_merge( array( Db::table( 'events' ), Verb::QUESTION_VERSIONED->value, Verb::QUESTION_REWORDED->value ), $questions ) );
				}
				Db::query( 'DELETE FROM %i WHERE user_id = 0 AND course_id = 0 AND verb = %d AND ref_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'events' ), Verb::QUIZ_RULES_CHANGED->value ), $unit_ids ) );
				Db::query( 'DELETE FROM %i WHERE unit_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'questions' ) ), $unit_ids ) );
				\RoosterLMS\Domain\Uses::questions_deleted( $questions );
			}
		);
		LessonsStep::delete_units( $unit_ids );
		Services::quiz_repo()->forget();
		Services::quizzes()->forget();
		Services::question_parser()->forget();
	}

	private static function delete_attempt_rows( array $rows ): void {
		if ( array() === $rows ) {
			return;
		}
		$ids   = array_map( static fn( array $r ): int => (int) $r['id'], $rows );
		$verbs = array_map( static fn( Verb $v ): int => $v->value, self::ATTEMPT_VERBS );
		foreach ( array( 'attempt_answers', 'regrades' ) as $table ) {
			Db::query( 'DELETE FROM %i WHERE attempt_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( $table ) ), $ids ) );
		}
		Services::feedback()->delete_for_attempts( $ids );
		foreach ( $rows as $row ) {
			Db::query( 'DELETE FROM %i WHERE user_id = %d AND course_id = %d AND ref_id = %d AND verb IN (' . implode( ',', array_fill( 0, count( $verbs ), '%d' ) ) . ')', array_merge( array( Db::table( 'events' ), (int) $row['user_id'], (int) $row['course_id'], (int) $row['id'] ), $verbs ) );
		}
		Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'attempts' ) ), $ids ) );
	}
}
