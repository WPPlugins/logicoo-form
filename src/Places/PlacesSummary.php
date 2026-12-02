<?php
/**
 * Riepilogo dei posti in Risposte (BK-028).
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
use LogicooForm\Validation\Rules\DateCalendarRules;
use LogicooForm\Validation\Rules\DateFormatSupport;

/**
 * Sezione "Places" della pagina Risposte quando il filtro indica un form con posti (docs/ARCHITECTURE.md §56.5): per
 * ogni campo con posti una tabella "posti presi / totali" per opzione e per giorno, da oggi in avanti (più i posti
 * senza data), e i posti per giorno dei campi Data. I posti di un'opzione rinominata o tolta restano come "Removed
 * option" (la chiave è l'etichetta). Sotto, il pulsante "Recount" (POST con nonce, capability del plugin).
 */
final class PlacesSummary {

	/**
	 * Campo POST del pulsante "Recount" (id del form).
	 *
	 * @var string
	 */
	public const RECOUNT_FIELD = 'logicoo_form_places_recount';

	/**
	 * Righe massime per tabella.
	 *
	 * @var int
	 */
	private const MAX_ROWS = 200;

	/**
	 * Azione nonce del pulsante "Recount" per un form.
	 *
	 * @param int $form_id Id del form.
	 * @return string
	 */
	public static function nonce_action( int $form_id ): string {
		return 'logicoo_form_places_recount_' . $form_id;
	}

	/**
	 * Stampa il riepilogo, se il form ha posti.
	 *
	 * @param int $form_id Id del form filtrato.
	 * @return void
	 */
	public static function render( int $form_id ): void {
		if ( $form_id <= 0 || ! PlacesTables::exists_cached() ) {
			return;
		}

		/** @var FormRepository $forms */
		$forms  = Plugin::instance()->container()->get( 'form.repository' );
		$fields = $forms->fields_by_id( $form_id );
		$tables = self::tables( $form_id, $fields );

		if ( array() === $tables ) {
			return;
		}

		echo '<section class="logicoo-form-places-summary" aria-labelledby="logicoo-form-places-summary-title">';
		/* translators: bookable places (seats), not locations. */
		echo '<h2 id="logicoo-form-places-summary-title">' . esc_html__( 'Places', 'logicoo-form' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Places taken from today on. Changing the places of an option never cancels entries already saved.', 'logicoo-form' ) . '</p>';

		foreach ( $tables as $table ) {
			echo '<table class="widefat striped logicoo-form-places-table"><caption>' . esc_html( $table['caption'] ) . '</caption><thead><tr>';
			echo '<th scope="col">' . esc_html__( 'Date', 'logicoo-form' ) . '</th><th scope="col">' . esc_html__( 'Option', 'logicoo-form' ) . '</th><th scope="col">' . esc_html__( 'Taken / places', 'logicoo-form' ) . '</th>';
			echo '</tr></thead><tbody>';

			if ( array() === $table['rows'] ) {
				echo '<tr><td colspan="3">' . esc_html__( 'No places taken yet.', 'logicoo-form' ) . '</td></tr>';
			}

			foreach ( $table['rows'] as $row ) {
				printf(
					'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td></tr>',
					esc_html( $row['date'] ),
					esc_html( $row['option'] ),
					esc_html( $row['count'] )
				);
			}

			echo '</tbody></table>';
		}

		echo '<form method="post" class="logicoo-form-places-recount">';
		wp_nonce_field( self::nonce_action( $form_id ) );
		printf( '<input type="hidden" name="%1$s" value="%2$d">', esc_attr( self::RECOUNT_FIELD ), (int) $form_id );
		printf( '<button type="submit" class="button" aria-describedby="logicoo-form-places-recount-hint">%s</button>', esc_html__( 'Recount', 'logicoo-form' ) );
		echo '<p class="description" id="logicoo-form-places-recount-hint">' . esc_html__( 'Rebuilds the counters from the saved entries. Use it if the numbers look wrong.', 'logicoo-form' ) . '</p>';
		echo '</form></section>';
	}

	/**
	 * Tabelle del riepilogo.
	 *
	 * @param int                                 $form_id Id del form.
	 * @param array<string, array<string, mixed>> $fields  Campi del form.
	 * @return array<int, array{caption: string, rows: array<int, array{date: string, option: string, count: string}>}>
	 */
	public static function tables( int $form_id, array $fields ): array {
		$today  = current_datetime()->format( 'Y-m-d' );
		$taken  = self::taken( $form_id, $today );
		$tables = array();

		foreach ( $fields as $field_id => $field ) {
			$field_id = (string) $field_id;
			$settings = PlaceSettings::read( $field );

			if ( $settings['enabled'] ) {
				$capacities = array();
				$labels     = array();

				foreach ( array_values( (array) ( $field['options'] ?? array() ) ) as $index => $option ) {
					$label              = is_array( $option ) ? (string) ( $option['label'] ?? '' ) : (string) $option;
					$key                = PlaceSettings::option_key( $label );
					$labels[ $key ]     = $label;
					$capacities[ $key ] = $settings['options'][ $index ] ?? '';
				}

				$date_field = $fields[ $settings['date_field'] ] ?? null;
				$rows       = array();

				foreach ( $taken[ $field_id ] ?? array() as $key => $days ) {
					foreach ( $days as $day => $count ) {
						$rows[] = array(
							'sort'   => $day . '|' . ( $labels[ $key ] ?? "\u{FFFF}" ),
							'date'   => self::day_label( $day, $date_field ),
							'option' => $labels[ $key ] ?? __( 'Removed option', 'logicoo-form' ),
							'count'  => self::count_label( $count, $capacities[ $key ] ?? '' ),
						);
					}
				}

				$tables[] = array(
					/* translators: %s: field label. */
					'caption' => sprintf( __( 'Places of "%s"', 'logicoo-form' ), (string) ( $field['label'] ?? $field_id ) ),
					'rows'    => self::sorted( $rows ),
				);
			}

			$day_cap = PlaceSettings::day_places( $field );

			if ( '' !== $day_cap ) {
				$rows = array();

				foreach ( $taken[ $field_id ][''] ?? array() as $day => $count ) {
					$rows[] = array(
						'sort'   => $day,
						'date'   => self::day_label( $day, $field ),
						'option' => __( 'All options', 'logicoo-form' ),
						'count'  => self::count_label( $count, $day_cap ),
					);
				}

				$tables[] = array(
					/* translators: %s: field label. */
					'caption' => sprintf( __( 'Places per day of "%s"', 'logicoo-form' ), (string) ( $field['label'] ?? $field_id ) ),
					'rows'    => self::sorted( $rows ),
				);
			}
		}

		return $tables;
	}

	/**
	 * @param int        $count    Presi.
	 * @param int|string $capacity Capienza (`''` = illimitati).
	 * @return string
	 */
	private static function count_label( int $count, $capacity ): string {
		if ( '' === $capacity ) {
			/* translators: %s: number of places taken. */
			return sprintf( __( '%s (unlimited)', 'logicoo-form' ), number_format_i18n( $count ) );
		}

		$text = number_format_i18n( $count ) . ' / ' . number_format_i18n( (int) $capacity );

		/* translators: %s: places taken out of the total, for example "20 / 20". */
		return $count >= (int) $capacity ? sprintf( __( '%s, full', 'logicoo-form' ), $text ) : $text;
	}

	/**
	 * @param string                    $day   Giorno ISO o `PlacesTables::NO_DAY`.
	 * @param array<string, mixed>|null $field Campo Data.
	 * @return string
	 */
	private static function day_label( string $day, ?array $field ): string {
		if ( PlacesTables::NO_DAY === $day ) {
			return __( 'No date', 'logicoo-form' );
		}

		return DateCalendarRules::display( $day, DateFormatSupport::normalize( (string) ( $field['date_format'] ?? 'd/m/Y' ) ) );
	}

	/**
	 * @param array<int, array{sort: string, date: string, option: string, count: string}> $rows Righe.
	 * @return array<int, array{date: string, option: string, count: string}>
	 */
	private static function sorted( array $rows ): array {
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return strcmp( $a['sort'], $b['sort'] );
			}
		);

		return array_map(
			static function ( array $row ): array {
				unset( $row['sort'] );

				return $row;
			},
			array_slice( $rows, 0, self::MAX_ROWS )
		);
	}

	/**
	 * Contatori del form da oggi in avanti, più quelli senza data.
	 *
	 * @param int    $form_id Id del form.
	 * @param string $today   Oggi (fuso del sito).
	 * @return array<string, array<string, array<string, int>>> Campo → opzione → giorno → presi.
	 */
	private static function taken( int $form_id, string $today ): array {
		global $wpdb;

		$places = PlacesTables::table_name( PlacesTables::PLACES );
		$out    = array();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- contatori dei posti, nome interno della tabella; dati sempre aggiornati.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT field_id, option_key, day, taken FROM `{$places}` WHERE form_id = %d AND taken > 0 AND ( day >= %s OR day = %s ) ORDER BY day LIMIT 2000", $form_id, $today, PlacesTables::NO_DAY ) );

		foreach ( $rows as $row ) {
			$out[ (string) $row->field_id ][ (string) $row->option_key ][ (string) $row->day ] = (int) $row->taken;
		}

		return $out;
	}
}
