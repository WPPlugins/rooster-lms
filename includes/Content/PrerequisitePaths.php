<?php

namespace RoosterLMS\Content;

use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\AccessReason;
use RoosterLMS\Enrolment\Enrolment;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Progress\ProgressSnapshot;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class PrerequisitePaths {

	public const MAX_NODES = 200;

	public const MAX_CHAIN = 200;

	public const GRAPH_LIMIT = 10000;

	public const FALLBACK_LEVELS = 16;

	private const LOCKS = array( AccessReason::LOCKED_PREREQUISITE, AccessReason::LOCKED_SEQUENCE, AccessReason::LOCKED_DATE );

	private array $paths = array();

	private array $items = array();

	private ?array $cycles = null;

	private array $active_edges = array();

	public function for_course( int $user_id, int $course_id, string $lang = '' ): PrereqPath {
		$lang = '' !== $lang ? $lang : Switcher::current();
		$key  = $user_id . ':' . $course_id . ':' . $lang;
		if ( isset( $this->paths[ $key ] ) ) {
			return $this->paths[ $key ];
		}
		if ( $user_id <= 0 ) {
			$this->paths[ $key ] = self::guest( $course_id, $lang );
		} elseif ( ! $this->root_locked( $user_id, $course_id ) ) {
			$this->paths[ $key ] = self::open( $course_id, $user_id, $lang );
		} else {
			$this->build( $user_id, array( $course_id ), $lang );
		}
		return $this->paths[ $key ];
	}

	public function for_courses( int $user_id, array $course_ids, string $lang = '' ): array {
		$lang       = '' !== $lang ? $lang : Switcher::current();
		$course_ids = CourseRepository::ids( $course_ids );
		$todo       = array();
		foreach ( $course_ids as $id ) {
			if ( ! isset( $this->paths[ $user_id . ':' . $id . ':' . $lang ] ) ) {
				$todo[] = $id;
			}
		}
		if ( array() !== $todo && $user_id <= 0 ) {
			$with = array();
			foreach ( Services::course_repo()->get_many( $todo ) as $id => $course ) {
				if ( $course->prereq_count > 0 ) {
					$with[] = (int) $id;
				}
			}
			if ( array() !== $with ) {
				Services::prerequisite_repo()->status_many( 0, $with );
			}
			foreach ( $todo as $id ) {
				$this->paths[ '0:' . $id . ':' . $lang ] = self::guest( $id, $lang );
			}
		} elseif ( array() !== $todo ) {
			list( $adjacency ) = $this->adjacency( $todo );
			$roots             = array();
			foreach ( $todo as $id ) {
				if ( array() !== ( $adjacency[ $id ] ?? array() ) ) {
					$roots[] = $id;
				} else {
					$this->paths[ $user_id . ':' . $id . ':' . $lang ] = self::open( $id, $user_id, $lang );
				}
			}
			if ( array() !== $roots ) {
				list( $closure ) = self::closure( $roots, $adjacency );
				Services::prerequisite_repo()->facts( $user_id, array_merge( $roots, $closure ) );
				$locked = array();
				foreach ( $roots as $id ) {
					if ( $this->root_locked( $user_id, $id ) ) {
						$locked[] = $id;
					} else {
						$this->paths[ $user_id . ':' . $id . ':' . $lang ] = self::open( $id, $user_id, $lang );
					}
				}
				if ( array() !== $locked ) {
					$this->build( $user_id, $locked, $lang );
				}
			}
		}
		$out = array();
		foreach ( $course_ids as $id ) {
			$out[ $id ] = $this->paths[ $user_id . ':' . $id . ':' . $lang ];
		}
		return $out;
	}

	public function for_item( int $user_id, int $item_id, string $lang = '' ): UnlockExplanation {
		$lang = '' !== $lang ? $lang : Switcher::current();
		return $this->explain( $user_id, $item_id, $lang, 0 );
	}

	public function cycles(): array {
		if ( null === $this->cycles ) {
			$this->active_edges = Services::prerequisite_repo()->active_edges();
			$nodes              = array_keys( $this->active_edges );
			foreach ( $this->active_edges as $list ) {
				foreach ( $list as $id ) {
					$nodes[] = $id;
				}
			}
			$nodes = array_values( array_unique( array_map( 'intval', $nodes ) ) );
			sort( $nodes );
			$loops = self::cyclic_components( $nodes, $this->active_edges );
			usort( $loops, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
			$this->cycles = $loops;
		}
		return $this->cycles;
	}

	private static function cyclic_components( array $nodes, array $children ): array {
		$out = array();
		foreach ( self::components( $nodes, $children ) as $component ) {
			if ( count( $component ) > 1 || in_array( $component[0], $children[ $component[0] ] ?? array(), true ) ) {
				sort( $component );
				$out[] = $component;
			}
		}
		return $out;
	}

	public function cycle_through( int $course_id ): array {
		$component = null;
		foreach ( $this->cycles() as $cycle ) {
			if ( in_array( $course_id, $cycle, true ) ) {
				$component = array_fill_keys( $cycle, true );
				break;
			}
		}
		if ( null === $component ) {
			return array();
		}
		$from  = array();
		$queue = array( $course_id );
		for ( $i = 0; isset( $queue[ $i ] ); $i++ ) {
			$u = $queue[ $i ];
			foreach ( $this->active_edges[ $u ] ?? array() as $v ) {
				if ( ! isset( $component[ $v ] ) ) {
					continue;
				}
				if ( $v === $course_id ) {
					$path = array( $u );
					for ( $w = $u; $w !== $course_id; ) {
						$w      = $from[ $w ];
						$path[] = $w;
					}
					$path   = array_reverse( $path );
					$path[] = $course_id;
					return $path;
				}
				if ( ! isset( $from[ $v ] ) ) {
					$from[ $v ] = $u;
					$queue[]    = $v;
				}
			}
		}
		return array();
	}

	public function forget(): void {
		$this->paths        = array();
		$this->items        = array();
		$this->cycles       = null;
		$this->active_edges = array();
		Services::prerequisite_repo()->forget_facts();
	}

	private function root_locked( int $user_id, int $course_id ): bool {
		if ( array() === Services::gate()->missing_prerequisites( $user_id, $course_id ) ) {
			return false;
		}
		$own = Services::progress_repo()->for_user( $user_id, array( $course_id ) )[ $course_id ] ?? null;
		return null === $own || ProgressStatus::COMPLETED !== $own->status;
	}

	private function build( int $user_id, array $roots, string $lang ): void {
		$repo                         = Services::prerequisite_repo();
		list( $adjacency, $complete ) = $this->adjacency( $roots );
		list( $closure )              = self::closure( $roots, $adjacency );
		$facts                        = $repo->facts( $user_id, array_merge( $roots, $closure ) );
		$gate                         = Services::gate();
		$orgs                         = Services::member_repo()->catalogue_org_ids( $user_id );
		self::prime_homes( $closure, $facts, $orgs );

		$viewable = array();
		$can_view = static function ( int $id ) use ( &$viewable, $gate, $user_id ): bool {
			if ( ! isset( $viewable[ $id ] ) ) {
				$viewable[ $id ] = $gate->can_view_course( $user_id, $id )->allowed;
			}
			return $viewable[ $id ];
		};
		$walks    = array();
		for ( $round = 0; ; $round++ ) {
			$need_adjacency = array();
			$need_facts     = array();
			foreach ( $roots as $root ) {
				$walks[ $root ]  = self::walk( $root, $adjacency, $complete, $facts, $can_view );
				$need_adjacency += $walks[ $root ]['need_adjacency'];
				$need_facts     += $walks[ $root ]['need_facts'];
			}
			if ( ( array() === $need_adjacency && array() === $need_facts ) || $round >= self::FALLBACK_LEVELS ) {
				break;
			}
			if ( array() !== $need_adjacency ) {
				foreach ( $repo->for_courses( array_slice( array_keys( $need_adjacency ), 0, self::MAX_NODES * 2 ) ) as $id => $list ) {
					$adjacency[ $id ] = $list;
					foreach ( $list as $p ) {
						if ( ! isset( $facts[ $p->requires_course_id ] ) ) {
							$need_facts[ $p->requires_course_id ] = true;
						}
					}
				}
			}
			$more = array_slice( array_keys( $need_facts ), 0, self::MAX_NODES * 2 );
			if ( array() !== $more ) {
				foreach ( $repo->facts( $user_id, $more ) as $id => $fact ) {
					$facts[ $id ] = $fact;
				}
				self::prime_homes( $more, $facts, $orgs );
			}
		}
		$candidates = array();
		foreach ( $roots as $root ) {
			foreach ( array_keys( $walks[ $root ]['rule'] ) as $id ) {
				if ( $id !== $root && $can_view( $id ) ) {
					$candidates[ $id ] = true;
				}
			}
		}
		$posts   = array() === $candidates ? array() : Services::posts()->for_objects( ObjectType::COURSE, array_keys( $candidates ), $lang );
		$visible = static fn( int $id ): bool => $can_view( $id ) && isset( $posts[ $id ] );

		foreach ( $roots as $root ) {
			$this->paths[ $user_id . ':' . $root . ':' . $lang ] = $this->model( $user_id, $root, $lang, $adjacency, $complete, $facts, $visible, $posts );
		}
	}

	private static function prime_homes( array $ids, array $facts, array $orgs ): void {
		$homes = array();
		foreach ( $ids as $id ) {
			$course    = $facts[ $id ]['course'] ?? null;
			$enrolment = $facts[ $id ]['enrolment'] ?? null;
			if ( null === $course || ! $course->is_active() || CourseVisibility::ORG_ONLY !== $course->visibility || $course->home_post_id <= 0 || ( null !== $enrolment && $enrolment->is_active() ) ) {
				continue;
			}
			$offered = false;
			foreach ( $orgs as $org_id ) {
				$offered = $offered || ( Services::catalogue_repo()->contains( $org_id, array( $id ) )[ $id ] ?? false );
			}
			if ( ! $offered ) {
				$homes[] = $course->home_post_id;
			}
		}
		if ( array() !== $homes ) {
			_prime_post_caches( array_values( array_unique( $homes ) ), false, false );
		}
	}

	private function model( int $user_id, int $root, string $lang, array $adjacency, bool $complete, array $facts, callable $visible, array $posts ): PrereqPath {
		$walk     = self::walk( $root, $adjacency, $complete, $facts, $visible );
		$children = $walk['children'];
		$parents  = $walk['parents'];
		$order    = self::post_order( $root, $children );
		$levels   = self::levels( $root, $children );
		$nodes    = array_merge( array( $root ), array_keys( $walk['rule'] ) );
		$cyclic   = array();
		foreach ( self::components( array_values( array_unique( $nodes ) ), $children ) as $component ) {
			if ( count( $component ) > 1 || in_array( $component[0], $children[ $component[0] ] ?? array(), true ) ) {
				foreach ( $component as $id ) {
					$cyclic[ $id ] = true;
				}
			}
		}

		$needed_by = static function ( int $v ) use ( $walk, $facts, $parents ): array {
			$snapshot = $facts[ $v ]['snapshot'] ?? null;
			$out      = array();
			foreach ( $parents[ $v ] ?? array() as $u ) {
				$p = $walk['edges'][ $u . ':' . $v ] ?? null;
				if ( null === $p || ! $p->met_by( null === $snapshot ? null : $snapshot->status->value, null === $snapshot ? null : $snapshot->percent ) ) {
					$out[] = $u;
				}
			}
			return array() !== $out ? $out : ( $parents[ $v ] ?? array() );
		};

		$entries = array();
		$hidden  = array();
		foreach ( $order as $id ) {
			if ( $visible( $id ) ) {
				$entries[] = $id;
			} elseif ( ! $walk['met'][ $id ] ) {
				if ( array() === $hidden ) {
					$entries[] = 0;
				}
				$hidden[] = $id;
			}
		}
		$truncated = array() !== $walk['unknown'] || count( $entries ) > self::MAX_NODES;
		$entries   = array_slice( $entries, 0, self::MAX_NODES );
		$position  = array_flip( $entries );
		$entry_of  = static fn( int $id ): int => $visible( $id ) ? $id : 0;
		$in_order  = static function ( array $ids ) use ( $position, $root ): array {
			$ids = array_values( array_unique( $ids ) );
			usort(
				$ids,
				static fn( int $a, int $b ): int => ( $a === $root ? PHP_INT_MAX : ( $position[ $a ] ?? PHP_INT_MAX - 1 ) ) <=> ( $b === $root ? PHP_INT_MAX : ( $position[ $b ] ?? PHP_INT_MAX - 1 ) )
			);
			return array_values( array_filter( $ids, static fn( int $id ): bool => $id === $root || isset( $position[ $id ] ) ) );
		};

		$data = array();
		foreach ( $entries as $id ) {
			if ( 0 === $id ) {
				$for   = array();
				$level = PHP_INT_MAX;
				foreach ( $hidden as $h ) {
					foreach ( $needed_by( $h ) as $u ) {
						$for[] = $u;
					}
					$level = min( $level, $levels[ $h ] ?? PHP_INT_MAX );
				}
				$data[] = array(
					'course_id'   => 0,
					'hidden'      => true,
					'rule'        => PrereqRule::COMPLETED,
					'min_percent' => 100,
					'progress'    => PathProgress::NOT_ENROLLED,
					'percent'     => 0,
					'met'         => false,
					'lock'        => null,
					'access'      => PathAccess::ASK,
					'requires'    => array(),
					'needed_for'  => $in_order( $for ),
					'level'       => PHP_INT_MAX === $level ? 1 : $level,
					'startable'   => false,
					'post_id'     => 0,
					'title'       => '',
					'title_lang'  => '',
				);
				continue;
			}
			$fact      = $facts[ $id ];
			$course    = $fact['course'];
			$enrolment = $fact['enrolment'];
			$snapshot  = $fact['snapshot'];
			$met       = $walk['met'][ $id ];
			$requires  = array();
			$missing   = false;
			if ( $course->prereq_count > 0 ) {
				foreach ( $adjacency[ $id ] ?? array() as $p ) {
					$target = $facts[ $p->requires_course_id ] ?? null;
					if ( null === $target ) {
						continue;
					}
					$t_snap = $target['snapshot'];
					if ( PrerequisiteRepository::is_missing( $p, null === $target['course'] ? null : $target['course']->state->value, null === $t_snap ? null : $t_snap->status->value, null === $t_snap ? null : $t_snap->percent ) ) {
						$missing = true;
						if ( $p->requires_course_id !== $root && in_array( $p->requires_course_id, $children[ $id ] ?? array(), true ) ) {
							$requires[] = $entry_of( $p->requires_course_id );
						}
					}
				}
			}
			$lock = null;
			if ( isset( $cyclic[ $id ] ) ) {
				$lock = PathLock::CYCLE;
			} elseif ( ! $met && ( $missing || isset( $walk['unknown'][ $id ] ) ) && ( null === $snapshot || ProgressStatus::COMPLETED !== $snapshot->status ) ) {
				$lock = PathLock::PREREQUISITES;
			}
			$post_id = $posts[ $id ] ?? 0;
			$data[]  = array(
				'course_id'   => $id,
				'hidden'      => false,
				'rule'        => $walk['rule'][ $id ],
				'min_percent' => $walk['min'][ $id ],
				'progress'    => self::progress( $enrolment, $snapshot ),
				'percent'     => null === $enrolment || null === $snapshot ? 0 : $snapshot->percent,
				'met'         => $met,
				'lock'        => $lock,
				'access'      => self::access( $course, $enrolment ),
				'requires'    => $in_order( $requires ),
				'needed_for'  => $in_order( array_map( static fn( int $u ): int => $u === $root ? $root : $entry_of( $u ), $needed_by( $id ) ) ),
				'level'       => $levels[ $id ] ?? 1,
				'startable'   => ! $met && null === $lock,
				'post_id'     => $post_id,
				'title'       => $post_id > 0 ? Services::posts()->title( $post_id ) : '',
				'title_lang'  => $post_id > 0 ? Services::posts()->language_of( $post_id ) : '',
			);
		}
		$next = null;
		foreach ( $data as $i => $row ) {
			if ( $row['startable'] ) {
				$next = $i;
				break;
			}
		}
		$out = array();
		foreach ( $data as $i => $row ) {
			$out[] = new PathNode( $row['course_id'], $row['hidden'], $row['rule'], $row['min_percent'], $row['progress'], $row['percent'], $row['met'], $row['lock'], $row['access'], $row['requires'], $row['needed_for'], $row['level'], $row['startable'], $i === $next, $row['post_id'], $row['title'], $row['title_lang'] );
		}
		return new PrereqPath( $root, $user_id, $lang, true, isset( $cyclic[ $root ] ) ? PathLock::CYCLE : PathLock::PREREQUISITES, $out, $truncated );
	}

	private static function walk( int $root, array $adjacency, bool $complete, array $facts, callable $visible ): array {
		$children       = array();
		$parents        = array();
		$edges          = array();
		$rule           = array();
		$min            = array();
		$met            = array();
		$unknown        = array();
		$need_adjacency = array();
		$need_facts     = array();
		$expanded       = array( $root => true );
		$queue          = array( $root );
		for ( $i = 0; isset( $queue[ $i ] ); $i++ ) {
			$u      = $queue[ $i ];
			$course = $facts[ $u ]['course'] ?? null;
			if ( $u !== $root && ( null === $course || $course->prereq_count <= 0 ) ) {
				continue;
			}
			if ( ! $complete && ! array_key_exists( $u, $adjacency ) ) {
				$unknown[ $u ]        = true;
				$need_adjacency[ $u ] = true;
				continue;
			}
			foreach ( $adjacency[ $u ] ?? array() as $p ) {
				$v = $p->requires_course_id;
				if ( ! isset( $facts[ $v ] ) ) {
					$unknown[ $u ]    = true;
					$need_facts[ $v ] = true;
					continue;
				}
				$target = $facts[ $v ]['course'];
				if ( null === $target || ! $target->is_active() ) {
					continue;
				}
				if ( ! isset( $edges[ $u . ':' . $v ] ) ) {
					$edges[ $u . ':' . $v ] = $p;
					$children[ $u ][]       = $v;
					$parents[ $v ][]        = $u;
				}
				if ( ! isset( $rule[ $v ] ) || self::stricter( $p->rule, $p->min_percent, $rule[ $v ], $min[ $v ] ) ) {
					$rule[ $v ] = $p->rule;
					$min[ $v ]  = PrereqRule::COMPLETED === $p->rule ? 100 : $p->min_percent;
				}
				$snapshot  = $facts[ $v ]['snapshot'];
				$met[ $v ] = ( new Prerequisite( $u, $v, $rule[ $v ], $min[ $v ] ) )->met_by( null === $snapshot ? null : $snapshot->status->value, null === $snapshot ? null : $snapshot->percent );
				if ( $v !== $root && ! isset( $expanded[ $v ] ) && ! $met[ $v ] && $visible( $v ) ) {
					$expanded[ $v ] = true;
					$queue[]        = $v;
				}
			}
		}
		unset( $rule[ $root ], $min[ $root ], $met[ $root ] );
		return array(
			'children'       => $children,
			'parents'        => $parents,
			'edges'          => $edges,
			'rule'           => $rule,
			'min'            => $min,
			'met'            => $met,
			'unknown'        => $unknown,
			'need_adjacency' => $need_adjacency,
			'need_facts'     => $need_facts,
		);
	}

	private static function stricter( PrereqRule $a, int $a_min, PrereqRule $b, int $b_min ): bool {
		if ( PrereqRule::COMPLETED === $b ) {
			return false;
		}
		return PrereqRule::COMPLETED === $a || $a_min > $b_min;
	}

	private static function post_order( int $root, array $children ): array {
		$out     = array();
		$visited = array( $root => true );
		$stack   = array( array( $root, 0 ) );
		while ( array() !== $stack ) {
			$top  = count( $stack ) - 1;
			$u    = $stack[ $top ][0];
			$i    = $stack[ $top ][1];
			$kids = $children[ $u ] ?? array();
			if ( $i < count( $kids ) ) {
				++$stack[ $top ][1];
				$v = $kids[ $i ];
				if ( ! isset( $visited[ $v ] ) ) {
					$visited[ $v ] = true;
					$stack[]       = array( $v, 0 );
				}
				continue;
			}
			array_pop( $stack );
			if ( $u !== $root ) {
				$out[] = $u;
			}
		}
		return $out;
	}

	private static function levels( int $root, array $children ): array {
		$level = array( $root => 0 );
		$queue = array( $root );
		for ( $i = 0; isset( $queue[ $i ] ); $i++ ) {
			foreach ( $children[ $queue[ $i ] ] ?? array() as $v ) {
				if ( ! isset( $level[ $v ] ) ) {
					$level[ $v ] = $level[ $queue[ $i ] ] + 1;
					$queue[]     = $v;
				}
			}
		}
		unset( $level[ $root ] );
		return $level;
	}

	private static function components( array $nodes, array $children ): array {
		$index = 0;
		$idx   = array();
		$low   = array();
		$stack = array();
		$on    = array();
		$out   = array();
		foreach ( $nodes as $start ) {
			if ( isset( $idx[ $start ] ) ) {
				continue;
			}
			$idx[ $start ] = $index;
			$low[ $start ] = $index;
			++$index;
			$stack[]      = $start;
			$on[ $start ] = true;
			$work         = array( array( $start, 0 ) );
			while ( array() !== $work ) {
				$top  = count( $work ) - 1;
				$v    = $work[ $top ][0];
				$i    = $work[ $top ][1];
				$kids = $children[ $v ] ?? array();
				if ( $i < count( $kids ) ) {
					++$work[ $top ][1];
					$w = $kids[ $i ];
					if ( ! isset( $idx[ $w ] ) ) {
						$idx[ $w ] = $index;
						$low[ $w ] = $index;
						++$index;
						$stack[]  = $w;
						$on[ $w ] = true;
						$work[]   = array( $w, 0 );
					} elseif ( isset( $on[ $w ] ) ) {
						$low[ $v ] = min( $low[ $v ], $idx[ $w ] );
					}
					continue;
				}
				array_pop( $work );
				if ( array() !== $work ) {
					$parent         = $work[ count( $work ) - 1 ][0];
					$low[ $parent ] = min( $low[ $parent ], $low[ $v ] );
				}
				if ( $low[ $v ] === $idx[ $v ] ) {
					$component = array();
					do {
						$w = array_pop( $stack );
						unset( $on[ $w ] );
						$component[] = $w;
					} while ( $w !== $v );
					$out[] = $component;
				}
			}
		}
		return $out;
	}

	private function adjacency( array $roots ): array {
		$repo  = Services::prerequisite_repo();
		$graph = $repo->graph();
		if ( null !== $graph ) {
			return array( $graph, true );
		}
		$out      = array();
		$visited  = array_fill_keys( $roots, true );
		$frontier = $roots;
		for ( $level = 0; array() !== $frontier && $level < self::FALLBACK_LEVELS; $level++ ) {
			if ( count( $visited ) > self::MAX_NODES * 2 ) {
				break;
			}
			$next = array();
			foreach ( $repo->for_courses( $frontier ) as $course_id => $list ) {
				$out[ $course_id ] = $list;
				foreach ( $list as $p ) {
					if ( ! isset( $visited[ $p->requires_course_id ] ) ) {
						$visited[ $p->requires_course_id ] = true;
						$next[]                            = $p->requires_course_id;
					}
				}
			}
			$frontier = $next;
		}
		return array( $out, false );
	}

	private static function closure( array $roots, array $adjacency ): array {
		$seen  = array_fill_keys( $roots, true );
		$out   = array();
		$queue = array_values( $roots );
		$cut   = false;
		for ( $i = 0; isset( $queue[ $i ] ); $i++ ) {
			foreach ( $adjacency[ $queue[ $i ] ] ?? array() as $p ) {
				$v = $p->requires_course_id;
				if ( isset( $seen[ $v ] ) ) {
					continue;
				}
				if ( count( $out ) >= self::MAX_NODES * 2 ) {
					$cut = true;
					break 2;
				}
				$seen[ $v ] = true;
				$out[]      = $v;
				$queue[]    = $v;
			}
		}
		return array( $out, $cut );
	}

	private static function progress( ?Enrolment $enrolment, ?ProgressSnapshot $snapshot ): PathProgress {
		if ( null === $enrolment ) {
			return PathProgress::NOT_ENROLLED;
		}
		return match ( null === $snapshot ? ProgressStatus::NOT_STARTED : $snapshot->status ) {
			ProgressStatus::COMPLETED => PathProgress::COMPLETED,
			ProgressStatus::IN_PROGRESS => PathProgress::IN_PROGRESS,
			default => PathProgress::NOT_STARTED,
		};
	}

	private static function access( Course $course, ?Enrolment $enrolment ): PathAccess {
		if ( null !== $enrolment && $enrolment->is_active() ) {
			return PathAccess::ENROLLED;
		}
		if ( null !== $enrolment && EnrolmentStatus::PENDING !== $enrolment->status ) {
			return PathAccess::ENDED;
		}
		if ( EnrolPolicy::OPEN === $course->enrol_policy && CourseVisibility::ORG_ONLY !== $course->visibility ) {
			return PathAccess::CAN_ENROL;
		}
		return PathAccess::ASK;
	}

	private static function guest( int $course_id, string $lang ): PrereqPath {
		$locked = array() !== Services::gate()->missing_prerequisites( 0, $course_id );
		return new PrereqPath( $course_id, 0, $lang, $locked, $locked ? PathLock::PREREQUISITES : null, array(), false );
	}

	private static function open( int $course_id, int $user_id, string $lang ): PrereqPath {
		return new PrereqPath( $course_id, $user_id, $lang, false, null, array(), false );
	}

	private function explain( int $user_id, int $item_id, string $lang, int $depth ): UnlockExplanation {
		$key = $user_id . ':' . $item_id . ':' . $lang;
		if ( isset( $this->items[ $key ] ) ) {
			return $this->items[ $key ];
		}
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item ) {
			$this->items[ $key ] = new UnlockExplanation( $item_id, 0, false, null, false, array() );
			return $this->items[ $key ];
		}
		$gate     = Services::gate();
		$complete = $gate->can_complete_item( $user_id, $item_id );
		$open     = $gate->can_open_item( $user_id, $item_id );
		if ( $complete->allowed || ! in_array( $complete->reason, self::LOCKS, true ) ) {
			$this->items[ $key ] = new UnlockExplanation( $item_id, $item->course_id, false, null, false, array() );
			return $this->items[ $key ];
		}
		$preview = $open->allowed && AccessReason::PREVIEW === $open->reason && null !== $open->lock;
		$course  = Services::course_repo()->get( $item->course_id );
		$steps   = array();
		$path    = $this->for_course( $user_id, $item->course_id, $lang );
		if ( $path->locked ) {
			$steps[] = new UnlockStep( UnlockCondition::COURSE, 0, false, null, null, null, null, 0, $path );
		}
		$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $item->course_id ) )[ $item->course_id ] ?? null;
		$rules     = $item->rules;
		if ( null !== $course && null !== $enrolment && $enrolment->is_active() && ( $course->sequential || UnlockRule::NONE !== $rules->unlock ) ) {
			$statuses = Services::progress_repo()->item_statuses( $user_id, $item->course_id, $enrolment->cycle );
			if ( ProgressStatus::COMPLETED !== ( $statuses[ $item->id ] ?? null ) ) {
				if ( $course->sequential || UnlockRule::AFTER_PREVIOUS === $rules->unlock ) {
					$previous = $gate->previous_item( $user_id, $item );
					if ( null !== $previous && ProgressStatus::COMPLETED !== ( $statuses[ $previous ] ?? null ) ) {
						$steps[] = $this->previous_step( $user_id, $previous, $statuses[ $previous ] ?? ProgressStatus::NOT_STARTED, $lang, $depth );
					}
				}
				$opens = $rules->opens_at( $enrolment->enrolled_at );
				if ( UnlockRule::DAYS_AFTER_ENROLMENT === $rules->unlock && null !== $opens && $opens > Clock::now() ) {
					$steps[] = new UnlockStep( UnlockCondition::DAYS, 0, false, null, null, null, $opens, (int) $rules->days );
				}
				if ( UnlockRule::ON_DATE === $rules->unlock && null !== $opens && $opens > Clock::now() ) {
					$steps[] = new UnlockStep( UnlockCondition::DATE, 0, false, null, null, null, $opens );
				}
			}
		}
		$this->items[ $key ] = new UnlockExplanation( $item_id, $item->course_id, true, $complete->reason, $preview, $steps );
		return $this->items[ $key ];
	}

	private function previous_step( int $user_id, int $previous, ProgressStatus $status, string $lang, int $depth ): UnlockStep {
		$item = Services::curriculum_repo()->items( array( $previous ) )[ $previous ] ?? null;
		$unit = null === $item ? null : ( Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null );
		$quiz = null !== $unit && UnitType::QUIZ === $unit->type;
		$then = null;
		if ( $depth + 1 < self::MAX_CHAIN ) {
			$sub  = $this->explain( $user_id, $previous, $lang, $depth + 1 );
			$then = $sub->locked ? $sub : null;
		}
		return new UnlockStep( UnlockCondition::PREVIOUS, $previous, $quiz, $quiz && null !== $item ? $item->rules->quiz_completion : null, $status, $then );
	}
}
