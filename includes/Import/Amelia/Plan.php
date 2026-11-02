<?php

namespace RoosterLMS\Import\Amelia;

use RoosterLMS\Live\LiveSettings;
use RoosterLMS\Live\Providers\LinkProvider;
use RoosterLMS\Live\Schedule;

defined( 'ABSPATH' ) || exit;

final class Plan {

	private static array $memo = array();

	public array $config = array();

	public array $events = array();

	public array $periods = array();

	public array $courses = array();

	public array $lessons = array();

	public array $targets = array();

	public array $skipped = array();

	public array $aliases = array();

	public array $proposal = array();

	public array $warnings = array();

	public string $timezone = 'UTC';

	public static function build( array $config ): self {
		$config = Config::normalize( $config );
		$hash   = sha1( (string) wp_json_encode( $config ) );
		if ( ! isset( self::$memo[ $hash ] ) ) {
			self::$memo[ $hash ] = self::from( $config, Tables::events(), Tables::periods(), Tables::tags(), Tables::locations( array_column( Tables::events(), 'location_id' ) ) );
		}
		return self::$memo[ $hash ];
	}

	public static function forget(): void {
		self::$memo = array();
		Tables::forget();
	}

	public static function from( array $config, array $events, array $periods, array $tags, array $locations ): self {
		$plan           = new self();
		$plan->config   = $config;
		$tz             = (string) $config['timezone'];
		$plan->timezone = '' !== $tz && Schedule::is_zone( $tz ) ? $tz : LiveSettings::default_zone();
		$skip_tags      = array_map( array( Grouping::class, 'fold_word' ), Config::list( (string) $config['skip_tags'] ) );
		$skip_status    = Config::list( (string) $config['skip_statuses'] );
		$extra_months   = Config::list( (string) $config['extra_months'] );
		$by_event       = array();
		foreach ( $periods as $p ) {
			$by_event[ $p['event'] ][] = $p['id'];
		}
		foreach ( $events as $id => $e ) {
			$e['periods'] = $by_event[ $id ] ?? array();
			$e['tags']    = array();
			$e['name']    = Grouping::clean( (string) $e['name'] );
			$skip         = '';
			foreach ( $tags[ $id ] ?? array() as $tag ) {
				if ( in_array( Grouping::fold_word( str_replace( ' ', '', $tag ) ), $skip_tags, true ) || in_array( Grouping::key( Grouping::words( $tag ) ), $skip_tags, true ) ) {
					$skip = 'tag';
				} else {
					$e['tags'][] = Grouping::clean( $tag );
				}
			}
			if ( in_array( (string) $e['status'], $skip_status, true ) ) {
				$skip = 'status';
			} elseif ( array() === $e['periods'] ) {
				$skip = 'no_periods';
			} elseif ( 'skip' === ( $config['overrides'][ $id ] ?? '' ) ) {
				$skip = 'override';
			}
			if ( '' !== $skip ) {
				$plan->skipped[ $id ] = $skip;
				continue;
			}
			$plan->events[ $id ] = $e;
		}
		$first = static fn( array $e ): string => (string) ( $periods[ $e['periods'][0] ]['start'] ?? '' );
		$groups = array();
		$parts  = array();
		$once   = array();
		$months = array();
		foreach ( $plan->events as $id => $e ) {
			if ( $config['instalments'] ) {
				$part = Grouping::instalment( $e['name'] );
				if ( null !== $part ) {
					$parts[ $part['key'] ][ $id ] = $part;
					continue;
				}
				$pay = Grouping::pay_once( $e['name'] );
				if ( null !== $pay ) {
					$once[ $pay['key'] ][ $id ] = $pay;
					continue;
				}
			}
			if ( $config['group_months'] ) {
				$base = Grouping::month_base( $e['name'], $extra_months );
				if ( null !== $base ) {
					$months[ $base['key'] ][ $id ] = $base;
				}
			}
		}
		foreach ( $parts as $key => $members ) {
			$course_key            = 'i:' . substr( sha1( $key ), 0, 16 );
			$first_part            = reset( $members );
			$groups[ $course_key ] = array(
				'kind'  => 'instalments',
				'title' => $first_part['title'],
				'parts' => $members,
				'once'  => $once[ $key ] ?? array(),
			);
			foreach ( array_keys( $members + ( $once[ $key ] ?? array() ) ) as $id ) {
				$plan->proposal[ $id ] = $course_key;
			}
			unset( $once[ $key ] );
		}
		foreach ( $once as $members ) {
			foreach ( array_keys( $members ) as $id ) {
				$base = $config['group_months'] ? Grouping::month_base( $plan->events[ $id ]['name'], $extra_months ) : null;
				if ( null !== $base ) {
					$months[ $base['key'] ][ $id ] = $base;
				}
			}
		}
		foreach ( $months as $key => $members ) {
			if ( count( $members ) < (int) $config['min_series'] ) {
				continue;
			}
			$course_key = 's:' . substr( sha1( $key ), 0, 16 );
			$latest     = '';
			$title      = '';
			foreach ( $members as $id => $base ) {
				$start = $first( $plan->events[ $id ] );
				if ( '' === $title || $start > $latest ) {
					$latest = $start;
					$title  = $base['title'];
				}
				$plan->proposal[ $id ] = $course_key;
			}
			$groups[ $course_key ] = array(
				'kind'  => 'series',
				'title' => $title,
			);
		}
		foreach ( $plan->events as $id => $e ) {
			$plan->proposal[ $id ] ??= 'e:' . $id;
		}
		$assign = $plan->proposal;
		foreach ( $config['overrides'] as $id => $choice ) {
			if ( ! isset( $plan->events[ $id ] ) ) {
				continue;
			}
			if ( 'own' === $choice ) {
				$assign[ $id ] = 'e:' . $id;
			} elseif ( in_array( $choice, $plan->proposal, true ) ) {
				$assign[ $id ] = $choice;
			}
		}
		$members = array();
		foreach ( $assign as $id => $course_key ) {
			$members[ $course_key ][] = $id;
		}
		foreach ( $members as $course_key => $ids ) {
			usort( $ids, static fn( int $a, int $b ): int => array( $first( $plan->events[ $a ] ), $a ) <=> array( $first( $plan->events[ $b ] ), $b ) );
			$members[ $course_key ] = $ids;
		}
		uksort( $members, static fn( string $a, string $b ): int => array( $first( $plan->events[ $members[ $a ][0] ] ), $members[ $a ][0] ) <=> array( $first( $plan->events[ $members[ $b ][0] ] ), $members[ $b ][0] ) );
		foreach ( $members as $course_key => $ids ) {
			$group = $groups[ $course_key ] ?? null;
			$kind  = null === $group ? 'single' : $group['kind'];
			if ( 'single' === $kind ) {
				$title = $plan->events[ $ids[0] ]['name'];
			} else {
				$title = (string) $group['title'];
			}
			$plan->course( $course_key, $kind, $title, $ids, $group, $periods, $locations );
		}
		return $plan;
	}

	private function course( string $key, string $kind, string $title, array $ids, ?array $group, array $periods, array $locations ): void {
		$sections = array();
		$tags     = array();
		$capacity = 0;
		$picture  = '';
		foreach ( $ids as $id ) {
			$e                             = $this->events[ $id ];
			$tags                          = array_merge( $tags, $e['tags'] );
			$capacity                      = max( $capacity, (int) $e['capacity'] );
			$picture                       = '' === $picture ? (string) $e['picture'] : $picture;
			$this->events[ $id ]['course'] = $key;
		}
		$this->courses[ $key ] = array(
			'key'      => $key,
			'kind'     => $kind,
			'title'    => '' !== $title ? $title : $this->events[ $ids[0] ]['name'],
			'events'   => $ids,
			'sections' => array(),
			'capacity' => 'single' === $kind ? $capacity : 0,
			'delivery' => 'online',
			'tags'     => array_values( array_unique( $tags ) ),
			'picture'  => $picture,
		);
		if ( 'instalments' === $kind ) {
			$parts = (array) ( $group['parts'] ?? array() );
			$once  = (array) ( $group['once'] ?? array() );
			$slots = array();
			foreach ( $ids as $id ) {
				if ( isset( $parts[ $id ] ) ) {
					$n                      = (int) $parts[ $id ]['number'];
					$section                = $key . ':' . $n;
					$sections[ $section ] ??= array(
						'key'    => $section,
						'title'  => (string) $parts[ $id ]['suffix'],
						'order'  => $n,
						'events' => array(),
					);
					if ( array() !== $sections[ $section ]['events'] ) {
						$this->warnings[] = array(
							'code'   => 'duplicate_instalment',
							'event'  => $id,
							'number' => $n,
						);
					}
					$sections[ $section ]['events'][] = $id;
					foreach ( $this->events[ $id ]['periods'] as $pid ) {
						$slots[ (string) $periods[ $pid ]['start'] ] ??= $pid;
					}
				}
			}
			foreach ( $ids as $id ) {
				if ( isset( $parts[ $id ] ) ) {
					continue;
				}
				$whole   = isset( $once[ $id ] );
				$section = $key . ':' . ( $whole ? 'p' : 'x' . $id );
				$own     = array();
				foreach ( $this->events[ $id ]['periods'] as $pid ) {
					$kept = $whole ? ( $slots[ (string) $periods[ $pid ]['start'] ] ?? 0 ) : 0;
					if ( $kept > 0 ) {
						$this->aliases[ $pid ] = $kept;
						$this->warnings[]      = array(
							'code'         => 'meeting_alias',
							'event'        => $id,
							'period'       => $pid,
							'kept_period'  => $kept,
							'meeting'      => (string) $periods[ $pid ]['zoom_id'],
							'kept_meeting' => (string) $periods[ $kept ]['zoom_id'],
						);
					} else {
						$own[] = $pid;
					}
				}
				$this->events[ $id ]['periods_kept'] = $own;
				if ( array() !== $own ) {
					$sections[ $section ] = array(
						'key'    => $section,
						'title'  => $whole ? (string) $once[ $id ]['suffix'] : $this->events[ $id ]['name'],
						'order'  => $whole ? 900 : 1000 + $id,
						'events' => array( $id ),
					);
				}
				$this->targets[ $id ] = $whole
					? array(
						'course'  => $key,
						'scope'   => 'whole',
						'section' => '',
						'lessons' => array(),
					)
					: array(
						'course'  => $key,
						'scope'   => 'section',
						'section' => $section,
						'lessons' => array(),
					);
			}
			uasort( $sections, static fn( array $a, array $b ): int => $a['order'] <=> $b['order'] );
			$this->courses[ $key ]['sections'] = array_values( $sections );
			foreach ( $sections as $section ) {
				foreach ( $section['events'] as $id ) {
					$lessons = $this->event_lessons( $key, $section['key'], $id, $periods, false );
					if ( isset( $parts[ $id ] ) ) {
						$this->targets[ $id ] = array(
							'course'  => $key,
							'scope'   => 'section',
							'section' => $section['key'],
							'lessons' => $lessons,
						);
					} elseif ( 'section' === ( $this->targets[ $id ]['scope'] ?? '' ) ) {
						$this->targets[ $id ]['lessons'] = $lessons;
					}
				}
			}
		} else {
			$per_period = 'single' === $kind && 'per_period' === $this->config['lesson_mode'];
			foreach ( $ids as $id ) {
				$lessons              = $this->event_lessons( $key, '', $id, $periods, $per_period );
				$this->targets[ $id ] = array(
					'course'  => $key,
					'scope'   => 'single' === $kind && 1 === count( $ids ) ? 'whole' : 'item',
					'section' => '',
					'lessons' => $lessons,
				);
			}
		}
		$in_person = 0;
		$online    = 0;
		foreach ( $ids as $id ) {
			foreach ( $this->events[ $id ]['periods'] as $pid ) {
				if ( isset( $this->aliases[ $pid ] ) ) {
					continue;
				}
				$spec                  = $this->session_spec( $this->events[ $id ], $periods[ $pid ], $locations, 'single' === $kind );
				$this->periods[ $pid ] = $periods[ $pid ] + array( 'spec' => $spec );
				if ( 'in_person' === $spec['provider'] ) {
					++$in_person;
				} else {
					++$online;
				}
			}
		}
		$this->courses[ $key ]['delivery'] = $in_person > 0 ? ( $online > 0 ? 'hybrid' : 'in_person' ) : 'online';
	}

	private function event_lessons( string $course, string $section, int $id, array $periods, bool $per_period ): array {
		$e    = $this->events[ $id ];
		$list = array_values( array_filter( $e['periods_kept'] ?? $e['periods'], fn( int $pid ): bool => ! isset( $this->aliases[ $pid ] ) ) );
		if ( array() === $list ) {
			return array();
		}
		$keys = array();
		if ( $per_period && count( $list ) > 1 ) {
			foreach ( $list as $pid ) {
				$key                   = 'pe:' . $pid;
				$this->lessons[ $key ] = array(
					'key'       => $key,
					'course'    => $course,
					'section'   => $section,
					'event'     => $id,
					'periods'   => array( $pid ),
					'title'     => $e['name'] . ' · ' . $this->day( (string) $periods[ $pid ]['start'] ),
					'placement' => 'lesson',
				);
				$keys[]                = $key;
			}
			return $keys;
		}
		$key                   = 'ev:' . $id;
		$this->lessons[ $key ] = array(
			'key'       => $key,
			'course'    => $course,
			'section'   => $section,
			'event'     => $id,
			'periods'   => $list,
			'title'     => $e['name'],
			'placement' => 1 === count( $list ) ? 'lesson' : 'activity',
		);
		return array( $key );
	}

	private function session_spec( array $e, array $p, array $locations, bool $single ): array {
		$start    = new \DateTimeImmutable( (string) $p['start'], new \DateTimeZone( 'UTC' ) );
		$end      = new \DateTimeImmutable( (string) $p['end'], new \DateTimeZone( 'UTC' ) );
		$duration = (int) round( ( $end->getTimestamp() - $start->getTimestamp() ) / 60 );
		$spec     = array(
			'provider'     => 'zoom',
			'zoom_id'      => (string) $p['zoom_id'],
			'join_url'     => LinkProvider::clean_url( (string) $p['join_url'] ),
			'venue'        => null,
			'capacity'     => $single ? 0 : (int) $e['capacity'],
			'timezone'     => $this->timezone,
			'starts_local' => Schedule::local_of_utc( $start, $this->timezone ),
			'duration_min' => max( 1, min( 1440, $duration ) ),
		);
		$custom   = (string) $e['custom_location'];
		$location = $locations[ (int) $e['location_id'] ] ?? null;
		$link     = '' !== $custom ? LinkProvider::clean_url( $custom ) : '';
		if ( '' !== $spec['zoom_id'] ) {
			if ( null !== $location || ( '' !== $custom && '' === $link ) ) {
				$this->warn_once( 'location_ignored', (int) $e['id'] );
			}
			return $spec;
		}
		if ( null !== $location && '' !== $location['name'] ) {
			$spec['provider'] = 'in_person';
			$spec['venue']    = array(
				'key'     => 'location:' . (int) $e['location_id'],
				'name'    => $location['name'],
				'address' => $location['address'],
			);
			return $spec;
		}
		if ( '' !== $link ) {
			$spec['provider'] = 'link';
			$spec['join_url'] = $link;
			return $spec;
		}
		if ( '' !== $custom ) {
			$spec['provider'] = 'in_person';
			$spec['venue']    = array(
				'key'     => 'place:' . substr( sha1( Grouping::key( Grouping::words( $custom ) ) ), 0, 16 ),
				'name'    => $custom,
				'address' => '',
			);
			return $spec;
		}
		$url = (string) $this->config['no_meeting_url'];
		if ( '' !== $url ) {
			$spec['provider'] = 'link';
			$spec['join_url'] = $url;
		} else {
			$spec['provider'] = 'in_person';
		}
		$this->warn_once( 'no_meeting_no_location', (int) $e['id'] );
		return $spec;
	}

	private function warn_once( string $code, int $event ): void {
		foreach ( $this->warnings as $w ) {
			if ( $w['code'] === $code && (int) $w['event'] === $event ) {
				return;
			}
		}
		$this->warnings[] = array(
			'code'  => $code,
			'event' => $event,
		);
	}

	private function day( string $utc ): string {
		$start = new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) );
		return (string) wp_date( 'j/n/Y', $start->getTimestamp(), new \DateTimeZone( $this->timezone ) );
	}

	public function counts(): array {
		$out = array(
			'events'          => count( $this->events ) + count( $this->skipped ),
			'imported'        => count( $this->events ),
			'skipped'         => count( $this->skipped ),
			'courses'         => count( $this->courses ),
			'series'          => 0,
			'instalments'     => 0,
			'single'          => 0,
			'sections'        => 0,
			'lessons'         => count( $this->lessons ),
			'sessions'        => count( $this->periods ),
			'zoom'            => 0,
			'link'            => 0,
			'in_person'       => 0,
			'meeting_aliases' => count( $this->aliases ),
			'warnings'        => count( $this->warnings ),
		);
		foreach ( $this->skipped as $reason ) {
			$out[ 'skipped_' . $reason ] = ( $out[ 'skipped_' . $reason ] ?? 0 ) + 1;
		}
		foreach ( $this->courses as $course ) {
			++$out[ $course['kind'] ];
			$out['sections'] += count( $course['sections'] );
		}
		foreach ( $this->periods as $p ) {
			++$out[ (string) $p['spec']['provider'] ];
		}
		return $out;
	}
}
