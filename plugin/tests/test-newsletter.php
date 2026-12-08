<?php
/**
 * Newsletter, sans WordPress : php plugin/tests/test-newsletter.php
 *
 * Réglages, inscription depuis le formulaire, case de l'éditeur et mise en
 * file à la publication, date du récap, récap vide, gabarits échappés,
 * envoi par lots (désinscrits sautés, en-têtes de désinscription).
 */
define( 'ABSPATH', '/tmp/' );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['options'] = array();
$GLOBALS['meta']    = array();
$GLOBALS['subs']    = array(); // id => array( email, token ).
$GLOBALS['mails']   = array();
$GLOBALS['events']  = array();
$GLOBALS['types']   = array();
$GLOBALS['filters'] = array();

class WP_Error {}
class Leiho_Plugin {
	public static function settings() { return array( 'front_url' => 'https://asso.test', 'preview_url' => '' ); }
}
class Leiho_Forms {
	public static function clean_name( $n ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( trim( (string) $n ) ) ); }
	public static function config() { return array( 'forms' => array() ); }
}
class Leiho_Url_Mapper {
	public function front_url( $post ) { return 'https://asso.test/actualites/' . $post->post_name . '/'; }
}
class WP_Post {
	public $ID, $post_type = 'post', $post_status = 'publish', $post_name = 'jeux', $post_title = 'Jeux <en> famille', $post_excerpt = '', $post_content = '<p>Une matinée ludique</p>';
	public function __construct( $id ) { $this->ID = $id; }
}

function __( $s, $d = '' ) { return $s; }
function esc_html__( $s, $d = '' ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function _n( $a, $b, $n ) { return 1 === $n ? $a : $b; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url_raw( $s ) { return preg_match( '#^https?://#', (string) $s ) ? (string) $s : ''; }
function nl2br_safe( $s ) { return $s; }
function sanitize_text_field( $s ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) ); }
function sanitize_textarea_field( $s ) { return strip_tags( (string) $s ); }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function sanitize_email( $s ) { return preg_replace( '/[^a-z0-9@._+\-]/i', '', (string) $s ); }
function is_email( $s ) { return (bool) filter_var( $s, FILTER_VALIDATE_EMAIL ); }
function post_type_exists( $t ) { return in_array( $t, array( 'post', 'evenement' ), true ); }
function get_option( $k, $d = false ) { if ( 'default_category' === $k ) { return 1; } return isset( $GLOBALS['options'][ $k ] ) ? $GLOBALS['options'][ $k ] : $d; }
function update_option( $k, $v ) { $GLOBALS['options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['options'][ $k ] ); return true; }
function get_post_meta( $id, $k, $single = false ) { return isset( $GLOBALS['meta'][ $id ][ $k ] ) ? $GLOBALS['meta'][ $id ][ $k ] : ''; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['meta'][ $id ][ $k ] = $v; return true; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['meta'][ $id ][ $k ] ); return true; }
function wp_schedule_single_event( $at, $hook, $args = array() ) { $GLOBALS['events'][] = array( $at, $hook, $args ); return true; }
function wp_next_scheduled( $hook ) { foreach ( $GLOBALS['events'] as $e ) { if ( $e[1] === $hook ) { return $e[0]; } } return false; }
function wp_clear_scheduled_hook( $hook ) { $GLOBALS['events'] = array_values( array_filter( $GLOBALS['events'], function ( $e ) use ( $hook ) { return $e[1] !== $hook; } ) ); }
function apply_filters( $tag, $value ) { return isset( $GLOBALS['filters'][ $tag ] ) ? call_user_func_array( $GLOBALS['filters'][ $tag ], array_slice( func_get_args(), 1 ) ) : $value; }
function add_action() {}
function remove_action() {}
function wp_generate_password( $n ) { static $i = 0; $i++; return substr( str_repeat( 'A', $n ) . $i, -$n ); }
function wp_insert_post( $p ) { static $n = 100; $id = ++$n; $GLOBALS['subs'][ $id ] = array( 'email' => $p['post_title'], 'token' => $p['meta_input']['_leiho_token'], 'status' => $p['post_status'] ); $GLOBALS['meta'][ $id ] = $p['meta_input']; return $id; }
function wp_delete_post( $id ) { unset( $GLOBALS['subs'][ $id ] ); return true; }
function get_posts( $q ) {
	if ( 'leiho_subscriber' === $q['post_type'] ) {
		$ids = array();
		foreach ( $GLOBALS['subs'] as $id => $s ) {
			if ( isset( $q['title'] ) && $q['title'] !== $s['email'] ) { continue; }
			if ( isset( $q['meta_value'] ) && $q['meta_value'] !== $s['token'] ) { continue; }
			if ( ! in_array( $s['status'] ?? 'private', (array) $q['post_status'], true ) ) { continue; }
			$ids[] = $id;
		}
		return $ids;
	}
	return $GLOBALS['recent'] ?? array();
}
function get_post_type( $id ) { return isset( $GLOBALS['subs'][ $id ] ) ? 'leiho_subscriber' : ( $GLOBALS['types'][ $id ] ?? false ); }
function get_post_status( $id ) { return isset( $GLOBALS['subs'][ $id ] ) ? ( $GLOBALS['subs'][ $id ]['status'] ?? 'private' ) : false; }
function wp_update_post( $p ) { $GLOBALS['subs'][ $p['ID'] ]['status'] = $p['post_status']; return $p['ID']; }
function home_url() { return 'https://cms.test/'; }
// Comme WordPress : « Privé : » devant le titre d'un élément privé.
function get_the_title( $p ) { if ( is_object( $p ) ) { return $p->post_title; } $sub = $GLOBALS['subs'][ $p ] ?? null; return $sub ? ( 'private' === ( $sub['status'] ?? 'private' ) ? 'Privé : ' : '' ) . $sub['email'] : ''; }
function get_post_field( $f, $p, $ctx = 'display' ) { return 'post_title' === $f && isset( $GLOBALS['subs'][ $p ] ) ? $GLOBALS['subs'][ $p ]['email'] : ''; }
function get_post( $id ) { return $GLOBALS['post_obj'][ $id ] ?? null; }
function rest_url( $p ) { return 'https://cms.test/wp-json/' . $p; }
function add_query_arg( $k, $v, $u ) { return $u . '?' . $k . '=' . $v; }
function wp_mail( $to, $subject, $body, $headers ) { $GLOBALS['mails'][] = compact( 'to', 'subject', 'body', 'headers' ); return true; }
function wp_specialchars_decode( $s ) { return html_entity_decode( (string) $s, ENT_QUOTES ); }
function get_bloginfo( $k ) { return 'language' === $k ? 'fr-FR' : 'Association Mosaïque'; }
function wp_date( $f, $t = null ) { return gmdate( 'j M', (int) $t ); }
function wp_timezone() { return new DateTimeZone( 'Europe/Paris' ); }
function get_the_post_thumbnail_url() { return 'https://cms.test/img.jpg'; }
function has_excerpt() { return false; }
function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
function strip_shortcodes( $s ) { return $s; }
function get_the_terms() { return array( (object) array( 'term_id' => 3, 'name' => 'Parentalité' ) ); }
function get_permalink() { return 'https://cms.test/?p=1'; }
function get_post_time() { return 1796000000; }
function untrailingslashit( $s ) { return rtrim( $s, '/' ); }
function trailingslashit( $s ) { return rtrim( $s, '/' ) . '/'; }
function nl2br_( $s ) { return $s; }
function is_wp_error( $t ) { return $t instanceof WP_Error; }
function checked() { return ""; }

require __DIR__ . '/../includes/class-leiho-newsletter.php';

$failures = 0;
function check( $label, $ok, $debug = null ) {
	global $failures;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n";
	if ( ! $ok ) {
		$failures++;
		if ( null !== $debug ) {
			echo '     ' . var_export( $debug, true ) . "\n";
		}
	}
}

// --- Réglages -------------------------------------------------------------
$s = Leiho_Newsletter::sanitize(
	array(
		'on'         => '1',
		'form'       => ' Newsletter ',
		'post_types' => array( 'post', 'nope' ),
		'delay'      => '-5',
		'recap_day'  => '9',
		'recap_hour' => '17',
		'accent'     => 'red',
		'ink'        => '#16244a',
		'title_font' => "Calder'; } body { x",
		'logo'       => 'javascript:alert(1)',
	)
);
check( 'réglages : formulaire nettoyé', 'newsletter' === $s['form'], $s['form'] );
check( 'réglages : types inconnus écartés', array( 'post' ) === $s['post_types'], $s['post_types'] );
check( 'réglages : délai et jour bornés', 0 === $s['delay'] && 6 === $s['recap_day'] );
check( 'réglages : couleur invalide → défaut, hex en majuscules', '#184395' === $s['accent'] && '#16244A' === $s['ink'] );
check( 'réglages : police qui casserait le CSS refusée', 'Georgia, serif' === $s['title_font'], $s['title_font'] );
check( 'réglages : URL javascript: refusée', '' === $s['logo'] );
$GLOBALS['options'][ Leiho_Newsletter::OPTION ] = array_merge( $s, array( 'recap_day' => 5, 'delay' => 20, 'batch' => 2, 'double_optin' => false ) );

// --- Inscription ----------------------------------------------------------
$form = array( 'id' => 'newsletter', 'email_field' => 'email' );
Leiho_Newsletter::on_form( array( 'email' => 'Ada@Example.org' ), $form );
Leiho_Newsletter::on_form( array( 'email' => 'ada@example.org' ), $form );
Leiho_Newsletter::on_form( array( 'email' => 'pas-une-adresse' ), $form );
Leiho_Newsletter::on_form( array( 'email' => 'bob@example.org' ), array( 'id' => 'contact', 'email_field' => 'email' ) );
check( 'inscription : une seule fois, en minuscules, autre formulaire ignoré', array( 'ada@example.org' ) === array_column( $GLOBALS['subs'], 'email' ), $GLOBALS['subs'] );
Leiho_Newsletter::subscribe( 'bea@example.org' );
Leiho_Newsletter::subscribe( 'cyd@example.org' );
$ada = Leiho_Newsletter::find( 'ada@example.org' );
check( 'jeton de désinscription retrouvé', $ada === Leiho_Newsletter::by_token( $GLOBALS['subs'][ $ada ]['token'] ) );
check( 'jeton malformé refusé', 0 === Leiho_Newsletter::by_token( "x' OR 1=1" ) );

// --- Article : case et mise en file ---------------------------------------
$post = new WP_Post( 7 );
$GLOBALS['post_obj'][7] = $post;
Leiho_Newsletter::maybe_queue( 7, $post );
check( 'sans case cochée : rien en file', ! $GLOBALS['events'] );
Leiho_Newsletter::set_notify( 7, true );
$post->post_status = 'draft';
Leiho_Newsletter::maybe_queue( 7, $post );
check( 'brouillon : rien en file', ! $GLOBALS['events'] );
$post->post_status = 'publish';
Leiho_Newsletter::maybe_queue( 7, $post );
Leiho_Newsletter::maybe_queue( 7, $post );
check( 'publié : une seule mise en file, après le délai', 1 === count( $GLOBALS['events'] ) && 'leiho_newsletter_post' === $GLOBALS['events'][0][1] && $GLOBALS['events'][0][0] >= time() + 1190, $GLOBALS['events'] );
Leiho_Newsletter::send_post( 7 );
$c = Leiho_Newsletter::campaigns();
check( 'envoi préparé pour les 3 inscrits', 1 === count( $c ) && 3 === count( $c[0]['to'] ) && 'Jeux <en> famille' === $c[0]['subject'], $c );
check( 'article marqué envoyé, case figée', 'sent' === Leiho_Newsletter::state( 7 )['status'] && false === Leiho_Newsletter::set_notify( 7, false ) );

// Case décochée avant le départ : rien ne part.
$p2 = new WP_Post( 8 );
$GLOBALS['post_obj'][8] = $p2;
Leiho_Newsletter::set_notify( 8, true );
Leiho_Newsletter::maybe_queue( 8, $p2 );
Leiho_Newsletter::set_notify( 8, false );
Leiho_Newsletter::send_post( 8 );
check( 'décoché avant le départ : annulé', 1 === count( Leiho_Newsletter::campaigns() ) && '' === Leiho_Newsletter::state( 8 )['status'] );

// --- Lots -----------------------------------------------------------------
$body = get_option( 'leiho_nl_body_' . $c[0]['id'] );
check( 'HTML : titre échappé, lien de l\'article', false !== strpos( $body['html'], 'Jeux &lt;en&gt; famille' ) && false !== strpos( $body['html'], 'https://asso.test/actualites/jeux/' ) );
Leiho_Newsletter::remove( Leiho_Newsletter::find( 'bea@example.org' ) ); // Désinscrite entre-temps.
Leiho_Newsletter::process();
Leiho_Newsletter::process();
$c = Leiho_Newsletter::campaigns();
check( 'deux lots : terminé, désinscrite sautée', ! empty( $c[0]['done'] ) && 2 === count( $GLOBALS['mails'] ), $GLOBALS['mails'] );
$m = $GLOBALS['mails'][0];
check( 'lien de désinscription personnel dans le mail', false !== strpos( $m['body'], 'unsubscribe?t=' . $GLOBALS['subs'][ $ada ]['token'] ) && false === strpos( $m['body'], Leiho_Newsletter::PLACEHOLDER ) );
check( 'en-têtes List-Unsubscribe (un clic)', in_array( 'List-Unsubscribe-Post: List-Unsubscribe=One-Click', $m['headers'], true ) );
check( 'contenu de l\'envoi effacé une fois fini', false === get_option( 'leiho_nl_body_' . $c[0]['id'] ) );

// --- Récap ----------------------------------------------------------------
$tz  = new DateTimeZone( 'Europe/Paris' );
$wed = ( new DateTimeImmutable( '2026-12-02 10:00', $tz ) )->getTimestamp();
$fri = ( new DateTimeImmutable( '2026-12-04 17:00', $tz ) )->getTimestamp();
check( 'récap : vendredi suivant 17 h', $fri === Leiho_Newsletter::next_recap( $wed, 5, 17, $tz ) );
check( 'récap : vendredi 17 h passé → la semaine d\'après', $fri + 7 * DAY_IN_SECONDS === Leiho_Newsletter::next_recap( $fri, 5, 17, $tz ) );
$GLOBALS['recent'] = array();
$GLOBALS['mails']  = array();
check( 'récap vide : rien en file', false === Leiho_Newsletter::send_recap() && 1 === count( Leiho_Newsletter::campaigns() ) );
$GLOBALS['filters']['leiho_newsletter_events'] = function () {
	return array( array( 'title' => 'Ronde des Jeux', 'day' => '16', 'month' => 'déc.', 'info' => 'Mercredi 10 h', 'url' => 'https://asso.test/agenda/ronde/' ) );
};
$GLOBALS['options'][ Leiho_Newsletter::OPTION ]['news_title'] = 'Le site est en ligne';
$GLOBALS['recent'] = array( new WP_Post( 7 ), new WP_Post( 9 ) );
check( 'récap avec un rendez-vous : en file', true === Leiho_Newsletter::send_recap() );
check( 'nouveauté effacée après un récap', '' === get_option( Leiho_Newsletter::OPTION )['news_title'] );
$c    = Leiho_Newsletter::campaigns();
$last = end( $c );
$html = get_option( 'leiho_nl_body_' . $last['id'] )['html'];
check( 'récap : rendez-vous, nouveauté et articles présents', false !== strpos( $html, 'Ronde des Jeux' ) && false !== strpos( $html, 'Le site est en ligne' ) && false !== strpos( $html, 'Also this week' ) );
check( 'coupe d\'un extrait au mot', 'Une matinée…' === Leiho_Newsletter::cut( 'Une matinée ludique et conviviale', 14 ), Leiho_Newsletter::cut( 'Une matinée ludique et conviviale', 14 ) );

// --- Import ---------------------------------------------------------------
$r = Leiho_Newsletter::import( "\xEF\xBB\xBFNom;E-mail\nDupont;dan@example.org\n\"Cyd\",cyd@example.org\nrien ici\n  eve@example.org  \n" );
check( 'import CSV : en-tête sauté, colonne quelconque, doublon reconnu', 2 === $r['added'] && 1 === $r['known'] && 1 === $r['invalid'], $r );
check( 'import CSV : source « import »', 'import' === get_post_meta( Leiho_Newsletter::find( 'dan@example.org' ), '_leiho_source', true ) );

// --- Double opt-in --------------------------------------------------------
$GLOBALS['options'][ Leiho_Newsletter::OPTION ]['double_optin'] = true;
$GLOBALS['mails'] = array();
$zoe = Leiho_Newsletter::subscribe( 'zoe@example.org', 'newsletter' );
check( 'double opt-in : en attente, hors de la liste d\'envoi', 'pending' === get_post_status( $zoe ) && ! in_array( $zoe, Leiho_Newsletter::audience(), true ) );
check( 'double opt-in : mail de confirmation avec le lien', 1 === count( $GLOBALS['mails'] ) && false !== strpos( $GLOBALS['mails'][0]['body'], 'newsletter/confirm?t=' . $GLOBALS['subs'][ $zoe ]['token'] ), $GLOBALS['mails'] );
check( 'mail de confirmation : pas un mail de liste (pas de List-Unsubscribe)', ! preg_grep( '/^List-Unsubscribe/', $GLOBALS['mails'][0]['headers'] ) );
Leiho_Newsletter::subscribe( 'zoe@example.org', 'newsletter' );
check( 'nouvelle demande dans les 10 minutes : pas de second mail', 1 === count( $GLOBALS['mails'] ) );
check( 'confirmation : dans la liste, mail de bienvenue', Leiho_Newsletter::confirm( $zoe ) && 'private' === get_post_status( $zoe ) && 2 === count( $GLOBALS['mails'] ) && 'Welcome to the newsletter of Association Mosaïque' === $GLOBALS['mails'][1]['subject'], $GLOBALS['mails'] );
check( 'seconde confirmation : rien de plus', false === Leiho_Newsletter::confirm( $zoe ) && 2 === count( $GLOBALS['mails'] ) );
Leiho_Newsletter::import( "yan@example.org" );
check( 'import : confirmé d\'office, sans mail', 'private' === get_post_status( Leiho_Newsletter::find( 'yan@example.org' ) ) && 2 === count( $GLOBALS['mails'] ) );

echo $failures ? "\n$failures échec(s)\n" : "\nTout est bon.\n";
exit( $failures ? 1 : 0 );
