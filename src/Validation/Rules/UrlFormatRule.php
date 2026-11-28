<?php
/**
 * Regola: formato URL valido (schema http/https esplicito).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Validation\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Usata da `Fields\UrlField` solo in modalità rigorosa (`strict_format_enabled`,
 * docs/ARCHITECTURE.md §22.2, UR-003). `FILTER_VALIDATE_URL` da solo accetta
 * anche schemi diversi da `http`/`https` (`ftp://`, `mailto:`, …): la verifica
 * dello schema è quindi esplicita, non delegata al solo filtro nativo.
 */
final class UrlFormatRule implements RuleInterface {

	/**
	 * @param string               $value Valore già stringa, trim-ato, non vuoto.
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return string|null
	 */
	public function check( string $value, array $field ): ?string {
		$scheme = wp_parse_url( $value, PHP_URL_SCHEME );

		if ( false !== filter_var( $value, FILTER_VALIDATE_URL ) && in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return null;
		}

		return $this->messages( $field )['url'];
	}

	/**
	 * VE — testi della regola per questo campo, senza un valore da controllare (catalogo dei messaggi nella pagina,
	 * `Frontend\ErrorTexts`, docs/ARCHITECTURE.md §60): codice → messaggio, gli stessi che restituisce `check()`.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function messages( array $field ): array {
		return array(
			'url' => sprintf(
				/* translators: %s: field label. */
				__( 'The field "%s" must contain a valid web address (e.g. https://example.com).', 'logicoo-form' ),
				(string) ( $field['label'] ?? '' )
			),
		);
	}
}
