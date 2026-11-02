<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\Woo\Bundles;
use RoosterLMS\Plans\PlanKind;
use RoosterLMS\Plans\PlanStatus;

defined( 'ABSPATH' ) || exit;

final class PlansStep extends LdStep {

	public function key(): string {
		return 'plans';
	}

	protected function source_type(): string {
		return 'plan';
	}

	protected function object_type(): ImportObject {
		return ImportObject::PLAN;
	}

	public static function currency(): string {
		foreach ( array( 'learndash_settings_payments_defaults', 'learndash_settings_paypal', 'learndash_settings_stripe_connection' ) as $option ) {
			$value = RawReader::option( $option );
			$code  = is_array( $value ) ? strtoupper( RawReader::str( $value['currency'] ?? ( $value['paypal_currency'] ?? '' ) ) ) : '';
			if ( 1 === preg_match( '/^[A-Z]{3}$/', $code ) ) {
				return $code;
			}
		}
		return '';
	}

	private function items( ImportContext $c ): array {
		$site   = $this->site( $c );
		$out    = array();
		$groups = $site->groups_all( $c->options );
		$below  = LdSite::descendants( $groups );
		$gc     = $site->group_courses();
		$linked = SalesStep::linked();
		foreach ( LdSite::settings( array_keys( $groups ), LdSite::GROUP ) as $gid => $s ) {
			$type  = strtolower( RawReader::str( $s['group_price_type'] ?? '' ) );
			$price = LdSite::amount_minor( $s['group_price'] ?? ( $s[ 'group_price_type_' . $type . '_price' ] ?? '' ) );
			if ( ! in_array( $type, array( 'paynow', 'subscribe' ), true ) || null === $price || $price <= 0 ) {
				continue;
			}
			$posts = array();
			foreach ( $below[ $gid ] ?? array( $gid ) as $sub ) {
				$posts = array_merge( $posts, $gc[ $sub ] ?? array() );
			}
			$out[ 'g:' . $gid ] = array(
				'title'    => (string) $groups[ $gid ]['title'],
				'price'    => $price,
				'cycle'    => 'subscribe' === $type,
				'courses'  => RawReader::ids( $posts ),
				'status'   => (string) $groups[ $gid ]['status'],
				'products' => array_keys( array_filter( $linked, static fn( array $p ): bool => in_array( (int) $gid, $p['groups'], true ) ) ),
			);
		}
		$homes = array();
		foreach ( $site->course_groups( $c->options ) as $group ) {
			$homes[] = $group->home;
		}
		$posts = LdSite::posts( $homes );
		foreach ( $site->course_settings( $homes ) as $home => $s ) {
			if ( 'subscribe' !== LdSite::price_type( $s ) ) {
				continue;
			}
			$out[ 'c:' . $home ] = array(
				'title'    => (string) ( $posts[ $home ]['title'] ?? '' ),
				'price'    => LdSite::amount_minor( $s['course_price'] ?? ( $s['course_price_type_subscribe_price'] ?? '' ) ),
				'cycle'    => true,
				'courses'  => array( (int) $home ),
				'status'   => (string) ( $posts[ $home ]['status'] ?? '' ),
				'products' => array_keys( array_filter( $linked, static fn( array $p ): bool => array( (int) $home ) === $p['courses'] && array() === $p['groups'] ) ),
			);
		}
		return $out;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		return self::page_of( $this->items( $c ), $after, $limit );
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$map     = $this->site( $c )->course_map( $c->options );
		$courses = array();
		foreach ( (array) $data['courses'] as $post ) {
			if ( isset( $map[ (int) $post ] ) ) {
				$courses[] = (int) $map[ (int) $post ];
			}
		}
		$currency = self::currency();
		$fields   = array(
			'kind'   => PlanKind::INDIVIDUAL->value,
			'status' => PlanStatus::HIDDEN->value,
		);
		if ( '' !== $currency && null !== $data['price'] ) {
			$fields['display_price_minor'] = (int) $data['price'];
			$fields['currency']            = $currency;
		} elseif ( null !== $data['price'] ) {
			$this->finding( $c, 'plan_currency_unknown', ImportObject::PLAN, 0 );
		}
		if ( $data['cycle'] ) {
			$this->finding( $c, 'plan_billing_cycle', ImportObject::PLAN, 0 );
		}
		$title = trim( (string) $data['title'] );
		$plan  = null === $entry ? null : Services::plan_repo()->get( $entry->object_id );
		if ( null === $plan ) {
			$plan = Services::plans()->create( $fields, '' === $title ? $key : $title, $c->actor );
		} else {
			$plan = Services::plans()->update( $plan->id, Bundles::source_fields( $fields ), $c->actor );
		}
		Services::plans()->set_courses( $plan->id, array_values( array_unique( $courses ) ), array(), $c->actor );
		Bundles::announce(
			$c,
			LdSite::SOURCE,
			$key,
			$plan->id,
			array_values( array_unique( $courses ) ),
			(array) ( $data['products'] ?? array() ),
			array(
				'status'      => (string) ( $data['status'] ?? '' ),
				'cycle'       => (bool) $data['cycle'],
				'price_minor' => $data['price'],
				'currency'    => $currency,
			),
			null !== $entry ? $entry->run_id : 0
		);
		return new LmsWrite( ImportObject::PLAN, $plan->id );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		unset( $c );
		return ! Bundles::needs_offer( $entry->object_id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		Bundles::undo_offers( $c, array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
		$done = array();
		foreach ( $entries as $e ) {
			try {
				Services::plans()->delete( $e->object_id, $c->actor );
				$done[] = $e->object_id;
			} catch ( DomainError $ex ) {
				$this->finding( $c, 'plan_in_use', ImportObject::PLAN, $e->object_id, array( 'code' => $ex->error->value ) );
				$done[] = $e->object_id;
			}
		}
		return $done;
	}
}
