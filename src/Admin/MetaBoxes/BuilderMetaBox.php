<?php
/**
 * Meta box "Costruttore di Formulario".
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin\MetaBoxes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Form\FormRepository;
use LogicooForm\Form\FormStructure;
use LogicooForm\Form\StructureSanitizer;
use LogicooForm\ImportExport\FormExporter;
use LogicooForm\Plugin;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Support\Nonces;

/**
 * Meta box "Costruttore": shell PHP minimale + builder interamente
 * client-side (vanilla JS, stato in memoria sincronizzato in un
 * `<textarea hidden>` ad ogni modifica — `assets/admin/js/builder/*`). Il
 * salvataggio avviene tramite il normale invio del form di modifica post di
 * WordPress (nessun meccanismo AJAX separato per il builder): al click su
 * "Aggiorna/Pubblica", il browser invia anche il contenuto già
 * sincronizzato del textarea nascosto.
 *
 * Il pulsante "Esporta formulario (JSON)" è un
 * semplice link nonceato verso `ImportExport\FormExporter` — nessun JS
 * coinvolto, il download parte da una normale navigazione del browser.
 */
final class BuilderMetaBox {

	/**
	 * Nome del campo POST che contiene la struttura JSON.
	 *
	 * @var string
	 */
	private const STRUCTURE_FIELD = 'logicoo_form_structure';

	/**
	 * Nome del campo nonce.
	 *
	 * @var string
	 */
	private const NONCE_FIELD = 'logicoo_form_builder_nonce';

	/**
	 * Registra gli hook di questa classe.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add_meta_box' ) );
		add_action( 'save_post_' . FormPostType::POST_TYPE, array( self::class, 'save' ) );
	}

	/**
	 * Registra la meta box sulla schermata di modifica del formulario.
	 *
	 * @return void
	 */
	public static function add_meta_box(): void {
		add_meta_box(
			'logicoo_form_builder',
			self::title(),
			array( self::class, 'render' ),
			FormPostType::POST_TYPE,
			'normal',
			'high'
		);
	}

	/**
	 * Titolo della meta box: testo del titolo + un riepilogo dinamico
	 * (campi/condizioni/pagine/notifiche email del formulario aperto),
	 * popolato e tenuto aggiornato interamente da `render.js::renderSummary()`
	 * (elemento vuoto in questo markup, nessun conteggio calcolato lato PHP —
	 * coerente con il resto del builder, che è già interamente client-side e
	 * mostra un avviso "richiede JavaScript" senza di esso). WordPress
	 * stampa il titolo della meta box senza ulteriore escaping
	 * (`do_meta_boxes()` lo inserisce così com'è in `<h2 class="hndle">`),
	 * quindi solo il testo statico va escapato qui.
	 *
	 * Nessun `id` sullo span del riepilogo: WordPress ristampa questa
	 * stessa stringa di titolo una seconda volta nel pannello "Opzioni
	 * schermata" (`meta_box_prefs()`, come testo della label del checkbox
	 * mostra/nascondi) — un `id` qui duplicherebbe l'identificativo nel DOM
	 * e `document.getElementById()` risolverebbe alla copia sbagliata
	 * (nascosta) invece che a quella visibile nell'intestazione reale.
	 * `render.js` seleziona quindi lo span tramite classe, con ambito
	 * esplicito all'id della meta box vera (`#logicoo_form_builder`, che
	 * non include il pannello Opzioni schermata).
	 *
	 * @return string
	 */
	private static function title(): string {
		return '<span class="logicoo-form-builder-title">' . esc_html__( 'Form Builder', 'logicoo-form' ) . '</span>'
			. '<span class="logicoo-form-builder-summary"></span>';
	}

	/**
	 * Renderizza lo scheletro del builder: nonce, textarea nascosto con la
	 * struttura corrente (JSON), e i tre contenitori (palette/canvas/
	 * proprietà) che il JS popola al caricamento. Senza JavaScript attivo,
	 * questa meta box mostra solo un avviso — a differenza del frontend
	 * pubblico (dove REQ-T-04 impone la piena funzionalità senza JS), il
	 * builder è uno strumento di amministrazione e non è soggetto allo
	 * stesso vincolo (nessun requisito equivalente in `docs/SPECIFICATION.md`).
	 *
	 * @param \WP_Post $post Post formulario in modifica.
	 * @return void
	 */
	public static function render( \WP_Post $post ): void {
		wp_nonce_field( Nonces::form_save( $post->ID ), self::NONCE_FIELD );

		/** @var FormRepository $repository */
		$repository = Plugin::instance()->container()->get( 'form.repository' );
		$structure  = $repository->get_structure( $post->ID );

		echo '<div id="logicoo-form-builder" class="logicoo-form-builder" data-form-id="' . esc_attr( (string) $post->ID ) . '">';

		printf(
			'<p class="logicoo-form-builder-export"><a href="%s" class="button">%s</a></p>',
			esc_url( FormExporter::export_url( $post->ID ) ),
			esc_html__( 'Export form (JSON)', 'logicoo-form' )
		);

		printf(
			'<textarea id="logicoo-form-builder-structure" name="%1$s" class="logicoo-form-builder-structure" hidden>%2$s</textarea>',
			esc_attr( self::STRUCTURE_FIELD ),
			esc_textarea( $structure->to_json() )
		);

		echo '<div class="logicoo-form-builder-columns">';
		echo '<div class="logicoo-form-builder-palette" id="logicoo-form-builder-palette"></div>';
		echo '<div class="logicoo-form-builder-canvas" id="logicoo-form-builder-canvas"></div>';
		printf(
			// Elemento statico, mai riscritto da innerHTML come gli altri 3 (il pannello Proprietà si ri-renderizza ad ogni modifica — vedi assets/admin/js/builder/resize.js): dichiarato qui una sola volta, così il listener del drag resta sempre attaccato.
			'<div class="logicoo-form-builder-divider" id="logicoo-form-builder-divider" role="separator" aria-orientation="vertical" aria-label="%s" tabindex="0"></div>',
			esc_attr__( 'Resize the "Field properties" panel', 'logicoo-form' )
		);
		echo '<div class="logicoo-form-builder-properties" id="logicoo-form-builder-properties"></div>';
		echo '</div>';

		echo '<noscript><p class="logicoo-form-builder-noscript">' . esc_html__( 'The visual builder requires JavaScript to be enabled in your browser.', 'logicoo-form' ) . '</p></noscript>';

		echo '</div>';
	}

	/**
	 * Salva la struttura inviata dal builder — protetto da nonce
	 * per-formulario, guardia autosave, capability `edit_post` sul
	 * formulario specifico.
	 * `FormStructure::from_json()` normalizza/scarta quanto malformato
	 * prima del salvataggio (nessuna fiducia nel JSON grezzo inviato dal
	 * browser, anche se generato dal nostro stesso JS).
	 *
	 * @param int $post_id ID del post in salvataggio.
	 * @return void
	 */
	public static function save( int $post_id ): void {
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) );

		if ( ! wp_verify_nonce( $nonce, Nonces::form_save( $post_id ) ) ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( ! isset( $_POST[ self::STRUCTURE_FIELD ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON: decodificato da FormStructure::from_json() e sanitizzato subito sotto da StructureSanitizer::sanitize().
		$raw_json = wp_unslash( $_POST[ self::STRUCTURE_FIELD ] );

		$structure = StructureSanitizer::sanitize( FormStructure::from_json( is_string( $raw_json ) ? $raw_json : '' ) );

		/** @var FormRepository $repository */
		$repository = Plugin::instance()->container()->get( 'form.repository' );
		$repository->save_structure( $post_id, $structure );
	}
}
