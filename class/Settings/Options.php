<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use function CityOfHelsinki\WordPress\LinkedEventsWebhook\option_name;

/**
  * Typed readers for the plugin settings, so that option names and fallbacks live in one
  * place.
  */
class Options {

	public const DEFAULT_API_URL = 'https://api.hel.fi/linkedevents/v1';

	/**
	  * Constant that overrides the stored API key, keeping it out of a database that is
	  * copied between environments.
	  */
	public const API_KEY_CONSTANT = 'HELSINKI_LINKED_EVENTS_WEBHOOK_API_KEY';

	/**
	  * The only post types the integration exports, whatever the stored option says.
	  */
	public const SUPPORTED_POST_TYPES = array( 'event', 'exhibit' );

	/**
	  * How a post without an end date gets the end time sent to LinkedEvents.
	  */
	public const END_TIME_ONE_YEAR = 'one_year';
	public const END_TIME_FIXED    = 'fixed';

	/**
	  * Format of the stored fixed end time, in the site's timezone.
	  */
	public const END_TIME_FORMAT = 'Y-m-d H:i';

	/**
	  * Domains the API address must be under. The API key is sent to that address, so no
	  * other host is accepted.
	  */
	public const ALLOWED_API_DOMAINS = array( 'hel.fi', 'hel.ninja' );

	/**
	  * The API root, or empty when the stored address is not an allowed one.
	  */
	public static function api_url(): string {
		$url = \untrailingslashit( trim( (string) \get_option( option_name( 'api_url' ), self::DEFAULT_API_URL ) ) ) ?: self::DEFAULT_API_URL;

		return self::is_allowed_api_url( $url ) ? $url : '';
	}

	/**
	  * True for an https address under one of the allowed domains.
	  */
	public static function is_allowed_api_url( string $url ): bool {
		$parts = \wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) ) {
			return false;
		}

		$host = strtolower( $parts['host'] );
		foreach ( self::ALLOWED_API_DOMAINS as $domain ) {
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return true;
			}
		}

		return false;
	}

	public static function api_key(): string {
		if ( defined( self::API_KEY_CONSTANT ) ) {
			return (string) constant( self::API_KEY_CONSTANT );
		}

		return (string) \get_option( option_name( 'api_key' ), '' );
	}

	/**
	  * True when the key comes from wp-config.php, making the settings field read-only.
	  */
	public static function api_key_is_constant(): bool {
		return defined( self::API_KEY_CONSTANT );
	}

	/**
	  * LinkedEvents publisher organization id, e.g. 'ahjo:46501'. Normally empty, letting
	  * the API key decide; only a key with rights to several organizations needs it.
	  */
	public static function publisher(): string {
		return (string) \get_option( option_name( 'publisher' ), '' );
	}

	/**
	  * The selected post types that are supported and still registered.
	  */
	public static function post_types(): array {
		$types = \get_option( option_name( 'post_types' ), array() );

		if ( ! is_array( $types ) ) {
			return array();
		}

		return array_values( array_filter( array_intersect( $types, self::SUPPORTED_POST_TYPES ), 'post_type_exists' ) );
	}

	/**
	  * Whether "Update to LinkedEvents" is on for posts where no choice has been made.
	  */
	public static function export_by_default(): bool {
		return '1' === (string) \get_option( option_name( 'export_by_default' ), '0' );
	}

	/**
	  * Keyword id used when a post has none of its own, e.g. 'yso:p5121'. LinkedEvents does
	  * not publish an event without a keyword. Empty means no fallback.
	  */
	public static function default_keyword(): string {
		return trim( (string) \get_option( option_name( 'default_keyword' ), '' ) );
	}

	/**
	  * Photographer name or image source sent for an image whose attachment has none.
	  */
	public static function default_photographer(): string {
		return trim( (string) \get_option( option_name( 'default_photographer' ), '' ) );
	}

	/**
	  * Alt text sent for an image whose attachment has none.
	  */
	public static function default_alt_text(): string {
		return trim( (string) \get_option( option_name( 'default_alt_text' ), '' ) );
	}

	/**
	  * The end time for a post without an end date: a year after its start, or a fixed time.
	  * The fixed mode is only reported when a valid time is stored.
	  *
	  * @return array{mode: string, fixed: string}
	  */
	public static function end_time_fallback(): array {
		$value = \get_option( option_name( 'end_time_fallback' ), array() );
		$value = is_array( $value ) ? $value : array();
		$fixed = trim( (string) ( $value['fixed'] ?? '' ) );
		$valid = '' !== $fixed && false !== \DateTimeImmutable::createFromFormat( self::END_TIME_FORMAT, $fixed );

		return array(
			'mode'  => ( $valid && self::END_TIME_FIXED === ( $value['mode'] ?? '' ) ) ? self::END_TIME_FIXED : self::END_TIME_ONE_YEAR,
			'fixed' => $valid ? $fixed : '',
		);
	}

	public static function exports_post_type( string $post_type ): bool {
		return in_array( $post_type, self::post_types(), true );
	}

	/**
	  * True when the plugin has enough configuration to talk to the API at all.
	  */
	public static function is_configured(): bool {
		return '' !== self::api_url() && '' !== self::api_key();
	}
}
