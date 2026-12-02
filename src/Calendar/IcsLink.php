<?php
/**
 * Link "Add to calendar" dopo l'invio (BK-043).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Calendar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Conditions\ConditionEvaluator;
use LogicooForm\Conditions\EntryConditions;
use LogicooForm\Email\NotificationRepository;
use LogicooForm\Email\PlaceholderReplacer;
use LogicooForm\Entries\DateRanges;
use LogicooForm\Entries\EntryReader;
use LogicooForm\Entries\EntryStatus;
use LogicooForm\Form\FormRepository;
use LogicooForm\Plugin;
use LogicooForm\Security\SecretStore;
use LogicooForm\Support\EntryDataKeys;
use LogicooForm\Validation\ServerValidationPipeline;

/**
 * Link firmato che scarica l'evento di una risposta appena inviata (docs/ARCHITECTURE.md §56.7).
 *
 * - La notifica che dà l'evento è la prima con `ics_enabled` e `ics_link`, inviata al salvataggio (`saved`) o alla
 *   conferma (`confirmed`, solo per una risposta confermata), la cui condizione è soddisfatta dalla risposta. Nessuna
 *   per una risposta annullata.
 * - Il link porta `entry`, `expires` (un'ora) e `sig`, HMAC-SHA256 di `entry|expires` con una chiave derivata da
 *   `wp-config.php` (`SecretStore::derived_key()`): solo chi ha ricevuto l'esito dell'invio lo conosce. Non è un'azione
 *   che cambia dati, quindi nessun nonce: la firma è il permesso, anche per i visitatori non autenticati.
 * - Il file è un evento `PUBLISH` senza organizzatore né partecipanti: chi scarica non è un destinatario dell'email e
 *   non ne vede gli indirizzi (BK-044). Ogni errore dà lo stesso 404, senza dati.
 */
final class IcsLink {

	/**
	 * Azione `admin-ajax`.
	 *
	 * @var string
	 */
	public const ACTION = 'logicoo_form_ics';

	/**
	 * Durata del link, in secondi.
	 *
	 * @var int
	 */
	public const TTL = HOUR_IN_SECONDS;

	/**
	 * Uso della chiave derivata.
	 */
	private const KEY_CONTEXT = 'ics-link';

	/**
	 * @return void
	 */
	public static function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * Link per una risposta appena salvata, `null` se nessuna notifica offre l'evento o manca la chiave.
	 *
	 * @param int $form_id  Id del form.
	 * @param int $entry_id Id della risposta.
	 * @param int $now      Ora attuale (prove), `0` = `time()`.
	 * @return string|null URL non escapato.
	 */
	public static function url( int $form_id, int $entry_id, int $now = 0 ): ?string {
		if ( $form_id <= 0 || $entry_id <= 0 ) {
			return null;
		}

		$entry = EntryReader::get( $entry_id );

		if ( null === $entry || $form_id !== $entry['form_id'] || null === self::event_for( $entry ) ) {
			return null;
		}

		$expires   = ( $now > 0 ? $now : time() ) + self::TTL;
		$signature = self::signature( $entry_id, $expires );

		if ( null === $signature ) {
			return null;
		}

		return add_query_arg(
			array(
				'action'  => self::ACTION,
				'entry'   => $entry_id,
				'expires' => $expires,
				'sig'     => $signature,
			),
			admin_url( 'admin-ajax.php' )
		);
	}

	/**
	 * Se un link è ancora valido (firma e scadenza); serve anche a non ripetere un link scaduto in un nuovo tentativo.
	 *
	 * @param string $url URL del link.
	 * @param int    $now Ora attuale (prove), `0` = `time()`.
	 * @return int Id della risposta, `0` se il link non è valido.
	 */
	public static function verify_url( string $url, int $now = 0 ): int {
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$args  = array();

		wp_parse_str( $query, $args );

		if ( self::ACTION !== ( $args['action'] ?? '' ) || 0 !== strpos( $url, admin_url( 'admin-ajax.php' ) ) ) {
			return 0;
		}

		return self::verify( $args, $now );
	}

	/**
	 * Controlla firma e scadenza dei parametri.
	 *
	 * @param array<string, mixed> $args `entry`, `expires`, `sig`.
	 * @param int                  $now  Ora attuale (prove), `0` = `time()`.
	 * @return int Id della risposta, `0` se non validi.
	 */
	public static function verify( array $args, int $now = 0 ): int {
		$entry   = is_string( $args['entry'] ?? null ) && ctype_digit( $args['entry'] ) ? absint( $args['entry'] ) : 0;
		$expires = is_string( $args['expires'] ?? null ) && ctype_digit( $args['expires'] ) ? absint( $args['expires'] ) : 0;
		$sig     = is_string( $args['sig'] ?? null ) ? $args['sig'] : '';

		if ( 0 === $entry || 0 === $expires || 1 !== preg_match( '/^[a-f0-9]{64}$/', $sig ) ) {
			return 0;
		}

		$expected = self::signature( $entry, $expires );

		// La firma prima della scadenza: un link non firmato da questo sito non dice nulla.
		if ( null === $expected || ! hash_equals( $expected, $sig ) || $expires < ( $now > 0 ? $now : time() ) || $expires > ( $now > 0 ? $now : time() ) + self::TTL ) {
			return 0;
		}

		return $entry;
	}

	/**
	 * Scarica il file, oppure il 404 unico.
	 *
	 * @return void
	 */
	public static function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- l'autorizzazione è la firma HMAC del link, verificata in verify().
		$args = array(
			'entry'   => isset( $_GET['entry'] ) && is_string( $_GET['entry'] ) ? sanitize_text_field( wp_unslash( $_GET['entry'] ) ) : '',
			'expires' => isset( $_GET['expires'] ) && is_string( $_GET['expires'] ) ? sanitize_text_field( wp_unslash( $_GET['expires'] ) ) : '',
			'sig'     => isset( $_GET['sig'] ) && is_string( $_GET['sig'] ) ? sanitize_text_field( wp_unslash( $_GET['sig'] ) ) : '',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$entry_id = self::verify( $args );
		// ML-003 — il file si scarica da un'email, senza pagina: testi nella lingua della risposta.
		$file = \LogicooForm\I18n\Locale::run_in(
			$entry_id > 0 ? \LogicooForm\I18n\EntryLocale::of( $entry_id ) : '',
			static function () use ( $entry_id ) {
				return self::file( $entry_id );
			}
		);

		if ( null === $file ) {
			self::not_found();
		}

		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $file['name'] . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		echo $file['ics']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- testo text/calendar costruito e ripulito da IcsBuilder, non HTML.
		exit;
	}

	/**
	 * Testo e nome del file di una risposta.
	 *
	 * @param int $entry_id Id della risposta (`0` = link non valido).
	 * @return array{ics: string, name: string}|null
	 */
	public static function file( int $entry_id ): ?array {
		$entry = EntryReader::get( $entry_id );
		$event = null !== $entry ? self::event_for( $entry ) : null;
		$ics   = null !== $event ? IcsBuilder::build( $event ) : '';

		if ( null === $event || '' === $ics ) {
			return null;
		}

		return array(
			'ics'  => $ics,
			'name' => IcsAttachment::file_name( (string) $event['summary'] ),
		);
	}

	/**
	 * Evento `PUBLISH` della notifica che offre il link, `null` se nessuna.
	 *
	 * @param array{id: int, form_id: int, entry_data: array<string, mixed>} $entry Risposta.
	 * @return array<string, mixed>|null
	 */
	private static function event_for( array $entry ): ?array {
		$entry_id = (int) $entry['id'];
		$form_id  = (int) $entry['form_id'];
		$status   = EntryStatus::get( $entry_id );

		if ( EntryStatus::CANCELLED === $status ) {
			return null;
		}

		/** @var NotificationRepository $repository */
		$repository = Plugin::instance()->container()->get( 'email.notification_repository' );
		$candidates = array();

		foreach ( $repository->get_notifications( $form_id ) as $notification ) {
			$send_on = (string) ( $notification['send_on'] ?? 'saved' );

			if ( ! empty( $notification['ics_enabled'] ) && ! empty( $notification['ics_link'] ) && ( 'saved' === $send_on || ( 'confirmed' === $send_on && EntryStatus::CONFIRMED === $status ) ) ) {
				$candidates[] = $notification;
			}
		}

		if ( array() === $candidates ) {
			return null;
		}

		/** @var FormRepository $forms */
		$forms        = Plugin::instance()->container()->get( 'form.repository' );
		$structure    = $forms->get_resolved_structure( $form_id );
		$fields_by_id = ServerValidationPipeline::flatten_fields( $structure );
		$entry_data   = $entry['entry_data'];
		$reference    = (string) ( $entry_data[ EntryDataKeys::REFERENCE ] ?? '' );
		$context      = PlaceholderReplacer::build_context( $fields_by_id, $entry_data, PlaceholderReplacer::resolve_page_titles( $structure ), DateRanges::for_entry( $entry_id ) );
		$evaluator    = new ConditionEvaluator();

		list( $condition_fields, $values ) = EntryConditions::prepare( $fields_by_id, $context, $entry_data );

		foreach ( $candidates as $notification ) {
			if ( ! EntryConditions::evaluate( $condition_fields, $values, (string) ( $notification['cond_logic'] ?? 'and' ), (array) ( $notification['conditions'] ?? array() ), $evaluator ) ) {
				continue;
			}

			// Solo la prima notifica con la condizione soddisfatta: senza una data valida non si cerca oltre.
			return IcsEvent::for_notification(
				$notification,
				array(
					'form_id'      => $form_id,
					'entry_id'     => $entry_id,
					'entry_data'   => $entry_data,
					'fields_by_id' => $fields_by_id,
					'context'      => $context,
					'reference'    => $reference,
					'cancelled'    => false,
					'addon'        => PlaceholderReplacer::addon_replacements( $form_id, $entry_data, 'email_subject', array_keys( $fields_by_id ), $entry_id ),
					// BK-043 — nessun organizzatore né partecipante: evento PUBLISH senza indirizzi.
					'organizer'    => null,
					'attendees'    => array(),
				)
			);
		}

		return null;
	}

	/**
	 * Firma esadecimale, `null` senza chiave.
	 *
	 * @param int $entry_id Id della risposta.
	 * @param int $expires  Scadenza (timestamp).
	 * @return string|null
	 */
	private static function signature( int $entry_id, int $expires ): ?string {
		$key = SecretStore::derived_key( self::KEY_CONTEXT );

		return null === $key ? null : hash_hmac( 'sha256', $entry_id . '|' . $expires, $key );
	}

	/**
	 * 404 identico per ogni problema.
	 *
	 * @return void
	 */
	private static function not_found(): void {
		status_header( 404 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		echo esc_html__( 'File not found.', 'logicoo-form' );
		exit;
	}
}
