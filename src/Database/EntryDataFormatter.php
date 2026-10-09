<?php
/**
 * Risoluzione dell'etichetta reale e formattazione dei valori di un'entry salvata.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Email\PlaceholderReplacer;
use LogicooForm\Form\FormRepository;
use LogicooForm\Validation\ServerValidationPipeline;

/**
 * Per ogni id di primo livello salvato in `entry_data`, risolve
 * l'etichetta reale dalla struttura **corrente** del formulario e formatta
 * il valore come stringa leggibile, con `text2col` espanso in una riga per
 * sotto-campo — un solo punto per la modale di dettaglio di
 * `Admin\Pages\EntriesPage`, per `ImportExport\CsvEntriesExporter` e per
 * gli strumenti privacy.
 *
 * **Nessun filtro `exclude_from_data`**, a differenza di
 * `Email\PlaceholderReplacer::build_context()`: quel filtro governa cosa
 * raccogliere/inviare *ora*, non cosa mostrare/esportare di una risposta già
 * salvata in passato (se un campo era incluso al momento dell'invio ed è
 * stato escluso solo dopo, il suo valore storico resta comunque nella
 * tabella e va mostrato — i dati salvati vengono iterati direttamente
 * senza rifiltrare per esclusione).
 */
final class EntryDataFormatter {

	/**
	 * Mappa `id campo di primo livello => descrizione`, dalla struttura
	 * **corrente** del formulario — indicizzata sugli stessi id sotto cui
	 * `Submission\SubmissionController::collect_entry_data()` salva l'entry
	 * (il campo padre per `text2col`, mai i sotto-campi direttamente: quelli
	 * restano annidati in un array sotto l'id del padre).
	 *
	 * Ogni voce è `{kind: 'simple', label, type, page}` oppure, per
	 * `text2col`, `{kind: 'text2col', subs: {sub_id => label}, page}` —
	 * `page` necessario perché `build_detail_rows()` deve sapere *come*
	 * espandere il valore annidato in più righe (una per sotto-campo,
	 * ciascuna con la propria etichetta reale), non solo *quale* etichetta
	 * usare. `page` è il titolo di pagina risolto (RD-003,
	 * `docs/ARCHITECTURE.md` §12.2, stesso helper condiviso con RD-004 —
	 * `Email\PlaceholderReplacer::resolve_page_titles()`), stringa vuota se
	 * il campo non appartiene più alla struttura corrente.
	 *
	 * @param int            $form_id Id del formulario.
	 * @param FormRepository $forms   Repository della struttura dei formulari.
	 * @return array<string, array<string, mixed>>
	 */
	public static function build_field_meta_map( int $form_id, FormRepository $forms ): array {
		$structure    = $forms->get_structure( $form_id );
		$fields_by_id = ServerValidationPipeline::flatten_fields( $structure );
		$page_titles  = PlaceholderReplacer::resolve_page_titles( $structure );
		$meta         = array();

		foreach ( $fields_by_id as $field_id => $field ) {
			$type = (string) ( $field['type'] ?? '' );
			$page = (string) ( $page_titles[ $field_id ] ?? '' );

			if ( 'text2col' === $type ) {
				$subs = array();

				foreach ( (array) ( $field['sub'] ?? array() ) as $sub ) {
					$sub_id = (string) ( $sub['id'] ?? '' );

					if ( '' !== $sub_id ) {
						$subs[ $sub_id ] = (string) ( $sub['label'] ?? '' );
					}
				}

				$meta[ $field_id ] = array(
					'kind' => 'text2col',
					'subs' => $subs,
					'page' => $page,
				);

				continue;
			}

			$meta[ $field_id ] = array(
				'kind'  => 'simple',
				'label' => (string) ( $field['label'] ?? '' ),
				'type'  => $type,
				'page'  => $page,
			);
		}

		return $meta;
	}

	/**
	 * Traduce l'entry salvata (`id campo => valore`) in righe pronte per la
	 * visualizzazione (`id`, `label`, `value` già formattato) — un
	 * `text2col` genera una riga per sotto-campo (etichetta reale, valore
	 * indipendente), coerente con `Email\PlaceholderReplacer::build_context()`.
	 * Un `field_id` assente dalla mappa (campo eliminato dal builder dopo la
	 * submission) genera comunque una riga, con etichetta vuota — mai perso
	 * silenziosamente: si usa l'etichetta reale del campo se ancora
	 * disponibile.
	 *
	 * Un'informazione accessoria (AP-002) diventa una riga subito dopo quella del campo: `id` `{id}:accessory` (i `:`
	 * non sono ammessi negli id), etichetta "{etichetta del campo} ({label})", tipo `accessory`. Così Risposte, CSV
	 * (colonna propria) ed esportazione dei dati personali la mostrano senza codice proprio.
	 *
	 * @param array<string, mixed>                               $data       Valori della risposta, senza chiavi riservate (`Support\EntryDataKeys::split()`).
	 * @param array<string, array<string, mixed>>                $field_meta Mappa prodotta da `build_field_meta_map()`.
	 * @param array<string, array{label: string, value: string}> $accessory  Informazioni accessorie per id (`EntryDataKeys::split()`).
	 * @return array<int, array<string, mixed>>
	 */
	public static function build_detail_rows( array $data, array $field_meta, array $accessory = array() ): array {
		$rows = array();

		foreach ( $data as $field_id => $value ) {
			$field_id = (string) $field_id;
			$meta     = $field_meta[ $field_id ] ?? null;

			if ( is_array( $meta ) && 'text2col' === $meta['kind'] ) {
				$value = is_array( $value ) ? $value : array();
				$page  = (string) ( $meta['page'] ?? '' );

				foreach ( $meta['subs'] as $sub_id => $sub_label ) {
					$rows[] = array(
						'id'    => $sub_id,
						'label' => $sub_label,
						'value' => PlaceholderReplacer::format_value( 'text', $value[ $sub_id ] ?? '' ),
						'page'  => $page,
						'type'  => 'text',
						'raw'   => $value[ $sub_id ] ?? '',
					);
				}

				continue;
			}

			$label = is_array( $meta ) ? $meta['label'] : '';
			$type  = is_array( $meta ) ? $meta['type'] : '';
			$page  = is_array( $meta ) ? (string) ( $meta['page'] ?? '' ) : '';

			/*
			 * `type`/`raw` (SG-006): permettono a
			 * `Admin\Pages\EntriesPage::render_row()` di riconoscere una riga
			 * "firma digitale" e sostituirne `value` con un vero URL di
			 * download protetto **solo nel proprio payload JSON** — `raw`
			 * (il valore non formattato, es. `{'path': ...}` per una firma)
			 * non deve mai raggiungere l'export CSV
			 * (`ImportExport\CsvEntriesExporter`, altro consumatore di
			 * questo stesso metodo): quel chiamante ignora semplicemente
			 * questa chiave, restando fedele al testo breve di
			 * `format_value()` per ogni tipo, firma inclusa.
			 */
			$rows[] = array(
				'id'    => $field_id,
				'label' => $label,
				'value' => PlaceholderReplacer::format_value( $type, $value ),
				'page'  => $page,
				'type'  => $type,
				'raw'   => $value,
			);

			if ( isset( $accessory[ $field_id ] ) ) {
				$rows[] = array(
					'id'    => $field_id . ':accessory',
					/* translators: 1: field label, 2: label of the extra information saved with the field. */
					'label' => sprintf( __( '%1$s (%2$s)', 'logicoo-form' ), '' !== $label ? $label : $field_id, $accessory[ $field_id ]['label'] ),
					'value' => $accessory[ $field_id ]['value'],
					'page'  => $page,
					'type'  => 'accessory',
					'raw'   => $accessory[ $field_id ]['value'],
				);
			}
		}

		return $rows;
	}
}
