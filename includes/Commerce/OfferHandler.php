<?php

namespace RoosterLMS\Commerce;

use RoosterLMS\Domain\Actor;

defined( 'ABSPATH' ) || exit;

interface OfferHandler {

	public function target(): OfferTarget;

	public function validate( int $target_id, array $scope_ids ): void;

	public function authorize( int $target_id, Actor $actor ): void;

	public function on_sale( Offer $offer, \DateTimeImmutable $now ): bool;

	public function grant( Offer $offer, SaleLine $line, Actor $actor ): SaleGrant;

	public function end( Offer $offer, Sale $sale, Actor $actor ): void;
}
