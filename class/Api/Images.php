<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use function CityOfHelsinki\WordPress\LinkedEventsWebhook\meta_key;

/**
  * Registers images with the LinkedEvents image endpoint, for events to reference.
  * LinkedEvents fetches the file itself, so the media library has to be public.
  */
class Images extends Client {

	private const ENDPOINT = 'image';

	/**
	  * The attachment's LinkedEvents image id, registering the image if needed. Cached on
	  * the attachment with its url, so a replaced file gets a new image.
	  *
	  * @return string Empty when the attachment cannot be exported.
	  */
	public static function ensure( int $attachment_id ): string {
		$url = \wp_get_attachment_url( $attachment_id );
		if ( ! $url ) {
			return '';
		}

		$cached = \get_post_meta( $attachment_id, meta_key( 'image' ), true );
		if ( is_array( $cached ) && ! empty( $cached['id'] ) && ( $cached['url'] ?? '' ) === $url ) {
			return (string) $cached['id'];
		}

		// An image LinkedEvents cannot reach fails every time, so a failure is remembered for
		// an hour instead of being retried on every export.
		if ( \get_transient( self::failure_key( $attachment_id ) ) ) {
			return '';
		}

		$payload = array_filter(
			array(
				'url'               => $url,
				'name'              => \get_the_title( $attachment_id ),
				'photographer_name' => \get_post_meta( $attachment_id, '_credit', true )
					?: \get_post_meta( $attachment_id, 'photographer', true ),
				'alt_text'          => \get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),

				// The API defaults to 'cc_by', which would license museum photography onward.
				'license'           => \apply_filters(
					'helsinki_linked_events_webhook_image_license',
					'event_only',
					$attachment_id
				),
			),
			static fn( $value ) => '' !== $value && null !== $value
		);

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
				'id'  => $id,
				'url' => $url,
			)
		);

		return $id;
	}

	private static function failure_key( int $attachment_id ): string {
		return 'helsinki_linked_events_image_fail_' . $attachment_id;
	}
}
