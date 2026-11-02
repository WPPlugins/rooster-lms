<?php

namespace RoosterLMS\Chat;

defined( 'ABSPATH' ) || exit;

final class ChatModule {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		add_filter( 'rooster/learning/chat_post_types', array( LearningFacts::class, 'chat_post_types' ), 10, 1 );
		add_filter( 'rooster/learning/facts_for_posts', array( LearningFacts::class, 'facts' ), 10, 2 );
		add_filter( 'rooster/learning/outline_of_courses', array( LearningFacts::class, 'outline' ), 10, 2 );
		add_filter( 'rooster/learning/course_of_posts', array( LearningFacts::class, 'course_of' ), 10, 2 );
		add_filter( 'rooster/learning/enrol_for_courses', array( LearningAccess::class, 'enrol' ), 10, 2 );
		add_filter( 'rooster/learning/access_for_products', array( LearningAccess::class, 'products' ), 10, 2 );
		add_filter( 'rooster/learning/indexable_posts', array( LearningAccess::class, 'indexable' ), 10, 1 );
		add_filter( 'rooster/learning/learner_context', array( LearnerContext::class, 'text' ), 10, 2 );

		add_filter( 'rooster/insights_chat/skills', array( Insights::class, 'skills' ), 10, 2 );
		add_filter( 'rooster/insights_chat/suggestion_groups', array( Insights::class, 'suggestions' ), 10, 2 );
		add_action( 'wp_abilities_api_categories_init', array( Abilities::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( Abilities::class, 'register' ) );
	}
}
