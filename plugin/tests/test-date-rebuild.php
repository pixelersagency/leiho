<?php
/**
 * Republication quand une date d'un champ est passée, sans WordPress :
 * php plugin/tests/test-date-rebuild.php
 */
define( 'ABSPATH', '/tmp/' );
define( 'YEAR_IN_SECONDS', 31536000 );

$GLOBALS['meta']     = array();
$GLOBALS['cron']     = array();
$GLOBALS['posts']    = array();
$GLOBALS['schema']   = array();
$GLOBALS['enabled']  = true;
$GLOBALS['deployed'] = 0;

function wp_timezone() { return new DateTimeZone( 'Europe/Paris' ); }
function add_action( ...$a ) {}
function apply_filters( $tag, $value, ...$args ) { return 'leiho_rebuild_on_dates' === $tag ? $GLOBALS['enabled'] : $value; }
function get_post( $id ) { return isset( $GLOBALS['posts'][ $id ] ) ? $GLOBALS['posts'][ $id ] : null; }
function get_post_meta( $id, $k, $single = false ) { return isset( $GLOBALS['meta'][ $id ][ $k ] ) ? $GLOBALS['meta'][ $id ][ $k ] : ''; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['meta'][ $id ][ $k ] = $v; return true; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['meta'][ $id ][ $k ] ); return true; }
function cron_key( $h, $args ) { return $h . ':' . implode( ',', $args ); }
function wp_next_scheduled( $h, $args = array() ) { $k = cron_key( $h, $args ); return isset( $GLOBALS['cron'][ $k ] ) ? $GLOBALS['cron'][ $k ] : false; }
function wp_schedule_single_event( $t, $h, $args = array() ) { $GLOBALS['cron'][ cron_key( $h, $args ) ] = $t; return true; }
function wp_unschedule_event( $t, $h, $args = array() ) { unset( $GLOBALS['cron'][ cron_key( $h, $args ) ] ); return true; }

class Fake_Adapter {
	public function get_schema( $post_id ) { return isset( $GLOBALS['schema'][ $post_id ] ) ? $GLOBALS['schema'][ $post_id ] : array(); }
}
class Leiho_Plugin {
	public static function instance() { return new self(); }
	public function adapters() { return array( 'acf' => new Fake_Adapter() ); }
}
class Leiho_Content { public static function invalidate() {} }
class Leiho_Deploy_Manager { public static function date_passed() { $GLOBALS['deployed']++; } }

require __DIR__ . '/../includes/deploy/class-leiho-date-rebuild.php';

$GLOBALS['failed'] = array();
function check( $label, $ok, $debug = null ) {
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . ( $ok || null === $debug ? '' : ' -> ' . var_export( $debug, true ) ) . "\n";
	if ( ! $ok ) {
		$GLOBALS['failed'][] = $label;
	}
}

$R  = 'Leiho_Date_Rebuild';
$tz = new DateTimeZone( 'Europe/Paris' );
$at = static function ( $s ) use ( $tz ) { return ( new DateTimeImmutable( $s, $tz ) )->getTimestamp(); };

// Formats stockés.
check( 'Ymd : passée à minuit, fin du jour', $at( '2027-03-13 00:00' ) === $R::to_time( '20270312', true ) );
check( 'Y-m-d (Collections) : idem', $at( '2027-03-13 00:00' ) === $R::to_time( '2027-03-12', true ) );
check( 'date et heure : à cette heure', $at( '2027-03-12 18:30' ) === $R::to_time( '2027-03-12 18:30:00', false ) );
check( 'format ISO avec T', $at( '2027-03-12 18:30' ) === $R::to_time( '2027-03-12T18:30', false ) );
check( 'timestamp gardé', 1800000000 === $R::to_time( 1800000000, false ) );
check( 'vide ou illisible : 0', 0 === $R::to_time( '', true ) && 0 === $R::to_time( 'demain', false ) && 0 === $R::to_time( null, false ) );

// Sélection : à venir, sous deux ans, les plus proches, sans doublon.
$now  = 1800000000;
$list = $R::upcoming( array( $now - 10, $now + 100, $now + 50, $now + 50, $now + 3 * YEAR_IN_SECONDS ), $now );
check( 'passées et lointaines écartées, triées, sans doublon', array( $now + 50, $now + 100 ) === $list, $list );
$many = $R::upcoming( range( $now + 1, $now + 40 ), $now );
check( '20 dates au plus, les plus proches', 20 === count( $many ) && $now + 1 === $many[0] );

// Champs : simples, groupe, répéteur, contenu flexible.
$future = gmdate( 'Y' ) + 1;
$GLOBALS['posts'][7]  = (object) array( 'ID' => 7, 'post_status' => 'publish' );
$GLOBALS['schema'][7] = array(
	array(
		'fields' => array(
			array( 'path' => 'title', 'type' => 'text', 'value' => '2030-01-01' ),
			array( 'path' => 'ends', 'type' => 'date_picker', 'value' => $future . '0610' ),
			array( 'path' => 'old', 'type' => 'date_picker', 'value' => '20100101' ),
			array(
				'path'       => 'when',
				'type'       => 'group',
				'sub_fields' => array( array( 'path' => 'until', 'type' => 'date_time_picker' ) ),
				'value'      => array( 'until' => $future . '-07-01 20:00:00' ),
			),
			array(
				'path'       => 'sessions',
				'type'       => 'repeater',
				'sub_fields' => array( array( 'path' => 'day', 'type' => 'date_picker' ) ),
				'value'      => array( array( 'day' => $future . '0801' ), array( 'day' => '' ) ),
			),
			array(
				'path'    => 'blocks',
				'type'    => 'flexible_content',
				'layouts' => array( array( 'name' => 'offer', 'sub_fields' => array( array( 'path' => 'expires', 'type' => 'date_time_picker' ) ) ) ),
				'value'   => array( array( '_layout' => 'offer', 'expires' => $future . '-09-01 09:00:00' ), array( '_layout' => 'gone', 'expires' => $future . '-10-01 09:00:00' ) ),
			),
		),
	),
);
$found = $R::field_dates( 7 );
check( 'dates trouvées partout (simple, groupe, répéteur, flexible)', 5 === count( array_filter( $found ) ), $found );
check( 'un champ texte qui ressemble à une date est ignoré', ! in_array( $at( '2030-01-02 00:00' ), $found, true ) );

$times = $R::sync( 7 );
check( 'quatre dates à venir programmées', 4 === count( $times ) && 4 === count( $GLOBALS['cron'] ), $GLOBALS['cron'] );
check( 'programmées une minute après la date', wp_next_scheduled( $R::HOOK, array( 7, $times[0] ) ) === $times[0] + 60 );
check( 'gardées en méta', $times === get_post_meta( 7, $R::META, true ) );

$R::sync( 7 );
check( 'réenregistrer ne double rien', 4 === count( $GLOBALS['cron'] ) );

// Date déplacée : l'ancienne est retirée.
$GLOBALS['schema'][7][0]['fields'][1]['value'] = $future . '0620';
$R::sync( 7 );
check( 'date changée : ancienne retirée, nouvelle programmée', 4 === count( $GLOBALS['cron'] ) && ! wp_next_scheduled( $R::HOOK, array( 7, $times[0] ) ) );

// La date passe : publication, retirée de la méta.
$first = get_post_meta( 7, $R::META, true )[0];
wp_unschedule_event( 0, $R::HOOK, array( 7, $first ) ); // WordPress retire l'événement qui tourne.
$R::run( 7, $first );
check( 'date passée : site publié', 1 === $GLOBALS['deployed'] );
check( 'date passée : retirée de la liste', ! in_array( $first, get_post_meta( 7, $R::META, true ), true ) );

// Contenu dépublié : rien de programmé, rien de publié.
$GLOBALS['posts'][7]->post_status = 'draft';
$R::sync( 7 );
check( 'brouillon : tout est retiré', 0 === count( $GLOBALS['cron'] ) && '' === get_post_meta( 7, $R::META, true ) );
$R::run( 7, $first );
check( 'brouillon : pas de publication', 1 === $GLOBALS['deployed'] );

// Désactivé par le filtre.
$GLOBALS['posts'][7]->post_status = 'publish';
$GLOBALS['enabled']               = false;
check( 'filtre leiho_rebuild_on_dates à false : rien', array() === $R::sync( 7 ) && 0 === count( $GLOBALS['cron'] ) );

echo empty( $GLOBALS['failed'] ) ? "\nTout est vert.\n" : "\nÉCHECS.\n";
exit( empty( $GLOBALS['failed'] ) ? 0 : 1 );
