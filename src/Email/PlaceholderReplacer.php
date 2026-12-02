<?php
/**
 * Sostituzione dei segnaposto nell'oggetto/corpo di una notifica email.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Email;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Fields\RepeaterField;
use LogicooForm\Form\FormStructure;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\Support\EntryDataKeys;
use LogicooForm\Entries\DateRanges;
use LogicooForm\Validation\Rules\DateCalendarRules;
use LogicooForm\Validation\Rules\DateFormatSupport;

/**
 * Sostituzione dei segnaposto nelle notifiche email: `{all_fields}` (dump
 * testuale di tutti i campi non esclusi, solo nel corpo), `{ref}` (numero
 * di riferimento della submission, consentito sia in oggetto sia in corpo),
 * `{ID_CAMPO}` (valore del singolo campo, un sotto-campo `text2col` incluso
 * tramite il proprio id indipendente).
 *
 * **RD-004** (`docs/SPECIFICATION.md` §15, `docs/ARCHITECTURE.md` §12.3):
 * `{summary}`, come `{all_fields}` ma raggruppato per pagina — anch'esso
 * esclusivo del corpo. Non sostituisce `{all_fields}`, che resta invariato.
 *
 * `{ID_CAMPO}`/`{ref}` sono supportati sia in oggetto sia in corpo — un
 * oggetto come "Nuova richiesta da {nome}" è un caso d'uso legittimo, senza
 * alcun costo architetturale aggiuntivo. `{all_fields}` resta esclusivo del
 * corpo (un dump completo dei campi non ha senso in una riga di oggetto).
 *
 * Nel corpo (HTML) ogni valore sostituito è sempre passato da `esc_html()` prima
 * dell'inserimento (i valori provengono da dati inviati dal visitatore del
 * form, già ripuliti da tag HTML in `Fields\AbstractField::sanitize_value()`
 * al momento della submission — questa è una seconda linea di difesa, non
 * l'unica); il *template* (oggetto/corpo) è invece contenuto
 * scritto dall'amministratore nel builder, già filtrato con `wp_kses_post()`
 * al salvataggio (`NotificationRepository::normalize_notification()`) — non
 * viene mai ri-escapato qui, altrimenti il markup HTML legittimo
 * dell'amministratore verrebbe visualizzato come testo letterale.
 *
 * **RP-015/RP-016**: un gruppo ripetibile appare con la sua etichetta e una sezione per riga (titolo della riga, poi
 * "Etichetta: valore" per ogni figlio salvato, poi il subtotale). `{id_gruppo}` stampa le stesse sezioni,
 * `{id_gruppo:count}` il numero di righe, `{id_gruppo:N:id_campo}` il valore di un figlio nella riga N (da 1; vuoto se
 * la riga non esiste).
 *
 * L'oggetto (M-07) è un'intestazione di testo semplice, non HTML: i valori entrano letterali
 * (`D'Angelo`, `Rossi & Figli`, mai `D&#039;Angelo`) e ridotti a una riga (`replace_subject()`).
 */
final class PlaceholderReplacer {

	/**
	 * Voci lette dal filtro `logicoo_form_placeholders` per ogni testo.
	 */
	private const MAX_ADDON_PLACEHOLDERS = 100;

	/**
	 * Costruisce la mappa dei valori sostituibili, indicizzata per id di
	 * campo — **appiattendo** i sotto-campi `text2col` sotto il proprio id
	 * indipendente (`sub.id`) — ogni sotto-campo genera una propria chiave,
	 * indipendente dal campo padre: a differenza
	 * di `Submission\EntryDataCollector::collect()` (che salva
	 * il valore di un `text2col` come un unico array annidato sotto l'id del
	 * campo padre), qui
	 * ogni sotto-campo deve restare raggiungibile dal proprio placeholder
	 * `{sub_id}` indipendente — da cui la necessità di questo adattamento di
	 * forma, non una duplicazione della whitelist di sicurezza (che resta
	 * `ServerValidationPipeline::flatten_fields()`, unica fonte per sapere
	 * quali id sono legittimi).
	 *
	 * @param array<string, array<string, mixed>> $fields_by_id Campi di primo livello noti, indicizzati per id (`ServerValidationPipeline::flatten_fields()`).
	 * @param array<string, mixed>                $entry_data   Dati salvati della submission (`EntryDataCollector::collect()`).
	 * @param array<string, string>               $field_pages  Mappa id campo => titolo di pagina risolto (`resolve_page_titles()`), per RD-004. Vuoto se non fornita — `'page'` resta una stringa vuota per ogni voce, comportamento invariato per chi non la consuma.
	 * **`present`** (M-05): `false` per un campo assente da `$entry_data` (nascosto dalla
	 * logica condizionale al momento dell'invio). La voce resta, con valore vuoto, così il
	 * suo segnaposto `{id}` viene sostituito con niente; `{all_fields}`, `{summary}` e il PDF
	 * la saltano, invece di mostrare una riga vuota.
	 *
	 * **`accessory`** (AP-002): presente solo se il tipo ha salvato un'informazione accessoria (`label`/`value`);
	 * `{all_fields}`, `{summary}` e il PDF la stampano dopo il campo, `{id}` usa solo `value`.
	 *
	 * **`rows`** (RP-015): solo per un gruppo ripetibile, le sezioni per riga (`group_rows()`). Le voci `{G}:count` e
	 * `{G}:{N}:{C}` servono solo ai segnaposto: hanno `placeholder_only` e i dump e il PDF le saltano.
	 *
	 * @param array<string, string>               $stored_ranges Date ISO degli intervalli salvate con la risposta (`Entries\DateRanges::for_entry()`); senza, si ricavano dal valore.
	 * @return array<string, array{label: string, value: string, page: string, present: bool, accessory?: array{label: string, value: string}, rows?: array<int, array<string, mixed>>, placeholder_only?: bool}>
	 */
	public static function build_context( array $fields_by_id, array $entry_data, array $field_pages = array(), array $stored_ranges = array() ): array {
		$context   = array();
		$accessory = EntryDataKeys::split( $entry_data )['accessory'];

		foreach ( $fields_by_id as $field_id => $field ) {
			$type    = (string) ( $field['type'] ?? '' );
			$present = array_key_exists( $field_id, $entry_data );

			if ( in_array( $type, array( 'section', 'html' ), true ) || ! empty( $field['exclude_from_data'] ) ) {
				continue;
			}

			if ( RepeaterField::TYPE === $type ) {
				$page = (string) ( $field_pages[ $field_id ] ?? '' );
				$rows = $present ? self::group_rows( $field, $entry_data[ $field_id ], $accessory ) : array();

				$context[ $field_id ] = array(
					'label'   => (string) ( $field['label'] ?? '' ),
					'value'   => self::rows_text( $rows ),
					'page'    => $page,
					'present' => $present,
					'rows'    => $rows,
				);

				$context[ $field_id . ':count' ] = array(
					'label'            => '',
					'value'            => (string) count( $rows ),
					'page'             => $page,
					'present'          => $present,
					'placeholder_only' => true,
				);

				foreach ( $rows as $index => $row ) {
					foreach ( $row['fields'] as $child ) {
						$context[ $field_id . ':' . ( $index + 1 ) . ':' . $child['id'] ] = array(
							'label'            => $child['label'],
							'value'            => $child['value'],
							'page'             => $page,
							'present'          => true,
							'placeholder_only' => true,
						);
					}
				}

				continue;
			}

			if ( 'text2col' === $type ) {
				$sub_values = (array) ( $entry_data[ $field_id ] ?? array() );
				$page       = (string) ( $field_pages[ $field_id ] ?? '' );

				foreach ( (array) ( $field['sub'] ?? array() ) as $sub ) {
					$sub_id = (string) ( $sub['id'] ?? '' );

					if ( '' === $sub_id || ! empty( $sub['exclude_from_data'] ) ) {
						continue;
					}

					$context[ $sub_id ] = array(
						'label'   => (string) ( $sub['label'] ?? '' ),
						'value'   => (string) ( $sub_values[ $sub_id ] ?? '' ),
						'page'    => $page,
						'present' => $present,
					);
				}

				continue;
			}

			$context[ $field_id ] = array(
				'label'   => (string) ( $field['label'] ?? '' ),
				'value'   => self::format_value( $type, $entry_data[ $field_id ] ?? '' ),
				'page'    => (string) ( $field_pages[ $field_id ] ?? '' ),
				'present' => $present,
			);

			if ( $present && isset( $accessory[ $field_id ] ) ) {
				$context[ $field_id ]['accessory'] = $accessory[ $field_id ];
			}

			// BK-008: `{id:start}` e `{id:end}` di un intervallo di date, nel formato attuale del campo, dalle date ISO
			// salvate con la risposta (indipendenti da un cambio di formato) o, in mancanza, ricavate dal valore.
			if ( 'datemanual' === $type && DateCalendarRules::is_range( $field ) ) {
				$dates  = $present ? DateRanges::resolve( $stored_ranges, (string) $field_id, (string) $entry_data[ $field_id ], $field ) : null;
				$format = DateFormatSupport::normalize( (string) ( $field['date_format'] ?? '' ) );

				foreach ( array( 'start', 'end' ) as $part ) {
					$context[ $field_id . ':' . $part ] = array(
						'label'            => '',
						'value'            => null === $dates ? '' : DateCalendarRules::display( $dates[ $part ], $format ),
						'page'             => (string) ( $field_pages[ $field_id ] ?? '' ),
						'present'          => $present,
						'placeholder_only' => true,
					);
				}
			}
		}

		// QC-004 — risultati degli addon come segnaposto `{addon:slug:chiave}` (attivi anche con l'addon spento) e come
		// valori per le condizioni delle notifiche; non entrano in `{all_fields}`/`{summary}` né fra i campi del PDF.
		foreach ( EntryDataKeys::split( $entry_data )['results'] as $addon => $items ) {
			foreach ( $items as $key => $item ) {
				$context[ self::result_id( (string) $addon, (string) $key ) ] = array(
					'label'            => $item['label'],
					'value'            => $item['value'],
					'page'             => '',
					'present'          => true,
					'placeholder_only' => true,
					'result'           => true,
				);
			}
		}

		return $context;
	}

	/**
	 * Id di un risultato di un addon nel contesto e nelle condizioni delle notifiche: `addon:{slug}:{chiave}`.
	 *
	 * @param string $addon Slug dell'addon.
	 * @param string $key   Chiave del risultato.
	 * @return string
	 */
	public static function result_id( string $addon, string $key ): string {
		return 'addon:' . $addon . ':' . $key;
	}

	/**
	 * QC-007 (`docs/ARCHITECTURE.md` §34.3) — segnaposto degli addon per un testo, già pronti per quel contesto:
	 * `{addon:slug:chiave}` dei risultati salvati (attivi anche con l'addon spento) più le voci del filtro
	 * `logicoo_form_placeholders`. Nome `[a-z][a-z0-9_]*` con al più un suffisso `:[a-z0-9_-]+`; mai `ref`, `all_fields`,
	 * `summary`, `entry_status` né l'id di un campo del form (vince il campo). Valore in testo con `esc_html()` (nell'oggetto: testo su
	 * una riga); HTML con `wp_kses_post()` solo se l'addon lo chiede e il contesto lo ammette (`email_body`, `message`,
	 * `pdf`). Va applicato insieme ai valori dei campi, in un solo `strtr()`: un valore digitato dal visitatore non
	 * diventa mai un segnaposto di un addon.
	 *
	 * @since 1.4.0
	 *
	 * @param int                  $form_id    Id del form.
	 * @param array<string, mixed> $entry_data Dati salvati della risposta.
	 * @param string               $where      `email_subject`, `email_body`, `message` o `pdf`.
	 * @param string[]             $field_ids  Id dei campi del form.
	 * @param int                  $entry_id   Id della risposta per `{entry_status}` (BK-035, dal core 1.8.0), 0 = nessuna.
	 * @return array<string, string> `{nome}` => testo sostitutivo.
	 */
	public static function addon_replacements( int $form_id, array $entry_data, string $where, array $field_ids, int $entry_id = 0 ): array {
		$map = array();

		// BK-035 — stato effettivo della risposta nella lingua del sito al momento della scrittura (anche senza gli stati
		// accesi: "Confirmed", o "Pending" se un addon la tiene in attesa); vuoto senza una risposta salvata.
		$map['{entry_status}'] = $entry_id > 0 ? self::addon_text( \LogicooForm\Entries\EntryStatus::label( \LogicooForm\Entries\EntryStatus::get( $entry_id ) ), false, $where ) : '';

		foreach ( EntryDataKeys::split( $entry_data )['results'] as $addon => $items ) {
			foreach ( $items as $key => $item ) {
				$map[ '{' . self::result_id( (string) $addon, (string) $key ) . '}' ] = self::addon_text( (string) $item['value'], false, $where );
			}
		}

		/**
		 * Segnaposto di un addon per un testo della risposta (QC-007).
		 *
		 * @since 1.4.0
		 *
		 * @param array<string, array{value: string, html?: bool}> $placeholders Voci `nome => { value, html }` (vuoto).
		 * @param int                                              $form_id      Id del form.
		 * @param array<string, mixed>                             $entry_data   Dati salvati, risultati compresi.
		 * @param string                                           $where        `email_subject`, `email_body`, `message` o `pdf`.
		 */
		$placeholders = apply_filters( 'logicoo_form_placeholders', array(), $form_id, $entry_data, $where );

		if ( ! is_array( $placeholders ) ) {
			return $map;
		}

		return array_merge( $map, self::extra_replacements( $placeholders, $where, $field_ids ) );
	}

	/**
	 * Voci `nome => { value, html? }` di un addon (filtro QC-007 o `$extra` di `EntryPlaceholders::render()`, UR-C3)
	 * tradotte in `{nome}` => testo, con le regole di nome e di escape di QC-007: un nome riservato (`ref`, `all_fields`,
	 * `summary`, `entry_status`, id di un campo) o non valido è scartato; al massimo 100 voci. Interno al core.
	 *
	 * @param array<mixed>  $placeholders Voci dell'addon.
	 * @param string        $where        `email_subject`, `email_body`, `message` o `pdf`.
	 * @param array<string> $field_ids    Id dei campi del form.
	 * @return array<string, string>
	 */
	public static function extra_replacements( array $placeholders, string $where, array $field_ids ): array {
		$map      = array();
		$reserved = array_fill_keys( array_merge( array( 'ref', 'all_fields', 'summary', 'entry_status' ), array_map( 'strval', $field_ids ) ), true );
		$html_ok  = in_array( $where, array( 'email_body', 'message', 'pdf' ), true );

		foreach ( array_slice( $placeholders, 0, self::MAX_ADDON_PLACEHOLDERS, true ) as $name => $entry ) {
			if ( ! is_string( $name ) || 1 !== preg_match( '/^[a-z][a-z0-9_]*(:[a-z0-9_-]+)?$/', $name ) || isset( $reserved[ $name ] ) || ! is_array( $entry ) || ! isset( $entry['value'] ) || ! is_scalar( $entry['value'] ) ) {
				continue;
			}

			$map[ '{' . $name . '}' ] = self::addon_text( (string) $entry['value'], $html_ok && true === ( $entry['html'] ?? false ), $where );
		}

		return $map;
	}

	/**
	 * @param string $value Valore dell'addon.
	 * @param bool   $html  Se è HTML ammesso.
	 * @param string $where Contesto.
	 * @return string
	 */
	private static function addon_text( string $value, bool $html, string $where ): string {
		if ( 'email_subject' === $where ) {
			return self::single_line( wp_strip_all_tags( $value ) );
		}

		return $html ? wp_kses_post( $value ) : esc_html( $value );
	}

	/**
	 * Mappa `id campo di primo livello (sotto-campi text2col inclusi, sotto
	 * il titolo di pagina del campo padre) => titolo di pagina risolto` —
	 * condivisa da RD-003 (`Database\EntryDataFormatter`) e RD-004 (qui
	 * stesso), un solo punto di calcolo (`docs/ARCHITECTURE.md` §12.1).
	 *
	 * Vive qui e non in `Form\FormStructure`, che è priva di dipendenze
	 * WordPress eccetto `to_json()`: il fallback "Pagina N" richiede `__()`.
	 * `Database\EntryDataFormatter` già importa questa classe (per
	 * `format_value()`), quindi la dipendenza non è nuova.
	 *
	 * Una pagina senza titolo esplicito (`title === ''`) produce un titolo di
	 * fallback "Pagina N" (1-based), mai una stringa vuota come intestazione
	 * di gruppo per chi consuma questa mappa.
	 *
	 * @param FormStructure $structure Struttura del formulario.
	 * @return array<string, string>
	 */
	public static function resolve_page_titles( FormStructure $structure ): array {
		$titles = array();

		foreach ( $structure->pages() as $index => $page ) {
			$title = trim( (string) ( $page['title'] ?? '' ) );

			if ( '' === $title ) {
				/* translators: %d: page number, starting from 1. */
				$title = sprintf( __( 'Page %d', 'logicoo-form' ), $index + 1 );
			}

			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				$field_id = (string) ( $field['id'] ?? '' );

				if ( '' === $field_id ) {
					continue;
				}

				$titles[ $field_id ] = $title;

				if ( 'text2col' === ( $field['type'] ?? '' ) ) {
					foreach ( (array) ( $field['sub'] ?? array() ) as $sub ) {
						$sub_id = (string) ( $sub['id'] ?? '' );

						if ( '' !== $sub_id ) {
							$titles[ $sub_id ] = $title;
						}
					}
				}
			}
		}

		return $titles;
	}

	/**
	 * Pubblico perché riusato da `Admin\Pages\EntriesPage` per la modale di
	 * dettaglio di una risposta
	 * (stesso bisogno — un valore salvato, anche per un campo `file` o non
	 * più presente nella struttura corrente, come stringa leggibile — non
	 * duplicato in due punti). Un `$type` sconosciuto/vuoto (campo orfano,
	 * eliminato dal builder dopo la submission) ricade semplicemente nel ramo
	 * generico scalare/array, mai in quello `file`.
	 *
	 * @param string $type  Tipo di campo.
	 * @param mixed  $value Valore salvato per quel campo.
	 * @return string
	 */
	public static function format_value( string $type, $value ): string {
		if ( 'file' === $type ) {
			$names = array_map(
				static function ( $file ): string {
					return is_array( $file ) ? (string) ( $file['name'] ?? '' ) : '';
				},
				(array) $value
			);

			return implode( ', ', array_filter( $names ) );
		}

		/*
		 * `signature` (SG-XXX): il valore salvato è un
		 * riferimento `{'path': ...}` a un file nello storage protetto
		 * (`Storage\ProtectedFileStorage`), mai il binario. Questo metodo
		 * resta il formato usato per il CSV e per il placeholder
		 * `{ID_CAMPO}` nel corpo di una notifica email — un breve testo
		 * indicativo è la sola rappresentazione sensata in un contesto
		 * puramente testuale, mai un URL (protetto, quindi inutile per un
		 * destinatario email) o l'immagine incorporata. La vista admin
		 * dedicata (`Admin\Pages\EntriesPage::render_row()`) sostituisce
		 * questo valore con un vero URL di download solo per il proprio
		 * payload JSON, dopo aver già chiamato questo metodo qui.
		 */
		if ( 'signature' === $type ) {
			$path = is_array( $value ) ? (string) ( $value['path'] ?? '' ) : '';

			return '' !== $path ? __( 'Signature attached', 'logicoo-form' ) : '';
		}

		if ( is_array( $value ) ) {
			// Un valore annidato non diventa mai "Array" (un gruppo ripetibile ha la propria resa: `group_rows()`).
			return implode(
				', ',
				array_map(
					static function ( $item ): string {
						return is_array( $item ) ? self::format_value( '', $item ) : (string) $item;
					},
					$value
				)
			);
		}

		return (string) $value;
	}

	/**
	 * Sostituisce i segnaposto nel corpo HTML (per l'oggetto: `replace_subject()`).
	 *
	 * @param string                                             $template  Corpo, come salvato dall'amministratore.
	 * @param array<string, array{label: string, value: string}> $context   Valori (`build_context()`).
	 * @param string                                             $reference Numero di riferimento della submission.
	 * @param bool                                               $allow_all_fields Se sostituire anche `{all_fields}` e `{summary}`.
	 * @param array<string, string>                              $addon     Segnaposto degli addon (`addon_replacements()`), prevalgono a parità di nome.
	 * @return string
	 */
	public function replace( string $template, array $context, string $reference, bool $allow_all_fields, array $addon = array() ): string {
		$map = array();

		foreach ( $context as $field_id => $entry ) {
			$map[ '{' . $field_id . '}' ] = esc_html( $entry['value'] );
		}

		if ( $allow_all_fields ) {
			if ( false !== strpos( $template, '{all_fields}' ) ) {
				$map['{all_fields}'] = self::all_fields_dump( $context );
			}

			if ( false !== strpos( $template, '{summary}' ) ) {
				$map['{summary}'] = self::grouped_summary_dump( $context );
			}
		}

		$map['{ref}'] = esc_html( $reference );

		return self::replace_once( $template, $context, array_merge( $map, $addon ) );
	}

	/**
	 * Sostituisce i segnaposto nell'oggetto (M-07): valori letterali, senza entità HTML, e ogni
	 * ritorno a capo o tabulazione di un valore ridotto a uno spazio (l'oggetto è una sola riga di
	 * intestazione). `{all_fields}` e `{summary}` non si sostituiscono nell'oggetto.
	 *
	 * @param string                                             $template  Oggetto, come salvato dall'amministratore.
	 * @param array<string, array{label: string, value: string}> $context   Valori (`build_context()`).
	 * @param string                                             $reference Numero di riferimento della submission.
	 * @param array<string, string>                              $addon     Segnaposto degli addon (`addon_replacements()`), prevalgono a parità di nome.
	 * @return string
	 */
	public function replace_subject( string $template, array $context, string $reference, array $addon = array() ): string {
		$map = array();

		foreach ( $context as $field_id => $entry ) {
			$map[ '{' . $field_id . '}' ] = self::single_line( $entry['value'] );
		}

		$map['{ref}'] = self::single_line( $reference );

		return self::replace_once( $template, $context, array_merge( $map, $addon ) );
	}

	/**
	 * QC-SEC-1: tutti i segnaposto in un solo passaggio (`strtr()`), così un valore che contiene a sua volta un
	 * `{id}` (digitato dal visitatore, in un dump o in un segnaposto di un addon) resta testo e non viene mai espanso.
	 * A parità di nome vince l'ultima voce di `$map`. Un segnaposto `{G:N:C}` di un gruppo noto presente nel modello
	 * ma senza valore (riga N assente, o campo non salvato in quella riga) diventa vuoto (RP-016).
	 *
	 * @param string                              $template Modello dell'amministratore.
	 * @param array<string, array<string, mixed>> $context  Valori (`build_context()`).
	 * @param array<string, string>               $map      `{nome}` => testo già pronto per il contesto.
	 * @return string
	 */
	private static function replace_once( string $template, array $context, array $map ): string {
		foreach ( $context as $field_id => $entry ) {
			if ( isset( $entry['rows'] ) && false !== strpos( $template, '{' . $field_id . ':' ) && preg_match_all( '/\{' . preg_quote( (string) $field_id, '/' ) . ':\d+:[A-Za-z0-9_-]+\}/', $template, $matches ) ) {
				foreach ( $matches[0] as $placeholder ) {
					if ( ! isset( $map[ $placeholder ] ) ) {
						$map[ $placeholder ] = '';
					}
				}
			}
		}

		return strtr( $template, $map );
	}

	/**
	 * Sezioni di un gruppo ripetibile (RP-015): per ogni riga salvata il titolo, i figli presenti nella riga nell'ordine
	 * del form (Due colonne espanso nei sotto-campi; esclusi dai dati, Sezione e HTML saltati), il valore formattato per
	 * tipo (mai i nomi interni dei file), l'informazione accessoria (`C__{n}`) e il subtotale.
	 *
	 * @param array<string, mixed>                               $group     Configurazione del gruppo.
	 * @param mixed                                              $value     Valore salvato (lista di righe).
	 * @param array<string, array{label: string, value: string}> $accessory Informazioni accessorie della risposta.
	 * @return array<int, array{title: string, fields: array<int, array<string, mixed>>, subtotal: string}>
	 */
	public static function group_rows( array $group, $value, array $accessory = array() ): array {
		$children = RepeaterExpander::children( $group );
		$sections = array();

		foreach ( array_values( is_array( $value ) ? $value : array() ) as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$number = $index + 1;
			$fields = array();

			foreach ( $children as $child ) {
				$child_id = (string) $child['id'];
				$type     = (string) ( $child['type'] ?? '' );

				if ( ! array_key_exists( $child_id, $row ) || in_array( $type, array( 'section', 'html' ), true ) || ! empty( $child['exclude_from_data'] ) ) {
					continue;
				}

				if ( 'text2col' === $type ) {
					$sub_values = (array) $row[ $child_id ];

					foreach ( (array) ( $child['sub'] ?? array() ) as $sub ) {
						$sub_id = (string) ( $sub['id'] ?? '' );

						if ( '' !== $sub_id && empty( $sub['exclude_from_data'] ) ) {
							$fields[] = array(
								'id'    => $sub_id,
								'label' => (string) ( $sub['label'] ?? '' ),
								'value' => self::format_value( 'text', $sub_values[ $sub_id ] ?? '' ),
								'type'  => 'text',
								'raw'   => $sub_values[ $sub_id ] ?? '',
							);
						}
					}

					continue;
				}

				$item = array(
					'id'    => $child_id,
					'label' => (string) ( $child['label'] ?? '' ),
					'value' => self::format_value( $type, $row[ $child_id ] ),
					'type'  => $type,
					'raw'   => $row[ $child_id ],
				);

				if ( isset( $accessory[ $child_id . '__' . $number ] ) ) {
					$item['accessory'] = $accessory[ $child_id . '__' . $number ];
				}

				$fields[] = $item;
			}

			$sections[] = array(
				'title'    => RepeaterExpander::row_label( $group, $children, $row, $number ),
				'fields'   => $fields,
				'subtotal' => isset( $row[ EntryDataKeys::SUBTOTAL ] ) && is_scalar( $row[ EntryDataKeys::SUBTOTAL ] ) ? (string) $row[ EntryDataKeys::SUBTOTAL ] : '',
			);
		}

		return $sections;
	}

	/**
	 * Testo delle sezioni di un gruppo, senza escape: righe separate da una riga vuota (valore di `{G}`).
	 *
	 * @param array<int, array<string, mixed>> $rows Sezioni (`group_rows()`).
	 * @return string
	 */
	private static function rows_text( array $rows ): string {
		return implode( "\n\n", array_map( array( self::class, 'row_lines_text' ), $rows ) );
	}

	/**
	 * @param array<string, mixed> $row Sezione di una riga (`group_rows()`).
	 * @return string Titolo, "Etichetta: valore" per figlio e subtotale, una riga ciascuno, senza escape.
	 */
	private static function row_lines_text( array $row ): string {
		$lines = array( $row['title'] );

		foreach ( $row['fields'] as $field ) {
			$lines[] = self::label_value( (string) $field['label'], (string) $field['value'] );

			if ( isset( $field['accessory'] ) ) {
				$lines[] = self::label_value( self::accessory_label( $field ), (string) $field['accessory']['value'] );
			}
		}

		if ( '' !== $row['subtotal'] ) {
			$lines[] = self::label_value( __( 'Subtotal', 'logicoo-form' ), (string) $row['subtotal'] );
		}

		return implode( "\n", $lines );
	}

	/**
	 * Gruppo nei dump (RP-015): l'etichetta, poi una sezione per riga separata da una riga vuota, già con escape.
	 *
	 * @param array<string, mixed> $entry Voce di `build_context()` con `rows`.
	 * @return string
	 */
	private static function group_dump( array $entry ): string {
		$parts = array( esc_html( $entry['label'] ) . ':' );

		foreach ( $entry['rows'] as $row ) {
			$parts[] = esc_html( self::row_lines_text( $row ) );
		}

		return implode( "\n\n", $parts );
	}

	/**
	 * @param string $value Valore di un campo.
	 * @return string
	 */
	private static function single_line( string $value ): string {
		return trim( (string) preg_replace( '/[\r\n\t\x{2028}\x{2029}]+/u', ' ', $value ) );
	}

	/**
	 * Una riga "Etichetta: valore" per campo, separate da newline letterali —
	 * **non** ancora convertite in `<br>` qui: `NotificationMailer::send()`
	 * applica `nl2br()` una sola volta all'intero corpo dopo la sostituzione
	 * di tutti i segnaposto, così sia questo dump sia gli eventuali "a capo"
	 * digitati manualmente dall'amministratore nel corpo del messaggio
	 * (`<textarea>` di testo semplice) vengono convertiti
	 * insieme in un solo passaggio — evita una doppia conversione se
	 * applicata anche qui.
	 *
	 * @param array<string, array{label: string, value: string}> $context Valori (`build_context()`).
	 * @return string
	 */
	private static function all_fields_dump( array $context ): string {
		$lines = array();

		foreach ( $context as $entry ) {
			if ( false === ( $entry['present'] ?? true ) || ! empty( $entry['placeholder_only'] ) ) {
				continue;
			}

			if ( isset( $entry['rows'] ) ) {
				$lines[] = self::group_dump( $entry );
				continue;
			}

			$lines[] = esc_html( self::label_value( (string) $entry['label'], (string) $entry['value'] ) );

			if ( isset( $entry['accessory'] ) ) {
				$lines[] = self::accessory_line( $entry );
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * Come `all_fields_dump()`, ma raggruppato per pagina (RD-004): ogni
	 * gruppo apre con il titolo di pagina già risolto (`'page'` in ogni voce
	 * di `$context`, da `resolve_page_titles()`) seguito dalle stesse righe
	 * "Etichetta: valore" di quel gruppo. Una voce senza pagina risolta
	 * (campo eliminato dal builder dopo la submission, mai perso
	 * silenziosamente) confluisce in un gruppo finale dedicato. Stesso formato testo semplice di `{all_fields}`,
	 * stessa gestione degli "a capo" (nessuna conversione `<br>` qui — vedi
	 * commento su `all_fields_dump()`).
	 *
	 * @param array<string, array{label: string, value: string, page?: string}> $context Valori (`build_context()`).
	 * @return string
	 */
	private static function grouped_summary_dump( array $context ): string {
		$groups = array();

		foreach ( $context as $entry ) {
			if ( false === ( $entry['present'] ?? true ) || ! empty( $entry['placeholder_only'] ) ) {
				continue;
			}

			$page = '' !== ( $entry['page'] ?? '' ) ? $entry['page'] : __( 'Other fields', 'logicoo-form' );

			if ( isset( $entry['rows'] ) ) {
				$groups[ $page ][] = self::group_dump( $entry );
				continue;
			}

			$groups[ $page ][] = esc_html( self::label_value( (string) $entry['label'], (string) $entry['value'] ) );

			if ( isset( $entry['accessory'] ) ) {
				$groups[ $page ][] = self::accessory_line( $entry );
			}
		}

		$lines = array();

		foreach ( $groups as $page => $rows ) {
			$lines[] = esc_html( $page );
			$lines   = array_merge( $lines, $rows );
			$lines[] = '';
		}

		return trim( implode( "\n", $lines ) );
	}

	/**
	 * Riga di testo dell'informazione accessoria di un campo (AP-002), già con escape.
	 *
	 * @param array<string, mixed> $entry Voce di `build_context()` con la chiave `accessory`.
	 * @return string
	 */
	private static function accessory_line( array $entry ): string {
		return esc_html( self::label_value( self::accessory_label( $entry ), (string) $entry['accessory']['value'] ) );
	}

	/**
	 * ML-008 (M5) — riga "Etichetta: valore" di `{all_fields}` e `{summary}` composta con una frase traducibile, così
	 * ogni lingua usa la propria tipografia (in francese "Libellé : valeur"); senza escape.
	 *
	 * @param string $label Etichetta.
	 * @param string $value Valore.
	 * @return string
	 */
	private static function label_value( string $label, string $value ): string {
		/* translators: 1: label of a field, 2: its value, one line of the list of answers in an email. */
		return sprintf( __( '%1$s: %2$s', 'logicoo-form' ), $label, $value );
	}

	/**
	 * Etichetta "{etichetta del campo} ({label})" dell'informazione accessoria, la stessa di
	 * `Database\EntryDataFormatter::build_detail_rows()`.
	 *
	 * @param array<string, mixed> $entry Voce di `build_context()` con la chiave `accessory`.
	 * @return string
	 */
	public static function accessory_label( array $entry ): string {
		/* translators: 1: field label, 2: label of the extra information saved with the field. */
		return sprintf( __( '%1$s (%2$s)', 'logicoo-form' ), $entry['label'], $entry['accessory']['label'] );
	}
}
