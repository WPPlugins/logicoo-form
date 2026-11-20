<?php
/**
 * Meta box "Configurazione formulario".
 *
 * @package LogicooForm
 */

namespace LogicooForm\Admin\MetaBoxes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Admin\Notices;
use LogicooForm\Form\AddonConfig;
use LogicooForm\Form\FormFeatures;
use LogicooForm\Form\FormMetaSchema;
use LogicooForm\Form\FormRepository;
use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\Plugin;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Support\Nonces;

/**
 * Meta box "Configurazione formulario": rendering generico guidato da
 * `Form\FormMetaSchema::config_keys()`
 * — stesso pattern già usato da `Admin\Pages\SettingsPage` per le
 * impostazioni globali, applicato qui alle impostazioni per-formulario.
 *
 * **Semplificazione dichiarata**: nessuno show/hide dinamico via JS dei
 * campi non pertinenti alla scelta corrente (es. colore barra visibile solo
 * se tipo="percentuale", URL redirect visibile solo se
 * comportamento="redirect"): tutti i campi sono sempre visibili,
 * organizzati in sezioni. È solo una scelta di presentazione.
 *
 * Salvataggio tramite il normale invio del form di modifica post di
 * WordPress (nessun AJAX), stesso pattern di `BuilderMetaBox`/`EmailNotificationsMetaBox`.
 */
final class FormSettingsMetaBox {

	/**
	 * Nome del campo nonce.
	 *
	 * @var string
	 */
	private const NONCE_FIELD = 'logicoo_form_settings_nonce';

	/**
	 * Formulario mostrato dalla meta box, per i controlli che ne leggono la struttura.
	 *
	 * @var int
	 */
	private static int $form_id = 0;

	/**
	 * Registra gli hook di questa classe.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add_meta_box' ) );
		add_action( 'save_post_' . FormPostType::POST_TYPE, array( self::class, 'save' ) );
	}

	/**
	 * @return void
	 */
	public static function add_meta_box(): void {
		add_meta_box(
			'logicoo_form_settings',
			__( 'Form Configuration', 'logicoo-form' ),
			array( self::class, 'render' ),
			FormPostType::POST_TYPE,
			'normal',
			'core'
		);
	}

	/**
	 * @param \WP_Post $post Post formulario in modifica.
	 * @return void
	 */
	public static function render( \WP_Post $post ): void {
		wp_nonce_field( Nonces::form_settings_save( $post->ID ), self::NONCE_FIELD );

		self::$form_id = (int) $post->ID;

		/** @var FormSettingsRepository $repository */
		$repository = Plugin::instance()->container()->get( 'form.settings_repository' );
		$values     = $repository->get_all( $post->ID );

		foreach ( FormMetaSchema::groups() as $group_key => $group_label ) {
			self::render_group( $group_key, $group_label, $values );

			if ( 'general' === $group_key ) {
				self::render_features( (int) $post->ID );
			}
		}
	}

	/**
	 * Sezione "Funzioni" (QC-001): un interruttore per funzione registrata in `Form\FormFeatures`, con le sue
	 * impostazioni subito sotto. `form-settings.js` nasconde le impostazioni di una funzione spenta e avvisa il builder
	 * del cambio (QC-003); senza JavaScript restano tutte visibili.
	 *
	 * @param int $form_id Id del form.
	 * @return void
	 */
	private static function render_features( int $form_id ): void {
		echo '<fieldset class="logicoo-form-settings-group" data-group="features">';
		echo '<legend>' . esc_html__( 'Features', 'logicoo-form' ) . '</legend>';

		foreach ( FormFeatures::all() as $id => $feature ) {
			$values = FormFeatures::values( $form_id, $id );
			$name   = FormFeatures::REQUEST_KEY . '[' . $id . ']';

			echo '<p class="logicoo-form-settings-field">';
			printf(
				'<label><input type="checkbox" name="%1$s" value="1" data-lf-feature-toggle="%2$s"%3$s> %4$s</label>',
				esc_attr( $name . '[enabled]' ),
				esc_attr( $id ),
				checked( '1', (string) $values['enabled'], false ),
				esc_html( $feature['label'] )
			);

			if ( '' !== $feature['description'] ) {
				echo '<span class="description">' . esc_html( $feature['description'] ) . '</span>';
			}

			// QU-C2: link alle impostazioni dell'addon, mostrato da `form-settings.js` solo con la funzione accesa e
			// l'elemento presente nella pagina; senza JavaScript è un'ancora qualsiasi.
			if ( '' !== ( $feature['panel'] ?? '' ) ) {
				printf(
					' <a href="#%1$s" class="logicoo-form-feature-panel-link" data-lf-feature-panel="%2$s" aria-label="%3$s"%4$s>%5$s</a>',
					esc_attr( $feature['panel'] ),
					esc_attr( $id ),
					/* translators: %s: name of the feature, for example "Quiz & Scoring". */
					esc_attr( sprintf( __( 'Open settings of %s', 'logicoo-form' ), $feature['label'] ) ),
					'1' === (string) $values['enabled'] ? '' : ' hidden',
					esc_html__( 'Open settings', 'logicoo-form' )
				);
			}

			echo '</p>';

			if ( array() === $feature['settings'] ) {
				continue;
			}

			printf( '<div class="logicoo-form-feature-settings" data-lf-feature-settings="%s">', esc_attr( $id ) );

			foreach ( $feature['settings'] as $key => $definition ) {
				self::render_field_named( $name . '[' . $key . ']', $definition, $values[ $key ] ?? $definition['default'] );
			}

			echo '</div>';
		}

		echo '</fieldset>';
	}

	/**
	 * @param string               $group_key   Identificativo del gruppo.
	 * @param string               $group_label Etichetta visibile del gruppo.
	 * @param array<string, mixed> $values      Valori correnti, per nome breve.
	 * @return void
	 */
	private static function render_group( string $group_key, string $group_label, array $values ): void {
		$short_keys = FormMetaSchema::keys_by_group( $group_key );

		if ( array() === $short_keys ) {
			return;
		}

		$schema = FormMetaSchema::config_keys();

		/*
		 * `data-group` è un marcatore puramente presentazionale, consumato
		 * solo da `form-settings.js` per raggruppare
		 * visivamente i campi del gruppo "Pulsanti" — nessun impatto su
		 * salvataggio/validazione, che restano guidati unicamente da
		 * `FormMetaSchema`.
		 */
		printf( '<fieldset class="logicoo-form-settings-group" data-group="%s">', esc_attr( $group_key ) );
		echo '<legend>' . esc_html( $group_label ) . '</legend>';

		foreach ( $short_keys as $short_key ) {
			self::render_field( $short_key, $schema[ $short_key ], $values[ $short_key ] );
		}

		echo '</fieldset>';
	}

	/**
	 * @param string               $short_key  Nome breve dell'impostazione.
	 * @param array<string, mixed> $definition Definizione dichiarata in `FormMetaSchema`.
	 * @param mixed                $value      Valore corrente, già sanitizzato.
	 * @return void
	 */
	private static function render_field( string $short_key, array $definition, $value ): void {
		self::render_field_named( FormMetaSchema::meta_key( $short_key ), $definition, $value );
	}

	/**
	 * Un controllo con il nome dato (anche `logicoo_form_features[id][chiave]` per le funzioni).
	 *
	 * @param string               $field_name Nome e id del controllo.
	 * @param array<string, mixed> $definition Definizione (`FormMetaSchema` o impostazione di `Form\FormFeatures`).
	 * @param mixed                $value      Valore corrente, già sanitizzato.
	 * @return void
	 */
	private static function render_field_named( string $field_name, array $definition, $value ): void {
		echo '<p class="logicoo-form-settings-field">';

		if ( 'checkbox' !== $definition['control'] ) {
			printf( '<label for="%1$s">%2$s</label>', esc_attr( $field_name ), esc_html( $definition['label'] ) );
		}

		switch ( $definition['control'] ) {
			case 'select':
				self::render_select( $field_name, $definition['options'], $value );
				break;

			case 'checkbox':
				self::render_checkbox( $field_name, (string) $value, $definition['label'] );
				break;

			case 'color':
				self::render_color( $field_name, (string) $value );
				break;

			case 'media':
				self::render_media( $field_name, (int) $value );
				break;

			case 'number':
				self::render_number( $field_name, $value, $definition );
				break;

			case 'textarea':
				self::render_textarea( $field_name, (string) $value, false );
				break;

			case 'html_textarea':
				self::render_textarea( $field_name, (string) $value, true );
				break;

			case 'email_field':
				self::render_select( $field_name, self::email_field_options( (string) $value ), $value );
				break;

			default:
				self::render_text( $field_name, (string) $value );
				break;
		}

		echo '</p>';
	}

	/**
	 * @param string                $field_name Nome/id del controllo.
	 * @param array<string, string> $options    Opzioni (valore => etichetta).
	 * @param mixed                 $selected   Valore attualmente selezionato.
	 * @return void
	 */
	private static function render_select( string $field_name, array $options, $selected ): void {
		printf( '<select id="%1$s" name="%1$s">', esc_attr( $field_name ) );

		foreach ( $options as $option_value => $option_label ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $option_value ),
				selected( $selected, $option_value, false ),
				esc_html( $option_label )
			);
		}

		echo '</select>';
	}

	/**
	 * Campi Email del formulario salvato (tutte le pagine, anche disattivate:
	 * le risposte già ricevute possono venire da lì). Un valore salvato che non
	 * corrisponde più a un campo resta selezionabile, segnalato come rimosso.
	 *
	 * @param string $selected Valore attualmente salvato.
	 * @return array<string, string>
	 */
	private static function email_field_options( string $selected ): array {
		$options = array( '' => __( 'First Email field of the form', 'logicoo-form' ) );

		/** @var FormRepository $forms */
		$forms = Plugin::instance()->container()->get( 'form.repository' );

		foreach ( $forms->get_structure( self::$form_id )->pages() as $page ) {
			foreach ( (array) ( $page['fields'] ?? array() ) as $field ) {
				$field_id = (string) ( $field['id'] ?? '' );

				if ( '' === $field_id || 'email' !== ( $field['type'] ?? '' ) ) {
					continue;
				}

				$label                = (string) ( $field['label'] ?? '' );
				$options[ $field_id ] = '' !== $label ? $label : $field_id;
			}
		}

		if ( '' !== $selected && ! isset( $options[ $selected ] ) ) {
			/* translators: %s: field ID. */
			$options[ $selected ] = sprintf( __( '%s (field removed)', 'logicoo-form' ), $selected );
		}

		return $options;
	}

	/**
	 * @param string $field_name Nome/id del controllo.
	 * @param string $value      Valore corrente (`'1'` o `'0'`).
	 * @param string $label      Etichetta mostrata accanto alla casella.
	 * @return void
	 */
	private static function render_checkbox( string $field_name, string $value, string $label ): void {
		printf(
			'<label><input type="checkbox" id="%1$s" name="%1$s" value="1"%2$s> %3$s</label>',
			esc_attr( $field_name ),
			checked( '1', $value, false ),
			esc_html( $label )
		);
	}

	/**
	 * Color picker nativo di WordPress (`wp-color-picker`/Iris) — vedi il
	 * commento gemello su `Admin\Pages\SettingsPage::render_color()`.
	 *
	 * @param string $field_name Nome/id del controllo.
	 * @param string $value      Valore corrente (colore esadecimale).
	 * @return void
	 */
	private static function render_color( string $field_name, string $value ): void {
		printf(
			'<input type="text" class="logicoo-form-color-picker" id="%1$s" name="%1$s" value="%2$s">',
			esc_attr( $field_name ),
			esc_attr( $value )
		);
	}

	/**
	 * Controllo `media` (`FormMetaSchema::media_field()`) — id nascosto +
	 * anteprima (`wp_get_attachment_image()`, `''` se l'id è `0` o non
	 * risolve più a un'immagine reale — mai un `<img>` con `src` vuoto) +
	 * 2 pulsanti nativi (`.button`), wiring del frame `wp.media` in
	 * `assets/admin/js/form-settings.js::initMediaPickers()`. Nessuna
	 * funzionalità JS-dipendente da progressive enhancement qui (a
	 * differenza del resto della meta box, non c'è un percorso "senza
	 * JavaScript" sensato per scegliere un'immagine dalla Libreria media —
	 * stessa eccezione dichiarata per il color picker, `render_color()`).
	 *
	 * @param string $field_name    Nome/id del controllo.
	 * @param int    $attachment_id Id dell'allegato corrente, `0` se nessuno.
	 * @return void
	 */
	private static function render_media( string $field_name, int $attachment_id ): void {
		echo '<div class="logicoo-form-media-field" data-media-field>';
		printf( '<input type="hidden" id="%1$s" name="%1$s" value="%2$d">', esc_attr( $field_name ), $attachment_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attachment_id è tipizzato int, reso sicuro dalla coercizione numerica di "%2$d".

		echo '<span class="logicoo-form-media-preview">';

		if ( $attachment_id > 0 ) {
			$image = wp_get_attachment_image( $attachment_id, 'medium' );

			if ( '' !== $image ) {
				echo $image; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup già sicuro, prodotto da wp_get_attachment_image() (funzione core WordPress).
			}
		}

		echo '</span>';

		printf(
			'<button type="button" class="button logicoo-form-media-select">%s</button>',
			esc_html__( 'Choose image', 'logicoo-form' )
		);
		printf(
			'<button type="button" class="button logicoo-form-media-remove"%s>%s</button>',
			$attachment_id > 0 ? '' : ' hidden',
			esc_html__( 'Remove', 'logicoo-form' )
		);
		echo '</div>';
	}

	/**
	 * @param string $field_name Nome/id del controllo.
	 * @param string $value      Valore corrente.
	 * @return void
	 */
	private static function render_text( string $field_name, string $value ): void {
		printf(
			'<input type="text" id="%1$s" name="%1$s" value="%2$s" class="widefat">',
			esc_attr( $field_name ),
			esc_attr( $value )
		);
	}

	/**
	 * @param string $field_name Nome/id del controllo.
	 * @param string $value      Valore corrente.
	 * @param bool   $html_hint  Se mostrare l'avviso "HTML limitato consentito" sotto il campo.
	 * @return void
	 */
	private static function render_textarea( string $field_name, string $value, bool $html_hint ): void {
		printf(
			'<textarea id="%1$s" name="%1$s" rows="4" class="widefat">%2$s</textarea>',
			esc_attr( $field_name ),
			esc_textarea( $value )
		);

		if ( $html_hint ) {
			echo '<span class="description">' . esc_html__( 'Limited HTML markup is allowed (no scripts).', 'logicoo-form' ) . '</span>';
		}
	}

	/**
	 * @param string               $field_name Nome/id del controllo.
	 * @param mixed                $value      Valore corrente.
	 * @param array<string, mixed> $definition Definizione del campo (per `min`/`max`/`step`).
	 * @return void
	 */
	private static function render_number( string $field_name, $value, array $definition ): void {
		printf(
			'<input type="number" id="%1$s" name="%1$s" value="%2$s" min="%3$s" max="%4$s" step="%5$s" class="small-text">',
			esc_attr( $field_name ),
			esc_attr( (string) $value ),
			esc_attr( (string) ( $definition['min'] ?? '' ) ),
			esc_attr( (string) ( $definition['max'] ?? '' ) ),
			esc_attr( (string) ( $definition['step'] ?? 'any' ) )
		);
	}

	/**
	 * Salva le impostazioni inviate — protetto da nonce per-formulario,
	 * guardia autosave, capability `edit_post` sul formulario specifico
	 * (stessa protezione di `BuilderMetaBox::save()`/`EmailNotificationsMetaBox::save()`).
	 * Se l'URL di redirect configurato non è same-host, viene scartato da
	 * `FormMetaSchema::sanitize_redirect_url()` — qui viene rilevato il
	 * rifiuto (valore grezzo non vuoto ma sanitizzato a stringa vuota) per
	 * mostrare una notice esplicita (mai un fallimento silenzioso).
	 *
	 * @param int $post_id ID del post in salvataggio.
	 * @return void
	 */
	public static function save( int $post_id ): void {
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) );

		if ( ! wp_verify_nonce( $nonce, Nonces::form_settings_save( $post_id ) ) ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$request = wp_unslash( $_POST );

		$after_url_field = FormMetaSchema::meta_key( 'after_url' );
		$raw_after_url   = is_string( $request[ $after_url_field ] ?? null ) ? trim( $request[ $after_url_field ] ) : '';

		/** @var FormSettingsRepository $repository */
		$repository = Plugin::instance()->container()->get( 'form.settings_repository' );
		$repository->save_from_request( $post_id, $request );
		FormFeatures::save_from_request( $post_id, $request[ FormFeatures::REQUEST_KEY ] ?? array() );
		// QC-022 — configurazione strutturata dai pannelli degli addon (stessi nonce e capability).
		AddonConfig::save_from_request( $post_id, $request[ AddonConfig::REQUEST_KEY ] ?? array() );

		$saved_after_url = $repository->get( $post_id, 'after_url' );

		if ( '' !== $raw_after_url && '' === $saved_after_url ) {
			add_filter(
				'redirect_post_location',
				static function ( string $location ): string {
					return Notices::add_to_redirect( $location, 'invalid_redirect_url' );
				}
			);
		}
	}
}
