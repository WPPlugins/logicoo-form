<?php
/**
 * Segnaposto di una risposta salvata in un testo di un addon (UR-C3, docs/ARCHITECTURE.md §57.2).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Email;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Entries\DateRanges;
use LogicooForm\Entries\EntryReader;
use LogicooForm\Form\FormRepository;
use LogicooForm\Plugin;
use LogicooForm\Validation\ServerValidationPipeline;

/**
 * Sostituisce i segnaposto di una risposta (campi, `{ref}`, `{all_fields}`, `{summary}`, `{entry_status}`, risultati,
 * segnaposto del filtro `logicoo_form_placeholders`) in un testo scritto da un addon, con le stesse regole e lo stesso
 * escape delle notifiche. **API stabile dal core 1.9.0** (`docs/ecosystem/CONTRATTO-ADDON.md` §1.1).
 *
 * Il modello è dell'addon e già filtrato da lui al salvataggio (come il core fa con le notifiche): qui non si
 * ri-escapa, si escapano solo i valori sostituiti.
 */
final class EntryPlaceholders {

	/**
	 * Contesti ammessi.
	 */
	private const WHERE = array( 'email_subject', 'email_body', 'message' );

	/**
	 * Testo con i segnaposto sostituiti.
	 *
	 * @param int                                              $entry_id Id della risposta (una risposta inesistente lascia solo `$extra`).
	 * @param string                                           $template Modello dell'addon.
	 * @param string                                           $where    `email_subject` (una riga di testo), `email_body` (HTML, con
	 *                                                                   `{all_fields}` e `{summary}`, a capo come `<br>`) o `message` (HTML).
	 * @param array<string, array{value: string, html?: bool}> $extra    Segnaposto propri dell'addon (regole di QC-007): prevalgono su
	 *                                                                   quelli dei filtri, mai su quelli del core.
	 * @return string Stringa vuota per un `$where` non ammesso.
	 */
	public static function render( int $entry_id, string $template, string $where, array $extra = array() ): string {
		if ( ! in_array( $where, self::WHERE, true ) ) {
			return '';
		}

		$entry     = EntryReader::get( $entry_id );
		$replacer  = new PlaceholderReplacer();
		$context   = array();
		$reference = '';
		$field_ids = array();
		$addon     = array();

		if ( null !== $entry ) {
			/** @var FormRepository $forms */
			$forms        = Plugin::instance()->container()->get( 'form.repository' );
			$structure    = $forms->get_resolved_structure( $entry['form_id'] );
			$fields_by_id = ServerValidationPipeline::flatten_fields( $structure );
			$field_ids    = array_map( 'strval', array_keys( $fields_by_id ) );
			$context      = PlaceholderReplacer::build_context( $fields_by_id, $entry['entry_data'], PlaceholderReplacer::resolve_page_titles( $structure ), DateRanges::for_entry( $entry['id'] ) );
			$reference    = (string) ( $entry['entry_data']['_reference'] ?? '' );
			$addon        = PlaceholderReplacer::addon_replacements( $entry['form_id'], $entry['entry_data'], $where, $field_ids, $entry['id'] );
		}

		$addon = array_merge( $addon, PlaceholderReplacer::extra_replacements( $extra, $where, $field_ids ) );

		if ( 'email_subject' === $where ) {
			return $replacer->replace_subject( $template, $context, $reference, $addon );
		}

		$text = $replacer->replace( $template, $context, $reference, 'email_body' === $where, $addon );

		return 'email_body' === $where ? nl2br( $text, false ) : $text;
	}
}
