<?php
/**
 * Inventario dei testi traducibili di un form.
 *
 * @package LogicooForm
 */

namespace LogicooForm\I18n;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Email\NotificationRepository;
use LogicooForm\Fields\ChoiceOptions;
use LogicooForm\Form\FormMetaSchema;
use LogicooForm\Form\FormRepository;
use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\Form\LimitRuleRepository;

/**
 * ML-001 (docs/ARCHITECTURE.md §62.3) — ogni testo scritto dall'amministratore che il visitatore o il destinatario di
 * un'email può vedere, letto dal form **salvato** (le opzioni dinamiche di un addon non ci sono). Ogni riga ha un nome
 * stabile legato agli id (campo, opzione, pagina, notifica, blocco, regola), mai alla posizione. I testi vuoti non
 * entrano; i pulsanti lasciati al testo predefinito nemmeno, perché quello lo traduce già translate.wordpress.org.
 */
final class TextInventory {

	/**
	 * Testo di una riga.
	 */
	public const LINE = 'line';

	/**
	 * Testo su più righe.
	 */
	public const AREA = 'area';

	/**
	 * Testo con HTML ammesso (`wp_kses_post`).
	 */
	public const HTML = 'html';

	/**
	 * Prefisso dei nomi dei testi degli addon (`addon:{slug}:{nome}`, §62.3).
	 */
	public const ADDON_PREFIX = 'addon:';

	/**
	 * Testi di un addon al massimo, per form e generali (ML-011).
	 */
	public const MAX_ADDON_TEXTS = 500;

	/**
	 * Lunghezza massima del nome dato da un addon.
	 */
	private const MAX_NAME = 120;

	/**
	 * Chiavi dei campi, con il tipo di testo.
	 */
	private const FIELD_KEYS = array(
		'label'        => self::LINE,
		'description'  => self::HTML,
		'placeholder'  => self::LINE,
		'add_label'    => self::LINE,
		'item_title'   => self::LINE,
		'remove_label' => self::LINE,
	);

	/**
	 * Impostazioni del form, con il tipo di testo.
	 */
	private const SETTING_KEYS = array(
		// Si chiama "Internal form title" nelle impostazioni, ma l'intestazione del form lo mostra al visitatore.
		'title'           => self::LINE,
		'subtitle'        => self::AREA,
		'next_text'       => self::LINE,
		'prev_text'       => self::LINE,
		'submit_text'     => self::LINE,
		'after_message'   => self::HTML,
		'after_url'       => self::LINE,
		'pdf_header_text' => self::AREA,
		'pdf_footer_text' => self::AREA,
	);

	/**
	 * Testi delle notifiche, con il tipo di testo.
	 */
	public const NOTIFICATION_KEYS = array(
		'subject'         => self::LINE,
		'body'            => self::HTML,
		'ics_title'       => self::LINE,
		'ics_description' => self::AREA,
		'ics_location'    => self::LINE,
	);

	/**
	 * Impostazioni di testo del form, con il tipo di testo.
	 *
	 * @return array<string, string>
	 */
	public static function setting_keys(): array {
		return self::SETTING_KEYS;
	}

	/**
	 * Testi del form.
	 *
	 * @param int $form_id Id del form.
	 * @return array<string, array{text: string, kind: string, label: string}> Nome stabile => riga.
	 */
	public static function for_form( int $form_id ): array {
		$rows = array();

		foreach ( ( new FormRepository() )->get_structure( $form_id )->to_array()['pages'] as $number => $page ) {
			if ( ! is_array( $page ) ) {
				continue;
			}

			/* translators: %d: page number. */
			$page_name = sprintf( __( 'Page %d', 'logicoo-form' ), (int) $number + 1 );

			if ( is_string( $page['id'] ?? null ) && '' !== $page['id'] ) {
				self::add( $rows, 'page:' . $page['id'] . ':title', $page['title'] ?? '', self::LINE, $page_name . ' · ' . __( 'Title', 'logicoo-form' ) );
			}

			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				self::field( $rows, $field, '' );
			}
		}

		self::settings( $rows, $form_id );
		self::notifications( $rows, $form_id );

		foreach ( ( new LimitRuleRepository() )->get_limits( $form_id ) as $rule ) {
			if ( is_array( $rule ) && is_string( $rule['id'] ?? null ) && '' !== $rule['id'] ) {
				self::add( $rows, 'limit:' . $rule['id'] . ':message', $rule['message'] ?? '', self::AREA, __( 'Limit message', 'logicoo-form' ) );
			}
		}

		/**
		 * ML-009 — testi di un addon legati a questo form, registrati con quelli del form (docs/ARCHITECTURE.md §62.9).
		 *
		 * @since 1.11.0
		 *
		 * @param array<int, mixed> $texts   Righe `{ name, text, kind, label }` (vuoto); `name` = `slug:nome`.
		 * @param int               $form_id Id del form.
		 */
		$addon = apply_filters( 'logicoo_form_translatable_texts', array(), $form_id );

		return $rows + self::addon_rows( $addon, 'form #' . $form_id );
	}

	/**
	 * ML-009 — testi generali degli addon (impostazioni con un testo visibile), in un gruppo a parte del plugin di
	 * traduzione.
	 *
	 * @return array<string, array{text: string, kind: string, label: string}> Nome stabile => riga.
	 */
	public static function global_texts(): array {
		/**
		 * Testi generali di un addon, non legati a un form (docs/ARCHITECTURE.md §62.9).
		 *
		 * @since 1.11.0
		 *
		 * @param array<int, mixed> $texts Righe `{ name, text, kind, label }` (vuoto); `name` = `slug:nome`.
		 */
		$addon = apply_filters( 'logicoo_form_translatable_global_texts', array() );

		return self::addon_rows( $addon, 'global texts' );
	}

	/**
	 * Nome stabile di un testo di un addon nell'inventario.
	 *
	 * @param string $name Nome dato dall'addon (`slug:nome`).
	 * @return string
	 */
	public static function addon_key( string $name ): string {
		return self::ADDON_PREFIX . $name;
	}

	/**
	 * Righe di un addon ripulite: nome `slug:nome` (`[a-z0-9_:-]`, al massimo 120 caratteri), testo non vuoto, tipo noto
	 * (altrimenti `line`), al massimo `MAX_ADDON_TEXTS`. Le righe non valide si scartano con una riga nel registro.
	 *
	 * @param mixed  $raw   Valore del filtro.
	 * @param string $where Dove, per il registro.
	 * @return array<string, array{text: string, kind: string, label: string}>
	 */
	private static function addon_rows( $raw, string $where ): array {
		$rows    = array();
		$skipped = 0;

		foreach ( is_array( $raw ) ? $raw : array() as $item ) {
			$name = is_array( $item ) && is_string( $item['name'] ?? null ) ? $item['name'] : '';
			$text = is_array( $item ) && is_string( $item['text'] ?? null ) ? $item['text'] : '';

			if ( 1 !== preg_match( '/^[a-z0-9_-]+:[a-z0-9_:-]+$/', $name ) || strlen( $name ) > self::MAX_NAME || count( $rows ) >= self::MAX_ADDON_TEXTS ) {
				++$skipped;
				continue;
			}

			if ( '' === trim( $text ) ) {
				continue;
			}

			$kind  = in_array( $item['kind'] ?? '', array( self::LINE, self::AREA, self::HTML ), true ) ? $item['kind'] : self::LINE;
			$label = sanitize_text_field( is_string( $item['label'] ?? null ) && '' !== $item['label'] ? $item['label'] : $name );

			$rows[ self::addon_key( $name ) ] = array(
				'text'  => $text,
				'kind'  => $kind,
				'label' => $label,
			);
		}

		if ( $skipped > 0 ) {
			\LogicooForm\Logging\Logger::warning( sprintf( '%d add-on texts for translation ignored (%s): invalid name or more than %d texts.', $skipped, $where, self::MAX_ADDON_TEXTS ) );
		}

		return $rows;
	}

	/**
	 * Testi di un campo e, per un gruppo ripetibile, dei suoi figli.
	 *
	 * @param array<string, array{text: string, kind: string, label: string}> $rows   Righe raccolte.
	 * @param mixed                                                           $field  Campo salvato.
	 * @param string                                                          $group Id del gruppo, vuoto fuori da un gruppo.
	 * @return void
	 */
	private static function field( array &$rows, $field, string $group ): void {
		if ( ! is_array( $field ) || ! is_string( $field['id'] ?? null ) || '' === $field['id'] ) {
			return;
		}

		$id    = '' === $group ? $field['id'] : $group . '/' . $field['id'];
		$title = '' !== trim( wp_strip_all_tags( (string) ( $field['label'] ?? '' ) ) ) ? wp_strip_all_tags( (string) $field['label'] ) : $id;
		$names = array(
			'label'        => __( 'Label', 'logicoo-form' ),
			'description'  => __( 'Description', 'logicoo-form' ),
			'placeholder'  => __( 'Placeholder', 'logicoo-form' ),
			'add_label'    => __( 'Add button', 'logicoo-form' ),
			'item_title'   => __( 'Row title', 'logicoo-form' ),
			'remove_label' => __( 'Remove button', 'logicoo-form' ),
		);

		foreach ( self::FIELD_KEYS as $key => $kind ) {
			self::add( $rows, 'field:' . $id . ':' . $key, $field[ $key ] ?? '', $kind, $title . ' · ' . $names[ $key ] );
		}

		// Campo HTML: contenuto libero.
		if ( 'html' === ( $field['type'] ?? '' ) ) {
			self::add( $rows, 'field:' . $id . ':content', $field['content'] ?? '', self::HTML, $title . ' · ' . __( 'Content', 'logicoo-form' ) );
		}

		foreach ( (array) ( $field['options'] ?? array() ) as $option ) {
			$option_id = ChoiceOptions::option_id( $option );

			if ( '' !== $option_id && is_array( $option ) ) {
				self::add( $rows, 'field:' . $id . ':option:' . $option_id, $option['label'] ?? '', self::LINE, $title . ' · ' . __( 'Option', 'logicoo-form' ) );
			}
		}

		// Doppio campo: etichetta e segnaposto di ogni colonna.
		foreach ( (array) ( $field['sub'] ?? array() ) as $sub ) {
			if ( is_array( $sub ) && is_string( $sub['id'] ?? null ) && '' !== $sub['id'] ) {
				self::add( $rows, 'field:' . $id . '/' . $sub['id'] . ':label', $sub['label'] ?? '', self::LINE, $title . ' · ' . __( 'Label', 'logicoo-form' ) );
				self::add( $rows, 'field:' . $id . '/' . $sub['id'] . ':placeholder', $sub['placeholder'] ?? '', self::LINE, $title . ' · ' . __( 'Placeholder', 'logicoo-form' ) );
			}
		}

		if ( '' === $group ) {
			foreach ( (array) ( $field['fields'] ?? array() ) as $child ) {
				self::field( $rows, $child, $field['id'] );
			}
		}
	}

	/**
	 * Impostazioni di testo del form, senza quelle lasciate al valore predefinito.
	 *
	 * @param array<string, array{text: string, kind: string, label: string}> $rows    Righe raccolte.
	 * @param int                                                             $form_id Id del form.
	 * @return void
	 */
	private static function settings( array &$rows, int $form_id ): void {
		$settings = new FormSettingsRepository();
		$schema   = FormMetaSchema::config_keys();

		foreach ( self::SETTING_KEYS as $key => $kind ) {
			$value   = (string) $settings->get( $form_id, $key );
			$default = (string) FormMetaSchema::default( $key );

			if ( '' !== $default && $value === $default ) {
				continue;
			}

			self::add( $rows, 'setting:' . $key, $value, $kind, wp_strip_all_tags( (string) ( $schema[ $key ]['label'] ?? $key ) ) );
		}
	}

	/**
	 * Testi delle notifiche e dei loro blocchi condizionali.
	 *
	 * @param array<string, array{text: string, kind: string, label: string}> $rows    Righe raccolte.
	 * @param int                                                             $form_id Id del form.
	 * @return void
	 */
	private static function notifications( array &$rows, int $form_id ): void {
		$names = array(
			'subject'         => __( 'Subject', 'logicoo-form' ),
			'body'            => __( 'Message', 'logicoo-form' ),
			'ics_title'       => __( 'Event title', 'logicoo-form' ),
			'ics_description' => __( 'Event description', 'logicoo-form' ),
			'ics_location'    => __( 'Event location', 'logicoo-form' ),
		);

		foreach ( ( new NotificationRepository() )->get_notifications( $form_id ) as $notification ) {
			if ( ! is_array( $notification ) || ! is_string( $notification['id'] ?? null ) || '' === $notification['id'] ) {
				continue;
			}

			$prefix = 'notification:' . $notification['id'] . ':';
			$title  = '' !== (string) ( $notification['name'] ?? '' ) ? (string) $notification['name'] : $notification['id'];

			foreach ( self::NOTIFICATION_KEYS as $key => $kind ) {
				self::add( $rows, $prefix . $key, $notification[ $key ] ?? '', $kind, $title . ' · ' . $names[ $key ] );
			}

			foreach ( (array) ( $notification['blocks'] ?? array() ) as $block ) {
				if ( is_array( $block ) && is_string( $block['name'] ?? null ) && '' !== $block['name'] ) {
					self::add( $rows, $prefix . 'block:' . $block['name'] . ':body', $block['body'] ?? '', self::HTML, $title . ' · ' . $block['name'] );
					self::add( $rows, $prefix . 'block:' . $block['name'] . ':else', $block['else'] ?? '', self::HTML, $title . ' · ' . $block['name'] . ' · ' . __( 'Otherwise', 'logicoo-form' ) );
				}
			}
		}
	}

	/**
	 * Aggiunge una riga se il testo non è vuoto.
	 *
	 * @param array<string, array{text: string, kind: string, label: string}> $rows  Righe raccolte.
	 * @param string                                                          $name  Nome stabile.
	 * @param mixed                                                           $text  Testo salvato.
	 * @param string                                                          $kind  Tipo di testo.
	 * @param string                                                          $label Descrizione per il traduttore.
	 * @return void
	 */
	private static function add( array &$rows, string $name, $text, string $kind, string $label ): void {
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			return;
		}

		$rows[ $name ] = array(
			'text'  => $text,
			'kind'  => $kind,
			'label' => $label,
		);
	}
}
