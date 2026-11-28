<?php
/**
 * API pubblica di scrittura delle risposte da un addon (traccia WD, WD-C6).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Entries;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntryRepository;
use LogicooForm\Fields\RepeaterField;
use LogicooForm\Fields\SensitiveFields;
use LogicooForm\Fields\UnregisteredFields;
use LogicooForm\Form\FormFeatures;
use LogicooForm\Form\FormRepository;
use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\Pdf\PdfGenerator;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Submission\EntryDataCollector;
use LogicooForm\Submission\EntryResults;
use LogicooForm\Submission\ExtraInputs;
use LogicooForm\Submission\ReferenceNumberGenerator;
use LogicooForm\Submission\SubmissionController;
use LogicooForm\Submission\SubmissionRequest;
use LogicooForm\Submission\SubmissionState;
use LogicooForm\Places\Booking;
use LogicooForm\Submission\VisibleFields;
use LogicooForm\Support\EntryDataKeys;
use LogicooForm\Validation\ServerValidationPipeline;

/**
 * Crea e aggiorna risposte per conto di un addon (per esempio un webhook in ingresso) e aggiunge risultati a una
 * risposta già salvata (`docs/SPECIFICATION.md` §52 WD-C6, `docs/ARCHITECTURE.md` §52.5). **API stabile dal core
 * 1.7.0** (`ecosystem/CONTRATTO-ADDON.md` §1.1).
 *
 * - **Nessun controllo di accesso**: chi la chiama ha già autenticato la richiesta (firma, segreto, capability).
 * - Stessa validazione e stessa raccolta dei dati dell'invio del visitatore: whitelist della struttura, logica
 *   condizionale, opzioni effettive (WD-C5), campi nascosti dagli addon, risultati (QC-004), limite D-04.
 * - Niente file, firme, captcha, limiti del visitatore o idempotenza: i campi `file` e `signature` sono ignorati
 *   (né obbligatori né salvati). La risposta non ha IP, user agent né utente.
 * - Valori per id di campo, nella forma salvata: stringa, array di etichette per le scelte multiple, `{ id: valore }`
 *   per le Due colonne, righe `[ { id_figlio: valore } ]` per un gruppo.
 */
final class EntryWriter {

	/**
	 * Formato di `source` (come gli slug delle funzioni degli addon).
	 *
	 * @var string
	 */
	public const SOURCE_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

	/**
	 * Tipi che un addon non può scrivere: file e firme (sono file su disco), tipi solo visivi.
	 *
	 * @var string[]
	 */
	private const SKIPPED_TYPES = array( 'file', 'signature', 'section', 'html' );

	/**
	 * Tipi calcolati: mai scritti da chi chiama, ricalcolati a ogni aggiornamento.
	 *
	 * @var string[]
	 */
	private const COMPUTED_TYPES = array( 'total', 'total_quantity' );

	/**
	 * Crea una risposta.
	 *
	 * @param int                  $form_id Id del form (pubblicato).
	 * @param array<string, mixed> $values  Valori per id di campo (vedi la classe); un campo assente vale vuoto.
	 * @param array<string, mixed> $args    `source` (obbligatorio, slug di chi scrive), `notify` (bool, default `false`:
	 *                                      con `true` parte anche `logicoo_form_after_submission`, quindi notifiche e
	 *                                      addon agganciati all'invio).
	 * @return array{entry_id: int, reference: string}|\WP_Error Codici: `logicoo_form_invalid_source`,
	 *         `logicoo_form_invalid_form`, `logicoo_form_unknown_fields` (dati: `fields`), `logicoo_form_too_many_rows`,
	 *         `logicoo_form_unavailable`, `logicoo_form_invalid_values` (dati: `fields` = { id: [ messaggi ] }),
	 *         `logicoo_form_too_large`, `logicoo_form_storage_disabled`, `logicoo_form_storage_failed`,
	 *         `logicoo_form_places_full` (dal 1.8.0: posti finiti, messaggio che nomina opzione e data, BK-025).
	 */
	public static function create( int $form_id, array $values, array $args = array() ) {
		$source = self::source( $args );

		if ( null === $source ) {
			return self::error( 'invalid_source' );
		}

		$form = $form_id > 0 ? get_post( $form_id ) : null;

		if ( null === $form || FormPostType::POST_TYPE !== $form->post_type || 'publish' !== $form->post_status ) {
			return self::error( 'invalid_form' );
		}

		$form_fields = ServerValidationPipeline::flatten_fields( ( new FormRepository() )->get_resolved_structure( $form_id ) );
		$unknown     = self::unknown_ids( $values, $form_fields );

		if ( array() !== $unknown ) {
			return self::error( 'unknown_fields', array( 'fields' => $unknown ) );
		}

		$submitted = array();

		foreach ( $form_fields as $field_id => $field ) {
			$submitted[ $field_id ] = self::raw_value( $field, $values[ $field_id ] ?? null );
		}

		$state = SubmissionState::build( $form_id, $form_fields, $submitted, new SettingsRepository() );

		if ( $state['tampered'] ) {
			return self::error( 'too_many_rows' );
		}

		$fields_by_id = $state['fields_by_id'];
		$submitted    = $state['submitted'];

		// Una richiesta senza dati del visitatore: i filtri degli addon (`logicoo_form_hidden_fields`,
		// `logicoo_form_entry_results`) ricevono l'id del form e nessun `addon_input()` (verificato in M0.4).
		$request = SubmissionRequest::from_array( array( SubmissionRequest::FIELD_FORM_ID => (string) $form_id ), array(), false );
		$visible = self::writable( VisibleFields::resolve( $fields_by_id, $submitted, $request ) );

		if ( array() !== UnregisteredFields::in( $visible ) || array() !== FormFeatures::missing_required( $form_id ) ) {
			return self::error( 'unavailable' );
		}

		$extra_inputs = ExtraInputs::collect( $visible, $request );
		$validation   = ( new ServerValidationPipeline() )->validate_fields( $visible, $fields_by_id, $submitted, $extra_inputs );

		if ( ! $validation->is_valid() ) {
			return self::error( 'invalid_values', array( 'fields' => $validation->field_errors() ) );
		}

		$entry_data = RepeaterExpander::fold( EntryDataCollector::collect( $visible, $fields_by_id, $submitted, array(), $extra_inputs ), $fields_by_id );
		$entry_data = RepeaterField::add_subtotals( $entry_data, $fields_by_id, $submitted );
		$results    = EntryResults::collect(
			$form_id,
			array(
				'entry_data'   => $entry_data,
				'fields_by_id' => $state['form_fields'],
				'visible_ids'  => array_keys( $visible ),
				'request'      => $request,
			)
		);

		if ( array() !== $results ) {
			$entry_data[ EntryDataKeys::RESULTS ] = $results;
		}

		$reference                              = ReferenceNumberGenerator::generate( (string) wp_date( 'Ymd' ) );
		$entry_data[ EntryDataKeys::REFERENCE ] = $reference;

		if ( self::too_large( $entry_data ) ) {
			return self::error( 'too_large' );
		}

		if ( '1' === (string) ( new FormSettingsRepository() )->get( $form_id, 'disable_storage' ) ) {
			return self::error( 'storage_disabled' );
		}

		// BK-025 — i posti si prendono anche per una risposta creata da un addon, nello stesso modo dell'invio.
		$booked = Booking::insert(
			$form_id,
			$state['form_fields'],
			$entry_data,
			static function () use ( $form_id, $entry_data ): int {
				return ( new EntryRepository() )->insert( $form_id, $entry_data, '' );
			}
		);

		if ( '' !== $booked['message'] ) {
			return new \WP_Error( 'logicoo_form_places_full', $booked['message'] );
		}

		$entry_id = $booked['entry_id'];

		if ( $entry_id <= 0 ) {
			return self::error( 'storage_failed' );
		}

		/**
		 * Dopo una risposta creata da un addon (WD-C6). Non parte per l'invio di un visitatore.
		 *
		 * @since 1.7.0
		 *
		 * @param int                  $entry_id   Id della risposta.
		 * @param int                  $form_id    Id del form.
		 * @param array<string, mixed> $entry_data Dati salvati.
		 * @param string               $source     Slug di chi ha scritto (per evitare cicli).
		 */
		do_action( 'logicoo_form_entry_created', $entry_id, $form_id, $entry_data, $source );

		if ( ! empty( $args['notify'] ) ) {
			try {
				/** This action is documented in src/Submission/SubmissionController.php */
				do_action( 'logicoo_form_after_submission', $entry_id, $form_id, $entry_data, $reference );
			} finally {
				PdfGenerator::discard_temporary();
			}
		}

		return array(
			'entry_id'  => $entry_id,
			'reference' => $reference,
		);
	}

	/**
	 * Aggiorna i campi indicati di una risposta. Solo quei campi si validano (come visibili, senza ricalcolare la logica
	 * condizionale) e si sostituiscono; un gruppo si sostituisce per intero. Riferimento, risultati e dati degli altri
	 * campi restano; i totali si ricalcolano con i valori nuovi.
	 *
	 * @param int                  $entry_id Id della risposta.
	 * @param array<string, mixed> $values   Valori per id di campo, come in `create()`; almeno uno.
	 * @param array<string, mixed> $args     `source` (obbligatorio).
	 * Dal core 1.8.0 (BK-026): un aggiornamento che cambia i posti presi dalla risposta (opzione, data, quantità di un
	 * campo con "Limited places", o posti per giorno) li cambia in modo atomico, insieme ai dati: i vecchi si rilasciano
	 * e i nuovi si prendono nella stessa transazione, e i posti che la risposta tiene già contano come suoi. Se un posto
	 * nuovo non basta, nulla cambia e l'errore `logicoo_form_places_full` dice quale opzione e quale data, come in
	 * `create()`. Una risposta annullata cambia i dati senza prendere posti.
	 *
	 * @return bool|\WP_Error `true` anche se nessun valore è cambiato. Codici di `create()`, più
	 *                        `logicoo_form_entry_not_found`, `logicoo_form_no_values` e `logicoo_form_busy`.
	 */
	public static function update( int $entry_id, array $values, array $args = array() ) {
		$source = self::source( $args );

		if ( null === $source ) {
			return self::error( 'invalid_source' );
		}

		$repository = new EntryRepository();
		$row        = $entry_id > 0 ? $repository->find( $entry_id ) : null;

		if ( null === $row ) {
			return self::error( 'entry_not_found' );
		}

		if ( array() === $values ) {
			return self::error( 'no_values' );
		}

		$form_id     = (int) $row->form_id;
		$stored      = json_decode( (string) $row->entry_data, true );
		$stored      = is_array( $stored ) ? $stored : array();
		$form_fields = ServerValidationPipeline::flatten_fields( ( new FormRepository() )->get_resolved_structure( $form_id ) );
		$unknown     = self::unknown_ids( $values, $form_fields, true );

		if ( array() !== $unknown ) {
			return self::error( 'unknown_fields', array( 'fields' => $unknown ) );
		}

		// I valori salvati sono la base (i totali li leggono), quelli nuovi li sostituiscono.
		$submitted = array();

		foreach ( $form_fields as $field_id => $field ) {
			$given                  = array_key_exists( $field_id, $values ) ? $values[ $field_id ] : ( $stored[ $field_id ] ?? null );
			$submitted[ $field_id ] = self::raw_value( $field, $given );
		}

		$state = SubmissionState::build( $form_id, $form_fields, $submitted, new SettingsRepository() );

		if ( $state['tampered'] ) {
			return self::error( 'too_many_rows' );
		}

		$fields_by_id = $state['fields_by_id'];
		$submitted    = $state['submitted'];
		$targets      = array();
		$computed     = array();

		foreach ( $fields_by_id as $field_id => $field ) {
			$top = (string) ( $field[ RepeaterExpander::PARENT ] ?? $field_id );

			if ( array_key_exists( $top, $values ) ) {
				$targets[ $field_id ] = $field;
			} elseif ( in_array( (string) ( $field['type'] ?? '' ), self::COMPUTED_TYPES, true ) && array_key_exists( $field_id, $stored ) ) {
				$computed[ $field_id ] = $field;
			}
		}

		$targets = self::writable( $targets );

		if ( array() !== UnregisteredFields::in( $targets ) ) {
			return self::error( 'unavailable' );
		}

		$request      = SubmissionRequest::from_array( array( SubmissionRequest::FIELD_FORM_ID => (string) $form_id ), array(), false );
		$extra_inputs = ExtraInputs::collect( $targets, $request );
		$validation   = ( new ServerValidationPipeline() )->validate_fields( $targets, $fields_by_id, $submitted, $extra_inputs );

		if ( ! $validation->is_valid() ) {
			return self::error( 'invalid_values', array( 'fields' => $validation->field_errors() ) );
		}

		$collected  = RepeaterExpander::fold( EntryDataCollector::collect( $targets + $computed, $fields_by_id, $submitted, array(), $extra_inputs ), $fields_by_id );
		$collected  = RepeaterField::add_subtotals( $collected, $fields_by_id, $submitted );
		$entry_data = self::merge( $stored, $collected, array_keys( $values ), $form_fields );

		if ( self::too_large( $entry_data ) ) {
			return self::error( 'too_large' );
		}

		$changed = array();

		foreach ( array_merge( array_keys( $values ), array_keys( $computed ) ) as $field_id ) {
			if ( ( $stored[ $field_id ] ?? null ) !== ( $entry_data[ $field_id ] ?? null ) ) {
				$changed[] = (string) $field_id;
			}
		}

		if ( self::places_key( $form_fields, $stored ) !== self::places_key( $form_fields, $entry_data ) ) {
			// BK-026, BK-M4e — i posti cambiano insieme ai dati, o niente cambia.
			$moved = self::move_places( $entry_id, $form_id, $form_fields, $entry_data, $repository );

			if ( true !== $moved ) {
				return $moved;
			}
		} elseif ( $entry_data !== $stored && ! $repository->update_entry_data( $entry_id, $entry_data ) ) {
			return self::error( 'storage_failed' );
		}

		/**
		 * Dopo l'aggiornamento di una risposta da parte di un addon (WD-C6), anche se nessun valore è cambiato.
		 *
		 * @since 1.7.0
		 *
		 * @param int      $entry_id    Id della risposta.
		 * @param int      $form_id     Id del form.
		 * @param string[] $changed_ids Id dei campi di primo livello il cui valore salvato è cambiato.
		 * @param string   $source      Slug di chi ha scritto.
		 */
		do_action( 'logicoo_form_entry_updated', $entry_id, $form_id, $changed, $source );

		return true;
	}

	/**
	 * Aggiunge (o sostituisce, per chiave) risultati di un addon a una risposta già salvata, con le regole di QC-004:
	 * funzione `$slug` accesa nel form, al massimo 40 chiavi in tutto, testo semplice, etichetta e valore troncati.
	 * Compaiono da soli in Risposte, CSV, privacy e PDF, anche con l'addon spento.
	 *
	 * @param int                 $entry_id Id della risposta.
	 * @param string              $slug     Id della funzione dell'addon (`logicoo_form_features`).
	 * @param array<mixed, mixed> $results  `[ { key, label, value }, … ]`.
	 * @return bool `false` se la risposta non esiste, la funzione è spenta, una voce non è valida o si supera un limite.
	 */
	public static function add_results( int $entry_id, string $slug, array $results ): bool {
		$repository = new EntryRepository();
		$row        = $entry_id > 0 ? $repository->find( $entry_id ) : null;

		if ( null === $row || ! FormFeatures::is_enabled( (int) $row->form_id, $slug ) ) {
			return false;
		}

		$clean = EntryResults::normalize( $results );

		if ( null === $clean ) {
			return false;
		}

		if ( array() === $clean ) {
			return true;
		}

		$entry_data = json_decode( (string) $row->entry_data, true );
		$entry_data = is_array( $entry_data ) ? $entry_data : array();
		$all        = is_array( $entry_data[ EntryDataKeys::RESULTS ] ?? null ) ? $entry_data[ EntryDataKeys::RESULTS ] : array();
		$current    = is_array( $all[ $slug ] ?? null ) ? $all[ $slug ] : array();
		$merged     = array_merge( $current, $clean );

		if ( count( $merged ) > EntryResults::MAX_KEYS ) {
			return false;
		}

		$all[ $slug ]                         = $merged;
		$entry_data[ EntryDataKeys::RESULTS ] = $all;

		if ( self::too_large( $entry_data ) ) {
			return false;
		}

		return $repository->update_entry_data( $entry_id, $entry_data );
	}

	/**
	 * @param array<string, mixed> $args Argomenti di chi chiama.
	 * @return string|null
	 */
	private static function source( array $args ): ?string {
		$source = $args['source'] ?? null;

		return is_string( $source ) && 1 === preg_match( self::SOURCE_PATTERN, $source ) ? $source : null;
	}

	/**
	 * Id indicati che non sono campi di primo livello scrivibili del form (file, firme, tipi visivi, campi calcolati
	 * e, in un aggiornamento, campi esclusi dai dati).
	 *
	 * @param array<string, mixed>                $values      Valori di chi chiama.
	 * @param array<string, array<string, mixed>> $form_fields Campi di primo livello.
	 * @param bool                                $for_update  Se è un aggiornamento.
	 * @return string[]
	 */
	private static function unknown_ids( array $values, array $form_fields, bool $for_update = false ): array {
		$unknown = array();

		foreach ( array_keys( $values ) as $field_id ) {
			$field_id = (string) $field_id;
			$field    = $form_fields[ $field_id ] ?? null;
			$type     = is_array( $field ) ? (string) ( $field['type'] ?? '' ) : '';

			if ( null === $field || in_array( $type, self::SKIPPED_TYPES, true ) || SensitiveFields::is_type( $type ) || in_array( $type, self::COMPUTED_TYPES, true ) || ( $for_update && ! empty( $field['exclude_from_data'] ) ) ) {
				$unknown[] = $field_id;
			}
		}

		return $unknown;
	}

	/**
	 * Valore grezzo per un campo: le righe di un gruppo diventano una lista; `null` diventa vuoto.
	 *
	 * @param array<string, mixed> $field Campo di primo livello.
	 * @param mixed                $value Valore di chi chiama (o salvato).
	 * @return mixed
	 */
	private static function raw_value( array $field, $value ) {
		if ( RepeaterField::TYPE === ( $field['type'] ?? '' ) ) {
			$rows = array();

			foreach ( is_array( $value ) ? $value : array() as $row ) {
				$rows[] = is_array( $row ) ? $row : array();
			}

			return $rows;
		}

		return null === $value ? '' : $value;
	}

	/**
	 * Campi che un addon può scrivere, senza file, firme e tipi visivi.
	 *
	 * @param array<string, array<string, mixed>> $fields Campi in forma espansa.
	 * @return array<string, array<string, mixed>>
	 */
	private static function writable( array $fields ): array {
		return array_filter(
			$fields,
			static function ( array $field ): bool {
				return ! in_array( (string) ( $field['type'] ?? '' ), self::SKIPPED_TYPES, true ) && ! SensitiveFields::is_type( (string) ( $field['type'] ?? '' ) );
			}
		);
	}

	/**
	 * Salva una risposta modificata con un invio del form (UR-C7, `docs/ARCHITECTURE.md` §57.7). **Interna**: la chiama
	 * solo `SubmissionController` dopo validazione e controllo finale; non fa parte del contratto.
	 *
	 * @internal
	 *
	 * @param int                  $entry_id   Id della risposta.
	 * @param array<string, mixed> $entry_data Dati raccolti dall'invio (forma a righe), file conservati compresi; `_results`
	 *                                         = risultati calcolati ora.
	 * @param array<string, mixed> $stored     Dati salvati prima della modifica.
	 * @return array<string, mixed>|\WP_Error Dati salvati, o errore (`logicoo_form_places_full` con il messaggio dei
	 *                                        posti, `logicoo_form_too_large`, `logicoo_form_storage_failed`).
	 */
	public static function apply_submission_edit( int $entry_id, array $entry_data, array $stored ) {
		$repository = new EntryRepository();
		$row        = $repository->find( $entry_id );

		if ( null === $row ) {
			return self::error( 'entry_not_found' );
		}

		$form_id     = (int) $row->form_id;
		$form_fields = ServerValidationPipeline::flatten_fields( ( new FormRepository() )->get_resolved_structure( $form_id ) );
		$results     = is_array( $entry_data[ EntryDataKeys::RESULTS ] ?? null ) ? $entry_data[ EntryDataKeys::RESULTS ] : array();
		$merged      = self::merge( $stored, $entry_data, array_keys( $form_fields ), $form_fields );

		if ( array() !== $results ) {
			$old                              = is_array( $stored[ EntryDataKeys::RESULTS ] ?? null ) ? $stored[ EntryDataKeys::RESULTS ] : array();
			$merged[ EntryDataKeys::RESULTS ] = array_replace( $old, $results );
		}

		if ( self::too_large( $merged ) ) {
			return self::error( 'too_large' );
		}

		$changed = array();

		foreach ( array_keys( $form_fields ) as $field_id ) {
			if ( ( $stored[ $field_id ] ?? null ) !== ( $merged[ $field_id ] ?? null ) ) {
				$changed[] = (string) $field_id;
			}
		}

		if ( self::places_key( $form_fields, $stored ) !== self::places_key( $form_fields, $merged ) ) {
			$moved = self::move_places( $entry_id, $form_id, $form_fields, $merged, $repository );

			if ( true !== $moved ) {
				return $moved;
			}
		} elseif ( $merged !== $stored && ! $repository->update_entry_data( $entry_id, $merged ) ) {
			return self::error( 'storage_failed' );
		}

		// File sostituiti o di campi non più visibili: si cancellano solo ora che i dati nuovi sono salvati.
		$removed = array_diff( \LogicooForm\Support\EntryFiles::relative_names( $stored ), \LogicooForm\Support\EntryFiles::relative_names( $merged ) );

		foreach ( $removed as $name ) {
			$path = \LogicooForm\Storage\ProtectedFileStorage::absolute_path( $name );

			if ( null !== $path ) {
				wp_delete_file( $path );
			}
		}

		/** This action is documented in src/Entries/EntryWriter.php (update()). */
		do_action( 'logicoo_form_entry_updated', $entry_id, $form_id, $changed, \LogicooForm\Submission\SubmissionEdit::SOURCE );

		return $merged;
	}

	/**
	 * Dati salvati con i campi aggiornati sostituiti; informazioni accessorie dei campi aggiornati rifatte.
	 *
	 * @param array<string, mixed>                $stored      Dati salvati.
	 * @param array<string, mixed>                $collected   Dati raccolti per i campi aggiornati e i totali (forma a righe).
	 * @param array<int|string, mixed>            $updated_ids Id di primo livello indicati da chi chiama.
	 * @param array<string, array<string, mixed>> $form_fields Campi di primo livello.
	 * @return array<string, mixed>
	 */
	private static function merge( array $stored, array $collected, array $updated_ids, array $form_fields ): array {
		$reserved_order = array_values( array_filter( array_map( 'strval', array_keys( $stored ) ), array( EntryDataKeys::class, 'is_reserved' ) ) );
		$accessory      = is_array( $stored[ EntryDataKeys::ACCESSORY ] ?? null ) ? $stored[ EntryDataKeys::ACCESSORY ] : array();
		$new_items      = is_array( $collected[ EntryDataKeys::ACCESSORY ] ?? null ) ? $collected[ EntryDataKeys::ACCESSORY ] : array();

		unset( $collected[ EntryDataKeys::ACCESSORY ] );

		foreach ( $updated_ids as $field_id ) {
			$field_id = (string) $field_id;

			unset( $stored[ $field_id ], $accessory[ $field_id ] );

			if ( RepeaterField::TYPE === ( $form_fields[ $field_id ]['type'] ?? '' ) ) {
				foreach ( RepeaterExpander::children( $form_fields[ $field_id ] ) as $child ) {
					$prefix = (string) $child['id'] . '__';

					foreach ( array_keys( $accessory ) as $key ) {
						if ( 0 === strpos( (string) $key, $prefix ) ) {
							unset( $accessory[ $key ] );
						}
					}
				}
			}
		}

		foreach ( $collected as $field_id => $value ) {
			if ( ! EntryDataKeys::is_reserved( $field_id ) ) {
				$stored[ $field_id ] = $value;
			}
		}

		$accessory = array_merge( $accessory, $new_items );

		unset( $stored[ EntryDataKeys::ACCESSORY ] );

		if ( array() !== $accessory ) {
			$stored[ EntryDataKeys::ACCESSORY ] = $accessory;
		}

		return self::in_form_order( $stored, $form_fields, $reserved_order );
	}

	/**
	 * Ordine dei dati come dopo un invio: campi del form nell'ordine della struttura, poi i campi non più nel form,
	 * poi le chiavi riservate (informazioni accessorie per prime, le altre nell'ordine in cui erano salvate).
	 *
	 * @param array<string, mixed>                $entry_data     Dati da ordinare.
	 * @param array<string, array<string, mixed>> $form_fields    Campi di primo livello.
	 * @param array<int, string>                  $reserved_order Chiavi riservate nell'ordine salvato.
	 * @return array<string, mixed>
	 */
	private static function in_form_order( array $entry_data, array $form_fields, array $reserved_order ): array {
		$ordered = array();

		foreach ( array_keys( $form_fields ) as $field_id ) {
			if ( array_key_exists( $field_id, $entry_data ) ) {
				$ordered[ $field_id ] = $entry_data[ $field_id ];
			}
		}

		foreach ( $entry_data as $key => $value ) {
			if ( ! array_key_exists( $key, $ordered ) && ! EntryDataKeys::is_reserved( $key ) ) {
				$ordered[ $key ] = $value;
			}
		}

		foreach ( array_unique( array_merge( array( EntryDataKeys::ACCESSORY ), $reserved_order ) ) as $key ) {
			if ( array_key_exists( $key, $entry_data ) ) {
				$ordered[ $key ] = $entry_data[ $key ];
			}
		}

		return $ordered;
	}

	/**
	 * @param array<string, mixed> $entry_data Dati della risposta.
	 * @return bool Se superano il limite D-04 di una risposta.
	 */
	private static function too_large( array $entry_data ): bool {
		return strlen( (string) wp_json_encode( $entry_data ) ) > SubmissionController::MAX_ENTRY_DATA_BYTES;
	}

	/**
	 * Impronta dei posti che dei dati di una risposta prendono (campo, opzione, giorno, quantità), per confronto.
	 *
	 * @param array<string, array<string, mixed>> $form_fields Campi di primo livello.
	 * @param array<string, mixed>                $entry_data  Dati della risposta.
	 * @return string Vuota se i dati non prendono posti.
	 */
	private static function places_key( array $form_fields, array $entry_data ): string {
		$parts = array();

		foreach ( \LogicooForm\Places\Demand::from_entry( $form_fields, $entry_data ) as $slot ) {
			$parts[] = $slot['field_id'] . '|' . $slot['option_key'] . '|' . $slot['day'] . '|' . $slot['qty'];
		}

		return implode( ',', $parts );
	}

	/**
	 * Cambia i posti di una risposta e scrive i suoi dati nuovi, tutto o niente (BK-M4e), dentro il blocco per form
	 * usato anche da annullamento e ripristino (`StatusActions`).
	 *
	 * @param int                                 $entry_id    Id della risposta.
	 * @param int                                 $form_id     Id del form.
	 * @param array<string, array<string, mixed>> $form_fields Campi del form.
	 * @param array<string, mixed>                $entry_data  Dati nuovi.
	 * @param EntryRepository                     $repository  Risposte.
	 * @return true|\WP_Error
	 */
	private static function move_places( int $entry_id, int $form_id, array $form_fields, array $entry_data, EntryRepository $repository ) {
		$quantity_error = \LogicooForm\Places\Demand::quantity_error( $form_fields, $entry_data );

		if ( '' !== $quantity_error ) {
			return new \WP_Error( 'logicoo_form_places_full', $quantity_error );
		}

		$locked = $repository->acquire_form_lock( $form_id, 10 );

		if ( false === $locked ) {
			return self::error( 'busy' );
		}

		try {
			$moved = \LogicooForm\Places\Ledger::change(
				$form_id,
				$entry_id,
				\LogicooForm\Places\Demand::from_entry( $form_fields, $entry_data ),
				EntryStatus::CANCELLED !== EntryStatus::get( $entry_id ),
				static function () use ( $repository, $entry_id, $entry_data ): bool {
					return $repository->update_entry_data( $entry_id, $entry_data );
				}
			);
		} finally {
			if ( true === $locked ) {
				$repository->release_form_lock( $form_id );
			}
		}

		if ( null !== $moved['full'] ) {
			return new \WP_Error( 'logicoo_form_places_full', Booking::full_message( $moved['full'], $moved['remaining'] ) );
		}

		return $moved['done'] ? true : self::error( 'storage_failed' );
	}

	/**
	 * @param string               $code Codice senza prefisso.
	 * @param array<string, mixed> $data Dati dell'errore (mai valori inviati).
	 * @return \WP_Error
	 */
	private static function error( string $code, array $data = array() ): \WP_Error {
		$messages = array(
			'invalid_source'   => __( 'A valid source is required.', 'logicoo-form' ),
			'invalid_form'     => __( 'The form does not exist or is not published.', 'logicoo-form' ),
			'unknown_fields'   => __( 'Some values do not match a field that can be written.', 'logicoo-form' ),
			'too_many_rows'    => __( 'A repeating group has more rows than allowed.', 'logicoo-form' ),
			'unavailable'      => __( 'The form uses a field type or feature that is not available.', 'logicoo-form' ),
			'invalid_values'   => __( 'Some values are not valid.', 'logicoo-form' ),
			'too_large'        => __( 'The entry data is too large.', 'logicoo-form' ),
			'storage_disabled' => __( 'Entries are not stored for this form.', 'logicoo-form' ),
			'storage_failed'   => __( 'The entry could not be saved.', 'logicoo-form' ),
			'entry_not_found'  => __( 'The entry does not exist.', 'logicoo-form' ),
			'no_values'        => __( 'No values to update.', 'logicoo-form' ),
			'busy'             => __( 'The form is busy saving other entries. Try again in a moment.', 'logicoo-form' ),
		);

		return new \WP_Error( 'logicoo_form_' . $code, $messages[ $code ] ?? $code, $data );
	}
}
