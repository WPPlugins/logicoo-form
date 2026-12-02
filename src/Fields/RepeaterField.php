<?php
/**
 * Tipo di campo: gruppo ripetibile.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Calculation\TotalCalculator;
use LogicooForm\Form\RepeaterExpander;
use LogicooForm\Support\EntryDataKeys;
use LogicooForm\Validation\ValidationResult;

/**
 * Gruppo ripetibile (`SPECIFICATION.md` §32, `ARCHITECTURE.md` §31): contenitore di campi figli in `fields[]` che il
 * visitatore può ripetere da `min` a `max` volte. Si usa solo con la funzione `repeater` del form accesa
 * (`Form\FormFeatures`, RP-001).
 *
 * I figli si valutano come campi "virtuali" di primo livello, uno per riga (`ARCHITECTURE.md` §31.1): questa classe
 * descrive solo il contenitore e le sue regole (limiti, tipi ammessi, id riservati).
 */
final class RepeaterField extends AbstractField {

	/**
	 * Chiave del tipo.
	 *
	 * @var string
	 */
	public const TYPE = 'repeater';

	/**
	 * Tipi che non possono stare in un gruppo (RP-003): niente gruppi annidati, i totali restano fuori dalle righe.
	 *
	 * @var string[]
	 */
	public const EXCLUDED_CHILD_TYPES = array( self::TYPE, 'total', 'total_quantity' );

	/**
	 * Tipi del core che possono stare in un gruppo (RP-003). Un tipo di un addon entra solo se implementa
	 * `RepeatableInterface` (RP-019).
	 *
	 * @var string[]
	 */
	public const CORE_CHILD_TYPES = array( 'text', 'email', 'textarea', 'select', 'checkbox', 'radio', 'text2col', 'section', 'html', 'file', 'tel', 'time', 'datemanual', 'quantity', 'rating', 'signature', 'url', 'hidden' );

	/**
	 * Tetto rigido delle righe, qualunque impostazione (RP-005: scelta fra 20, 50 e 100).
	 *
	 * @var int
	 */
	public const HARD_CEILING = 100;

	/**
	 * Tetto predefinito delle impostazioni del plugin (`logicoo_form_repeater_ceiling`).
	 *
	 * @var int
	 */
	public const DEFAULT_CEILING = 20;

	/**
	 * Id riservati ai campi virtuali delle righe (`C__r{chiave}`, `C__rx` per la riga modello): nessun id reale può
	 * finire così (`Form\StructureSanitizer`).
	 *
	 * @var string
	 */
	private const VIRTUAL_ID_PATTERN = '/__r(?:\d+|x)$/';

	/**
	 * {@inheritDoc}
	 *
	 * Il gruppo non ha un valore testuale proprio.
	 */
	protected function default_max_value_length(): int {
		return 0;
	}

	/**
	 * {@inheritDoc}
	 */
	public function type(): string {
		return self::TYPE;
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Repeatable group', 'logicoo-form' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * I testi vuoti valgono i default tradotti al momento della visualizzazione ("Add", "Item {n}", "Remove").
	 */
	protected function type_specific_default_properties(): array {
		return array(
			'label'                      => __( 'Items', 'logicoo-form' ),
			'fields'                     => array(),
			'min'                        => 1,
			'max'                        => 10,
			'add_label'                  => '',
			'item_title'                 => '',
			'remove_label'               => '',
			'subtotal'                   => false,
			'subtotal_quantity_field_id' => '',
			'add_full_width'             => false,
			'hide_duplicate'             => false,
			'hide_collapse'              => false,
			'hide_move'                  => false,
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * Un gruppo occupa sempre tutta la larghezza e non è "obbligatorio": lo dice il suo minimo di righe (RP-004).
	 */
	public function default_properties(): array {
		$properties = parent::default_properties();

		unset( $properties['required'], $properties['col_width'] );

		return $properties;
	}

	/**
	 * {@inheritDoc}
	 *
	 * I valori delle righe passano dai figli (`ARCHITECTURE.md` §31.3), mai da qui.
	 */
	public function sanitize_value( $raw_value, array $field, array $context = array() ) {
		unset( $raw_value, $field, $context );

		return '';
	}

	/**
	 * {@inheritDoc}
	 *
	 * Nella forma espansa (`Form\RepeaterExpander`) il valore è il numero di righe e il gruppo porta il minimo
	 * effettivo: con meno righe l'errore va sul gruppo (`ARCHITECTURE.md` §31.3 punto 2). Le righe oltre il massimo
	 * sono una manomissione, rifiutata prima (`Submission\SubmissionController`).
	 */
	public function validate( $value, array $field, array $context = array() ): ValidationResult {
		unset( $context );

		$min   = (int) ( $field['_lf_min'] ?? 0 );
		$count = is_numeric( $value ) ? (int) $value : 0;

		if ( $count >= $min ) {
			return ValidationResult::success();
		}

		return ValidationResult::failure(
			array(
				sprintf(
					/* translators: 1: group label, 2: minimum number of items. */
					_n( '%1$s: at least %2$d item is required.', '%1$s: at least %2$d items are required.', $min, 'logicoo-form' ),
					(string) ( $field['label'] ?? '' ),
					$min
				),
			)
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * Il rendering delle righe arriva con la milestone M2 (`ARCHITECTURE.md` §31.4).
	 */
	public function render( array $field, array $context = array() ): string {
		$group_id = (string) ( $field['id'] ?? '' );
		$min      = (int) ( $field['_lf_min'] ?? 1 );
		$max      = (int) ( $field['_lf_max'] ?? 10 );
		$rows     = (array) ( $context['rows'] ?? array() );
		$count    = count( $rows );
		$base_id  = $this->field_input_id( $field );
		$labels   = self::labels( $field );
		$title    = self::item_title( $field );

		$rows_html = '';

		foreach ( $rows as $row ) {
			$rows_html .= $this->render_row( $field, $base_id, (string) $row['key'], (string) $row['title'], (string) $row['html'], $labels, $count > $min );
		}

		$at_max   = $count >= $max;
		$template = $this->render_row( $field, $base_id, 'x', $title, (string) ( $context['template'] ?? '' ), $labels, true );

		$inner = sprintf(
			'<div class="logicoo-form-repeater" data-lf-repeater="%1$s" data-min="%2$d" data-max="%3$d" data-item-title="%4$s">'
			. '<input type="hidden" name="%5$s" value="%6$s" data-lf-rows>'
			. '<div class="logicoo-form-repeater-rows" data-lf-repeater-rows>%7$s</div>'
			. '<template data-lf-row-template>%8$s</template>%14$s'
			. '<p class="logicoo-form-repeater-status" data-lf-repeater-status%9$s>%10$s</p>'
			. '<p class="logicoo-form-visually-hidden" aria-live="polite" data-lf-repeater-live></p>'
			. '<div class="logicoo-form-repeater-footer"><button type="submit" class="logicoo-form-button logicoo-form-repeater-add%13$s" name="lf_repeat_add" value="%1$s" formnovalidate data-lf-repeater-add%11$s>%12$s</button></div>'
			. '</div>',
			esc_attr( $group_id ),
			$min,
			$max,
			esc_attr( $title ),
			esc_attr( RepeaterExpander::ROWS_INPUT_PREFIX . sanitize_key( $group_id ) ),
			esc_attr( implode( ',', array_map( 'strval', array_column( $rows, 'key' ) ) ) ),
			$rows_html,
			$template,
			$at_max ? '' : ' hidden',
			esc_html( self::max_message( $max ) ),
			$at_max ? ' disabled' : '',
			esc_html( $labels['add'] ),
			self::flag( $field, 'add_full_width' ) ? ' logicoo-form-repeater-add--full' : '',
			// ML-007 — testi della riga modello, titoli delle righe e annunci (M3c) nel documento, per i traduttori dell'HTML.
			\LogicooForm\Frontend\PageTexts::row_texts( $group_id, $template ) . \LogicooForm\Frontend\PageTexts::row_titles( $group_id, $title, $max )
				. \LogicooForm\Frontend\PageTexts::row_notices( $group_id, $title, $max, \LogicooForm\Frontend\Assets::ui_strings() )
		);

		return $this->render_wrapper( $field, $inner, true );
	}

	/**
	 * Titolo delle righe con i segnaposto (`{n}`, `{id_figlio}`): quello del gruppo o "Item {n}" (RP-004, RP-007).
	 *
	 * @param array<string, mixed> $field Configurazione del gruppo.
	 * @return string
	 */
	public static function item_title( array $field ): string {
		$title = trim( (string) ( $field['item_title'] ?? '' ) );

		/* translators: {n} is a placeholder for the item number; keep it as it is. */
		return '' !== $title ? $title : __( 'Item {n}', 'logicoo-form' );
	}

	/**
	 * Testi dei pulsanti: quelli del gruppo o i default tradotti (RP-004).
	 *
	 * @param array<string, mixed> $field Configurazione del gruppo.
	 * @return array{add: string, remove: string}
	 */
	private static function labels( array $field ): array {
		$add    = trim( (string) ( $field['add_label'] ?? '' ) );
		$remove = trim( (string) ( $field['remove_label'] ?? '' ) );

		return array(
			'add'    => '' !== $add ? $add : __( 'Add', 'logicoo-form' ),
			'remove' => '' !== $remove ? $remove : __( 'Remove', 'logicoo-form' ),
		);
	}

	/**
	 * @param int $max Massimo effettivo delle righe.
	 * @return string
	 */
	private static function max_message( int $max ): string {
		/* translators: %d: maximum number of items. */
		return sprintf( _n( 'You can add up to %d item.', 'You can add up to %d items.', $max, 'logicoo-form' ), $max );
	}

	/**
	 * Un blocco (RP-006): titolo, azioni, campi. Le azioni che servono solo con JavaScript (Su, Giù, Duplica,
	 * Comprimi) partono nascoste e le mostra `repeater.js`; Rimuovi è un pulsante di invio, nascosto quando le righe
	 * sono al minimo. Un'azione nascosta dalle opzioni del gruppo (RP-031…033) non si stampa affatto.
	 *
	 * @param array<string, mixed>               $field     Configurazione del gruppo.
	 * @param string                             $base_id   Id HTML del gruppo.
	 * @param string                             $key       Chiave della riga (`x` per il modello).
	 * @param string                             $title     Titolo già risolto (con i segnaposto per il modello).
	 * @param string                             $fields    Markup dei figli.
	 * @param array{add: string, remove: string} $labels    Testi dei pulsanti.
	 * @param bool                               $removable Se Rimuovi si mostra.
	 * @return string
	 */
	private function render_row( array $field, string $base_id, string $key, string $title, string $fields, array $labels, bool $removable ): string {
		$row_id = $base_id . '-row-' . $key;

		$actions = '';

		if ( ! self::flag( $field, 'hide_move' ) ) {
			$actions .= sprintf(
				'<button type="button" class="logicoo-form-repeater-action" data-lf-row-action="up" hidden>%1$s</button>'
				. '<button type="button" class="logicoo-form-repeater-action" data-lf-row-action="down" hidden>%2$s</button>',
				esc_html__( 'Move up', 'logicoo-form' ),
				esc_html__( 'Move down', 'logicoo-form' )
			);
		}

		if ( ! self::flag( $field, 'hide_duplicate' ) ) {
			$actions .= sprintf(
				'<button type="button" class="logicoo-form-repeater-action" data-lf-row-action="duplicate" hidden>%s</button>',
				esc_html__( 'Duplicate', 'logicoo-form' )
			);
		}

		if ( ! self::flag( $field, 'hide_collapse' ) ) {
			$actions .= sprintf(
				'<button type="button" class="logicoo-form-repeater-action" data-lf-row-action="collapse" aria-expanded="true" aria-controls="%1$s" hidden>%2$s</button>',
				esc_attr( $row_id . '-body' ),
				esc_html__( 'Collapse', 'logicoo-form' )
			);
		}

		$actions .= sprintf(
			'<button type="submit" class="logicoo-form-repeater-action logicoo-form-repeater-remove" name="lf_repeat_remove" value="%1$s" formnovalidate data-lf-row-action="remove"%2$s>%3$s</button>',
			esc_attr( (string) ( $field['id'] ?? '' ) . ':' . $key ),
			$removable ? '' : ' hidden',
			esc_html( $labels['remove'] )
		);

		// RP-014 — subtotale della riga: lo calcola e lo mostra `form-core.js` (il server lo ricalcola e lo salva).
		$subtotal = self::has_subtotal( $field )
			? sprintf(
				'<p class="logicoo-form-repeater-row-subtotal" hidden>%1$s <output data-lf-row-subtotal></output></p>',
				esc_html__( 'Subtotal:', 'logicoo-form' )
			)
			: '';

		return sprintf(
			'<div class="logicoo-form-repeater-row" id="%1$s" data-lf-row="%2$s" role="group" aria-labelledby="%3$s">'
			. '<div class="logicoo-form-repeater-row-header"><span class="logicoo-form-repeater-row-title" id="%3$s" data-lf-row-title>%4$s</span><div class="logicoo-form-repeater-row-actions">%5$s</div></div>'
			. '<div class="logicoo-form-repeater-row-body logicoo-form-fields" id="%6$s" data-lf-row-body>%7$s%8$s</div></div>',
			esc_attr( $row_id ),
			esc_attr( $key ),
			esc_attr( $row_id . '-title' ),
			esc_html( $title ),
			$actions,
			esc_attr( $row_id . '-body' ),
			$fields,
			$subtotal
		);
	}

	/**
	 * Minimo e massimo effettivi delle righe di un gruppo: `0 ≤ min ≤ max ≤ tetto`, `max ≥ 1`.
	 *
	 * @param array<string, mixed> $field   Configurazione del gruppo.
	 * @param int                  $ceiling Tetto delle impostazioni del plugin.
	 * @return array{0: int, 1: int}
	 */
	public static function bounds( array $field, int $ceiling ): array {
		$ceiling = max( 1, min( self::HARD_CEILING, $ceiling ) );
		$max     = self::int_or( $field['max'] ?? null, 10 );
		$max     = max( 1, min( $ceiling, $max ) );
		$min     = self::int_or( $field['min'] ?? null, 1 );
		$min     = max( 0, min( $max, $min ) );

		return array( $min, $max );
	}

	/**
	 * Figlio di un gruppo cercato per id, con `_lf_parent` = id del gruppo (RP-023: Quantità di un gruppo come sorgente
	 * di una regola di limite); `null` se nessun gruppo lo contiene.
	 *
	 * @param array<string, array<string, mixed>> $fields_by_id Campi di primo livello.
	 * @param string                              $child_id     Id cercato.
	 * @return array<string, mixed>|null
	 */
	public static function child_with_parent( array $fields_by_id, string $child_id ): ?array {
		foreach ( $fields_by_id as $group_id => $group ) {
			if ( self::TYPE !== ( $group['type'] ?? '' ) ) {
				continue;
			}

			foreach ( RepeaterExpander::children( $group ) as $child ) {
				if ( $child_id === (string) $child['id'] ) {
					$child[ RepeaterExpander::PARENT ] = (string) $group_id;

					return $child;
				}
			}
		}

		return null;
	}

	/**
	 * Se il gruppo mostra e salva il subtotale per riga (RP-014).
	 *
	 * @param array<string, mixed> $field Configurazione del gruppo.
	 * @return bool
	 */
	public static function has_subtotal( array $field ): bool {
		return self::flag( $field, 'subtotal' );
	}

	/**
	 * Valore di una casella del pannello del gruppo (subtotale RP-014, opzioni dei pulsanti RP-030…033): assente = spenta.
	 *
	 * @param array<string, mixed> $field Configurazione del gruppo.
	 * @param string               $key   Chiave dell'opzione.
	 * @return bool
	 */
	public static function flag( array $field, string $key ): bool {
		return in_array( $field[ $key ] ?? false, array( true, 1, '1', 'true' ), true );
	}

	/**
	 * Campo Totale di cui il subtotale per riga usa il formato (RP-014): il primo Totale del form, `null` se non ce
	 * n'è nessuno (numero senza decimali).
	 *
	 * @param array<int|string, array<string, mixed>> $fields Campi di primo livello.
	 * @return array<string, mixed>|null
	 */
	public static function subtotal_format_source( array $fields ): ?array {
		foreach ( $fields as $field ) {
			if ( is_array( $field ) && 'total' === ( $field['type'] ?? '' ) ) {
				return $field;
			}
		}

		return null;
	}

	/**
	 * Subtotale formattato di ogni riga (RP-014, chiave `_subtotal`) nei dati raccolti in forma a righe: righe nella
	 * posizione di `_lf_rows`, calcolo sulla forma espansa (`TotalCalculator::compute_row_subtotal()`).
	 *
	 * @param array<string, mixed>                $entry_data   Dati in forma a righe (`RepeaterExpander::fold()`).
	 * @param array<string, array<string, mixed>> $fields_by_id Campi in forma espansa.
	 * @param array<string, mixed>                $submitted    Valori in forma espansa.
	 * @return array<string, mixed>
	 */
	public static function add_subtotals( array $entry_data, array $fields_by_id, array $submitted ): array {
		$format     = TotalField::format_config( self::subtotal_format_source( $fields_by_id ) );
		$calculator = new TotalCalculator();

		foreach ( $fields_by_id as $field_id => $field ) {
			if ( self::TYPE !== ( $field['type'] ?? '' ) || ! self::has_subtotal( $field ) || ! isset( $entry_data[ $field_id ] ) || ! is_array( $entry_data[ $field_id ] ) ) {
				continue;
			}

			foreach ( array_values( (array) ( $field[ RepeaterExpander::ROWS ] ?? array() ) ) as $position => $row_key ) {
				if ( isset( $entry_data[ $field_id ][ $position ] ) && is_array( $entry_data[ $field_id ][ $position ] ) ) {
					$entry_data[ $field_id ][ $position ][ EntryDataKeys::SUBTOTAL ] = TotalField::format_total( $calculator->compute_row_subtotal( $field, $fields_by_id, $submitted, $row_key ), $format );
				}
			}
		}

		return $entry_data;
	}

	/**
	 * Se un tipo può stare dentro un gruppo nella struttura salvata (`FormStructure`, `StructureSanitizer`, che non
	 * conoscono i tipi registrati): esclusi solo gruppi e totali. Se un figlio si può anche usare lo decide
	 * `supports_child()`.
	 *
	 * @param string $type Chiave del tipo.
	 * @return bool
	 */
	public static function accepts_child_type( string $type ): bool {
		return '' !== $type && ! in_array( $type, self::EXCLUDED_CHILD_TYPES, true );
	}

	/**
	 * Se un tipo registrato può essere usato dentro un gruppo (RP-003, RP-019): un tipo del core ammesso, oppure un
	 * tipo di un addon che implementa `RepeatableInterface`.
	 *
	 * @param FieldTypeInterface $field_type Tipo registrato.
	 * @return bool
	 */
	public static function supports_child( FieldTypeInterface $field_type ): bool {
		$type = $field_type->type();

		// UR-C1 — un valore sensibile non entra in un gruppo (id di riga, stato del browser, righe ripresentate).
		if ( ! self::accepts_child_type( $type ) || $field_type instanceof SensitiveValueInterface ) {
			return false;
		}

		return in_array( $type, self::CORE_CHILD_TYPES, true ) || $field_type instanceof RepeatableInterface;
	}

	/**
	 * Tipi registrati che il builder offre dentro un gruppo, nell'ordine del registro.
	 *
	 * @param array<string, FieldTypeInterface> $registered Tipi registrati, per chiave.
	 * @return string[]
	 */
	public static function builder_child_types( array $registered ): array {
		$types = array();

		foreach ( $registered as $key => $field_type ) {
			if ( $field_type instanceof FieldTypeInterface && self::supports_child( $field_type ) ) {
				$types[] = (string) $key;
			}
		}

		return $types;
	}

	/**
	 * Tetto delle righe dalle impostazioni del plugin (`logicoo_form_repeater_ceiling`, RP-005).
	 *
	 * @param mixed $setting Valore dell'impostazione.
	 * @return int
	 */
	public static function ceiling( $setting ): int {
		$ceiling = is_numeric( $setting ) ? (int) $setting : self::DEFAULT_CEILING;

		return in_array( $ceiling, array( 20, 50, 100 ), true ) ? $ceiling : self::DEFAULT_CEILING;
	}

	/**
	 * Se un id ha la forma riservata ai campi virtuali delle righe.
	 *
	 * @param string $id Id di un campo.
	 * @return bool
	 */
	public static function is_virtual_id( string $id ): bool {
		return 1 === preg_match( self::VIRTUAL_ID_PATTERN, $id );
	}

	/**
	 * @param mixed $raw      Valore grezzo.
	 * @param int   $fallback Valore se `$raw` non è un intero.
	 * @return int
	 */
	private static function int_or( $raw, int $fallback ): int {
		if ( is_int( $raw ) ) {
			return $raw;
		}

		return is_string( $raw ) && 1 === preg_match( '/^-?\d{1,6}$/', $raw ) ? (int) $raw : $fallback;
	}
}
