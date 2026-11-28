<?php
/**
 * Plugin Name:       Logicoo Form
 * Plugin URI:        https://logicoo.dev/wordpress-solutions/logicoo-form/
 * Description:       Advanced multi-step form system, developed by Logicoo.dev.
 * Version:           1.10.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Logicoo.dev
 * Author URI:        https://logicoo.dev/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       logicoo-form
 * Domain Path:       /languages
 *
 * @package LogicooForm
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ============================================================
// COSTANTI DEL PLUGIN
// ============================================================
// La versione è letta direttamente dall'header sopra, non duplicata in una
// costante separata: è impossibile che le due divergano (vedi
// docs/SPECIFICATION.md REQ-T-01).
$logicoo_form_plugin_data = get_file_data( __FILE__, array( 'Version' => 'Version' ) );

define( 'LOGICOO_FORM_VERSION', $logicoo_form_plugin_data['Version'] );
define( 'LOGICOO_FORM_PLUGIN_FILE', __FILE__ );
define( 'LOGICOO_FORM_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'LOGICOO_FORM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

unset( $logicoo_form_plugin_data );

// ============================================================
// AUTOLOAD (PSR-4 del plugin, sempre presente + l'autoloader di
// vendor-prefixed/ per l'unica dipendenza runtime, dompdf/dompdf con le sue
// librerie, prefissate con Strauss nel namespace LogicooForm\Vendor\ così
// che nessun altro plugin possa sostituirle — docs/ARCHITECTURE.md §26.1 —
// incluse nello zip distribuito, mai scaricate a runtime).
// ============================================================
require_once LOGICOO_FORM_PLUGIN_DIR . 'src/Support/Autoloader.php';
\LogicooForm\Support\Autoloader::register();

// `file_exists()` a difesa (non un `require` incondizionato): se
// `vendor-prefixed/` dovesse mancare, il resto del plugin continua a
// funzionare — solo `Pdf\PdfRenderer` verifica che dompdf sia disponibile
// prima di generare un PDF (PD-009: un errore di generazione non blocca mai
// l'invio dell'utente).
if ( file_exists( LOGICOO_FORM_PLUGIN_DIR . 'vendor-prefixed/autoload.php' ) ) {
	require_once LOGICOO_FORM_PLUGIN_DIR . 'vendor-prefixed/autoload.php';
}

// ============================================================
// ATTIVAZIONE / DISATTIVAZIONE
// ============================================================
register_activation_hook( __FILE__, array( '\LogicooForm\Activation\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\LogicooForm\Activation\Deactivator', 'deactivate' ) );

// ============================================================
// AVVIO
// ============================================================
// `SchemaVersion::maybe_upgrade()` è agganciato qui, non dentro
// `Plugin::register_hooks()` (che gira anch'essa su `plugins_loaded`, a
// priorità 10): un callback aggiunto a una priorità già superata durante
// l'esecuzione della stessa azione non viene mai richiamato in quel giro
// (comportamento nativo di `WP_Hook`) — a priorità 10 quella 5 sarebbe già
// passata. Registrarlo qui, al livello più esterno del file, garantisce che
// venga effettivamente incluso nella normale sequenza di priorità di
// `plugins_loaded` (vedi docs/ARCHITECTURE.md §13.1).
add_action( 'plugins_loaded', array( '\LogicooForm\Activation\SchemaVersion', 'maybe_upgrade' ), 5 );
add_action( 'plugins_loaded', array( '\LogicooForm\Plugin', 'boot' ) );
