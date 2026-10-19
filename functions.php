<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function plugin_path(): string {
	return untrailingslashit( PLUGIN_PATH ) . DIRECTORY_SEPARATOR;
}

function views_path( string $dir = '' ): string {
	$path = plugin_path() . 'views' . DIRECTORY_SEPARATOR;
	if ( $dir ) {
		$path .= $dir . DIRECTORY_SEPARATOR;
	}
	return $path;
}

function path_to_file( string $name ): string {
	return plugin_path() . trim( $name ) . '.php';
}

/**
  * Post meta key for a value the plugin owns. Underscore prefixed, so it is protected and
  * hidden from the Custom Fields panel.
  */
function meta_key( string $name ): string {
	return '_helsinki_linked_events_' . $name;
}

/**
  * Option name for a plugin setting.
  */
function option_name( string $name ): string {
	return 'helsinki_linked_events_webhook_' . $name;
}

/**
  * Maps this plugin's classes onto the class/ directory, ignoring every other class.
  */
function autoloader( string $class ): void {
	$prefix = __NAMESPACE__ . '\\';

	if ( 0 !== strpos( $class, $prefix ) ) {
		return;
	}

	$relative = substr( $class, strlen( $prefix ) );
	$file     = path_to_file( 'class' . DIRECTORY_SEPARATOR . str_replace( '\\', DIRECTORY_SEPARATOR, $relative ) );

	if ( file_exists( $file ) ) {
		require_once $file;
	}
}

function textdomain(): void {
	load_plugin_textdomain(
		'helsinki-linked-events',
		false,
		dirname( plugin_basename( __FILE__ ) ) . '/languages'
	);
}
