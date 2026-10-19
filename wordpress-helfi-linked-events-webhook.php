<?php

/**
  * Plugin Name: Helsinki Linked Events Webhook
  * Description: Exports published events from WordPress to the Helsinki Linked Events API.
  * Version: 0.2.0
  * License: GPLv3
  * Requires at least: 6.9
  * Requires PHP:      8.0
  * Author: HiQ
  * Text Domain: helsinki-linked-events
  * Domain Path: /languages
  */

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook;

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

add_action( 'plugins_loaded', __NAMESPACE__ . '\\init', 100 );
function init(): void {
	define( __NAMESPACE__ . '\\PLUGIN_PATH', plugin_dir_path( __FILE__ ) );

	require_once __DIR__ . '/functions.php';

	spl_autoload_register( __NAMESPACE__ . '\\autoloader' );

	require_once __DIR__ . '/integrations/polylang.php';
	require_once __DIR__ . '/integrations/duplicate-post.php';

	require_once __DIR__ . '/includes/webhook.php';
	require_once __DIR__ . '/includes/settings.php';
	require_once __DIR__ . '/includes/taxonomy-fields.php';
	require_once __DIR__ . '/includes/metabox.php';

	do_action( 'helsinki_linked_events_webhook_init' );
}

add_action( 'init', __NAMESPACE__ . '\\textdomain', 1 );