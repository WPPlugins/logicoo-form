<?php
/**
 * Registro dei tipi di campo disponibili.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Logging\Logger;

/**
 * Mappa `type_key => FieldTypeInterface`: i tipi del core (`core_types()`),
 * estendibile via il filtro `logicoo_form_field_types`
 * (docs/ARCHITECTURE.md §6) senza toccare questa classe. Evita uno
 * `switch` per tipo ripetuto in editor e rendering. Il pannello "Aggiungi campo" del builder (`renderPalette()`
 * in `assets/admin/js/builder/render.js`) itera su questa mappa (esposta via
 * `Admin\Assets::builder_data()`) senza alcuna lista di tipi duplicata lato
 * JS: registrare un nuovo tipo qui è **sufficiente** perché compaia nella
 * palette, nessun'altra modifica di markup necessaria.
 */
final class FieldTypeRegistry {

	/**
	 * Mappa già filtrata e firma degli hook del filtro con cui è stata costruita.
	 *
	 * @var array{signature: string, types: array<string, FieldTypeInterface>}|null
	 */
	private static $memo = null;

	/**
	 * Tutti i tipi registrati. La mappa si costruisce una volta e si ricostruisce solo se cambiano le funzioni
	 * agganciate al filtro (un addon che lo registra più tardi nella richiesta resta visibile): `all()` è
	 * chiamata per ogni campo (M-13).
	 *
	 * @return array<string, FieldTypeInterface>
	 */
	public static function all(): array {
		$signature = self::filter_signature();

		if ( null === self::$memo || self::$memo['signature'] !== $signature ) {
			self::$memo = array(
				'signature' => $signature,
				'types'     => self::build(),
			);
		}

		return self::$memo['types'];
	}

	/**
	 * Firma delle funzioni agganciate a `logicoo_form_field_types`: cambia quando un addon registra tipi più tardi nella
	 * richiesta (usata dalla struttura in memoria di `Form\FormRepository`, UR-C1). Interno al core.
	 *
	 * @return string
	 */
	public static function signature(): string {
		return self::filter_signature();
	}

	/**
	 * Identifica le funzioni agganciate al filtro, per priorità.
	 *
	 * @return string
	 */
	private static function filter_signature(): string {
		global $wp_filter;

		if ( ! isset( $wp_filter['logicoo_form_field_types'] ) || ! $wp_filter['logicoo_form_field_types'] instanceof \WP_Hook ) {
			return '';
		}

		$signature = '';

		foreach ( $wp_filter['logicoo_form_field_types']->callbacks as $priority => $callbacks ) {
			$signature .= $priority . ':' . implode( ',', array_keys( $callbacks ) ) . ';';
		}

		return $signature;
	}

	/**
	 * Tipi del core passati dal filtro, tenendo solo le voci valide.
	 *
	 * @return array<string, FieldTypeInterface>
	 */
	private static function build(): array {
		$core = self::core_types();

		/**
		 * Filtra la mappa dei tipi di campo disponibili.
		 *
		 * @param array<string, FieldTypeInterface> $types Tipi registrati, indicizzati per chiave.
		 */
		$filtered = apply_filters( 'logicoo_form_field_types', $core );

		// Un filtro scritto male non deve rendere fatale la pagina del form: si tengono solo le
		// istanze valide con chiave stringa, e con un risultato che non è un array si torna ai
		// tipi del core.
		if ( ! is_array( $filtered ) ) {
			self::log_invalid_filter_result( 'the filter did not return an array' );

			return $core;
		}

		$types = array();

		foreach ( $filtered as $key => $type ) {
			if ( is_string( $key ) && '' !== $key && $type instanceof FieldTypeInterface ) {
				$types[ $key ] = $type;
			}
		}

		if ( count( $types ) !== count( $filtered ) ) {
			self::log_invalid_filter_result( 'entries that are not field types were ignored' );
		}

		return $types;
	}

	/**
	 * Una sola riga nel registro errori per richiesta: `all()` è chiamata per ogni campo.
	 *
	 * @param string $reason Motivo, in inglese (registro tecnico).
	 * @return void
	 */
	private static function log_invalid_filter_result( string $reason ): void {
		static $logged = false;

		if ( $logged ) {
			return;
		}

		$logged = true;
		Logger::error( sprintf( 'logicoo_form_field_types: %s.', $reason ) );
	}

	/**
	 * Tipi di campo del core.
	 *
	 * @return array<string, FieldTypeInterface>
	 */
	private static function core_types(): array {
		return array(
			'text'           => new TextField(),
			'email'          => new EmailField(),
			'textarea'       => new TextareaField(),
			'select'         => new SelectField(),
			'checkbox'       => new CheckboxField(),
			'radio'          => new RadioField(),
			'text2col'       => new TextTwoColField(),
			'section'        => new SectionField(),
			'html'           => new HtmlField(),
			'file'           => new FileField(),
			'tel'            => new TelField(),
			'time'           => new TimeField(),
			'datemanual'     => new DateManualField(),
			'quantity'       => new QuantityField(),
			'total'          => new TotalField(),
			'total_quantity' => new TotalQuantityField(),
			'rating'         => new RatingField(),
			'signature'      => new SignatureField(),
			'url'            => new UrlField(),
			'hidden'         => new HiddenField(),
			'repeater'       => new RepeaterField(),
		);
	}

	/**
	 * Il tipo registrato per una chiave, o `null` se non esiste.
	 *
	 * @param string $type Chiave del tipo (es. `text`).
	 * @return FieldTypeInterface|null
	 */
	public static function get( string $type ): ?FieldTypeInterface {
		$types = self::all();

		return $types[ $type ] ?? null;
	}

	/**
	 * Indica se una chiave di tipo è registrata.
	 *
	 * @param string $type Chiave del tipo.
	 * @return bool
	 */
	public static function has( string $type ): bool {
		return null !== self::get( $type );
	}
}
