<?php
/**
 * Données du site hors contenus (menus, redirections) et ce qui republie le
 * site sans être un contenu, sans WordPress : php plugin/tests/test-site-data.php
 */
define( 'ABSPATH', '/tmp/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['posts']      = array();
$GLOBALS['meta']       = array();
$GLOBALS['multi']      = array();
$GLOBALS['terms']      = array();
$GLOBALS['taxonomies'] = array();
$GLOBALS['changed']    = 0;
$GLOBALS['actions']    = array();
$GLOBALS['options']    = array();
$GLOBALS['crons']      = array();
$GLOBALS['missed']     = 0;
$GLOBALS['doing_cron'] = false;

function add_action( $hook, $cb, $p = 10, $n = 1 ) { $GLOBALS['actions'][ $hook ][] = $cb; }
function add_filter( ...$a ) {}
function get_post( $id ) { return isset( $GLOBALS['posts'][ (int) $id ] ) ? $GLOBALS['posts'][ (int) $id ] : null; }
function get_post_meta( $id, $k, $single = false ) {
	if ( ! $single ) {
		return isset( $GLOBALS['multi'][ $id ][ $k ] ) ? $GLOBALS['multi'][ $id ][ $k ] : array();
	}
	return isset( $GLOBALS['meta'][ $id ][ $k ] ) ? $GLOBALS['meta'][ $id ][ $k ] : '';
}
function update_post_meta( $id, $k, $v ) { $GLOBALS['meta'][ $id ][ $k ] = $v; return true; }
function get_term( $id, $tax = '' ) { return isset( $GLOBALS['terms'][ $id ] ) ? $GLOBALS['terms'][ $id ] : null; }
function is_wp_error( $x ) { return false; }
function get_taxonomy( $t ) { return isset( $GLOBALS['taxonomies'][ $t ] ) ? $GLOBALS['taxonomies'][ $t ] : false; }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['options'] ) ? $GLOBALS['options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['options'][ $k ] = $v; return true; }
function wp_doing_cron() { return $GLOBALS['doing_cron']; }
function _get_cron_array() { return $GLOBALS['crons']; }
function human_time_diff( $t ) { return round( ( time() - $t ) / 3600 ) . ' hours'; }
function _n( $s, $p, $n, $d ) { return 1 === $n ? $s : $p; }
function __( $s, $d = '' ) { return $s; }
function get_the_title( $id ) { return 'Titre ' . $id; }
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function site_url( $p = '' ) { return 'https://cms.example.com/' . $p; }
function untrailingslashit( $s ) { return rtrim( $s, '/' ); }

class Fake_Wpdb {
	public $posts = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	public function prepare( $sql, ...$args ) { return $sql; }
	public function get_var( $sql ) { return $GLOBALS['missed']; }
}
$GLOBALS['wpdb'] = new Fake_Wpdb();

class Leiho_Content {
	public static function post_types() { return array( 'page', 'service' ); }
	public static function invalidate() {}
	public static function ref( $id ) {
		$post = get_post( $id );
		return $post && 'publish' === $post->post_status ? array( 'id' => $id, 'path' => '/' . $post->post_name ) : null;
	}
}
class Leiho_Deploy_Manager { public static function queue_auto() { $GLOBALS['changed']++; } }
class Leiho_Url_Mapper {
	const META_PATH = '_leiho_path';
	public function default_path( $post ) {
		$prefix = 'service' === $post->post_type ? '/services/' : '/';
		return $prefix . $post->post_name;
	}
}

require __DIR__ . '/../includes/class-leiho-site-data.php';
require __DIR__ . '/../includes/class-leiho-cron-health.php';

$GLOBALS['failed'] = array();
function check( $label, $ok, $debug = null ) {
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . ( $ok || null === $debug ? '' : ' -> ' . var_export( $debug, true ) ) . "\n";
	if ( ! $ok ) {
		$GLOBALS['failed'][] = $label;
	}
}

$D = 'Leiho_Site_Data';

// Termes : seul un terme utilisé, d'une taxonomie publique d'un type servi, republie.
$GLOBALS['taxonomies'] = array(
	'category' => (object) array( 'public' => true, 'object_type' => array( 'post', 'service' ) ),
	'internal' => (object) array( 'public' => false, 'object_type' => array( 'service' ) ),
	'genre'    => (object) array( 'public' => true, 'object_type' => array( 'book' ) ),
);
$GLOBALS['terms'] = array(
	1 => (object) array( 'taxonomy' => 'category', 'count' => 3 ),
	2 => (object) array( 'taxonomy' => 'category', 'count' => 0 ),
	3 => (object) array( 'taxonomy' => 'internal', 'count' => 5 ),
	4 => (object) array( 'taxonomy' => 'genre', 'count' => 5 ),
);
$D::term_changed( 1, 0, 'category' );
check( 'catégorie utilisée renommée : republié', 1 === $GLOBALS['changed'] );
$D::term_changed( 2, 0, 'category' );
$D::term_changed( 3, 0, 'internal' );
$D::term_changed( 4, 0, 'genre' );
check( 'terme vide, taxonomie privée ou d’un type non servi : rien', 1 === $GLOBALS['changed'] );
$D::term_deleted( 1, 0, 'category', null, array( 5 ) );
$D::term_deleted( 2, 0, 'category', null, array() );
check( 'terme supprimé : republié s’il servait', 2 === $GLOBALS['changed'] );

// Médias : le texte alternatif d'une image rattachée à un contenu publié.
$GLOBALS['posts'][20] = (object) array( 'ID' => 20, 'post_type' => 'service', 'post_status' => 'publish', 'post_name' => 'audit', 'post_parent' => 0 );
$GLOBALS['posts'][30] = (object) array( 'ID' => 30, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => 20 );
$GLOBALS['posts'][31] = (object) array( 'ID' => 31, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => 0 );
$D::media_meta_changed( 1, 30, '_wp_attachment_image_alt' );
check( 'alt d’une image utilisée : republié', 3 === $GLOBALS['changed'] );
$D::media_meta_changed( 1, 30, '_wp_attachment_image_alt' );
check( 'une seule fois par requête', 3 === $GLOBALS['changed'] );
$D::media_meta_changed( 1, 31, '_wp_attached_file' );
check( 'autre méta d’un média : rien', 3 === $GLOBALS['changed'] );
$GLOBALS['missed'] = 0;
$D::media_changed( 31 );
check( 'média que rien n’utilise : rien', 3 === $GLOBALS['changed'] );

// Anciennes adresses : retenues, sans doublon ni chemin actuel.
$D::add_old_path( 20, '/services/ancien', '/services/audit' );
$D::add_old_path( 20, '/services/ancien', '/services/audit' );
$D::add_old_path( 20, '/services/audit', '/services/audit' );
$D::add_old_path( 20, '/', '/services/audit' );
check( 'ancien chemin gardé une fois, jamais l’actuel ni l’accueil', array( '/services/ancien' ) === get_post_meta( 20, $D::META_OLD_PATHS, true ) );

$D::remember_path( 20 );
$after            = clone $GLOBALS['posts'][20];
$after->post_name = 'audit-seo';
$D::path_changed( 20, $after, $GLOBALS['posts'][20] );
check( 'slug changé à l’enregistrement : ancien chemin retenu', '/services/audit' === get_post_meta( 20, $D::META_OLD_PATHS, true )[0] );

// Redirections : depuis les anciens chemins et les anciens slugs de WordPress.
$GLOBALS['posts'][20]->post_name = 'audit-seo';
$GLOBALS['multi'][20]['_wp_old_slug'] = array( 'audit-v1' );
$GLOBALS['posts'][21] = (object) array( 'ID' => 21, 'post_type' => 'service', 'post_status' => 'publish', 'post_name' => 'ancien', 'post_parent' => 0 );
$items     = array(
	array( 'id' => 20, 'path' => '/services/audit-seo' ),
	array( 'id' => 21, 'path' => '/services/ancien' ),
);
$redirects = $D::redirects( $items );
$froms     = array_column( $redirects, 'from' );
check( 'redirections : anciens chemins et anciens slugs', array( '/services/audit', '/services/audit-v1' ) === $froms, $redirects );
check( 'chemin repris par un autre contenu : pas redirigé', ! in_array( '/services/ancien', $froms, true ) );
check( 'vers le chemin actuel, en 301', '/services/audit-seo' === $redirects[0]['to'] && 301 === $redirects[0]['status'] );

// Liens de menu.
$GLOBALS['posts'][22] = (object) array( 'ID' => 22, 'post_type' => 'page', 'post_status' => 'draft', 'post_name' => 'brouillon', 'post_parent' => 0 );
$base = array( 'ID' => 50, 'menu_item_parent' => '0', 'title' => '', 'url' => 'https://cms.example.com/services/audit-seo', 'type' => 'post_type', 'object' => 'service', 'object_id' => 20, 'target' => '', 'xfn' => '', 'classes' => array( '', 'cta' ), 'description' => '' );
$link = $D::menu_item( (object) $base );
check( 'lien vers un contenu : son chemin, son titre', '/audit-seo' === $link['path'] && 'Titre 20' === $link['title'] && array( 'cta' ) === $link['classes'] );
check( 'lien vers un brouillon : retiré', null === $D::menu_item( (object) array_merge( $base, array( 'object_id' => 22 ) ) ) );
$custom = $D::menu_item( (object) array_merge( $base, array( 'type' => 'custom', 'object' => 'custom', 'object_id' => 50, 'title' => 'GitHub &amp; co', 'url' => 'https://github.com' ) ) );
check( 'lien personnalisé : adresse gardée, pas de chemin', null === $custom['path'] && 'https://github.com' === $custom['url'] && 'GitHub & co' === $custom['title'] );

// Cron.
$C = 'Leiho_Cron_Health';
$GLOBALS['crons'] = array( time() + 600 => array() );
check( 'cron à l’heure : rien à signaler', false === $C::status()['late'] );
$GLOBALS['crons'] = array( time() - 3 * HOUR_IN_SECONDS => array() );
check( 'tâche en retard, cron jamais vu : signalé', true === $C::status()['late'] );
$GLOBALS['options'][ $C::OPTION_SEEN ] = time() - 60;
check( 'cron passé il y a une minute : pas d’alerte (une visite l’a lancé)', false === $C::status()['late'] );
$GLOBALS['options'][ $C::OPTION_SEEN ] = time() - 5 * HOUR_IN_SECONDS;
$status = $C::status();
check( 'cron silencieux depuis 5 h : signalé', true === $status['late'] );
check( 'message : depuis combien de temps', false !== strpos( $C::message( $status ), '5 hours' ) );
$GLOBALS['missed'] = 2;
$status            = $C::status();
check( 'articles programmés en retard : comptés', 2 === $status['missed'] && false !== strpos( $C::message( $status ), '2 scheduled posts are late' ) );
$GLOBALS['missed']     = 0;
$GLOBALS['doing_cron'] = true;
$C::note_run();
check( 'passage du cron noté', $GLOBALS['options'][ $C::OPTION_SEEN ] >= time() - 1 );
$GLOBALS['doing_cron'] = false;
check( 'lignes de cron : WP-CLI et curl', false !== strpos( $C::cron_lines()[0], 'wp cron event run --due-now' ) && false !== strpos( $C::cron_lines()[1], 'wp-cron.php' ) );

echo empty( $GLOBALS['failed'] ) ? "\nTout est vert.\n" : "\nÉCHECS.\n";
exit( empty( $GLOBALS['failed'] ) ? 0 : 1 );
