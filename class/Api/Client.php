<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CityOfHelsinki\WordPress\LinkedEventsWebhook\Settings\Options;

/**
  * HTTP client for the LinkedEvents API, authenticated with an API key. LinkedEvents
  * derives the data source and the publisher organization from the key.
  *
  * @link https://api.hel.fi/linkedevents/v1/
  */
abstract class Client {

	/**
	  * Seconds to wait for the API. Must stay well below ExportQueue's time budget.
	  */
	protected const TIMEOUT = 15;

	/**
	  * Human readable reason the last request failed. Empty when it succeeded.
	  */
	private static string $last_error = '';

	/**
	  * HTTP status of the last response, 0 when the request never reached the API.
	  */
	private static int $last_status = 0;

	/**
	  * Decoded error body of the last failed request, for reacting to a specific validation
	  * error.
	  *
	  * @var mixed
	  */
	private static $last_error_data = null;

	public static function last_error(): string {
		return self::$last_error;
	}

	public static function last_status(): int {
		return self::$last_status;
	}

	/**
	  * @return mixed
	  */
	protected static function last_error_data() {
		return self::$last_error_data;
	}

	protected static function get_base_url(): string {
		return Options::api_url();
	}

	/**
	  * The JSON-LD reference LinkedEvents expects for a related resource, as in
	  * {"@id": "https://api.hel.fi/linkedevents/v1/place/tprek:20566/"}.
	  *
	  * @param string $type Resource path, e.g. 'place', 'keyword', 'language', 'image'.
	  * @param string $id   Resource id, e.g. 'tprek:20566'.
	  */
	public static function reference( string $type, string $id ): array {
		return array(
			'@id' => sprintf( '%s/%s/%s/', static::get_base_url(), $type, $id ),
		);
	}

	protected static function create_request_url( string $base_url, string $path, array $params ): string {
		// LinkedEvents redirects a path without the trailing slash, and WordPress does not
		// resend the body of a redirected PUT.
		$url = sprintf( '%s/%s', $base_url, \trailingslashit( $path ) );

		return $params ? \add_query_arg( $params, $url ) : $url;
	}

	public static function get( string $path, array $params = array() ) {
		return static::request( 'GET', $path, null, $params );
	}

	public static function post( string $path, array $body, array $params = array() ) {
		return static::request( 'POST', $path, $body, $params );
	}

	public static function put( string $path, array $body, array $params = array() ) {
		return static::request( 'PUT', $path, $body, $params );
	}

	/**
	  * @param string     $method HTTP method.
	  * @param string     $path   Request path below the API root.
	  * @param array|null $body   Request body, JSON encoded. Null sends no body.
	  * @param array      $params Query string parameters.
	  *
	  * @return mixed Decoded response, or false on failure. Check last_error() for why.
	  */
	protected static function request( string $method, string $path, ?array $body = null, array $params = array() ) {
		self::reset_error();

		$base_url = static::get_base_url();
		if ( '' === $base_url ) {
			self::$last_error = \__( 'API-osoite puuttuu, tai se ei ole https-osoite hel.fi- tai hel.ninja-verkkotunnuksessa.', 'helsinki-linked-events' );
			return false;
		}

		// Required on reads too: LinkedEvents answers an anonymous read, so the connection
		// test would otherwise pass without a key.
		$api_key = Options::api_key();
		if ( '' === $api_key ) {
			self::$last_error = \__( 'API-avainta ei ole määritetty.', 'helsinki-linked-events' );
			return false;
		}

		$args = array(
			'method'  => $method,
			'timeout' => static::TIMEOUT,
			'headers' => array(
				'Accept' => 'application/json',
				'apikey' => $api_key,
			),
		);

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json; charset=utf-8';
			$args['body']                    = \wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}

		$response = \wp_remote_request( static::create_request_url( $base_url, $path, $params ), $args );

		if ( \is_wp_error( $response ) ) {
			self::$last_error = $response->get_error_message();
			return false;
		}

		self::$last_status = (int) \wp_remote_retrieve_response_code( $response );
		$raw               = \wp_remote_retrieve_body( $response );
		$data              = '' === $raw ? null : json_decode( $raw );

		if ( self::$last_status < 200 || self::$last_status > 299 ) {
			self::$last_error_data = $data;
			self::$last_error      = self::describe_error( $data, $raw );
			return false;
		}

		// A 204 has no body but is still a success.
		return null === $data ? true : $data;
	}

	private static function reset_error(): void {
		self::$last_error      = '';
		self::$last_status     = 0;
		self::$last_error_data = null;
	}

	/**
	  * Turns an error body into one log line: per-field validation errors, as in
	  * {"keywords": ["This field is required."]}, become "keywords: This field is required.".
	  *
	  * @param mixed  $data Decoded error body.
	  * @param string $raw  Raw body, used when the response was not JSON.
	  */
	private static function describe_error( $data, string $raw ): string {
		$messages = null === $data
			? array_filter( array( trim( \wp_strip_all_tags( $raw ) ) ) )
			: self::flatten_messages( $data );

		if ( ! $messages ) {
			return sprintf(
				/* translators: %d: HTTP status code. */
				\__( 'rajapinta vastasi HTTP %d', 'helsinki-linked-events' ),
				self::$last_status
			);
		}

		// The first few field errors name the problem well enough for a log line.
		$shown = array_slice( $messages, 0, 5 );
		if ( count( $messages ) > count( $shown ) ) {
			$shown[] = sprintf( '(+%d)', count( $messages ) - count( $shown ) );
		}

		return sprintf( 'HTTP %d — %s', self::$last_status, implode( '; ', $shown ) );
	}

	/**
	  * @param mixed $value
	  */
	private static function flatten_messages( $value ): array {
		if ( is_scalar( $value ) ) {
			return array( (string) $value );
		}

		if ( null === $value ) {
			return array();
		}

		$out = array();
		foreach ( (array) $value as $key => $item ) {
			foreach ( self::flatten_messages( $item ) as $message ) {
				$out[] = is_string( $key ) ? $key . ': ' . $message : $message;
			}
		}

		return $out;
	}
}
