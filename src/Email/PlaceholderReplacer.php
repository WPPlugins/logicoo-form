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
	 * Costruisce la mappa dei valori sostituibili, indicizzata per id di
	 * campo — **appiattendo** i sotto-campi `text2col` sotto il proprio id
	 * indipendente (`sub.id`) — ogni sotto-campo genera una propria chiave,
	 * indipendente dal campo padre: a differenza
	 * di `Submission\SubmissionController::collect_entry_data()` (che salva
	 * il valore di un `text2col` come un unico array annidato sotto l'id del
	 * campo padre), qui
	 * ogni sotto-campo deve restare raggiungibile dal proprio placeholder
	 * `{sub_id}` indipendente — da cui la necessità di questo adattamento di
	 * forma, non una duplicazione della whitelist di sicurezza (che resta
	 * `ServerValidationPipeline::flatten_fields()`, unica fonte per sapere
	 * quali id sono legittimi).
	 *
	 * @param array<string, array<string, mixed>> $fields_by_id Campi di primo livello noti, indicizzati per id (`ServerValidationPipeline::flatten_fields()`).
	 * @param array<string, mixed>                $entry_data   Dati salvati della submission (`SubmissionController::collect_entry_data()`).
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
	 * @return array<string, array{label: string, value: string, page: string, present: bool, accessory?: array{label: string, value: string}, rows?: array<int, array<string, mixed>>, placeholder_only?: bool}>
	 */
	public static function build_context( array $fields_by_id, array $entry_data, array $field_pages = array() ): array {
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
		}

		return $context;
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
	 * @return string
	 */
	public function replace( string $template, array $context, string $reference, bool $allow_all_fields ): string {
		$replaced = str_replace( '{ref}', esc_html( $reference ), $template );

		if ( $allow_all_fields ) {
			$replaced = str_replace( '{all_fields}', self::all_fields_dump( $context ), $replaced );
			$replaced = str_replace( '{summary}', self::grouped_summary_dump( $context ), $replaced );
		}

		foreach ( $context as $field_id => $entry ) {
			$replaced = str_replace( '{' . $field_id . '}', esc_html( $entry['value'] ), $replaced );
		}

		return self::clear_missing_rows( $replaced, $context );
	}

	/**
	 * Sostituisce i segnaposto nell'oggetto (M-07): valori letterali, senza entità HTML, e ogni
	 * ritorno a capo o tabulazione di un valore ridotto a uno spazio (l'oggetto è una sola riga di
	 * intestazione). `{all_fields}` e `{summary}` non si sostituiscono nell'oggetto.
	 *
	 * @param string                                             $template  Oggetto, come salvato dall'amministratore.
	 * @param array<string, array{label: string, value: string}> $context   Valori (`build_context()`).
	 * @param string                                             $reference Numero di riferimento della submission.
	 * @return string
	 */
	public function replace_subject( string $template, array $context, string $reference ): string {
		$replaced = str_replace( '{ref}', self::single_line( $reference ), $template );

		foreach ( $context as $field_id => $entry ) {
			$replaced = str_replace( '{' . $field_id . '}', self::single_line( $entry['value'] ), $replaced );
		}

		return self::clear_missing_rows( $replaced, $context );
	}

	/**
	 * Un segnaposto `{G:N:C}` di un gruppo noto rimasto nel testo (riga N assente, o campo non salvato in quella riga)
	 * diventa vuoto (RP-016).
	 *
	 * @param string                              $text    Testo già sostituito.
	 * @param array<string, array<string, mixed>> $context Valori (`build_context()`).
	 * @return string
	 */
	private static function clear_missing_rows( string $text, array $context ): string {
		foreach ( $context as $field_id => $entry ) {
			if ( isset( $entry['rows'] ) && false !== strpos( $text, '{' . $field_id . ':' ) ) {
				$text = (string) preg_replace( '/\{' . preg_quote( (string) $field_id, '/' ) . ':\d+:[A-Za-z0-9_-]+\}/', '', $text );
			}
		}

		return $text;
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
			$lines[] = $field['label'] . ': ' . $field['value'];

			if ( isset( $field['accessory'] ) ) {
				$lines[] = self::accessory_label( $field ) . ': ' . $field['accessory']['value'];
			}
		}

		if ( '' !== $row['subtotal'] ) {
			$lines[] = __( 'Subtotal', 'logicoo-form' ) . ': ' . $row['subtotal'];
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

			$lines[] = esc_html( $entry['label'] ) . ': ' . esc_html( $entry['value'] );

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

			$groups[ $page ][] = esc_html( $entry['label'] ) . ': ' . esc_html( $entry['value'] );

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
		return esc_html( self::accessory_label( $entry ) ) . ': ' . esc_html( $entry['accessory']['value'] );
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
