<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CityOfHelsinki\WordPress\LinkedEventsWebhook\Settings\Options;

use function CityOfHelsinki\WordPress\LinkedEventsWebhook\meta_key;

/**
  * Registers images with the LinkedEvents image endpoint, for events to reference.
  * LinkedEvents fetches the file itself, so the media library has to be public.
  */
class Images extends Client {

	private const ENDPOINT = 'image';

	/**
	  * Field lengths LinkedEvents enforces for an image.
	  */
	private const PHOTOGRAPHER_MAX_LENGTH = 255;
	private const ALT_TEXT_MAX_LENGTH     = 320;

	/**
	  * Attachment meta holding the photographer, in order of preference: the Helmuseo
	  * theme's own field first.
	  */
	private const PHOTOGRAPHER_META = array( '_photographer_text', '_credit', 'photographer' );

	/**
	  * The attachment's LinkedEvents image id, registering the image if needed. Cached on the
	  * attachment with what was sent, so a replaced file or changed details get a new image.
	  *
	  * @return string Empty when the attachment cannot be exported.
	  */
	public static function ensure( int $attachment_id ): string {
		$url = \wp_get_attachment_url( $attachment_id );
		if ( ! $url ) {
			return '';
		}

		$payload = array_filter(
			array(
				'url'               => $url,
				'name'              => \get_the_title( $attachment_id ),
				'photographer_name' => mb_substr( self::photographer( $attachment_id ), 0, self::PHOTOGRAPHER_MAX_LENGTH ),
				'alt_text'          => mb_substr( self::alt_text( $attachment_id ), 0, self::ALT_TEXT_MAX_LENGTH ),

				// The API defaults to 'cc_by', which would license museum photography onward.
				'license'           => \apply_filters(
					'helsinki_linked_events_webhook_image_license',
					'event_only',
					$attachment_id
				),
			),
			static fn( $value ) => '' !== $value && null !== $value
		);
		$hash = md5( (string) \wp_json_encode( $payload ) );

		$cached = \get_post_meta( $attachment_id, meta_key( 'image' ), true );
		if ( is_array( $cached ) && ! empty( $cached['id'] ) && ( $cached['hash'] ?? '' ) === $hash ) {
			return (string) $cached['id'];
		}

		// An image LinkedEvents cannot reach fails every time, so a failure is remembered for
		// an hour instead of being retried on every export.
		if ( \get_transient( self::failure_key( $attachment_id ) ) ) {
			return '';
		}

		$response = self::post( self::ENDPOINT, $payload );
		if ( ! $response || empty( $response->id ) ) {
			\set_transient( self::failure_key( $attachment_id ), 1, HOUR_IN_SECONDS );
			return '';
		}

		$id = (string) $response->id;

		\update_post_meta(
			$attachment_id,
			meta_key( 'image' ),
			array(
				'id'   => $id,
				'hash' => $hash,
			)
		);

		return $id;
	}

	/**
	  * The attachment's photographer or image source, or else the default from the settings.
	  * The theme stores the value escaped, so it is decoded back to plain text.
	  */
	private static function photographer( int $attachment_id ): string {
		foreach ( self::PHOTOGRAPHER_META as $meta_key ) {
			$value = trim( html_entity_decode( (string) \get_post_meta( $attachment_id, $meta_key, true ), ENT_QUOTES, 'UTF-8' ) );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return Options::default_photographer();
	}

	/**
	  * The attachment's alt text, or else the default from the settings.
	  */
	private static function alt_text( int $attachment_id ): string {
		$value = trim( (string) \get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );

		return '' !== $value ? $value : Options::default_alt_text();
	}

	private static function failure_key( int $attachment_id ): string {
		return 'helsinki_linked_events_image_fail_' . $attachment_id;
	}
}
