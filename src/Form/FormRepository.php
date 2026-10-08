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

use LogicooForm\PostType\FormPostType;

/**
 * Carica/salva la struttura di un formulario tramite `FormMetaSchema`, ed
 * espone `get_active_pages()` — usato sia da `Frontend\FormRenderer` sia da
 * `Submission\SubmissionController`, stesso identico filtro applicato da un
 * solo posto (vedi docs/ARCHITECTURE.md §4.6).
 */
final class FormRepository {

	/**
	 * Carica la struttura di un formulario. Un formulario senza meta
	 * salvato (es. appena creato) produce la struttura vuota di default.
	 *
	 * @param int $form_id ID del post formulario.
	 * @return FormStructure
	 */
	public function get_structure( int $form_id ): FormStructure {
		$raw = get_post_meta( $form_id, FormMetaSchema::STRUCTURE_KEY, true );

		return FormStructure::from_json( is_string( $raw ) ? $raw : '' );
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
		update_post_meta( $form_id, FormMetaSchema::STRUCTURE_KEY, wp_slash( StructureSanitizer::sanitize( $structure )->to_json() ) );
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
				/* translators: 1: titolo del form, 2: stato del form (es. "Bozza", "Cestino"). */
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

		/* translators: %d: id del form. */
		return '' !== $title ? $title : sprintf( __( 'Form #%d', 'logicoo-form' ), $form_id );
	}
}
