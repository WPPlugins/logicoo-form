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
use LogicooForm\Fields\RepeaterField;
use LogicooForm\Form\FormRepository;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\Support\EntryDataKeys;
use LogicooForm\Validation\ServerValidationPipeline;

/**
 * Per ogni id di primo livello salvato in `entry_data`, risolve
 * l'etichetta reale dalla struttura **corrente** del formulario e formatta
 * il valore come stringa leggibile, con `text2col` espanso in una riga per
 * sotto-campo e un gruppo ripetibile espanso in una riga per figlio di ogni
 * ripetizione — un solo punto per la modale di dettaglio di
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
	 * (il campo padre per `text2col` e per un gruppo, mai i sotto-campi
	 * direttamente: quelli restano annidati sotto l'id del padre).
	 *
	 * Ogni voce è `{kind: 'simple', label, type, page}`; per `text2col`
	 * `{kind: 'text2col', subs: {sub_id => label}, page}`; per un gruppo
	 * ripetibile (RP-015) `{kind: 'repeater', label, page, config, children:
	 * {id_figlio => voce}}` — `build_detail_rows()` deve sapere *come*
	 * espandere il valore annidato in più righe, non solo *quale* etichetta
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
		$structure    = $forms->get_resolved_structure( $form_id );
		$fields_by_id = ServerValidationPipeline::flatten_fields( $structure );
		$page_titles  = PlaceholderReplacer::resolve_page_titles( $structure );
		$meta         = array();

		foreach ( $fields_by_id as $field_id => $field ) {
			$meta[ $field_id ] = self::field_meta( $field, (string) ( $page_titles[ $field_id ] ?? '' ) );
		}

		return $meta;
	}

	/**
	 * Descrizione di un campo per `build_field_meta_map()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @param string               $page  Titolo della pagina del campo.
	 * @return array<string, mixed>
	 */
	private static function field_meta( array $field, string $page ): array {
		$type = (string) ( $field['type'] ?? '' );

		if ( RepeaterField::TYPE === $type ) {
			$children = array();

			foreach ( RepeaterExpander::children( $field ) as $child ) {
				$children[ (string) $child['id'] ] = self::field_meta( $child, $page );
			}

			return array(
				'kind'     => 'repeater',
				'label'    => (string) ( $field['label'] ?? '' ),
				'page'     => $page,
				'config'   => $field,
				'children' => $children,
			);
		}

		if ( 'text2col' === $type ) {
			$subs = array();

			foreach ( (array) ( $field['sub'] ?? array() ) as $sub ) {
				$sub_id = (string) ( $sub['id'] ?? '' );

				if ( '' !== $sub_id ) {
					$subs[ $sub_id ] = (string) ( $sub['label'] ?? '' );
				}
			}

			return array(
				'kind' => 'text2col',
				'subs' => $subs,
				'page' => $page,
			);
		}

		return array(
			'kind'  => 'simple',
			'label' => (string) ( $field['label'] ?? '' ),
			'type'  => $type,
			'page'  => $page,
		);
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
	 * Un gruppo ripetibile (RP-015) diventa una sezione per ripetizione: per ogni figlio salvato nella riga in
	 * posizione `p` (da 0) una riga con `id` `{G}:{p+1}:{figlio}`, etichetta "{gruppo} {p+1} – {figlio}" (quella del
	 * CSV, RP-017), più `item` (titolo della sezione, "{gruppo} – {titolo della riga}"), `short_label` (etichetta del
	 * solo figlio), `group` e `row` (posizione, per il download di file e firma). Il subtotale della riga (RP-014) è
	 * l'ultima riga della sezione.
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

			if ( is_array( $meta ) && 'repeater' === $meta['kind'] ) {
				$rows = array_merge( $rows, self::group_rows( $field_id, $value, $meta, $accessory ) );
				continue;
			}

			$rows = array_merge( $rows, self::field_rows( $field_id, $value, $meta, $accessory ) );
		}

		return $rows;
	}

	/**
	 * Righe dei risultati degli addon (QC-004), dopo quelle dei campi: id `_results:{addon}:{chiave}`, etichetta e valore
	 * salvati con la risposta, quindi leggibili anche con l'addon disattivato. Tipo `result`; come "pagina" il titolo
	 * "Results", sotto cui li raggruppa il dettaglio in wp-admin.
	 *
	 * @param array<string, array<string, array{label: string, value: string}>> $results Risultati (`Support\EntryDataKeys::split()`).
	 * @return array<int, array<string, mixed>>
	 */
	public static function result_rows( array $results ): array {
		$rows  = array();
		$title = __( 'Results', 'logicoo-form' );

		foreach ( $results as $addon => $items ) {
			foreach ( $items as $key => $item ) {
				$rows[] = array(
					'id'    => EntryDataKeys::RESULTS . ':' . $addon . ':' . $key,
					'label' => '' !== $item['label'] ? $item['label'] : (string) $key,
					'value' => $item['value'],
					'page'  => $title,
					'type'  => 'result',
					'raw'   => $item['value'],
				);
			}
		}

		return $rows;
	}

	/**
	 * Righe di un campo che non è un gruppo (con il suo `text2col` e la sua informazione accessoria).
	 *
	 * @param string                                             $field_id   Id del campo.
	 * @param mixed                                              $value      Valore salvato.
	 * @param array<string, mixed>|null                          $meta       Descrizione da `build_field_meta_map()`, `null` se il campo non esiste più.
	 * @param array<string, array{label: string, value: string}> $accessory  Informazioni accessorie per id.
	 * @param string                                             $accessory_key Chiave dell'informazione accessoria, vuota = `$field_id`.
	 * @return array<int, array<string, mixed>>
	 */
	private static function field_rows( string $field_id, $value, ?array $meta, array $accessory, string $accessory_key = '' ): array {
		$rows = array();

		if ( is_array( $meta ) && 'text2col' === $meta['kind'] ) {
			$value = is_array( $value ) ? $value : array();
			$page  = (string) ( $meta['page'] ?? '' );

			foreach ( $meta['subs'] as $sub_id => $sub_label ) {
				$rows[] = array(
					'id'    => (string) $sub_id,
					'label' => $sub_label,
					'value' => PlaceholderReplacer::format_value( 'text', $value[ $sub_id ] ?? '' ),
					'page'  => $page,
					'type'  => 'text',
					'raw'   => $value[ $sub_id ] ?? '',
				);
			}

			return $rows;
		}

		$label = is_array( $meta ) ? (string) ( $meta['label'] ?? '' ) : '';
		$type  = is_array( $meta ) ? (string) ( $meta['type'] ?? '' ) : '';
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

		$accessory_key = '' !== $accessory_key ? $accessory_key : $field_id;

		if ( isset( $accessory[ $accessory_key ] ) ) {
			$rows[] = array(
				'id'    => $field_id . ':accessory',
				/* translators: 1: field label, 2: label of the extra information saved with the field. */
				'label' => sprintf( __( '%1$s (%2$s)', 'logicoo-form' ), '' !== $label ? $label : $field_id, $accessory[ $accessory_key ]['label'] ),
				'value' => $accessory[ $accessory_key ]['value'],
				'page'  => $page,
				'type'  => 'accessory',
				'raw'   => $accessory[ $accessory_key ]['value'],
			);
		}

		return $rows;
	}

	/**
	 * Righe di un gruppo ripetibile: una sezione per ripetizione (RP-015).
	 *
	 * @param string                                             $group_id  Id del gruppo.
	 * @param mixed                                              $value     Valore salvato (lista di righe).
	 * @param array<string, mixed>                               $meta      Descrizione `repeater` del gruppo.
	 * @param array<string, array{label: string, value: string}> $accessory Informazioni accessorie, per figlio `C__{posizione da 1}`.
	 * @return array<int, array<string, mixed>>
	 */
	private static function group_rows( string $group_id, $value, array $meta, array $accessory ): array {
		$rows        = array();
		$group_label = '' !== $meta['label'] ? $meta['label'] : $group_id;
		$children    = RepeaterExpander::children( $meta['config'] );

		foreach ( array_values( is_array( $value ) ? $value : array() ) as $position => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$number = $position + 1;
			$item   = $group_label . ' – ' . RepeaterExpander::row_label( $meta['config'], $children, $row, $number );
			$prefix = $group_label . ' ' . $number . ' – ';

			foreach ( $row as $child_id => $child_value ) {
				$child_id = (string) $child_id;

				if ( EntryDataKeys::is_reserved( $child_id ) ) {
					continue;
				}

				$child_rows = self::field_rows( $child_id, $child_value, $meta['children'][ $child_id ] ?? null, $accessory, $child_id . '__' . $number );

				foreach ( $child_rows as $child_row ) {
					$short = '' !== $child_row['label'] ? $child_row['label'] : $child_row['id'];

					$child_row['id']          = $group_id . ':' . $number . ':' . $child_row['id'];
					$child_row['label']       = $prefix . $short;
					$child_row['short_label'] = $short;
					$child_row['item']        = $item;
					$child_row['group']       = $group_id;
					$child_row['field']       = $child_id;
					$child_row['row']         = $position;
					$child_row['page']        = $meta['page'];

					$rows[] = $child_row;
				}
			}

			if ( isset( $row[ EntryDataKeys::SUBTOTAL ] ) && is_scalar( $row[ EntryDataKeys::SUBTOTAL ] ) ) {
				$subtotal = __( 'Subtotal', 'logicoo-form' );

				$rows[] = array(
					'id'          => $group_id . ':' . $number . ':' . EntryDataKeys::SUBTOTAL,
					'label'       => $prefix . $subtotal,
					'short_label' => $subtotal,
					'item'        => $item,
					'value'       => (string) $row[ EntryDataKeys::SUBTOTAL ],
					'page'        => $meta['page'],
					'type'        => 'text',
					'raw'         => (string) $row[ EntryDataKeys::SUBTOTAL ],
					'group'       => $group_id,
					'row'         => $position,
				);
			}
		}

		return $rows;
	}
}
