<?php
/**
 * Schermata "Statistiche" — andamento invii/viste e tasso di conversione.
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin\Pages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Database\EntryRepository;
use LogicooForm\Database\ViewsRepository;
use LogicooForm\Form\FormRepository;
use LogicooForm\Plugin;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Support\Capabilities;

/**
 * Pagina "Statistiche" (ST-001–ST-003, vedi `docs/SPECIFICATION.md` §16,
 * `docs/ARCHITECTURE.md` §13.4). Pagina di sola lettura: nessun nonce
 * (nessuna azione che modifica stato, stesso principio già vero per la sola
 * visualizzazione di `EntriesPage` prima di un'azione di eliminazione).
 * Riusa `EntriesPage::FILTER_FIELD` per il filtro per formulario invece di
 * una seconda costante con lo stesso valore.
 */
final class StatisticsPage {

	/**
	 * Slug della sotto-pagina di menu — unica fonte di verità, letta anche
	 * da `Admin\MenuManager`.
	 *
	 * @var string
	 */
	public const MENU_SLUG = 'logicoo-form-statistics';

	/**
	 * Nome del parametro GET dell'intervallo temporale selezionato.
	 *
	 * @var string
	 */
	public const RANGE_FIELD = 'logicoo_form_stats_range';

	/**
	 * Valori validi di `RANGE_FIELD`. `'30'` è il default (§13.4).
	 *
	 * @var string[]
	 */
	private const VALID_RANGES = array( '7', '30', '90', 'all' );

	/**
	 * Renderizza la schermata — chiamata dal callback registrato in
	 * `Admin\MenuManager`. Nessuna elaborazione da agganciare a
	 * `load-{hook}`: pagina di sola lettura, i filtri sono GET puri.
	 *
	 * @return void
	 */
	public static function render(): void {
		Capabilities::require_or_die();
		self::require_enabled_or_die();

		$filter_form_id = isset( $_GET[ EntriesPage::FILTER_FIELD ] ) ? absint( $_GET[ EntriesPage::FILTER_FIELD ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- filtro di sola lettura, nessuna scrittura.
		$range          = self::sanitize_range( isset( $_GET[ self::RANGE_FIELD ] ) ? sanitize_key( wp_unslash( $_GET[ self::RANGE_FIELD ] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- filtro di sola lettura, nessuna scrittura.

		list( $from, $to ) = self::resolve_range( $range, $filter_form_id );

		echo '<div class="wrap logicoo-form-statistics">';
		echo '<h1>' . esc_html__( 'Statistics', 'logicoo-form' ) . '</h1>';
		// Le viste si registrano solo con questa pagina attiva (M-14): i giorni precedenti hanno invii senza viste.
		echo '<p class="description">' . esc_html__( 'Views are counted only while the Statistics page is enabled.', 'logicoo-form' ) . '</p>';

		self::render_filter_bar( $filter_form_id, $range );

		/** @var EntryRepository $entry_repository */
		$entry_repository = Plugin::instance()->container()->get( 'entries.repository' );
		/** @var ViewsRepository $views_repository */
		$views_repository = Plugin::instance()->container()->get( 'views.repository' );

		$daily_entries = $entry_repository->daily_counts( $filter_form_id, $from, $to );
		$daily_views   = $views_repository->daily_counts( $filter_form_id, $from, $to );
		$total_entries = $entry_repository->total_in_range( $filter_form_id, $from, $to );
		$total_views   = $views_repository->total_in_range( $filter_form_id, $from, $to );

		if ( array() === $daily_entries && array() === $daily_views ) {
			echo '<p>' . esc_html__( 'No data available for this period.', 'logicoo-form' ) . '</p>';
			echo '</div>';
			return;
		}

		self::render_summary( $total_entries, $total_views );
		self::render_table( $from, $to, $daily_entries, $daily_views );

		echo '</div>';
	}

	/**
	 * Seconda linea di difesa (stesso principio di `Capabilities::require_or_die()`
	 * sopra): `Admin\MenuManager` non registra questa sotto-voce di menu quando
	 * l'impostazione è disattivata, ma un URL raggiunto direttamente (link salvato,
	 * bookmark) chiamerebbe comunque questo metodo — verificato di nuovo qui.
	 *
	 * @return void
	 */
	private static function require_enabled_or_die(): void {
		if ( ( new SettingsRepository() )->get( 'logicoo_form_enable_statistics_page' ) === '1' ) {
			return;
		}

		wp_die(
			esc_html__( 'The "Statistics" page is disabled. You can re-enable it in Settings → General.', 'logicoo-form' ),
			esc_html__( 'Page disabled', 'logicoo-form' ),
			array( 'response' => 403 )
		);
	}

	/**
	 * @param string $raw Valore grezzo di `RANGE_FIELD`.
	 * @return string Uno tra `VALID_RANGES`, `'30'` se non riconosciuto.
	 */
	private static function sanitize_range( string $raw ): string {
		return in_array( $raw, self::VALID_RANGES, true ) ? $raw : '30';
	}

	/**
	 * Risolve l'intervallo `[$from, $to]` (`Y-m-d`, entrambi inclusi) per il
	 * range/formulario selezionati. Per `'all'`: dalla data di creazione del
	 * formulario selezionato, o dalla data di creazione del formulario
	 * pubblicato più vecchio se è selezionato "Tutti i formulari" (nessun
	 * formulario pubblicato → intervallo di un solo giorno, oggi, coerente
	 * con l'assenza di qualunque dato da mostrare) — vedi
	 * docs/ARCHITECTURE.md §13.4.
	 *
	 * @param string $range          Uno tra `VALID_RANGES`.
	 * @param int    $filter_form_id `0` per tutti i formulari.
	 * @return array{0: string, 1: string}
	 */
	private static function resolve_range( string $range, int $filter_form_id ): array {
		$to = current_time( 'Y-m-d' );

		if ( 'all' !== $range ) {
			return array( gmdate( 'Y-m-d', strtotime( "-{$range} days", strtotime( $to ) ) ), $to );
		}

		if ( $filter_form_id > 0 ) {
			$post_date = get_post_field( 'post_date', $filter_form_id );
			return array( $post_date ? substr( (string) $post_date, 0, 10 ) : $to, $to );
		}

		/** @var FormRepository $form_repository */
		$form_repository = Plugin::instance()->container()->get( 'form.repository' );
		$oldest          = $to;

		foreach ( $form_repository->get_published_forms() as $form ) {
			$post_date = substr( (string) $form->post_date, 0, 10 );

			if ( $post_date < $oldest ) {
				$oldest = $post_date;
			}
		}

		return array( $oldest, $to );
	}

	/**
	 * @param int    $filter_form_id Formulario attualmente selezionato (`0` = tutti).
	 * @param string $range          Intervallo attualmente selezionato.
	 * @return void
	 */
	private static function render_filter_bar( int $filter_form_id, string $range ): void {
		/** @var FormRepository $form_repository */
		$form_repository = Plugin::instance()->container()->get( 'form.repository' );

		echo '<form method="get" class="logicoo-form-statistics-filter">';
		printf( '<input type="hidden" name="post_type" value="%s">', esc_attr( FormPostType::POST_TYPE ) );
		printf( '<input type="hidden" name="page" value="%s">', esc_attr( self::MENU_SLUG ) );

		printf(
			'<label for="%1$s" class="screen-reader-text">%2$s</label>',
			esc_attr( EntriesPage::FILTER_FIELD ),
			esc_html__( 'Filter by form', 'logicoo-form' )
		);
		printf( '<select id="%1$s" name="%1$s">', esc_attr( EntriesPage::FILTER_FIELD ) );
		printf( '<option value="0">%s</option>', esc_html__( 'All forms', 'logicoo-form' ) );

		foreach ( $form_repository->get_filter_options() as $form_id => $label ) {
			printf(
				'<option value="%1$d"%2$s>%3$s</option>',
				$form_id, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ID post (int), reso sicuro dalla coercizione numerica di "%1$d".
				selected( $filter_form_id, $form_id, false ),
				esc_html( $label )
			);
		}

		echo '</select> ';

		printf(
			'<label for="%1$s" class="screen-reader-text">%2$s</label>',
			esc_attr( self::RANGE_FIELD ),
			esc_html__( 'Time range', 'logicoo-form' )
		);
		printf( '<select id="%1$s" name="%1$s">', esc_attr( self::RANGE_FIELD ) );

		foreach ( self::range_labels() as $value => $label ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $range, $value, false ),
				esc_html( $label )
			);
		}

		echo '</select> ';

		printf( '<button type="submit" class="button">%s</button>', esc_html__( 'Filter', 'logicoo-form' ) );
		echo '</form>';
	}

	/**
	 * @return array<string, string> Mappa `valore RANGE_FIELD => etichetta`.
	 */
	private static function range_labels(): array {
		return array(
			'7'   => __( 'Last 7 days', 'logicoo-form' ),
			'30'  => __( 'Last 30 days', 'logicoo-form' ),
			'90'  => __( 'Last 90 days', 'logicoo-form' ),
			'all' => __( 'All time', 'logicoo-form' ),
		);
	}

	/**
	 * @param int $total_entries Totale invii nell'intervallo.
	 * @param int $total_views   Totale viste nell'intervallo.
	 * @return void
	 */
	private static function render_summary( int $total_entries, int $total_views ): void {
		echo '<div class="logicoo-form-statistics-summary">';

		self::render_summary_card( __( 'Total submissions', 'logicoo-form' ), (string) $total_entries );
		self::render_summary_card( __( 'Total views', 'logicoo-form' ), (string) $total_views );
		self::render_summary_card( __( 'Conversion rate', 'logicoo-form' ), self::format_rate( $total_entries, $total_views ) );

		echo '</div>';
	}

	/**
	 * @param string $label Etichetta della card.
	 * @param string $value Valore già formattato per la visualizzazione.
	 * @return void
	 */
	private static function render_summary_card( string $label, string $value ): void {
		echo '<div class="logicoo-form-statistics-card">';
		echo '<span class="logicoo-form-statistics-card-label">' . esc_html( $label ) . '</span>';
		echo '<span class="logicoo-form-statistics-card-value">' . esc_html( $value ) . '</span>';
		echo '</div>';
	}

	/**
	 * @param string             $from          Data di inizio intervallo (`Y-m-d`), inclusa.
	 * @param string             $to            Data di fine intervallo (`Y-m-d`), inclusa.
	 * @param array<string, int> $daily_entries Mappa `data => invii`, da `EntryRepository::daily_counts()`.
	 * @param array<string, int> $daily_views   Mappa `data => viste`, da `ViewsRepository::daily_counts()`.
	 * @return void
	 */
	private static function render_table( string $from, string $to, array $daily_entries, array $daily_views ): void {
		$max_entries = empty( $daily_entries ) ? 0 : max( $daily_entries );
		$max_views   = empty( $daily_views ) ? 0 : max( $daily_views );

		/** @var SettingsRepository $settings */
		$settings    = Plugin::instance()->container()->get( 'settings.repository' );
		$date_format = (string) $settings->get( 'logicoo_form_date_format' );

		echo '<table class="widefat striped logicoo-form-statistics-table">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Date', 'logicoo-form' ) . '</th>';
		echo '<th>' . esc_html__( 'Submissions', 'logicoo-form' ) . '</th>';
		echo '<th>' . esc_html__( 'Views', 'logicoo-form' ) . '</th>';
		echo '<th>' . esc_html__( 'Conversion rate', 'logicoo-form' ) . '</th>';
		echo '</tr></thead><tbody>';

		$current = strtotime( $to );
		$stop    = strtotime( $from );

		while ( $current >= $stop ) {
			$date    = gmdate( 'Y-m-d', $current );
			$entries = $daily_entries[ $date ] ?? 0;
			$views   = $daily_views[ $date ] ?? 0;

			echo '<tr>';
			echo '<td>' . esc_html( date_i18n( $date_format, $current ) ) . '</td>';
			echo '<td>' . self::bar_cell( $entries, $max_entries ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- bar_cell() esegue già l'escaping al suo interno.
			echo '</td>';
			echo '<td>' . self::bar_cell( $views, $max_views ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- bar_cell() esegue già l'escaping al suo interno.
			echo '</td>';
			echo '<td>' . esc_html( self::format_rate( $entries, $views ) ) . '</td>';
			echo '</tr>';

			$current = strtotime( '-1 day', $current );
		}

		echo '</tbody></table>';
	}

	/**
	 * Cella con il valore numerico e una barra CSS proporzionale al massimo
	 * della colonna — nessuna libreria di grafici JS, stesso principio già
	 * usato per la barra di avanzamento frontend (§4.12).
	 *
	 * @param int $value Valore di questa riga.
	 * @param int $max   Valore massimo della colonna (per la proporzione della barra).
	 * @return string Markup HTML già escapato.
	 */
	private static function bar_cell( int $value, int $max ): string {
		$percent = $max > 0 ? (int) round( ( $value / $max ) * 100 ) : 0;

		return sprintf(
			'<span class="logicoo-form-statistics-bar-value">%1$d</span><span class="logicoo-form-statistics-bar" style="width:%2$d%%"></span>',
			$value,
			$percent
		);
	}

	/**
	 * @param int $entries Totale invii.
	 * @param int $views   Totale viste.
	 * @return string Percentuale formattata, o "Non disponibile" se `$views` è `0` (mai una divisione per zero, ST-003).
	 */
	private static function format_rate( int $entries, int $views ): string {
		if ( 0 === $views ) {
			return __( 'Not available', 'logicoo-form' );
		}

		return number_format_i18n( ( $entries / $views ) * 100, 1 ) . '%';
	}
}
