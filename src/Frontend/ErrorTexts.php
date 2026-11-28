<?php
/**
 * Catalogo nascosto dei messaggi d'errore di un campo, scritto nella pagina.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Frontend;

use LogicooForm\Fields\ClientErrorTextsInterface;
use LogicooForm\Fields\FieldTypeInterface;
use LogicooForm\Validation\Rules\RequiredRule;
use LogicooForm\Validation\ServerValidationPipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * VE (docs/SPECIFICATION.md §60, docs/ARCHITECTURE.md §60): il browser non contiene testi d'errore. Per ogni campo il
 * server scrive qui, nascosti, i messaggi che il campo può dare, presi dalle stesse funzioni della validazione del
 * server; il browser copia quello giusto sotto il campo e nel riepilogo. Essendo testo dell'HTML, lo traducono anche
 * gli strumenti che traducono la pagina (nel browser o sul server), non solo le traduzioni di WordPress.
 *
 * Regole nate dalla prova M1 (§60.1): ogni messaggio è un blocco a sé (`<p>`), perché messaggi affiancati in un solo
 * contenitore vengono tradotti come una frase unica; nessuna parte variabile dentro la frase.
 */
final class ErrorTexts {

	/**
	 * Codici ammessi: anche chiave nel JavaScript (`data-lf-error`).
	 */
	private const CODE_PATTERN = '/^[a-z0-9_]{1,64}$/';

	/**
	 * `data-lf-error-texts` del catalogo del form (introduzione del riepilogo, "Salva e continua"), figlio diretto del
	 * contenitore del form e fuori da ogni colonna: non si confonde con il catalogo di un sotto-campo.
	 */
	public const FORM_OWNER = '_form';

	/**
	 * Messaggi del campo: quelli del tipo, più `required` se il campo è obbligatorio e `invalid` come ripiego.
	 *
	 * @param array<string, mixed> $field Configurazione del campo (per un figlio di un gruppo, con l'etichetta del
	 *                                    solo sotto-campo).
	 * @param FieldTypeInterface   $type  Tipo del campo.
	 * @return array<string, string> Codice → messaggio.
	 */
	public static function for_field( array $field, FieldTypeInterface $type ): array {
		$texts = array();

		if ( ! empty( $field['required'] ) ) {
			$texts['required'] = RequiredRule::message( $field );
		}

		if ( $type instanceof ClientErrorTextsInterface ) {
			foreach ( $type->client_error_texts( $field ) as $code => $text ) {
				if ( is_string( $code ) && 1 === preg_match( self::CODE_PATTERN, $code ) && is_scalar( $text ) && '' !== trim( (string) $text ) ) {
					$texts[ $code ] = (string) $text;
				}
			}
		}

		$texts += array( 'invalid' => ServerValidationPipeline::invalid_value_message( $field ) );

		return $texts;
	}

	/**
	 * Markup del catalogo: un contenitore nascosto con un paragrafo per messaggio.
	 *
	 * @param array<string, string> $texts Codice → messaggio (`for_field()`).
	 * @param string                $owner Id del sotto-campo per il catalogo dei figli di un gruppo, vuoto per il
	 *                                     campo stesso.
	 * @return string
	 */
	public static function to_html( array $texts, string $owner = '' ): string {
		$items = '';

		foreach ( $texts as $code => $text ) {
			if ( is_string( $code ) && 1 === preg_match( self::CODE_PATTERN, $code ) ) {
				$items .= '<p data-lf-error="' . esc_attr( $code ) . '">' . esc_html( (string) $text ) . '</p>';
			}
		}

		if ( '' === $items ) {
			return '';
		}

		return '<div class="logicoo-form-error-texts" hidden data-lf-error-texts="' . esc_attr( $owner ) . '">' . $items . '</div>';
	}
}
