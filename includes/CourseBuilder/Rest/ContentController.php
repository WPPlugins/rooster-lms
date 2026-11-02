<?php

namespace RoosterLMS\CourseBuilder\Rest;

use RoosterLMS\CourseBuilder\ContentInfo;
use RoosterLMS\CourseBuilder\PortalEditor;
use RoosterLMS\I18n\Names;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\Rest\Errors;

defined( 'ABSPATH' ) || exit;

final class ContentController extends Controller {

	public const ROUTES = array(
		'/posts/(?P<id>\d+)/content'         => array( 'GET' ),
		'/posts/(?P<id>\d+)/editor-settings' => array( 'GET' ),
	);

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$this->route(
			'/posts/(?P<id>\d+)/content',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'content' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'id'      => Args::id( __( 'Post ID of a course, lesson or quiz (any of its languages).', 'rooster-lms' ) ),
						'lang'    => Args::lang(),
						'preview' => Args::boolean( __( 'Add the body rendered as on the site (preview_html).', 'rooster-lms' ), false ),
					),
				),
			)
		);
		$this->route(
			'/posts/(?P<id>\d+)/editor-settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'editor_settings' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'id'   => Args::id( __( 'Post ID of a course, lesson or quiz (any of its languages).', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
			)
		);
	}

	private static function source( \WP_REST_Request $request ): ?\WP_Post {
		$post = get_post( self::int( $request, 'id' ) );
		return $post instanceof \WP_Post && in_array( $post->post_type, ContentInfo::TYPES, true ) ? $post : null;
	}

	public function can_edit( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$source = self::source( $request );
		if ( null === $source ) {
			return Errors::not_found();
		}
		$post = ContentInfo::resolve( $source->ID, (string) $request->get_param( 'lang' ) );
		$post = $post ?? $source;
		if ( user_can( $user, 'edit_post', $post->ID ) ) {
			return true;
		}
		return user_can( $user, 'read_post', $post->ID ) ? Errors::forbidden() : Errors::not_found();
	}

	public function content( \WP_REST_Request $request ) {
		$source = self::source( $request );
		if ( null === $source ) {
			return Errors::not_found();
		}
		$asked = (string) $request->get_param( 'lang' );
		$lang  = '' !== $asked ? Names::match( $asked ) : '';
		$post  = ContentInfo::resolve( $source->ID, $lang );
		if ( null === $post ) {
			return self::no_store( ContentInfo::missing_summary( $source, $lang ) );
		}
		$out = ContentInfo::summary( $post, $lang, self::user() );
		if ( true === $request->get_param( 'preview' ) ) {
			$out['preview_html'] = ContentInfo::preview_html( $post );
		}
		return self::no_store( $out );
	}

	public function editor_settings( \WP_REST_Request $request ) {
		$source = self::source( $request );
		$lang   = (string) $request->get_param( 'lang' );
		$post   = null === $source ? null : ContentInfo::resolve( $source->ID, '' !== $lang ? Names::match( $lang ) : '' );
		if ( null === $post ) {
			return Errors::not_found();
		}
		return self::no_store( PortalEditor::settings( $post, self::user() ) );
	}
}
