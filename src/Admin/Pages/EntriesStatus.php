<?php
/**
 * Stato delle prenotazioni nella schermata "Risposte" (BK-032, BK-033).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin\Pages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Entries\EntryStatus;
use LogicooForm\Entries\StatusActions;
use LogicooForm\Support\Capabilities;
use LogicooForm\Support\Nonces;

/**
 * Parti della pagina Risposte legate agli stati (docs/ARCHITECTURE.md §56.6), solo per i form con "Track the status of
 * entries":
 *
 * - colonna "Status" e filtro per stato, con un form scelto nel filtro (come le colonne degli addon);
 * - nel dettaglio: stato, storico e pulsanti "Confirm", "Cancel booking", "Restore" (AJAX, `handle_ajax()`);
 * - azioni in blocco "Mark as confirmed" e "Cancel" nel form in blocco della lista (funzionano senza JavaScript).
 *
 * Ogni cambio passa da `Entries\StatusActions`, dopo nonce e capability del plugin.
 */
final class EntriesStatus {

	/**
	 * Azione AJAX del dettaglio.
	 *
	 * @var string
	 */
	public const AJAX_ACTION = 'logicoo_form_entry_status';

	/**
	 * Campo POST delle azioni in blocco (`confirm` o `cancel`).
	 *
	 * @var string
	 */
	public const BULK_FIELD = 'logicoo_form_status_bulk';

	/**
	 * Form che tengono gli stati, per richiesta.
	 *
	 * @var array<int, bool>
	 */
	private static $tracking = array();

	/**
	 * @return void
	 */
	public static function register(): void {
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( self::class, 'handle_ajax' ) );
	}

	/**
	 * @param int $form_id Id del form.
	 * @return bool Il form tiene gli stati (memorizzato per la richiesta).
	 */
	public static function tracking( int $form_id ): bool {
		if ( ! isset( self::$tracking[ $form_id ] ) ) {
			self::$tracking[ $form_id ] = StatusActions::tracking( $form_id );
		}

		return self::$tracking[ $form_id ];
	}

	/**
	 * Dati dello stato per la modale del dettaglio.
	 *
	 * @param int $entry_id Id della risposta.
	 * @param int $form_id  Id del form della risposta.
	 * @return array{value: string, label: string, history: string[], actions: array<int, array{action: string, label: string}>}|null
	 *         `null` se il form non tiene gli stati.
	 */
	public static function payload( int $entry_id, int $form_id ): ?array {
		if ( ! self::tracking( $form_id ) ) {
			return null;
		}

		$state = EntryStatus::get( $entry_id );

		return array(
			'value'   => $state,
			'label'   => EntryStatus::label( $state ),
			'history' => self::history_lines( $entry_id ),
			'actions' => self::actions_for( $state ),
		);
	}

	/**
	 * Pulsanti disponibili per uno stato.
	 *
	 * @param string $state Stato effettivo.
	 * @return array<int, array{action: string, label: string}>
	 */
	private static function actions_for( string $state ): array {
		if ( EntryStatus::CANCELLED === $state ) {
			return array(
				array(
					'action' => 'restore',
					'label'  => __( 'Restore', 'logicoo-form' ),
				),
			);
		}

		$actions = array();

		if ( EntryStatus::PENDING === $state ) {
			$actions[] = array(
				'action' => 'confirm',
				'label'  => __( 'Confirm', 'logicoo-form' ),
			);
		}

		$actions[] = array(
			'action' => 'cancel',
			'label'  => __( 'Cancel booking', 'logicoo-form' ),
		);

		return $actions;
	}

	/**
	 * Storico in righe di testo, dal più recente.
	 *
	 * @param int  $entry_id    Id della risposta.
	 * @param bool $staff_names Con `false` un cambio manuale dice "by the site staff" invece del nome dell'utente:
	 *                          l'esportazione privacy (BK-036) non rivela chi lavora sul sito.
	 * @return string[]
	 */
	public static function history_lines( int $entry_id, bool $staff_names = true ): array {
		$lines = array();

		foreach ( array_reverse( EntryStatus::history( $entry_id ) ) as $item ) {
			$change = sprintf(
				/* translators: 1: previous status, 2: new status. */
				__( '%1$s → %2$s', 'logicoo-form' ),
				EntryStatus::label( $item['from'] ),
				EntryStatus::label( $item['to'] )
			);

			if ( 'expired' === $item['cause'] ) {
				$who = __( 'automatically, the waiting time expired', 'logicoo-form' );
			} elseif ( 'addon' === $item['cause'] ) {
				$who = __( 'by an add-on', 'logicoo-form' );
			} elseif ( ! $staff_names ) {
				$who = __( 'by the site staff', 'logicoo-form' );
			} else {
				$user = $item['user_id'] > 0 ? get_userdata( $item['user_id'] ) : false;
				$who  = false === $user
					? __( 'by a user who no longer exists', 'logicoo-form' )
					/* translators: %s: display name of the user. */
					: sprintf( __( 'by %s', 'logicoo-form' ), $user->display_name );
			}

			$lines[] = sprintf(
				/* translators: 1: date and time, 2: status change (e.g. "Confirmed → Cancelled"), 3: who made it (e.g. "by Anna"). */
				__( '%1$s: %2$s, %3$s', 'logicoo-form' ),
				EntriesPage::format_date( $item['at'] ),
				$change,
				$who
			);
		}

		return $lines;
	}

	/**
	 * Tendina del filtro per stato (solo con un form che tiene gli stati).
	 *
	 * @param EntriesListState $state Stato della lista.
	 * @return void
	 */
	public static function render_filter( EntriesListState $state ): void {
		if ( $state->form_id <= 0 || ! self::tracking( $state->form_id ) ) {
			return;
		}

		printf(
			'<label for="%1$s" class="screen-reader-text">%2$s</label><select id="%1$s" name="%1$s"><option value="">%3$s</option>',
			esc_attr( EntriesListState::STATUS_FIELD ),
			esc_html__( 'Filter by status', 'logicoo-form' ),
			esc_html__( 'All statuses', 'logicoo-form' )
		);

		foreach ( EntryStatus::ALL as $value ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $state->status, $value, false ), esc_html( EntryStatus::label( $value ) ) );
		}

		echo '</select> ';
	}

	/**
	 * Pulsanti in blocco, nel form in blocco della lista (stesso nonce dell'eliminazione).
	 *
	 * @param int $form_id Form filtrato (o della risposta guardata da sola).
	 * @return void
	 */
	public static function render_bulk_buttons( int $form_id ): void {
		if ( $form_id <= 0 || ! self::tracking( $form_id ) ) {
			return;
		}

		printf(
			' <button type="submit" name="%1$s" value="confirm" class="button">%2$s</button>',
			esc_attr( self::BULK_FIELD ),
			esc_html__( 'Mark as confirmed', 'logicoo-form' )
		);
		printf(
			' <button type="submit" name="%1$s" value="cancel" class="button" data-role="bulk-cancel">%2$s</button>',
			esc_attr( self::BULK_FIELD ),
			esc_html__( 'Cancel', 'logicoo-form' )
		);
	}

	/**
	 * Applica un'azione in blocco alle risposte del form (id già filtrati dal chiamante).
	 *
	 * @param string $action `confirm` o `cancel`.
	 * @param int[]  $ids    Risposte del form.
	 * @return array{changed: int, failed: int}
	 */
	public static function apply_bulk( string $action, array $ids ): array {
		$changed = 0;
		$failed  = 0;
		$user_id = get_current_user_id();

		foreach ( $ids as $entry_id ) {
			$result = 'cancel' === $action ? StatusActions::cancel( $entry_id, $user_id ) : StatusActions::confirm( $entry_id, $user_id );

			if ( true === $result ) {
				++$changed;
			} else {
				++$failed;
			}
		}

		return array(
			'changed' => $changed,
			'failed'  => $failed,
		);
	}

	/**
	 * Cambio di stato dal dettaglio: nonce, capability, poi `StatusActions`. Risponde con lo stato nuovo, oppure con un
	 * errore e il messaggio da mostrare.
	 *
	 * @return void
	 */
	public static function handle_ajax(): void {
		if ( false === check_ajax_referer( Nonces::ENTRY_STATUS, 'nonce', false ) ) {
			wp_send_json_error( null, 403 );
		}

		if ( ! Capabilities::current_user_can_manage() ) {
			wp_send_json_error( null, 403 );
		}

		$entry_id = isset( $_POST['entry'] ) ? absint( wp_unslash( $_POST['entry'] ) ) : 0;
		$action   = isset( $_POST['status_action'] ) ? sanitize_key( wp_unslash( $_POST['status_action'] ) ) : '';
		$user_id  = get_current_user_id();

		if ( 'confirm' === $action ) {
			$result  = StatusActions::confirm( $entry_id, $user_id );
			$message = __( 'Entry confirmed.', 'logicoo-form' );
		} elseif ( 'cancel' === $action ) {
			$result  = StatusActions::cancel( $entry_id, $user_id );
			$message = __( 'Booking cancelled. Its places are free again.', 'logicoo-form' );
		} elseif ( 'restore' === $action ) {
			$result  = StatusActions::restore( $entry_id, $user_id );
			$message = __( 'Entry restored.', 'logicoo-form' );
		} else {
			wp_send_json_error( null, 400 );
		}

		if ( true !== $result ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 409 );
		}

		$form_id = (int) ( ( new \LogicooForm\Database\EntryRepository() )->find( $entry_id )->form_id ?? 0 );

		wp_send_json_success(
			array(
				'status'  => self::payload( $entry_id, $form_id ),
				'message' => $message,
			)
		);
	}
}
