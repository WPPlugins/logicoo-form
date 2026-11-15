<?php
/**
 * Importazione di un formulario da un file JSON precedentemente esportato.
 *
 * @package LogicooForm
 */

namespace LogicooForm\ImportExport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\PostType\FormCategoryTaxonomy;
use LogicooForm\Email\NotificationRepository;
use LogicooForm\Email\RecipientResolver;
use LogicooForm\Fields\RepeaterField;
use LogicooForm\Form\AddonConfig;
use LogicooForm\Form\FormFeatures;
use LogicooForm\Form\FormMetaSchema;
use LogicooForm\Form\FormRepository;
use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\Form\FormStructure;
use LogicooForm\Form\LimitRuleRepository;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\Form\StructureSanitizer;
use LogicooForm\Plugin;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Validation\ServerValidationPipeline;

/**
 * Crea sempre un **nuovo** formulario in **bozza** (B-06: un form importato
 * non riceve invii né spedisce notifiche finché non viene pubblicato; mai
 * sovrascrive uno
 * esistente), con questo ordine di controlli (file presente → estensione
 * `.json` → dimensione massima 2 MB → JSON valido → marcatore di
 * provenienza) e un codice di errore specifico per ciascun caso di
 * fallimento (`docs/SPECIFICATION.md`).
 *
 * **Nessuna sanitizzazione duplicata qui**: ogni
 * pezzo dei dati importati viene passato al repository che già lo
 * normalizza per ogni altro punto d'ingresso del plugin —
 * `Form\FormRepository::save_structure()` per la struttura (stessa
 * normalizzazione e sanitizzazione del builder, `Form\StructureSanitizer`),
 * `Email\NotificationRepository::save_notifications()` per le
 * notifiche (stessa ri-sanitizzazione della meta box "Notifiche Email"),
 * `Form\FormSettingsRepository::set()` → `Form\FormMetaSchema::sanitize()`
 * per ciascuna delle impostazioni scalari (stessa sanitizzazione della meta
 * box "Configurazione formulario"),
 * `Form\LimitRuleRepository::save_limits()` per le regole di limite di invio
 * (stessa normalizzazione del pannello "Limiti di invio")
 * — impossibile che l'import applichi regole diverse dal resto del plugin,
 * perché non ne applica di proprie.
 *
 * Solo le chiavi elencate in `Form\FormMetaSchema::config_keys()` vengono
 * importate (whitelist dedicata per chiave): un file JSON con chiavi
 * sconosciute o extra non causa errori, le
 * chiavi non riconosciute vengono semplicemente ignorate.
 */
final class FormImporter {

	/**
	 * Dimensione massima del file accettato.
	 *
	 * @var int
	 */
	public const MAX_FILE_SIZE = 2 * 1024 * 1024;

	/**
	 * @var string
	 */
	public const ERROR_NO_FILE = 'no_file';

	/**
	 * @var string
	 */
	public const ERROR_BAD_EXTENSION = 'bad_extension';

	/**
	 * @var string
	 */
	public const ERROR_TOO_LARGE = 'too_large';

	/**
	 * @var string
	 */
	public const ERROR_UNREADABLE = 'unreadable';

	/**
	 * @var string
	 */
	public const ERROR_INVALID_JSON = 'invalid_json';

	/**
	 * @var string
	 */
	public const ERROR_NOT_LOGICOO_FORM = 'not_logicoo_form';

	/**
	 * @var string
	 */
	public const ERROR_POST_CREATION = 'post_creation_failed';

	/**
	 * Importa da un elemento di `$_FILES` già verificato come presente dal
	 * chiamante (`ImportPage::handle_import()` controlla `isset()` prima di
	 * invocare questo metodo, coerente con la validazione del nonce che deve
	 * avvenire comunque prima di leggere qualunque dato della richiesta).
	 *
	 * @param array<string, mixed> $file         Un elemento di `$_FILES` (`tmp_name`/`name`/`size`/`error`).
	 * @param string               $custom_title Titolo personalizzato per il nuovo formulario (stringa vuota = usa quello del file).
	 * @return array{success: bool, post_id?: int, error?: string}
	 */
	public static function import_from_uploaded_file( array $file, string $custom_title ): array {
		if ( empty( $file['tmp_name'] ) || UPLOAD_ERR_OK !== ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
			return self::failure( self::ERROR_NO_FILE );
		}

		$name = sanitize_file_name( (string) ( $file['name'] ?? '' ) );
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );

		if ( 'json' !== $ext ) {
			return self::failure( self::ERROR_BAD_EXTENSION );
		}

		$size = (int) ( $file['size'] ?? 0 );

		if ( $size <= 0 || $size > self::MAX_FILE_SIZE ) {
			return self::failure( self::ERROR_TOO_LARGE );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- file temporaneo locale già validato da PHP come upload riuscito, non un URL remoto: WP_Filesystem/wp_remote_get() non si applicano.
		$content = file_get_contents( (string) $file['tmp_name'] );

		if ( false === $content ) {
			return self::failure( self::ERROR_UNREADABLE );
		}

		return self::import_from_json( $content, $custom_title );
	}

	/**
	 * @param string $json         Contenuto grezzo del file JSON.
	 * @param string $custom_title Titolo personalizzato per il nuovo formulario (stringa vuota = usa quello del file).
	 * @return array{success: bool, post_id?: int, error?: string}
	 */
	public static function import_from_json( string $json, string $custom_title ): array {
		$data = json_decode( $json, true );

		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
			return self::failure( self::ERROR_INVALID_JSON );
		}

		if ( empty( $data['logicoo_form_export_version'] ) ) {
			return self::failure( self::ERROR_NOT_LOGICOO_FORM );
		}

		// `wp_insert_post()` toglie gli slash: senza `wp_slash()` un titolo come `C:\Dati` perdeva i backslash (P-21).
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'   => FormPostType::POST_TYPE,
					'post_title'  => self::resolve_title( $custom_title, $data ),
					'post_status' => 'draft',
				)
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return self::failure( self::ERROR_POST_CREATION );
		}

		$post_id = (int) $post_id;

		self::apply_structure( $post_id, $data['structure'] ?? null );
		self::apply_notifications( $post_id, $data['notifications'] ?? null );
		self::apply_config( $post_id, $data['config'] ?? null );
		// `custom_css` di un export precedente si ignora: il CSS personalizzato per form non esiste più.
		self::apply_limits( $post_id, $data['limits'] ?? null );
		// QC-001 — un file senza la chiave (versione precedente) lascia tutte le funzioni spente.
		FormFeatures::import( $post_id, $data['features'] ?? null );
		// QC-022 — configurazione strutturata delle funzioni degli addon.
		AddonConfig::import( $post_id, $data['addon_config'] ?? null );
		FormCategoryTaxonomy::import( $post_id, $data['category'] ?? null );

		return array(
			'success' => true,
			'post_id' => $post_id,
		);
	}

	/**
	 * Destinatari delle notifiche di un form, per il riepilogo mostrato dopo
	 * l'importazione (B-06): il form nasce in bozza e l'amministratore vede a
	 * chi scriverebbe prima di pubblicarlo.
	 *
	 * Raccoglie To, Cc e Bcc insieme (PF-016): conta chi riceve, non in quale
	 * intestazione.
	 *
	 * @param int $form_id ID del formulario.
	 * @return array<int, array{subject: string, addresses: array<int, string>, fields: array<int, array{id: string, label: string}>}>
	 *         `addresses` sono gli indirizzi fissi così come scritti; `fields` i
	 *         campi il cui valore diventa un destinatario, con l'etichetta
	 *         (stringa vuota se il campo non esiste più).
	 */
	public static function notification_recipients( int $form_id ): array {
		/** @var NotificationRepository $notifications */
		$notifications = Plugin::instance()->container()->get( 'email.notification_repository' );
		/** @var FormRepository $forms */
		$forms  = Plugin::instance()->container()->get( 'form.repository' );
		$fields = ServerValidationPipeline::flatten_fields( $forms->get_structure( $form_id ) );

		$summary = array();

		foreach ( $notifications->get_notifications( $form_id ) as $notification ) {
			$addresses = array();
			$refs      = array();

			foreach ( array( 'to', 'cc', 'bcc' ) as $key ) {
				$raw       = (string) ( $notification[ $key ] ?? '' );
				$addresses = array_merge( $addresses, RecipientResolver::fixed_entries( $raw ) );
				$refs      = array_merge( $refs, RecipientResolver::field_references( $raw ) );
			}

			$summary[] = array(
				'subject'   => (string) ( $notification['subject'] ?? '' ),
				'addresses' => array_values( array_unique( $addresses ) ),
				'fields'    => array_map(
					static function ( string $field_id ) use ( $fields ): array {
						return array(
							'id'    => $field_id,
							'label' => self::recipient_field_label( $field_id, $fields ),
						);
					},
					array_values( array_unique( $refs ) )
				),
			);
		}

		return $summary;
	}

	/**
	 * Etichetta di un campo citato come destinatario; per `{gruppo:riga:campo}` quella del campo del gruppo (PF-019).
	 *
	 * @param string                              $field_id Id citato (`RecipientResolver::field_references()`).
	 * @param array<string, array<string, mixed>> $fields   Campi di primo livello.
	 * @return string Stringa vuota se il campo non esiste più.
	 */
	private static function recipient_field_label( string $field_id, array $fields ): string {
		$row_ref = RecipientResolver::row_reference( $field_id );

		if ( null === $row_ref ) {
			return (string) ( $fields[ $field_id ]['label'] ?? '' );
		}

		foreach ( RepeaterExpander::children( (array) ( $fields[ $row_ref['group'] ] ?? array() ) ) as $child ) {
			if ( $row_ref['field'] === (string) $child['id'] ) {
				return (string) ( $child['label'] ?? '' );
			}
		}

		return '';
	}

	/**
	 * @param string               $custom_title Titolo personalizzato, se fornito.
	 * @param array<string, mixed> $data         Dati decodificati del file importato.
	 * @return string
	 */
	private static function resolve_title( string $custom_title, array $data ): string {
		if ( '' !== $custom_title ) {
			return $custom_title;
		}

		if ( ! empty( $data['post_title'] ) && is_string( $data['post_title'] ) ) {
			return sprintf(
				/* translators: %s: original title of the imported form. */
				__( '%s (imported)', 'logicoo-form' ),
				sanitize_text_field( $data['post_title'] )
			);
		}

		return __( 'Imported form', 'logicoo-form' );
	}

	/**
	 * @param int   $post_id ID del nuovo post formulario.
	 * @param mixed $raw     Valore grezzo di `$data['structure']` (atteso: array con chiave `pages`).
	 * @return void
	 */
	private static function apply_structure( int $post_id, $raw ): void {
		/** @var FormRepository $forms */
		$forms = Plugin::instance()->container()->get( 'form.repository' );

		$structure = StructureSanitizer::sanitize( is_array( $raw ) ? FormStructure::from_array( $raw ) : FormStructure::empty_structure() );

		/** @var SettingsRepository $settings */
		$settings = Plugin::instance()->container()->get( 'settings.repository' );

		$forms->save_structure( $post_id, self::apply_repeater_ceiling( $structure, RepeaterField::ceiling( $settings->get( 'logicoo_form_repeater_ceiling' ) ) ) );
	}

	/**
	 * RP-021: minimo e massimo di ogni gruppo importato riportati entro il tetto del sito (RP-005), come li accetta il
	 * builder; il resto della struttura resta com'è.
	 *
	 * @param FormStructure $structure Struttura già sanitizzata.
	 * @param int           $ceiling   Tetto delle righe del sito.
	 * @return FormStructure
	 */
	public static function apply_repeater_ceiling( FormStructure $structure, int $ceiling ): FormStructure {
		$data = $structure->to_array();

		foreach ( $data['pages'] as &$page ) {
			foreach ( $page['fields'] as &$field ) {
				if ( RepeaterField::TYPE === ( $field['type'] ?? '' ) ) {
					list( $field['min'], $field['max'] ) = RepeaterField::bounds( $field, $ceiling );
				}
			}

			unset( $field );
		}

		unset( $page );

		return FormStructure::from_array( $data );
	}

	/**
	 * @param int   $post_id ID del nuovo post formulario.
	 * @param mixed $raw     Valore grezzo di `$data['notifications']` (atteso: array di notifiche).
	 * @return void
	 */
	private static function apply_notifications( int $post_id, $raw ): void {
		/** @var NotificationRepository $notifications */
		$notifications = Plugin::instance()->container()->get( 'email.notification_repository' );

		$notifications->save_notifications( $post_id, NotificationRepository::sanitize_notifications( is_array( $raw ) ? $raw : array() ) );
	}

	/**
	 * Applica solo le chiavi scalari dichiarate in `FormMetaSchema::config_keys()`
	 * (whitelist di sicurezza) — ciascuna sanitizzata da
	 * `Form\FormSettingsRepository::set()` esattamente come al salvataggio
	 * della meta box "Configurazione formulario", nessuna regola duplicata.
	 *
	 * @param int   $post_id ID del nuovo post formulario.
	 * @param mixed $raw     Valore grezzo di `$data['config']` (atteso: array `nome_breve => valore`).
	 * @return void
	 */
	private static function apply_config( int $post_id, $raw ): void {
		if ( ! is_array( $raw ) ) {
			return;
		}

		/** @var FormSettingsRepository $settings */
		$settings = Plugin::instance()->container()->get( 'form.settings_repository' );

		foreach ( array_keys( FormMetaSchema::config_keys() ) as $short_key ) {
			if ( array_key_exists( $short_key, $raw ) ) {
				$settings->set( $post_id, $short_key, $raw[ $short_key ] );
			}
		}
	}

	/**
	 * Regole di limite di invio (P-11), normalizzate da `Form\LimitRuleRepository::save_limits()` come al
	 * salvataggio del pannello "Limiti di invio". Un file senza la chiave (esportato da una versione precedente)
	 * non crea regole.
	 *
	 * @param int   $post_id ID del nuovo post formulario.
	 * @param mixed $raw     Valore grezzo di `$data['limits']` (atteso: lista di regole).
	 * @return void
	 */
	private static function apply_limits( int $post_id, $raw ): void {
		if ( ! is_array( $raw ) || array() === $raw ) {
			return;
		}

		( new LimitRuleRepository() )->save_limits( $post_id, LimitRuleRepository::sanitize_limits( array_values( $raw ) ) );
	}

	/**
	 * @param string $error Codice di errore.
	 * @return array{success: bool, error: string}
	 */
	private static function failure( string $error ): array {
		return array(
			'success' => false,
			'error'   => $error,
		);
	}
}
