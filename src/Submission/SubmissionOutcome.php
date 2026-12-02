<?php
/**
 * Esito mostrato dopo un invio riuscito.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Calendar\IcsLink;
use LogicooForm\Email\PlaceholderReplacer;
use LogicooForm\Form\FormRepository;
use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\Plugin;
use LogicooForm\Validation\ServerValidationPipeline;

/**
 * QC-006 (`docs/ARCHITECTURE.md` §34.3): dopo un invio riuscito il visitatore vede un messaggio o va a un indirizzo.
 * Il valore predefinito viene dalle impostazioni del form ("Dopo l'invio"); il filtro `logicoo_form_submission_outcome`
 * permette a un addon di cambiarlo con i dati della risposta (per esempio il punteggio di un quiz). Il risultato si
 * calcola una volta sola nel controller e arriva uguale all'AJAX, all'invio classico e ai nuovi tentativi con la stessa
 * chiave di idempotenza.
 *
 * Forma: `{ message: ?string, redirect: ?string, external: bool, calendar: ?string }`. `message` è HTML già passato da
 * `wp_kses_post()` (`null` = messaggio generico); `redirect` è un indirizzo dello stesso sito o, solo con `external`, un
 * `https` esterno; `calendar` (BK-043) è il link firmato "Add to calendar", aggiunto dopo il filtro degli addon e
 * assente con `redirect` o senza una risposta salvata.
 */
final class SubmissionOutcome {

	/**
	 * Esito delle impostazioni del form, come prima della 1.4.0.
	 *
	 * @param FormSettingsRepository $form_settings Impostazioni dei form.
	 * @param int                    $form_id       Id del form.
	 * @return array{message: ?string, redirect: ?string, external: bool}
	 */
	public static function defaults( FormSettingsRepository $form_settings, int $form_id ): array {
		$locale  = \LogicooForm\I18n\RequestLocale::current();
		$url     = 'redirect' === $form_settings->get( $form_id, 'after_send' ) ? \LogicooForm\I18n\FormTexts::setting( $form_id, 'after_url', (string) $form_settings->get( $form_id, 'after_url' ), $locale ) : '';
		$message = \LogicooForm\I18n\FormTexts::setting( $form_id, 'after_message', (string) $form_settings->get( $form_id, 'after_message' ), $locale, \LogicooForm\I18n\TextInventory::HTML );

		return array(
			'message'  => '' === $url && '' !== $message ? $message : null,
			'redirect' => '' !== $url ? $url : null,
			'external' => false,
		);
	}

	/**
	 * Esito finale: predefinito, filtro degli addon, ripulitura.
	 *
	 * @param FormSettingsRepository $form_settings Impostazioni dei form.
	 * @param int                    $form_id       Id del form.
	 * @param int                    $entry_id      Id della risposta (0 con `disable_storage`).
	 * @param array<string, mixed>   $entry_data    Dati salvati.
	 * @return array{message: ?string, redirect: ?string, external: bool, calendar: ?string}
	 */
	public static function resolve( FormSettingsRepository $form_settings, int $form_id, int $entry_id, array $entry_data ): array {
		$defaults = self::defaults( $form_settings, $form_id );

		/**
		 * Esito mostrato dopo un invio riuscito (QC-006).
		 *
		 * @since 1.4.0
		 *
		 * @param array{message: ?string, redirect: ?string, external: bool} $outcome    Esito delle impostazioni del form.
		 * @param int                                                       $form_id    Id del form.
		 * @param int                                                       $entry_id   Id della risposta (0 se non salvata).
		 * @param array<string, mixed>                                      $entry_data Dati salvati, risultati degli addon compresi.
		 */
		$outcome = apply_filters( 'logicoo_form_submission_outcome', $defaults, $form_id, $entry_id, $entry_data );

		$outcome = self::sanitize( is_array( $outcome ) ? $outcome : $defaults );

		// QC-007 — segnaposto degli addon e `{addon:slug:chiave}` nel messaggio.
		if ( null !== $outcome['message'] && false !== strpos( $outcome['message'], '{' ) ) {
			/** @var FormRepository $forms */
			$forms     = Plugin::instance()->container()->get( 'form.repository' );
			$field_ids = array_keys( ServerValidationPipeline::flatten_fields( $forms->get_resolved_structure( $form_id ) ) );

			$outcome['message'] = strtr( $outcome['message'], PlaceholderReplacer::addon_replacements( $form_id, $entry_data, 'message', $field_ids ) );
		}

		// BK-043 — link "Add to calendar" solo nella pagina di conferma, mai con un indirizzo di destinazione.
		$outcome['calendar'] = null === $outcome['redirect'] && $entry_id > 0 ? IcsLink::url( $form_id, $entry_id ) : null;

		return $outcome;
	}

	/**
	 * @param array<string, mixed> $outcome Esito da ripulire (anche letto da un transient).
	 * @return array{message: ?string, redirect: ?string, external: bool, calendar: ?string}
	 */
	public static function sanitize( array $outcome ): array {
		$message  = isset( $outcome['message'] ) && is_string( $outcome['message'] ) ? trim( wp_kses_post( $outcome['message'] ) ) : '';
		$external = true === ( $outcome['external'] ?? false );
		$redirect = isset( $outcome['redirect'] ) && is_string( $outcome['redirect'] ) ? self::redirect( $outcome['redirect'], $external ) : '';

		// BK-043 — un nuovo tentativo ripete il link solo finché è valido (firma e scadenza).
		$calendar = '' === $redirect && isset( $outcome['calendar'] ) && is_string( $outcome['calendar'] ) && IcsLink::verify_url( $outcome['calendar'] ) > 0 ? esc_url_raw( $outcome['calendar'] ) : '';

		return array(
			'message'  => '' !== $message ? $message : null,
			'redirect' => '' !== $redirect ? $redirect : null,
			'external' => '' !== $redirect && $external && ! self::is_same_host( $redirect ),
			'calendar' => '' !== $calendar ? $calendar : null,
		);
	}

	/**
	 * @param string $url      Indirizzo proposto.
	 * @param bool   $external Se un indirizzo esterno è ammesso.
	 * @return string Indirizzo ammesso, vuoto altrimenti.
	 */
	private static function redirect( string $url, bool $external ): string {
		$url = trim( $url );

		if ( '' === $url ) {
			return '';
		}

		$same_host = wp_validate_redirect( $url, '' );

		if ( '' !== $same_host ) {
			return esc_url_raw( $same_host );
		}

		// Controllo solo sintattico: nessuna risoluzione DNS (nessuna chiamata remota).
		if ( ! $external || 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || '' === (string) wp_parse_url( $url, PHP_URL_HOST ) || false === filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return '';
		}

		return esc_url_raw( $url, array( 'https' ) );
	}

	/**
	 * @param string $url Indirizzo già ammesso.
	 * @return bool
	 */
	private static function is_same_host( string $url ): bool {
		return '' !== wp_validate_redirect( $url, '' );
	}
}
