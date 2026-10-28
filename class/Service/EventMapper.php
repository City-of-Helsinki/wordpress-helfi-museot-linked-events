<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CityOfHelsinki\WordPress\LinkedEventsWebhook\Api\Client;
use CityOfHelsinki\WordPress\LinkedEventsWebhook\Api\Images;
use CityOfHelsinki\WordPress\LinkedEventsWebhook\Settings\Options;

use function CityOfHelsinki\WordPress\LinkedEventsWebhook\meta_key;
use function CityOfHelsinki\WordPress\LinkedEventsWebhook\Integrations\Polylang\post_ids;

/**
  * Turns a Polylang translation group into a LinkedEvents event body, reading the Helmuseo
  * theme's `event` and `exhibit` fields. Other themes supply their values through the
  * filters listed in the README.
  *
  * Texts are read per language. Everything else is read from one published version, so
  * that an unpublished version's fields never reach the API.
  *
  * @link https://api.hel.fi/linkedevents/v1/event/
  */
class EventMapper {

	/**
	  * Term meta holding a term's LinkedEvents keyword id, e.g. 'yso:p11185', written by the
	  * field in includes/taxonomy-fields.php.
	  */
	public const KEYWORD_TERM_META = 'linked_events_keyword_id';

	/**
	  * Taxonomies whose terms become LinkedEvents keywords.
	  */
	private const KEYWORD_TAXONOMIES = array( 'event_type', 'event_keyword' );

	/**
	  * Taxonomy whose terms become the target audience.
	  */
	private const AUDIENCE_TAXONOMY = 'event_audience';

	private const LANGUAGE_TAXONOMY = 'event_language';

	/**
	  * The languages exported. Every multilingual field carries all three keys, so that a
	  * language without content is blanked rather than left with an old value.
	  *
	  * @link https://api.hel.fi/linkedevents/v1/language/
	  */
	public const SUPPORTED_LANGUAGES = array( 'fi', 'sv', 'en' );

	private const ORGANIZER_TAXONOMY = 'event_organizer';

	/**
	  * Where the theme keeps each post type's dates, price and LinkedEvents-only fields. An
	  * exhibition's dates are shown without a time of day and sent the same way, and a free
	  * text can replace the museum's opening hours for it.
	  *
	  * The LinkedEvents-only fields sit in an ACF group field, so their meta keys carry the
	  * group's name as a prefix.
	  */
	private const POST_TYPES = array(
		'event'   => array(
			'start_date'             => 'event_start_date',
			'end_date'               => 'event_end_date',
			'cost'                   => 'event_cost',
			'cost_additional'        => 'event_cost_additional',
			'opening_info'           => '',
			'additional_description' => 'event_le_extra_fields_event_additional_le_description',
			'registration_url'       => 'event_le_extra_fields_event_additional_le_url',
			'dates_only'             => false,
		),
		'exhibit' => array(
			'start_date'             => 'exhibit_start_date',
			'end_date'               => 'exhibit_end_date',
			'cost'                   => 'exhibit_cost',
			'cost_additional'        => 'exhibit_cost_additional',
			'opening_info'           => 'exhibit_exceptional_opening_information',
			'additional_description' => 'exhibit_le_extra_fields_exhibit_additional_le_description',
			'registration_url'       => 'exhibit_le_extra_fields_exhibit_additional_le_url',
			'dates_only'             => true,
		),
	);

	/**
	  * Fields LinkedEvents does not publish an event without, checked here so that the log
	  * names the missing field instead of reporting a rejected request.
	  */
	private const REQUIRED_FIELDS = array(
		'name',
		'description',
		'short_description',
		'location',
		'keywords',
		'start_time',
		'offers',
	);

	/**
	  * Field lengths LinkedEvents enforces. A longer value fails the whole request, so it is
	  * cut here.
	  */
	private const NAME_MAX_LENGTH                = 255;
	private const SHORT_DESCRIPTION_MAX_LENGTH   = 160;
	private const PROVIDER_MAX_LENGTH            = 512;
	private const LOCATION_EXTRA_INFO_MAX_LENGTH = 400;
	private const OFFER_INFO_URL_MAX_LENGTH      = 1000;

	/**
	  * The tags and attributes sent in a description, all of them ones LinkedEvents keeps.
	  * Of the others it allows, div carries no formatting, acronym is obsolete and code is
	  * not wanted, so their text is sent as plain text.
	  */
	private const DESCRIPTION_TAGS = array(
		'a'          => array(
			'href'  => true,
			'title' => true,
		),
		'abbr'       => array( 'title' => true ),
		'b'          => array(),
		'blockquote' => array(),
		'br'         => array(),
		'em'         => array(),
		'i'          => array(),
		'li'         => array(),
		'ol'         => array(),
		'p'          => array(),
		'strong'     => array(),
		'ul'         => array(),
	);

	/**
	  * Largest attendee capacity LinkedEvents stores.
	  */
	public const ATTENDEE_CAPACITY_MAX = 2147483647;

	/**
	  * The event body, without `images`: registering an image creates it in the API, so the
	  * exporter adds them with images() only once the checks have passed.
	  *
	  * @param \WP_Post[] $group    Published posts of the translation group, by language.
	  * @param \WP_Post   $canonical Post that owns the LinkedEvents id.
	  */
	public static function to_payload( array $group, \WP_Post $canonical ): array {
		$source = self::source_post( $group, $canonical );
		$group  = self::by_api_language( $group );

		$name = self::by_language(
			$group,
			static fn( \WP_Post $post ) => self::truncate( self::plain_text( $post->post_title ), self::NAME_MAX_LENGTH )
		);

		$description = self::by_language(
			$group,
			static fn( \WP_Post $post ) => self::description( $post )
		);

		$short_description = self::by_language(
			$group,
			static fn( \WP_Post $post ) => self::short_description( $post )
		);

		// LinkedEvents requires the name, description and short description in the same
		// languages, so a translation missing one of them is dropped rather than allowed to
		// block the others.
		$languages = array_values(
			array_intersect(
				array_keys( $name ),
				array_keys( $description ),
				array_keys( $short_description )
			)
		);

		// LinkedEvents keeps any field a PUT leaves out, so the fields the plugin manages are
		// always sent, blank when empty, or a removed value would stay in the API.
		$payload = array(
			'name'                      => self::language_dict( $name, $languages ),
			'description'               => self::language_dict( $description, $languages ),
			'short_description'         => self::language_dict( $short_description, $languages ),
			'info_url'                  => self::language_dict( self::info_urls( $group ), $languages ),
			'provider'                  => self::language_dict( self::providers( $group ), $languages ),
			'location_extra_info'       => self::language_dict( self::opening_info( $group ), $languages ),
			'end_time'                  => self::end_time( $source ) ?: null,
			'maximum_attendee_capacity' => self::attendee_capacity( $source->ID ),
			'audience'                  => self::references( 'keyword', self::keyword_ids( $source, array( self::AUDIENCE_TAXONOMY ) ) ),
			'in_language'               => self::references( 'language', self::languages( $source ) ),
			'offers'                    => self::offers( $group, $languages ),
			'event_status'              => 'EventScheduled',
			'publication_status'        => 'public',
		);

		// Left out when empty: blanking a required field would wipe a good value in the API
		// over a mistake in WordPress, and validate() stops the export anyway. An empty
		// publisher lets the API key decide.
		$optional = array(
			'start_time' => self::datetime( $source, 'start_date' ),
			'location'   => self::location( $source ),
			'keywords'   => self::references( 'keyword', self::keywords( $source ) ),
			'publisher'  => Options::publisher(),
		);

		foreach ( $optional as $field => $value ) {
			if ( '' !== $value && array() !== $value ) {
				$payload[ $field ] = $value;
			}
		}

		return (array) \apply_filters(
			'helsinki_linked_events_webhook_payload',
			$payload,
			$canonical,
			$group
		);
	}

	/**
	  * The "Maximum attendee capacity" entered in the metabox. Shared by the
	  * translation group like the event itself. Required, with 0 until one is given.
	  */
	public static function attendee_capacity( int $post_id ): int {
		foreach ( post_ids( $post_id ) as $id ) {
			$value = (string) \get_post_meta( $id, meta_key( 'attendee_capacity' ), true );
			if ( '' !== $value ) {
				return (int) $value;
			}
		}

		return 0;
	}

	/**
	  * Stores the capacity on every post of the translation group.
	  */
	public static function set_attendee_capacity( int $post_id, int $capacity ): void {
		foreach ( post_ids( $post_id ) as $id ) {
			\update_post_meta( $id, meta_key( 'attendee_capacity' ), $capacity );
		}
	}

	/**
	  * The published version the non-text fields are read from: the canonical post, or the
	  * first published translation while the canonical post is not published.
	  *
	  * @param \WP_Post[] $group Published posts of the translation group.
	  */
	public static function source_post( array $group, \WP_Post $canonical ): \WP_Post {
		foreach ( $group as $post ) {
			if ( $post->ID === $canonical->ID ) {
				return $post;
			}
		}

		return reset( $group ) ?: $canonical;
	}

	/**
	  * Names of the required fields the payload is missing.
	  */
	public static function validate( array $payload ): array {
		$missing = array();

		foreach ( self::REQUIRED_FIELDS as $field ) {
			$value = $payload[ $field ] ?? null;

			// A multilingual field always has every key, so it is empty when all are blank.
			if ( is_array( $value ) ) {
				$value = array_filter(
					$value,
					static fn( $item ) => '' !== $item && array() !== $item && null !== $item
				);
			}

			if ( empty( $value ) ) {
				$missing[] = $field;
			}
		}

		return $missing;
	}

	/**
	  * What each language version lacks of the three texts that have to travel together. A
	  * missing name rarely means an empty title, but a version dropped for want of body text.
	  *
	  * @param \WP_Post[] $group
	  *
	  * @return string Empty when every language version is complete.
	  */
	public static function text_problem( array $group ): string {
		$group = self::by_api_language( $group );

		if ( ! $group ) {
			return \__( 'Yhdelläkään julkaistulla kieliversiolla ei ole tuettua kieltä.', 'helsinki-linked-events' );
		}

		$problems = array();

		foreach ( $group as $language => $post ) {
			$missing = array();

			if ( '' === self::plain_text( $post->post_title ) ) {
				$missing[] = \__( 'otsikko', 'helsinki-linked-events' );
			}

			if ( '' === self::description( $post ) ) {
				$missing[] = \__( 'sisältö', 'helsinki-linked-events' );
			}

			if ( '' === self::short_description( $post ) ) {
				$missing[] = \__( 'ingressi', 'helsinki-linked-events' );
			}

			if ( $missing ) {
				$problems[] = $language . ': ' . implode( ', ', $missing );
			}
		}

		if ( ! $problems ) {
			return '';
		}

		return sprintf(
			/* translators: %s: per language list, such as "fi: content, lead". */
			\__( 'Kieliversiot — %s. Tapahtuma viedään vain kielellä, jolla on sekä otsikko, sisältö että ingressi.', 'helsinki-linked-events' ),
			implode( '; ', $problems )
		);
	}

	/**
	  * Re-keys a translation group by LinkedEvents language ids. Polylang slugs and WordPress
	  * locales vary ('sv', 'sv_SE', 'sv-se') but name the same language, so they are
	  * normalised here; versions in any other language are dropped.
	  *
	  * @param \WP_Post[] $group
	  *
	  * @return \WP_Post[]
	  */
	private static function by_api_language( array $group ): array {
		$out = array();

		foreach ( $group as $language => $post ) {
			$code = self::language_code( (string) $language );

			if ( '' !== $code && ! isset( $out[ $code ] ) ) {
				$out[ $code ] = $post;
			}
		}

		return $out;
	}

	/**
	  * Reads a language slug, a WordPress locale or a term slug as an API language id.
	  *
	  * @return string One of the supported ids, or an empty string for anything else.
	  */
	public static function language_code( string $value ): string {
		$value = strtolower( str_replace( '-', '_', trim( $value ) ) );

		// The API has no regional variants: 'sv_SE' is 'sv'.
		$code = explode( '_', $value )[0];

		return in_array( $code, self::SUPPORTED_LANGUAGES, true ) ? $code : '';
	}

	/**
	  * Builds a LinkedEvents language dictionary, as in {"fi": "...", "sv": "..."}.
	  *
	  * @param \WP_Post[] $group
	  */
	private static function by_language( array $group, callable $value ): array {
		$out = array();

		foreach ( $group as $lang => $post ) {
			$text = trim( (string) $value( $post ) );
			if ( '' !== $text ) {
				$out[ $lang ] = $text;
			}
		}

		return $out;
	}

	/**
	  * The post's own address per language, which the event links back to.
	  *
	  * @param \WP_Post[] $group
	  */
	private static function info_urls( array $group ): array {
		return self::by_language(
			$group,
			static fn( \WP_Post $post ) => (string) \get_permalink( $post )
		);
	}

	/**
	  * Who runs the event, per language.
	  *
	  * @param \WP_Post[] $group
	  */
	private static function providers( array $group ): array {
		return self::by_language(
			$group,
			static fn( \WP_Post $post ) => self::truncate(
				self::term_names( $post, self::ORGANIZER_TAXONOMY ),
				self::PROVIDER_MAX_LENGTH
			)
		);
	}

	/**
	  * An exhibition's exceptional opening information, per language. Sent as the location's
	  * extra information, which tapahtumat.hel.fi shows under "Location extra info" right
	  * after the description; LinkedEvents has no field of an event's own for opening hours.
	  *
	  * @param \WP_Post[] $group
	  */
	private static function opening_info( array $group ): array {
		return self::by_language(
			$group,
			static fn( \WP_Post $post ) => self::truncate(
				self::meta_text( $post, 'opening_info' ),
				self::LOCATION_EXTRA_INFO_MAX_LENGTH
			)
		);
	}

	/**
	  * Narrows a language dictionary to the languages the event is being sent in.
	  */
	private static function only_languages( array $values, array $languages ): array {
		return array_intersect_key( $values, array_flip( $languages ) );
	}

	/**
	  * The dictionary sent for a multilingual field. Every language gets a key, blank when the
	  * event is not sent in it, because the API keeps any language the request leaves out.
	  */
	private static function language_dict( array $values, array $languages ): array {
		$values = self::only_languages( $values, $languages );

		$dictionary = array();
		foreach ( self::SUPPORTED_LANGUAGES as $language ) {
			$dictionary[ $language ] = (string) ( $values[ $language ] ?? '' );
		}

		return $dictionary;
	}

	/**
	  * Cuts a value to what LinkedEvents accepts, at a word boundary where there is one.
	  */
	private static function truncate( string $value, int $length ): string {
		if ( mb_strlen( $value ) <= $length ) {
			return $value;
		}

		$cut = mb_substr( $value, 0, $length );

		// Cut at the last space, unless that would throw away most of the text.
		$space = mb_strrpos( $cut, ' ' );
		if ( false !== $space && $space > $length * 0.6 ) {
			$cut = mb_substr( $cut, 0, $space );
		}

		return rtrim( $cut, " \t\n\r\0\x0B.,;:-" );
	}

	/**
	  * The description sent to LinkedEvents: the alternative description entered for it,
	  * or else the post content.
	  */
	private static function description( \WP_Post $post ): string {
		$key         = self::post_type( $post )['additional_description'];
		$alternative = '' === $key ? '' : trim( (string) \get_post_meta( $post->ID, $key, true ) );

		// The WYSIWYG field stores paragraphs as blank lines, which the site turns into
		// paragraphs only when showing them.
		return '' !== $alternative ? self::reduce_markup( \wpautop( $alternative ) ) : self::body( $post );
	}

	/**
	  * The post content rendered from its blocks, reduced to the tags LinkedEvents keeps.
	  */
	private static function body( \WP_Post $post ): string {
		return self::reduce_markup( self::render_content( $post ) );
	}

	/**
	  * Markup reduced to the tags LinkedEvents keeps in a description, on a single line.
	  * LinkedEvents turns any other tag into visible text instead of dropping it, so the
	  * rest are removed here and their text kept. Headings, which it does not allow, become
	  * bold paragraphs.
	  */
	private static function reduce_markup( string $content ): string {
		$content = (string) preg_replace( '#<h[1-6]\b[^>]*>(.*?)</h[1-6]\s*>#is', '<p><strong>$1</strong></p>', $content );
		$content = \wp_kses( $content, self::DESCRIPTION_TAGS );

		return trim( preg_replace( '/\s+/u', ' ', $content ) ?? $content );
	}

	/**
	  * Renders the post's blocks with it as the global post, which dynamic blocks read. In
	  * cron the global would otherwise be whatever the request left behind.
	  */
	private static function render_content( \WP_Post $post ): string {
		$previous = $GLOBALS['post'] ?? null;

		$GLOBALS['post'] = $post;
		\setup_postdata( $post );

		$content = \do_blocks( $post->post_content );

		if ( $previous instanceof \WP_Post ) {
			$GLOBALS['post'] = $previous;
			\setup_postdata( $previous );
		} else {
			unset( $GLOBALS['post'] );
		}

		return $content;
	}

	/**
	  * Short description as plain text of at most 160 characters, a limit LinkedEvents
	  * rejects the event over.
	  */
	private static function short_description( \WP_Post $post ): string {
		$lead = \get_post_meta( $post->ID, 'hero_lead_text', true );
		if ( is_string( $lead ) && '' !== trim( $lead ) ) {
			return self::truncate( self::plain_text( $lead ), self::SHORT_DESCRIPTION_MAX_LENGTH );
		}

		if ( '' !== trim( $post->post_excerpt ) ) {
			return self::truncate( self::plain_text( $post->post_excerpt ), self::SHORT_DESCRIPTION_MAX_LENGTH );
		}

		// Last resort, so that an otherwise complete event is not held back. The alternative
		// description is for the description only.
		return self::truncate(
			self::plain_text( self::body( $post ) ),
			self::SHORT_DESCRIPTION_MAX_LENGTH
		);
	}

	private static function plain_text( string $value ): string {
		return trim( html_entity_decode( \wp_strip_all_tags( $value ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	  * The post type's entry in POST_TYPES, an event's for any other type.
	  */
	private static function post_type( \WP_Post $post ): array {
		return self::POST_TYPES[ $post->post_type ] ?? self::POST_TYPES['event'];
	}

	/**
	  * A text field of the post's type as plain text, e.g. 'cost'.
	  *
	  * @return string Empty when the field is blank, or the post type has no such field.
	  */
	private static function meta_text( \WP_Post $post, string $field ): string {
		$meta_key = self::post_type( $post )[ $field ];

		return '' === $meta_key ? '' : self::plain_text( (string) \get_post_meta( $post->ID, $meta_key, true ) );
	}

	/**
	  * A date field formatted for LinkedEvents, empty when the field is.
	  *
	  * @param string $field 'start_date' or 'end_date'.
	  */
	private static function datetime( \WP_Post $post, string $field ): string {
		$date = self::date_field( $post, $field );

		return $date ? self::format_date( $post, $date ) : '';
	}

	/**
	  * The end time sent to LinkedEvents. A post without an end date, such as a permanent
	  * exhibition, gets the one chosen in the settings; the post itself is left as it is.
	  */
	private static function end_time( \WP_Post $post ): string {
		$date = self::date_field( $post, 'end_date' ) ?? self::fallback_end( $post );

		return $date ? self::format_date( $post, $date ) : '';
	}

	/**
	  * The settings' end time for a post without an end date: the fixed time, or a year after
	  * the start. Null when there is no start to count from.
	  */
	private static function fallback_end( \WP_Post $post ): ?\DateTimeImmutable {
		$fallback = Options::end_time_fallback();

		if ( Options::END_TIME_FIXED === $fallback['mode'] ) {
			return \DateTimeImmutable::createFromFormat( Options::END_TIME_FORMAT, $fallback['fixed'], \wp_timezone() ) ?: null;
		}

		$start = self::date_field( $post, 'start_date' );

		return $start ? $start->modify( '+1 year' ) : null;
	}

	/**
	  * Why the event is not exported because its end time, its own or the one from the
	  * settings, has passed. LinkedEvents refuses to create or update a past event, so it
	  * is neither queued nor sent.
	  *
	  * @return string Empty when the event has not ended.
	  */
	public static function ended( \WP_Post $post ): string {
		$own = self::date_field( $post, 'end_date' );
		$end = $own ?? self::fallback_end( $post );
		if ( ! $end ) {
			return '';
		}

		// A date without a time lasts until the end of the day.
		$dates_only = self::post_type( $post )['dates_only'];
		if ( ( $dates_only ? $end->setTime( 23, 59, 59 ) : $end ) >= \current_datetime() ) {
			return '';
		}

		$date = self::display_date( $post, $end );

		if ( $own ) {
			return sprintf(
				/* translators: %s: end date. */
				\__( 'Tapahtuma on päättynyt %s. Linked Events ei hyväksy menneitä tapahtumia, joten sitä ei viedä.', 'helsinki-linked-events' ),
				$date
			);
		}

		$rule = Options::END_TIME_FIXED === Options::end_time_fallback()['mode']
			? \__( 'kiinteä päättymisaika', 'helsinki-linked-events' )
			: \__( 'vuosi alkamisesta', 'helsinki-linked-events' );

		return sprintf(
			/* translators: 1: end time, 2: the rule that produced it. */
			\__( 'Päättymispäivä puuttuu, ja asetusten mukainen päättymisaika %1$s (%2$s) on mennyt. Linked Events ei hyväksy menneitä tapahtumia, joten tapahtumaa ei viedä. Lisää päättymispäivä tai muuta Linked Events -asetusten päättymisaikaa.', 'helsinki-linked-events' ),
			$date,
			$rule
		);
	}

	/**
	  * Why the fixed end time from the settings would be refused: it is before the start.
	  *
	  * @return string Empty when the post has an end date of its own, or the end is fine.
	  */
	public static function end_time_problem( \WP_Post $post ): string {
		if ( self::date_field( $post, 'end_date' ) ) {
			return '';
		}

		$end   = self::fallback_end( $post );
		$start = self::date_field( $post, 'start_date' );
		if ( ! $end || ! $start || $end >= $start ) {
			return '';
		}

		return sprintf(
			/* translators: %s: end time. */
			\__( 'Päättymispäivä puuttuu, ja asetusten kiinteä päättymisaika %s on ennen alkamisaikaa, joten Linked Events ei hyväksy sitä. Lisää päättymispäivä tai muuta Linked Events -asetusten päättymisaikaa.', 'helsinki-linked-events' ),
			self::display_date( $post, $end )
		);
	}

	private static function display_date( \WP_Post $post, \DateTimeImmutable $date ): string {
		return \wp_date( self::post_type( $post )['dates_only'] ? 'j.n.Y' : 'j.n.Y H:i', $date->getTimestamp() );
	}

	/**
	  * A date field in the site's timezone; ACF stores local time without a zone, which PHP
	  * would otherwise read as UTC.
	  */
	private static function date_field( \WP_Post $post, string $field ): ?\DateTimeImmutable {
		$value = \get_post_meta( $post->ID, self::post_type( $post )[ $field ], true );
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}

		$value    = trim( $value );
		$timezone = \wp_timezone();

		foreach ( array( 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d', 'Ymd' ) as $format ) {
			$date = \DateTimeImmutable::createFromFormat( $format, $value, $timezone );

			if ( $date instanceof \DateTimeImmutable && $date->format( $format ) === $value ) {
				// A date without a time parses with the current clock time.
				return false === strpos( $format, 'H' ) ? $date->setTime( 0, 0 ) : $date;
			}
		}

		$timestamp = strtotime( $value );

		return $timestamp ? ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $timezone ) : null;
	}

	/**
	  * ISO 8601, or the date alone for a post type shown without times of day, which
	  * LinkedEvents stores without a time.
	  */
	private static function format_date( \WP_Post $post, \DateTimeImmutable $date ): string {
		return $date->format( self::post_type( $post )['dates_only'] ? 'Y-m-d' : 'c' );
	}

	/**
	  * The event's place: 'tprek:' and the service registry id the museot-tpr plugin stores
	  * on the location post, read locally.
	  */
	private static function location( \WP_Post $post ): array {
		$place_id = '';

		$location_id = self::related_location_id( $post );
		if ( $location_id ) {
			$registry_id = trim( (string) \get_post_meta( $location_id, 'tpr_id', true ) );
			if ( '' !== $registry_id ) {
				$place_id = 'tprek:' . $registry_id;
			}
		}

		$place_id = (string) \apply_filters(
			'helsinki_linked_events_webhook_place_id',
			$place_id,
			$post
		);

		return '' === $place_id ? array() : Client::reference( 'place', $place_id );
	}

	/**
	  * The museum the ACF relationship field points at. The field stores an array of ids even
	  * when it allows only one.
	  */
	private static function related_location_id( \WP_Post $post ): int {
		$related = \get_post_meta( $post->ID, 'location_relationship', true );

		if ( is_array( $related ) ) {
			$related = reset( $related );
		}

		return is_scalar( $related ) ? (int) $related : 0;
	}

	/**
	  * The post's keyword ids, or else the default keyword from the settings, so that a post
	  * without mapped keyword terms can still be exported.
	  *
	  * @return string[]
	  */
	private static function keywords( \WP_Post $post ): array {
		$ids = (array) \apply_filters(
			'helsinki_linked_events_webhook_keywords',
			self::keyword_ids( $post, self::KEYWORD_TAXONOMIES ),
			$post
		);

		if ( ! $ids && '' !== Options::default_keyword() ) {
			$ids = array( Options::default_keyword() );
		}

		return $ids;
	}

	/**
	  * Collects the LinkedEvents keyword ids stored on the post's terms.
	  *
	  * @return string[]
	  */
	private static function keyword_ids( \WP_Post $post, array $taxonomies ): array {
		$ids = array();

		foreach ( self::terms_in( $post, $taxonomies ) as $term ) {
			$id = trim( (string) \get_term_meta( $term->term_id, self::KEYWORD_TERM_META, true ) );
			if ( '' !== $id ) {
				$ids[] = $id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	  * The post's terms across several taxonomies, skipping ones the site does not have.
	  *
	  * @return \WP_Term[]
	  */
	private static function terms_in( \WP_Post $post, array $taxonomies ): array {
		$out = array();

		foreach ( $taxonomies as $taxonomy ) {
			if ( ! \taxonomy_exists( $taxonomy ) ) {
				continue;
			}

			$terms = \get_the_terms( $post, $taxonomy );
			if ( is_array( $terms ) ) {
				$out = array_merge( $out, $terms );
			}
		}

		return $out;
	}

	/**
	  * Why the event has no place, in terms an editor can fix.
	  *
	  * @return string Empty when the place resolved after all.
	  */
	public static function location_problem( \WP_Post $post ): string {
		$location_id = self::related_location_id( $post );

		if ( ! $location_id ) {
			return \__( 'Tapahtumalle ei ole valittu museota.', 'helsinki-linked-events' );
		}

		if ( '' === trim( (string) \get_post_meta( $location_id, 'tpr_id', true ) ) ) {
			return sprintf(
				/* translators: 1: post title of the museum, 2: post ID of the museum. */
				\__( 'Museolla %1$s (#%2$d) ei ole tpr_id-tunnistetta, jonka TPR-lisäosan tuonti kirjoittaa.', 'helsinki-linked-events' ),
				\get_the_title( $location_id ),
				$location_id
			);
		}

		return '';
	}

	/**
	  * Why the event has no keywords.
	  *
	  * @return string Empty when the keywords resolved after all.
	  */
	public static function keyword_problem( \WP_Post $post ): string {
		$terms = self::terms_in( $post, self::KEYWORD_TAXONOMIES );

		if ( $terms ) {
			$without = array();
			foreach ( $terms as $term ) {
				if ( '' === trim( (string) \get_term_meta( $term->term_id, self::KEYWORD_TERM_META, true ) ) ) {
					$without[] = $term->name;
				}
			}

			if ( ! $without ) {
				return '';
			}

			$problem = sprintf(
				/* translators: %s: comma separated term names. */
				\__( 'Termeiltä %s puuttuu Linked Events -avainsanan tunniste, joka asetetaan termin muokkausnäkymässä.', 'helsinki-linked-events' ),
				implode( ', ', $without )
			);
		} else {
			$problem = \__( 'Sisällölle ei ole valittu yhtään tapahtumatyyppiä tai avainsanaa.', 'helsinki-linked-events' );
		}

		// A default keyword would have filled the gap, so its absence is part of the reason.
		if ( '' === Options::default_keyword() ) {
			$problem .= ' ' . \__( 'Linked Events -asetuksissa ei myöskään ole oletusavainsanaa.', 'helsinki-linked-events' );
		}

		return $problem;
	}

	/**
	  * Language ids from the terms whose slug or name is one of the three languages. Others
	  * are dropped: an id LinkedEvents does not have would fail the whole event.
	  *
	  * @return string[]
	  */
	private static function languages( \WP_Post $post ): array {
		if ( ! \taxonomy_exists( self::LANGUAGE_TAXONOMY ) ) {
			return array();
		}

		$terms = \get_the_terms( $post, self::LANGUAGE_TAXONOMY );
		if ( ! is_array( $terms ) ) {
			return array();
		}

		$by_name = array(
			'suomi'    => 'fi',
			'finnish'  => 'fi',
			'finska'   => 'fi',
			'ruotsi'   => 'sv',
			'swedish'  => 'sv',
			'svenska'  => 'sv',
			'englanti' => 'en',
			'english'  => 'en',
			'engelska' => 'en',
		);

		$codes = array();
		foreach ( $terms as $term ) {
			$code = self::language_code( $term->slug );
			if ( '' !== $code ) {
				$codes[] = $code;
				continue;
			}

			$name = \remove_accents( strtolower( $term->name ) );
			if ( isset( $by_name[ $name ] ) ) {
				$codes[] = $by_name[ $name ];
			}
		}

		return array_values( array_unique( $codes ) );
	}

	private static function term_names( \WP_Post $post, string $taxonomy ): string {
		if ( ! \taxonomy_exists( $taxonomy ) ) {
			return '';
		}

		$terms = \get_the_terms( $post, $taxonomy );
		if ( ! is_array( $terms ) ) {
			return '';
		}

		return implode( ', ', \wp_list_pluck( $terms, 'name' ) );
	}

	/**
	  * The event's price and registration or ticket link, as LinkedEvents' single offer
	  * entry. tapahtumat.hel.fi shows the link as the "Buy tickets" or "Enrol" button.
	  *
	  * @param \WP_Post[] $group
	  */
	private static function offers( array $group, array $languages ): array {
		$price = self::only_languages(
			self::by_language(
				$group,
				static fn( \WP_Post $post ) => self::meta_text( $post, 'cost' )
			),
			$languages
		);

		$description = self::only_languages(
			self::by_language(
				$group,
				static fn( \WP_Post $post ) => self::meta_text( $post, 'cost_additional' )
			),
			$languages
		);

		// An offer is always sent: LinkedEvents does not publish an event without is_free.
		// An empty price means the venue's own admission applies, so it is not free.
		$offer = array( 'is_free' => self::price_is_free( $price ) );

		if ( $price ) {
			$offer['price'] = $price;
		}

		if ( $description ) {
			$offer['description'] = $description;
		}

		// Offers are replaced whole on every update, so a removed link disappears too.
		$info_url = self::only_languages(
			self::by_language(
				$group,
				static fn( \WP_Post $post ) => self::registration_url( $post )
			),
			$languages
		);

		if ( $info_url ) {
			$offer['info_url'] = $info_url;
		}

		return array( $offer );
	}

	/**
	  * The registration or ticket link entered for LinkedEvents, as an absolute http(s)
	  * address. The field may hold an address with or without a scheme, so a missing one
	  * becomes https.
	  */
	private static function registration_url( \WP_Post $post ): string {
		$url = self::meta_text( $post, 'registration_url' );

		if ( str_starts_with( $url, '//' ) ) {
			$url = 'https:' . $url;
		} elseif ( '' !== $url && false === strpos( $url, '://' ) && ! preg_match( '#^[a-z][a-z0-9+.-]*:(?!\d)#i', $url ) ) {
			$url = 'https://' . $url;
		}

		$url  = \esc_url_raw( $url, array( 'http', 'https' ) );
		$host = (string) \wp_parse_url( $url, PHP_URL_HOST );

		if ( false === strpos( $host, '.' ) || mb_strlen( $url ) > self::OFFER_INFO_URL_MAX_LENGTH ) {
			return '';
		}

		return $url;
	}

	/**
	  * True when the price reads as nothing to pay, a zero amount or a word for free
	  * admission, in every language it is given in.
	  */
	private static function price_is_free( array $price ): bool {
		if ( ! $price ) {
			return false;
		}

		$words = array( 'ilmainen', 'maksuton', 'vapaa paasy', 'free', 'gratis', 'fri entre' );

		foreach ( $price as $text ) {
			$normalised = trim(
				(string) preg_replace( '/[^a-z0-9 ]/', '', \remove_accents( strtolower( (string) $text ) ) )
			);

			if ( in_array( $normalised, $words, true ) ) {
				continue;
			}

			// '0', '0,00 €' and '0.00' all reduce to a run of zeroes.
			if ( preg_match( '/^[0-9]+$/', $normalised ) && 0 === (int) $normalised ) {
				continue;
			}

			return false;
		}

		return true;
	}

	/**
	  * The featured image, registered with LinkedEvents and referenced by id. Registering
	  * creates the image in the API, so this is called only for an event about to be sent.
	  */
	public static function images( \WP_Post $post ): array {
		$attachment_id = (int) \get_post_thumbnail_id( $post );
		if ( ! $attachment_id ) {
			return array();
		}

		$image_id = Images::ensure( $attachment_id );

		// A failed image upload must not hold back the event.
		return '' === $image_id ? array() : array( Client::reference( 'image', $image_id ) );
	}

	/**
	  * @param string[] $ids
	  */
	private static function references( string $type, array $ids ): array {
		$ids = array_filter(
			array_map( 'strval', $ids ),
			static fn( string $id ) => '' !== trim( $id )
		);

		return array_map(
			static fn( string $id ) => Client::reference( $type, trim( $id ) ),
			array_values( $ids )
		);
	}
}
