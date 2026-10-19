<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CityOfHelsinki\WordPress\LinkedEventsWebhook\Settings\Options;

use function CityOfHelsinki\WordPress\LinkedEventsWebhook\meta_key;
use function CityOfHelsinki\WordPress\LinkedEventsWebhook\option_name;
use function CityOfHelsinki\WordPress\LinkedEventsWebhook\Integrations\Polylang\canonical_post_id;

/**
  * Queue of posts waiting to be exported, drained from cron so that the editor never waits
  * for the API. The queue is a post meta flag, so a missed cron run delays an export rather
  * than losing it.
  */
class ExportQueue {

	public const CRON_HOOK = 'helsinki_linked_events_webhook_export';

	/**
	  * Seconds a run's lock lasts. Far beyond the time budget, so that it only expires when
	  * the run holding it was killed.
	  */
	private const LOCK_TTL = 300;

	/**
	  * Seconds between a save and the export, so that the block editor's back-to-back saves
	  * collapse into one export.
	  */
	private const DELAY = 30;

	/**
	  * Seconds one cron run may spend exporting; the rest waits for the next run. Stays under
	  * the 60 second timeout nginx and PHP-FPM commonly apply, which PHP cannot see.
	  */
	private const TIME_BUDGET = 45;

	/**
	  * Seconds kept free below max_execution_time for the run's bookkeeping.
	  */
	private const TIME_MARGIN = 5;

	/**
	  * Posts read from the database at a time.
	  */
	private const BATCH_SIZE = 50;

	public static function enqueue( int $post_id ): void {
		self::mark( canonical_post_id( $post_id ) );

		self::schedule();
	}

	public static function dequeue( int $post_id ): void {
		\delete_post_meta( canonical_post_id( $post_id ), meta_key( 'pending' ) );
	}

	/**
	  * Flags a post as queued. Each flag is unique, so that a run can tell whether the post
	  * was queued again while it was being exported.
	  */
	private static function mark( int $canonical_id ): void {
		\update_post_meta( $canonical_id, meta_key( 'pending' ), \wp_generate_uuid4() );
	}

	/**
	  * Queues every published post of the configured types that would be exported now:
	  * "Päivitä LinkedEventsiin" on and not ended.
	  *
	  * @return int Number of posts queued.
	  */
	public static function enqueue_all(): int {
		$post_types = Options::post_types();
		if ( ! $post_types ) {
			return 0;
		}

		$query = new \WP_Query(
			array(
				'post_type'      => $post_types,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// Every language: any post of a group resolves to the same canonical post.
				'lang'           => '',
			)
		);

		$queued = array();
		foreach ( $query->posts as $post_id ) {
			$canonical_id = canonical_post_id( (int) $post_id );

			// Several translations collapse onto one canonical post.
			if ( isset( $queued[ $canonical_id ] ) || ! EventExporter::is_exportable( $canonical_id ) ) {
				continue;
			}

			$queued[ $canonical_id ] = true;
			self::mark( $canonical_id );
		}

		$total = count( $queued );

		SyncState::start( $total );
		self::schedule( 0 );

		return $total;
	}

	private static function schedule( int $delay = self::DELAY ): void {
		if ( \wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}

		\wp_schedule_single_event( time() + $delay, self::CRON_HOOK );
	}

	/**
	  * Exports queued posts until the queue empties or the time budget runs out, one run at a
	  * time: two runs exporting the same new post would create it twice.
	  */
	public static function drain(): void {
		$lock = self::lock();

		// Another run is exporting. A later run picks up anything it does not reach.
		if ( '' === $lock ) {
			self::schedule( self::DELAY );
			return;
		}

		try {
			self::run();
		} finally {
			self::unlock( $lock );
		}
	}

	/**
	  * Takes the run lock with an INSERT IGNORE, which only one process can win; add_option()
	  * is not atomic. A lock left behind by a killed run is taken over once it has expired.
	  *
	  * @return string The lock's value, for releasing it. Empty when another run holds it.
	  */
	private static function lock(): string {
		global $wpdb;

		$name  = option_name( 'export_lock' );
		$value = (string) ( time() + self::LOCK_TTL );

		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $name, $value ) );
			if ( 1 === (int) $wpdb->rows_affected ) {
				return $value;
			}

			$held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( (int) $held >= time() ) {
				return '';
			}

			// Removed only if still the expired value, so that two runs cannot both take over.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $held ) );
		}

		return '';
	}

	private static function unlock( string $value ): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", option_name( 'export_lock' ), $value ) );
	}

	private static function run(): void {
		// Read the host limit before raising it, so the budget reflects the real ceiling.
		$budget = self::time_budget();

		// Best effort — plenty of hosts disable both.
		@\set_time_limit( 0 );
		@\ignore_user_abort( true );

		$deadline = microtime( true ) + $budget;

		// Only an unfinished bulk run is tracked, so that an ordinary save does not overwrite
		// the count of a finished one.
		$state     = SyncState::get();
		$tracking  = $state && '' === $state['finished'];
		$processed = $tracking ? $state['processed'] : 0;
		$slowest   = 0.0;
		$stopped   = false;

		while ( ! $stopped ) {
			$post_ids = self::pending_ids( self::BATCH_SIZE );
			if ( ! $post_ids ) {
				break;
			}

			foreach ( $post_ids as $post_id ) {
				// Start another export only if one as slow as the slowest so far still fits.
				if ( $slowest > 0.0 && ( microtime( true ) + $slowest ) > $deadline ) {
					$stopped = true;
					break;
				}

				$started = microtime( true );
				$flag    = (string) \get_post_meta( $post_id, meta_key( 'pending' ), true );

				EventExporter::export( $post_id );

				// Cleared even on failure, or a rejected post would be retried forever; the
				// failure is logged, and the next save queues the post again. A flag set by a
				// save during the export is left, so that the change is exported too.
				\delete_post_meta( $post_id, meta_key( 'pending' ), $flag );

				$slowest = max( $slowest, microtime( true ) - $started );
				$processed++;

				// Per post, so that a killed run still leaves its count behind.
				if ( $tracking ) {
					SyncState::progress( $processed );
				}
			}
		}

		$remaining = self::pending_count();

		// A bulk run stopped by the time budget stays open, and the next run carries on
		// counting.
		if ( $tracking && 0 === $remaining ) {
			SyncState::finish( $processed, $stopped );
		}

		// Whatever is left waits for the next run rather than for the next save.
		if ( $remaining > 0 ) {
			self::schedule( self::DELAY );
		}
	}

	public static function is_pending( int $post_id ): bool {
		return '' !== (string) \get_post_meta( canonical_post_id( $post_id ), meta_key( 'pending' ), true );
	}

	public static function pending_count(): int {
		return count( self::pending_ids( -1 ) );
	}

	/**
	  * @return int[]
	  */
	private static function pending_ids( int $limit ): array {
		$post_types = Options::post_types();
		if ( ! $post_types ) {
			return array();
		}

		$query = new \WP_Query(
			array(
				'post_type'      => $post_types,
				// Any status: a group's canonical post can be a draft while a translation is
				// published. EventExporter decides what is exported.
				'post_status'    => 'any',
				'meta_key'       => meta_key( 'pending' ),
				'meta_compare'   => 'EXISTS',
				'posts_per_page' => $limit,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
				'lang'           => '',
			)
		);

		return array_map( 'intval', $query->posts );
	}

	/**
	  * Seconds this run may spend. Never longer than the host's own limit.
	  */
	private static function time_budget(): int {
		$limit = (int) \ini_get( 'max_execution_time' );

		if ( $limit > 0 && ( $limit - self::TIME_MARGIN ) < self::TIME_BUDGET ) {
			return max( 1, $limit - self::TIME_MARGIN );
		}

		return self::TIME_BUDGET;
	}
}
