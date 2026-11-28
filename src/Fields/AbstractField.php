<?php
/**
 * Implementazione di base delle proprietà comuni a ogni tipo di campo.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Places\PlaceSettings;
use LogicooForm\Sanitization\SubmittedTextSanitizer;
use LogicooForm\Validation\Rules\RequiredRule;
use LogicooForm\Validation\ServerValidationPipeline;
use LogicooForm\Validation\Rules\RuleInterface;
use LogicooForm\Validation\ValidationResult;

/**
 * Fattorizza le proprietà comuni a tutti i tipi di campo (etichetta,
 * descrizione, obbligatorietà, esclusione dati, larghezza colonna, logica
 * condizionale) e gli helper di markup condivisi.
 * Le classi concrete implementano solo le specificità del proprio tipo.
 *
 * `validate()` **non** è implementato qui in forma definitiva: sono forniti
 * due helper protetti, entrambi opzionali — `validate_text_value()`, usato
 * dai tipi a valore testuale singolo (text/email/textarea/tel/datemanual),
 * e `validate_choice_value()`, usato dai tipi a scelta (select/checkbox/
 * radio) — nessuno dei due è reso `final`/imposto a tutti i tipi: `file`
 * (valida su `$_FILES`, non su questo valore), `text2col` (2 sotto-campi
 * indipendenti) e i tipi senza dati (`section`/`html`) hanno una propria
 * logica di `validate()`, non componibile con questi helper.
 */
abstract class AbstractField implements FieldTypeInterface, ClientErrorTextsInterface {

	/**
	 * Lunghezza massima di default di un valore a riga singola (D-04).
	 *
	 * @var int
	 */
	public const MAX_LENGTH_SINGLE_LINE = 1000;

	/**
	 * Lunghezza massima di default di un'area di testo (D-04).
	 *
	 * @var int
	 */
	public const MAX_LENGTH_MULTI_LINE = 10000;

	/**
	 * Tetto del `maxlength` configurato nel campo (dimensione di una colonna `TEXT`).
	 *
	 * @var int
	 */
	public const MAX_LENGTH_CAP = 65535;

	/**
	 * Lunghezza massima, in caratteri, di ogni valore inviato per questo campo:
	 * il `maxlength` del campo se impostato (fino a `MAX_LENGTH_CAP`),
	 * altrimenti il default del tipo. `0` = nessun limite di caratteri (tipi
	 * senza un valore testuale del visitatore, o con un limite proprio).
	 * Applicata da `Validation\ServerValidationPipeline` prima di `validate()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return int
	 */
	public function max_value_length( array $field ): int {
		$default = $this->default_max_value_length();

		if ( 0 === $default ) {
			return 0;
		}

		$configured = (int) ( $field['maxlength'] ?? 0 );

		return $configured > 0 ? min( $configured, self::MAX_LENGTH_CAP ) : $default;
	}

	/**
	 * Default di `max_value_length()` per il tipo: riga singola, salvo override.
	 *
	 * @return int
	 */
	protected function default_max_value_length(): int {
		return self::MAX_LENGTH_SINGLE_LINE;
	}

	/**
	 * {@inheritDoc}
	 */
	public function default_properties(): array {
		return array_merge( self::common_default_properties(), $this->type_specific_default_properties() );
	}

	/**
	 * Proprietà comuni a tutti i tipi di campo.
	 *
	 * @return array<string, mixed>
	 */
	private static function common_default_properties(): array {
		return array(
			'label'             => __( 'New field', 'logicoo-form' ),
			'required'          => false,
			'cond_logic'        => 'and',
			'conditions'        => array(),
			'col_width'         => '1/1',
			'description'       => '',
			'desc_position'     => 'after_label',
			'exclude_from_data' => false,
		);
	}

	/**
	 * Proprietà di default specifiche del tipo concreto, unite a quelle
	 * comuni da `default_properties()`.
	 *
	 * @return array<string, mixed>
	 */
	abstract protected function type_specific_default_properties(): array;

	/**
	 * Sanitizzazione di default per un valore a stringa singola o ad array
	 * di stringhe — passo di sanitizzazione unico applicato a tutti i campi
	 * `field_*` in submission (`sanitize_textarea_field()` per gli scalari,
	 * `sanitize_text_field()` per ogni elemento di un array). Il valore
	 * arriva già senza slash (contratto di `FieldTypeInterface::sanitize_value()`).
	 * I tipi concreti possono sovrascrivere questo metodo se hanno
	 * bisogno di una sanitizzazione diversa.
	 *
	 * @param mixed                $raw_value Valore grezzo, già senza slash.
	 * @param array<string, mixed> $field     Configurazione del campo.
	 * @param array<string, mixed> $context   Contesto della submission (vedi `FieldTypeInterface::sanitize_value()`; ignorato da questa implementazione di default).
	 * @return string|string[]
	 */
	public function sanitize_value( $raw_value, array $field, array $context = array() ) {
		unset( $field, $context );

		// P-19 — come `sanitize_text_field()`/`sanitize_textarea_field()`, ma un "<" isolato resta testo.
		if ( is_array( $raw_value ) ) {
			return array_map(
				static function ( $item ): string {
					return is_scalar( $item ) ? SubmittedTextSanitizer::text( (string) $item ) : '';
				},
				$raw_value
			);
		}

		return SubmittedTextSanitizer::textarea( (string) $raw_value );
	}

	/**
	 * Sanitizzazione dei tipi a scelta (Selezione, Radio, Checkbox): un valore che corrisponde a un'opzione è salvato
	 * come l'etichetta di quell'opzione, carattere per carattere (P-09, P-19), anche se contiene tag o un "<"; il
	 * confronto è lo stesso della validazione (`comparable_choice()`). Un valore senza opzione (rifiutato dalla
	 * validazione) passa dalla sanitizzazione dei testi.
	 *
	 * @param mixed                $raw_value Valore grezzo: stringa, o array per la selezione multipla.
	 * @param array<string, mixed> $field     Configurazione del campo (con `options`).
	 * @return string|string[]
	 */
	protected function sanitize_choice_value( $raw_value, array $field ) {
		$labels    = array_column( ChoiceOptions::normalize( (array) ( $field['options'] ?? array() ) ), 'label' );
		$canonical = static function ( $item ) use ( $labels ): string {
			if ( ! is_scalar( $item ) ) {
				return '';
			}

			$comparable = self::comparable_choice( (string) $item );

			foreach ( $labels as $label ) {
				if ( '' !== $comparable && self::comparable_choice( (string) $label ) === $comparable ) {
					return (string) $label;
				}
			}

			return SubmittedTextSanitizer::text( (string) $item );
		};

		return is_array( $raw_value ) ? array_map( $canonical, $raw_value ) : $canonical( $raw_value );
	}

	/**
	 * VE — messaggi del campo per il catalogo nella pagina (docs/ARCHITECTURE.md §60). Predefinito: nessuno oltre a
	 * `required` e `invalid`, che `Frontend\ErrorTexts` aggiunge da solo; un tipo con regole proprie lo estende.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function client_error_texts( array $field ): array {
		unset( $field );

		return array();
	}

	/**
	 * VE — campo a scelta con posti (`Places\PlaceSettings`): messaggio per un'opzione esaurita, senza il nome
	 * dell'opzione (cambia con la scelta del visitatore; la pagina mostra già "Full" accanto all'opzione).
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	protected static function places_texts( array $field ): array {
		if ( ! PlaceSettings::read( $field )['enabled'] ) {
			return array();
		}

		return array(
			/* translators: %s: field label. */
			'places_full' => sprintf( __( 'The option chosen in "%s" is full: choose another option.', 'logicoo-form' ), (string) ( $field['label'] ?? '' ) ),
		);
	}

	/**
	 * Testi di un elenco di regole per il catalogo (`messages()` di ogni regola che lo ha), nello stesso ordine.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @param object[]             $rules Regole di `Validation\Rules\`.
	 * @return array<string, string>
	 */
	protected static function rule_texts( array $field, array $rules ): array {
		$texts = array();

		foreach ( $rules as $rule ) {
			if ( method_exists( $rule, 'messages' ) ) {
				$texts += $rule->messages( $field );
			}
		}

		return $texts;
	}

	/**
	 * Sequenza di validazione condivisa dai tipi a valore testuale singolo:
	 * prima l'obbligatorietà; se il valore è vuoto e non obbligatorio, è
	 * sempre valido e le regole aggiuntive non vengono nemmeno interpellate.
	 *
	 * @param string               $value Valore già stringa e trim-ato dal chiamante.
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @param RuleInterface[]      $rules Regole aggiuntive, interpellate solo se il valore non è vuoto.
	 * @return ValidationResult
	 */
	protected function validate_text_value( string $value, array $field, array $rules ): ValidationResult {
		$required_error = ( new RequiredRule() )->check( $value, $field );

		if ( null !== $required_error ) {
			return ValidationResult::failure( array( $required_error ) );
		}

		if ( '' === $value ) {
			return ValidationResult::success();
		}

		$errors = array();

		foreach ( $rules as $rule ) {
			$error = $rule->check( $value, $field );

			if ( null !== $error ) {
				$errors[] = $error;
			}
		}

		return array() === $errors ? ValidationResult::success() : ValidationResult::failure( $errors );
	}

	/**
	 * Obbligatorietà per i tipi a scelta (select/checkbox/radio): "almeno
	 * un'opzione" per la modalità multipla (array), "un valore non vuoto"
	 * per la modalità singola. Ogni valore non vuoto deve essere l'etichetta di
	 * un'opzione del campo (P-09): il valore salvato è l'etichetta, e le
	 * notifiche, i totali e la mappatura dei prodotti dell'addon la leggono così.
	 *
	 * @param mixed                $value    Valore grezzo (stringa o array a seconda di `$multiple`).
	 * @param array<string, mixed> $field    Configurazione del campo.
	 * @param bool                 $multiple Se il campo accetta più valori selezionati.
	 * @return ValidationResult
	 */
	protected function validate_choice_value( $value, array $field, bool $multiple ): ValidationResult {
		if ( $multiple ) {
			$values = is_array( $value )
				? array_values(
					array_filter(
						$value,
						static function ( $item ): bool {
							return '' !== trim( (string) $item );
						}
					)
				)
				: array();
		} else {
			$single = is_string( $value ) ? trim( $value ) : '';
			$values = '' !== $single ? array( $single ) : array();
		}

		if ( ! empty( $field['required'] ) && array() === $values ) {
			return ValidationResult::failure( array( $this->required_message( $field ) ) );
		}

		$labels = array_map(
			static function ( array $option ): string {
				return self::comparable_choice( $option['label'] );
			},
			ChoiceOptions::normalize( (array) ( $field['options'] ?? array() ) )
		);

		foreach ( $values as $item ) {
			if ( ! in_array( self::comparable_choice( (string) $item ), $labels, true ) ) {
				return ValidationResult::failure( array( ServerValidationPipeline::invalid_value_message( $field ) ) );
			}
		}

		return ValidationResult::success();
	}

	/**
	 * Forma di confronto tra valore inviato ed etichetta: senza spazi ai bordi e con le entità HTML decodificate,
	 * perché alcuni hosting o temi convertono `&` e le virgolette in entità nei dati inviati.
	 *
	 * @param string $text Valore inviato o etichetta.
	 * @return string
	 */
	private static function comparable_choice( string $text ): string {
		return trim( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string
	 */
	private function required_message( array $field ): string {
		return RequiredRule::message( $field );
	}

	/**
	 * Involucro di markup condiviso: label associata programmaticamente
	 * (`for`/`id`, REQ-T-05) e descrizione posizionata secondo
	 * `desc_position`.
	 *
	 * Con `$as_group` (Radio, Checkbox, stelle di Valutazione: più controlli
	 * per un solo titolo) il titolo non è un `<label for>` — il primo
	 * controllo avrebbe due etichette, il titolo e il testo dell'opzione, e
	 * alcuni screen reader ne leggono una sola — ma un elemento con id
	 * collegato al contenitore `role="group"` tramite `aria-labelledby`. Ogni
	 * controllo resta con la sola etichetta della propria opzione.
	 *
	 * @param array<string, mixed> $field      Configurazione del campo.
	 * @param string               $input_html Markup già pronto del controllo (input/textarea/...).
	 * @param bool                 $as_group   Titolo del campo per un gruppo di controlli (vedi sopra).
	 * @return string
	 */
	protected function render_wrapper( array $field, string $input_html, bool $as_group = false ): string {
		$input_id         = $this->field_input_id( $field );
		$description      = (string) ( $field['description'] ?? '' );
		$description_id   = $input_id . '-description';
		$description_html = FieldDescription::to_html( $description );
		$description_html = '' !== $description_html
			? '<p class="logicoo-form-field-description" id="' . esc_attr( $description_id ) . '">' . $description_html . '</p>'
			: '';

		// M-17 — errori di un invio senza JavaScript (`Frontend\FormRenderer::render_field()`), sotto il controllo.
		$errors     = array_filter( array_map( 'strval', (array) ( $field['_errors'] ?? array() ) ), 'strlen' );
		$error_id   = $input_id . '-error';
		$error_html = array() !== $errors
			? '<p class="logicoo-form-field-error" id="' . esc_attr( $error_id ) . '">' . esc_html( implode( ' ', $errors ) ) . '</p>'
			: '';

		// M-18 — descrizione ed errore letti dagli screen reader insieme al controllo (o al gruppo).
		$described_by = trim( ( '' !== $description_html ? $description_id : '' ) . ' ' . ( '' !== $error_html ? $error_id : '' ) );
		$aria         = ( '' !== $described_by ? ' aria-describedby="' . esc_attr( $described_by ) . '"' : '' ) . ( '' !== $error_html ? ' aria-invalid="true"' : '' );

		$after_label = 'after_field' !== ( $field['desc_position'] ?? 'after_label' ) ? $description_html : '';
		$after_field = 'after_field' === ( $field['desc_position'] ?? 'after_label' ) ? $description_html : '';
		$classes     = 'logicoo-form-field logicoo-form-field--' . ( $field['type'] ?? $this->type() ) . ( '' !== $error_html ? ' logicoo-form-field--invalid' : '' );

		if ( $as_group ) {
			$label_id = $input_id . '-label';

			// Descrizione ed errore anche sul primo controllo (quello con `field_input_id()`, a cui porta il link del
			// riepilogo): NVDA, entrando in un `role="group"`, legge il nome del gruppo ma non la sua descrizione.
			if ( '' !== $described_by ) {
				$input_html = self::with_control_attributes( $input_html, $input_id, ' aria-describedby="' . esc_attr( $described_by ) . '"' );
			}

			return sprintf(
				'<div class="%1$s" role="group" aria-labelledby="%2$s"%8$s><span class="logicoo-form-field-label" id="%2$s">%3$s%4$s</span>%5$s%6$s%9$s%7$s</div>',
				esc_attr( $classes ),
				esc_attr( $label_id ),
				esc_html( (string) ( $field['label'] ?? '' ) ),
				$this->required_mark( $field ),
				$after_label,
				$input_html,
				$after_field,
				$aria,
				$error_html
			);
		}

		return sprintf(
			'<div class="%1$s"><label class="logicoo-form-field-label" for="%2$s">%3$s%4$s</label>%5$s%6$s%8$s%7$s</div>',
			esc_attr( $classes ),
			esc_attr( $input_id ),
			esc_html( (string) ( $field['label'] ?? '' ) ),
			$this->required_mark( $field ),
			$after_label,
			self::with_control_attributes( $input_html, $input_id, $aria ),
			$after_field,
			$error_html
		);
	}

	/**
	 * Aggiunge `aria-describedby`/`aria-invalid` al controllo con l'id generato da `field_input_id()` (il primo
	 * elemento con quell'id nel markup del tipo). Un controllo che ha già un proprio `aria-describedby` (per
	 * esempio lo slider della Valutazione) lo tiene: gli id si uniscono.
	 *
	 * @param string $input_html Markup del controllo.
	 * @param string $input_id   Id del controllo.
	 * @param string $aria       Attributi da aggiungere (già escapati), vuoto se nessuno.
	 * @return string
	 */
	private static function with_control_attributes( string $input_html, string $input_id, string $aria ): string {
		if ( '' === $aria ) {
			return $input_html;
		}

		$marker   = 'id="' . esc_attr( $input_id ) . '"';
		$position = strpos( $input_html, $marker );

		if ( false === $position ) {
			return $input_html;
		}

		$tag_end = strpos( $input_html, '>', $position );
		$tag     = false === $tag_end ? '' : substr( $input_html, $position, $tag_end - $position );

		if ( 1 === preg_match( '/aria-describedby="([^"]*)"/', $tag, $existing ) && 1 === preg_match( '/aria-describedby="([^"]*)"/', $aria, $added ) ) {
			$merged = str_replace( $existing[0], 'aria-describedby="' . trim( $existing[1] . ' ' . $added[1] ) . '"', $tag );
			$aria   = (string) preg_replace( '/\s*aria-describedby="[^"]*"/', '', $aria );

			return substr( $input_html, 0, $position ) . str_replace( $marker, $marker . $aria, $merged ) . substr( $input_html, (int) $tag_end );
		}

		return substr( $input_html, 0, $position ) . $marker . $aria . substr( $input_html, $position + strlen( $marker ) );
	}

	/**
	 * Asterisco visivo per un campo obbligatorio (solo visivo, `aria-hidden`:
	 * l'informazione "obbligatorio" è già veicolata agli screen reader
	 * dall'attributo HTML nativo `required` sul controllo — duplicarla qui
	 * la farebbe annunciare due volte).
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string
	 */
	protected function required_mark( array $field ): string {
		if ( empty( $field['required'] ) ) {
			return '';
		}

		return ' <span class="logicoo-form-required-mark" aria-hidden="true">*</span>';
	}

	/**
	 * Id HTML del controllo di un campo, univoco nella pagina — anche
	 * quando lo stesso formulario (stessi id di campo) compare più volte
	 * nella stessa pagina: `Frontend\FormRenderer::render_field()` inietta
	 * `_dom_instance` (mai un campo reale della struttura, solo un dato di
	 * rendering) prima di chiamare `render()`; se assente (es. un contesto
	 * diverso dal frontend reale) l'id è quello del campo, senza suffisso.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string
	 */
	protected function field_input_id( array $field ): string {
		$id       = 'logicoo-form-field-' . sanitize_html_class( (string) ( $field['id'] ?? '' ) );
		$instance = (string) ( $field['_dom_instance'] ?? '' );

		return '' !== $instance ? $id . '-' . sanitize_html_class( $instance ) : $id;
	}

	/**
	 * Nome del controllo HTML — convenzione `field_{id}` usata sia in
	 * frontend sia in submission (`Submission\SubmissionRequest`) per
	 * riconoscere i campi noti nel `$_POST`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string
	 */
	protected function field_name( array $field ): string {
		return 'field_' . sanitize_key( (string) ( $field['id'] ?? '' ) );
	}
}
