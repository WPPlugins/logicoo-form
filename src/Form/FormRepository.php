<?php
/**
 * Accesso alla struttura di un formulario.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Form;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\FieldTypeRegistry;
use LogicooForm\Fields\SensitiveFields;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Validation\ServerValidationPipeline;

/**
 * Carica/salva la struttura di un formulario tramite `FormMetaSchema`, ed
 * espone `get_active_pages()` — usato sia da `Frontend\FormRenderer` sia da
 * `Submission\SubmissionController`, stesso identico filtro applicato da un
 * solo posto (vedi docs/ARCHITECTURE.md §4.6).
 */
final class FormRepository {

	/**
	 * Struttura risolta e campi di primo livello già calcolati nella richiesta, per form, con la chiave da cui vengono
	 * (valore salvato e firma del filtro `logicoo_form_resolve_field`).
	 *
	 * @var array<int, array{key: string, structure: FormStructure, fields: array<string, array<string, mixed>>}>
	 */
	private static array $fields_cache = array();

	/**
	 * Form di cui si sta calcolando la struttura risolta (rientro dal filtro di un addon).
	 *
	 * @var array<int, bool>
	 */
	private static array $resolving = array();

	/**
	 * Carica la struttura di un formulario. Un formulario senza meta
	 * salvato (es. appena creato) produce la struttura vuota di default.
	 *
	 * @param int $form_id ID del post formulario.
	 * @return FormStructure
	 */
	public function get_structure( int $form_id ): FormStructure {
		return FormStructure::from_json( $this->raw_structure( $form_id ) );
	}

	/**
	 * Campi di primo livello delle pagine attive, indicizzati per id e nell'ordine del form: lo stesso elenco di
	 * `ServerValidationPipeline::flatten_fields( get_resolved_structure() )` usato da invio, notifiche, PDF ed esito
	 * (con i campi sostituiti da `logicoo_form_resolve_field`, SR-002).
	 *
	 * API pubblica per gli addon (`docs/ecosystem/CONTRATTO-ADDON.md` §1.1, SD-001): firma e chiavi garantite di ogni
	 * campo (`id`, `type`, `label` e, se presenti, `options`, `fields`, `sub`) non cambiano nella 1.x. È la struttura
	 * attuale, non quella del momento di un invio passato. Form inesistente o senza struttura: `array()`.
	 *
	 * Il risultato resta in memoria per la richiesta finché il valore salvato non cambia (SD-002,
	 * `docs/ARCHITECTURE.md` §36.1): il confronto con il meta, già in memoria in WordPress, segue ogni scrittura,
	 * anche fuori da `save_structure()`. L'array si restituisce per copia.
	 *
	 * @param int $form_id ID del post formulario.
	 * @return array<string, array<string, mixed>>
	 */
	public function fields_by_id( int $form_id ): array {
		return $this->resolved( $form_id )['fields'];
	}

	/**
	 * Struttura delle letture di esecuzione (SR-002, `docs/ARCHITECTURE.md` §45): quella salvata, con i campi di primo
	 * livello sostituiti dal filtro `logicoo_form_resolve_field` (`FieldResolver`). La usano pagina pubblica, invio,
	 * bozze, notifiche, PDF, Risposte, esito e privacy; builder, importazione, esportazione e salvataggio restano su
	 * `get_structure()`. Senza filtri è uguale a `get_structure()`.
	 *
	 * @param int $form_id ID del post formulario.
	 * @return FormStructure
	 */
	public function get_resolved_structure( int $form_id ): FormStructure {
		return $this->resolved( $form_id )['structure'];
	}

	/**
	 * Solo le pagine attive della struttura risolta (`get_resolved_structure()`).
	 *
	 * @param int $form_id ID del post formulario.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_resolved_active_pages( int $form_id ): array {
		return $this->get_resolved_structure( $form_id )->active_pages();
	}

	/**
	 * Struttura risolta e campi di primo livello, in memoria per la richiesta finché non cambiano il valore salvato o le
	 * funzioni agganciate al filtro (SR-004, SD-002). Se il filtro di un addon rilegge lo stesso form mentre lo si
	 * risolve, riceve la struttura salvata invece di un ciclo.
	 *
	 * @param int $form_id ID del post formulario.
	 * @return array{structure: FormStructure, fields: array<string, array<string, mixed>>}
	 */
	private function resolved( int $form_id ): array {
		$raw = $this->raw_structure( $form_id );

		if ( isset( self::$resolving[ $form_id ] ) ) {
			// UR-C1 — anche la struttura data a un filtro che rilegge il form ha i campi sensibili esclusi dai dati.
			$stored = SensitiveFields::mark( FormStructure::from_json( $raw ) );

			return array(
				'structure' => $stored,
				'fields'    => ServerValidationPipeline::flatten_fields( $stored ),
			);
		}

		// La firma dei tipi registrati entra nella chiave: un tipo sensibile registrato più tardi cambia la struttura (UR-C1).
		$key = $raw . "\0" . FieldResolver::signature() . "\0" . FieldTypeRegistry::signature();

		if ( ! isset( self::$fields_cache[ $form_id ] ) || self::$fields_cache[ $form_id ]['key'] !== $key ) {
			self::$resolving[ $form_id ] = true;

			try {
				// UR-C1 — un campo sensibile vale sempre escluso dai dati, anche se salvato quando l'addon era spento.
				$structure = SensitiveFields::mark( FieldResolver::resolve( FormStructure::from_json( $raw ), $form_id ) );
			} finally {
				unset( self::$resolving[ $form_id ] );
			}

			self::$fields_cache[ $form_id ] = array(
				'key'       => $key,
				'structure' => $structure,
				'fields'    => ServerValidationPipeline::flatten_fields( $structure ),
			);
		}

		return array(
			'structure' => self::$fields_cache[ $form_id ]['structure'],
			'fields'    => self::$fields_cache[ $form_id ]['fields'],
		);
	}

	/**
	 * JSON della struttura così com'è salvato, stringa vuota se manca.
	 *
	 * @param int $form_id ID del post formulario.
	 * @return string
	 */
	private function raw_structure( int $form_id ): string {
		$raw = get_post_meta( $form_id, FormMetaSchema::STRUCTURE_KEY, true );

		return is_string( $raw ) ? $raw : '';
	}

	/**
	 * Salva la struttura di un formulario, dopo `StructureSanitizer` (A-03,
	 * B-02): unico punto di scrittura, lo attraversano builder, importazione
	 * e addon.
	 *
	 * @param int           $form_id   ID del post formulario.
	 * @param FormStructure $structure Struttura da salvare.
	 * @return void
	 */
	public function save_structure( int $form_id, FormStructure $structure ): void {
		// wp_slash() qui è necessario perché `update_post_meta()`/`update_metadata()`
		// chiamano sempre `wp_unslash()` sul valore prima di scriverlo (WordPress si
		// aspetta dati "come da $_POST", con gli slash di magic-quotes emulation già
		// applicati). Senza questo, ogni backslash legittimo prodotto da
		// `wp_json_encode()` per rappresentare accenti (`é`) o "a capo" (`\n`)
		// nelle stringhe JSON verrebbe eroso, corrompendo il valore salvato.
		// QM-C1 — id delle opzioni solo qui, unico punto che scrive la struttura (mai nelle letture, QM-C6).
		update_post_meta( $form_id, FormMetaSchema::STRUCTURE_KEY, wp_slash( PageIds::assign( OptionIds::assign( StructureSanitizer::sanitize( $structure ) ) )->to_json() ) );
	}

	/**
	 * Solo le pagine attive del formulario — scorciatoia equivalente a
	 * `get_structure( $form_id )->active_pages()`.
	 *
	 * @param int $form_id ID del post formulario.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_active_pages( int $form_id ): array {
		return $this->get_structure( $form_id )->active_pages();
	}

	/**
	 * Tutti i formulari pubblicati, ordinati per titolo — per il filtro di
	 * `Admin\Pages\EntriesPage` e di `Admin\Pages\StatisticsPage`
	 * (docs/ARCHITECTURE.md §13.2).
	 *
	 * @return \WP_Post[]
	 */
	public function get_published_forms(): array {
		return get_posts(
			array(
				'post_type'      => FormPostType::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
	}

	/**
	 * Formulari del filtro di "Risposte" e "Statistiche", ordinati per titolo: anche quelli in bozza, in attesa,
	 * privati, programmati e nel cestino, che possono avere risposte (B-03). Etichetta per ID, con lo stato fra
	 * parentesi quando il form non è pubblicato.
	 *
	 * @return array<int, string>
	 */
	public function get_filter_options(): array {
		$forms = get_posts(
			array(
				'post_type'      => FormPostType::POST_TYPE,
				'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		$options = array();

		foreach ( $forms as $form ) {
			$title  = self::plain_title( $form->ID );
			$status = get_post_status_object( $form->post_status );

			$options[ $form->ID ] = 'publish' === $form->post_status || null === $status
				? $title
				/* translators: 1: form title, 2: form status (e.g. "Draft", "Trash"). */
				: sprintf( __( '%1$s (%2$s)', 'logicoo-form' ), $title, $status->label );
		}

		return $options;
	}

	/**
	 * Titolo del form come testo semplice, per i contesti che non interpretano l'HTML (CSV, dettaglio della
	 * risposta scritto con `textContent`): `get_the_title()` restituisce HTML, con le entità di `wptexturize()`
	 * (`&#8211;`), qui decodificate (P-08). Senza titolo: "Form #id".
	 *
	 * @param int $form_id ID del formulario.
	 * @return string
	 */
	public static function plain_title( int $form_id ): string {
		$title = html_entity_decode( get_the_title( $form_id ), ENT_QUOTES, 'UTF-8' );

		/* translators: %d: form ID. */
		return '' !== $title ? $title : sprintf( __( 'Form #%d', 'logicoo-form' ), $form_id );
	}
}
