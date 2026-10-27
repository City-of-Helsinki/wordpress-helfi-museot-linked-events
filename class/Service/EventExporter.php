<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CityOfHelsinki\WordPress\LinkedEventsWebhook\Api\Events;
use CityOfHelsinki\WordPress\LinkedEventsWebhook\Settings\Options;

use function CityOfHelsinki\WordPress\LinkedEventsWebhook\meta_key;
use function CityOfHelsinki\WordPress\LinkedEventsWebhook\option_name;
use function CityOfHelsinki\WordPress\LinkedEventsWebhook\Integrations\Polylang\canonical_post_id;
use function CityOfHelsinki\WordPress\LinkedEventsWebhook\Integrations\Polylang\post_ids;
use function CityOfHelsinki\WordPress\LinkedEventsWebhook\Integrations\Polylang\translation_group;

/**
  * Exports a post's translation group to LinkedEvents. One way: the plugin only creates and
  * updates events, and never reads anything back.
  */
class EventExporter {

	/**
	  * Prefix of the origin id 'wp-{post id}', which also ends the event's id.
	  */
	private const ORIGIN_PREFIX = 'wp-';

	/**
	  * Exports the translation group the given post belongs to.
	  *
	  * @return bool True when LinkedEvents is up to date, whether or not a request was made.
	  */
	public static function export( int $post_id ): bool {
		// The group may have been unpublished, switched off or ended since it was queued.
		$exportable = self::exportable( $post_id );
		if ( ! $exportable ) {
			return false;
		}

		list( $canonical, $group, $source ) = $exportable;

		if ( ! \apply_filters( 'helsinki_linked_events_webhook_should_export', true, $canonical ) ) {
			return false;
		}

		self::forget_copied_event( $canonical );

		if ( ! Options::is_configured() ) {
			self::fail( $canonical, \__( 'API-osoite tai API-avain puuttuu asetuksista.', 'helsinki-linked-events' ) );
			return false;
		}

		$payload = EventMapper::to_payload( $group, $canonical );

		$missing = EventMapper::validate( $payload );
		if ( $missing ) {
			self::fail( $canonical, self::describe_missing( $missing, $group, $source ) );
			return false;
		}

		$end_time_problem = EventMapper::end_time_problem( $source );
		if ( '' !== $end_time_problem ) {
			self::fail( $canonical, $end_time_problem );
			return false;
		}

		// Only now, so that an event that is not sent leaves no image behind in the API.
		$payload['images'] = EventMapper::images( $source );

		$event_id = self::event_id( $canonical );
		$hash     = md5( (string) \wp_json_encode( $payload ) );

		if ( self::is_up_to_date( $canonical, $event_id, $hash ) ) {
			return true;
		}

		$response = $event_id
			? Events::update( $event_id, $payload )
			: self::create( $payload, $canonical );

		if ( ! $response ) {
			self::fail( $canonical, Events::last_error() );
			return false;
		}

		self::succeed( $canonical, $response, $hash );

		return true;
	}

	/**
	  * True when the post's translation group would be exported now: published, switched on
	  * and not ended.
	  */
	public static function is_exportable( int $post_id ): bool {
		return null !== self::exportable( $post_id );
	}

	/**
	  * The canonical post, the published group and the version its fields are read from, or
	  * null when the group is not exported now.
	  *
	  * @return array{0: \WP_Post, 1: \WP_Post[], 2: \WP_Post}|null
	  */
	private static function exportable( int $post_id ): ?array {
		$canonical_id = canonical_post_id( $post_id );
		$canonical    = \get_post( $canonical_id );
		$group        = translation_group( $canonical_id );

		if ( ! $canonical instanceof \WP_Post || ! $group || ! self::is_enabled( $canonical_id ) ) {
			return null;
		}

		$source = EventMapper::source_post( $group, $canonical );

		return '' === EventMapper::ended( $source ) ? array( $canonical, $group, $source ) : null;
	}

	/**
	  * True when "Update to LinkedEvents" is on. The choice belongs to the translation group,
	  * which shares one event: '1' or '0' stored on any of its posts, or else the default
	  * from the settings.
	  */
	public static function is_enabled( int $post_id ): bool {
		$choices = array();
		foreach ( post_ids( $post_id ) as $id ) {
			$choices[] = (string) \get_post_meta( $id, meta_key( 'enabled' ), true );
		}

		if ( in_array( '1', $choices, true ) ) {
			return true;
		}

		return in_array( '0', $choices, true ) ? false : Options::export_by_default();
	}

	/**
	  * Stores an explicit choice on every post of the translation group, so that it no longer
	  * follows the default.
	  */
	public static function set_enabled( int $post_id, bool $enabled ): void {
		foreach ( post_ids( $post_id ) as $id ) {
			\update_post_meta( $id, meta_key( 'enabled' ), $enabled ? '1' : '0' );
		}
	}

	/**
	  * Names the missing fields and what in WordPress caused each: "name" usually means a
	  * translation dropped for want of body text, and "location" a museum without a
	  * registry id.
	  *
	  * @param string[]   $missing
	  * @param \WP_Post[] $group
	  * @param \WP_Post   $source The version the non-text fields are read from.
	  */
	private static function describe_missing( array $missing, array $group, \WP_Post $source ): string {
		$message = sprintf(
			/* translators: %s: comma separated list of LinkedEvents field names. */
			\__( 'Pakollisia tietoja puuttuu: %s.', 'helsinki-linked-events' ),
			implode( ', ', $missing )
		);

		$details = array();

		if ( in_array( 'name', $missing, true ) ) {
			$details[] = EventMapper::text_problem( $group );
		}

		if ( in_array( 'location', $missing, true ) ) {
			$details[] = EventMapper::location_problem( $source );
		}

		if ( in_array( 'keywords', $missing, true ) ) {
			$details[] = EventMapper::keyword_problem( $source );
		}

		$details = array_filter( $details );

		return $details ? $message . ' ' . implode( ' ', $details ) : $message;
	}

	/**
	  * Creates the event as '{data source}:wp-{post id}'. If an attempt whose response was
	  * lost already created it, the API reports the id as taken and the event is updated
	  * instead. The data source is learned from the first successful write, so the very
	  * first event gets its id from the API.
	  *
	  * @return object|false
	  */
	private static function create( array $payload, \WP_Post $canonical ) {
		$id = self::derived_event_id( $canonical );

		$payload['origin_id'] = self::origin_id( $canonical );
		if ( '' !== $id ) {
			$payload['id'] = $id;
		}

		$response = Events::create( $payload );
		if ( $response || '' === $id || ! Events::last_error_was_duplicate_id() ) {
			return $response;
		}

		unset( $payload['id'], $payload['origin_id'] );

		return Events::update( $id, $payload );
	}

	/**
	  * True when LinkedEvents already holds exactly this payload, so that saves changing
	  * nothing the plugin maps do not turn into API writes.
	  */
	private static function is_up_to_date( \WP_Post $canonical, string $event_id, string $hash ): bool {
		if ( '' === $event_id ) {
			return false;
		}

		// A failed export is retried even when nothing has changed.
		if ( \get_post_meta( $canonical->ID, meta_key( 'error' ), true ) ) {
			return false;
		}

		return $hash === (string) \get_post_meta( $canonical->ID, meta_key( 'hash' ), true );
	}

	/**
	  * @param object|true $response Decoded response, or true when it carried no body.
	  */
	private static function succeed( \WP_Post $canonical, $response, string $hash ): void {
		$event_id = ( is_object( $response ) && isset( $response->id ) )
			? (string) $response->id
			: self::event_id( $canonical );

		\update_post_meta( $canonical->ID, meta_key( 'id' ), $event_id );
		\update_post_meta( $canonical->ID, meta_key( 'hash' ), $hash );
		\update_post_meta( $canonical->ID, meta_key( 'exported' ), \current_time( 'mysql' ) );
		\delete_post_meta( $canonical->ID, meta_key( 'error' ) );

		self::remember_data_source( $response );

		SyncLogger::log(
			'success',
			sprintf(
				/* translators: 1: post title, 2: LinkedEvents event id. */
				\__( 'Viety: %1$s (Linked Events ID: %2$s).', 'helsinki-linked-events' ),
				$canonical->post_title,
				$event_id
			)
		);
	}

	private static function fail( \WP_Post $canonical, string $reason ): void {
		\update_post_meta( $canonical->ID, meta_key( 'error' ), $reason );

		SyncLogger::log(
			'error',
			sprintf(
				/* translators: 1: post title, 2: post id, 3: reason the export failed. */
				\__( 'Vienti epäonnistui: %1$s (#%2$d) — %3$s', 'helsinki-linked-events' ),
				$canonical->post_title,
				$canonical->ID,
				$reason
			)
		);
	}

	private static function event_id( \WP_Post $canonical ): string {
		return trim( (string) \get_post_meta( $canonical->ID, meta_key( 'id' ), true ) );
	}

	/**
	  * Drops a LinkedEvents id copied from another post, so that the copy becomes an event of
	  * its own instead of overwriting the original's. The lowest post id holding the id owns
	  * it. Translations share the event and do not count.
	  */
	private static function forget_copied_event( \WP_Post $canonical ): void {
		global $wpdb;

		$event_id = (string) \get_post_meta( $canonical->ID, meta_key( 'id' ), true );
		if ( '' === $event_id ) {
			return;
		}

		$holders = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s",
				meta_key( 'id' ),
				$event_id
			)
		);

		$others   = array_diff( array_map( 'intval', $holders ), post_ids( $canonical->ID ) );
		$owner_id = $others ? min( $others ) : 0;

		if ( ! $owner_id || $owner_id > $canonical->ID ) {
			return;
		}

		foreach ( array( 'id', 'hash', 'exported', 'error' ) as $name ) {
			\delete_post_meta( $canonical->ID, meta_key( $name ) );
		}

		SyncLogger::log(
			'info',
			sprintf(
				/* translators: 1: post title, 2: post id, 3: id of the post it was copied from, 4: LinkedEvents event id. */
				\__( '%1$s (#%2$d) on kopio postauksesta #%3$d ja oli perinyt sen Linked Events -tunnisteen %4$s. Tunniste poistettiin, ja kopio viedään uutena tapahtumana.', 'helsinki-linked-events' ),
				$canonical->post_title,
				$canonical->ID,
				$owner_id,
				$event_id
			)
		);
	}

	private static function origin_id( \WP_Post $canonical ): string {
		return self::ORIGIN_PREFIX . $canonical->ID;
	}

	/**
	  * LinkedEvents id built from the data source, learned from the first successful write,
	  * and the origin id.
	  */
	private static function derived_event_id( \WP_Post $canonical ): string {
		$data_source = trim( (string) \get_option( option_name( 'data_source' ), '' ) );
		if ( '' === $data_source ) {
			return '';
		}

		return $data_source . ':' . self::origin_id( $canonical );
	}

	/**
	  * @param object|true $response
	  */
	private static function remember_data_source( $response ): void {
		if ( ! is_object( $response ) || empty( $response->data_source ) || ! is_string( $response->data_source ) ) {
			return;
		}

		if ( \get_option( option_name( 'data_source' ) ) === $response->data_source ) {
			return;
		}

		\update_option( option_name( 'data_source' ), $response->data_source, false );
	}
}
