<?php
/**
 * Categorie dei form (traccia FC).
 *
 * @package LogicooForm
 */

namespace LogicooForm\PostType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Support\Capabilities;

/**
 * Tassonomia privata `logicoo_form_category` sul tipo dei form (docs/ARCHITECTURE.md §54.1-54.2, §54.4).
 *
 * Registrata sempre, così con l'opzione spenta categorie e assegnazioni restano (FC-010); interfaccia, colonna e
 * filtro dell'elenco dei form compaiono solo con `logicoo_form_enable_form_categories` acceso (FC-001). La pagina
 * di gestione è la schermata standard dei termini di WordPress, senza descrizione né slug (D3).
 */
final class FormCategoryTaxonomy {

	/**
	 * Nome della tassonomia.
	 */
	public const TAXONOMY = 'logicoo_form_category';

	/**
	 * Impostazione che accende la funzione (scheda "General", spenta di default).
	 */
	public const SETTING = 'logicoo_form_enable_form_categories';

	/**
	 * Parametro dell'elenco dei form: `''`/`all`, id di un termine, oppure `none`.
	 */
	public const FILTER_ARG = 'logicoo_form_category';

	/**
	 * Valore del filtro per i form senza categoria.
	 */
	public const NONE = 'none';

	/**
	 * Colonna "Category" dell'elenco dei form.
	 */
	private const COLUMN = 'logicoo_form_category';

	/**
	 * Aggancia gli hook.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_taxonomy' ) );
		add_filter( 'manage_' . FormPostType::POST_TYPE . '_posts_columns', array( self::class, 'add_column' ), 20 );
		add_action( 'manage_' . FormPostType::POST_TYPE . '_posts_custom_column', array( self::class, 'render_column' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( self::class, 'render_list_filter' ), 10, 1 );
		add_action( 'pre_get_posts', array( self::class, 'apply_list_filter' ) );
		add_filter( 'manage_edit-' . self::TAXONOMY . '_columns', array( self::class, 'term_columns' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'term_screen_styles' ) );
	}

	/**
	 * Funzione accesa nelle Impostazioni.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return '1' === ( new SettingsRepository() )->get( self::SETTING );
	}

	/**
	 * Registra la tassonomia (anche dalla disinstallazione, se non c'è ancora).
	 *
	 * @return void
	 */
	public static function register_taxonomy(): void {
		$enabled    = self::enabled();
		$capability = Capabilities::required();

		register_taxonomy(
			self::TAXONOMY,
			FormPostType::POST_TYPE,
			array(
				'labels'             => array(
					'name'                       => __( 'Categories', 'logicoo-form' ),
					'singular_name'              => __( 'Category', 'logicoo-form' ),
					'menu_name'                  => __( 'Categories', 'logicoo-form' ),
					'all_items'                  => __( 'All categories', 'logicoo-form' ),
					'edit_item'                  => __( 'Edit category', 'logicoo-form' ),
					'update_item'                => __( 'Update category', 'logicoo-form' ),
					'add_new_item'               => __( 'Add new category', 'logicoo-form' ),
					'new_item_name'              => __( 'New category name', 'logicoo-form' ),
					'search_items'               => __( 'Search categories', 'logicoo-form' ),
					'not_found'                  => __( 'No categories found.', 'logicoo-form' ),
					'no_terms'                   => __( 'No categories', 'logicoo-form' ),
					'back_to_items'              => __( '&larr; Go to Categories', 'logicoo-form' ),
					'item_link'                  => __( 'Category link', 'logicoo-form' ),
					'popular_items'              => null,
					'separate_items_with_commas' => null,
					'add_or_remove_items'        => null,
					'choose_from_most_used'      => null,
				),
				'public'             => false,
				'publicly_queryable' => false,
				'hierarchical'       => false,
				'show_ui'            => $enabled,
				'show_in_menu'       => $enabled,
				'show_in_nav_menus'  => false,
				'show_in_rest'       => false,
				'show_tagcloud'      => false,
				'show_in_quick_edit' => false,
				'show_admin_column'  => false,
				'meta_box_cb'        => false,
				'rewrite'            => false,
				'query_var'          => false,
				'capabilities'       => array(
					'manage_terms' => $capability,
					'edit_terms'   => $capability,
					'delete_terms' => $capability,
					'assign_terms' => $capability,
				),
			)
		);
	}

	/**
	 * URL della pagina di gestione.
	 *
	 * @return string
	 */
	public static function manage_url(): string {
		return admin_url( 'edit-tags.php?taxonomy=' . self::TAXONOMY . '&post_type=' . FormPostType::POST_TYPE );
	}

	/**
	 * Categorie in ordine alfabetico, `term_id => nome`.
	 *
	 * @return array<int, string>
	 */
	public static function options(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);

		$options = array();

		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof \WP_Term ) {
				$options[ (int) $term->term_id ] = wp_specialchars_decode( $term->name, ENT_QUOTES );
			}
		}

		return $options;
	}

	/**
	 * Categoria di un form (`null` se nessuna).
	 *
	 * @param int $form_id Id del form.
	 * @return \WP_Term|null
	 */
	public static function of_form( int $form_id ): ?\WP_Term {
		$terms = get_the_terms( $form_id, self::TAXONOMY );

		return is_array( $terms ) && isset( $terms[0] ) && $terms[0] instanceof \WP_Term ? $terms[0] : null;
	}

	/**
	 * Assegna una categoria esistente al form, oppure nessuna con `0`.
	 *
	 * @param int $form_id Id del form.
	 * @param int $term_id Id della categoria, `0` = nessuna.
	 * @return bool Falso se la categoria non esiste.
	 */
	public static function assign( int $form_id, int $term_id ): bool {
		if ( 0 === $term_id ) {
			return ! is_wp_error( wp_set_object_terms( $form_id, array(), self::TAXONOMY ) );
		}

		$term = get_term( $term_id, self::TAXONOMY );

		if ( ! $term instanceof \WP_Term ) {
			return false;
		}

		return ! is_wp_error( wp_set_object_terms( $form_id, array( (int) $term->term_id ), self::TAXONOMY ) );
	}

	/**
	 * Categoria con questo nome, senza distinzione di maiuscole.
	 *
	 * @param string $name Nome.
	 * @return int Id del termine, `0` se non c'è.
	 */
	public static function find_by_name( string $name ): int {
		$wanted = mb_strtolower( trim( $name ) );

		foreach ( self::options() as $term_id => $term_name ) {
			if ( mb_strtolower( $term_name ) === $wanted ) {
				return $term_id;
			}
		}

		return 0;
	}

	/**
	 * Crea una categoria (FC-003).
	 *
	 * @param string $name Nome già sanificato.
	 * @return int|\WP_Error Id del termine nuovo.
	 */
	public static function create( string $name ) {
		$name = trim( $name );

		if ( '' === $name ) {
			return new \WP_Error( 'empty', __( 'Enter a category name.', 'logicoo-form' ) );
		}

		if ( mb_strlen( $name ) > 200 ) {
			return new \WP_Error( 'too_long', __( 'The category name is too long (200 characters at most).', 'logicoo-form' ) );
		}

		if ( 0 !== self::find_by_name( $name ) ) {
			return new \WP_Error( 'exists', __( 'A category with this name already exists.', 'logicoo-form' ) );
		}

		$result = wp_insert_term( $name, self::TAXONOMY );

		if ( is_wp_error( $result ) ) {
			return new \WP_Error( 'insert', __( 'The category could not be created.', 'logicoo-form' ) );
		}

		return (int) $result['term_id'];
	}

	/**
	 * Id dei form di una categoria, o senza categoria (`none`), negli stessi stati dell'elenco dei form delle
	 * Risposte (FC-006, docs/ARCHITECTURE.md §54.3).
	 *
	 * @param int|string $category Id del termine oppure `none`.
	 * @return int[]
	 */
	public static function form_ids( $category ): array {
		if ( self::NONE === $category ) {
			$tax_query = array(
				array(
					'taxonomy' => self::TAXONOMY,
					'operator' => 'NOT EXISTS',
				),
			);
		} elseif ( is_int( $category ) && $category > 0 ) {
			$tax_query = array(
				array(
					'taxonomy' => self::TAXONOMY,
					'field'    => 'term_id',
					'terms'    => array( $category ),
				),
			);
		} else {
			return array();
		}

		$ids = get_posts(
			array(
				'post_type'      => FormPostType::POST_TYPE,
				'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'tax_query'      => $tax_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- elenco dei form di una categoria, poche righe.
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Categoria di ogni form, per la tendina dei form delle Risposte: `form_id => term_id` (0 = nessuna).
	 *
	 * @param int[] $form_ids Id dei form.
	 * @return array<int, int>
	 */
	public static function of_forms( array $form_ids ): array {
		$map = array_fill_keys( array_map( 'intval', $form_ids ), 0 );

		if ( array() === $map ) {
			return $map;
		}

		$terms = wp_get_object_terms( array_keys( $map ), self::TAXONOMY, array( 'fields' => 'all_with_object_id' ) );

		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof \WP_Term && isset( $term->object_id ) ) {
				$map[ (int) $term->object_id ] = (int) $term->term_id;
			}
		}

		return $map;
	}

	/**
	 * Nome della categoria per l'esportazione del form (FC-009), `''` se nessuna.
	 *
	 * @param int $form_id Id del form.
	 * @return string
	 */
	public static function export_name( int $form_id ): string {
		$term = self::of_form( $form_id );

		return null !== $term ? wp_specialchars_decode( $term->name, ENT_QUOTES ) : '';
	}

	/**
	 * Assegna all'importazione la categoria col nome del file, creandola se manca (FC-009), anche a opzione spenta.
	 *
	 * @param int   $form_id Id del form importato.
	 * @param mixed $raw     Valore `category` del file.
	 * @return void
	 */
	public static function import( int $form_id, $raw ): void {
		if ( ! is_string( $raw ) ) {
			return;
		}

		$name = sanitize_text_field( $raw );

		if ( '' === trim( $name ) ) {
			return;
		}

		$term_id = self::find_by_name( $name );

		if ( 0 === $term_id ) {
			$created = self::create( $name );
			$term_id = is_int( $created ) ? $created : 0;
		}

		if ( $term_id > 0 ) {
			self::assign( $form_id, $term_id );
		}
	}

	/**
	 * Colonna "Category" dopo "Shortcode" (FC-005).
	 *
	 * @param array<string, string> $columns Colonne.
	 * @return array<string, string>
	 */
	public static function add_column( array $columns ): array {
		if ( ! self::enabled() ) {
			return $columns;
		}

		$result = array();
		$added  = false;

		foreach ( $columns as $key => $label ) {
			$result[ $key ] = $label;

			if ( 'logicoo_form_shortcode' === $key ) {
				$result[ self::COLUMN ] = __( 'Category', 'logicoo-form' );
				$added                  = true;
			}
		}

		if ( ! $added ) {
			$result[ self::COLUMN ] = __( 'Category', 'logicoo-form' );
		}

		return $result;
	}

	/**
	 * Cella della colonna: link al filtro, oppure un trattino.
	 *
	 * @param string $column  Colonna.
	 * @param int    $post_id Id del form.
	 * @return void
	 */
	public static function render_column( string $column, int $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}

		$term = self::of_form( $post_id );

		if ( null === $term ) {
			echo '<span aria-hidden="true">&mdash;</span><span class="screen-reader-text">' . esc_html__( 'No category', 'logicoo-form' ) . '</span>';
			return;
		}

		printf(
			'<a href="%s">%s</a>',
			esc_url(
				add_query_arg(
					array(
						'post_type'      => FormPostType::POST_TYPE,
						self::FILTER_ARG => (int) $term->term_id,
					),
					admin_url( 'edit.php' )
				)
			),
			esc_html( wp_specialchars_decode( $term->name, ENT_QUOTES ) )
		);
	}

	/**
	 * Filtro scelto nella richiesta: `0` = tutte, id, oppure `none`.
	 *
	 * @return int|string
	 */
	public static function requested_filter() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- filtro di sola lettura, nessuna scrittura.
		$raw = isset( $_GET[ self::FILTER_ARG ] ) && is_string( $_GET[ self::FILTER_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::FILTER_ARG ] ) ) : '';

		if ( self::NONE === $raw ) {
			return self::NONE;
		}

		// Link del numero di form nella pagina di gestione (`taxonomy` + `term` = slug): stessa scelta nella tendina.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- filtro di sola lettura, nessuna scrittura.
		if ( '' === $raw && isset( $_GET['taxonomy'], $_GET['term'] ) && self::TAXONOMY === $_GET['taxonomy'] && is_string( $_GET['term'] ) ) {
			$term = get_term_by( 'slug', sanitize_title( wp_unslash( $_GET['term'] ) ), self::TAXONOMY );
			// phpcs:enable WordPress.Security.NonceVerification.Recommended

			return $term instanceof \WP_Term ? (int) $term->term_id : 0;
		}

		return absint( $raw );
	}

	/**
	 * Tendina per categoria sopra l'elenco dei form (FC-005).
	 *
	 * @param string $post_type Tipo dell'elenco.
	 * @return void
	 */
	public static function render_list_filter( string $post_type ): void {
		if ( FormPostType::POST_TYPE !== $post_type || ! self::enabled() ) {
			return;
		}

		$current = self::requested_filter();

		printf( '<label for="logicoo-form-category-filter" class="screen-reader-text">%s</label>', esc_html__( 'Filter by category', 'logicoo-form' ) );
		printf( '<select name="%1$s" id="logicoo-form-category-filter">', esc_attr( self::FILTER_ARG ) );
		printf( '<option value="">%s</option>', esc_html__( 'All categories', 'logicoo-form' ) );

		foreach ( self::options() as $term_id => $name ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $term_id, selected( $current, $term_id, false ), esc_html( $name ) );
		}

		printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( self::NONE ), selected( $current, self::NONE, false ), esc_html__( 'No category', 'logicoo-form' ) );
		echo '</select>';
	}

	/**
	 * Applica il filtro all'elenco dei form.
	 *
	 * @param \WP_Query $query Query.
	 * @return void
	 */
	public static function apply_list_filter( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || FormPostType::POST_TYPE !== $query->get( 'post_type' ) || ! self::enabled() ) {
			return;
		}

		$filter = self::requested_filter();

		if ( self::NONE === $filter ) {
			$query->set(
				'tax_query',
				array(
					array(
						'taxonomy' => self::TAXONOMY,
						'operator' => 'NOT EXISTS',
					),
				)
			);
		} elseif ( is_int( $filter ) && $filter > 0 ) {
			$query->set(
				'tax_query',
				array(
					array(
						'taxonomy' => self::TAXONOMY,
						'field'    => 'term_id',
						'terms'    => array( $filter ),
					),
				)
			);
		}
	}

	/**
	 * Colonne della pagina di gestione senza descrizione né slug (D3).
	 *
	 * @param array<string, string> $columns Colonne.
	 * @return array<string, string>
	 */
	public static function term_columns( array $columns ): array {
		unset( $columns['description'], $columns['slug'] );

		if ( isset( $columns['posts'] ) ) {
			$columns['posts'] = __( 'Forms', 'logicoo-form' );
		}

		return $columns;
	}

	/**
	 * Nasconde descrizione e slug nei moduli della pagina di gestione (D3), solo su quella schermata.
	 *
	 * @return void
	 */
	public static function term_screen_styles(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen instanceof \WP_Screen || self::TAXONOMY !== $screen->taxonomy ) {
			return;
		}

		wp_register_style( 'logicoo-form-categories', false, array(), LOGICOO_FORM_VERSION );
		wp_enqueue_style( 'logicoo-form-categories' );
		wp_add_inline_style(
			'logicoo-form-categories',
			'.term-description-wrap,.term-slug-wrap,.inline-edit-row label:has(input[name="slug"]){display:none}'
		);
	}
}
