<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CityOfHelsinki\WordPress\LinkedEventsWebhook\Api\Events;
use CityOfHelsinki\WordPress\LinkedEventsWebhook\Service\ExportQueue;
use CityOfHelsinki\WordPress\LinkedEventsWebhook\Service\SyncLogger;

use function CityOfHelsinki\WordPress\LinkedEventsWebhook\option_name;
use function CityOfHelsinki\WordPress\LinkedEventsWebhook\views_path;

const OPTION_GROUP = 'helsinki_linked_events_webhook';
const PAGE_SLUG    = 'helsinki-linked-events-webhook';

/**
  * Seconds an action's result is kept for the admin who ran it.
  */
const NOTICE_TTL = 60;

\add_action( 'helsinki_linked_events_webhook_init', __NAMESPACE__ . '\\setup' );
function setup(): void {
	\add_action( 'admin_menu', __NAMESPACE__ . '\\register_page' );
	\add_action( 'admin_init', __NAMESPACE__ . '\\register_settings' );
	\add_action( 'admin_post_helsinki_linked_events_webhook_test', __NAMESPACE__ . '\\handle_test' );
	\add_action( 'admin_post_helsinki_linked_events_webhook_export_all', __NAMESPACE__ . '\\handle_export_all' );
	\add_action( 'admin_post_helsinki_linked_events_webhook_clear_log', __NAMESPACE__ . '\\handle_clear_log' );
}

function register_page(): void {
	\add_options_page(
		\__( 'Linked Events -asetukset', 'helsinki-linked-events' ),
		\__( 'Linked Events -asetukset', 'helsinki-linked-events' ),
		'manage_options',
		PAGE_SLUG,
		__NAMESPACE__ . '\\render_page'
	);
}

function render_page(): void {
	require views_path( 'settings' ) . 'settings-page.php';
}

/**
  * Registers the settings with the Settings API, which handles the form, the nonce and the
  * saved notice.
  */
function register_settings(): void {
	\register_setting(
		OPTION_GROUP,
		option_name( 'api_url' ),
		array(
			'type'              => 'string',
			'sanitize_callback' => __NAMESPACE__ . '\\sanitize_api_url',
			'default'           => Options::DEFAULT_API_URL,
		)
	);

	\register_setting(
		OPTION_GROUP,
		option_name( 'api_key' ),
		array(
			'type'              => 'string',
			'sanitize_callback' => __NAMESPACE__ . '\\sanitize_api_key',
			'default'           => '',
		)
	);

	\register_setting(
		OPTION_GROUP,
		option_name( 'publisher' ),
		array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => '',
		)
	);

	\register_setting(
		OPTION_GROUP,
		option_name( 'post_types' ),
		array(
			'type'              => 'array',
			'sanitize_callback' => __NAMESPACE__ . '\\sanitize_post_types',
			'default'           => array(),
		)
	);

	\register_setting(
		OPTION_GROUP,
		option_name( 'export_by_default' ),
		array(
			'type'              => 'string',
			'sanitize_callback' => static fn( $value ): string => empty( $value ) ? '0' : '1',
			'default'           => '0',
		)
	);

	\register_setting(
		OPTION_GROUP,
		option_name( 'default_keyword' ),
		array(
			'type'              => 'string',
			'sanitize_callback' => 'CityOfHelsinki\\WordPress\\LinkedEventsWebhook\\TaxonomyFields\\sanitize_keyword_id',
			'default'           => '',
		)
	);

	\register_setting(
		OPTION_GROUP,
		option_name( 'end_time_fallback' ),
		array(
			'type'              => 'array',
			'sanitize_callback' => __NAMESPACE__ . '\\sanitize_end_time_fallback',
			'default'           => array(
				'mode'  => Options::END_TIME_ONE_YEAR,
				'fixed' => '',
			),
		)
	);

	foreach ( array( 'default_photographer', 'default_alt_text' ) as $option ) {
		\register_setting(
			OPTION_GROUP,
			option_name( $option ),
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			)
		);
	}

	\add_settings_section(
		'connection',
		\__( 'Rajapintayhteys', 'helsinki-linked-events' ),
		__NAMESPACE__ . '\\render_connection_description',
		PAGE_SLUG
	);

	\add_settings_field(
		option_name( 'api_url' ),
		\__( 'API-osoite', 'helsinki-linked-events' ),
		__NAMESPACE__ . '\\render_api_url_field',
		PAGE_SLUG,
		'connection',
		array( 'label_for' => option_name( 'api_url' ) )
	);

	\add_settings_field(
		option_name( 'api_key' ),
		\__( 'API-avain', 'helsinki-linked-events' ),
		__NAMESPACE__ . '\\render_api_key_field',
		PAGE_SLUG,
		'connection',
		array( 'label_for' => option_name( 'api_key' ) )
	);

	\add_settings_field(
		option_name( 'publisher' ),
		\__( 'Julkaisijaorganisaatio', 'helsinki-linked-events' ),
		__NAMESPACE__ . '\\render_publisher_field',
		PAGE_SLUG,
		'connection',
		array( 'label_for' => option_name( 'publisher' ) )
	);

	\add_settings_section(
		'content',
		\__( 'Vietävä sisältö', 'helsinki-linked-events' ),
		__NAMESPACE__ . '\\render_content_description',
		PAGE_SLUG
	);

	\add_settings_field(
		option_name( 'post_types' ),
		\__( 'Sisältötyypit', 'helsinki-linked-events' ),
		__NAMESPACE__ . '\\render_post_types_field',
		PAGE_SLUG,
		'content'
	);

	\add_settings_field(
		option_name( 'export_by_default' ),
		\__( 'Päivitä Linked Eventsiin', 'helsinki-linked-events' ),
		__NAMESPACE__ . '\\render_export_by_default_field',
		PAGE_SLUG,
		'content',
		array( 'label_for' => option_name( 'export_by_default' ) )
	);

	\add_settings_field(
		option_name( 'default_keyword' ),
		\__( 'Oletusavainsana', 'helsinki-linked-events' ),
		__NAMESPACE__ . '\\render_default_keyword_field',
		PAGE_SLUG,
		'content',
		array( 'label_for' => option_name( 'default_keyword' ) )
	);

	\add_settings_field(
		option_name( 'end_time_fallback' ),
		\__( 'Päättymisaika puuttuessa', 'helsinki-linked-events' ),
		__NAMESPACE__ . '\\render_end_time_fallback_field',
		PAGE_SLUG,
		'content'
	);

	\add_settings_section(
		'images',
		\__( 'Kuvat', 'helsinki-linked-events' ),
		__NAMESPACE__ . '\\render_images_description',
		PAGE_SLUG
	);

	\add_settings_field(
		option_name( 'default_photographer' ),
		\__( 'Kuvaajan nimi tai kuvan lähde', 'helsinki-linked-events' ),
		__NAMESPACE__ . '\\render_default_photographer_field',
		PAGE_SLUG,
		'images',
		array( 'label_for' => option_name( 'default_photographer' ) )
	);

	\add_settings_field(
		option_name( 'default_alt_text' ),
		\__( 'Kuvan vaihtoehtoinen teksti', 'helsinki-linked-events' ),
		__NAMESPACE__ . '\\render_default_alt_text_field',
		PAGE_SLUG,
		'images',
		array( 'label_for' => option_name( 'default_alt_text' ) )
	);
}

function render_images_description(): void {
	echo '<p>' . \esc_html__(
		'Tapahtuman tai näyttelyn artikkelikuva viedään Linked Eventsiin. Näitä tietoja käytetään, jos kuvalta puuttuu kyseinen tieto mediakirjastossa.',
		'helsinki-linked-events'
	) . '</p>';
}

function render_default_photographer_field(): void {
	printf(
		'<input type="text" class="regular-text" id="%1$s" name="%1$s" value="%2$s" maxlength="255">',
		\esc_attr( option_name( 'default_photographer' ) ),
		\esc_attr( Options::default_photographer() )
	);

	echo '<p class="description">' . \esc_html__(
		'Käytetään, jos kuvalle ei ole mediakirjastossa annettu kuvaajaa, esim. Helsingin kaupunginmuseo.',
		'helsinki-linked-events'
	) . '</p>';
}

function render_default_alt_text_field(): void {
	printf(
		'<input type="text" class="regular-text" id="%1$s" name="%1$s" value="%2$s" maxlength="320">',
		\esc_attr( option_name( 'default_alt_text' ) ),
		\esc_attr( Options::default_alt_text() )
	);

	echo '<p class="description">' . \esc_html__(
		'Käytetään, jos kuvalle ei ole mediakirjastossa annettu vaihtoehtoista tekstiä.',
		'helsinki-linked-events'
	) . '</p>';
}

function render_connection_description(): void {
	echo '<p>' . \esc_html__(
		'Vienti käyttää Linked Eventsin API-avainta. Avain määrää, minkä organisaation nimissä tapahtumat julkaistaan.',
		'helsinki-linked-events'
	) . '</p>';
}

function render_content_description(): void {
	echo '<p>' . \esc_html__(
		'Valittujen sisältötyyppien julkaistut postaukset, joissa on valittu "Päivitä Linked Eventsiin", viedään Linked Eventsiin, kun ne julkaistaan tai niitä muokataan. Luonnokset jätetään pois.',
		'helsinki-linked-events'
	) . '</p>';
}

function render_api_url_field(): void {
	printf(
		'<input type="url" class="regular-text code" id="%1$s" name="%1$s" value="%2$s" placeholder="%3$s">',
		\esc_attr( option_name( 'api_url' ) ),
		\esc_attr( Options::api_url() ),
		\esc_attr( Options::DEFAULT_API_URL )
	);

	echo '<p class="description">' . \esc_html__(
		'Rajapinnan juuri ilman loppukauttaviivaa, esim. https://api.hel.fi/linkedevents/v1. Vain https-osoitteet hel.fi- ja hel.ninja-verkkotunnuksissa kelpaavat.',
		'helsinki-linked-events'
	) . '</p>';
}

function render_api_key_field(): void {
	if ( Options::api_key_is_constant() ) {
		echo '<p><code>' . \esc_html( Options::API_KEY_CONSTANT ) . '</code> ' . \esc_html__(
			'on määritelty wp-config.php:ssä, joten avainta ei voi muokata täältä.',
			'helsinki-linked-events'
		) . '</p>';
		return;
	}

	printf(
		'<input type="password" class="regular-text" id="%1$s" name="%1$s" value="" autocomplete="off">',
		\esc_attr( option_name( 'api_key' ) )
	);

	$description = Options::api_key()
		? \esc_html__( 'Avain on tallennettu. Jätä kenttä tyhjäksi säilyttääksesi sen, tai kirjoita uusi avain sen tilalle.', 'helsinki-linked-events' )
		: sprintf(
			/* translators: %s: name of the PHP constant, wrapped in a code element. */
			\esc_html__( 'Avainta ei ole tallennettu. Sen voi vaihtoehtoisesti määritellä wp-config.php:ssä vakiona %s.', 'helsinki-linked-events' ),
			'<code>' . \esc_html( Options::API_KEY_CONSTANT ) . '</code>'
		);

	echo '<p class="description">' . \wp_kses_post( $description ) . '</p>';
}

function render_publisher_field(): void {
	printf(
		'<input type="text" class="regular-text code" id="%1$s" name="%1$s" value="%2$s" placeholder="ahjo:46501">',
		\esc_attr( option_name( 'publisher' ) ),
		\esc_attr( Options::publisher() )
	);

	echo '<p class="description">' . \esc_html__(
		'Valinnainen. Jos tyhjä, julkaisija päätellään API-avaimesta. Tarpeen vain, jos avaimella on oikeus useaan organisaatioon.',
		'helsinki-linked-events'
	) . '</p>';
}

function render_post_types_field(): void {
	$selected   = Options::post_types();
	$name       = option_name( 'post_types' );
	$post_types = exportable_post_types();

	if ( ! $post_types ) {
		echo '<p>' . \esc_html__( 'Sivustolla ei ole tuettuja sisältötyyppejä (event, exhibit).', 'helsinki-linked-events' ) . '</p>';
		return;
	}

	echo '<fieldset><legend class="screen-reader-text">' . \esc_html__( 'Sisältötyypit', 'helsinki-linked-events' ) . '</legend>';

	foreach ( $post_types as $post_type ) {
		$id = $name . '_' . $post_type->name;

		printf(
			'<div style="margin-bottom:.25em;"><input type="checkbox" id="%1$s" name="%2$s[]" value="%3$s" aria-labelledby="%1$s_label"%4$s> <span id="%1$s_label">%5$s <code>%3$s</code></span></div>',
			\esc_attr( $id ),
			\esc_attr( $name ),
			\esc_attr( $post_type->name ),
			\checked( in_array( $post_type->name, $selected, true ), true, false ),
			\esc_html( $post_type->labels->singular_name ?: $post_type->name )
		);
	}

	echo '</fieldset>';
}

function render_export_by_default_field(): void {
	printf(
		'<label><input type="checkbox" id="%1$s" name="%1$s" value="1"%2$s> %3$s</label>',
		\esc_attr( option_name( 'export_by_default' ) ),
		\checked( Options::export_by_default(), true, false ),
		\esc_html__( 'Päällä oletuksena', 'helsinki-linked-events' )
	);

	echo '<p class="description">' . \esc_html__(
		'Koskee kaikkia nykyisiä ja tulevia postauksia, joiden "Päivitä Linked Eventsiin" -valintaa ei ole muutettu niiden omassa muokkausnäkymässä. Postauksessa tehty valinta säilyy. Jo julkaistut postaukset viedään, kun niitä seuraavan kerran muokataan, tai heti "Vie kaikki tapahtumat" -painikkeella.',
		'helsinki-linked-events'
	) . '</p>';
}

function render_default_keyword_field(): void {
	printf(
		'<input type="text" class="regular-text code" id="%1$s" name="%1$s" value="%2$s" placeholder="yso:p5121">',
		\esc_attr( option_name( 'default_keyword' ) ),
		\esc_attr( Options::default_keyword() )
	);

	echo '<p class="description">' . \wp_kses_post(
		sprintf(
			/* translators: 1: example keyword id, 2: link to the LinkedEvents keyword endpoint. */
			\__( 'Valinnainen. Linked Events ei julkaise tapahtumaa ilman avainsanaa. Tätä avainsanaa käytetään, jos yhdelläkään tapahtuman tai näyttelyn termillä ei ole Linked Events -avainsanan tunnistetta, esim. %1$s (näyttelyt). Tunnisteet löytyvät osoitteesta %2$s.', 'helsinki-linked-events' ),
			'<code>yso:p5121</code>',
			'<a href="https://api.hel.fi/linkedevents/v1/keyword/" target="_blank" rel="noreferrer noopener">api.hel.fi/linkedevents/v1/keyword/</a>'
		)
	) . '</p>';
}

function render_end_time_fallback_field(): void {
	$fallback = Options::end_time_fallback();
	$name     = option_name( 'end_time_fallback' );
	$fixed    = \DateTimeImmutable::createFromFormat( Options::END_TIME_FORMAT, $fallback['fixed'] );

	echo '<fieldset><legend class="screen-reader-text">' . \esc_html__( 'Päättymisaika puuttuessa', 'helsinki-linked-events' ) . '</legend>';

	printf(
		'<label style="display:block;margin-bottom:.5em;"><input type="radio" name="%1$s[mode]" value="%2$s"%3$s> %4$s</label>',
		\esc_attr( $name ),
		\esc_attr( Options::END_TIME_ONE_YEAR ),
		\checked( $fallback['mode'], Options::END_TIME_ONE_YEAR, false ),
		\esc_html__( 'Tapahtuma ilman päättymisaikaa asetetaan päättymään vuoden kuluttua alkamisajasta', 'helsinki-linked-events' )
	);

	printf(
		'<label><input type="radio" name="%1$s[mode]" value="%2$s"%3$s> %4$s</label> <input type="datetime-local" name="%1$s[fixed]" value="%5$s" aria-label="%6$s">',
		\esc_attr( $name ),
		\esc_attr( Options::END_TIME_FIXED ),
		\checked( $fallback['mode'], Options::END_TIME_FIXED, false ),
		\esc_html__( 'Kiinteä päättymisaika:', 'helsinki-linked-events' ),
		\esc_attr( $fixed ? $fixed->format( 'Y-m-d\TH:i' ) : '' ),
		\esc_attr__( 'Kiinteä päättymisaika', 'helsinki-linked-events' )
	);

	echo '</fieldset>';

	echo '<p class="description">' . \esc_html__(
		'Koskee tapahtumia ja näyttelyitä, joilla ei ole päättymispäivää, kuten pysyviä näyttelyitä. Aika lisätään vain Linked Eventsiin vietäviin tietoihin, eikä itse sisältöä muuteta. Näyttelyille viedään vain päivämäärä. Linked Events ei hyväksy menneisyydessä olevaa päättymisaikaa.',
		'helsinki-linked-events'
	) . '</p>';
}

/**
  * The supported post types that are registered.
  *
  * @return \WP_Post_Type[]
  */
function exportable_post_types(): array {
	return array_filter( array_map( 'get_post_type_object', Options::SUPPORTED_POST_TYPES ) );
}

/**
  * Accepts only an https address under the allowed domains, since the API key is sent
  * there. Anything else keeps the address stored before.
  */
function sanitize_api_url( $value ): string {
	$value = \untrailingslashit( trim( (string) $value ) );
	if ( '' === $value ) {
		return Options::DEFAULT_API_URL;
	}

	$value = \esc_url_raw( $value );
	if ( Options::is_allowed_api_url( $value ) ) {
		return $value;
	}

	\add_settings_error(
		option_name( 'api_url' ),
		'api_url_not_allowed',
		\__( 'API-osoitteen on oltava https-osoite hel.fi- tai hel.ninja-verkkotunnuksessa. Aiempi osoite säilytettiin.', 'helsinki-linked-events' )
	);

	return Options::api_url() ?: Options::DEFAULT_API_URL;
}

/**
  * Keeps the stored key when the field is submitted empty. The field never shows the key,
  * so saving any other setting would otherwise clear it.
  */
function sanitize_api_key( $value ): string {
	$stored = (string) \get_option( option_name( 'api_key' ), '' );

	if ( Options::api_key_is_constant() ) {
		return $stored;
	}

	$value = trim( (string) $value );

	return '' === $value ? $stored : \sanitize_text_field( $value );
}

function sanitize_post_types( $value ): array {
	if ( ! is_array( $value ) ) {
		return array();
	}

	return array_values( array_intersect( array_map( 'sanitize_key', $value ), Options::SUPPORTED_POST_TYPES ) );
}

/**
  * Keeps the end time choice consistent: the fixed mode needs a valid time, and falls back
  * to a year after the start without one.
  *
  * WordPress sanitizes a new option twice, the second time with this function's own
  * output, so the stored format is accepted alongside the form's.
  */
function sanitize_end_time_fallback( $value ): array {
	$value = is_array( $value ) ? $value : array();
	$raw   = trim( (string) ( $value['fixed'] ?? '' ) );
	$fixed = '';

	foreach ( array( 'Y-m-d\TH:i', 'Y-m-d\TH:i:s', Options::END_TIME_FORMAT ) as $format ) {
		$date = \DateTimeImmutable::createFromFormat( $format, $raw );
		if ( $date && $date->format( $format ) === $raw ) {
			$fixed = $date->format( Options::END_TIME_FORMAT );
			break;
		}
	}

	$mode = Options::END_TIME_FIXED === ( $value['mode'] ?? '' ) ? Options::END_TIME_FIXED : Options::END_TIME_ONE_YEAR;

	if ( Options::END_TIME_FIXED === $mode && '' === $fixed ) {
		\add_settings_error(
			option_name( 'end_time_fallback' ),
			'missing_fixed_end_time',
			\__( 'Kiinteä päättymisaika puuttui tai oli virheellinen, joten päättymisajaksi asetetaan vuosi alkamisajasta.', 'helsinki-linked-events' )
		);
		$mode = Options::END_TIME_ONE_YEAR;
	}

	return array(
		'mode'  => $mode,
		'fixed' => $fixed,
	);
}

/**
  * Records what an action did and returns to the settings page. The message goes into a
  * per-user transient rather than the URL, so that it cannot be forged by editing the address.
  */
function redirect_with_notice( bool $ok, string $message ): void {
	\set_transient(
		notice_key(),
		array(
			'ok'      => $ok,
			'message' => $message,
		),
		NOTICE_TTL
	);

	\wp_safe_redirect( \admin_url( 'options-general.php?page=' . PAGE_SLUG ) );
	exit;
}

function notice_key(): string {
	return 'helsinki_linked_events_webhook_notice_' . \get_current_user_id();
}

/**
  * Reads and clears the pending action result.
  */
function take_notice(): array {
	$notice = \get_transient( notice_key() );

	if ( ! is_array( $notice ) || ! isset( $notice['message'] ) ) {
		return array();
	}

	\delete_transient( notice_key() );

	return array(
		'ok'      => ! empty( $notice['ok'] ),
		'message' => (string) $notice['message'],
	);
}

function require_permission( string $action ): void {
	\check_admin_referer( $action );

	if ( ! \current_user_can( 'manage_options' ) ) {
		\wp_die( \esc_html__( 'Ei käyttöoikeutta.', 'helsinki-linked-events' ) );
	}
}

/**
  * Checks that the address answers and the key is accepted. Whether the key may publish as
  * the organization only shows when an event is created.
  */
function handle_test(): void {
	require_permission( 'helsinki_linked_events_webhook_test' );

	if ( Events::ping() ) {
		redirect_with_notice( true, \__( 'Yhteys toimii ja API-avain kelpaa.', 'helsinki-linked-events' ) );
	}

	if ( in_array( Events::last_status(), array( 401, 403 ), true ) ) {
		redirect_with_notice(
			false,
			sprintf(
				/* translators: %s: error message from the API. */
				\__( 'Rajapinta hylkäsi API-avaimen: %s', 'helsinki-linked-events' ),
				Events::last_error()
			)
		);
	}

	redirect_with_notice(
		false,
		sprintf(
			/* translators: %s: error message from the API or the HTTP client. */
			\__( 'Yhteys epäonnistui: %s', 'helsinki-linked-events' ),
			Events::last_error()
		)
	);
}

function handle_export_all(): void {
	require_permission( 'helsinki_linked_events_webhook_export_all' );

	$message = sprintf(
		/* translators: %d: number of events queued. */
		\__( 'Vie kaikki: %d tapahtumaa asetettiin vientijonoon.', 'helsinki-linked-events' ),
		ExportQueue::enqueue_all()
	);

	SyncLogger::log( 'info', $message );

	redirect_with_notice( true, $message );
}

function handle_clear_log(): void {
	require_permission( 'helsinki_linked_events_webhook_clear_log' );

	SyncLogger::clear();

	redirect_with_notice( true, \__( 'Vientiloki tyhjennetty.', 'helsinki-linked-events' ) );
}
