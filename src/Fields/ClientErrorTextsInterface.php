<?php
/**
 * Testi d'errore di un tipo di campo per il catalogo dei messaggi nella pagina.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * VE (docs/ARCHITECTURE.md §60): un tipo di campo dichiara i messaggi d'errore che il campo può dare, già completi
 * (etichetta e numeri della configurazione dentro la frase, nessuna parte variabile scelta dal visitatore), così il
 * core li scrive nascosti nella pagina e il browser li mostra senza comporre testo: li traduce ogni strumento di
 * traduzione, anche quelli che lavorano sull'HTML. I tipi del core la ricevono da `AbstractField`.
 */
interface ClientErrorTextsInterface {

	/**
	 * Codice → messaggio. Codici `[a-z0-9_]+`; un addon usa codici con il proprio prefisso. Il core aggiunge da solo
	 * `required` (campo obbligatorio) e `invalid` (ripiego) se mancano.
	 *
	 * @param array<string, mixed> $field Configurazione del campo.
	 * @return array<string, string>
	 */
	public function client_error_texts( array $field ): array;
}
