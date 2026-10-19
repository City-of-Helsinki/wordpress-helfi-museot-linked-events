<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\Integrations\Polylang;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
  * Resolves a post into the language versions that make up one LinkedEvents event.
  *
  * LinkedEvents carries translations inside the event as language dictionaries, Polylang
  * as separate posts, so a whole translation group becomes one event, owned by its
  * canonical post. Without Polylang every group is a single post.
  */

function is_active(): bool {
	return function_exists( 'pll_get_post_translations' )
		&& function_exists( 'pll_default_language' );
}

/**
  * The site's default language code, e.g. 'fi'.
  */
function default_language(): string {
	if ( is_active() ) {
		$lang = \pll_default_language();
		if ( $lang ) {
			return (string) $lang;
		}
	}

	return substr( \get_locale(), 0, 2 );
}

function language_of( int $post_id ): string {
	if ( is_active() && function_exists( 'pll_get_post_language' ) ) {
		$lang = \pll_get_post_language( $post_id );
		if ( $lang ) {
			return (string) $lang;
		}
	}

	return default_language();
}

/**
  * Every post id in the translation group, keyed by language code.
  */
function post_ids( int $post_id ): array {
	if ( is_active() ) {
		$ids = \pll_get_post_translations( $post_id );
		if ( $ids ) {
			return array_map( 'intval', $ids );
		}
	}

	return array( language_of( $post_id ) => $post_id );
}

/**
  * The published posts of the translation group, keyed by language code. A translation
  * still being written is left out.
  *
  * @return \WP_Post[]
  */
function translation_group( int $post_id ): array {
	$group = array();

	foreach ( post_ids( $post_id ) as $lang => $id ) {
		$post = \get_post( $id );
		if ( $post instanceof \WP_Post && 'publish' === $post->post_status ) {
			$group[ (string) $lang ] = $post;
		}
	}

	return $group;
}

/**
  * The post that owns the group's LinkedEvents id, so that every translation updates the
  * same event: the default language post, or else the one with the lowest id.
  */
function canonical_post_id( int $post_id ): int {
	$ids = post_ids( $post_id );

	$default = default_language();
	if ( ! empty( $ids[ $default ] ) ) {
		return (int) $ids[ $default ];
	}

	$ids = array_values( array_map( 'intval', $ids ) );
	sort( $ids );

	return $ids ? $ids[0] : $post_id;
}
