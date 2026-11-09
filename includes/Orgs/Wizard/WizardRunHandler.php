<?php

namespace RoosterLMS\Orgs\Wizard;

use RoosterLMS\Content\ObjectState;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Lock;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Slug;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunErrors;
use RoosterLMS\Jobs\RunHandler;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\Messages\Events;
use RoosterLMS\Orgs\MemberOutcome;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgKind;
use RoosterLMS\Orgs\OrgStatus;

defined( 'ABSPATH' ) || exit;

final class WizardRunHandler implements RunHandler, RunErrors {

	public const ERROR_FINDINGS = array( 'create_failed', 'link_failed', 'catalogue_failed' );

	public const MEMBERS_BATCH = 200;

	public const LOCK = 'org_wizard';

	public function kind(): string {
		return OrgWizard::RUN;
	}

	public function batch( Run $run, array $cursor, float $deadline ): ?array {
		return Events::silently( fn(): ?array => $this->step( $run, $cursor, $deadline ) );
	}

	public function errors( Run $run ): int {
		$n = 0;
		foreach ( (array) ( $run->totals['findings'] ?? array() ) as $finding ) {
			if ( is_array( $finding ) && in_array( (string) ( $finding['code'] ?? '' ), self::ERROR_FINDINGS, true ) ) {
				$n += max( 1, (int) ( $finding['count'] ?? 1 ) );
			}
		}
		return $n;
	}

	public function finish( Run $run, RunStatus $status ): void {
		CategoryLinks::forget();
		if ( RunStatus::DONE !== $status && ! isset( $run->totals['ledger_end'] ) ) {
			$cursor = $run->cursor;
			if ( ! isset( $cursor['ledger_end'] ) ) {
				$cursor['ledger_end'] = RunEvents::max_id();
			}
			Services::runs()->add_totals( $run->id, self::totals( $cursor ) );
		}
	}

	private function step( Run $run, array $cursor, float $deadline ): ?array {
		$req   = WizardRequest::from_array( $run->options );
		$actor = $run->actor();
		if ( array() === $cursor ) {
			return array(
				'phase'        => 'orgs',
				'ledger_start' => RunEvents::max_id(),
				'i'            => 0,
				'step'         => '',
				'pending'      => array(),
				'orgs'         => array(),
				'events'       => array(),
				'multi_todo'   => array(),
				'multi'        => array(),
				'queue'        => array(),
				'pos'          => 0,
				'mark'         => 0,
				'elsewhere'    => array(),
				'refused'      => 0,
			);
		}
		switch ( (string) ( $cursor['phase'] ?? 'orgs' ) ) {
			case 'orgs':
				return $this->item( $req, $cursor, $actor );
			case 'plan':
				return $this->plan( $req, $cursor );
			case 'multi':
				return $this->multi( $cursor, $actor );
			case 'members':
				return $this->members( $cursor, $actor, $deadline );
			case 'finish':
				if ( ! isset( $run->totals['ledger_end'] ) ) {
					Services::runs()->add_totals( $run->id, self::totals( $cursor ) );
				}
				return null;
		}
		return null;
	}

	private function item( WizardRequest $req, array $cursor, Actor $actor ): array {
		$i = (int) $cursor['i'];
		if ( $i >= count( $req->items() ) ) {
			$cursor['phase'] = 'plan';
			return $cursor;
		}
		switch ( (string) ( $cursor['step'] ?? '' ) ) {
			case '':
				return $this->resolve( $req, $cursor, $i );
			case 'create':
				return $this->create( $req, $cursor, $i, $actor );
			case 'structure':
				return $this->structure( $req, $cursor, $i, $actor );
			case 'kind':
				return $this->write_kind( $req, $cursor, $i, $actor );
			case 'link':
				return $this->link( $req, $cursor, $i, $actor );
			case 'catalogue':
				return $this->catalogue( $req, $cursor, $i, $actor );
			case 'logo':
				return $this->logo( $cursor, $i, $actor );
		}
		return self::next_item( $cursor );
	}

	private function resolve( WizardRequest $req, array $cursor, int $i ): array {
		$category = WizardRequest::PATH_CATEGORIES === $req->path ? (int) $req->items()[ $i ] : 0;
		$labels   = $category > 0 ? WizardPlanner::category_names( array( $category ) ) : array();
		CategoryLinks::forget();
		$found = WizardPlanner::resolve( $req, $i, WizardPlanner::name_index(), $labels );
		$entry = array(
			'key'         => $i,
			'org_id'      => $found['org_id'],
			'name'        => $found['name'],
			'action'      => $found['action'],
			'category_id' => $category,
			'created'     => false,
			'skipped'     => false,
			'structure'   => '',
			'link'        => false,
			'courses'     => array(),
			'logo'        => 0,
			'members'     => array(),
			'findings'    => array(),
		);
		if ( '' !== $found['found'] ) {
			$entry['findings'][] = self::finding( $found['found'], 1, $found['org_id'], $category );
		}
		$cursor['orgs'][ $i ] = $entry;
		if ( 'create' === $found['action'] ) {
			if ( '' === trim( $found['name'] ) ) {
				$cursor['orgs'][ $i ]['skipped'] = true;
				return self::next_item( $cursor );
			}
			$cursor['step']    = 'create';
			$cursor['pending'] = array( 'mark' => RunEvents::max_id() );
			return $cursor;
		}
		$org = Services::org_repo()->get( (int) $found['org_id'] );
		if ( null === $org ) {
			$cursor['orgs'][ $i ]['skipped'] = true;
			return self::next_item( $cursor );
		}
		if ( 'apply' !== $found['action'] && OrgStatus::ACTIVE !== $org->status ) {
			return self::next_item( $cursor );
		}
		return self::prepare_structure( $req, $cursor, $org->id );
	}

	private static function prepare_structure( WizardRequest $req, array $cursor, int $org_id ): array {
		$plan              = StructureFit::plan( $org_id, $req->template, Actor::system() );
		$cursor['step']    = 'structure';
		$cursor['pending'] = array(
			'mark'   => RunEvents::max_id(),
			'status' => $plan['status'],
			'units'  => $plan['units'],
		);
		return $cursor;
	}

	private function create( WizardRequest $req, array $cursor, int $i, Actor $actor ): array {
		$entry = $cursor['orgs'][ $i ];
		$mark  = (int) ( $cursor['pending']['mark'] ?? 0 );
		$taken = array();
		foreach ( (array) $cursor['orgs'] as $other ) {
			if ( ! empty( $other['created'] ) ) {
				$taken[] = (int) $other['org_id'];
			}
		}
		$org_id  = RunEvents::created_since( $mark, $actor->user_id, (string) $entry['name'], $taken );
		$created = $org_id > 0;
		if ( ! $created ) {
			try {
				list( $org_id, $created ) = Transaction::run(
					static function () use ( $entry, $req, $actor ): array {
						Lock::exclusive( self::LOCK );
						$same = WizardPlanner::name_index()[ Fold::fold( (string) $entry['name'] ) ] ?? 0;
						if ( $same > 0 ) {
							return array( (int) $same, false );
						}
						$org = Services::orgs()->create( (string) $entry['name'], self::slug_for( (string) $entry['name'] ), $actor, '', 0, '', $req->template );
						return array( $org->id, true );
					}
				);
			} catch ( DomainError $e ) {
				unset( $e );
				$cursor['orgs'][ $i ]['skipped']    = true;
				$cursor['orgs'][ $i ]['findings'][] = self::finding( 'create_failed', 1, 0, (int) $entry['category_id'] );
				return self::next_item( $cursor );
			}
		}
		Services::org_repo()->forget( (int) $org_id );
		$org = Services::org_repo()->get( (int) $org_id );
		if ( null === $org ) {
			$cursor['orgs'][ $i ]['skipped'] = true;
			return self::next_item( $cursor );
		}
		$cursor['orgs'][ $i ]['org_id'] = $org->id;
		if ( $created ) {
			$cursor['orgs'][ $i ]['name']    = $org->name;
			$cursor['orgs'][ $i ]['created'] = true;
			$cursor['events']                = RunEvents::collect( (array) $cursor['events'], array( $org->id ), $mark, $actor->user_id );
			return self::prepare_kind( $req, $cursor, $i );
		}
		$cursor['orgs'][ $i ]['action']     = 'link';
		$cursor['orgs'][ $i ]['findings'][] = self::finding( 'name_exists', 1, $org->id, (int) $entry['category_id'] );
		if ( OrgStatus::ACTIVE !== $org->status ) {
			return self::next_item( $cursor );
		}
		return self::prepare_structure( $req, $cursor, $org->id );
	}

	private function structure( WizardRequest $req, array $cursor, int $i, Actor $actor ): array {
		$org_id   = (int) $cursor['orgs'][ $i ]['org_id'];
		$category = (int) $cursor['orgs'][ $i ]['category_id'];
		$pending  = (array) $cursor['pending'];
		$fit      = StructureFit::apply( $org_id, $req->template, $actor );
		$status   = $fit['status'];
		$units    = (int) $fit['units'];
		if ( StructureFit::SAME === $status && in_array( (string) ( $pending['status'] ?? '' ), array( StructureFit::APPLIED, StructureFit::KEPT ), true ) ) {
			$status = (string) $pending['status'];
			$units  = (int) ( $pending['units'] ?? 0 );
		}
		$cursor['orgs'][ $i ]['structure'] = $status;
		$cursor['events']                  = RunEvents::collect( (array) $cursor['events'], array( $org_id ), (int) ( $pending['mark'] ?? 0 ), $actor->user_id );
		if ( StructureFit::SKIPPED === $status ) {
			$cursor['orgs'][ $i ]['skipped']    = true;
			$cursor['orgs'][ $i ]['findings'][] = self::finding( 'structure_needs_mapping', 1, $org_id, $category );
			return self::next_item( $cursor );
		}
		if ( StructureFit::KEPT === $status ) {
			$cursor['orgs'][ $i ]['findings'][] = self::finding( 'units_kept', $units, $org_id, $category );
		}
		return self::prepare_kind( $req, $cursor, $i );
	}

	private static function prepare_kind( WizardRequest $req, array $cursor, int $i ): array {
		$org_id = (int) $cursor['orgs'][ $i ]['org_id'];
		$text   = OrgKind::resolve( $req->kind, $req->template )['text'];
		if ( '' === $text ) {
			return self::prepare_link( $req, $cursor, $i );
		}
		Services::org_repo()->forget( $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org || $org->settings->kind === $text ) {
			return self::prepare_link( $req, $cursor, $i );
		}
		$cursor['step']    = 'kind';
		$cursor['pending'] = array(
			'mark'   => RunEvents::max_id(),
			'before' => $org->settings->kind,
		);
		return $cursor;
	}

	private function write_kind( WizardRequest $req, array $cursor, int $i, Actor $actor ): array {
		$org_id = (int) $cursor['orgs'][ $i ]['org_id'];
		$texts  = OrgKind::resolve( $req->kind, $req->template );
		Services::org_repo()->forget( $org_id );
		$org     = Services::org_repo()->get( $org_id );
		$written = null !== $org && $org->settings->kind === $texts['text'];
		if ( null !== $org && ! $written ) {
			try {
				Services::orgs()->update_settings( $org_id, array( 'kind' => $texts['text'] ), $actor, false );
				$written = true;
			} catch ( DomainError $e ) {
				unset( $e );
			}
		}
		if ( $written ) {
			$cursor['orgs'][ $i ]['kind'] = array( (string) ( $cursor['pending']['before'] ?? '' ), $texts['text'] );
			$text                         = $texts['text'];
			$i18n                         = $texts['i18n'];
			Transaction::after_commit(
				static function () use ( $org_id, $text, $i18n ): void {
					OrgKind::import( $org_id, $text, $i18n );
				}
			);
		}
		$cursor['events'] = RunEvents::collect( (array) $cursor['events'], array( $org_id ), (int) ( $cursor['pending']['mark'] ?? 0 ), $actor->user_id );
		return self::prepare_link( $req, $cursor, $i );
	}

	private static function prepare_link( WizardRequest $req, array $cursor, int $i ): array {
		$category = (int) $cursor['orgs'][ $i ]['category_id'];
		$org_id   = (int) $cursor['orgs'][ $i ]['org_id'];
		if ( $category <= 0 ) {
			return self::next_item( $cursor );
		}
		Services::org_repo()->forget( $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org || OrgStatus::ACTIVE !== $org->status ) {
			return self::next_item( $cursor );
		}
		CategoryLinks::forget();
		if ( CategoryLinks::org_for( $category ) === $org_id ) {
			return self::prepare_catalogue( $req, $cursor, $i );
		}
		$cursor['step']    = 'link';
		$cursor['pending'] = array( 'mark' => RunEvents::max_id() );
		return $cursor;
	}

	private function link( WizardRequest $req, array $cursor, int $i, Actor $actor ): array {
		$category = (int) $cursor['orgs'][ $i ]['category_id'];
		$org_id   = (int) $cursor['orgs'][ $i ]['org_id'];
		CategoryLinks::forget();
		if ( CategoryLinks::org_for( $category ) === $org_id ) {
			$cursor['orgs'][ $i ]['link'] = true;
		} else {
			try {
				CategoryLinks::link( $org_id, $category, $req->subtree, $actor );
				$cursor['orgs'][ $i ]['link'] = true;
			} catch ( DomainError $e ) {
				unset( $e );
				$cursor['orgs'][ $i ]['findings'][] = self::finding( 'link_failed', 1, $org_id, $category );
			}
		}
		$cursor['events'] = RunEvents::collect( (array) $cursor['events'], array( $org_id ), (int) ( $cursor['pending']['mark'] ?? 0 ), $actor->user_id );
		return self::prepare_catalogue( $req, $cursor, $i );
	}

	private static function prepare_catalogue( WizardRequest $req, array $cursor, int $i ): array {
		$category = (int) $cursor['orgs'][ $i ]['category_id'];
		$org_id   = (int) $cursor['orgs'][ $i ]['org_id'];
		$courses  = WizardPlanner::courses( $category, $req->subtree );
		if ( array() === $courses ) {
			$cursor['orgs'][ $i ]['findings'][] = self::finding( 'no_courses', 1, $org_id, $category );
			return self::prepare_logo( $req, $cursor, $i );
		}
		$missing = array_values( array_diff( $courses, self::in_catalogue( $org_id, $courses ) ) );
		if ( array() === $missing ) {
			return self::prepare_logo( $req, $cursor, $i );
		}
		$cursor['step']    = 'catalogue';
		$cursor['pending'] = array(
			'mark'    => RunEvents::max_id(),
			'missing' => $missing,
		);
		return $cursor;
	}

	private static function in_catalogue( int $org_id, array $courses ): array {
		if ( array() === $courses ) {
			return array();
		}
		global $wpdb;
		return array_map( 'intval', Db::col( SqlPart::of( 'SELECT course_id FROM %i WHERE org_id = %d', Db::table( 'org_catalogue' ), $org_id )->add( SqlPart::and_in( 'course_id', $courses ) )->add( ' /* outside-tx */' ) ) );
	}

	private function catalogue( WizardRequest $req, array $cursor, int $i, Actor $actor ): array {
		$category = (int) $cursor['orgs'][ $i ]['category_id'];
		$org_id   = (int) $cursor['orgs'][ $i ]['org_id'];
		$missing  = array_map( 'intval', (array) ( $cursor['pending']['missing'] ?? array() ) );
		$done     = self::in_catalogue( $org_id, $missing );
		$still    = array_values( array_diff( $missing, $done ) );
		$added    = array();
		if ( array() !== $still ) {
			global $wpdb;
			$active = array_map( 'intval', Db::col( SqlPart::of( 'SELECT id FROM %i WHERE state = %d', Db::table( 'courses' ), ObjectState::ACTIVE->value )->add( SqlPart::and_in( 'id', $still ) )->add( ' /* outside-tx */' ) ) );
			if ( array() !== $active ) {
				try {
					Services::catalogue()->add( $org_id, $active, $actor );
					$added = $active;
				} catch ( DomainError $e ) {
					unset( $e );
					$cursor['orgs'][ $i ]['findings'][] = self::finding( 'catalogue_failed', 1, $org_id, $category );
				}
			}
		}
		$all = array_values( array_unique( array_merge( $done, $added ) ) );
		sort( $all );
		$cursor['orgs'][ $i ]['courses'] = $all;
		$cursor['events']                = RunEvents::collect( (array) $cursor['events'], array( $org_id ), (int) ( $cursor['pending']['mark'] ?? 0 ), $actor->user_id );
		return self::prepare_logo( $req, $cursor, $i );
	}

	private static function prepare_logo( WizardRequest $req, array $cursor, int $i ): array {
		$category = (int) $cursor['orgs'][ $i ]['category_id'];
		$org_id   = (int) $cursor['orgs'][ $i ]['org_id'];
		$image    = (int) ( Services::category_repo()->get( $category )?->image_id ?? 0 );
		if ( ! $req->logos || $image <= 0 ) {
			return self::next_item( $cursor );
		}
		Services::org_repo()->forget( $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			return self::next_item( $cursor );
		}
		if ( null !== $org->logo_id ) {
			$cursor['orgs'][ $i ]['findings'][] = self::finding( 'logo_kept', 1, $org_id, $category );
			return self::next_item( $cursor );
		}
		$cursor['step']    = 'logo';
		$cursor['pending'] = array(
			'mark'  => RunEvents::max_id(),
			'image' => $image,
		);
		return $cursor;
	}

	private function logo( array $cursor, int $i, Actor $actor ): array {
		$category = (int) $cursor['orgs'][ $i ]['category_id'];
		$org_id   = (int) $cursor['orgs'][ $i ]['org_id'];
		$image    = (int) ( $cursor['pending']['image'] ?? 0 );
		Services::org_repo()->forget( $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( null !== $org && $org->logo_id === $image ) {
			$cursor['orgs'][ $i ]['logo'] = $image;
		} elseif ( null !== $org && null === $org->logo_id ) {
			try {
				Services::orgs()->set_branding( $org_id, $image, $org->brand_color, $org->settings->email_footer, $org->settings->sender_name, $actor );
				$cursor['orgs'][ $i ]['logo'] = $image;
			} catch ( DomainError $e ) {
				unset( $e );
			}
		} elseif ( null !== $org ) {
			$cursor['orgs'][ $i ]['findings'][] = self::finding( 'logo_kept', 1, $org_id, $category );
		}
		$cursor['events'] = RunEvents::collect( (array) $cursor['events'], array( $org_id ), (int) ( $cursor['pending']['mark'] ?? 0 ), $actor->user_id );
		return self::next_item( $cursor );
	}

	private static function next_item( array $cursor ): array {
		$cursor['i']       = (int) $cursor['i'] + 1;
		$cursor['step']    = '';
		$cursor['pending'] = array();
		return $cursor;
	}

	public static function slug_for( string $name ): string {
		$base = Slug::from_name( $name, 100, '-' );
		if ( '' === $base ) {
			return '';
		}
		return Slug::unique(
			$base,
			static fn( string $slug ): bool => null !== Db::value( 'SELECT id FROM %i WHERE slug = %s /* outside-tx */', Db::table( 'orgs' ), $slug ),
			100,
			'-'
		);
	}

	public static function run_orgs( array $entries ): array {
		$ids = array();
		foreach ( $entries as $entry ) {
			if ( empty( $entry['skipped'] ) && (int) ( $entry['org_id'] ?? 0 ) > 0 ) {
				$ids[] = (int) $entry['org_id'];
			}
		}
		$active = array();
		foreach ( Services::org_repo()->get_many( $ids ) as $org ) {
			$active[ $org->id ] = OrgStatus::ACTIVE === $org->status;
		}
		$out  = array();
		$seen = array();
		foreach ( $entries as $idx => $entry ) {
			$org_id = (int) ( $entry['org_id'] ?? 0 );
			if ( ! empty( $entry['skipped'] ) || $org_id <= 0 || empty( $active[ $org_id ] ) || isset( $seen[ $org_id ] ) ) {
				continue;
			}
			$seen[ $org_id ]   = true;
			$out[ (int) $idx ] = $org_id;
		}
		return $out;
	}

	private function plan( WizardRequest $req, array $cursor ): array {
		$entries = (array) $cursor['orgs'];
		$orgs    = self::run_orgs( $entries );
		$merged  = self::merge_desired( self::desired( $req, $entries ), $entries, $orgs );
		$plan    = WizardPlanner::member_plan( $merged, $orgs );
		$todo    = array();
		foreach ( $plan['multi'] as $idx ) {
			$org_id = (int) ( $orgs[ $idx ] ?? 0 );
			if ( $org_id > 0 && ! in_array( $org_id, $todo, true ) ) {
				$todo[] = $org_id;
			}
		}
		$queue = array();
		foreach ( $plan['adds'] as $idx => $users ) {
			foreach ( $users as $user => $pair ) {
				$queue[] = array( (int) $idx, (int) $user, (int) ( $merged[ $idx ][ $user ] ?? $pair[0] ), (int) $pair[1] );
			}
		}
		$cursor['multi_todo'] = $todo;
		$cursor['elsewhere']  = $plan['elsewhere'];
		$cursor['queue']      = $queue;
		$cursor['pos']        = 0;
		$cursor['mark']       = RunEvents::max_id();
		$cursor['phase']      = array() !== $todo ? 'multi' : self::after_multi( $cursor );
		if ( 'finish' === $cursor['phase'] ) {
			$cursor['ledger_end'] = $cursor['mark'];
		}
		return $cursor;
	}

	public static function merge_desired( array $desired, array $entries, array $orgs ): array {
		$first  = array_flip( $orgs );
		$merged = array();
		foreach ( $desired as $idx => $wanted ) {
			$key = $first[ (int) ( $entries[ $idx ]['org_id'] ?? 0 ) ] ?? null;
			if ( null === $key ) {
				continue;
			}
			foreach ( $wanted as $user => $bits ) {
				$merged[ $key ][ $user ] = ( $merged[ $key ][ $user ] ?? 0 ) | (int) $bits;
			}
		}
		return $merged;
	}

	private static function after_multi( array $cursor ): string {
		return array() === (array) $cursor['queue'] ? 'finish' : 'members';
	}

	private function multi( array $cursor, Actor $actor ): array {
		$multi = array_map( 'intval', (array) $cursor['multi'] );
		foreach ( array_map( 'intval', (array) $cursor['multi_todo'] ) as $org_id ) {
			Services::org_repo()->forget( $org_id );
			$org = Services::org_repo()->get( $org_id );
			if ( null === $org ) {
				continue;
			}
			if ( ! $org->settings->multi_org ) {
				try {
					Services::orgs()->update_settings( $org_id, array( 'multi_org' => true ), $actor );
				} catch ( DomainError $e ) {
					unset( $e );
					continue;
				}
			}
			if ( ! in_array( $org_id, $multi, true ) ) {
				$multi[] = $org_id;
			}
		}
		$cursor['multi']  = $multi;
		$cursor['events'] = RunEvents::collect( (array) $cursor['events'], (array) $cursor['multi_todo'], (int) $cursor['mark'], $actor->user_id );
		$cursor['mark']   = RunEvents::max_id();
		$cursor['phase']  = self::after_multi( $cursor );
		if ( 'finish' === $cursor['phase'] ) {
			$cursor['ledger_end'] = $cursor['mark'];
		}
		return $cursor;
	}

	public static function desired( WizardRequest $req, array $entries, ?array $courses = null ): array {
		$managers = array();
		foreach ( $req->manager_ids as $user ) {
			if ( false !== get_userdata( $user ) ) {
				$managers[] = (int) $user;
			}
		}
		$active = array();
		$ids    = array_filter( array_map( static fn( array $e ): int => (int) $e['org_id'], $entries ) );
		foreach ( Services::org_repo()->get_many( array_values( $ids ) ) as $org ) {
			$active[ $org->id ] = OrgStatus::ACTIVE === $org->status;
		}
		$learners = array();
		if ( WizardRequest::PATH_CATEGORIES === $req->path && $req->members ) {
			$cats = array();
			foreach ( $entries as $entry ) {
				if ( empty( $entry['skipped'] ) && (int) $entry['category_id'] > 0 ) {
					$cats[ (int) $entry['category_id'] ] = (int) $entry['category_id'];
				}
			}
			$courses ??= WizardPlanner::courses_many( array_values( $cats ), $req->subtree );
			$groups    = array();
			foreach ( $cats as $cat ) {
				$groups[ $cat ] = $courses[ $cat ] ?? array();
			}
			$learners = WizardPlanner::learners_many( $groups );
		}
		$out = array();
		foreach ( $entries as $idx => $entry ) {
			if ( ! empty( $entry['skipped'] ) ) {
				continue;
			}
			$org_id = (int) $entry['org_id'];
			if ( $org_id > 0 && empty( $active[ $org_id ] ) ) {
				continue;
			}
			$wanted = array();
			foreach ( $learners[ (int) $entry['category_id'] ] ?? array() as $user ) {
				$wanted[ $user ] = MemberRole::LEARNER->value;
			}
			foreach ( $managers as $user ) {
				$wanted[ $user ] = ( $wanted[ $user ] ?? 0 ) | MemberRole::MANAGER->value;
			}
			if ( array() !== $wanted ) {
				$out[ $idx ] = $wanted;
			}
		}
		return $out;
	}

	private function members( array $cursor, Actor $actor, float $deadline ): array {
		$queue   = array_values( (array) $cursor['queue'] );
		$pos     = (int) $cursor['pos'];
		$mark    = (int) $cursor['mark'];
		$done    = 0;
		$touched = array();
		$replay  = null;
		while ( $pos < count( $queue ) && $done < self::MEMBERS_BATCH && ( 0 === $done || microtime( true ) < $deadline ) ) {
			list( $idx, $user, $wanted, $planned ) = array_map( 'intval', (array) $queue[ $pos ] );
			++$pos;
			++$done;
			$org_id = (int) ( $cursor['orgs'][ $idx ]['org_id'] ?? 0 );
			if ( $org_id <= 0 ) {
				continue;
			}
			$touched[ $org_id ] = $org_id;
			try {
				list( $result, $current, $roles ) = Transaction::run(
					static function () use ( $org_id, $user, $wanted, $actor ): array {
						Services::people()->lock( $user );
						$current = (int) Db::value( 'SELECT roles FROM %i WHERE org_id = %d AND user_id = %d AND left_at IS NULL FOR UPDATE', Db::table( 'org_members' ), $org_id, $user );
						$roles   = $current | $wanted;
						if ( $roles === $current ) {
							return array( null, $current, $roles );
						}
						return array( Services::members()->add( $org_id, $user, $roles, $actor ), $current, $roles );
					}
				);
			} catch ( DomainError $e ) {
				if ( ErrorCode::MEMBER_ELSEWHERE === $e->error ) {
					if ( ! in_array( $user, (array) $cursor['elsewhere'], true ) ) {
						$cursor['elsewhere'][] = $user;
					}
				} else {
					$cursor['refused'] = (int) $cursor['refused'] + 1;
				}
				continue;
			}
			if ( null === $result ) {
				if ( $current === ( $planned | $wanted ) && ( $planned | $wanted ) !== $planned && ! isset( $cursor['orgs'][ $idx ]['members'][ (string) $user ] ) ) {
					if ( null === $replay ) {
						$batch_orgs = array();
						foreach ( $queue as $row ) {
							$batch_orgs[] = (int) ( $cursor['orgs'][ (int) $row[0] ]['org_id'] ?? 0 );
						}
						$replay = RunEvents::members_since( $mark, $actor->user_id, $batch_orgs );
					}
					if ( isset( $replay[ $org_id ][ $user ] ) ) {
						$cursor['orgs'][ $idx ]['members'][ (string) $user ] = array( $current, $planned );
					}
				}
				continue;
			}
			if ( in_array( $result->outcome, array( MemberOutcome::ADDED, MemberOutcome::REJOINED ), true ) ) {
				$cursor['orgs'][ $idx ]['members'][ (string) $user ] = array( $roles, 0 );
			} elseif ( MemberOutcome::ROLES_CHANGED === $result->outcome ) {
				$cursor['orgs'][ $idx ]['members'][ (string) $user ] = array( $roles, $current );
			}
		}
		$cursor['events'] = RunEvents::collect( (array) $cursor['events'], array_values( $touched ), $mark, $actor->user_id );
		$cursor['mark']   = RunEvents::max_id();
		$cursor['pos']    = $pos;
		if ( $pos >= count( $queue ) ) {
			$cursor['phase']      = 'finish';
			$cursor['queue']      = array();
			$cursor['ledger_end'] = $cursor['mark'];
		}
		return $cursor;
	}

	public static function totals( array $cursor ): array {
		$new         = 0;
		$existing    = 0;
		$people      = array();
		$memberships = 0;
		$courses     = array();
		$findings    = array();
		$seen        = array();
		foreach ( (array) ( $cursor['orgs'] ?? array() ) as $entry ) {
			foreach ( (array) ( $entry['findings'] ?? array() ) as $finding ) {
				$findings[] = $finding;
			}
			if ( ! empty( $entry['skipped'] ) || (int) ( $entry['org_id'] ?? 0 ) <= 0 ) {
				continue;
			}
			if ( ! empty( $entry['created'] ) ) {
				++$new;
			} elseif ( ! isset( $seen[ (int) $entry['org_id'] ] ) ) {
				++$existing;
			}
			$seen[ (int) $entry['org_id'] ] = true;
			foreach ( array_keys( (array) ( $entry['members'] ?? array() ) ) as $user ) {
				$people[ (int) $user ] = true;
				++$memberships;
			}
			foreach ( (array) ( $entry['courses'] ?? array() ) as $course ) {
				$courses[ (int) $course ] = true;
			}
		}
		$elsewhere = count( array_unique( array_map( 'intval', (array) ( $cursor['elsewhere'] ?? array() ) ) ) );
		if ( $elsewhere > 0 ) {
			$findings[] = self::finding( 'member_elsewhere', $elsewhere );
		}
		if ( (int) ( $cursor['refused'] ?? 0 ) > 0 ) {
			$findings[] = self::finding( 'member_refused', (int) $cursor['refused'] );
		}
		return array(
			'orgs_new'      => $new,
			'orgs_existing' => $existing,
			'members'       => count( $people ),
			'memberships'   => $memberships,
			'courses'       => count( $courses ),
			'multi_org'     => count( (array) ( $cursor['multi'] ?? array() ) ),
			'findings'      => $findings,
			'ledger_start'  => (int) ( $cursor['ledger_start'] ?? 0 ),
			'ledger_end'    => (int) ( $cursor['ledger_end'] ?? 0 ),
		);
	}

	public static function finding( string $code, int $count, int $org_id = 0, int $category_id = 0 ): array {
		$out = array(
			'code'  => $code,
			'count' => $count,
		);
		if ( $org_id > 0 ) {
			$out['org_id'] = $org_id;
		}
		if ( $category_id > 0 ) {
			$out['category_id'] = $category_id;
		}
		return $out;
	}
}
