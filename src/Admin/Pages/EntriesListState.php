<?php
/**
 * Stato della lista delle Risposte: filtri, ricerca, pagina (tracce ES e FC).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin\Pages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntryRepository;
use LogicooForm\Entries\EntryAdminLink;
use LogicooForm\Entries\EntryStatus;
use LogicooForm\Entries\StatusActions;
use LogicooForm\Entries\SearchText;
use LogicooForm\Plugin;
use LogicooForm\PostType\FormCategoryTaxonomy;

/**
 * Un solo oggetto per form, categoria, ricerca, filtro per risultato di un addon e pagina (docs/ARCHITECTURE.md
 * §53.5, §54.3): lo usano barra dei filtri, paginazione, link di eliminazione, campi nascosti del form in blocco,
 * redirect dopo un'eliminazione e URL del CSV, così nessuno di questi punti perde un filtro.
 */
final class EntriesListState {

	/**
	 * Parametro della ricerca.
	 */
	public const SEARCH_FIELD = 'logicoo_form_search';

	/**
	 * Parametro della categoria (lo stesso dell'elenco dei form).
	 */
	public const CATEGORY_FIELD = FormCategoryTaxonomy::FILTER_ARG;

	/**
	 * Lunghezza massima della ricerca (ES-007).
	 */
	public const MAX_SEARCH_LENGTH = 100;

	/**
	 * Termini al massimo (§53.3).
	 */
	public const MAX_TERMS = 10;

	/**
	 * Campo GET del filtro per stato (BK-032).
	 *
	 * @var string
	 */
	public const STATUS_FIELD = 'logicoo_form_entries_status';

	/**
	 * Campo GET del filtro per lingua (ML-004).
	 *
	 * @var string
	 */
	public const LOCALE_FIELD = 'logicoo_form_entries_locale';

	/**
	 * Form scelto, `0` = tutti.
	 *
	 * @var int
	 */
	public $form_id = 0;

	/**
	 * Categoria scelta: `0` = tutte, id di un termine, oppure `none`.
	 *
	 * @var int|string
	 */
	public $category = 0;

	/**
	 * Ricerca come scritta (pulita, al massimo 100 caratteri).
	 *
	 * @var string
	 */
	public $search = '';

	/**
	 * Filtro per risultato di un addon (QC-010), `null` se assente.
	 *
	 * @var array{id: string, addon: string, key: string, value: string}|null
	 */
	public $value_filter = null;

	/**
	 * Stato effettivo scelto (BK-032), vuoto = tutti; solo con un form scelto che tiene gli stati.
	 *
	 * @var string
	 */
	public $status = '';

	/**
	 * Lingua scelta (ML-004), vuoto = tutte; solo quando Risposte mostra le lingue.
	 *
	 * @var string
	 */
	public $locale = '';

	/**
	 * Pagina richiesta (da 1).
	 *
	 * @var int
	 */
	public $paged = 1;

	/**
	 * Risposta indicata nell'indirizzo (traccia EL) e trovata, `0` = nessuna.
	 *
	 * @var int
	 */
	public $entry_id = 0;

	/**
	 * La risposta indicata nell'indirizzo non esiste (più): lista normale con un avviso (EL-004).
	 *
	 * @var bool
	 */
	public $entry_missing = false;

	/**
	 * Riga della risposta indicata, letta una volta e stampata senza un'altra query (§55.3).
	 *
	 * @var object|null
	 */
	public $entry_row = null;

	/**
	 * Stato dalla richiesta (`$_GET` per la pagina, `$_POST` per i form in blocco).
	 *
	 * @param array<string, mixed> $source Parametri non ancora tolti dagli slash.
	 * @return self
	 */
	public static function from_request( array $source ): self {
		$state = new self();
		$raw   = wp_unslash( $source );

		$state->form_id = absint( $raw[ EntriesPage::FILTER_FIELD ] ?? 0 );
		$state->paged   = max( 1, absint( $raw['paged'] ?? 1 ) );

		if ( FormCategoryTaxonomy::enabled() && isset( $raw[ self::CATEGORY_FIELD ] ) && is_string( $raw[ self::CATEGORY_FIELD ] ) ) {
			$category        = sanitize_key( $raw[ self::CATEGORY_FIELD ] );
			$state->category = FormCategoryTaxonomy::NONE === $category ? FormCategoryTaxonomy::NONE : absint( $category );
		}

		if ( isset( $raw[ self::SEARCH_FIELD ] ) && is_string( $raw[ self::SEARCH_FIELD ] ) ) {
			$search        = trim( sanitize_text_field( $raw[ self::SEARCH_FIELD ] ) );
			$state->search = function_exists( 'mb_substr' ) ? mb_substr( $search, 0, self::MAX_SEARCH_LENGTH ) : substr( $search, 0, self::MAX_SEARCH_LENGTH );
		}

		$state->value_filter = EntriesAddons::selected_filter_from( $state->form_id, $raw[ EntriesAddons::VALUE_FILTER_FIELD ] ?? null );

		$status = isset( $raw[ self::STATUS_FIELD ] ) && is_string( $raw[ self::STATUS_FIELD ] ) ? sanitize_key( $raw[ self::STATUS_FIELD ] ) : '';

		if ( in_array( $status, EntryStatus::ALL, true ) && StatusActions::tracking( $state->form_id ) ) {
			$state->status = $status;
		}

		$locale = isset( $raw[ self::LOCALE_FIELD ] ) && is_string( $raw[ self::LOCALE_FIELD ] ) ? \LogicooForm\I18n\Locale::normalize( sanitize_text_field( $raw[ self::LOCALE_FIELD ] ) ) : '';

		if ( \LogicooForm\I18n\EntryLocale::shown_in_admin() && \LogicooForm\I18n\Locale::is_active( $locale ) ) {
			$state->locale = $locale;
		}

		$entry_id = isset( $raw[ EntryAdminLink::QUERY_ARG ] ) && is_scalar( $raw[ EntryAdminLink::QUERY_ARG ] ) ? (int) $raw[ EntryAdminLink::QUERY_ARG ] : 0;

		return $entry_id > 0 ? self::for_entry( $entry_id ) : $state;
	}

	/**
	 * Traccia EL — stato per una risposta indicata nell'indirizzo (docs/ARCHITECTURE.md §55.2): trovata, solo lei con il
	 * suo form (gli altri filtri non contano, EL-005); non trovata, lista normale con l'avviso (EL-004). Chiamato dopo la
	 * capability della pagina, come ogni altra lettura.
	 *
	 * @param int $entry_id Id positivo.
	 * @return self
	 */
	private static function for_entry( int $entry_id ): self {
		$state = new self();

		/** @var EntryRepository $repository */
		$repository = Plugin::instance()->container()->get( 'entries.repository' );
		$row        = $repository->find( $entry_id );

		if ( null === $row ) {
			$state->entry_missing = true;

			return $state;
		}

		$state->entry_id  = (int) $row->id;
		$state->form_id   = (int) $row->form_id;
		$state->entry_row = $row;

		return $state;
	}

	/**
	 * Si sta guardando una sola risposta (traccia EL).
	 *
	 * @return bool
	 */
	public function is_single_entry(): bool {
		return $this->entry_id > 0;
	}

	/**
	 * Termini normalizzati della ricerca (ES-004, ES-007): tutti richiesti (D1), almeno 2 caratteri o 1 cifra, al
	 * massimo 10.
	 *
	 * @return string[]
	 */
	public function terms(): array {
		$terms = array();

		foreach ( explode( ' ', SearchText::normalize( $this->search ) ) as $term ) {
			$length = function_exists( 'mb_strlen' ) ? mb_strlen( $term ) : strlen( $term );

			if ( '' === $term || ( $length < 2 && ! ctype_digit( $term ) ) || in_array( $term, $terms, true ) ) {
				continue;
			}

			$terms[] = $term;

			if ( count( $terms ) >= self::MAX_TERMS ) {
				break;
			}
		}

		return $terms;
	}

	/**
	 * C'è una ricerca valida.
	 *
	 * @return bool
	 */
	public function has_search(): bool {
		return array() !== $this->terms();
	}

	/**
	 * C'è una categoria scelta.
	 *
	 * @return bool
	 */
	public function has_category(): bool {
		return FormCategoryTaxonomy::NONE === $this->category || ( is_int( $this->category ) && $this->category > 0 );
	}

	/**
	 * C'è almeno un filtro (form, categoria, risultato, stato, ricerca).
	 *
	 * @return bool
	 */
	public function is_filtered(): bool {
		return $this->is_single_entry() || $this->form_id > 0 || $this->has_category() || null !== $this->value_filter || '' !== $this->status || '' !== $this->locale || '' !== $this->search;
	}

	/**
	 * Id dei form ammessi da form e categoria; `null` = nessun limite, lista vuota = nessun form.
	 *
	 * @return int[]|null
	 */
	public function form_ids(): ?array {
		if ( ! $this->has_category() ) {
			return $this->form_id > 0 ? array( $this->form_id ) : null;
		}

		$in_category = FormCategoryTaxonomy::form_ids( $this->category );

		if ( $this->form_id > 0 ) {
			return in_array( $this->form_id, $in_category, true ) ? array( $this->form_id ) : array();
		}

		return $in_category;
	}

	/**
	 * Parametri dei filtri da riportare in un URL (senza pagina).
	 *
	 * @return array<string, string|int>
	 */
	public function query_args(): array {
		// EL — solo l'id: il form si ricava sempre dalla riga, e dopo un'eliminazione lo stato torna da solo normale.
		if ( $this->is_single_entry() ) {
			return array( EntryAdminLink::QUERY_ARG => $this->entry_id );
		}

		$args = array();

		if ( $this->form_id > 0 ) {
			$args[ EntriesPage::FILTER_FIELD ] = $this->form_id;
		}

		if ( $this->has_category() ) {
			$args[ self::CATEGORY_FIELD ] = $this->category;
		}

		if ( null !== $this->value_filter ) {
			$args[ EntriesAddons::VALUE_FILTER_FIELD ] = $this->value_filter['id'] . ':' . $this->value_filter['value'];
		}

		if ( '' !== $this->status ) {
			$args[ self::STATUS_FIELD ] = $this->status;
		}

		if ( '' !== $this->locale ) {
			$args[ self::LOCALE_FIELD ] = $this->locale;
		}

		if ( '' !== $this->search ) {
			$args[ self::SEARCH_FIELD ] = $this->search;
		}

		return $args;
	}

	/**
	 * Gli stessi parametri come campi nascosti (form in blocco), già escapati.
	 *
	 * @return string
	 */
	public function hidden_fields(): string {
		$html = '';

		foreach ( $this->query_args() as $name => $value ) {
			$html .= sprintf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( $name ), esc_attr( (string) $value ) );
		}

		return $html;
	}

	/**
	 * URL della pagina con lo stato, e con argomenti in più.
	 *
	 * @param array<string, string|int> $extra Argomenti aggiunti (es. `paged`, avvisi).
	 * @return string URL non escapato.
	 */
	public function url( array $extra = array() ): string {
		$args = array_merge(
			array(
				'post_type' => \LogicooForm\PostType\FormPostType::POST_TYPE,
				'page'      => EntriesPage::MENU_SLUG,
			),
			array_map( 'rawurlencode', array_map( 'strval', $this->query_args() ) ),
			$extra
		);

		return add_query_arg( $args, admin_url( 'edit.php' ) );
	}
}
