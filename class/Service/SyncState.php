<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
  * Progress of an "export everything" run, which can span several cron runs. Without a
  * 'finished' timestamp the run is still going or was interrupted.
  */
class SyncState {

	private const OPTION_KEY = 'helsinki_linked_events_webhook_export_state';

	public static function start( int $total ): void {
		\update_option(
			self::OPTION_KEY,
			array(
				'started'   => \current_time( 'mysql' ),
				'total'     => $total,
				'processed' => 0,
				'finished'  => '',
				'stopped'   => false,
			),
			false
		);
	}

	public static function progress( int $processed ): void {
		$state = self::get();
		if ( ! $state ) {
			return;
		}

		$state['processed'] = $processed;
		\update_option( self::OPTION_KEY, $state, false );
	}

	/**
	  * @param bool $stopped True when the run ended at the time budget instead of
	  *                      running out of posts.
	  */
	public static function finish( int $processed, bool $stopped = false ): void {
		$state = self::get();
		if ( ! $state ) {
			return;
		}

		$state['processed'] = $processed;
		$state['finished']  = \current_time( 'mysql' );
		$state['stopped']   = $stopped;
		\update_option( self::OPTION_KEY, $state, false );
	}

	public static function get(): array {
		$state = \get_option( self::OPTION_KEY, array() );

		if ( ! is_array( $state ) || ! isset( $state['started'] ) ) {
			return array();
		}

		return array(
			'started'   => (string) ( $state['started'] ?? '' ),
			'total'     => (int) ( $state['total'] ?? 0 ),
			'processed' => (int) ( $state['processed'] ?? 0 ),
			'finished'  => (string) ( $state['finished'] ?? '' ),
			'stopped'   => ! empty( $state['stopped'] ),
		);
	}
}
