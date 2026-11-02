<?php

namespace RoosterLMS\UI;

defined( 'ABSPATH' ) || exit;

interface TableSource {

	public function page( TableQuery $q ): TablePage;
}
