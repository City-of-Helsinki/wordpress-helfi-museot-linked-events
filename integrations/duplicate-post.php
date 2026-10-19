<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\Integrations\DuplicatePost;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use function CityOfHelsinki\WordPress\LinkedEventsWebhook\meta_key;

/**
  * Keeps Yoast Duplicate Post, which copies protected custom fields too, from copying the
  * export bookkeeping. A copy carrying the original's LinkedEvents id would overwrite the
  * original's event once published.
  *
  * Rewrite & Republish skips this filter, which is fine: its copy is merged back into the
  * original, which owns the same event.
  */

\add_action( 'helsinki_linked_events_webhook_init', __NAMESPACE__ . '\\setup' );
function setup(): void {
	\add_filter( 'duplicate_post_excludelist_filter', __NAMESPACE__ . '\\exclude_meta' );
}

/**
  * @param mixed $excludelist Meta keys Duplicate Post does not copy.
  */
function exclude_meta( $excludelist ): array {
	$excludelist = (array) $excludelist;

	foreach ( array( 'id', 'hash', 'exported', 'error', 'pending', 'image' ) as $name ) {
		$excludelist[] = meta_key( $name );
	}

	return $excludelist;
}
