<?php
/**
 * Costruzione dell'HTML interno del PDF generato per un inserimento.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Pdf;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Email\PlaceholderReplacer;
use LogicooForm\Form\FormStructure;
use LogicooForm\Plugin;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Storage\ProtectedFileStorage;
use LogicooForm\Validation\ServerValidationPipeline;

/**
 * Layout automatico curato (PD-003, `docs/ARCHITECTURE.md` §17.3), non un
 * editor visuale (`docs/SPECIFICATION.md` §20): logo opzionale (PD-004),
 * titolo del form, testo di intestazione opzionale, coppie
 * etichetta/valore nello stesso ordine del form, firma incorporata se
 * presente (SG-008), footer con riferimento/data e testo di piè di pagina
 * opzionale.
 *
 * **Stessa fonte di verità già usata per le notifiche email**
 * (`Email\PlaceholderReplacer::build_context()`): un campo `signature` non
 * escluso (`exclude_from_data`) produce comunque una riga qui — a differenza
 * delle notifiche (dove `format_value()` mostra solo un breve testo
 * indicativo, "Firma acclusa"), qui il valore grezzo viene letto di nuovo
 * dall'`entry_data` originale per incorporare l'immagine reale, mai il solo
 * testo indicativo.
 *
 * Genera **solo HTML** — mai bytes PDF direttamente: `Pdf\PdfRenderer` è
 * l'unico punto che invoca la libreria di rendering, isolata dietro un
 * confine netto (docs/ARCHITECTURE.md §17.3).
 */
final class EntryPdfBuilder {

	/**
	 * @param FormStructure        $structure   Struttura del formulario.
	 * @param array<string, mixed> $entry_data  Dati salvati della submission (già sanitizzati).
	 * @param string               $form_title  Titolo del form.
	 * @param string               $reference   Numero di riferimento della submission.
	 * @param string               $header_text Testo di intestazione personalizzato (PD-004), stringa vuota se non configurato.
	 * @param string               $footer_text Testo di piè di pagina personalizzato (PD-004), stringa vuota se non configurato.
	 * @param int                  $logo_id     Id dell'allegato Libreria media da mostrare in cima al documento (PD-003/PD-004), `0` se non configurato.
	 * @return string Documento HTML completo, pronto per `Pdf\PdfRenderer::render()`.
	 */
	public static function build_html( FormStructure $structure, array $entry_data, string $form_title, string $reference, string $header_text, string $footer_text, int $logo_id = 0 ): string {
		$fields_by_id = ServerValidationPipeline::flatten_fields( $structure );
		$page_titles  = PlaceholderReplacer::resolve_page_titles( $structure );
		// Stesso filtro di esclusione (`exclude_from_data`) già applicato alle notifiche email — PD-004
		// riusa questa proprietà esistente per campo, nessuna nuova proprietà dedicata al solo PDF.
		$context = PlaceholderReplacer::build_context( $fields_by_id, $entry_data, $page_titles );

		$rows_html = '';

		foreach ( $context as $field_id => $entry ) {
			// M-05 — un campo nascosto al momento dell'invio non è nei dati: nessuna riga vuota.
			if ( false === ( $entry['present'] ?? true ) || ! empty( $entry['placeholder_only'] ) ) {
				continue;
			}

			if ( isset( $entry['rows'] ) ) {
				$rows_html .= self::group_html( $entry );
				continue;
			}

			$type          = (string) ( $fields_by_id[ $field_id ]['type'] ?? '' );
			$signature_img = 'signature' === $type ? self::signature_cell_html( $entry_data[ $field_id ] ?? null ) : null;

			$rows_html .= sprintf(
				'<tr><th>%1$s</th><td>%2$s</td></tr>',
				esc_html( $entry['label'] ),
				null !== $signature_img ? $signature_img : nl2br( esc_html( $entry['value'] ), false )
			);

			// AP-002: informazione accessoria del campo, nella riga successiva.
			if ( isset( $entry['accessory'] ) ) {
				$rows_html .= sprintf(
					'<tr><th>%1$s</th><td>%2$s</td></tr>',
					esc_html( PlaceholderReplacer::accessory_label( $entry ) ),
					esc_html( $entry['accessory']['value'] )
				);
			}
		}

		return self::document_html( $form_title, $rows_html, $header_text, $footer_text, $reference, self::formatted_date(), self::logo_html( $logo_id ) );
	}

	/**
	 * Righe della tabella per un gruppo ripetibile (RP-015): l'etichetta del gruppo, poi per ogni riga il suo titolo e i
	 * suoi campi (firma come immagine, come fuori dal gruppo), l'informazione accessoria e il subtotale.
	 *
	 * @param array<string, mixed> $entry Voce di `PlaceholderReplacer::build_context()` con `rows`.
	 * @return string
	 */
	private static function group_html( array $entry ): string {
		$html = sprintf( '<tr><th colspan="2" class="lf-pdf-group">%s</th></tr>', esc_html( $entry['label'] ) );

		foreach ( $entry['rows'] as $row ) {
			$html .= sprintf( '<tr><th colspan="2" class="lf-pdf-item">%s</th></tr>', esc_html( $row['title'] ) );

			foreach ( $row['fields'] as $field ) {
				$signature_img = 'signature' === $field['type'] ? self::signature_cell_html( $field['raw'] ) : null;

				$html .= sprintf(
					'<tr><th>%1$s</th><td>%2$s</td></tr>',
					esc_html( $field['label'] ),
					null !== $signature_img ? $signature_img : nl2br( esc_html( $field['value'] ), false )
				);

				if ( isset( $field['accessory'] ) ) {
					$html .= sprintf(
						'<tr><th>%1$s</th><td>%2$s</td></tr>',
						esc_html( PlaceholderReplacer::accessory_label( $field ) ),
						esc_html( $field['accessory']['value'] )
					);
				}
			}

			if ( '' !== $row['subtotal'] ) {
				$html .= sprintf( '<tr><th>%1$s</th><td>%2$s</td></tr>', esc_html__( 'Subtotal', 'logicoo-form' ), esc_html( $row['subtotal'] ) );
			}
		}

		return $html;
	}

	/**
	 * Markup `<img>` con il logo incorporato come data URI — mai un
	 * riferimento/URL esterno al PDF stesso, stesso principio già seguito per
	 * `signature_cell_html()` (il documento deve restare leggibile anche se
	 * l'allegato originale viene in seguito eliminato dalla Libreria media).
	 * Stringa vuota (nessun logo nel documento, mai un'eccezione) se: nessun
	 * logo configurato, l'estensione PHP GD non è disponibile (lo stesso
	 * requisito di dompdf della firma, `docs/ARCHITECTURE.md` §17.11), il
	 * file non è più risolvibile su disco, o l'allegato non è più
	 * un'immagine (difesa in profondità: `FormMetaSchema::media_field()` lo
	 * verifica già al salvataggio, qui di nuovo in lettura).
	 *
	 * @param int $logo_id Id dell'allegato Libreria media, `0` se non configurato.
	 * @return string
	 */
	private static function logo_html( int $logo_id ): string {
		if ( $logo_id <= 0 || ! extension_loaded( 'gd' ) ) {
			return '';
		}

		$absolute = get_attached_file( $logo_id );

		if ( false === $absolute || ! file_exists( $absolute ) ) {
			return '';
		}

		$mime = (string) get_post_mime_type( $logo_id );

		if ( 0 !== strpos( $mime, 'image/' ) ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- lettura di un file della Libreria media di WordPress (percorso risolto da get_attached_file(), non un dato utente): stesso principio già accettato per la lettura della firma in signature_cell_html().
		$binary = file_get_contents( $absolute );

		if ( false === $binary ) {
			return '';
		}

		return '<img src="data:' . esc_attr( $mime ) . ';base64,' . base64_encode( $binary ) . '" alt="" style="max-width:200px;max-height:80px;margin-bottom:12px;">'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- incorporamento del logo nel PDF come data URI, non offuscamento di codice.
	}

	/**
	 * Markup `<img>` con l'immagine della firma incorporata come data URI —
	 * mai un riferimento/URL esterno al PDF stesso (il documento deve
	 * restare leggibile anche se il file firma originale viene in seguito
	 * rimosso). `null` se il campo non ha una firma reale (opzionale non
	 * compilato) o il file non è più risolvibile.
	 *
	 * @param mixed $value Valore grezzo salvato per il campo (`{'path': ...}` per un campo `signature`).
	 * @return string|null
	 */
	private static function signature_cell_html( $value ): ?string {
		$path = is_array( $value ) ? (string) ( $value['path'] ?? '' ) : '';

		if ( '' === $path ) {
			return null;
		}

		/*
		 * Il backend di rendering di dompdf richiede l'estensione PHP GD per incorporare un PNG
		 * reale: senza GD, un PNG valido che raggiunge `Cpdf::addPngFromFile()` produce un errore
		 * fatale non recuperabile, non un'eccezione. Verificato qui, **prima** di
		 * costruire il tag `<img>`, così un host senza GD (raro ma reale) genera comunque il PDF
		 * completo con un testo indicativo al posto dell'immagine (`$entry['value']` in
		 * `build_html()`, già "Firma acclusa" da `PlaceholderReplacer::format_value()`), invece di
		 * perdere l'intero documento per un solo campo non incorporabile.
		 */
		if ( ! extension_loaded( 'gd' ) ) {
			return null;
		}

		$absolute = ProtectedFileStorage::absolute_path( $path );

		if ( null === $absolute ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- lettura di un file binario dalla cartella protetta di proprietà esclusiva del plugin (mai un URL remoto/dato utente): WP_Filesystem non si applica, stesso principio già accettato per fopen/fwrite in CsvEntriesExporter.
		$binary = file_get_contents( $absolute );

		if ( false === $binary ) {
			return null;
		}

		return '<img src="data:image/png;base64,' . base64_encode( $binary ) . '" alt="" style="max-width:280px;max-height:100px;">'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- incorporamento dell'immagine firma nel PDF come data URI, non offuscamento di codice.
	}

	/**
	 * Data/ora dell'invio, formattata secondo l'impostazione globale già in
	 * uso per la schermata "Risposte ricevute" (`Admin\Pages\EntriesPage::format_date()`)
	 * — stessa fonte di verità, nessun formato duplicato.
	 *
	 * @return string
	 */
	private static function formatted_date(): string {
		/** @var SettingsRepository $settings */
		$settings    = Plugin::instance()->container()->get( 'settings.repository' );
		$date_format = (string) $settings->get( 'logicoo_form_date_format' );

		return current_time( $date_format . ' H:i' );
	}

	/**
	 * @param string $form_title     Titolo del form.
	 * @param string $rows_html      Righe `<tr>` già costruite (etichetta/valore).
	 * @param string $header_text    Testo di intestazione personalizzato, stringa vuota se assente.
	 * @param string $footer_text    Testo di piè di pagina personalizzato, stringa vuota se assente.
	 * @param string $reference      Numero di riferimento della submission.
	 * @param string $formatted_date Data/ora già formattata.
	 * @param string $logo_html      Markup `<img>` del logo già pronto (`self::logo_html()`), stringa vuota se nessun logo.
	 * @return string
	 */
	private static function document_html( string $form_title, string $rows_html, string $header_text, string $footer_text, string $reference, string $formatted_date, string $logo_html = '' ): string {
		$header_html = '' !== trim( $header_text ) ? '<p class="lf-pdf-header-text">' . nl2br( esc_html( $header_text ) ) . '</p>' : '';
		$footer_html = '' !== trim( $footer_text ) ? '<p>' . nl2br( esc_html( $footer_text ) ) . '</p>' : '';

		$meta_line = sprintf(
			/* translators: 1: reference number of the entry, 2: date and time of the submission. */
			esc_html__( 'Reference: %1$s — Date: %2$s', 'logicoo-form' ),
			esc_html( $reference ),
			esc_html( $formatted_date )
		);

		return '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>' . self::css() . '</style></head><body>'
			. $logo_html
			. '<h1>' . esc_html( $form_title ) . '</h1>'
			. $header_html
			. '<table class="lf-pdf-table">' . $rows_html . '</table>'
			. '<div class="lf-pdf-footer"><p>' . $meta_line . '</p>' . $footer_html . '</div>'
			. '</body></html>';
	}

	/**
	 * CSS interno del documento — `DejaVu Sans` (font bundlato con dompdf,
	 * non un font di sistema) per una copertura Unicode più ampia del
	 * default `sans-serif` (accenti/lettere non latine di base) — `[DA
	 * VERIFICARE]` per script non latini (cirillico/arabo/CJK), già
	 * annotato in `docs/ARCHITECTURE.md` §17, non bloccante per le 4 lingue
	 * già tradotte del plugin (nessuna usa script non latini).
	 *
	 * @return string
	 */
	private static function css(): string {
		return 'body{font-family:"DejaVu Sans",sans-serif;font-size:11pt;color:#222222;}'
			. 'h1{font-size:16pt;margin:0 0 12px;}'
			. '.lf-pdf-header-text{color:#555555;margin-bottom:16px;}'
			. 'table.lf-pdf-table{width:100%;border-collapse:collapse;}'
			. 'table.lf-pdf-table th,table.lf-pdf-table td{text-align:left;padding:6px 8px;border-bottom:1px solid #dddddd;vertical-align:top;}'
			. 'table.lf-pdf-table th{width:35%;font-weight:600;background:#f5f5f5;}'
			. 'table.lf-pdf-table th.lf-pdf-group{width:auto;background:#e8e8e8;text-transform:uppercase;font-size:11px;}'
			. 'table.lf-pdf-table th.lf-pdf-item{width:auto;background:#ffffff;border-bottom:2px solid #dddddd;}'
			. '.lf-pdf-footer{margin-top:20px;padding-top:8px;border-top:1px solid #dddddd;font-size:9pt;color:#777777;}';
	}
}
