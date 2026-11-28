<?php
defined( 'ABSPATH' ) || exit;

/**
 * Ce que le front reçoit en plus des contenus, et ce qui doit republier le
 * site sans être un contenu.
 *
 * Export : menus WordPress (avec leurs emplacements), pages d'options (ACF
 * PRO, Secure Custom Fields, JetEngine) et redirections des anciennes adresses
 * (slug ou parent changé, chemin modifié).
 *
 * Publication : un terme renommé, un média utilisé dont on change le texte
 * alternatif ou la légende, le nom, la description ou l'icône du site, un
 * menu, une page d'options. Rien de tout ça n'est un contenu publié : sans ces
 * crochets, un site statique gardait l'ancienne version.
 */
class Leiho_Site_Data {

	/** Méta : anciens chemins d'un contenu, pour les redirections. */
	const META_OLD_PATHS = '_leiho_old_paths';

	/** Anciens chemins gardés par contenu. */
	const MAX_OLD_PATHS = 20;

	/** Réglages de WordPress servis au front (export.site). */
	const SITE_OPTIONS = array( 'blogname', 'blogdescription', 'site_icon', 'WPLANG', 'page_on_front', 'show_on_front' );

	/** @var array<int,bool> Médias déjà vérifiés dans la requête. */
	private static $media_checked = array();

	/** @var array<int,string> Chemins avant l'enregistrement, par contenu. */
	private static $paths_before = array();

	/**
	 * @return void
	 */
	public static function init() {
		// Termes : renommer une catégorie change le nom affiché sur chaque contenu.
		add_action( 'edited_term', array( __CLASS__, 'term_changed' ), 10, 3 );
		add_action( 'delete_term', array( __CLASS__, 'term_deleted' ), 10, 5 );

		// Médias : texte alternatif, légende, titre d'une image utilisée.
		add_action( 'edit_attachment', array( __CLASS__, 'media_changed' ) );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'media_meta_changed' ), 10, 3 );
		}

		// Réglages du site servis au front.
		foreach ( self::SITE_OPTIONS as $option ) {
			add_action( 'update_option_' . $option, array( __CLASS__, 'changed' ) );
		}

		// Menus et leurs emplacements.
		add_action( 'wp_update_nav_menu', array( __CLASS__, 'changed' ) );
		add_action( 'wp_delete_nav_menu', array( __CLASS__, 'changed' ) );
		add_action( 'updated_option', array( __CLASS__, 'option_changed' ) );

		// Pages d'options : ACF PRO et SCF (post_id « options » ou propre à la page), JetEngine.
		add_action( 'acf/save_post', array( __CLASS__, 'acf_saved' ), 20 );
		add_action( 'jet-engine/options-pages/updated', array( __CLASS__, 'changed' ) );

		// Anciennes adresses : retenues pour les redirections.
		add_action( 'pre_post_update', array( __CLASS__, 'remember_path' ) );
		add_action( 'post_updated', array( __CLASS__, 'path_changed' ), 10, 3 );
		add_filter( 'update_post_metadata', array( __CLASS__, 'path_override_changing' ), 10, 4 );
	}

	/* ---------------------------------------------------------------------
	 * Publication
	 * ------------------------------------------------------------------- */

	/**
	 * Le contenu servi au front a changé sans qu'un contenu publié change.
	 *
	 * @return void
	 */
	public static function changed() {
		Leiho_Content::invalidate();
		Leiho_Deploy_Manager::queue_auto();
	}

	/**
	 * @param int    $term_id  Terme.
	 * @param int    $tt_id    Terme dans la taxonomie.
	 * @param string $taxonomy Taxonomie.
	 * @return void
	 */
	public static function term_changed( $term_id, $tt_id = 0, $taxonomy = '' ) {
		$term = get_term( (int) $term_id, (string) $taxonomy );
		if ( $term && ! is_wp_error( $term ) && $term->count > 0 && self::served_taxonomy( $term->taxonomy ) ) {
			self::changed();
		}
	}

	/**
	 * @param int     $term_id      Terme.
	 * @param int     $tt_id        Terme dans la taxonomie.
	 * @param string  $taxonomy     Taxonomie.
	 * @param WP_Term $deleted_term Terme supprimé.
	 * @param array   $object_ids   Contenus qui l'avaient.
	 * @return void
	 */
	public static function term_deleted( $term_id, $tt_id, $taxonomy, $deleted_term = null, $object_ids = array() ) {
		if ( ! empty( $object_ids ) && self::served_taxonomy( $taxonomy ) ) {
			self::changed();
		}
	}

	/**
	 * Taxonomie publique d'un type servi au front.
	 *
	 * @param string $taxonomy Taxonomie.
	 * @return bool
	 */
	public static function served_taxonomy( $taxonomy ) {
		$object = get_taxonomy( $taxonomy );
		if ( ! $object || ! $object->public ) {
			return false;
		}
		return (bool) array_intersect( (array) $object->object_type, Leiho_Content::post_types() );
	}

	/**
	 * @param int $post_id Média.
	 * @return void
	 */
	public static function media_changed( $post_id ) {
		$post_id = (int) $post_id;
		if ( isset( self::$media_checked[ $post_id ] ) ) {
			return;
		}
		self::$media_checked[ $post_id ] = true;
		if ( self::media_in_use( $post_id ) ) {
			self::changed();
		}
	}

	/**
	 * Texte alternatif : une méta, pas une modification du média.
	 *
	 * @param int    $meta_id  Méta.
	 * @param int    $post_id  Média.
	 * @param string $meta_key Clé.
	 * @return void
	 */
	public static function media_meta_changed( $meta_id, $post_id, $meta_key ) {
		if ( '_wp_attachment_image_alt' === $meta_key ) {
			self::media_changed( $post_id );
		}
	}

	/**
	 * Un contenu publié utilise-t-il ce média ? Image à la une, champ image,
	 * fichier ou galerie (ACF, SCF, JetEngine, Leiho Collections), image dans
	 * le contenu, ou média rattaché à un contenu publié.
	 *
	 * @param int $id Média.
	 * @return bool
	 */
	public static function media_in_use( $id ) {
		global $wpdb;
		$id   = (int) $id;
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return false;
		}
		$types = Leiho_Content::post_types();
		if ( ! $types ) {
			return false;
		}
		if ( $post->post_parent ) {
			$parent = get_post( $post->post_parent );
			if ( $parent && 'publish' === $parent->post_status && in_array( $parent->post_type, $types, true ) ) {
				return true;
			}
		}

		$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// Champ qui vaut l'id (image à la une, image, fichier), ou liste qui le
		// contient (galerie ACF sérialisée, liste JetEngine « 1,2,3 »).
		$meta = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in : autant de %s que de types.
				"SELECT 1 FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_status = 'publish' AND p.post_type IN ($in) AND ( m.meta_value = %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s ) LIMIT 1",
				array_merge(
					$types,
					array(
						(string) $id,
						'%"' . $id . '"%',
						$id . ',%',
						'%,' . $id,
						'%,' . $id . ',%',
					)
				)
			)
		);
		if ( $meta ) {
			return true;
		}

		// Image insérée dans le contenu (classe wp-image-ID des blocs et de l'éditeur classique).
		$content = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in : autant de %s que de types.
				"SELECT 1 FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in) AND ( post_content LIKE %s OR post_content LIKE %s ) LIMIT 1",
				array_merge( $types, array( '%wp-image-' . $id . '"%', '%"id":' . $id . '%' ) )
			)
		);
		if ( $content ) {
			return true;
		}

		return self::in_collections( $id );
	}

	/**
	 * Média dans une table de Leiho Collections (colonne image ou fichier,
	 * ou JSON d'une galerie, d'une liste, de blocs).
	 *
	 * @param int $id Média.
	 * @return bool
	 */
	private static function in_collections( $id ) {
		global $wpdb;
		if ( ! class_exists( 'Leiho_Collections_Store' ) ) {
			return false;
		}
		foreach ( (array) Leiho_Collections_Store::state()['collections'] as $collection_id => $state ) {
			$equal = array();
			$json  = array();
			foreach ( isset( $state['columns'] ) ? (array) $state['columns'] : array() as $col ) {
				$type   = isset( $col['field']['type'] ) ? $col['field']['type'] : '';
				$column = isset( $col['column'] ) ? (string) $col['column'] : '';
				if ( '' === $column ) {
					continue;
				}
				if ( in_array( $type, array( 'image', 'file' ), true ) ) {
					$equal[] = $column;
				} elseif ( in_array( $type, array( 'gallery', 'list', 'blocks', 'group' ), true ) ) {
					$json[] = $column;
				}
			}
			if ( ! $equal && ! $json ) {
				continue;
			}
			$where = array();
			$args  = array();
			foreach ( $equal as $column ) {
				$where[] = Leiho_Collections_Store::ident( $column ) . ' = %d';
				$args[]  = $id;
			}
			foreach ( $json as $column ) {
				foreach ( array( '%[' . $id . ']%', '%[' . $id . ',%', '%,' . $id . ',%', '%,' . $id . ']%', '%:' . $id . ',%', '%:' . $id . '}%' ) as $like ) {
					$where[] = Leiho_Collections_Store::ident( $column ) . ' LIKE %s';
					$args[]  = $like;
				}
			}
			$table = Leiho_Collections_Store::ident( Leiho_Collections_Store::table( $collection_id ) );
			$sql   = "SELECT 1 FROM {$table} t INNER JOIN {$wpdb->posts} p ON p.ID = t.post_id WHERE p.post_status = 'publish' AND ( " . implode( ' OR ', $where ) . ' ) LIMIT 1';
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Colonnes de Leiho, valeurs préparées.
			if ( $wpdb->get_var( $wpdb->prepare( $sql, $args ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Emplacements des menus : rangés dans theme_mods_{thème}.
	 *
	 * @param string $option Option.
	 * @return void
	 */
	public static function option_changed( $option ) {
		if ( 'theme_mods_' . get_option( 'stylesheet' ) === $option ) {
			self::changed();
		}
	}

	/**
	 * ACF : enregistrement d'une page d'options (post_id non numérique).
	 *
	 * @param int|string $post_id Identifiant ACF.
	 * @return void
	 */
	public static function acf_saved( $post_id ) {
		if ( ! is_numeric( $post_id ) && in_array( (string) $post_id, self::acf_options_ids(), true ) ) {
			self::changed();
		}
	}

	/**
	 * @return string[] post_id des pages d'options ACF.
	 */
	private static function acf_options_ids() {
		$ids = array();
		foreach ( self::acf_options_pages() as $page ) {
			$ids[] = isset( $page['post_id'] ) && '' !== (string) $page['post_id'] ? (string) $page['post_id'] : 'options';
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * @return array[] Pages d'options ACF PRO / SCF (vide sans elles).
	 */
	public static function acf_options_pages() {
		if ( ! function_exists( 'acf_get_options_pages' ) ) {
			return array();
		}
		$pages = acf_get_options_pages();
		return is_array( $pages ) ? $pages : array();
	}

	/* ---------------------------------------------------------------------
	 * Anciennes adresses
	 * ------------------------------------------------------------------- */

	/**
	 * Chemin avant l'enregistrement (le contenu publié peut changer de slug
	 * ou de parent).
	 *
	 * @param int $post_id Contenu.
	 * @return void
	 */
	public static function remember_path( $post_id ) {
		$post = get_post( (int) $post_id );
		if ( $post && 'publish' === $post->post_status && in_array( $post->post_type, Leiho_Content::post_types(), true ) ) {
			self::$paths_before[ (int) $post_id ] = self::path( $post );
		}
	}

	/**
	 * @param int     $post_id Contenu.
	 * @param WP_Post $after   Après.
	 * @param WP_Post $before  Avant.
	 * @return void
	 */
	public static function path_changed( $post_id, $after, $before ) {
		$post_id = (int) $post_id;
		if ( ! isset( self::$paths_before[ $post_id ] ) ) {
			return;
		}
		$old = self::$paths_before[ $post_id ];
		unset( self::$paths_before[ $post_id ] );
		if ( 'publish' === $after->post_status ) {
			self::add_old_path( $post_id, $old, self::path( $after ) );
		}
	}

	/**
	 * Chemin choisi à la main (Leiho_Url_Mapper::META_PATH) : l'ancien est
	 * retenu avant d'être remplacé.
	 *
	 * @param null|bool $check    Court-circuit (laissé tel quel).
	 * @param int       $post_id  Contenu.
	 * @param string    $meta_key Clé.
	 * @param mixed     $value    Nouvelle valeur.
	 * @return null|bool
	 */
	public static function path_override_changing( $check, $post_id, $meta_key, $value ) {
		if ( Leiho_Url_Mapper::META_PATH !== $meta_key ) {
			return $check;
		}
		$post = get_post( (int) $post_id );
		if ( $post && 'publish' === $post->post_status && in_array( $post->post_type, Leiho_Content::post_types(), true ) ) {
			$old = self::path( $post );
			add_action(
				'updated_post_meta',
				static function ( $meta_id, $object_id, $key ) use ( $post_id, $old ) {
					if ( (int) $object_id === (int) $post_id && Leiho_Url_Mapper::META_PATH === $key ) {
						Leiho_Site_Data::add_old_path( (int) $post_id, $old, Leiho_Site_Data::path( get_post( (int) $post_id ) ) );
					}
				},
				10,
				3
			);
		}
		return $check;
	}

	/**
	 * @param WP_Post $post Contenu.
	 * @return string
	 */
	public static function path( $post ) {
		static $mapper = null;
		if ( null === $mapper ) {
			$mapper = new Leiho_Url_Mapper();
		}
		return $mapper->default_path( $post );
	}

	/**
	 * Retient un ancien chemin (le plus récent en tête, sans doublon ni le
	 * chemin actuel).
	 *
	 * @param int    $post_id Contenu.
	 * @param string $old     Ancien chemin.
	 * @param string $current Chemin actuel.
	 * @return void
	 */
	public static function add_old_path( $post_id, $old, $current ) {
		$old = (string) $old;
		if ( '' === $old || '/' === $old || $old === $current ) {
			return;
		}
		$list   = get_post_meta( $post_id, self::META_OLD_PATHS, true );
		$list   = is_array( $list ) ? $list : array();
		$list   = array_values( array_diff( $list, array( $old, $current ) ) );
		array_unshift( $list, $old );
		update_post_meta( $post_id, self::META_OLD_PATHS, array_slice( $list, 0, self::MAX_OLD_PATHS ) );
	}

	/* ---------------------------------------------------------------------
	 * Export
	 * ------------------------------------------------------------------- */

	/**
	 * Redirections : ancien chemin → chemin actuel, pour chaque contenu servi.
	 * Les anciens slugs que WordPress retient (_wp_old_slug) en font partie.
	 * Un ancien chemin repris par un autre contenu n'est pas redirigé.
	 *
	 * @param array $items Contenus de l'export (path, id).
	 * @return array<int,array{from:string,to:string,status:int}>
	 */
	public static function redirects( $items ) {
		$taken = array();
		$ids   = array();
		foreach ( $items as $item ) {
			$taken[ $item['path'] ] = true;
			$ids[ (int) $item['id'] ] = $item['path'];
		}
		$out  = array();
		$seen = array();
		foreach ( $ids as $id => $to ) {
			$from = get_post_meta( $id, self::META_OLD_PATHS, true );
			$from = is_array( $from ) ? $from : array();
			$post = get_post( $id );
			foreach ( (array) get_post_meta( $id, '_wp_old_slug' ) as $slug ) {
				if ( $post && '' !== (string) $slug ) {
					$old            = clone $post;
					$old->post_name = (string) $slug;
					$from[]         = self::path( $old );
				}
			}
			foreach ( $from as $path ) {
				$path = (string) $path;
				if ( '' === $path || isset( $taken[ $path ] ) || isset( $seen[ $path ] ) || $path === $to ) {
					continue;
				}
				$seen[ $path ] = true;
				$out[]         = array(
					'from'   => $path,
					'to'     => $to,
					'status' => 301,
				);
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( $a['from'], $b['from'] );
			}
		);
		return $out;
	}

	/**
	 * Menus WordPress, avec leurs emplacements et leurs liens.
	 *
	 * @return array<int,array>
	 */
	public static function menus() {
		if ( ! function_exists( 'wp_get_nav_menus' ) ) {
			return array();
		}
		$locations = array();
		foreach ( (array) get_nav_menu_locations() as $location => $menu_id ) {
			$locations[ (int) $menu_id ][] = (string) $location;
		}
		$out = array();
		foreach ( (array) wp_get_nav_menus() as $menu ) {
			$items = array();
			foreach ( (array) wp_get_nav_menu_items( $menu->term_id, array( 'update_post_term_cache' => false ) ) as $item ) {
				$link = self::menu_item( $item );
				if ( null !== $link ) {
					$items[] = $link;
				}
			}
			$out[] = array(
				'id'        => (int) $menu->term_id,
				'slug'      => (string) $menu->slug,
				'name'      => html_entity_decode( (string) $menu->name, ENT_QUOTES, 'UTF-8' ),
				'locations' => isset( $locations[ (int) $menu->term_id ] ) ? $locations[ (int) $menu->term_id ] : array(),
				'items'     => $items,
			);
		}
		return $out;
	}

	/**
	 * Un lien de menu. Vers un contenu : son chemin sur le front (null si le
	 * contenu n'est plus publié, le lien est alors retiré).
	 *
	 * @param WP_Post $item Élément de menu (préparé par wp_setup_nav_menu_item).
	 * @return array|null
	 */
	public static function menu_item( $item ) {
		$path = null;
		$type = (string) $item->type;
		if ( 'post_type' === $type ) {
			$ref = Leiho_Content::ref( (int) $item->object_id );
			if ( null === $ref ) {
				return null;
			}
			$path = $ref['path'];
		}
		$title = (string) $item->title;
		if ( '' === $title && 'post_type' === $type ) {
			$title = (string) get_the_title( (int) $item->object_id );
		}
		return array(
			'id'          => (int) $item->ID,
			'parent'      => (int) $item->menu_item_parent,
			'title'       => html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES, 'UTF-8' ),
			'url'         => (string) $item->url,
			'path'        => $path,
			'type'        => $type,
			'object'      => (string) $item->object,
			'object_id'   => (int) $item->object_id,
			'target'      => (string) $item->target,
			'rel'         => (string) $item->xfn,
			'classes'     => array_values( array_filter( array_map( 'strval', (array) $item->classes ) ) ),
			'description' => (string) $item->description,
		);
	}

	/**
	 * Pages d'options, indexées par identifiant : { title, source, fields }.
	 *
	 * @param Leiho_Plugin $plugin Plugin (adapters).
	 * @return array<string,array>
	 */
	public static function options( $plugin ) {
		$out = array();
		foreach ( $plugin->adapters() as $adapter ) {
			if ( method_exists( $adapter, 'get_options' ) ) {
				foreach ( (array) $adapter->get_options() as $slug => $page ) {
					if ( ! isset( $out[ $slug ] ) ) {
						$out[ $slug ] = $page;
					}
				}
			}
		}
		ksort( $out );
		/**
		 * Pages d'options servies au front (l'export peut être public).
		 * Un champ « mot de passe » n'est jamais servi ; pour retirer une page
		 * entière : unset( $pages['reglages-prives'] ).
		 *
		 * @param array<string,array> $pages Pages par slug.
		 */
		return (array) apply_filters( 'leiho_export_options', $out );
	}
}
