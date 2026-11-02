<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Maps;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\Woo\Bundles;
use RoosterLMS\Plans\PlanCta;
use RoosterLMS\Plans\PlanKind;
use RoosterLMS\Plans\PlanPeriod;
use RoosterLMS\Plans\PlanStatus;

defined( 'ABSPATH' ) || exit;

final class PlansStep extends LpStep {

	public const COURSE_KEYS = array( '_lp_package_courses', '_lp_package_course_ids', '_lp_course_ids', '_lp_courses' );

	public function key(): string {
		return 'plans';
	}

	protected function source_type(): string {
		return 'plan';
	}

	protected function object_type(): ImportObject {
		return ImportObject::PLAN;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$rows     = RawReader::posts( array( Reader::PACKAGE ), $this->opts( $c ), self::after_id( $after ), $limit, array( 'ID', 'post_title', 'post_status' ) );
		$meta     = Reader::meta( array_keys( $rows ), array_merge( self::COURSE_KEYS, array( '_lp_package_price', '_lp_regular_price', '_lp_price', '_lp_sale_price' ) ) );
		$currency = strtoupper( RawReader::str( RawReader::option( 'learn_press_currency' ) ) );
		$out      = array();
		foreach ( $rows as $id => $row ) {
			$m       = $meta[ $id ] ?? array();
			$courses = array();
			foreach ( self::COURSE_KEYS as $key ) {
				$courses = array() !== $courses ? $courses : Reader::id_list( $m[ $key ] ?? array() );
			}
			$price = '';
			foreach ( array( '_lp_sale_price', '_lp_package_price', '_lp_regular_price', '_lp_price' ) as $key ) {
				$value = RawReader::str( $m[ $key ] ?? '' );
				$price = '' !== $price ? $price : ( is_numeric( $value ) && (float) $value > 0 ? $value : '' );
			}
			$out[ $id ] = array(
				'title'    => (string) $row['post_title'],
				'courses'  => $courses,
				'price'    => $price,
				'currency' => 1 === preg_match( '/^[A-Z]{3}$/', $currency ) ? $currency : '',
				'status'   => (string) $row['post_status'],
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$map     = Maps::courses( (array) $data['courses'] );
		$courses = array();
		foreach ( (array) $data['courses'] as $post ) {
			if ( ( $map[ (int) $post ] ?? 0 ) > 0 ) {
				$courses[] = $map[ (int) $post ];
			} else {
				$this->finding( $c, 'plan_course_missing', ImportObject::PLAN, (int) $key, array( 'post' => (int) $post ) );
			}
		}
		$fields = array(
			'kind'                => PlanKind::INDIVIDUAL,
			'status'              => PlanStatus::HIDDEN,
			'period'              => PlanPeriod::ONE_OFF,
			'cta'                 => PlanCta::BUY,
			'display_price_minor' => '' === $data['price'] ? null : (int) round( (float) $data['price'] * 100 ),
			'currency'            => (string) $data['currency'],
		);
		$title  = '' !== trim( (string) $data['title'] ) ? (string) $data['title'] : 'LearnPress ' . $key;
		$plan   = null !== $entry ? Services::plan_repo()->get( $entry->object_id ) : null;
		$plan   = null === $plan
			? Services::plans()->create( $fields, $title, $c->actor )
			: Services::plans()->update( $plan->id, Bundles::source_fields( $fields ), $c->actor );
		Services::plans()->set_courses( $plan->id, array_values( array_unique( $courses ) ), array(), $c->actor );
		Bundles::announce(
			$c,
			Reader::SOURCE,
			$key,
			$plan->id,
			array_values( array_unique( $courses ) ),
			array(),
			array(
				'status'      => (string) ( $data['status'] ?? '' ),
				'cycle'       => false,
				'price_minor' => $fields['display_price_minor'],
				'currency'    => (string) $data['currency'],
			),
			null !== $entry ? $entry->run_id : 0
		);
		return new LmsWrite( ImportObject::PLAN, $plan->id );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Services::plan_repo()->get( $entry->object_id ) && ! Bundles::needs_offer( $entry->object_id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		Bundles::undo_offers( $c, array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
		$done = array();
		foreach ( $entries as $entry ) {
			try {
				if ( null !== Services::plan_repo()->get( $entry->object_id ) ) {
					Services::plans()->delete( $entry->object_id, $c->actor );
				}
				$done[] = $entry->object_id;
			} catch ( DomainError $e ) {
				$this->finding( $c, 'plan_kept_in_use', ImportObject::PLAN, $entry->object_id, array( 'code' => $e->error->value ) );
			}
		}
		return $done;
	}
}
