<?php
/**
 * Disponibilità dei posti per la pagina (BK-009, BK-024, BK-050, BK-051).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Places;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\PlacesTables;
use LogicooForm\Form\FormRepository;
use LogicooForm\Plugin;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Sanitization\IpSanitizer;
use LogicooForm\Support\FreshTransient;

/**
 * Richiesta di sola lettura `admin-ajax.php?action=logicoo_form_availability` (GET, anche per i visitatori non
 * connessi), docs/ARCHITECTURE.md §56.4. I dati non stanno mai nella pagina stampata, così una cache delle pagine non
 * mostra posti vecchi (§56.1 principio 3).
 *
 * - `field` = campo a scelta con posti, `date` = valore del campo Data collegato nel suo formato (vuoto se non c'è):
 *   posti rimasti per opzione (il minimo sui giorni di un intervallo) e posti rimasti della data.
 * - `field` = campo Data con posti per giorno o con campi a scelta collegati, `month` = `aaaa-mm`: giorni esauriti.
 *
 * Solo form pubblicati e campi con posti; capienze sempre dalla struttura salvata, mai dalla richiesta. Nessun dato
 * personale, nessun nonce (nelle pagine in cache sarebbe scaduto): dati pubblici di sola lettura, dichiarati in
 * `SECURITY.md`. Limite di 60 richieste al minuto per IP. Una query aggregata sui contatori, mai sulle risposte (BK-051).
 */
final class Availability {

	/**
	 * Azione `admin-ajax`.
	 *
	 * @var string
	 */
	public const ACTION = 'logicoo_form_availability';

	/**
	 * Richieste ammesse al minuto per IP.
	 *
	 * @var int
	 */
	public const MAX_PER_MINUTE = 60;

	/**
	 * @return void
	 */
	public static function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * Risponde alla richiesta e termina.
	 *
	 * @return void
	 */
	public static function handle(): void {
		\LogicooForm\I18n\RequestLocale::adopt_from_request();
		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- lettura pubblica di dati non personali, senza nonce per le pagine in cache (docblock della classe).
		$form_id  = isset( $_GET['form_id'] ) ? absint( wp_unslash( $_GET['form_id'] ) ) : 0;
		$field_id = isset( $_GET['field'] ) ? sanitize_text_field( wp_unslash( $_GET['field'] ) ) : '';
		$month    = isset( $_GET['month'] ) ? sanitize_text_field( wp_unslash( $_GET['month'] ) ) : '';
		$date     = isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( $_GET['date'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( self::rate_limited() ) {
			wp_send_json_error( array( 'code' => 'rate_limited' ), 429 );
		}

		$form = $form_id > 0 ? get_post( $form_id ) : null;

		if ( null === $form || FormPostType::POST_TYPE !== $form->post_type || 'publish' !== $form->post_status ) {
			wp_send_json_error( array( 'code' => 'not_found' ), 404 );
		}

		/** @var FormRepository $forms */
		$forms  = Plugin::instance()->container()->get( 'form.repository' );
		$fields = $forms->fields_by_id( $form_id );
		$data   = '' !== $month ? self::for_month( $form_id, $fields, $field_id, $month ) : self::for_options( $form_id, $fields, $field_id, mb_substr( $date, 0, 25 ) );

		if ( null === $data ) {
			wp_send_json_error( array( 'code' => 'not_found' ), 404 );
		}

		wp_send_json_success( $data );
	}

	/**
	 * Posti rimasti per opzione di un campo a scelta, per la data scelta.
	 *
	 * @param int                                 $form_id  Id del form.
	 * @param array<string, array<string, mixed>> $fields   Campi del form.
	 * @param string                              $field_id Campo a scelta.
	 * @param string                              $date     Valore del campo Data collegato (vuoto = nessuno).
	 * @return array{options: array<int, array{label: string, left: int|null}>, day_left: int|null}|null `null` se il
	 *         campo non ha posti. `left` `null` = illimitati.
	 */
	public static function for_options( int $form_id, array $fields, string $field_id, string $date ): ?array {
		$field    = $fields[ $field_id ] ?? null;
		$settings = is_array( $field ) ? PlaceSettings::read( $field ) : null;

		if ( null === $settings || ! $settings['enabled'] ) {
			return null;
		}

		$date_field = $fields[ $settings['date_field'] ] ?? null;
		$days       = is_array( $date_field ) ? Demand::days( $date_field, $date ) : array();

		if ( is_array( $date_field ) && array() === $days ) {
			// Data collegata non ancora scelta (o non valida): nessun numero, la pagina non mostra nulla.
			return array(
				'options'  => array(),
				'day_left' => null,
			);
		}

		$days  = array() === $days ? array( PlacesTables::NO_DAY ) : $days;
		$taken = self::taken( $form_id, array( $field_id, (string) $settings['date_field'] ), $days );
		$out   = array();

		foreach ( array_values( (array) ( $field['options'] ?? array() ) ) as $index => $option ) {
			$label    = is_array( $option ) ? (string) ( $option['label'] ?? '' ) : (string) $option;
			$capacity = $settings['options'][ $index ] ?? '';
			$left     = null;

			if ( '' !== $capacity ) {
				$key  = PlaceSettings::option_key( $label );
				$left = (int) $capacity;

				foreach ( $days as $day ) {
					$left = min( $left, max( 0, (int) $capacity - ( $taken[ $field_id ][ $key ][ $day ] ?? 0 ) ) );
				}
			}

			$out[] = array(
				'label' => $label,
				'left'  => $left,
			);
		}

		$day_left = null;
		$day_cap  = is_array( $date_field ) ? PlaceSettings::day_places( $date_field ) : '';

		if ( '' !== $day_cap ) {
			$day_left = (int) $day_cap;

			foreach ( $days as $day ) {
				$day_left = min( $day_left, max( 0, (int) $day_cap - ( $taken[ $settings['date_field'] ][''][ $day ] ?? 0 ) ) );
			}
		}

		return array(
			'options'  => $out,
			'day_left' => $day_left,
		);
	}

	/**
	 * Giorni esauriti di un mese per un campo Data: posti della data finiti, oppure, per un campo a scelta collegato con
	 * tutte le opzioni limitate, tutte le opzioni finite in quel giorno.
	 *
	 * @param int                                 $form_id  Id del form.
	 * @param array<string, array<string, mixed>> $fields   Campi del form.
	 * @param string                              $field_id Campo Data.
	 * @param string                              $month    Mese `aaaa-mm`.
	 * @return array{full: string[]}|null `null` se il campo non ha posti.
	 */
	public static function for_month( int $form_id, array $fields, string $field_id, string $month ): ?array {
		$field = $fields[ $field_id ] ?? null;

		if ( ! is_array( $field ) || 'datemanual' !== ( $field['type'] ?? '' ) || 1 !== preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $parts ) ) {
			return null;
		}

		$day_cap = PlaceSettings::day_places( $field );
		$linked  = array();

		foreach ( $fields as $id => $candidate ) {
			$settings = PlaceSettings::read( $candidate );

			if ( $settings['enabled'] && $settings['date_field'] === $field_id && array() !== $settings['options'] && ! in_array( '', $settings['options'], true ) ) {
				$linked[ (string) $id ] = $candidate;
			}
		}

		if ( '' === $day_cap && array() === $linked && ! self::has_linked_choice( $fields, $field_id ) ) {
			return null;
		}

		$first = $month . '-01';
		$count = (int) gmdate( 't', (int) gmmktime( 0, 0, 0, (int) $parts[2], 1, (int) $parts[1] ) );
		$days  = array();

		for ( $n = 0; $n < $count; $n++ ) {
			$days[] = gmdate( 'Y-m-d', (int) strtotime( $first . ' +' . $n . ' days UTC' ) );
		}

		$taken = self::taken( $form_id, array_merge( array( $field_id ), array_keys( $linked ) ), $days );
		$full  = array();

		foreach ( $days as $day ) {
			$is_full = '' !== $day_cap && ( $taken[ $field_id ][''][ $day ] ?? 0 ) >= (int) $day_cap;

			foreach ( $linked as $id => $choice ) {
				if ( $is_full ) {
					break;
				}

				$all_full = true;
				$settings = PlaceSettings::read( $choice );

				foreach ( array_values( (array) ( $choice['options'] ?? array() ) ) as $index => $option ) {
					$label = is_array( $option ) ? (string) ( $option['label'] ?? '' ) : (string) $option;

					if ( ( $taken[ $id ][ PlaceSettings::option_key( $label ) ][ $day ] ?? 0 ) < (int) $settings['options'][ $index ] ) {
						$all_full = false;
						break;
					}
				}

				$is_full = $all_full;
			}

			if ( $is_full ) {
				$full[] = $day;
			}
		}

		return array( 'full' => $full );
	}

	/**
	 * Vero se un campo Data serve a disponibilità o posti (posti per giorno o un campo a scelta collegato).
	 *
	 * @param array<string, array<string, mixed>> $fields   Campi del form.
	 * @param string                              $field_id Campo Data.
	 * @return bool
	 */
	public static function date_has_places( array $fields, string $field_id ): bool {
		$field = $fields[ $field_id ] ?? null;

		return is_array( $field ) && ( '' !== PlaceSettings::day_places( $field ) || self::has_linked_choice( $fields, $field_id ) );
	}

	/**
	 * @param array<string, array<string, mixed>> $fields   Campi del form.
	 * @param string                              $field_id Campo Data.
	 * @return bool
	 */
	private static function has_linked_choice( array $fields, string $field_id ): bool {
		foreach ( $fields as $candidate ) {
			$settings = PlaceSettings::read( $candidate );

			if ( $settings['enabled'] && $settings['date_field'] === $field_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Contatori dei campi nei giorni dati, con una sola query.
	 *
	 * @param int      $form_id   Id del form.
	 * @param string[] $field_ids Campi.
	 * @param string[] $days      Giorni ISO.
	 * @return array<string, array<string, array<string, int>>> Campo → opzione → giorno → presi.
	 */
	private static function taken( int $form_id, array $field_ids, array $days ): array {
		global $wpdb;

		$field_ids = array_values( array_unique( array_filter( $field_ids, 'strlen' ) ) );
		$out       = array();

		if ( array() === $field_ids || array() === $days ) {
			return $out;
		}

		$places = PlacesTables::table_name( PlacesTables::PLACES );
		$fields = implode( ',', array_fill( 0, count( $field_ids ), '%s' ) );
		$dates  = implode( ',', array_fill( 0, count( $days ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- contatori dei posti, segnaposto creati sul posto; dati sempre aggiornati.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT field_id, option_key, day, taken FROM `{$places}` WHERE form_id = %d AND field_id IN ({$fields}) AND day IN ({$dates})", array_merge( array( $form_id ), $field_ids, $days ) ) );

		foreach ( $rows as $row ) {
			$out[ (string) $row->field_id ][ (string) $row->option_key ][ (string) $row->day ] = (int) $row->taken;
		}

		return $out;
	}

	/**
	 * Limite di frequenza per IP (transient con la stessa radice di `Submission\RateLimiter`, quindi tolto alla
	 * disinstallazione con gli altri).
	 *
	 * @return bool Vero se la richiesta supera il limite.
	 */
	private static function rate_limited(): bool {
		$ip = IpSanitizer::resolve_remote_ip();

		if ( '' === $ip ) {
			return false;
		}

		$key   = 'logicoo_form_rl_av_' . hash( 'sha256', IpSanitizer::rate_limit_subject( $ip ) . '_' . gmdate( 'YmdHi' ) );
		$count = (int) FreshTransient::get( $key );

		if ( $count >= self::MAX_PER_MINUTE ) {
			return true;
		}

		set_transient( $key, $count + 1, 2 * MINUTE_IN_SECONDS );

		return false;
	}
}
