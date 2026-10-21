<?php

use function CityOfHelsinki\WordPress\LinkedEventsWebhook\meta_key;
use function CityOfHelsinki\WordPress\LinkedEventsWebhook\option_name;

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The plugin is not loaded here. functions.php has the key helpers and no side effects.
require_once __DIR__ . '/functions.php';

$options = array(
	'api_url',
	'api_key',
	'publisher',
	'post_types',
	'export_by_default',
	'default_keyword',
	'end_time_fallback',
	'default_photographer',
	'default_alt_text',
	'data_source',
	'export_log',
	'export_state',
	'export_lock',
);

foreach ( $options as $option ) {
	delete_option( option_name( $option ) );
}

wp_clear_scheduled_hook( 'helsinki_linked_events_webhook_export' );

// Per-post export switch, capacity and bookkeeping, meaningless once the plugin is gone.
foreach ( array( 'enabled', 'attendee_capacity', 'pending', 'hash', 'error', 'exported', 'image' ) as $meta ) {
	delete_post_meta_by_key( meta_key( $meta ) );
}

/**
  * The LinkedEvents id is kept on purpose: it is the only link between a post and its
  * event, and without it a reinstall would create every event again as a duplicate.
  */
