<?php
/**
 * Risultati calcolati dagli addon per un invio (QC-004).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Email\PlaceholderReplacer;
use LogicooForm\Entries\EntryReader;
use LogicooForm\Form\FormFeatures;
use LogicooForm\Logging\Logger;
use LogicooForm\Support\EntryDataKeys;

/**
 * Raccoglie i risultati degli addon con il filtro `logicoo_form_entry_results` e li riduce alla forma salvata in
 * `entry_data['_results']` (`Support\EntryDataKeys::RESULTS`, docs/ARCHITECTURE.md §34.2-34.3): solo funzioni accese
 * nel form, chiavi e lunghezze limitate, testo semplice. Un risultato malformato si scarta con una riga nel registro;
 * l'invio prosegue.
 */
final class EntryResults {

	/**
	 * Chiavi al massimo per addon.
	 *
	 * @var int
	 */
	public const MAX_KEYS = 40;

	/**
	 * Lunghezza massima dell'etichetta, in caratteri.
	 *
	 * @var int
	 */
	public const MAX_LABEL_CHARS = 200;

	/**
	 * Lunghezza massima del valore, in caratteri.
	 *
	 * @var int
	 */
	public const MAX_VALUE_CHARS = 1000;

	/**
	 * Formato di una chiave.
	 *
	 * @var string
	 */
	public const KEY_PATTERN = '/^[a-z0-9_]{1,32}$/';

	/**
	 * @param int                  $form_id Id del form.
	 * @param array<string, mixed> $context `entry_data` (forma a righe, senza chiavi riservate), `fields_by_id`
	 *                                      (campi della struttura), `visible_ids` (id visibili, righe dei gruppi
	 *                                      comprese), `request` (`SubmissionRequest`).
	 * @return array<string, array<string, array{label: string, value: string}>> Vuoto se nessun addon dà risultati.
	 */
	public static function collect( int $form_id, array $context ): array {
		/**
		 * Risultati di un addon per questo invio (QC-004), calcolati sul server dai valori già validati.
		 *
		 * @param array<string, mixed> $results `{ slug: [ { key, label, value }, … ] }`; lo slug è l'id della funzione
		 *                                      dell'addon (`logicoo_form_features`), che deve essere accesa nel form.
		 * @param int                  $form_id Id del form.
		 * @param array<string, mixed> $context Vedi sopra.
		 */
		// ML-005 (1.11.0) — i risultati si salvano con la risposta: etichette nella lingua del sito, come i valori dei
		// campi, qualunque sia la lingua del visitatore. Le email li mostrano poi nella loro lingua (`shown_in()`).
		$raw = \LogicooForm\I18n\Locale::run_in(
			\LogicooForm\I18n\Locale::site(),
			static function () use ( $form_id, $context ) {
				return apply_filters( 'logicoo_form_entry_results', array(), $form_id, $context );
			}
		);

		if ( ! is_array( $raw ) ) {
			self::log( $form_id, 'the filter did not return an array' );

			return array();
		}

		$results = array();

		foreach ( $raw as $addon => $items ) {
			// Una funzione spenta in questo form non salva nulla, senza righe nel registro a ogni invio.
			if ( ! is_string( $addon ) || ! FormFeatures::is_enabled( $form_id, $addon ) ) {
				continue;
			}

			$clean = self::items( is_array( $items ) ? $items : array() );

			if ( null === $clean ) {
				self::log( $form_id, sprintf( 'the results of %s are not valid and were ignored', $addon ) );
				continue;
			}

			if ( array() !== $clean ) {
				$results[ $addon ] = $clean;
			}
		}

		return $results;
	}

	/**
	 * UR-C9: dati di `logicoo_form_after_submission` con i risultati attuali della risposta salvata, compresi quelli che
	 * un addon ha aggiunto con `EntryWriter::add_results()` dopo il salvataggio (priorità 6–8, prima di PDF e notifiche).
	 * I valori dei campi restano quelli dell'invio; senza una risposta salvata (`disable_storage`) i dati non cambiano.
	 *
	 * @param int                  $entry_id   Id della risposta, `0` se non salvata.
	 * @param array<string, mixed> $entry_data Dati passati all'hook.
	 * @return array<string, mixed>
	 */
	public static function with_saved( int $entry_id, array $entry_data ): array {
		$entry = $entry_id > 0 ? EntryReader::get( $entry_id ) : null;

		if ( null === $entry ) {
			return $entry_data;
		}

		$saved = $entry['entry_data'][ EntryDataKeys::RESULTS ] ?? null;

		if ( is_array( $saved ) && array() !== $saved ) {
			$entry_data[ EntryDataKeys::RESULTS ] = $saved;
		}

		return $entry_data;
	}

	/**
	 * ML-006 (1.11.0) — risultati salvati (etichette nella lingua del sito) mostrati nella lingua in composizione: dentro
	 * un `Locale::run_in()` di una notifica in un'altra lingua, l'etichetta di ogni risultato si riprende dal catalogo
	 * dell'addon (`logicoo_form_result_keys`), calcolato in quella lingua. I valori restano quelli salvati.
	 *
	 * @param array<string, mixed> $entry_data Dati della risposta.
	 * @param int                  $form_id    Id del form.
	 * @return array<string, mixed>
	 */
	public static function shown_in( array $entry_data, int $form_id ): array {
		$locale  = \LogicooForm\I18n\Locale::composing();
		$results = $entry_data[ EntryDataKeys::RESULTS ] ?? null;

		if ( '' === $locale || \LogicooForm\I18n\Locale::site() === $locale || ! is_array( $results ) || array() === $results ) {
			return $entry_data;
		}

		$keys = apply_filters( 'logicoo_form_result_keys', array(), $form_id );

		foreach ( $results as $addon => $items ) {
			foreach ( is_array( $items ) ? $items : array() as $key => $item ) {
				$label = is_array( $keys ) ? ( $keys[ $addon ][ $key ] ?? null ) : null;

				if ( is_array( $item ) && is_string( $label ) && '' !== trim( $label ) ) {
					$entry_data[ EntryDataKeys::RESULTS ][ $addon ][ $key ]['label'] = sanitize_text_field( $label );
				}
			}
		}

		return $entry_data;
	}

	/**
	 * Risultati che gli addon accesi nel form dichiarano di poter salvare, per le condizioni delle notifiche (QC-004).
	 *
	 * @param int $form_id Id del form.
	 * @return array<int, array{id: string, label: string, type: string}> Id `addon:{slug}:{chiave}`, etichetta
	 *                                                                    "{funzione}: {risultato}".
	 */
	public static function catalogue( int $form_id ): array {
		/**
		 * Risultati che un addon può salvare in questo form (QC-004), per sceglierli nel builder.
		 *
		 * @param array<string, mixed> $keys    `{ slug: { chiave: etichetta } }`.
		 * @param int                  $form_id Id del form.
		 */
		$raw      = apply_filters( 'logicoo_form_result_keys', array(), $form_id );
		$features = FormFeatures::all();
		$entries  = array();

		foreach ( is_array( $raw ) ? $raw : array() as $addon => $keys ) {
			if ( ! is_string( $addon ) || ! isset( $features[ $addon ] ) || ! is_array( $keys ) || ! FormFeatures::is_enabled( $form_id, $addon ) ) {
				continue;
			}

			foreach ( array_slice( $keys, 0, self::MAX_KEYS, true ) as $key => $label ) {
				if ( ! is_string( $key ) || 1 !== preg_match( self::KEY_PATTERN, $key ) || ! is_string( $label ) ) {
					continue;
				}

				$entries[] = array(
					'id'    => PlaceholderReplacer::result_id( $addon, $key ),
					/* translators: 1: name of an add-on feature, 2: name of one of its results (for example "Quiz: Score"). */
					'label' => sprintf( __( '%1$s: %2$s', 'logicoo-form' ), $features[ $addon ]['label'], sanitize_text_field( $label ) ),
					'type'  => 'result',
				);
			}
		}

		return $entries;
	}

	/**
	 * Voci di un addon ridotte alla forma salvata, con le stesse regole del filtro (usato anche da
	 * `Entries\EntryWriter::add_results()`, WD-C6).
	 *
	 * @param array<mixed, mixed> $items Voci grezze `[ { key, label, value }, … ]`.
	 * @return array<string, array{label: string, value: string}>|null `null` se una voce non è valida.
	 */
	public static function normalize( array $items ): ?array {
		return self::items( $items );
	}

	/**
	 * @param array<mixed, mixed> $items Voci grezze di un addon.
	 * @return array<string, array{label: string, value: string}>|null `null` se una voce non è valida.
	 */
	private static function items( array $items ): ?array {
		if ( count( $items ) > self::MAX_KEYS ) {
			return null;
		}

		$clean = array();

		foreach ( $items as $item ) {
			$key   = is_array( $item ) ? ( $item['key'] ?? null ) : null;
			$label = is_array( $item ) ? ( $item['label'] ?? null ) : null;
			$value = is_array( $item ) ? self::value( $item['value'] ?? null ) : null;

			if ( ! is_string( $key ) || 1 !== preg_match( self::KEY_PATTERN, $key ) || isset( $clean[ $key ] ) || ! is_string( $label ) || null === $value ) {
				return null;
			}

			$clean[ $key ] = array(
				'label' => mb_substr( sanitize_text_field( $label ), 0, self::MAX_LABEL_CHARS ),
				'value' => mb_substr( sanitize_text_field( $value ), 0, self::MAX_VALUE_CHARS ),
			);
		}

		return $clean;
	}

	/**
	 * @param mixed $value Valore grezzo.
	 * @return string|null Stringa; numeri con il punto decimale; `null` se non è uno scalare ammesso.
	 */
	private static function value( $value ): ?string {
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}

		if ( is_int( $value ) ) {
			return (string) $value;
		}

		if ( is_float( $value ) ) {
			return is_finite( $value ) ? rtrim( rtrim( sprintf( '%.4F', $value ), '0' ), '.' ) : null;
		}

		return is_string( $value ) ? $value : null;
	}

	/**
	 * @param int    $form_id Id del form.
	 * @param string $reason  Motivo, senza valori dell'invio.
	 * @return void
	 */
	private static function log( int $form_id, string $reason ): void {
		Logger::warning( sprintf( 'Form #%1$d: add-on results were not saved: %2$s.', $form_id, $reason ) );
	}
}
