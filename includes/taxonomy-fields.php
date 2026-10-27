<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\TaxonomyFields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CityOfHelsinki\WordPress\LinkedEventsWebhook\Service\EventMapper;

/**
  * A term field for the term's LinkedEvents keyword id, such as 'yso:p11185'.
  *
  * LinkedEvents accepts keywords only from its own vocabulary, and the site's terms are
  * editorial, so each term is mapped by hand. A term left blank contributes no keyword.
  *
  * @see https://api.hel.fi/linkedevents/v1/keyword/
  */

const FIELD_NAME = 'helsinki_linked_events_keyword_id';
const NONCE_NAME = 'helsinki_linked_events_webhook_term_nonce';

\add_action( 'helsinki_linked_events_webhook_init', __NAMESPACE__ . '\\setup' );
function setup(): void {
	// On init, once the theme is loaded, so that a theme can filter the taxonomies.
	\add_action( 'init', __NAMESPACE__ . '\\register_fields' );
}

function register_fields(): void {
	// Hook names are plain strings, so this works before the taxonomies are registered.
	foreach ( taxonomies() as $taxonomy ) {
		\add_action( $taxonomy . '_add_form_fields', __NAMESPACE__ . '\\render_add_field' );
		\add_action( $taxonomy . '_edit_form_fields', __NAMESPACE__ . '\\render_edit_field', 10, 2 );
		\add_action( 'created_' . $taxonomy, __NAMESPACE__ . '\\save' );
		\add_action( 'edited_' . $taxonomy, __NAMESPACE__ . '\\save' );
	}
}

/**
  * Taxonomies whose terms get the keyword id field.
  *
  * @return string[]
  */
function taxonomies(): array {
	return (array) \apply_filters(
		'helsinki_linked_events_webhook_keyword_taxonomies',
		array( 'event_type', 'event_keyword', 'event_audience' )
	);
}

function render_add_field(): void {
	\wp_nonce_field( NONCE_NAME, NONCE_NAME );
	?>
	<div class="form-field">
		<label for="<?php echo \esc_attr( FIELD_NAME ); ?>">
			<?php \esc_html_e( 'Linked Events -avainsanan tunniste', 'helsinki-linked-events' ); ?>
		</label>
		<input type="text" id="<?php echo \esc_attr( FIELD_NAME ); ?>" name="<?php echo \esc_attr( FIELD_NAME ); ?>" value="">
		<p><?php echo \wp_kses_post( field_description() ); ?></p>
	</div>
	<?php
}

function render_edit_field( \WP_Term $term ): void {
	$value = (string) \get_term_meta( $term->term_id, EventMapper::KEYWORD_TERM_META, true );

	\wp_nonce_field( NONCE_NAME, NONCE_NAME );
	?>
	<tr class="form-field">
		<th scope="row">
			<label for="<?php echo \esc_attr( FIELD_NAME ); ?>">
				<?php \esc_html_e( 'Linked Events -avainsanan tunniste', 'helsinki-linked-events' ); ?>
			</label>
		</th>
		<td>
			<input type="text" id="<?php echo \esc_attr( FIELD_NAME ); ?>" name="<?php echo \esc_attr( FIELD_NAME ); ?>" value="<?php echo \esc_attr( $value ); ?>" class="regular-text code">
			<p class="description"><?php echo \wp_kses_post( field_description() ); ?></p>
		</td>
	</tr>
	<?php
}

function field_description(): string {
	return sprintf(
		/* translators: 1: example keyword id, 2: url of the LinkedEvents keyword endpoint. */
		\__( 'Esim. %1$s. Ilman tunnistetta termi ei siirry Linked Eventsiin. Tunnisteet löytyvät osoitteesta %2$s.', 'helsinki-linked-events' ),
		'<code>yso:p11185</code>',
		'<a href="https://api.hel.fi/linkedevents/v1/keyword/" target="_blank" rel="noreferrer noopener">api.hel.fi/linkedevents/v1/keyword/</a>'
	);
}

function save( int $term_id ): void {
	if ( empty( $_POST[ NONCE_NAME ] ) ) {
		return;
	}

	if ( ! \wp_verify_nonce( \sanitize_key( \wp_unslash( $_POST[ NONCE_NAME ] ) ), NONCE_NAME ) ) {
		return;
	}

	if ( ! can_edit( $term_id ) ) {
		return;
	}

	if ( ! isset( $_POST[ FIELD_NAME ] ) ) {
		return;
	}

	$value = sanitize_keyword_id( \wp_unslash( $_POST[ FIELD_NAME ] ) );

	if ( '' === $value ) {
		\delete_term_meta( $term_id, EventMapper::KEYWORD_TERM_META );
		return;
	}

	\update_term_meta( $term_id, EventMapper::KEYWORD_TERM_META, $value );
}

function can_edit( int $term_id ): bool {
	$term = \get_term( $term_id );
	if ( ! $term instanceof \WP_Term ) {
		return false;
	}

	$taxonomy = \get_taxonomy( $term->taxonomy );

	return $taxonomy && \current_user_can( $taxonomy->cap->edit_terms );
}

/**
  * LinkedEvents ids are 'vocabulary:code', as in 'yso:p11185'.
  */
function sanitize_keyword_id( $value ): string {
	return trim( (string) preg_replace( '/[^A-Za-z0-9_:.\-]/', '', (string) $value ) );
}
