<?php
/**
 * Storage protetto per file binari sensibili (allegati dei campi "Allegati", firma digitale, PDF generati).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Storage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Unico punto di scrittura/lettura per file che non devono mai avere un URL
 * pubblico indovinabile: gli allegati caricati dai visitatori
 * (`Submission\FileUploadHandler`), l'immagine della firma e il
 * PDF generato vivono in una sotto-cartella dedicata di `wp_upload_dir()`,
 * protetta con `.htaccess`/`web.config` deny-all e mai esposta tramite un URL
 * diretto — solo tramite un endpoint amministrativo con controllo
 * nonce+capability (docs/ARCHITECTURE.md §17.1/§17.7/§17.13).
 *
 * **Nginx**: non legge `.htaccess`/`web.config`; senza la regola mostrata
 * nella scheda "Stato e Supporto" (`nginx_rule()`) la protezione si riduce a
 * "nessun codice del plugin espone l'URL diretto" più il nome casuale del
 * file (`docs/SECURITY.md`).
 */
final class ProtectedFileStorage {

	/**
	 * Nome della sotto-cartella dentro `wp_upload_dir()['basedir']`.
	 *
	 * @var string
	 */
	private const DIRECTORY_NAME = 'logicoo-form-private';

	/**
	 * Sposta nello storage protetto un file già presente su disco (tipicamente il
	 * file temporaneo di un upload PHP), con lo stesso nome casuale non
	 * enumerabile di `write()` — senza mai caricarne il contenuto in memoria.
	 *
	 * Con `$require_upload` a `true` (valore usato dal campo "Allegati") il
	 * sorgente deve essere un vero upload HTTP (`is_uploaded_file()`), spostato
	 * con `wp_handle_upload()` verso la cartella privata: un percorso arbitrario,
	 * anche se costruito da un attaccante nel nome file, non viene mai spostato. `false` esiste solo per i test, che non possono
	 * produrre un vero upload HTTP.
	 *
	 * @param string $source         Percorso assoluto del file da spostare.
	 * @param string $extension      Estensione del file, senza punto — ripulita da qualunque carattere non alfanumerico.
	 * @param bool   $require_upload Se `true`, accetta solo file passati da `is_uploaded_file()`.
	 * @return string|null Nome file relativo (da salvare in `entry_data` — mai un path assoluto, mai un URL), o `null` in caso di errore.
	 */
	public static function store_file( string $source, string $extension, bool $require_upload = true ): ?string {
		$directory = self::ensure_directory();

		if ( null === $directory || '' === $source ) {
			return null;
		}

		if ( $require_upload && ! is_uploaded_file( $source ) ) {
			return null;
		}

		$extension = preg_replace( '/[^a-z0-9]/', '', strtolower( $extension ) );
		$filename  = bin2hex( random_bytes( 16 ) ) . '.' . $extension;
		$target    = $directory . DIRECTORY_SEPARATOR . $filename;

		if ( $require_upload ) {
			// `move_uploaded_file()` è vietata dai controlli di WordPress.org: si usa l'API del core
			// (`wp_handle_upload()`), con la cartella di destinazione ridirezionata verso lo storage
			// privato solo per la durata della chiamata (filtro `upload_dir`).
			return self::handle_upload_into( $directory, $source, $filename );
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- sorgente non-upload dichiarato esplicitamente dal chiamante (test/uso interno), destinazione nella cartella privata del plugin.
			$moved = rename( $source, $target );
		}

		return $moved ? $filename : null;
	}

	/**
	 * Sposta un vero upload HTTP nella cartella privata tramite `wp_handle_upload()`.
	 *
	 * Il filtro `upload_dir` è aggiunto e rimosso attorno alla sola chiamata: nessun altro
	 * upload di WordPress (media library, altri plugin) ne vede mai l'effetto. Il nome
	 * finale è quello casuale già generato dal chiamante.
	 *
	 * @param string $directory Cartella privata di destinazione.
	 * @param string $source    Percorso del file temporaneo dell'upload HTTP.
	 * @param string $filename  Nome casuale già generato per il file finale.
	 * @return string|null Nome file relativo, o `null` in caso di errore.
	 */
	private static function handle_upload_into( string $directory, string $source, string $filename ): ?string {
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$redirect = static function ( array $dirs ) use ( $directory ): array {
			$dirs['path']    = $directory;
			$dirs['basedir'] = $directory;
			$dirs['subdir']  = '';
			$dirs['url']     = '';
			$dirs['baseurl'] = '';
			$dirs['error']   = false;

			return $dirs;
		};

		add_filter( 'upload_dir', $redirect );

		// `wp_handle_upload()` prende il primo argomento per riferimento: serve una variabile.
		$upload = array(
			'name'     => $filename,
			'tmp_name' => $source,
			'error'    => UPLOAD_ERR_OK,
			'size'     => (int) filesize( $source ),
		);

		try {
			$result = wp_handle_upload( $upload, array( 'test_form' => false ) );
		} finally {
			remove_filter( 'upload_dir', $redirect );
		}

		if ( ! is_array( $result ) || isset( $result['error'] ) || empty( $result['file'] ) ) {
			return null;
		}

		return basename( (string) $result['file'] );
	}

	/**
	 * Scrive un file binario nello storage protetto, con un nome generato
	 * casualmente (mai derivato da id/timestamp — non enumerabile).
	 *
	 * @param string $binary    Contenuto binario da scrivere.
	 * @param string $extension Estensione del file, senza punto (es. `png`, `pdf`) — ripulita da qualunque carattere non alfanumerico prima dell'uso.
	 * @return string|null Nome file relativo (da salvare in `entry_data`/colonna DB — mai un path assoluto, mai un URL), o `null` in caso di errore.
	 */
	public static function write( string $binary, string $extension ): ?string {
		$directory = self::ensure_directory();

		if ( null === $directory ) {
			return null;
		}

		$extension = preg_replace( '/[^a-z0-9]/', '', strtolower( $extension ) );
		$filename  = bin2hex( random_bytes( 16 ) ) . '.' . $extension;
		$full_path = $directory . DIRECTORY_SEPARATOR . $filename;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- scrittura in una cartella privata di proprietà esclusiva del plugin (mai un percorso fornito dall'utente), stesso principio già accettato per fopen/fwrite in CsvEntriesExporter: WP_Filesystem non si applica a uno storage interno del plugin.
		if ( false === file_put_contents( $full_path, $binary ) ) {
			return null;
		}

		return $filename;
	}

	/**
	 * Path assoluto libero nella cartella protetta per un file di lavoro che vive una sola richiesta (ZIP degli
	 * allegati, AZ-005): nome casuale come `write()`, nessun file creato. Lo cancella il chiamante.
	 *
	 * @param string $extension Estensione del file, senza punto — ripulita come in `write()`.
	 * @return string|null Path assoluto, o `null` se la cartella non si può creare.
	 */
	public static function temporary_path( string $extension ): ?string {
		$directory = self::ensure_directory();

		if ( null === $directory ) {
			return null;
		}

		$extension = preg_replace( '/[^a-z0-9]/', '', strtolower( $extension ) );

		return $directory . DIRECTORY_SEPARATOR . bin2hex( random_bytes( 16 ) ) . '.' . $extension;
	}

	/**
	 * Risolve un nome file relativo (già salvato in una riga esistente) nel
	 * path assoluto reale, verificando **sempre** che il risultato resti
	 * effettivamente dentro la cartella protetta prima di restituirlo
	 * (docs/SECURITY.md §10): un `$relative_name` manomesso non può mai
	 * produrre un path fuori da questa cartella.
	 *
	 * @param string $relative_name Nome file restituito da `write()`.
	 * @return string|null Path assoluto reale, o `null` se non risolvibile/fuori dalla cartella protetta.
	 */
	public static function absolute_path( string $relative_name ): ?string {
		if ( '' === $relative_name || false !== strpos( $relative_name, '/' ) || false !== strpos( $relative_name, '\\' ) ) {
			// I nomi generati da write() non contengono mai un separatore di percorso: qualunque
			// valore che ne contenga uno è per costruzione già sospetto, rifiutato prima di toccare
			// il filesystem.
			return null;
		}

		$directory = self::directory_path();
		$real_dir  = realpath( $directory );
		$real_file = realpath( $directory . DIRECTORY_SEPARATOR . $relative_name );

		if ( false === $real_dir || false === $real_file ) {
			return null;
		}

		return self::is_within_directory( $real_dir, $real_file ) ? $real_file : null;
	}

	/**
	 * Rimuove un file dallo storage protetto (usato da `uninstall.php`/alla
	 * rimozione di un inserimento). Silenziosamente no-op se il file non
	 * esiste già o il nome non è risolvibile.
	 *
	 * @param string $relative_name Nome file restituito da `write()`.
	 * @return void
	 */
	public static function delete( string $relative_name ): void {
		$path = self::absolute_path( $relative_name );

		if ( null !== $path ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Verifica pura (nessuna dipendenza WordPress) che `$candidate` sia
	 * realmente contenuto dentro `$base` — separata da `absolute_path()`
	 * apposta per essere testabile senza un ambiente WordPress reale, stesso
	 * principio già in uso per `Sanitization\IpSanitizer::is_valid()` (pura)
	 * vs `resolve_remote_ip()` (dipendente da `$_SERVER`/WordPress).
	 *
	 * @param string $base      Path assoluto reale della cartella protetta (già passato da `realpath()`).
	 * @param string $candidate Path assoluto reale del file da verificare (già passato da `realpath()`).
	 * @return bool
	 */
	public static function is_within_directory( string $base, string $candidate ): bool {
		$base = rtrim( $base, '/\\' ) . DIRECTORY_SEPARATOR;

		return 0 === strpos( $candidate, $base );
	}

	/**
	 * Rimuove interamente la cartella protetta (allegati, firme digitali e PDF generati)
	 * alla disinstallazione del plugin — PD-010/SG-XXX: stessa policy di
	 * conservazione/rimozione già esistente per il resto dei dati del plugin
	 * (`Uninstall\UninstallCleaner::clean()`, che chiama questo metodo solo
	 * quando l'amministratore non ha richiesto di conservare i dati — il
	 * controllo vive lì, non qui, stesso principio "un solo punto decide,
	 * questa classe esegue" già seguito per `write()`/`delete()`). No-op
	 * silenzioso se la cartella non esiste (nessun file mai salvato su questo
	 * sito).
	 *
	 * @return void
	 */
	public static function remove_directory(): void {
		$directory = self::directory_path();

		if ( ! is_dir( $directory ) ) {
			return;
		}

		self::delete_directory_recursive( $directory );
	}

	/**
	 * Cancellazione ricorsiva pura funzioni-PHP — stesso principio già
	 * accettato per `write()`/`write_protection_files()` sopra (cartella
	 * privata di proprietà esclusiva del plugin, mai un path fornito
	 * dall'utente: `WP_Filesystem` non si applica). Non usa
	 * `RecursiveDirectoryIterator` per restare nello stesso stile minimale
	 * già in uso nel resto della classe.
	 *
	 * @param string $directory Path assoluto reale, già verificato esistente dal chiamante.
	 * @return void
	 */
	private static function delete_directory_recursive( string $directory ): void {
		$items = scandir( $directory );

		if ( false === $items ) {
			return;
		}

		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}

			$path = $directory . DIRECTORY_SEPARATOR . $item;

			if ( is_dir( $path ) ) {
				self::delete_directory_recursive( $path );
			} else {
				wp_delete_file( $path );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- rimozione della cartella privata di proprietà esclusiva del plugin (mai un path fornito dall'utente), stesso principio già accettato per file_put_contents/file_get_contents altrove in questa classe: WP_Filesystem non si applica a uno storage interno del plugin.
		rmdir( $directory );
	}

	/**
	 * Path assoluto della cartella protetta, senza crearla (ricerca dei file orfani, `OrphanFiles`).
	 *
	 * @return string
	 */
	public static function directory(): string {
		return self::directory_path();
	}

	/**
	 * Path assoluto della cartella protetta (esista o meno ancora).
	 *
	 * @return string
	 */
	private static function directory_path(): string {
		$upload_dir = wp_upload_dir();

		return rtrim( (string) $upload_dir['basedir'], '/\\' ) . DIRECTORY_SEPARATOR . self::DIRECTORY_NAME;
	}

	/**
	 * Crea la cartella protetta se non esiste ancora e, a ogni chiamata,
	 * rigenera i file di protezione mancanti o diversi dal contenuto atteso
	 * (M-11): un `.htaccess` cancellato da un backup, da un'ottimizzazione o
	 * scritto da una versione precedente del plugin torna valido prima della
	 * scrittura successiva.
	 *
	 * @return string|null Path assoluto della cartella, o `null` se la creazione è fallita.
	 */
	private static function ensure_directory(): ?string {
		$directory = self::directory_path();

		if ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) {
			return null;
		}

		self::ensure_protection( $directory );

		return $directory;
	}

	/**
	 * Contenuto atteso dei file di protezione, per nome.
	 *
	 * - `.htaccess`: `Require all denied` con `mod_authz_core` (Apache 2.4),
	 *   `Deny from all` solo senza (Apache 2.2). Un `Deny` fuori da
	 *   `<IfModule>` dà errore 500 su Apache 2.4 senza `mod_access_compat`.
	 * - `web.config`: Request Filtering di IIS (modulo sempre presente) con
	 *   `allowUnlisted="false"`, nessuna estensione servita. Non verificabile
	 *   in questo ambiente (IIS assente), dichiarato in `docs/SECURITY.md`.
	 * - Nginx non legge nessuno dei due: la regola da aggiungere è mostrata
	 *   nella scheda "Stato e Supporto" (`nginx_rule()`).
	 *
	 * @return array<string, string>
	 */
	public static function protection_files(): array {
		return array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<security>\n\t\t\t<requestFiltering>\n\t\t\t\t<fileExtensions allowUnlisted=\"false\" />\n\t\t\t</requestFiltering>\n\t\t</security>\n\t</system.webServer>\n</configuration>\n",
		);
	}

	/**
	 * Regola Nginx equivalente, con il percorso reale della cartella privata
	 * (ricavato dall'URL della cartella di upload, quindi valido anche con
	 * `UPLOADS` o una cartella `wp-content` spostata).
	 *
	 * @return string
	 */
	public static function nginx_rule(): string {
		$upload_dir = wp_upload_dir();
		$base_path  = (string) wp_parse_url( (string) $upload_dir['baseurl'], PHP_URL_PATH );

		return sprintf( "location ^~ %s/%s/ {\n\tdeny all;\n}", rtrim( $base_path, '/' ), self::DIRECTORY_NAME );
	}

	/**
	 * Regola Apache equivalente per la configurazione del server (P-33): serve
	 * quando Apache non applica il `.htaccess` della cartella (`AllowOverride
	 * None`), caso in cui la cartella è leggibile come su Nginx senza regola.
	 *
	 * @return string
	 */
	public static function apache_rule(): string {
		return sprintf( "<Directory \"%s\">\n\tRequire all denied\n</Directory>", str_replace( '\\', '/', self::directory_path() ) );
	}

	/**
	 * URL pubblico di un file di protezione della cartella (`web.config`, mai
	 * servito se la protezione funziona), dopo aver creato la cartella e
	 * ripristinato i file: lo usa `PublicAccessCheck` per provare dall'esterno
	 * se la cartella è leggibile. `null` se la cartella non si può creare.
	 *
	 * @return string|null
	 */
	public static function probe_url(): ?string {
		if ( null === self::ensure_directory() ) {
			return null;
		}

		$upload_dir = wp_upload_dir();

		return rtrim( (string) $upload_dir['baseurl'], '/' ) . '/' . self::DIRECTORY_NAME . '/web.config';
	}

	/**
	 * Scrive ogni file di protezione mancante o con un contenuto diverso da
	 * quello atteso. Tre letture brevi per scrittura: costo trascurabile
	 * rispetto al file che si sta per salvare.
	 *
	 * @param string $directory Path assoluto della cartella privata, già esistente.
	 * @return void
	 */
	private static function ensure_protection( string $directory ): void {
		foreach ( self::protection_files() as $name => $content ) {
			$path = $directory . DIRECTORY_SEPARATOR . $name;

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- file locale della cartella privata del plugin, non un URL.
			if ( is_file( $path ) && file_get_contents( $path ) === $content ) {
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- stesso motivo di write() sopra: cartella privata del plugin, WP_Filesystem non si applica.
			file_put_contents( $path, $content );
		}
	}
}
