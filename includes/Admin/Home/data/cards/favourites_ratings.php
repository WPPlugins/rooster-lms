<?php

defined( 'ABSPATH' ) || exit;

return array(
	'tabs'  => array(
		'favourites' => array(
			'title'    => __( 'Favourites', 'rooster-lms' ),
			'desc'     => __( 'How often learners save the courses to their favourites, the most saved courses and each organisation\'s saves', 'rooster-lms' ),
			'keywords' => 'favourites wishlist saved courses hearts most saved αγαπημένα αποθηκευμένα',
		),
		'ratings'    => array(
			'title'    => __( 'Ratings', 'rooster-lms' ),
			'desc'     => __( 'The approved reviews per star, the top and lowest rated courses and how each organisation rates them', 'rooster-lms' ),
			'keywords' => 'ratings reviews stars average top rated lowest rated coverage κριτικές βαθμολογίες αστέρια',
		),
	),
	'cards' => array(
		'filters'       => array(
			'title'    => __( 'Filters', 'rooster-lms' ),
			'desc'     => __( 'Choose the organisation, or every organisation, and the period of the figures below', 'rooster-lms' ),
			'keywords' => 'filters organisation period φίλτρα οργανισμός περίοδος',
		),
		'fav_summary'   => array(
			'tab'      => 'favourites',
			'title'    => __( 'Favourites at a glance', 'rooster-lms' ),
			'desc'     => __( 'The saves, the courses saved and the learners with favourites in the chosen organisation and period', 'rooster-lms' ),
			'keywords' => 'saves totals learners σύνολα',
		),
		'fav_courses'   => array(
			'tab'      => 'favourites',
			'title'    => __( 'Most saved courses', 'rooster-lms' ),
			'desc'     => __( 'The twenty courses saved most often, their share of the saves and how many who saved them enrolled', 'rooster-lms' ),
			'keywords' => 'most saved popular demand export csv excel δημοφιλή',
		),
		'fav_orgs'      => array(
			'tab'      => 'favourites',
			'title'    => __( 'Favourites by organisation', 'rooster-lms' ),
			'desc'     => __( 'Each organisation\'s saves and learners with favourites, shown for every organisation together', 'rooster-lms' ),
			'keywords' => 'organisations compare σύγκριση οργανισμών',
			'optional' => true,
		),
		'rate_summary'  => array(
			'tab'      => 'ratings',
			'title'    => __( 'Ratings at a glance', 'rooster-lms' ),
			'desc'     => __( 'The approved reviews, the rated courses, the average rating and the reviewers of the chosen view', 'rooster-lms' ),
			'keywords' => 'reviews average totals μέσος όρος',
		),
		'rate_stars'    => array(
			'tab'      => 'ratings',
			'title'    => __( 'Reviews per star', 'rooster-lms' ),
			'desc'     => __( 'How the approved reviews spread from five stars to one, with the share of each', 'rooster-lms' ),
			'keywords' => 'distribution stars κατανομή αστέρια',
		),
		'rate_top'      => array(
			'tab'      => 'ratings',
			'title'    => __( 'Top rated courses', 'rooster-lms' ),
			'desc'     => __( 'The courses with the highest average rating among those with at least three approved reviews', 'rooster-lms' ),
			'keywords' => 'best rated top καλύτερα',
		),
		'rate_lowest'   => array(
			'tab'      => 'ratings',
			'title'    => __( 'Lowest rated courses', 'rooster-lms' ),
			'desc'     => __( 'The courses with the lowest average rating among those with at least three approved reviews', 'rooster-lms' ),
			'keywords' => 'worst rated lowest χαμηλότερα',
		),
		'rate_most'     => array(
			'tab'      => 'ratings',
			'title'    => __( 'Most reviewed courses', 'rooster-lms' ),
			'desc'     => __( 'The courses with the most approved reviews and their average rating', 'rooster-lms' ),
			'keywords' => 'most reviewed votes περισσότερες κριτικές',
		),
		'rate_compare'  => array(
			'tab'      => 'ratings',
			'title'    => __( 'How each organisation rates the courses', 'rooster-lms' ),
			'desc'     => __( 'Per course every rating beside each organisation\'s average and number of reviews, with the export', 'rooster-lms' ),
			'keywords' => 'compare organisations course meta-analysis export csv excel σύγκριση μετα-ανάλυση',
		),
		'rate_orgs'     => array(
			'tab'      => 'ratings',
			'title'    => __( 'Ratings by organisation', 'rooster-lms' ),
			'desc'     => __( 'Each organisation\'s approved reviews, average rating and reviewers, shown for every organisation together', 'rooster-lms' ),
			'keywords' => 'organisations compare ratings σύγκριση',
			'optional' => true,
		),
		'rate_coverage' => array(
			'tab'      => 'ratings',
			'title'    => __( 'Rating coverage', 'rooster-lms' ),
			'desc'     => __( 'How many active courses have at least one, three, five or ten approved reviews', 'rooster-lms' ),
			'keywords' => 'coverage depth κάλυψη',
		),
	),
);
