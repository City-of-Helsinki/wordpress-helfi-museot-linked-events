<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
  * Write operations against the LinkedEvents event endpoint.
  */
class Events extends Client {

	private const ENDPOINT = 'event';

	/**
	  * Creates an event.
	  *
	  * @return object|false The created event, false on failure.
	  */
	public static function create( array $payload ) {
		return self::post( self::ENDPOINT, $payload );
	}

	/**
	  * Updates an existing event. LinkedEvents keeps any field the body leaves out, so
	  * EventMapper always sends the fields it manages.
	  *
	  * @return object|false The updated event, false on failure.
	  */
	public static function update( string $id, array $payload ) {
		return self::put( self::ENDPOINT . '/' . $id, $payload );
	}

	/**
	  * Cheapest request that exercises both the address and the key. LinkedEvents rejects
	  * an unknown key with 401 on any request.
	  *
	  * @return object|false
	  */
	public static function ping() {
		return self::get(
			self::ENDPOINT,
			array(
				'show_all'  => 'true',
				'page_size' => 1,
			)
		);
	}

	/**
	  * True when the last create() failed only because the id is already taken.
	  */
	public static function last_error_was_duplicate_id(): bool {
		if ( 400 !== self::last_status() ) {
			return false;
		}

		$data = self::last_error_data();
		if ( ! is_object( $data ) && ! is_array( $data ) ) {
			return false;
		}

		foreach ( (array) $data as $field => $messages ) {
			if ( 'id' !== $field && 'non_field_errors' !== $field ) {
				continue;
			}

			foreach ( (array) $messages as $message ) {
				if ( is_string( $message ) && false !== stripos( $message, 'already exist' ) ) {
					return true;
				}
			}
		}

		return false;
	}
}
