<?php
/**
 * Risoluzione del destinatario/Reply-To di una notifica email.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Email;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Risolve un destinatario statico (email letterale) o dinamico (valore di un
 * campo del formulario al momento dell'invio).
 *
 * **Sintassi di riferimento dinamico**: si usa **una sola sintassi**,
 * `{id_campo}` — la stessa già usata per i segnaposto in oggetto/corpo
 * (`PlaceholderReplacer`): un'unica convenzione da imparare, nessuna
 * perdita di capacità (l'amministratore può comunque scrivere un'email
 * letterale o un riferimento dinamico). Il campo "Reply-To" resta un
 * riferimento diretto all'id di un campo (bareword, popolato da un
 * `<select>` nel builder), mai un'email letterale.
 *
 * In entrambi i casi il valore risolto è sempre validato con `is_email()`
 * prima dell'uso — un riferimento a un campo che non contiene un'email
 * valida (o un'email letterale malformata) non produce alcun destinatario, mai un
 * invio con un destinatario non valido.
 *
 * B-04: un destinatario fisso può elencare più indirizzi separati da virgola; ognuno è validato da
 * solo, gli indirizzi non validi sono contati (`invalid_fixed_count()`) per segnalarli al salvataggio
 * e nel registro errori, mai scartati in silenzio.
 */
final class RecipientResolver {

	/**
	 * Pattern di un riferimento dinamico a un campo: l'intera stringa deve
	 * essere `{id_campo}`, nessun testo aggiuntivo prima/dopo (a differenza
	 * dei segnaposto in oggetto/corpo, che possono comparire ovunque nel
	 * testo) — il destinatario è un valore unico, non un template.
	 *
	 * @var string
	 */
	private const FIELD_REFERENCE_PATTERN = '/^\{([a-zA-Z0-9_\-]{1,64})\}$/';

	/**
	 * Risolve i destinatari (`to`) di una notifica.
	 *
	 * @param string                                             $raw     Valore grezzo salvato per `to` (indirizzi separati da virgola o `{id_campo}`).
	 * @param array<string, array{label: string, value: string}> $context Valori dei campi (`PlaceholderReplacer::build_context()`).
	 * @return array<int, string> Indirizzi validi, senza duplicati; vuoto se nessuno è valido.
	 */
	public static function resolve_recipients( string $raw, array $context ): array {
		$field_id = self::field_reference( $raw );

		if ( null !== $field_id ) {
			$email = self::resolve_field_email( $field_id, $context );

			return null === $email ? array() : array( $email );
		}

		$valid = array();

		foreach ( self::fixed_addresses( $raw ) as $address ) {
			if ( is_email( $address ) && ! in_array( $address, $valid, true ) ) {
				$valid[] = $address;
			}
		}

		return $valid;
	}

	/**
	 * Numero di indirizzi non validi in un destinatario fisso (0 per un riferimento a un campo).
	 *
	 * @param string $raw Valore grezzo salvato per `to`.
	 * @return int
	 */
	public static function invalid_fixed_count( string $raw ): int {
		if ( null !== self::field_reference( $raw ) ) {
			return 0;
		}

		$invalid = 0;

		foreach ( self::fixed_addresses( $raw ) as $address ) {
			if ( ! is_email( $address ) ) {
				++$invalid;
			}
		}

		return $invalid;
	}

	/**
	 * @param string $raw Indirizzi separati da virgola.
	 * @return array<int, string> Indirizzi senza spazi, voci vuote tolte.
	 */
	private static function fixed_addresses( string $raw ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ), 'strlen' ) );
	}

	/**
	 * Id del campo se il destinatario è un riferimento dinamico (`{id_campo}`),
	 * cioè un indirizzo scelto dal visitatore; `null` per un indirizzo fisso.
	 *
	 * @param string $raw Valore grezzo salvato per `to`.
	 * @return string|null
	 */
	public static function field_reference( string $raw ): ?string {
		return 1 === preg_match( self::FIELD_REFERENCE_PATTERN, trim( $raw ), $matches ) ? $matches[1] : null;
	}

	/**
	 * Risolve il Reply-To (sempre un riferimento a un campo, mai un'email
	 * letterale — coerente con il `<select>` del builder).
	 *
	 * @param string                                             $field_id Id del campo scelto come Reply-To (stringa vuota = nessuno).
	 * @param array<string, array{label: string, value: string}> $context  Valori dei campi.
	 * @return string|null
	 */
	public static function resolve_reply_to( string $field_id, array $context ): ?string {
		if ( '' === $field_id ) {
			return null;
		}

		return self::resolve_field_email( $field_id, $context );
	}

	/**
	 * @param string                                             $field_id Id del campo.
	 * @param array<string, array{label: string, value: string}> $context  Valori dei campi.
	 * @return string|null
	 */
	private static function resolve_field_email( string $field_id, array $context ): ?string {
		$value = (string) ( $context[ $field_id ]['value'] ?? '' );

		return is_email( $value ) ? $value : null;
	}
}
