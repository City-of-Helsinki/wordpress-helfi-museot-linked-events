<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\Webhook;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CityOfHelsinki\WordPress\LinkedEventsWebhook\Service\EventExporter;
use CityOfHelsinki\WordPress\LinkedEventsWebhook\Service\ExportQueue;
use CityOfHelsinki\WordPress\LinkedEventsWebhook\Settings\Options;

\add_action( 'helsinki_linked_events_webhook_init', __NAMESPACE__ . '\\setup' );
function setup(): void {
	\add_action( 'wp_after_insert_post', __NAMESPACE__ . '\\on_save', 10, 2 );
	\add_action( ExportQueue::CRON_HOOK, array( ExportQueue::class, 'drain' ) );
}

/**
  * Queues a post when it is published or saved while published, and takes it off the queue
  * when it is switched off or has ended. wp_after_insert_post fires once the post's fields,
  * terms and "Päivitä LinkedEventsiin" choice are saved, so the check sees the saved values.
  *
  * Unpublishing, trashing and deleting are deliberately not mirrored. The export is one
  * way, and an event already in LinkedEvents is retired there by hand.
  */
function on_save( int $post_id, \WP_Post $post ): void {
	if ( 'publish' !== $post->post_status ) {
		return;
	}

	if ( \wp_is_post_revision( $post_id ) || \wp_is_post_autosave( $post_id ) ) {
		return;
	}

	if ( ! Options::exports_post_type( $post->post_type ) ) {
		return;
	}

	if ( EventExporter::is_exportable( $post_id ) ) {
		ExportQueue::enqueue( $post_id );
	} else {
		ExportQueue::dequeue( $post_id );
	}
}
