<?php
/**
 * Custom Post Type che rappresenta l'entità "formulario".
 *
 * @package LogicooForm
 */

namespace LogicooForm\PostType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Support\Capabilities;

/**
 * Custom Post Type che rappresenta l'entità "formulario": entità non
 * pubblica, editabile solo dall'area di amministrazione, il cui "contenuto"
 * (struttura di pagine/campi) vive interamente in post meta (vedi
 * `Form\FormMetaSchema`), non in `post_content`.
 *
 * La restrizione di accesso è realizzata tramite il meccanismo nativo
 * `map_meta_cap` di WordPress: tutte le capability generate per questo post
 * type vengono ricondotte a un'unica capability (`Capabilities::required()`),
 * così un amministratore può gestire i formulari senza bisogno di
 * `add_cap()` espliciti, e il menu nativo di WordPress resta integro — una
 * mappa di capability personalizzata scritta a mano rischierebbe di
 * rompere il menu admin, il meccanismo `map_meta_cap` così come documentato
 * da WordPress evita questo rischio per costruzione.
 */
final class FormPostType {

	/**
	 * Slug del post type (19 caratteri, entro il limite di 20 di WordPress).
	 *
	 * @var string
	 */
	public const POST_TYPE = 'logicoo_form_form';

	/**
	 * Chiave della colonna "Shortcode" nella lista formulari.
	 *
	 * @var string
	 */
	private const SHORTCODE_COLUMN = 'logicoo_form_shortcode';

	/**
	 * Nome del tag shortcode con cui un formulario viene incorporato in una
	 * pagina/articolo (`docs/ARCHITECTURE.md` §8 punto 2), usato qui per la
	 * colonna "Shortcode" della lista e da `Frontend\ShortcodeRenderer`.
	 *
	 * @var string
	 */
	public const SHORTCODE_TAG = 'logicoo_form';

	/**
	 * Registra tutti gli hook di questa classe (CPT, mappa capability,
	 * colonna shortcode nella lista) — chiamato una sola volta da
	 * `Plugin::register_hooks()`.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_post_type' ) );
		add_filter( 'map_meta_cap', array( self::class, 'map_meta_cap' ), 10, 4 );

		add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( self::class, 'add_shortcode_column' ) );
		add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( self::class, 'render_shortcode_column' ), 10, 2 );
	}

	/**
	 * Registra il post type, agganciato a `init`.
	 *
	 * @return void
	 */
	public static function register_post_type(): void {
		register_post_type( self::POST_TYPE, self::args() );
	}

	/**
	 * Argomenti di registrazione del post type.
	 *
	 * @return array<string, mixed>
	 */
	private static function args(): array {
		return array(
			'labels'              => self::labels(),
			'public'              => false,
			'show_ui'             => true,
			'show_in_menu'        => true,
			'show_in_rest'        => false,
			'show_in_nav_menus'   => false,
			'exclude_from_search' => true,
			'menu_icon'           => 'dashicons-feedback',
			'supports'            => array( 'title' ),
			'hierarchical'        => false,
			'rewrite'             => false,
			'query_var'           => false,
			'has_archive'         => false,
			'capability_type'     => array( self::POST_TYPE, self::POST_TYPE . 's' ),
			'map_meta_cap'        => true,
		);
	}

	/**
	 * Etichette del post type, tutte traducibili (REQ-T-02).
	 *
	 * @return array<string, string>
	 */
	private static function labels(): array {
		return array(
			'name'               => __( 'Form', 'logicoo-form' ),
			'singular_name'      => __( 'Form', 'logicoo-form' ),
			'menu_name'          => __( 'Logicoo Form', 'logicoo-form' ),
			'add_new'            => __( 'Add New', 'logicoo-form' ),
			'add_new_item'       => __( 'Add New Form', 'logicoo-form' ),
			'edit_item'          => __( 'Edit Form', 'logicoo-form' ),
			'new_item'           => __( 'New Form', 'logicoo-form' ),
			'view_item'          => __( 'View Form', 'logicoo-form' ),
			'search_items'       => __( 'Search Forms', 'logicoo-form' ),
			'not_found'          => __( 'No forms found.', 'logicoo-form' ),
			'not_found_in_trash' => __( 'No forms found in Trash.', 'logicoo-form' ),
			'all_items'          => __( 'All forms', 'logicoo-form' ),
		);
	}

	/**
	 * Meta-capability generiche di WordPress che operano su un singolo post
	 * esistente (ID del post nel primo elemento di `$args`) — a differenza
	 * delle capability primitive (es. `edit_logicoo_form_forms`), qui la
	 * stringa `$cap` resta sempre generica (`edit_post`, mai
	 * `edit_logicoo_form_form`): il post type va risolto dal post stesso,
	 * non dal nome della capability.
	 *
	 * @var string[]
	 */
	private const META_CAPS = array( 'edit_post', 'delete_post', 'read_post' );

	/**
	 * Riconduce ogni capability generata da WordPress per questo post type
	 * all'unica capability dichiarata da `Capabilities::required()`, invece
	 * di enumerarle una per una.
	 *
	 * Due casi distinti:
	 * 1. Capability primitive specifiche del post type (es.
	 *    `edit_logicoo_form_forms`, `publish_logicoo_form_forms`,
	 *    generate e controllate direttamente da WordPress per liste/menu):
	 *    la stringa `$cap` stessa contiene lo slug del post type.
	 * 2. Meta-capability generiche (`edit_post`, `delete_post`, `read_post`)
	 *    controllate con un ID di post specifico (es. dal pulsante
	 *    "Pubblica"/"Aggiorna" in `wp-admin/post.php`): `$cap` resta
	 *    generico, il post type va risolto da `$args[0]` (l'ID del post).
	 *    Senza questo secondo caso, WordPress prova a risolvere le sue
	 *    capability custom basate su `capability_type`
	 *    (es. `edit_logicoo_form_form`), che nessun ruolo possiede mai —
	 *    bloccando la pubblicazione anche per un amministratore.
	 *
	 * @param string[] $caps    Capability primitive risolte finora.
	 * @param string   $cap     Capability meta richiesta.
	 * @param int      $user_id ID dell'utente.
	 * @param array    $args    Argomenti aggiuntivi (es. ID del post).
	 * @return string[]
	 */
	public static function map_meta_cap( array $caps, string $cap, int $user_id, array $args ): array {
		unset( $user_id );

		if ( false !== strpos( $cap, self::POST_TYPE ) ) {
			return array( Capabilities::required() );
		}

		if ( in_array( $cap, self::META_CAPS, true ) && ! empty( $args[0] ) ) {
			$post = get_post( (int) $args[0] );

			if ( $post && self::POST_TYPE === $post->post_type ) {
				return array( Capabilities::required() );
			}
		}

		return $caps;
	}

	/**
	 * Inserisce la colonna "Shortcode" subito dopo "Titolo" nella lista
	 * formulari.
	 *
	 * @param array<string, string> $columns Colonne esistenti.
	 * @return array<string, string>
	 */
	public static function add_shortcode_column( array $columns ): array {
		$with_shortcode = array();

		foreach ( $columns as $key => $label ) {
			$with_shortcode[ $key ] = $label;

			if ( 'title' === $key ) {
				$with_shortcode[ self::SHORTCODE_COLUMN ] = __( 'Shortcode', 'logicoo-form' );
			}
		}

		return $with_shortcode;
	}

	/**
	 * Stampa il contenuto della colonna "Shortcode": il codice pronto
	 * all'uso per incorporare quel formulario, selezionabile con un solo
	 * click (`user-select:all`).
	 *
	 * @param string $column  Chiave della colonna corrente.
	 * @param int    $post_id ID del formulario nella riga corrente.
	 * @return void
	 */
	public static function render_shortcode_column( string $column, int $post_id ): void {
		if ( self::SHORTCODE_COLUMN !== $column ) {
			return;
		}

		printf(
			'<code style="user-select:all;">%s</code>',
			esc_html( sprintf( '[%s id="%d"]', self::SHORTCODE_TAG, $post_id ) )
		);
	}
}
