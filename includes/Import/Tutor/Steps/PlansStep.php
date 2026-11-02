<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\Woo\Bundles;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;
use RoosterLMS\Plans\PlanKind;
use RoosterLMS\Plans\PlanPeriod;
use RoosterLMS\Plans\PlanStatus;

defined( 'ABSPATH' ) || exit;

final class PlansStep extends TutorStep {

	public function key(): string {
		return 'plans';
	}

	protected function source_type(): string {
		return 'bundle';
	}

	protected function object_type(): ImportObject {
		return ImportObject::PLAN;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$rows     = RawReader::posts( array( Schema::BUNDLE ), $c->options, self::after_id( $after ), $limit );
		$meta     = RawReader::post_meta( array_keys( $rows ), array( Schema::M_BUNDLE_COURSES, Schema::M_PRICE, Schema::M_SALE_PRICE, Schema::M_PRODUCT ) );
		$currency = strtoupper( RawReader::str( Reader::option( 'currency_code' ) ) );
		$out      = array();
		foreach ( $rows as $id => $row ) {
			$m          = $meta[ $id ] ?? array();
			$courses    = RawReader::ids( explode( ',', RawReader::str( $m[ Schema::M_BUNDLE_COURSES ] ?? '' ) ) );
			$price      = (float) RawReader::str( $m[ Schema::M_PRICE ] ?? '0' );
			$sale       = (float) RawReader::str( $m[ Schema::M_SALE_PRICE ] ?? '0' );
			$out[ $id ] = array(
				'title'    => (string) $row['post_title'],
				'courses'  => $courses,
				'price'    => $sale > 0 && ( $sale < $price || $price <= 0 ) ? $sale : $price,
				'currency' => 1 === preg_match( '/^[A-Z]{3}$/', $currency ) ? $currency : '',
				'status'   => (string) ( $row['post_status'] ?? '' ),
				'product'  => RawReader::int( $m[ Schema::M_PRODUCT ] ?? 0 ),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$map     = Reader::objects( ObjectType::COURSE, (array) $data['courses'] );
		$courses = array_values( array_unique( array_values( $map ) ) );
		if ( count( $map ) < count( (array) $data['courses'] ) ) {
			$this->finding( $c, 'bundle_course_missing', ImportObject::PLAN, (int) $key, array( 'count' => count( (array) $data['courses'] ) - count( $map ) ) );
		}
		$fields = array(
			'kind'                => PlanKind::INDIVIDUAL,
			'status'              => PlanStatus::HIDDEN,
			'period'              => PlanPeriod::ONE_OFF,
			'display_price_minor' => (float) $data['price'] > 0 ? (int) round( 100 * (float) $data['price'] ) : null,
			'currency'            => (string) $data['currency'],
		);
		$plan   = null !== $entry ? Services::plan_repo()->get( $entry->object_id ) : null;
		$plan   = null === $plan
			? Services::plans()->create( $fields, ( '' !== trim( (string) $data['title'] ) ? (string) $data['title'] : __( 'Course bundle', 'rooster-lms' ) ), $c->actor )
			: Services::plans()->update( $plan->id, Bundles::source_fields( $fields ), $c->actor );
		Services::plans()->set_courses( $plan->id, $courses, array(), $c->actor );
		$offered = Bundles::announce(
			$c,
			Schema::SOURCE,
			$key,
			$plan->id,
			$courses,
			(int) ( $data['product'] ?? 0 ) > 0 ? array( (int) $data['product'] ) : array(),
			array(
				'status'      => (string) ( $data['status'] ?? '' ),
				'cycle'       => false,
				'price_minor' => $fields['display_price_minor'],
				'currency'    => (string) $data['currency'],
			),
			null !== $entry ? $entry->run_id : 0
		);
		if ( ! $offered ) {
			$this->finding( $c, 'plan_needs_offer', ImportObject::PLAN, $plan->id, array( 'bundle' => (int) $key ) );
		}
		return new LmsWrite( ImportObject::PLAN, $plan->id );
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return null !== Services::plan_repo()->get( $entry->object_id ) && ! Bundles::needs_offer( $entry->object_id );
	}

	protected function unwrite( ImportContext $c, array $entries ): array {
		Bundles::undo_offers( $c, self::object_ids( $entries ) );
		foreach ( self::object_ids( $entries ) as $id ) {
			if ( null !== Services::plan_repo()->get( $id ) ) {
				try {
					Services::plans()->delete( $id, $c->actor );
				} catch ( \RoosterLMS\Domain\DomainError $e ) {
					$this->finding( $c, 'plan_in_use', ImportObject::PLAN, $id, array( 'code' => $e->error->value ) );
				}
			}
		}
		return self::object_ids( $entries );
	}
}
