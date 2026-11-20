<?php
/**
 * Funzioni attivabili per singolo form (QC-001).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Form;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Logging\Logger;

/**
 * Registro delle funzioni che si accendono form per form, spente di default: quelle del core (i campi ripetibili,
 * `REPEATER`) e quelle che un addon dichiara con il filtro `logicoo_form_features` (docs/ARCHITECTURE.md §31.6).
 *
 * Ogni funzione ha un interruttore `enabled` e, facoltative, impostazioni scalari dichiarate come quelle di
 * `FormMetaSchema` (`control` fra `checkbox`, `text`, `number`, `select`). Tutto si salva in un solo post meta JSON,
 * `{ id: { enabled, chiave: valore } }`. I valori di una funzione non più registrata (addon disattivato) restano
 * come erano: tornano utilizzabili quando l'addon torna attivo (RP-001, QC-001).
 */
final class FormFeatures {

	/**
	 * Post meta con lo stato delle funzioni del form.
	 *
	 * @var string
	 */
	public const META_KEY = '_logicoo_form_features';

	/**
	 * Nome dei controlli nella meta box "Configurazione formulario": `logicoo_form_features[id][chiave]`.
	 *
	 * @var string
	 */
	public const REQUEST_KEY = 'logicoo_form_features';

	/**
	 * Funzione del core: campi ripetibili (`SPECIFICATION.md` §32).
	 *
	 * @var string
	 */
	public const REPEATER = 'repeater';

	/**
	 * Id ammessi per una funzione (quelli degli addon sono il loro slug).
	 *
	 * @var string
	 */
	private const ID_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

	/**
	 * Chiavi ammesse per un'impostazione di una funzione.
	 *
	 * @var string
	 */
	private const KEY_PATTERN = '/^[a-z0-9_]{1,64}$/';

	/**
	 * Limiti per i valori conservati di funzioni non registrate, che nessuno schema può sanitizzare.
	 */
	private const MAX_KEPT_FEATURES = 50;
	private const MAX_KEPT_KEYS     = 50;
	private const MAX_KEPT_LENGTH   = 1000;

	/**
	 * Controlli ammessi per le impostazioni di una funzione.
	 *
	 * @var string[]
	 */
	private const CONTROLS = array( 'checkbox', 'text', 'number', 'select' );

	/**
	 * Avvisi già registrati in questa richiesta.
	 *
	 * @var array<string, bool>
	 */
	private static array $warned = array();

	/**
	 * Funzioni registrate, indicizzate per id: `{ label, description, settings: { chiave: definizione } }`.
	 *
	 * @return array<string, array{label: string, description: string, settings: array<string, array<string, mixed>>, required: bool, panel: string, unavailable: string, config: array{sanitize: callable, version: int}|null}>
	 */
	public static function all(): array {
		$core = array(
			self::REPEATER => array(
				'label'       => __( 'Repeatable fields', 'logicoo-form' ),
				'description' => __( 'Adds the "Repeatable group" field: visitors can add the same group of fields several times (participants, products, contacts…).', 'logicoo-form' ),
				'settings'    => array(),
				'required'    => false,
				'panel'       => '',
				'unavailable' => '',
				'config'      => null,
			),
		);

		/**
		 * Funzioni attivabili per singolo form, dichiarate dagli addon (QC-001).
		 *
		 * @param array<string, array<string, mixed>> $features Funzioni indicizzate per id (lo slug dell'addon): `label`,
		 *                                                      `description` facoltativa, `settings` facoltative
		 *                                                      (`chiave => { control, label, default, options?, min?,
		 *                                                      max?, sanitize? }`); dal 1.4.0 `required` (QC-012: senza
		 *                                                      l'addon il form accesso si blocca) e `unavailable`
		 *                                                      (motivo per cui l'addon attivo non può servirla),
		 *                                                      `config: { sanitize, version }` (QC-022,
		 *                                                      `Form\AddonConfig`).
		 */
		$filtered = apply_filters( 'logicoo_form_features', $core );

		if ( ! is_array( $filtered ) ) {
			self::warn_once( 'The logicoo_form_features filter did not return an array: only the core features are available.' );

			return $core;
		}

		$features = array();

		foreach ( $filtered as $id => $definition ) {
			$normalized = is_string( $id ) && 1 === preg_match( self::ID_PATTERN, $id ) ? self::normalize_definition( $definition ) : null;

			if ( null === $normalized ) {
				self::warn_once( 'A feature declared with the logicoo_form_features filter was ignored because its id or definition is not valid.' );
				continue;
			}

			$features[ $id ] = $normalized;
		}

		// Le funzioni del core non si tolgono né si sostituiscono con il filtro.
		return array_merge( $features, $core );
	}

	/**
	 * Registra un avviso una sola volta per richiesta: `all()` si legge molte volte.
	 *
	 * @param string $message Messaggio.
	 * @return void
	 */
	private static function warn_once( string $message ): void {
		if ( ! isset( self::$warned[ $message ] ) ) {
			self::$warned[ $message ] = true;
			Logger::warning( $message );
		}
	}

	/**
	 * Stato salvato, così com'è nel post meta (anche le funzioni non registrate).
	 *
	 * @param int $form_id Id del form.
	 * @return array<string, array<string, mixed>>
	 */
	public static function stored( int $form_id ): array {
		$decoded = json_decode( (string) get_post_meta( $form_id, self::META_KEY, true ), true );

		return is_array( $decoded ) ? self::keep_unregistered( $decoded ) : array();
	}

	/**
	 * Se una funzione registrata è accesa per il form.
	 *
	 * @param int    $form_id Id del form.
	 * @param string $id      Id della funzione.
	 * @return bool
	 */
	public static function is_enabled( int $form_id, string $id ): bool {
		if ( ! isset( self::all()[ $id ] ) ) {
			return false;
		}

		return '1' === ( self::stored( $form_id )[ $id ]['enabled'] ?? '0' );
	}

	/**
	 * QC-012 — funzioni accese in questo form, dichiarate necessarie quando sono state salvate, che oggi nessun addon
	 * registra o che l'addon dichiara non disponibili: il form si comporta come con un campo di un addon non attivo
	 * (avviso al posto del form, invio rifiutato, elenco in wp-admin).
	 *
	 * @param int $form_id Id del form.
	 * @return array<string, string> Id della funzione => riga per chi gestisce i form ("{etichetta} is not active." o il motivo).
	 */
	public static function missing_required( int $form_id ): array {
		$features = self::all();
		$missing  = array();

		foreach ( self::stored( $form_id ) as $id => $values ) {
			if ( '1' !== ( $values['enabled'] ?? '0' ) || '1' !== ( $values['_required'] ?? '0' ) ) {
				continue;
			}

			$label = '' !== ( $values['_label'] ?? '' ) ? (string) $values['_label'] : $id;

			if ( ! isset( $features[ $id ] ) ) {
				/* translators: %s: name of a feature of an add-on. */
				$missing[ $id ] = sprintf( __( '%s is not active.', 'logicoo-form' ), $label );
			} elseif ( '' !== $features[ $id ]['unavailable'] ) {
				/* translators: 1: name of a feature of an add-on, 2: reason given by the add-on. */
				$missing[ $id ] = sprintf( __( '%1$s: %2$s', 'logicoo-form' ), $features[ $id ]['label'], $features[ $id ]['unavailable'] );
			}
		}

		return $missing;
	}

	/**
	 * Interruttore e impostazioni sanitizzate di una funzione registrata, con i default per le chiavi mancanti.
	 *
	 * @param int    $form_id Id del form.
	 * @param string $id      Id della funzione.
	 * @return array<string, mixed> Vuoto se la funzione non è registrata.
	 */
	public static function values( int $form_id, string $id ): array {
		$features = self::all();

		if ( ! isset( $features[ $id ] ) ) {
			return array();
		}

		return self::sanitize_feature( $features[ $id ], (array) ( self::stored( $form_id )[ $id ] ?? array() ), false );
	}

	/**
	 * Interruttori di tutte le funzioni registrate (`id => bool`), per il builder.
	 *
	 * @param int $form_id Id del form.
	 * @return array<string, bool>
	 */
	public static function switches( int $form_id ): array {
		$stored   = self::stored( $form_id );
		$switches = array();

		foreach ( array_keys( self::all() ) as $id ) {
			$switches[ $id ] = '1' === ( $stored[ $id ]['enabled'] ?? '0' );
		}

		return $switches;
	}

	/**
	 * Salva quanto inviato dalla meta box: le funzioni registrate si leggono dalla richiesta (un controllo checkbox
	 * assente vale `'0'`), le altre restano come erano.
	 *
	 * @param int   $form_id Id del form.
	 * @param mixed $request Valore grezzo di `$_POST[ REQUEST_KEY ]`, già senza slash.
	 * @return void
	 */
	public static function save_from_request( int $form_id, $request ): void {
		$request = is_array( $request ) ? $request : array();
		$state   = self::stored( $form_id );

		foreach ( self::all() as $id => $feature ) {
			$state[ $id ] = self::sanitize_feature( $feature, is_array( $request[ $id ] ?? null ) ? $request[ $id ] : array(), true );
		}

		self::write( $form_id, $state );
	}

	/**
	 * Salva lo stato arrivato da un'esportazione: funzioni registrate sanitizzate, altre conservate entro i limiti.
	 *
	 * @param int   $form_id Id del form.
	 * @param mixed $raw     Valore grezzo di `features` nel file importato.
	 * @return void
	 */
	public static function import( int $form_id, $raw ): void {
		if ( ! is_array( $raw ) ) {
			return;
		}

		$state    = self::keep_unregistered( $raw );
		$features = self::all();

		foreach ( $features as $id => $feature ) {
			if ( isset( $raw[ $id ] ) && is_array( $raw[ $id ] ) ) {
				$state[ $id ] = self::sanitize_feature( $feature, $raw[ $id ], false );
			} else {
				unset( $state[ $id ] );
			}
		}

		self::write( $form_id, $state );
	}

	/**
	 * @param int                                 $form_id Id del form.
	 * @param array<string, array<string, mixed>> $state   Stato completo da salvare.
	 * @return void
	 */
	private static function write( int $form_id, array $state ): void {
		// `wp_slash()`: `update_post_meta()` toglie gli slash, come in `FormRepository::save_structure()`.
		update_post_meta( $form_id, self::META_KEY, wp_slash( (string) wp_json_encode( $state ) ) );
	}

	/**
	 * Interruttore e impostazioni di una funzione registrata.
	 *
	 * @param array<string, mixed> $feature      Definizione normalizzata.
	 * @param array<string, mixed> $raw          Valori grezzi.
	 * @param bool                 $from_request Se i valori vengono da un form HTML (checkbox assente = `'0'`).
	 * @return array<string, mixed>
	 */
	private static function sanitize_feature( array $feature, array $raw, bool $from_request ): array {
		$values = array( 'enabled' => '1' === ( $raw['enabled'] ?? '0' ) ? '1' : '0' );

		foreach ( $feature['settings'] as $key => $definition ) {
			if ( array_key_exists( $key, $raw ) ) {
				$value = $raw[ $key ];
			} elseif ( $from_request && 'checkbox' === $definition['control'] ) {
				$value = '0';
			} else {
				$value = $definition['default'];
			}

			$values[ $key ] = ( $definition['sanitize'] )( $value );
		}

		// QC-012 — si ricorda che il form ne ha bisogno, e come si chiama, anche quando l'addon non ci sarà più.
		if ( $feature['required'] ) {
			$values['_required'] = '1';
			$values['_label']    = substr( sanitize_text_field( $feature['label'] ), 0, self::MAX_KEPT_LENGTH );
		}

		return $values;
	}

	/**
	 * Copia limitata dello stato: id e chiavi validi, solo valori scalari brevi.
	 *
	 * @param array<mixed, mixed> $raw Stato grezzo.
	 * @return array<string, array<string, string>>
	 */
	private static function keep_unregistered( array $raw ): array {
		$kept = array();

		foreach ( $raw as $id => $values ) {
			if ( count( $kept ) >= self::MAX_KEPT_FEATURES ) {
				break;
			}

			if ( ! is_string( $id ) || 1 !== preg_match( self::ID_PATTERN, $id ) || ! is_array( $values ) ) {
				continue;
			}

			$kept[ $id ] = array();

			foreach ( $values as $key => $value ) {
				if ( count( $kept[ $id ] ) >= self::MAX_KEPT_KEYS ) {
					break;
				}

				if ( is_string( $key ) && 1 === preg_match( self::KEY_PATTERN, $key ) && is_scalar( $value ) ) {
					$kept[ $id ][ $key ] = substr( sanitize_textarea_field( (string) $value ), 0, self::MAX_KEPT_LENGTH );
				}
			}
		}

		return $kept;
	}

	/**
	 * Definizione dichiarata da un addon, normalizzata; `null` se non utilizzabile.
	 *
	 * @param mixed $definition Definizione grezza.
	 * @return array{label: string, description: string, settings: array<string, array<string, mixed>>, required: bool, panel: string, unavailable: string, config: array{sanitize: callable, version: int}|null}|null
	 */
	private static function normalize_definition( $definition ): ?array {
		if ( ! is_array( $definition ) || ! is_string( $definition['label'] ?? null ) || '' === $definition['label'] ) {
			return null;
		}

		$settings = array();

		foreach ( (array) ( $definition['settings'] ?? array() ) as $key => $setting ) {
			if ( 'enabled' === $key || ! is_string( $key ) || 1 !== preg_match( self::KEY_PATTERN, $key ) || ! is_array( $setting ) ) {
				continue;
			}

			$normalized = self::normalize_setting( $setting );

			if ( null !== $normalized ) {
				$settings[ $key ] = $normalized;
			}
		}

		return array(
			'label'       => $definition['label'],
			'description' => is_string( $definition['description'] ?? null ) ? $definition['description'] : '',
			'settings'    => $settings,
			'required'    => true === ( $definition['required'] ?? false ),
			// QU-C2 (core 1.8.0, docs/ARCHITECTURE.md §56.8): id dell'elemento della pagina con le impostazioni dell'addon.
			'panel'       => is_string( $definition['panel'] ?? null ) && 1 === preg_match( '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $definition['panel'] ) ? $definition['panel'] : '',
			'unavailable' => is_string( $definition['unavailable'] ?? null ) ? mb_substr( sanitize_text_field( $definition['unavailable'] ), 0, 200 ) : '',
			'config'      => isset( $definition['config']['sanitize'] ) && is_callable( $definition['config']['sanitize'] )
				? array(
					'sanitize' => $definition['config']['sanitize'],
					'version'  => max( 1, (int) ( $definition['config']['version'] ?? 1 ) ),
				)
				: null,
		);
	}

	/**
	 * Un'impostazione dichiarata, con il sanitizzatore predefinito del suo controllo se l'addon non ne dà uno.
	 *
	 * @param array<string, mixed> $setting Definizione grezza.
	 * @return array<string, mixed>|null
	 */
	private static function normalize_setting( array $setting ): ?array {
		$control = $setting['control'] ?? '';

		if ( ! in_array( $control, self::CONTROLS, true ) || ! is_string( $setting['label'] ?? null ) ) {
			return null;
		}

		$options = array();

		if ( 'select' === $control ) {
			foreach ( (array) ( $setting['options'] ?? array() ) as $value => $label ) {
				if ( is_scalar( $label ) ) {
					$options[ (string) $value ] = (string) $label;
				}
			}

			if ( array() === $options ) {
				return null;
			}
		}

		$min      = isset( $setting['min'] ) && is_numeric( $setting['min'] ) ? (float) $setting['min'] : null;
		$max      = isset( $setting['max'] ) && is_numeric( $setting['max'] ) ? (float) $setting['max'] : null;
		$default  = self::default_value( $control, $setting['default'] ?? null, $options, $min, $max );
		$sanitize = isset( $setting['sanitize'] ) && is_callable( $setting['sanitize'] )
			? $setting['sanitize']
			: static function ( $raw ) use ( $control, $options, $default, $min, $max ) {
				return self::sanitize_by_control( $control, $raw, $options, $default, $min, $max );
			};

		return array(
			'control'  => $control,
			'label'    => $setting['label'],
			'options'  => $options,
			'min'      => $min,
			'max'      => $max,
			'default'  => $default,
			'sanitize' => $sanitize,
		);
	}

	/**
	 * @param string                $control Controllo.
	 * @param mixed                 $raw     Default dichiarato.
	 * @param array<string, string> $options Opzioni di un `select`.
	 * @param float|null            $min     Minimo di un `number`.
	 * @param float|null            $max     Massimo di un `number`.
	 * @return string|int|float
	 */
	private static function default_value( string $control, $raw, array $options, ?float $min, ?float $max ) {
		switch ( $control ) {
			case 'checkbox':
				return '1' === $raw ? '1' : '0';
			case 'number':
				return self::sanitize_by_control( 'number', $raw, array(), null !== $min ? $min : 0, $min, $max );
			case 'select':
				return is_scalar( $raw ) && array_key_exists( (string) $raw, $options ) ? (string) $raw : (string) array_key_first( $options );
			default:
				return is_scalar( $raw ) ? sanitize_text_field( (string) $raw ) : '';
		}
	}

	/**
	 * Sanitizzatore predefinito di un controllo.
	 *
	 * @param string                $control Controllo.
	 * @param mixed                 $raw     Valore grezzo.
	 * @param array<string, string> $options Opzioni di un `select`.
	 * @param mixed                 $fallback Valore se `$raw` non è ammesso.
	 * @param float|null            $min     Minimo di un `number`.
	 * @param float|null            $max     Massimo di un `number`.
	 * @return string|int|float
	 */
	private static function sanitize_by_control( string $control, $raw, array $options, $fallback, ?float $min, ?float $max ) {
		switch ( $control ) {
			case 'checkbox':
				return '1' === $raw ? '1' : '0';
			case 'select':
				return is_scalar( $raw ) && array_key_exists( (string) $raw, $options ) ? (string) $raw : $fallback;
			case 'number':
				if ( ! is_numeric( $raw ) ) {
					return $fallback;
				}

				$number = (float) $raw;
				$number = null !== $min ? max( $min, $number ) : $number;
				$number = null !== $max ? min( $max, $number ) : $number;

				return floor( $number ) === $number ? (int) $number : $number;
			default:
				return is_scalar( $raw ) ? sanitize_text_field( (string) $raw ) : $fallback;
		}
	}
}
