<?php
/**
 * Statut des déploiements Coolify, sans WordPress : php plugin/tests/test-coolify.php
 */
define( 'ABSPATH', '/tmp/' );
function __( $s, $d = '' ) { return $s; }
function wp_parse_url( $u ) { return parse_url( $u ); }
interface Leiho_Deploy_Driver_Interface {}
require __DIR__ . '/../includes/deploy/class-leiho-coolify-driver.php';

$GLOBALS['failed'] = array();
function check( $label, $ok, $debug = null ) {
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . ( $ok || null === $debug ? '' : ' -> ' . var_export( $debug, true ) ) . "\n";
	if ( ! $ok ) {
		$GLOBALS['failed'][] = $label;
	}
}

$C = 'Leiho_Coolify_Driver';
check( 'réponse du webhook : identifiant lu', 't0bytz8irlssiieeqmnofcvv' === $C::deployment_uuid( '{"deployments":[{"message":"queued","resource_uuid":"abc","deployment_uuid":"t0bytz8irlssiieeqmnofcvv"}]}' ) );
check( 'réponse sans identifiant ou douteuse : rien', '' === $C::deployment_uuid( 'ok' ) && '' === $C::deployment_uuid( '{"deployments":[{"deployment_uuid":"../x?y"}]}' ) );
check( 'adresse du statut', 'https://coolify.example.com/api/v1/deployments/abc' === $C::status_url( 'https://coolify.example.com/api/v1/deploy?uuid=x&force=false', 'abc' ) );
check( 'port et sous-chemin gardés', 'http://10.0.0.2:8000/coolify/api/v1/deployments/abc' === $C::status_url( 'http://10.0.0.2:8000/coolify/api/v1/deploy?uuid=x', 'abc' ) );
check( 'webhook illisible : pas d’adresse', '' === $C::status_url( 'pas une adresse', 'abc' ) );

$r = array( 'status' => 'building', 'message' => '' );
check( 'en file ou en cours : en construction', 'building' === $C::apply_status( $r, 'queued' )['status'] && 'building' === $C::apply_status( $r, 'in_progress' )['status'] );
check( 'terminé : en ligne', 'success' === $C::apply_status( $r, 'finished' )['status'] );
$err = $C::apply_status( $r, 'failed' );
check( 'échec : erreur avec message', 'error' === $err['status'] && '' !== $err['message'] );
check( 'annulé : erreur', 'error' === $C::apply_status( $r, 'cancelled-by-user' )['status'] );

echo empty( $GLOBALS['failed'] ) ? "\nTout est vert.\n" : "\nÉCHECS.\n";
exit( empty( $GLOBALS['failed'] ) ? 0 : 1 );
