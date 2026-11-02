<?php

namespace RoosterLMS\CourseBuilder\Settings;

use RoosterLMS\CourseBuilder\Rev;
use RoosterLMS\Domain\Services;
use RoosterLMS\Faq\FaqLinks;
use RoosterLMS\Faq\FaqTarget;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;
use RoosterLMS\Rest\Args;

defined( 'ABSPATH' ) || exit;

final class RevGuard {

	public const ROUTES = array(
		'details'  => array( '/rooster-lms/v1/courses/(?P<id>\d+)/details', array( 'PATCH' ) ),
		'file'     => array( '/rooster-lms/v1/courses/(?P<id>\d+)/files/(?P<file>\d+)', array( 'PATCH' ) ),
		'order'    => array( '/rooster-lms/v1/courses/(?P<id>\d+)/files/order', array( 'PUT' ) ),
		'faqlinks' => array( '/rooster-lms/v1/faq-links/(?P<target>[a-z_]+)/(?P<target_id>\d+)', array( 'PUT' ) ),
		'intro'    => array( '/rooster-lms/v1/courses/(?P<id>\d+)/intro-media', array( 'PUT', 'DELETE' ) ),
	);

	private static bool $registered = false;

	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'rest_endpoints', array( self::class, 'endpoints' ) );
		add_filter( 'rest_dispatch_request', array( self::class, 'dispatch' ), 10, 4 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'after' ), 10, 3 );
	}

	public static function rev_arg(): array {
		return Args::schema(
			array(
				'description' => __( 'The revision of the field this change is based on (hex; empty = none). A stale one answers 409 rooster_lms_stale with the current value.', 'rooster-lms' ),
				'type'        => 'string',
				'pattern'     => '^([0-9a-f]{16,64})?$',
				'default'     => '',
			)
		);
	}

	public static function endpoints( $endpoints ) {
		if ( ! is_array( $endpoints ) ) {
			return $endpoints;
		}
		foreach ( self::ROUTES as $def ) {
			if ( ! isset( $endpoints[ $def[0] ] ) || ! is_array( $endpoints[ $def[0] ] ) ) {
				continue;
			}
			foreach ( $endpoints[ $def[0] ] as $i => $handler ) {
				if ( ! is_array( $handler ) || ! isset( $handler['methods'] ) || array() === array_intersect( self::methods( $handler['methods'] ), $def[1] ) ) {
					continue;
				}
				$endpoints[ $def[0] ][ $i ]['args']        = is_array( $handler['args'] ?? null ) ? $handler['args'] : array();
				$endpoints[ $def[0] ][ $i ]['args']['rev'] = self::rev_arg();
			}
		}
		return $endpoints;
	}

	public static function dispatch( $result, $request, $route = '', $handler = array() ) {
		unset( $handler );
		if ( null !== $result || ! $request instanceof \WP_REST_Request ) {
			return $result;
		}
		$key = self::key( (string) $route, $request->get_method() );
		$rev = $request->get_param( 'rev' );
		if ( '' === $key || ! is_string( $rev ) || '' === $rev ) {
			return $result;
		}
		$state = self::state( $key, $request );
		if ( null === $state || array() === $state['groups'] ) {
			return $result;
		}
		$current = Revs::combined( Revs::of( $state['values'] ), $state['groups'] );
		if ( ! Rev::is_stale( $rev, $current ) ) {
			return $result;
		}
		return Rev::stale( $current, Revs::pick( $state['values'], $state['groups'] ) );
	}

	public static function after( $response, $handler, $request ) {
		unset( $handler );
		if ( ! $request instanceof \WP_REST_Request || ! $response instanceof \WP_REST_Response || $response->get_status() >= 300 ) {
			return $response;
		}
		$key = '';
		foreach ( self::ROUTES as $name => $def ) {
			if ( in_array( $request->get_method(), $def[1], true ) && 1 === preg_match( '@^' . $def[0] . '$@', $request->get_route() ) ) {
				$key = $name;
				break;
			}
		}
		$data = $response->get_data();
		if ( '' === $key || ! is_array( $data ) ) {
			return $response;
		}
		Services::course_details()->forget();
		Services::course_files()->forget();
		Services::faq_links()->forget();
		Services::media_repo()->forget();
		$state = self::state( $key, $request, true );
		if ( null !== $state ) {
			$data['revs'] = Revs::of( $state['values'] );
			$response->set_data( $data );
		}
		return $response;
	}

	private static function key( string $route, string $method ): string {
		foreach ( self::ROUTES as $name => $def ) {
			if ( $def[0] === $route && in_array( $method, $def[1], true ) ) {
				return $name;
			}
		}
		return '';
	}

	private static function methods( $methods ): array {
		if ( is_string( $methods ) ) {
			return array_map( 'trim', explode( ',', strtoupper( $methods ) ) );
		}
		if ( is_array( $methods ) ) {
			$out = array();
			foreach ( $methods as $k => $v ) {
				$out[] = strtoupper( is_string( $k ) ? $k : (string) $v );
			}
			return $out;
		}
		return array();
	}

	public static function lang( \WP_REST_Request $request ): string {
		$lang = $request->get_param( 'lang' );
		$lang = is_string( $lang ) ? Language::normalize( $lang ) : '';
		return '' !== $lang ? $lang : Language::normalize( Providers::current()->current_language() );
	}

	private static function state( string $key, \WP_REST_Request $request, bool $all = false ): ?array {
		$user = get_current_user_id();
		$lang = self::lang( $request );
		switch ( $key ) {
			case 'details':
				$id     = (int) $request->get_param( 'id' );
				$course = Services::course_repo()->get( $id );
				if ( null === $course || ! Services::course_details()->can_edit( $id, $user ) ) {
					return null;
				}
				$groups = array();
				foreach ( Revs::DETAIL_GROUPS as $param => $group ) {
					if ( $request->has_param( $param ) && null !== $request->get_param( $param ) ) {
						$groups[] = $group;
					}
				}
				foreach ( array( 'texts', 'points' ) as $part ) {
					$value = $request->get_param( $part );
					foreach ( is_array( $value ) ? array_keys( $value ) : array() as $field ) {
						$groups[] = $part . '.' . $field;
					}
				}
				$values = Revs::detail_values( $course, $lang );
				return array(
					'values' => $all ? $values : Revs::pick( $values, $groups ),
					'groups' => array_values( array_unique( $groups ) ),
				);
			case 'file':
				$file = Services::course_files()->get( (int) $request->get_param( 'file' ) );
				if ( null === $file || (int) $request->get_param( 'id' ) !== $file->course_id || ! Services::course_files()->can_manage( $file->course_id, $user ) ) {
					return null;
				}
				$titles = Services::course_files()->titles( array( $file ), $lang );
				$group  = 'file.' . $file->id;
				return array(
					'values' => array( $group => Revs::file_value( $file, (string) ( $titles[ $file->id ] ?? $file->title ) ) ),
					'groups' => array( $group ),
				);
			case 'order':
				$id = (int) $request->get_param( 'id' );
				if ( null === Services::course_repo()->get( $id ) || ! Services::course_files()->can_manage( $id, $user ) ) {
					return null;
				}
				return array(
					'values' => array( 'files.order' => array_map( static fn( $f ): int => (int) $f->id, Services::course_files()->for_course( $id ) ) ),
					'groups' => array( 'files.order' ),
				);
			case 'faqlinks':
				$target = FaqTarget::from_slug( (string) $request->get_param( 'target' ) );
				$id     = (int) $request->get_param( 'target_id' );
				if ( FaqTarget::COURSE !== $target || ! FaqLinks::can_link( $target, $id, $user ) ) {
					return null;
				}
				$links = array_map(
					static fn( array $l ): array => array( FaqLinks::KIND_GROUP === $l['kind'] ? 'group' : 'faq', (int) $l['ref_id'] ),
					Services::faq_links()->links( $target, $id )
				);
				return array(
					'values' => array( 'faq_links' => $links ),
					'groups' => array( 'faq_links' ),
				);
			case 'intro':
				$id = (int) $request->get_param( 'id' );
				if ( null === Services::course_repo()->get( $id ) || ! Services::media()->can_manage( MediaOwner::COURSE, $id, $user ) ) {
					return null;
				}
				return array(
					'values' => array( 'intro' => self::intro_value( $id ) ),
					'groups' => array( 'intro' ),
				);
		}
		return null;
	}

	public static function intro_value( int $course_id ): ?array {
		$media = Services::media_repo()->for_owner( MediaOwner::COURSE, $course_id, MediaRole::INTRO );
		return null === $media ? null : array( (int) $media->id, (string) $media->updated_at );
	}
}
