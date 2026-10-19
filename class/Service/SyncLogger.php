<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
  * Rolling log of export attempts, shown on the settings page.
  */
class SyncLogger {

	private const OPTION_KEY  = 'helsinki_linked_events_webhook_export_log';
	private const MAX_ENTRIES = 100;

	public static function log( string $level, string $message ): void {
		$entries = self::get_entries();

		array_unshift( $entries, array(
			'time'    => \current_time( 'mysql' ),
			'level'   => $level,
			'message' => $message,
		) );

		if ( count( $entries ) > self::MAX_ENTRIES ) {
			$entries = array_slice( $entries, 0, self::MAX_ENTRIES );
		}

		\update_option( self::OPTION_KEY, $entries, false );
	}

	public static function get_entries(): array {
		$entries = \get_option( self::OPTION_KEY, array() );

		// A corrupted option must not break log(), which reads this before every write.
		return is_array( $entries ) ? $entries : array();
	}

	public static function clear(): void {
		\delete_option( self::OPTION_KEY );
	}
}
