<?php
/**
 * Schermata "Impostazioni" — impostazioni globali del plugin.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin\Pages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Plugin;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Settings\SettingsSchema;
use LogicooForm\Support\Capabilities;
use LogicooForm\Support\EntryAttachmentArchive;
use LogicooForm\Support\Nonces;
use LogicooForm\Storage\OrphanFiles;
use LogicooForm\Storage\ProtectedFileStorage;
use LogicooForm\Storage\PublicAccessCheck;
use LogicooForm\Support\SystemReportGenerator;

/**
 * Schermata "Impostazioni": un form unico che salva tutte le impostazioni
 * globali (reCAPTCHA e stile), con le due sezioni aggiuntive richieste da
 * `docs/UX-SPECIFICATION.md` §3.1 (Privacy, Limite di frequenza degli
 * invii). Elaborazione del salvataggio e rendering avvengono nella stessa
 * chiamata (nessun redirect PRG: a questo punto dell'esecuzione — dentro il
 * callback di una sotto-pagina admin — `admin-header.php` ha già inviato
 * l'intestazione della pagina, quindi un secondo redirect HTTP non è
 * possibile; la conferma di salvataggio è mostrata come notice inline, con
 * i valori ri-letti già sanitizzati).
 */
final class SettingsPage {

	/**
	 * Nome del campo hidden/pulsante che marca l'invio del form.
	 *
	 * @var string
	 */
	private const SUBMIT_FIELD = 'logicoo_form_settings_submit';

	/**
	 * Nome del pulsante che marca la richiesta di ripristino ai valori
	 * predefiniti della scheda "Stile globale dei form" — condivide lo stesso
	 * `<form>`/nonce di `SUBMIT_FIELD` (stessa pagina, stessa capability,
	 * nessun id di risorsa da parametrizzare: un solo campo nonce nel
	 * markup, distinto solo dal nome del pulsante effettivamente cliccato).
	 *
	 * @var string
	 */
	private const RESET_STYLE_FIELD = 'logicoo_form_settings_reset_style';

	/**
	 * Pulsanti della ricerca ed eliminazione dei file orfani (A-02), nello
	 * stesso `<form>`/nonce della pagina, come `RESET_STYLE_FIELD`: nessuna
	 * impostazione viene salvata quando si usa uno dei due.
	 *
	 * @var string
	 */
	private const ORPHANS_SCAN_FIELD = 'logicoo_form_orphans_scan';

	/**
	 * @var string
	 */
	private const ORPHANS_DELETE_FIELD = 'logicoo_form_orphans_delete';

	/**
	 * Pulsante della verifica della cartella privata (P-33), stesso `<form>`/nonce della pagina: nessuna
	 * impostazione viene salvata.
	 *
	 * @var string
	 */
	private const PROTECTION_CHECK_FIELD = 'logicoo_form_protection_check';

	/**
	 * Esito della verifica della cartella privata in questa richiesta.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $protection_result = null;

	/**
	 * Esito della ricerca o eliminazione degli orfani in questa richiesta, per la scheda "Stato e Supporto".
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $orphans_result = null;

	/**
	 * Renderizza la schermata (ed elabora l'eventuale submission), chiamata
	 * dal callback registrato in `Admin\MenuManager`.
	 *
	 * @return void
	 */
	public static function render(): void {
		Capabilities::require_or_die();

		/** @var SettingsRepository $repository */
		$repository = Plugin::instance()->container()->get( 'settings.repository' );
		$saved      = false;
		$reset      = false;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- solo marcatore di presenza, il nonce è verificato subito sotto prima di qualunque scrittura.
		if ( isset( $_POST[ self::RESET_STYLE_FIELD ] ) ) {
			check_admin_referer( Nonces::SETTINGS_SAVE );

			$repository->reset_group( 'style' );
			$reset = true;
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- solo marcatore di presenza, il nonce è verificato subito sotto prima di qualunque lettura o scrittura.
		} elseif ( isset( $_POST[ self::PROTECTION_CHECK_FIELD ] ) ) {
			check_admin_referer( Nonces::SETTINGS_SAVE );

			self::$protection_result = PublicAccessCheck::run();
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- solo marcatore di presenza, il nonce è verificato subito sotto prima di qualunque lettura o scrittura.
		} elseif ( isset( $_POST[ self::ORPHANS_SCAN_FIELD ] ) ) {
			check_admin_referer( Nonces::SETTINGS_SAVE );

			self::$orphans_result = array( 'mode' => 'scan' ) + OrphanFiles::find();
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- solo marcatore di presenza, il nonce è verificato subito sotto prima di qualunque scrittura.
		} elseif ( isset( $_POST[ self::ORPHANS_DELETE_FIELD ] ) ) {
			check_admin_referer( Nonces::SETTINGS_SAVE );

			self::$orphans_result = array( 'mode' => 'delete' ) + OrphanFiles::delete();
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- solo marcatore di presenza, il nonce è verificato subito sotto prima di qualunque scrittura.
		} elseif ( isset( $_POST[ self::SUBMIT_FIELD ] ) ) {
			check_admin_referer( Nonces::SETTINGS_SAVE );

			$repository->save_from_request( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce già verificato dalla riga precedente.
			$saved = true;
		}

		$values = $repository->get_all();

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Logicoo Form Settings', 'logicoo-form' ) . '</h1>';

		if ( $reset ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( '"Global form style" settings reset to their default values.', 'logicoo-form' ) . '</p></div>';
		} elseif ( $saved ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'logicoo-form' ) . '</p></div>';
		}

		echo '<form method="post">';
		wp_nonce_field( Nonces::SETTINGS_SAVE );

		$groups = SettingsSchema::groups();

		echo '<div class="logicoo-form-settings-tabs">';

		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Settings sections', 'logicoo-form' ) . '">';
		foreach ( $groups as $group_key => $group_label ) {
			printf(
				'<a href="#logicoo-form-tab-%1$s" id="logicoo-form-tablink-%1$s" class="nav-tab">%2$s</a>',
				esc_attr( $group_key ),
				esc_html( $group_label )
			);
		}
		echo '</nav>';

		echo '<div class="card logicoo-form-settings-panels" style="max-width:800px;padding:1px 20px 10px;">';
		foreach ( $groups as $group_key => $group_label ) {
			self::render_group( $group_key, $group_label, $values );
		}
		echo '</div>';

		echo '</div>';

		echo '<p class="submit">';
		printf(
			'<button type="submit" name="%1$s" value="1" class="button button-primary">%2$s</button>',
			esc_attr( self::SUBMIT_FIELD ),
			esc_html__( 'Save settings', 'logicoo-form' )
		);
		echo '</p>';

		echo '</form>';
		echo '</div>';
	}

	/**
	 * Renderizza un pannello (scheda) con tutti i campi di un gruppo.
	 *
	 * Il pannello resta un `<section>` sempre presente e visibile nel markup
	 * di base — è `assets/admin/js/settings.js` (enhancement facoltativo) a
	 * nasconderlo/mostrarlo in base alla scheda attiva. Senza JavaScript
	 * tutti i pannelli restano visibili impilati, uno sotto l'altro, con la
	 * propria intestazione: nessuna impostazione diventa irraggiungibile.
	 *
	 * @param string               $group_key   Identificativo del gruppo.
	 * @param string               $group_label Etichetta visibile del gruppo.
	 * @param array<string, mixed> $values      Valori correnti, per chiave di option.
	 * @return void
	 */
	private static function render_group( string $group_key, string $group_label, array $values ): void {
		$keys = SettingsSchema::keys_by_group( $group_key );

		// "Stato e Supporto" non ha impostazioni salvabili (System Report generato al volo,
		// nessuna voce in `SettingsSchema::all()`): l'unico gruppo per cui $keys è vuoto per
		// costruzione, non per assenza di contenuto — non deve quindi saltare il rendering.
		if ( array() === $keys && 'status_support' !== $group_key ) {
			return;
		}

		$schema = SettingsSchema::all();

		printf(
			'<section id="logicoo-form-tab-%1$s" class="logicoo-form-tab-panel" aria-labelledby="logicoo-form-tablink-%1$s">',
			esc_attr( $group_key )
		);
		echo '<h2>' . esc_html( $group_label ) . '</h2>';

		$description = self::group_description( $group_key );
		if ( '' !== $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}

		if ( 'style' === $group_key ) {
			printf(
				'<p><button type="submit" name="%1$s" value="1" class="button" data-logicoo-form-confirm="resetStyleConfirm">%2$s</button></p>',
				esc_attr( self::RESET_STYLE_FIELD ),
				esc_html__( 'Reset to default values', 'logicoo-form' )
			);

			self::render_style_subgroups( $schema, $values );
		} elseif ( 'status_support' === $group_key ) {
			self::render_status_support();
		} else {
			echo '<table class="form-table" role="presentation">';

			foreach ( $keys as $key ) {
				self::render_field( $key, $schema[ $key ], $values[ $key ] );
			}

			echo '</table>';
		}

		echo '</section>';
	}

	/**
	 * Renderizza le impostazioni della scheda "Stile globale dei form"
	 * raggruppate in sotto-categorie (`SettingsSchema::style_subgroups()`):
	 * un `<h3>` + una propria `<table class="form-table">` per
	 * sotto-categoria, invece di un'unica tabella troppo lunga da scorrere.
	 *
	 * @param array<string, array<string, mixed>> $schema Schema completo (`SettingsSchema::all()`).
	 * @param array<string, mixed>                $values Valori correnti, per chiave di option.
	 * @return void
	 */
	private static function render_style_subgroups( array $schema, array $values ): void {
		foreach ( SettingsSchema::style_subgroups() as $subgroup_label => $subgroup_keys ) {
			echo '<h3 class="logicoo-form-settings-subgroup-title">' . esc_html( $subgroup_label ) . '</h3>';
			echo '<table class="form-table" role="presentation">';

			foreach ( $subgroup_keys as $key ) {
				self::render_field( $key, $schema[ $key ], $values[ $key ] );
			}

			echo '</table>';
		}
	}

	/**
	 * Renderizza la scheda "Stato e Supporto": System Report testuale
	 * (`Support\SystemReportGenerator`) generato ad ogni caricamento della
	 * pagina — nessuna impostazione da salvare, quindi nessun nonce
	 * dedicato: la capability è già verificata a inizio `render()`, e il
	 * pulsante "Copia" è puro JS lato client (nessuna richiesta al
	 * server). Senza JavaScript il testo resta comunque leggibile e
	 * selezionabile a mano nell'area di testo (`readonly`, non nascosta).
	 *
	 * @return void
	 */
	private static function render_status_support(): void {
		echo '<p class="description">' . esc_html__( 'A technical summary of the environment where Logicoo Form is installed, useful for a support request. Contains only diagnostic data (versions, memory limits, active theme and plugins): no plugin setting or credential.', 'logicoo-form' ) . '</p>';

		printf(
			'<textarea id="logicoo-form-system-report" class="logicoo-form-system-report" rows="16" readonly aria-label="%1$s">%2$s</textarea>',
			esc_attr__( 'System Report', 'logicoo-form' ),
			esc_textarea( SystemReportGenerator::generate() )
		);

		echo '<p>';
		printf(
			'<button type="button" id="logicoo-form-copy-report" class="button button-primary">%s</button>',
			esc_html__( 'Copy System Report to clipboard', 'logicoo-form' )
		);
		echo '</p>';

		// AZ-006: il pulsante "Download attachments" delle risposte richiede l'estensione PHP zip.
		if ( ! EntryAttachmentArchive::is_available() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The PHP zip extension (ZipArchive) is not available on this server, so the "Download attachments" button is not shown in the entry details. Each attachment can still be downloaded on its own. Ask your host to enable the extension.', 'logicoo-form' ) . '</p></div>';
		}

		self::render_protection_tool();
		self::render_orphans_tool();
	}

	/**
	 * Protezione della cartella privata (M-11, P-33): Nginx ignora `.htaccess` e `web.config`, Apache ignora il
	 * `.htaccess` con `AllowOverride None`. Le due regole per la configurazione del server e la verifica
	 * dall'esterno (`PublicAccessCheck`), che parte solo dal pulsante.
	 *
	 * @return void
	 */
	private static function render_protection_tool(): void {
		echo '<h2 id="logicoo-form-protection">' . esc_html__( 'Protection of uploaded files', 'logicoo-form' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Uploaded files, signatures and PDFs are kept in a private folder protected by .htaccess (Apache, LiteSpeed) and web.config (IIS). Nginx ignores both files, and Apache ignores .htaccess when the server configuration does not allow it (AllowOverride None): in those cases ask your host to add the matching rule below to the server configuration.', 'logicoo-form' ) . '</p>';

		printf(
			'<p><label for="logicoo-form-nginx-rule">%1$s</label></p><textarea id="logicoo-form-nginx-rule" class="logicoo-form-system-report" rows="3" readonly>%2$s</textarea>',
			esc_html__( 'Nginx rule for the private folder', 'logicoo-form' ),
			esc_textarea( ProtectedFileStorage::nginx_rule() )
		);
		printf(
			'<p><label for="logicoo-form-apache-rule">%1$s</label></p><textarea id="logicoo-form-apache-rule" class="logicoo-form-system-report" rows="3" readonly>%2$s</textarea>',
			esc_html__( 'Apache rule for the private folder (only if .htaccess files are not applied)', 'logicoo-form' ),
			esc_textarea( ProtectedFileStorage::apache_rule() )
		);

		echo '<p class="description">' . esc_html__( 'The check requests one of the protection files of the folder from the address of this site, as a visitor would. No data is sent to any other address.', 'logicoo-form' ) . '</p>';

		if ( null !== self::$protection_result ) {
			self::render_protection_result( self::$protection_result );
		}

		printf(
			'<p><button type="submit" name="%1$s" value="1" class="button">%2$s</button></p>',
			esc_attr( self::PROTECTION_CHECK_FIELD ),
			esc_html__( 'Check protection', 'logicoo-form' )
		);
	}

	/**
	 * @param array<string, string> $result Esito di `PublicAccessCheck::run()`.
	 * @return void
	 */
	private static function render_protection_result( array $result ): void {
		if ( PublicAccessCheck::EXPOSED === $result['status'] ) {
			$class   = 'notice-error';
			$message = __( 'The private folder can be read from the web: anyone who knows the name of a file can download it. Add the rule for your server shown above, then check again.', 'logicoo-form' );
		} elseif ( PublicAccessCheck::PROTECTED === $result['status'] ) {
			$class = 'notice-success';
			/* translators: %s: technical result of the request, e.g. "HTTP 403". */
			$message = sprintf( __( 'The private folder cannot be read from the web (%s).', 'logicoo-form' ), $result['detail'] );
		} else {
			$class = 'notice-warning';
			/* translators: %s: technical result of the request, e.g. "HTTP 401" or an error message. */
			$message = sprintf( __( 'The check could not be completed (%s). The site may not be able to send requests to itself, or it may be protected by a password. You can open this address in a private browser window: the file must not be shown.', 'logicoo-form' ), $result['detail'] );
		}

		printf(
			'<div class="notice %1$s inline logicoo-form-protection-result" role="status"><p>%2$s</p></div>',
			esc_attr( $class ),
			esc_html( $message )
		);

		if ( PublicAccessCheck::UNKNOWN === $result['status'] && '' !== $result['url'] ) {
			echo '<p><code>' . esc_html( $result['url'] ) . '</code></p>';
		}
	}

	/**
	 * Strumento "file orfani" (A-02): ricerca in sola lettura, poi eliminazione.
	 *
	 * @return void
	 */
	private static function render_orphans_tool(): void {
		echo '<h2 id="logicoo-form-orphans">' . esc_html__( 'Orphaned files', 'logicoo-form' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Files in the private folder that no entry or saved draft refers to any more, for example attachments of entries deleted with an earlier version of the plugin. Files changed in the last hour are never included. Search first: it only lists the files, without deleting anything.', 'logicoo-form' ) . '</p>';

		if ( null !== self::$orphans_result ) {
			self::render_orphans_result( self::$orphans_result );
		}

		echo '<p>';
		printf(
			'<button type="submit" name="%1$s" value="1" class="button">%2$s</button> ',
			esc_attr( self::ORPHANS_SCAN_FIELD ),
			esc_html__( 'Search for orphaned files', 'logicoo-form' )
		);
		printf(
			'<button type="submit" name="%1$s" value="1" class="button" data-logicoo-form-confirm="orphansDelete">%2$s</button>',
			esc_attr( self::ORPHANS_DELETE_FIELD ),
			esc_html__( 'Delete orphaned files', 'logicoo-form' )
		);
		echo '</p>';
	}

	/**
	 * @param array<string, mixed> $result Esito di `OrphanFiles::find()` o `delete()`, con `mode`.
	 * @return void
	 */
	private static function render_orphans_result( array $result ): void {
		echo '<div class="notice notice-info inline logicoo-form-orphans-result" role="status"><p>';

		if ( empty( $result['complete'] ) ) {
			echo esc_html__( 'The search did not finish within the time limit, so nothing was listed or deleted. Try again later or ask your host for a longer execution time.', 'logicoo-form' );
		} elseif ( 'delete' === $result['mode'] ) {
			$remaining = (int) $result['remaining'];

			echo esc_html(
				sprintf(
					/* translators: %d: number of files. */
					_n( '%d orphaned file deleted.', '%d orphaned files deleted.', (int) $result['deleted'], 'logicoo-form' ),
					(int) $result['deleted']
				)
			);

			if ( $remaining > 0 ) {
				echo ' ' . esc_html(
					sprintf(
						/* translators: %d: number of files. */
						_n( '%d file is left: click "Delete orphaned files" again.', '%d files are left: click "Delete orphaned files" again.', $remaining, 'logicoo-form' ),
						$remaining
					)
				);
			}
		} else {
			$files = (array) $result['files'];

			echo esc_html(
				sprintf(
					/* translators: 1: number of files, 2: total size (e.g. "3 MB"). */
					_n( '%1$d orphaned file found (%2$s).', '%1$d orphaned files found (%2$s).', count( $files ), 'logicoo-form' ),
					count( $files ),
					size_format( array_sum( $files ) )
				)
			);
		}

		echo '</p>';

		if ( 'scan' === $result['mode'] && ! empty( $result['files'] ) ) {
			$names = array_slice( array_keys( (array) $result['files'] ), 0, 50 );

			echo '<ul class="logicoo-form-orphans-list">';

			foreach ( $names as $name ) {
				echo '<li><code>' . esc_html( $name ) . '</code></li>';
			}

			echo '</ul>';

			if ( count( (array) $result['files'] ) > 50 ) {
				echo '<p>' . esc_html__( 'Only the first 50 names are shown.', 'logicoo-form' ) . '</p>';
			}
		}

		echo '</div>';
	}

	/**
	 * Renderizza una riga di tabella per un singolo campo, delegando il
	 * controllo in base al tipo dichiarato nello schema — lo `switch` qui è
	 * puramente di presentazione (quale HTML disegnare), non di logica di
	 * validazione: la sanitizzazione resta unicamente in `SettingsSchema`.
	 *
	 * @param string               $key        Chiave dell'option.
	 * @param array<string, mixed> $definition Definizione dichiarata in `SettingsSchema`.
	 * @param mixed                $value      Valore corrente, già sanitizzato.
	 * @return void
	 */
	private static function render_field( string $key, array $definition, $value ): void {
		printf( '<tr%s>', self::recaptcha_group_attr( $key ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- recaptcha_group_attr() esegue già l'escaping al suo interno.
		printf( '<th scope="row"><label for="%1$s">%2$s</label></th>', esc_attr( $key ), esc_html( $definition['label'] ) );
		echo '<td>';

		switch ( $definition['control'] ) {
			case 'select':
				self::render_select( $key, $definition['options'], $value );
				break;

			case 'font_weight':
				self::render_select( $key, self::font_weight_options(), (string) $value );
				break;

			case 'checkbox':
				self::render_checkbox( $key, (string) $value );
				break;

			case 'color':
				self::render_color( $key, (string) $value );
				break;

			case 'password':
				self::render_text( $key, (string) $value, 'password' );
				break;

			case 'number':
				self::render_number( $key, $value, $definition );
				break;

			default:
				self::render_text( $key, (string) $value, 'text' );
				break;
		}

		echo '</td></tr>';
	}

	/**
	 * Attributo `data-recaptcha-group` per le sole righe delle chiavi
	 * specifiche di una versione — usato da `assets/admin/js/settings.js`
	 * (progressive enhancement) per mostrare solo il gruppo di campi
	 * pertinente alla versione reCAPTCHA selezionata. Senza JavaScript tutte
	 * le righe restano visibili, nessuna impostazione diventa irraggiungibile.
	 *
	 * @param string $key Chiave dell'option.
	 * @return string Stringa vuota, o l'attributo HTML già pronto (con lo spazio iniziale).
	 */
	private static function recaptcha_group_attr( string $key ): string {
		$groups = array(
			'logicoo_form_recaptcha_site_key'      => 'v2',
			'logicoo_form_recaptcha_secret_key'    => 'v2',
			'logicoo_form_recaptcha_v3_site_key'   => 'v3',
			'logicoo_form_recaptcha_v3_secret_key' => 'v3',
			'logicoo_form_recaptcha_v3_threshold'  => 'v3',
		);

		if ( ! isset( $groups[ $key ] ) ) {
			return '';
		}

		return ' data-recaptcha-group="' . esc_attr( $groups[ $key ] ) . '"';
	}

	/**
	 * Testo introduttivo mostrato sotto il titolo di una scheda, prima della
	 * tabella dei campi — solo la scheda "Stile globale dei form" ne ha uno;
	 * le altre restituiscono stringa vuota e non mostrano nulla.
	 *
	 * @param string $group_key Identificativo del gruppo.
	 * @return string
	 */
	private static function group_description( string $group_key ): string {
		if ( 'style' === $group_key ) {
			return __( 'You can customize the appearance of form elements using CSS: each form has a dedicated section in its own settings. For simpler customization, you can also use the style options available on this page; further options are available in each form\'s own settings.', 'logicoo-form' );
		}

		return '';
	}

	/**
	 * Etichette dei pesi del font, condivise da tutti i campi `font_weight`.
	 *
	 * @return array<string, string>
	 */
	private static function font_weight_options(): array {
		return array(
			'100' => __( '100 (Thin)', 'logicoo-form' ),
			'200' => __( '200 (Extra light)', 'logicoo-form' ),
			'300' => __( '300 (Light)', 'logicoo-form' ),
			'400' => __( '400 (Normal)', 'logicoo-form' ),
			'500' => __( '500 (Medium)', 'logicoo-form' ),
			'600' => __( '600 (Semi-bold)', 'logicoo-form' ),
			'700' => __( '700 (Bold)', 'logicoo-form' ),
			'800' => __( '800 (Extra bold)', 'logicoo-form' ),
			'900' => __( '900 (Black)', 'logicoo-form' ),
		);
	}

	/**
	 * @param string                $key      Nome/id del controllo.
	 * @param array<string, string> $options  Opzioni (valore => etichetta).
	 * @param mixed                 $selected Valore attualmente selezionato.
	 * @return void
	 */
	private static function render_select( string $key, array $options, $selected ): void {
		printf( '<select id="%1$s" name="%1$s">', esc_attr( $key ) );

		foreach ( $options as $option_value => $option_label ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $option_value ),
				selected( $selected, $option_value, false ),
				esc_html( $option_label )
			);
		}

		echo '</select>';
	}

	/**
	 * @param string $key   Nome/id del controllo.
	 * @param string $value Valore corrente (`'1'` o `'0'`).
	 * @return void
	 */
	private static function render_checkbox( string $key, string $value ): void {
		printf(
			'<label><input type="checkbox" id="%1$s" name="%1$s" value="1"%2$s> %3$s</label>',
			esc_attr( $key ),
			checked( '1', $value, false ),
			esc_html__( 'Enable', 'logicoo-form' )
		);
	}

	/**
	 * Color picker nativo di WordPress (`wp-color-picker`/Iris, registrato da
	 * `Admin\Assets::enqueue_color_picker()`): un `<input type="text">`
	 * semplice, potenziato via JS in un widget con selettore visuale + campo
	 * esadecimale digitabile direttamente, al posto di `<input type="color">`,
	 * che non espone un campo esadecimale affidabile su tutte le piattaforme.
	 * Senza JavaScript resta un campo di testo libero, comunque compilabile a
	 * mano con un valore esadecimale — la sanitizzazione server-side
	 * (`Sanitization\ColorSanitizer`) resta invariata e autorevole in ogni caso.
	 *
	 * @param string $key   Nome/id del controllo.
	 * @param string $value Valore corrente (colore esadecimale).
	 * @return void
	 */
	private static function render_color( string $key, string $value ): void {
		printf(
			'<input type="text" class="logicoo-form-color-picker" id="%1$s" name="%1$s" value="%2$s">',
			esc_attr( $key ),
			esc_attr( $value )
		);
	}

	/**
	 * @param string $key   Nome/id del controllo.
	 * @param string $value Valore corrente.
	 * @param string $type  Tipo di input (`text` o `password`).
	 * @return void
	 */
	private static function render_text( string $key, string $value, string $type ): void {
		printf(
			'<input type="%1$s" id="%2$s" name="%2$s" value="%3$s" class="regular-text" autocomplete="off">',
			esc_attr( $type ),
			esc_attr( $key ),
			esc_attr( $value )
		);
	}

	/**
	 * @param string               $key        Nome/id del controllo.
	 * @param mixed                $value      Valore corrente.
	 * @param array<string, mixed> $definition Definizione del campo (per `min`/`max`/`step`).
	 * @return void
	 */
	private static function render_number( string $key, $value, array $definition ): void {
		printf(
			'<input type="number" id="%1$s" name="%1$s" value="%2$s" min="%3$s" max="%4$s" step="%5$s" class="small-text">',
			esc_attr( $key ),
			esc_attr( (string) $value ),
			esc_attr( (string) $definition['min'] ),
			esc_attr( (string) $definition['max'] ),
			esc_attr( (string) $definition['step'] )
		);
	}
}
