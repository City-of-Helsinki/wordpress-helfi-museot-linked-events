<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\Metabox;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CityOfHelsinki\WordPress\LinkedEventsWebhook\Service\EventExporter;
use CityOfHelsinki\WordPress\LinkedEventsWebhook\Service\EventMapper;
use CityOfHelsinki\WordPress\LinkedEventsWebhook\Service\ExportQueue;
use CityOfHelsinki\WordPress\LinkedEventsWebhook\Settings\Options;

use function CityOfHelsinki\WordPress\LinkedEventsWebhook\meta_key;
use function CityOfHelsinki\WordPress\LinkedEventsWebhook\Integrations\Polylang\canonical_post_id;
use function CityOfHelsinki\WordPress\LinkedEventsWebhook\Integrations\Polylang\language_of;
use function CityOfHelsinki\WordPress\LinkedEventsWebhook\Integrations\Polylang\translation_group;

/**
  * The "Update to LinkedEvents" switch and the post's export status. The export runs from
  * cron after the save, so this is where an editor sees whether it went through, and why not.
  */

const FIELD_NAME     = 'helsinki_linked_events_enabled';
const CAPACITY_FIELD = 'helsinki_linked_events_attendee_capacity';
const NONCE_NAME     = 'helsinki_linked_events_webhook_metabox_nonce';

\add_action( 'helsinki_linked_events_webhook_init', __NAMESPACE__ . '\\setup_metabox' );
function setup_metabox(): void {
	\add_action( 'add_meta_boxes', __NAMESPACE__ . '\\register_metabox' );
	\add_action( 'save_post', __NAMESPACE__ . '\\save_metabox', 10, 2 );
}

function register_metabox(): void {
	foreach ( Options::post_types() as $post_type ) {
		\add_meta_box(
			'helsinki_linked_events_export',
			\__( 'Linked Events -vienti', 'helsinki-linked-events' ),
			__NAMESPACE__ . '\\render_metabox',
			$post_type,
			'side',
			'default'
		);
	}
}

/**
  * The event's page on tapahtumat.hel.fi, in the language of the post being edited.
  */
function events_site_url( \WP_Post $post, string $event_id ): string {
	$language = EventMapper::language_code( language_of( $post->ID ) ) ?: 'fi';

	return sprintf( 'https://tapahtumat.hel.fi/%s/events/%s', $language, $event_id );
}

function render_metabox( \WP_Post $post ): void {
	// A translation group shares one event, whose bookkeeping lives on the canonical post.
	$canonical_id = canonical_post_id( $post->ID );

	$event_id = (string) \get_post_meta( $canonical_id, meta_key( 'id' ), true );
	$exported = (string) \get_post_meta( $canonical_id, meta_key( 'exported' ), true );
	$error    = (string) \get_post_meta( $canonical_id, meta_key( 'error' ), true );
	$enabled  = EventExporter::is_enabled( $post->ID );
	$group    = translation_group( $canonical_id );
	$ended    = ( $enabled && $group ) ? EventMapper::ended( EventMapper::source_post( $group, \get_post( $canonical_id ) ?: $post ) ) : '';

	\wp_nonce_field( NONCE_NAME, NONCE_NAME );

	printf(
		'<p><label><input type="checkbox" name="%1$s" value="1"%2$s> %3$s</label><br><span class="description">%4$s</span></p>',
		\esc_attr( FIELD_NAME ),
		\checked( $enabled, true, false ),
		\esc_html__( 'Päivitä Linked Eventsiin', 'helsinki-linked-events' ),
		\esc_html__( 'Koskee kaikkia kieliversioita.', 'helsinki-linked-events' )
	);

	$capacity = EventMapper::attendee_capacity( $post->ID );

	printf(
		'<p><label for="%1$s">%2$s</label><br><input type="number" id="%1$s" name="%1$s" value="%3$d" min="0" max="%4$d" step="1" required class="small-text"><br><span class="description">%5$s</span></p>',
		\esc_attr( CAPACITY_FIELD ),
		\esc_html__( 'Enimmäisosallistujamäärä:', 'helsinki-linked-events' ),
		$capacity,
		EventMapper::ATTENDEE_CAPACITY_MAX,
		\esc_html__( 'Koskee kaikkia kieliversioita.', 'helsinki-linked-events' )
	);

	if ( ! $enabled && $event_id ) {
		printf(
			'<p class="description">%s</p>',
			\esc_html__( 'Muutoksia ei viedä. Jo viety tapahtuma säilyy Linked Eventsissä ennallaan.', 'helsinki-linked-events' )
		);
	}

	if ( $ended ) {
		printf(
			'<div class="notice notice-warning notice-alt inline"><p>%s</p></div>',
			\esc_html( $ended )
		);
	}

	echo '<p>';
	if ( $event_id ) {
		printf(
			'<strong>%s</strong><br><code>%s</code><br>',
			\esc_html__( 'Linked Events -tunniste:', 'helsinki-linked-events' ),
			\esc_html( $event_id )
		);
		printf(
			'<a href="%s" target="_blank" rel="noreferrer noopener">%s</a>',
			\esc_url( events_site_url( $post, $event_id ) ),
			\esc_html__( 'Avaa tapahtumat.hel.fi:ssä', 'helsinki-linked-events' )
		);
	} else {
		\esc_html_e( 'Tapahtumaa ei ole vielä viety.', 'helsinki-linked-events' );
	}
	echo '</p>';

	if ( $exported ) {
		printf(
			'<p>%s<br>%s</p>',
			\esc_html__( 'Viimeksi viety:', 'helsinki-linked-events' ),
			\esc_html( $exported )
		);
	}

	if ( $enabled && ! $ended && ExportQueue::is_pending( $post->ID ) ) {
		printf(
			'<p><em>%s</em></p>',
			\esc_html__( 'Odottaa vientiä. Vienti tapahtuu seuraavassa ajastetussa ajossa.', 'helsinki-linked-events' )
		);
	}

	if ( $error ) {
		printf(
			'<div class="notice notice-error notice-alt inline"><p><strong>%s</strong><br>%s</p></div>',
			\esc_html__( 'Viimeisin vienti epäonnistui', 'helsinki-linked-events' ),
			\esc_html( $error )
		);
	}

	if ( $enabled && 'publish' !== $post->post_status ) {
		printf(
			'<p class="description">%s</p>',
			\esc_html__( 'Luonnoksia ei viedä. Tapahtuma viedään, kun se julkaistaan.', 'helsinki-linked-events' )
		);
	}
}

/**
  * Saves the "Update to LinkedEvents" switch and the attendee capacity. Only acts on a
  * request that rendered the metabox, so quick edit, the REST API and code saving the post
  * leave them alone. Queuing follows in wp_after_insert_post, once the post is fully saved.
  */
function save_metabox( int $post_id, \WP_Post $post ): void {
	if ( empty( $_POST[ NONCE_NAME ] ) || ! \wp_verify_nonce( \sanitize_key( \wp_unslash( $_POST[ NONCE_NAME ] ) ), NONCE_NAME ) ) {
		return;
	}

	if ( \wp_is_post_revision( $post_id ) || \wp_is_post_autosave( $post_id ) ) {
		return;
	}

	if ( ! Options::exports_post_type( $post->post_type ) || ! \current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	// Stored only when the editor changed it, so that an untouched post keeps following the
	// default in the settings.
	$enabled = ! empty( $_POST[ FIELD_NAME ] );
	if ( EventExporter::is_enabled( $post_id ) !== $enabled ) {
		EventExporter::set_enabled( $post_id, $enabled );
	}

	// The field is required, so an empty or invalid value, such as a negative one, keeps the
	// stored capacity.
	if ( isset( $_POST[ CAPACITY_FIELD ] ) ) {
		$capacity = sanitize_capacity( \wp_unslash( $_POST[ CAPACITY_FIELD ] ) );
		if ( false !== $capacity && EventMapper::attendee_capacity( $post_id ) !== $capacity ) {
			EventMapper::set_attendee_capacity( $post_id, $capacity );
		}
	}
}

/**
  * The capacity field as a whole number from zero up, or false when it is empty or anything
  * else.
  *
  * @param mixed $value
  */
function sanitize_capacity( $value ): int|false {
	return filter_var(
		trim( (string) $value ),
		FILTER_VALIDATE_INT,
		array(
			'options' => array(
				'min_range' => 0,
				'max_range' => EventMapper::ATTENDEE_CAPACITY_MAX,
			),
		)
	);
}
