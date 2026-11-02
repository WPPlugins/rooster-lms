<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Persons\Render\Query;

defined( 'ABSPATH' ) || exit;

final class JsonLd {

	private static ?array $graph = null;

	private static array $done = array();

	public static function queue( Person $person, Query $q, array $facts, ?array $text ): void {
		if ( isset( self::$done[ $person->id ] ) || null !== self::$graph ) {
			return;
		}
		self::$done[ $person->id ] = true;
		self::$graph               = self::graph( $person, $q, $facts, $text );
	}

	public static function queue_graph( int $person_id, array $graph ): void {
		if ( isset( self::$done[ $person_id ] ) || null !== self::$graph ) {
			return;
		}
		self::$done[ $person_id ] = true;
		self::$graph              = $graph;
	}

	public static function queued(): ?array {
		return self::$graph;
	}

	public static function graph( Person $person, Query $q, array $facts, ?array $text ): array {
		$name = $q->names( array( $person->id ) )[ $person->id ];
		$url  = Urls::profile( $person->slug, $q->lang );
		$out  = array(
			'@type'      => 'Person',
			'@id'        => $url . '#person',
			'name'       => Person::full_name( $name['given_name'], $name['family_name'] ),
			'givenName'  => $name['given_name'],
			'familyName' => $name['family_name'],
			'url'        => $url,
		);
		if ( '' !== $name['honorific'] ) {
			$out['honorificPrefix'] = $name['honorific'];
		}
		if ( '' !== trim( $name['headline'] ) ) {
			$out['jobTitle'] = $name['headline'];
		}
		if ( null !== $person->photo_id ) {
			$image = wp_get_attachment_image_url( $person->photo_id, 'medium' );
			if ( is_string( $image ) && '' !== $image ) {
				$out['image'] = $image;
			}
		}
		$same = array_values( array_map( static fn( array $l ): string => $l['url'], $person->links ) );
		if ( array() !== $same ) {
			$out['sameAs'] = $same;
		}
		$about = $q->specialities( $person->id );
		if ( array() !== $about ) {
			$out['knowsAbout'] = $about;
		}
		if ( null !== $text && '' !== trim( $text['summary'] ) ) {
			$out['description'] = trim( $text['summary'] );
		}
		$member = array();
		foreach ( (array) ( $facts['memberships']['roles'] ?? array() ) as $role ) {
			$org = '' !== $role['committee']
				? array_filter(
					array(
						'@type' => 'Organization',
						'name'  => $role['committee'],
						'url'   => $role['url'],
					)
				)
				: array(
					'@type' => 'Organization',
					'name'  => $role['org'],
				);
			if ( '' !== $role['committee'] && '' !== $role['org'] ) {
				$org['parentOrganization'] = array(
					'@type' => 'Organization',
					'name'  => $role['org'],
				);
			}
			if ( '' === (string) ( $org['name'] ?? '' ) ) {
				continue;
			}
			$member[] = array_filter(
				array(
					'@type'     => 'OrganizationRole',
					'roleName'  => $role['role'],
					'startDate' => $role['start'],
					'endDate'   => $role['end'],
					'memberOf'  => $org,
				),
				static fn( $v ): bool => null !== $v && '' !== $v
			);
		}
		if ( array() !== $member ) {
			$out['memberOf'] = $member;
		}
		return array(
			'@context' => 'https://schema.org',
			'@graph'   => array(
				array(
					'@type'      => 'ProfilePage',
					'@id'        => $url,
					'url'        => $url,
					'inLanguage' => $q->lang,
					'mainEntity' => array( '@id' => $url . '#person' ),
				),
				$out,
			),
		);
	}

	public static function print_footer(): void {
		$graph       = self::$graph;
		self::$graph = null;
		if ( null !== $graph ) {
			wp_print_inline_script_tag( wp_json_encode( $graph, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ), array( 'type' => 'application/ld+json' ) );
		}
	}

	public static function reset(): void {
		self::$graph = null;
		self::$done  = array();
	}
}
