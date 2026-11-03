<?php
/**
 * Schermata "Supporto" — collegamento al modulo di supporto esterno di Logicoo.dev.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin\Pages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Logging\ErrorLog;
use LogicooForm\Support\Capabilities;

/**
 * Pagina statica (nessun form, nessuna scrittura): un solo pulsante verso il
 * modulo di supporto ospitato su logicoo.dev, aperto in una nuova scheda.
 * Nessuna chiamata remota effettuata da PHP — il link è solo un'ancora HTML,
 * la richiesta parte dal browser dell'utente solo al click.
 */
final class SupportPage {

	/**
	 * Slug della sotto-pagina di menu — unica fonte di verità, letta anche
	 * da `Admin\MenuManager`.
	 *
	 * @var string
	 */
	public const MENU_SLUG = 'logicoo-form-support';

	/**
	 * URL del modulo di supporto esterno.
	 *
	 * @var string
	 */
	private const SUPPORT_URL = 'https://logicoo.dev/wordpress-solutions/logicoo-form-support/';

	/**
	 * URL della pagina FAQ esterna.
	 *
	 * @var string
	 */
	private const FAQ_URL = 'https://logicoo.dev/wordpress-solutions/logicoo-form-faq/';

	/**
	 * URL della pagina Logicoo Form sul sito Logicoo.dev.
	 *
	 * @var string
	 */
	private const LOGICOO_FORM_URL = 'https://logicoo.dev/wordpress-solutions/logicoo-form/';

	/**
	 * URL della pagina Add-ons di Logicoo Form.
	 *
	 * @var string
	 */
	private const ADDONS_URL = 'https://logicoo.dev/wordpress-solutions/logicoo-form-addons/';

	/**
	 * URL della pagina donazioni di Logicoo Form.
	 *
	 * @var string
	 */
	private const DONATE_URL = 'https://logicoo.dev/wordpress-solutions/logicoo-form-donations/';

	/**
	 * URL del changelog: la scheda "Development" della pagina del plugin su WordPress.org,
	 * che mostra la sezione Changelog del `readme.txt`.
	 *
	 * @var string
	 */
	private const CHANGELOG_URL = 'https://wordpress.org/plugins/logicoo-form/#developers';

	/**
	 * Renderizza la schermata — chiamata dal callback registrato in
	 * `Admin\MenuManager`.
	 *
	 * @return void
	 */
	public static function render(): void {
		Capabilities::require_or_die();

		$log_cleared = self::maybe_clear_error_log();

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Support', 'logicoo-form' ) . '</h1>';

		echo '<div class="card" style="box-sizing:border-box;max-width:800px;padding:12px 20px 20px;margin-top:16px;">';
		printf(
			'<img src="%1$s" alt="%2$s" width="130" height="24" style="display:block;height:auto;margin-top:10px;margin-bottom:12px;">',
			esc_url( LOGICOO_FORM_PLUGIN_URL . 'assets/admin/images/logicoo-form-logo.png' ),
			esc_attr__( 'Logicoo Form', 'logicoo-form' )
		);
		echo '<p>' . esc_html__( 'Thank you for choosing Logicoo Form: we share the same deep love for WordPress and we\'re happy to support the success of your project with a reliable, high-performing tool built around your needs.', 'logicoo-form' ) . '</p>';
		echo '<p>' . esc_html__( 'Need help or want to help improve the plugin?', 'logicoo-form' ) . '</p>';
		echo '<p>' . esc_html__( 'Check our FAQ to quickly find answers to the most common questions. If you can\'t find what you\'re looking for, use our support form to report bugs, ask questions, or suggest new features and integrations. Every bit of feedback helps us make the plugin more complete and useful.', 'logicoo-form' ) . '</p>';
		// CB-001: l'assistente IA è sul sito esterno, raggiungibile dai pulsanti sotto; nessun link né chiamata in più.
		echo '<p>' . esc_html__( 'Before writing to us, try our AI assistant: you\'ll find it in the bottom-right corner of every Logicoo Form page on logicoo.dev. It knows the plugin and its add-ons and answers right away, at any time.', 'logicoo-form' ) . '</p>';
		echo '<p>' . esc_html__( 'Discover our Add-ons: additional tools and integrations designed to extend the plugin\'s capabilities, add new features, and adapt it even better to your project\'s needs.', 'logicoo-form' ) . '</p>';
		echo '<p>' . esc_html__( 'If our plugin is useful to you and makes your work easier, consider supporting us with a donation. Every contribution, even a small one, is a concrete sign of appreciation that lets us dedicate even more energy, resources, and time to the project\'s continued growth. Thank you from the heart for being part of this growth!', 'logicoo-form' ) . '</p>';

		// margin-top:25px: spazio tra i testi introduttivi e la riga dei pulsanti.
		echo '<p style="display:flex;align-items:center;flex-wrap:wrap;gap:10px;margin-top:25px;">';

		/*
		 * `var(--wp-admin-theme-color, ...)` è la custom property nativa di
		 * WordPress (dalla schermata di modifica profilo → colore admin)
		 * usata anche dallo sfondo di `.button-primary` — così il bordo di
		 * questi pulsanti resta sempre dello stesso colore del pulsante
		 * primario accanto, qualunque schema di colori admin sia attivo,
		 * senza doverlo duplicare via PHP. `min-height: 46px` (+ flex per
		 * centrare il testo) replica l'altezza di `.button-hero` del
		 * pulsante primario senza applicarne anche il padding/font-size più
		 * grandi — stessa altezza, pulsante comunque più stretto.
		 */
		printf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer" class="button" style="background:transparent;border-color:var(--wp-admin-theme-color, #2271b1);color:var(--wp-admin-theme-color, #2271b1);display:inline-flex;align-items:center;justify-content:center;min-height:46px;padding:0 20px;box-sizing:border-box;">%2$s</a>',
			esc_url( self::FAQ_URL ),
			esc_html__( 'FAQ', 'logicoo-form' )
		);
		// Ordine dei pulsanti: FAQ, Supporto & Feature Request, Add-ons, Logicoo Form (diverso dall'ordine delle costanti URL sopra).
		printf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer" class="button button-primary button-hero">%2$s</a>',
			esc_url( self::SUPPORT_URL ),
			esc_html__( 'Support & Feature Request', 'logicoo-form' )
		);
		printf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer" class="button" style="background:transparent;border-color:var(--wp-admin-theme-color, #2271b1);color:var(--wp-admin-theme-color, #2271b1);display:inline-flex;align-items:center;justify-content:center;min-height:46px;padding:0 20px;box-sizing:border-box;">%2$s</a>',
			esc_url( self::ADDONS_URL ),
			esc_html__( 'Add-ons', 'logicoo-form' )
		);
		printf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer" class="button" style="background:transparent;border-color:var(--wp-admin-theme-color, #2271b1);color:var(--wp-admin-theme-color, #2271b1);display:inline-flex;align-items:center;justify-content:center;min-height:46px;padding:0 20px;box-sizing:border-box;">%2$s</a>',
			esc_url( self::LOGICOO_FORM_URL ),
			esc_html__( 'Logicoo Form', 'logicoo-form' )
		);

		/*
		 * Stessa formattazione degli
		 * altri 3 pulsanti secondari (bordo/testo colore tema admin, sfondo
		 * trasparente), ma con `flex:1 1 auto` — unico tra i 5 pulsanti della
		 * riga — così da occupare tutto lo spazio residuo della riga
		 * (`display:flex;flex-wrap:wrap` sul contenitore genitore), invece di
		 * restare largo quanto il proprio contenuto come gli altri 4.
		 */
		printf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer" class="button" style="background:transparent;border-color:var(--wp-admin-theme-color, #2271b1);color:var(--wp-admin-theme-color, #2271b1);display:inline-flex;align-items:center;justify-content:center;min-height:46px;padding:0 20px;box-sizing:border-box;flex:1 1 auto;">%2$s</a>',
			esc_url( self::DONATE_URL ),
			esc_html__( 'Donations', 'logicoo-form' )
		);
		echo '</p>';

		// Link testuale al changelog esterno, sotto la riga dei pulsanti.
		printf(
			'<p><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></p>',
			esc_url( self::CHANGELOG_URL ),
			esc_html__( 'View the changelog', 'logicoo-form' )
		);

		echo '</div>';

		self::render_error_log( $log_cleared );

		echo '</div>';
	}

	/**
	 * Svuota il registro errori se la richiesta è il POST del pulsante
	 * dedicato (nonce e capability verificati).
	 *
	 * @return bool True se il registro è stato svuotato in questa richiesta.
	 */
	private static function maybe_clear_error_log(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- il nonce è verificato subito sotto con check_admin_referer().
		if ( ! isset( $_POST['logicoo_form_clear_error_log'] ) ) {
			return false;
		}

		check_admin_referer( 'logicoo_form_clear_error_log' );

		if ( ! Capabilities::current_user_can_manage() ) {
			return false;
		}

		ErrorLog::clear();

		return true;
	}

	/**
	 * Mostra gli errori tecnici recenti registrati dal plugin.
	 *
	 * @param bool $just_cleared Se il registro è stato appena svuotato.
	 * @return void
	 */
	private static function render_error_log( bool $just_cleared ): void {
		$entries = array_reverse( ErrorLog::all() );

		echo '<div class="card" style="box-sizing:border-box;max-width:800px;padding:12px 20px 20px;margin-top:16px;">';
		echo '<h2>' . esc_html__( 'Error log', 'logicoo-form' ) . '</h2>';
		echo '<p>' . esc_html__( 'Recent technical errors and warnings (for example an email that could not be sent). Personal data is never recorded. Only the latest 50 entries are kept. Please include relevant entries when you contact support.', 'logicoo-form' ) . '</p>';

		if ( $just_cleared ) {
			echo '<p><strong>' . esc_html__( 'The error log has been cleared.', 'logicoo-form' ) . '</strong></p>';
		}

		if ( empty( $entries ) ) {
			echo '<p>' . esc_html__( 'No errors have been recorded.', 'logicoo-form' ) . '</p>';
			echo '</div>';
			return;
		}

		echo '<table class="widefat striped"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Date', 'logicoo-form' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Level', 'logicoo-form' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Message', 'logicoo-form' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $entries as $entry ) {
			printf(
				'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td></tr>',
				esc_html( wp_date( 'Y-m-d H:i:s', $entry['time'] ) ),
				esc_html( $entry['level'] ),
				esc_html( $entry['message'] )
			);
		}

		echo '</tbody></table>';

		echo '<form method="post" style="margin-top:12px;">';
		wp_nonce_field( 'logicoo_form_clear_error_log' );
		printf(
			'<button type="submit" name="logicoo_form_clear_error_log" value="1" class="button">%s</button>',
			esc_html__( 'Clear the error log', 'logicoo-form' )
		);
		echo '</form>';
		echo '</div>';
	}
}
