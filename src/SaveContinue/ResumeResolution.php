<?php
/**
 * Esito della risoluzione di un link di ripresa (Salva e Continua).
 *
 * @package LogicooForm
 */

namespace LogicooForm\SaveContinue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Value object immutabile restituito da `ResumeResolver::resolve()` — stesso
 * principio di `Submission\SubmissionResult`: nessuna dipendenza da funzioni
 * WordPress, eseguibile con PHPUnit puro. `Frontend\FormRenderer` traduce
 * questo oggetto in markup (avviso "link non valido" o blocco JSON di
 * prefill), la logica di cosa è successo resta unica qui.
 *
 * 3 stati distinti (`docs/ARCHITECTURE.md` §19.7 punto 1, SV-006):
 * nessun token nell'URL (rendering normale, nessun avviso), token presente
 * ma non risolvibile/scaduto (avviso informativo, form comunque funzionante),
 * token valido (prefill).
 */
final class ResumeResolution {

	/**
	 * @var bool
	 */
	private bool $token_present;

	/**
	 * @var bool
	 */
	private bool $valid;

	/**
	 * @var array<string, mixed>
	 */
	private array $entry_data;

	/**
	 * @var int
	 */
	private int $page_index;

	/**
	 * Token di ripresa in chiaro, solo per una bozza trovata (M-21: torna nel POST dell'invio).
	 *
	 * @var string
	 */
	private string $token;

	/**
	 * Lingua salvata con la bozza (ML-006, M4b; vuota senza plugin multilingue o per le bozze precedenti).
	 *
	 * @var string
	 */
	private string $locale;

	/**
	 * @param bool                 $token_present Se un token era presente nell'URL.
	 * @param bool                 $valid         Se il token risolve a una bozza valida e non scaduta.
	 * @param array<string, mixed> $entry_data    Valori salvati (vuoto se non valido).
	 * @param int                  $page_index    Pagina raggiunta al momento del salvataggio (`0` se non valido).
	 * @param string               $token         Token di ripresa in chiaro (vuoto se non valido).
	 * @param string               $locale        Lingua salvata con la bozza (vuota se assente).
	 */
	private function __construct( bool $token_present, bool $valid, array $entry_data, int $page_index, string $token = '', string $locale = '' ) {
		$this->token_present = $token_present;
		$this->valid         = $valid;
		$this->entry_data    = $entry_data;
		$this->page_index    = $page_index;
		$this->token         = $token;
		$this->locale        = $locale;
	}

	/**
	 * Nessun token presente nell'URL — rendering normale, nessun avviso.
	 *
	 * @return self
	 */
	public static function none(): self {
		return new self( false, false, array(), 0 );
	}

	/**
	 * Token presente ma non risolvibile (assente, scaduto, o di un
	 * formulario diverso) — SV-006: mai un errore fatale, solo un avviso.
	 *
	 * @return self
	 */
	public static function invalid(): self {
		return new self( true, false, array(), 0 );
	}

	/**
	 * Token valido, bozza trovata.
	 *
	 * @param array<string, mixed> $entry_data Valori salvati.
	 * @param int                  $page_index Pagina raggiunta al momento del salvataggio.
	 * @param string               $token      Token di ripresa in chiaro.
	 * @param string               $locale     Lingua salvata con la bozza (ML-006, vuota se assente).
	 * @return self
	 */
	public static function found( array $entry_data, int $page_index, string $token = '', string $locale = '' ): self {
		return new self( true, true, $entry_data, $page_index, $token, $locale );
	}

	/**
	 * @return bool
	 */
	public function has_token(): bool {
		return $this->token_present;
	}

	/**
	 * @return bool
	 */
	public function is_valid(): bool {
		return $this->valid;
	}

	/**
	 * Token presente ma non valido — unico caso in cui `Frontend\FormRenderer`
	 * deve mostrare l'avviso informativo (SV-006).
	 *
	 * @return bool
	 */
	public function is_invalid_link(): bool {
		return $this->token_present && ! $this->valid;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function entry_data(): array {
		return $this->entry_data;
	}

	/**
	 * @return string Token di ripresa in chiaro (vuoto se la bozza non è stata trovata).
	 */
	public function token(): string {
		return $this->token;
	}

	/**
	 * @return int
	 */
	public function page_index(): int {
		return $this->page_index;
	}

	/**
	 * @return string Lingua della pagina da cui la bozza è stata salvata (vuota se assente).
	 */
	public function locale(): string {
		return $this->locale;
	}
}
