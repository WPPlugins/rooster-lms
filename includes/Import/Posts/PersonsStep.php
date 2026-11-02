<?php

namespace RoosterLMS\Import\Posts;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\Amelia\Steps\AmeliaStep;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Persons\Person;
use RoosterLMS\Persons\PersonLink;

defined( 'ABSPATH' ) || exit;

final class PersonsStep extends AmeliaStep {

	public const KEY = 'persons';

	private const BATCH = 25;

	private const OUTCOMES = array( 'create', 'update', 'unchanged', 'kept', 'tombstoned', 'skipped', 'links', 'photos', 'suggestions', 'ambiguous', 'names_to_check', 'role_words_headline', 'role_words_summary', 'summaries_dropped', 'summaries_differ' );

	public function key(): string {
		return self::KEY;
	}

	public function count( ImportContext $c ): StepCount {
		$choices  = Options::for_context( $c );
		$terms    = array_merge( Options::committees( $choices ), Options::owners( $choices ) );
		$ids      = Reader::post_ids( $terms );
		$out      = array_fill_keys( self::OUTCOMES, 0 );
		$linkable = array();
		foreach ( $terms as $term ) {
			$linkable[ $term ] = 'site' !== ( $choices['categories'][ $term ]['owner'] ?? '' ) || in_array( $term, Options::committees( $choices ), true );
		}
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			$page = $this->read_page( $c, $choices, $chunk );
			foreach ( $chunk as $id ) {
				if ( ! isset( $page['posts'][ $id ] ) ) {
					continue;
				}
				$a = $this->assess( $page, $id, $choices );
				++$out[ $a['state'] ];
				if ( 'tombstoned' === $a['state'] || 'skipped' === $a['state'] ) {
					continue;
				}
				$out['photos']            += $a['data']['photo_id'] > 0 ? 1 : 0;
				$out['summaries_dropped'] += $a['dropped'] ? 1 : 0;
				$out['summaries_differ']  += '' !== $a['differs'] ? 1 : 0;
				foreach ( self::link_terms( $page['posts'][ $id ], $terms ) as $term ) {
					$key = $id . ':' . $term;
					if ( ! isset( $page['links'][ $key ] ) && ! empty( $linkable[ $term ] ) ) {
						++$out['links'];
					}
				}
				$out['names_to_check']      += Reader::name_needs_check( (string) $page['posts'][ $id ]['title'] ) ? 1 : 0;
				$out['role_words_headline'] += Reader::has_role_word( (string) $a['data']['headline'] ) ? 1 : 0;
				$out['role_words_summary']  += Reader::has_role_word( (string) $a['data']['summary'] ) ? 1 : 0;
				if ( null === $a['person'] || null === $a['person']->user_id ) {
					$found = $page['accounts'][ $id ] ?? array();
					if ( 1 === count( $found ) ) {
						++$out['suggestions'];
					} elseif ( count( $found ) > 1 ) {
						++$out['ambiguous'];
					}
				}
			}
		}
		return new StepCount( count( $ids ), $out );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$choices = Options::for_context( $c );
		$terms   = array_merge( Options::committees( $choices ), Options::owners( $choices ) );
		$ids     = Reader::post_ids( $terms, $after, max( 1, min( $limit, self::BATCH ) ) );
		if ( array() === $ids ) {
			return null;
		}
		$page    = $this->read_page( $c, $choices, $ids );
		$targets = CommitteesStep::targets( $c, $choices );
		$sum     = array();
		$last    = null;
		foreach ( $ids as $id ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$post = $page['posts'][ $id ] ?? null;
			if ( null === $post ) {
				continue;
			}
			$last = Reader::cursor_of( (int) $post['menu_order'], $id );
			try {
				$outcome = Transaction::run( fn(): array => $this->one( $c, $choices, $page, $id, $terms, $targets ) );
			} catch ( DomainError $e ) {
				$this->finding( $c, 'person_refused', ImportObject::POST, $id, CommitteesStep::error_detail( $e ) );
				$outcome = array( 'refused' => 1 );
			}
			foreach ( $outcome as $key => $n ) {
				$sum[ $key ] = ( $sum[ $key ] ?? 0 ) + $n;
			}
		}
		Services::person_repo()->forget();
		$this->totals( $c, $sum );
		return $last;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		$writer = Writer::get();
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::PERSON,
					$cur,
					$deadline,
					static function ( array $entries ) use ( $c, $writer ): array {
						$done = array();
						foreach ( $entries as $entry ) {
							if ( $entry->object_id <= 0 ) {
								continue;
							}
							Transaction::run(
								static function () use ( $c, $writer, $entry ): void {
									$c->ledger->forget( $c->run->id, ImportObject::PERSON, array( $entry->object_id ) );
									if ( LedgerMode::COPIED === $entry->mode ) {
										$writer->delete_person( $entry->object_id, $c->actor );
									}
								}
							);
							$done[] = $entry->object_id;
						}
						Services::person_repo()->forget();
						return $done;
					},
					25
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::PERSON_LINK,
					$cur,
					$deadline,
					static function ( array $entries ) use ( $c, $writer ): array {
						$links = self::links( array_map( static fn( LedgerEntry $e ): int => $e->object_id, array_filter( $entries, static fn( LedgerEntry $e ): bool => LedgerMode::COPIED === $e->mode ) ) );
						foreach ( $links as $link ) {
							$writer->remove_link( $link, $c->actor );
							Services::person_repo()->forget();
						}
						return array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
					},
					100
				),
			)
		);
	}

	private function read_page( ImportContext $c, array $choices, array $ids ): array {
		$posts       = Reader::posts( $ids, (string) $choices['headline_key'], (string) $choices['email_key'] );
		$attachments = Reader::attachments( array_column( $posts, 'thumbnail' ) );
		$entries     = $c->ledger->get_many( 'post', array_map( 'strval', array_keys( $posts ) ) );
		$terms       = array_merge( Options::committees( $choices ), Options::owners( $choices ) );
		$keys        = array();
		foreach ( $posts as $id => $post ) {
			foreach ( self::link_terms( $post, $terms ) as $term ) {
				$keys[] = $id . ':' . $term;
			}
		}
		$links   = $c->ledger->get_many( 'link', $keys );
		$persons = Services::person_repo()->get_many( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
		$found   = array();
		if ( ! empty( $choices['match_accounts'] ) ) {
			$found = Reader::account_matches(
				array_map(
					static fn( array $p ): array => array(
						'title' => (string) $p['title'],
						'email' => (string) $p['email'],
					),
					$posts
				)
			);
			$found = self::unlinked( $found );
		}
		return array(
			'posts'       => $posts,
			'attachments' => $attachments,
			'entries'     => $entries,
			'links'       => $links,
			'persons'     => $persons,
			'accounts'    => $found,
		);
	}

	private static function unlinked( array $found ): array {
		$users = array_values( array_unique( array_merge( array(), ...array_values( $found ) ) ) );
		if ( array() === $users ) {
			return $found;
		}
		$linked = array_fill_keys( array_map( 'intval', Db::col( 'SELECT user_id FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ')', array_merge( array( Db::table( 'persons' ) ), $users ) ) ), true );
		$out    = array();
		foreach ( $found as $post => $ids ) {
			$ids = array_values( array_filter( $ids, static fn( int $u ): bool => ! isset( $linked[ $u ] ) ) );
			if ( array() !== $ids ) {
				$out[ $post ] = $ids;
			}
		}
		return $out;
	}

	private static function link_terms( array $post, array $terms ): array {
		return array_values( array_intersect( (array) $post['terms'], $terms ) );
	}

	private function assess( array $page, int $id, array $choices ): array {
		$post   = $page['posts'][ $id ];
		$entry  = $page['entries'][ (string) $id ] ?? null;
		$data   = Reader::person_data( $post, $choices, $page['attachments'] );
		$person = null !== $entry && $entry->object_id > 0 ? ( $page['persons'][ $entry->object_id ] ?? null ) : null;
		$out    = array(
			'state'    => 'create',
			'data'     => $data,
			'checksum' => self::checksum( $data ),
			'entry'    => $entry,
			'person'   => $person,
			'dropped'  => '' !== trim( (string) $post['excerpt'] ) && '' === $data['summary'],
			'differs'  => Reader::summary_difference( (string) $data['summary'], (string) $data['headline'] ),
		);
		if ( null !== $entry && 0 === $entry->object_id ) {
			$out['state'] = 'tombstoned';
		} elseif ( '' === $data['family_name'] ) {
			$out['state'] = 'skipped';
		} elseif ( null !== $person ) {
			if ( $entry->checksum === $out['checksum'] ) {
				$out['state'] = 'unchanged';
			} else {
				$out['state'] = ( $entry->prev['u'] ?? null ) === $person->updated_at ? 'update' : 'kept';
			}
		}
		return $out;
	}

	private function differs( ImportContext $c, int $person, int $post, string $reason ): array {
		if ( '' === $reason ) {
			return array();
		}
		$this->finding(
			$c,
			'person_summary_differs',
			ImportObject::PERSON,
			$person,
			array(
				'post'   => $post,
				'reason' => $reason,
			)
		);
		return array( 'summaries_differ' => 1 );
	}

	private function one( ImportContext $c, array $choices, array $page, int $id, array $terms, array $targets ): array {
		$a   = $this->assess( $page, $id, $choices );
		$sum = array( $a['state'] => 1 );
		if ( 'tombstoned' === $a['state'] ) {
			return $sum;
		}
		if ( 'skipped' === $a['state'] ) {
			$this->finding( $c, 'person_without_name', ImportObject::POST, $id );
			return $sum;
		}
		$writer = Writer::get();
		$person = $a['person'];
		$key    = (string) $id;
		switch ( $a['state'] ) {
			case 'update':
				$writer->update_person( $person->id, $a['data'], $c->actor );
				$c->ledger->put( 'post', $key, ImportObject::PERSON, $person->id, $a['checksum'], LedgerMode::COPIED, null, $c->run->id );
				CommitteesStep::set_prev( $c, 'post', $key, array( 'u' => self::fresh( $person->id )?->updated_at ) );
				$sum += $this->differs( $c, $person->id, $id, $a['differs'] );
				break;
			case 'kept':
				$this->finding( $c, 'person_edited_kept', ImportObject::PERSON, $person->id, array( 'post' => $id ) );
				break;
			case 'create':
				$person = $this->create( $c, $a['data'] );
				$prev   = array( 'u' => self::fresh( $person->id )?->updated_at );
				$c->ledger->put( 'post', $key, ImportObject::PERSON, $person->id, $a['checksum'], LedgerMode::COPIED, $prev, $c->run->id );
				if ( null !== $a['entry'] ) {
					CommitteesStep::set_prev( $c, 'post', $key, $prev );
				}
				$sum['photos']            = $a['data']['photo_id'] > 0 ? 1 : 0;
				$sum['summaries_dropped'] = $a['dropped'] ? 1 : 0;
				$sum                     += $this->differs( $c, $person->id, $id, $a['differs'] );
				if ( Reader::name_needs_check( (string) $page['posts'][ $id ]['title'] ) ) {
					$sum['names_to_check'] = 1;
					$this->finding( $c, 'person_name_check', ImportObject::PERSON, $person->id, array( 'post' => $id ) );
				}
				foreach ( array( 'headline', 'summary' ) as $field ) {
					if ( Reader::has_role_word( (string) $a['data'][ $field ] ) ) {
						$sum[ 'role_words_' . $field ] = 1;
						$this->finding( $c, 'person_role_word', ImportObject::PERSON, $person->id, array( 'field' => $field ) );
					}
				}
				break;
		}
		foreach ( self::link_terms( $page['posts'][ $id ], $terms ) as $term ) {
			$link_key = $id . ':' . $term;
			if ( isset( $page['links'][ $link_key ] ) || ! isset( $targets[ $term ] ) ) {
				continue;
			}
			$created = false;
			$link    = $writer->add_link( $person->id, $targets[ $term ]['type'], $targets[ $term ]['id'], $c->actor, $created );
			$c->ledger->put( 'link', $link_key, ImportObject::PERSON_LINK, $link->id, '', $created ? LedgerMode::COPIED : LedgerMode::EXTERNAL, null, $c->run->id );
			$sum['links'] = ( $sum['links'] ?? 0 ) + 1;
		}
		$fresh = self::fresh( $person->id );
		if ( null !== $fresh && null === $fresh->user_id ) {
			$found = $page['accounts'][ $id ] ?? array();
			if ( 1 === count( $found ) ) {
				$sum['suggestions'] = 1;
				$this->finding(
					$c,
					PersonsSource::SUGGESTION,
					ImportObject::PERSON,
					$person->id,
					array(
						'user' => $found[0],
						'post' => $id,
					)
				);
			} elseif ( count( $found ) > 1 ) {
				$sum['ambiguous'] = 1;
				$this->finding(
					$c,
					'person_account_ambiguous',
					ImportObject::PERSON,
					$person->id,
					array(
						'users' => count( $found ),
						'post'  => $id,
					)
				);
			}
		}
		return $sum;
	}

	private function create( ImportContext $c, array $data ): Person {
		try {
			return Writer::get()->create_person( $data, $c->actor );
		} catch ( DomainError $e ) {
			if ( ErrorCode::SLUG_TAKEN !== $e->error || '' === (string) $data['slug'] ) {
				throw $e;
			}
			$data['slug'] = '';
			return Writer::get()->create_person( $data, $c->actor );
		}
	}

	private static function fresh( int $id ): ?Person {
		Services::person_repo()->forget();
		return Services::person_repo()->get( $id );
	}

	private static function links( array $ids ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $i ): bool => $i > 0 ) );
		if ( array() === $ids ) {
			return array();
		}
		return array_map( array( PersonLink::class, 'from_row' ), Db::rows( 'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id', array_merge( array( Db::table( 'person_links' ) ), $ids ) ) );
	}
}
