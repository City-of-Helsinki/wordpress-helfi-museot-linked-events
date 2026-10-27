<?php

namespace CityOfHelsinki\WordPress\LinkedEventsWebhook\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CityOfHelsinki\WordPress\LinkedEventsWebhook\Service\ExportQueue;
use CityOfHelsinki\WordPress\LinkedEventsWebhook\Service\SyncLogger;
use CityOfHelsinki\WordPress\LinkedEventsWebhook\Service\SyncState;

$notice  = take_notice();
$state   = SyncState::get();
$pending = ExportQueue::pending_count();
$entries = SyncLogger::get_entries();

?>
<div class="wrap">

	<h1><?php \esc_html_e( 'Linked Events -asetukset', 'helsinki-linked-events' ); ?></h1>

	<p>
		<?php \esc_html_e( 'Julkaistut tapahtumat, joissa on valittu "Päivitä Linked Eventsiin", viedään Linked Events -rajapintaan, kun ne julkaistaan tai niitä muokataan. Tietoja ei tuoda rajapinnasta sivustolle.', 'helsinki-linked-events' ); ?>
	</p>

	<?php if ( $notice ) : ?>
		<div class="notice notice-<?php echo $notice['ok'] ? 'success' : 'error'; ?>">
			<p><?php echo \esc_html( $notice['message'] ); ?></p>
		</div>
	<?php endif; ?>

	<form action="<?php echo \esc_url( \admin_url( 'options.php' ) ); ?>" method="post">
		<?php
		\settings_fields( OPTION_GROUP );
		\do_settings_sections( PAGE_SLUG );
		\submit_button();
		?>
	</form>

	<hr>

	<h2><?php \esc_html_e( 'Työkalut', 'helsinki-linked-events' ); ?></h2>

	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php \esc_html_e( 'Yhteystesti', 'helsinki-linked-events' ); ?></th>
			<td>
				<form action="<?php echo \esc_url( \admin_url( 'admin-post.php' ) ); ?>" method="post">
					<?php \wp_nonce_field( 'helsinki_linked_events_webhook_test' ); ?>
					<input type="hidden" name="action" value="helsinki_linked_events_webhook_test">
					<?php \submit_button( \__( 'Testaa yhteys', 'helsinki-linked-events' ), 'secondary', '', false ); ?>
				</form>
				<p class="description">
					<?php \esc_html_e( 'Tarkistaa, että API-osoite vastaa ja avain kelpaa. Ei varmista oikeutta julkaista valitun organisaation nimissä — se selviää vasta ensimmäisestä viennistä.', 'helsinki-linked-events' ); ?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php \esc_html_e( 'Vie kaikki', 'helsinki-linked-events' ); ?></th>
			<td>
				<form action="<?php echo \esc_url( \admin_url( 'admin-post.php' ) ); ?>" method="post">
					<?php \wp_nonce_field( 'helsinki_linked_events_webhook_export_all' ); ?>
					<input type="hidden" name="action" value="helsinki_linked_events_webhook_export_all">
					<?php \submit_button( \__( 'Vie kaikki tapahtumat', 'helsinki-linked-events' ), 'secondary', '', false ); ?>
				</form>
				<p class="description">
					<?php \esc_html_e( 'Asettaa vientijonoon kaikki valittujen sisältötyyppien julkaistut tapahtumat, joissa on valittu "Päivitä Linked Eventsiin" ja jotka eivät ole päättyneet. Tarpeen alkulataukseen, asetusten muuttamisen jälkeen ja kun vienti on ollut poissa käytöstä.', 'helsinki-linked-events' ); ?>
				</p>
			</td>
		</tr>
	</table>

	<?php if ( $state ) : ?>
		<h3><?php \esc_html_e( 'Viimeisin massavienti', 'helsinki-linked-events' ); ?></h3>
		<p>
			<?php
			printf(
				/* translators: 1: start time, 2: processed count, 3: total count. */
				\esc_html__( 'Aloitettu %1$s, käsitelty %2$d/%3$d.', 'helsinki-linked-events' ),
				\esc_html( $state['started'] ),
				(int) $state['processed'],
				(int) $state['total']
			);
			?>
			<?php if ( $pending > 0 ) : ?>
				<br>
				<?php
				printf(
					/* translators: %d: number of events still queued. */
					\esc_html__( 'Jonossa on vielä %d tapahtumaa. Vienti jatkuu seuraavassa ajastetussa ajossa.', 'helsinki-linked-events' ),
					$pending
				);
				?>
			<?php elseif ( $state['finished'] ) : ?>
				<br>
				<?php
				printf(
					/* translators: %s: finish time. */
					\esc_html__( 'Valmistui %s.', 'helsinki-linked-events' ),
					\esc_html( $state['finished'] )
				);
				?>
			<?php endif; ?>
		</p>
	<?php elseif ( $pending > 0 ) : ?>
		<p>
			<?php
			printf(
				/* translators: %d: number of events queued. */
				\esc_html__( 'Vientijonossa on %d tapahtumaa.', 'helsinki-linked-events' ),
				$pending
			);
			?>
		</p>
	<?php endif; ?>

	<hr>

	<h2><?php \esc_html_e( 'Vientiloki', 'helsinki-linked-events' ); ?></h2>

	<?php if ( $entries ) : ?>

		<form action="<?php echo \esc_url( \admin_url( 'admin-post.php' ) ); ?>" method="post" style="margin-bottom:1em;">
			<?php \wp_nonce_field( 'helsinki_linked_events_webhook_clear_log' ); ?>
			<input type="hidden" name="action" value="helsinki_linked_events_webhook_clear_log">
			<?php \submit_button( \__( 'Tyhjennä loki', 'helsinki-linked-events' ), 'secondary small', '', false ); ?>
		</form>

		<table class="widefat striped">
			<thead>
				<tr>
					<th style="width:160px;"><?php \esc_html_e( 'Aika', 'helsinki-linked-events' ); ?></th>
					<th style="width:80px;"><?php \esc_html_e( 'Tila', 'helsinki-linked-events' ); ?></th>
					<th><?php \esc_html_e( 'Viesti', 'helsinki-linked-events' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php
			$levels = array(
				'success' => \__( 'OK', 'helsinki-linked-events' ),
				'error'   => \__( 'Virhe', 'helsinki-linked-events' ),
				'info'    => \__( 'Info', 'helsinki-linked-events' ),
			);

			foreach ( $entries as $entry ) :
				$level = (string) ( $entry['level'] ?? 'info' );
				?>
				<tr>
					<td><?php echo \esc_html( (string) ( $entry['time'] ?? '' ) ); ?></td>
					<td><?php echo \esc_html( $levels[ $level ] ?? $level ); ?></td>
					<td><?php echo \esc_html( (string) ( $entry['message'] ?? '' ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

	<?php else : ?>
		<p><?php \esc_html_e( 'Ei lokimerkintöjä.', 'helsinki-linked-events' ); ?></p>
	<?php endif; ?>

</div>
