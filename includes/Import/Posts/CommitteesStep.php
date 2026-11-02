<?php

namespace RoosterLMS\Import\Posts;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\Import\Amelia\Steps\AmeliaStep;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Steps\OrgsStep;
use RoosterLMS\Import\OrgStructure;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Persons\GroupService;
use RoosterLMS\Persons\GroupState;
use RoosterLMS\Persons\PersonGroup;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\Persons\Vocabulary;

defined( 'ABSPATH' ) || exit;

final class CommitteesStep extends AmeliaStep {

	public const KEY = 'person_committees';

	public function key(): string {
		return self::KEY;
	}

	public function count( ImportContext $c ): StepCount {
		$choices = Options::for_context( $c );
		$terms   = self::terms( $choices );
		$out     = array_fill_keys( array( 'create', 'update', 'unchanged', 'kept', 'skipped', 'owners', 'orgs_create', 'orgs_matched', 'orgs_existing', 'orgs_archived', 'types_create', 'types_matched', 'pages', 'listings' ), 0 );
		$details = array();
		$owners  = array();
		foreach ( Options::owners( $choices ) as $term ) {
			$owner = $this->owner( $c, $choices, $term, $terms );
			++$out['owners'];
			$state = (string) $owner['state'];
			if ( 'create' === $state ) {
				++$out['orgs_create'];
			} elseif ( 'matched' === $state ) {
				++$out['orgs_matched'];
			} elseif ( in_array( $state, array( 'ledger', 'existing' ), true ) ) {
				++$out['orgs_existing'];
			}
			if ( self::archived_owner( $owner ) ) {
				++$out['orgs_archived'];
			}
			$owners[ $term ] = $owner;
		}
		$types    = array();
		$listings = Reader::listings( Options::committees( $choices ) );
		$pages    = self::pages( $listings );
		foreach ( Options::committees( $choices ) as $term ) {
			if ( ! isset( $terms[ $term ] ) ) {
				continue;
			}
			$owner = $this->owner( $c, $choices, $term, $terms, $owners );
			$type  = $this->type( $c, $choices, $term, $terms, $types );
			if ( 'create' === $type['state'] && ! isset( $types[ $type['key'] ] ) ) {
				++$out['types_create'];
			} elseif ( 'matched' === $type['state'] && ! isset( $types[ $type['key'] ] ) ) {
				++$out['types_matched'];
			}
			if ( '' !== $type['key'] ) {
				$types[ $type['key'] ] = $type;
			}
			$state = $this->assess( $c, $term, $terms, $owner, $type, $pages )['state'];
			++$out[ $state ];
			$out['pages'] += isset( $pages[ $term ] ) ? 1 : 0;
			$details[]     = array(
				'kind'  => 'committee',
				'term'  => $term,
				'owner' => (string) $owner['spec'],
				'type'  => (int) $type['id'],
				'page'  => (int) ( $pages[ $term ] ?? 0 ),
				'state' => $state,
			);
		}
		foreach ( $listings as $listing ) {
			++$out['listings'];
			$details[] = array(
				'kind'      => 'listing',
				'post'      => $listing['post'],
				'term'      => $listing['term'],
				'tag'       => $listing['tag'],
				'committee' => self::object( $c, 'term', (string) $listing['term'] ),
			);
		}
		return new StepCount( count( Options::committees( $choices ) ), $out, $details );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run || '' !== $after ) {
			return null;
		}
		Options::snapshot( $c );
		$choices = Options::for_context( $c );
		$terms   = self::terms( $choices );
		$sum     = array();
		$owners  = array();
		foreach ( Options::owners( $choices ) as $term ) {
			$owners[ $term ] = $this->ensure_owner( $c, $choices, $term, $terms, $sum );
		}
		$listings = Reader::listings( Options::committees( $choices ) );
		$pages    = self::pages( $listings );
		$types    = array();
		foreach ( Options::committees( $choices ) as $term ) {
			if ( ! isset( $terms[ $term ] ) ) {
				$this->finding( $c, 'person_category_missing', ImportObject::TERM, $term );
				$sum['skipped'] = ( $sum['skipped'] ?? 0 ) + 1;
				continue;
			}
			try {
				$outcome = Transaction::run( fn(): string => $this->ensure_committee( $c, $choices, $term, $terms, $owners, $types, $pages ) );
			} catch ( DomainError $e ) {
				$this->finding( $c, 'committee_refused', ImportObject::TERM, $term, self::error_detail( $e ) );
				$outcome = 'refused';
			}
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
		}
		foreach ( $listings as $listing ) {
			$this->finding(
				$c,
				'old_listing_shortcode',
				ImportObject::POST,
				$listing['post'],
				array(
					'term'      => $listing['term'],
					'committee' => self::object( $c, 'term', (string) $listing['term'] ),
					'tag'       => $listing['tag'],
				)
			);
		}
		$sum['listings'] = count( $listings );
		Services::person_repo()->forget();
		$this->totals( $c, $sum );
		return null;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		$writer = Writer::get();
		$force  = ! empty( $c->options['undo_force'] );
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::PAGE,
					$cur,
					$deadline,
					static function ( array $entries ) use ( $c, $force ): array {
						$done = array();
						foreach ( $entries as $entry ) {
							if ( Listings::TYPE !== $entry->source_type || Listings::restore( $entry, $force ) ) {
								$done[] = $entry->object_id;
							} else {
								$c->findings->add( $c->run->id, 'listing_edited', ImportObject::PAGE, $entry->object_id, array( 'post' => $entry->object_id ) );
							}
						}
						return $done;
					}
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::PERSON_GROUP,
					$cur,
					$deadline,
					static function ( array $entries ) use ( $c, $writer ): array {
						$done = array();
						foreach ( $entries as $entry ) {
							if ( $entry->object_id > 0 && LedgerMode::COPIED === $entry->mode ) {
								$writer->delete_group( $entry->object_id, $c->actor );
							}
							$done[] = $entry->object_id;
						}
						Services::person_repo()->forget();
						return $done;
					}
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::PERSON_GROUP_TYPE,
					$cur,
					$deadline,
					static function ( array $entries ) use ( $c, $writer ): array {
						$done = array();
						foreach ( $entries as $entry ) {
							if ( $entry->object_id > 0 && LedgerMode::COPIED === $entry->mode ) {
								$writer->delete_type( $entry->object_id, $c->actor );
							}
							$done[] = $entry->object_id;
						}
						Services::person_vocabularies()->forget();
						return $done;
					}
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::ORG,
					$cur,
					$deadline,
					static function ( array $entries ) use ( $c ): array {
						$copied = array_values( array_filter( $entries, static fn( LedgerEntry $e ): bool => LedgerMode::COPIED === $e->mode && $e->object_id > 0 ) );
						if ( array() !== $copied ) {
							OrgsStep::delete_orgs( $copied, (int) ( $c->options['undo_run'] ?? $c->run->id ), (int) ( $c->options['undo_actor'] ?? $c->run->actor_id ) );
						}
						return array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
					},
					10
				),
			)
		);
	}

	public static function targets( ImportContext $c, array $choices ): array {
		$out     = array();
		$entries = $c->ledger->get_many( 'term', array_map( 'strval', Options::committees( $choices ) ) );
		foreach ( $entries as $key => $entry ) {
			if ( $entry->object_id > 0 ) {
				$out[ (int) $key ] = array(
					'type' => PersonTarget::COMMITTEE,
					'id'   => $entry->object_id,
				);
			}
		}
		$owners = $c->ledger->get_many( 'owner', array_map( 'strval', Options::owners( $choices ) ) );
		foreach ( Options::owners( $choices ) as $term ) {
			$spec = (string) ( $choices['categories'][ $term ]['owner'] ?? 'new' );
			if ( 'new' === $spec ) {
				$id = ( $owners[ (string) $term ] ?? null )?->object_id ?? 0;
				if ( $id > 0 ) {
					$out[ $term ] = array(
						'type' => PersonTarget::ORG,
						'id'   => $id,
					);
				}
				continue;
			}
			if ( preg_match( '/^(org|category):(\d+)$/', $spec, $m ) ) {
				$out[ $term ] = array(
					'type' => 'org' === $m[1] ? PersonTarget::ORG : PersonTarget::CATEGORY,
					'id'   => (int) $m[2],
				);
			}
		}
		return $out;
	}

	public static function pages( array $listings ): array {
		$out = array();
		foreach ( $listings as $listing ) {
			if ( 'page' === $listing['type'] && 'publish' === $listing['status'] && ! isset( $out[ $listing['term'] ] ) ) {
				$out[ $listing['term'] ] = $listing['post'];
			}
		}
		return $out;
	}

	private static function terms( array $choices ): array {
		$out = array();
		foreach ( Options::stats( (string) $choices['headline_key'] ) as $row ) {
			$out[ $row['term_id'] ] = $row;
		}
		return $out;
	}

	private function owner( ImportContext $c, array $choices, int $term, array $terms, array $owners = array() ): array {
		$choice = (array) ( $choices['categories'][ $term ] ?? array() );
		$spec   = (string) ( $choice['owner'] ?? 'site' );
		$site   = array(
			'owner_type' => PersonTarget::SITE_OWNER,
			'owner_id'   => 0,
			'state'      => 'existing',
			'spec'       => 'site',
			'name'       => '',
		);
		if ( 'parent' === $spec ) {
			$parent = (int) ( $terms[ $term ]['parent'] ?? 0 );
			if ( $parent > 0 && 'owner' === ( $choices['categories'][ $parent ]['as'] ?? '' ) ) {
				return $owners[ $parent ] ?? $this->owner( $c, $choices, $parent, $terms );
			}
			return $site;
		}
		if ( 'site' === $spec ) {
			return $site;
		}
		if ( preg_match( '/^org:(\d+)$/', $spec, $m ) ) {
			return array(
				'owner_type' => PersonTarget::ORG->value,
				'owner_id'   => (int) $m[1],
				'state'      => Writer::get()->org_alive( (int) $m[1] ) ? 'existing' : 'missing',
				'spec'       => $spec,
				'name'       => '',
			);
		}
		if ( preg_match( '/^category:(\d+)$/', $spec, $m ) ) {
			return array(
				'owner_type' => PersonTarget::CATEGORY->value,
				'owner_id'   => (int) $m[1],
				'state'      => null !== Services::category_repo()->get( (int) $m[1] ) ? 'existing' : 'missing',
				'spec'       => $spec,
				'name'       => '',
			);
		}
		$name  = '' !== (string) ( $choice['name'] ?? '' ) ? (string) $choice['name'] : (string) ( $terms[ $term ]['name'] ?? '' );
		$name  = html_entity_decode( $name, ENT_QUOTES, 'UTF-8' );
		$entry = self::entry( $c, 'owner', (string) $term );
		$out   = array(
			'owner_type' => PersonTarget::ORG->value,
			'owner_id'   => 0,
			'state'      => 'create',
			'spec'       => 'new',
			'name'       => $name,
		);
		if ( null !== $entry && $entry->object_id > 0 ) {
			$out['owner_id'] = $entry->object_id;
			$out['state']    = Writer::get()->org_alive( $entry->object_id ) ? 'ledger' : 'deleted';
			return $out;
		}
		$match = '' === $name ? 0 : self::org_named( $name );
		if ( $match > 0 ) {
			$out['owner_id'] = $match;
			$out['state']    = 'matched';
		}
		return $out;
	}

	private static function org_named( string $name ): int {
		$want = Fold::fold( $name );
		foreach ( Db::rows( 'SELECT id, name FROM %i WHERE status <> %d ORDER BY status = %d DESC, id', Db::table( 'orgs' ), OrgStatus::DELETED->value, OrgStatus::ACTIVE->value ) as $row ) {
			if ( Fold::fold( (string) $row['name'] ) === $want ) {
				return (int) $row['id'];
			}
		}
		return 0;
	}

	private function ensure_owner( ImportContext $c, array $choices, int $term, array $terms, array &$sum ): array {
		$owner = $this->owner( $c, $choices, $term, $terms );
		if ( ! isset( $terms[ $term ] ) ) {
			$this->finding( $c, 'person_category_missing', ImportObject::TERM, $term );
			$owner['state'] = 'missing';
			return $owner;
		}
		$checksum = self::checksum( array( 'name' => $owner['name'] ) );
		switch ( $owner['state'] ) {
			case 'create':
				try {
					$owner['owner_id']  = (int) Transaction::run(
						function () use ( $c, $owner, $term, $checksum ): int {
							$id = Writer::get()->create_org( $owner['name'], $c->actor );
							$c->ledger->put( 'owner', (string) $term, ImportObject::ORG, $id, $checksum, LedgerMode::COPIED, null, $c->run->id );
							return $id;
						}
					);
					$owner['state']     = 'ledger';
					$sum['orgs_create'] = ( $sum['orgs_create'] ?? 0 ) + 1;
					OrgStructure::settle( $c, (int) $owner['owner_id'], false, $c->run->id );
				} catch ( DomainError $e ) {
					$this->finding( $c, 'owner_refused', ImportObject::TERM, $term, self::error_detail( $e ) );
					$owner['state'] = 'missing';
				}
				break;
			case 'matched':
				$c->ledger->put( 'owner', (string) $term, ImportObject::ORG, $owner['owner_id'], $checksum, LedgerMode::EXTERNAL, null, $c->run->id );
				$this->finding( $c, 'owner_org_matched', ImportObject::ORG, $owner['owner_id'], array( 'term' => $term ) );
				$sum['orgs_matched'] = ( $sum['orgs_matched'] ?? 0 ) + 1;
				$owner['state']      = 'ledger';
				break;
			case 'deleted':
				$this->finding( $c, 'owner_org_deleted', ImportObject::ORG, $owner['owner_id'], array( 'term' => $term ) );
				break;
			case 'missing':
				$this->finding( $c, 'owner_missing', ImportObject::TERM, $term, array( 'owner' => $owner['owner_id'] ) );
				break;
		}
		if ( self::archived_owner( $owner ) ) {
			$this->finding( $c, 'owner_org_archived', ImportObject::ORG, $owner['owner_id'], array( 'term' => $term ) );
			$sum['orgs_archived'] = ( $sum['orgs_archived'] ?? 0 ) + 1;
		}
		return $owner;
	}

	private static function archived_owner( array $owner ): bool {
		if ( PersonTarget::ORG->value !== (int) $owner['owner_type'] || (int) $owner['owner_id'] <= 0 || ! in_array( $owner['state'], array( 'existing', 'ledger', 'matched' ), true ) ) {
			return false;
		}
		$org = Services::org_repo()->get( (int) $owner['owner_id'] );
		return null !== $org && OrgStatus::ARCHIVED === $org->status;
	}

	private function type( ImportContext $c, array $choices, int $term, array $terms, array $seen ): array {
		$spec = (string) ( $choices['categories'][ $term ]['type'] ?? 'auto' );
		if ( 'none' === $spec ) {
			return array(
				'id'    => 0,
				'key'   => '',
				'state' => 'none',
				'name'  => '',
			);
		}
		if ( ctype_digit( $spec ) ) {
			$found = Services::person_vocabularies()->get_many( Vocabulary::GROUP_TYPE, array( (int) $spec ) );
			return array(
				'id'    => isset( $found[ (int) $spec ] ) ? (int) $spec : 0,
				'key'   => '',
				'state' => isset( $found[ (int) $spec ] ) ? 'chosen' : 'missing',
				'name'  => '',
			);
		}
		$name = trim( html_entity_decode( (string) ( $terms[ $term ]['name'] ?? '' ), ENT_QUOTES, 'UTF-8' ) );
		$key  = self::type_key( $name );
		if ( '' === $name ) {
			return array(
				'id'    => 0,
				'key'   => '',
				'state' => 'none',
				'name'  => '',
			);
		}
		if ( isset( $seen[ $key ] ) ) {
			return $seen[ $key ];
		}
		$entry = self::entry( $c, 'group_type', $key );
		if ( null !== $entry && $entry->object_id > 0 && array() !== Services::person_vocabularies()->get_many( Vocabulary::GROUP_TYPE, array( $entry->object_id ) ) ) {
			return array(
				'id'    => $entry->object_id,
				'key'   => $key,
				'state' => 'ledger',
				'name'  => $name,
			);
		}
		$want = Fold::fold( $name );
		foreach ( Services::person_vocabularies()->all( Vocabulary::GROUP_TYPE ) as $item ) {
			if ( Fold::fold( $item->name ) === $want ) {
				return array(
					'id'    => $item->id,
					'key'   => $key,
					'state' => 'matched',
					'name'  => $name,
				);
			}
		}
		return array(
			'id'    => 0,
			'key'   => $key,
			'state' => 'create',
			'name'  => $name,
		);
	}

	public static function type_key( string $name ): string {
		$folded = Fold::fold( trim( $name ) );
		return strlen( $folded ) <= 64 ? $folded : sha1( $folded );
	}

	private function assess( ImportContext $c, int $term, array $terms, array $owner, array $type, array $pages ): array {
		$name  = mb_substr( trim( html_entity_decode( (string) ( $terms[ $term ]['name'] ?? '' ), ENT_QUOTES, 'UTF-8' ) ), 0, 190 );
		$data  = array(
			'name'       => $name,
			'slug'       => Reader::slug( (string) ( $terms[ $term ]['slug'] ?? '' ), GroupService::SLUG_MAX ),
			'type_id'    => (int) $type['id'],
			'owner_type' => PersonTarget::SITE_OWNER === (int) $owner['owner_type'] ? 'site' : ( PersonTarget::tryFrom( (int) $owner['owner_type'] )?->slug() ?? 'site' ),
			'owner_id'   => (int) $owner['owner_id'],
			'page_id'    => (int) ( $pages[ $term ] ?? 0 ),
		);
		$sum   = self::checksum( $data );
		$entry = self::entry( $c, 'term', (string) $term );
		$group = null !== $entry && $entry->object_id > 0 ? Services::person_repo()->group( $entry->object_id ) : null;
		$out   = array(
			'state'    => 'create',
			'data'     => $data,
			'checksum' => $sum,
			'entry'    => $entry,
			'group'    => $group,
		);
		if ( in_array( $owner['state'], array( 'deleted', 'missing' ), true ) || '' === $name ) {
			$out['state'] = 'skipped';
		} elseif ( null !== $group ) {
			if ( $entry->checksum === $sum ) {
				$out['state'] = 'unchanged';
			} else {
				$out['state'] = ( $entry->prev['u'] ?? null ) === $group->updated_at ? 'update' : 'kept';
			}
		}
		return $out;
	}

	private function ensure_committee( ImportContext $c, array $choices, int $term, array $terms, array $owners, array &$types, array $pages ): string {
		$owner = $this->owner( $c, $choices, $term, $terms, $owners );
		if ( in_array( $owner['state'], array( 'deleted', 'missing', 'create' ), true ) ) {
			$this->finding( $c, 'committee_without_owner', ImportObject::TERM, $term );
			return 'skipped';
		}
		$type = $this->type( $c, $choices, $term, $terms, $types );
		if ( 'create' === $type['state'] ) {
			$type['id'] = Writer::get()->create_type( $type['name'], $c->actor );
			$c->ledger->put( 'group_type', $type['key'], ImportObject::PERSON_GROUP_TYPE, $type['id'], self::checksum( $type['name'] ), LedgerMode::COPIED, null, $c->run->id );
			$type['state'] = 'ledger';
		} elseif ( 'matched' === $type['state'] ) {
			$c->ledger->put( 'group_type', $type['key'], ImportObject::PERSON_GROUP_TYPE, $type['id'], self::checksum( $type['name'] ), LedgerMode::EXTERNAL, null, $c->run->id );
			$type['state'] = 'ledger';
		} elseif ( 'missing' === $type['state'] ) {
			$this->finding( $c, 'committee_type_missing', ImportObject::TERM, $term );
		}
		if ( '' !== $type['key'] ) {
			$types[ $type['key'] ] = $type;
		}
		$a = $this->assess( $c, $term, $terms, $owner, $type, $pages );
		switch ( $a['state'] ) {
			case 'skipped':
			case 'unchanged':
				return $a['state'];
			case 'kept':
				$this->finding( $c, 'committee_edited_kept', ImportObject::PERSON_GROUP, $a['group']->id, array( 'term' => $term ) );
				return 'kept';
			case 'update':
				$group = Writer::get()->update_group( $a['group']->id, self::without_empty_page( $a['data'] ), $c->actor );
				$c->ledger->put( 'term', (string) $term, ImportObject::PERSON_GROUP, $group->id, $a['checksum'], LedgerMode::COPIED, null, $c->run->id );
				self::set_prev( $c, 'term', (string) $term, array( 'u' => self::fresh_group( $group->id )?->updated_at ) );
				return 'update';
		}
		$data          = self::without_empty_page( $a['data'] );
		$data['state'] = GroupState::ACTIVE->slug();
		try {
			$group = Writer::get()->create_group( $data, $c->actor );
		} catch ( DomainError $e ) {
			if ( ErrorCode::SLUG_TAKEN !== $e->error ) {
				throw $e;
			}
			$data['slug'] = '';
			$group        = Writer::get()->create_group( $data, $c->actor );
		}
		$c->ledger->put( 'term', (string) $term, ImportObject::PERSON_GROUP, $group->id, $a['checksum'], LedgerMode::COPIED, array( 'u' => self::fresh_group( $group->id )?->updated_at ), $c->run->id );
		if ( null !== $a['entry'] ) {
			self::set_prev( $c, 'term', (string) $term, array( 'u' => self::fresh_group( $group->id )?->updated_at ) );
		}
		return 'create';
	}

	private static function without_empty_page( array $data ): array {
		if ( 0 === (int) ( $data['page_id'] ?? 0 ) ) {
			unset( $data['page_id'] );
		}
		return $data;
	}

	private static function fresh_group( int $id ): ?PersonGroup {
		Services::person_repo()->forget();
		return Services::person_repo()->group( $id );
	}

	public static function object( ImportContext $c, string $type, string $key ): int {
		return self::entry( $c, $type, $key )?->object_id ?? 0;
	}

	public static function set_prev( ImportContext $c, string $type, string $key, array $prev ): void {
		Db::query( 'UPDATE %i SET prev_json = %s WHERE source_lms = %s AND source_type = %s AND source_key = %s', Db::table( 'import_map' ), (string) wp_json_encode( $prev ), $c->ledger->source(), $type, $key );
	}

	public static function error_detail( DomainError $e ): array {
		return array_filter(
			array(
				'code'   => $e->error->value,
				'reason' => is_string( $e->data['reason'] ?? null ) ? $e->data['reason'] : '',
			)
		);
	}
}
