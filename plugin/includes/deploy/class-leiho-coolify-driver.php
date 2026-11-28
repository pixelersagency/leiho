<?php
defined( 'ABSPATH' ) || exit;

/**
 * Driver 2 : webhook Coolify (fronts hébergés sur VPS).
 * POST avec token Bearer. Le webhook renvoie l'identifiant du déploiement :
 * son statut se lit ensuite sur /api/v1/deployments/{uuid}, avec le même
 * jeton (il lui faut le droit de lecture ; sans lui, on affiche l'ETA).
 */
class Leiho_Coolify_Driver implements Leiho_Deploy_Driver_Interface {

	const SECRET_NAME = 'coolify_token';

	public function get_id() {
		return 'coolify';
	}

	public function supports_status() {
		return true;
	}

	public function check_config() {
		$settings = Leiho_Plugin::settings();
		if ( '' === $settings['coolify_url'] ) {
			return new WP_Error( 'leiho_deploy_config', __( 'No Coolify webhook URL set.', 'leiho' ) );
		}
		if ( 'unreadable' === Leiho_Secrets::status( self::SECRET_NAME ) ) {
			return new WP_Error(
				'leiho_secret_unreadable',
				__( 'The Coolify token can’t be read (the WordPress salts have probably changed). Enter it again in Leiho settings.', 'leiho' )
			);
		}
		if ( null === Leiho_Secrets::get( self::SECRET_NAME ) ) {
			return new WP_Error( 'leiho_deploy_config', __( 'No Coolify token set.', 'leiho' ) );
		}
		return true;
	}

	public function trigger( array $record ) {
		$settings = Leiho_Plugin::settings();
		$token    = Leiho_Secrets::get( self::SECRET_NAME );

		// Le contenu publié change sans nouveau commit : sans force, Coolify reprend
		// l'image du même commit et saute le build (le webhook copié porte force=false).
		$url = add_query_arg( 'force', 'true', $settings['coolify_url'] );

		// Pas de redirection : le jeton ne doit partir que vers l'adresse saisie.
		$response = Leiho_Plugin::remote(
			'POST',
			$url,
			array(
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'        => '{}',
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'leiho_deploy_failed', $response->get_error_message() );
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error(
				'leiho_deploy_failed',
				sprintf( /* translators: %d: HTTP status code. */ __( 'Coolify responded with %d.', 'leiho' ), $code )
			);
		}

		$record['eta'] = max( 1, (int) Leiho_Plugin::settings()['build_hook_eta'] );
		$uuid          = self::deployment_uuid( wp_remote_retrieve_body( $response ) );
		if ( '' !== $uuid ) {
			$record['status']                     = 'building';
			$record['meta']['coolify_deployment'] = $uuid;
		} else {
			$record['status'] = 'triggered';
		}
		return $record;
	}

	/**
	 * Identifiant du déploiement dans la réponse du webhook :
	 * { deployments: [ { deployment_uuid, resource_uuid, message } ] }.
	 *
	 * @param string $body Réponse.
	 * @return string
	 */
	public static function deployment_uuid( $body ) {
		$data = json_decode( (string) $body, true );
		$uuid = is_array( $data ) && isset( $data['deployments'][0]['deployment_uuid'] ) ? (string) $data['deployments'][0]['deployment_uuid'] : '';
		return preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $uuid ) ? $uuid : '';
	}

	/**
	 * Adresse du statut d'un déploiement, sur le même serveur que le webhook.
	 *
	 * @param string $webhook Adresse du webhook (…/api/v1/deploy?uuid=…).
	 * @param string $uuid    Déploiement.
	 * @return string '' si l'adresse du webhook est illisible.
	 */
	public static function status_url( $webhook, $uuid ) {
		$parts = wp_parse_url( (string) $webhook );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$base = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		// Coolify servi sous un sous-chemin : on garde ce qui précède /api/.
		$pos    = strpos( $path, '/api/' );
		$prefix = false === $pos ? '' : substr( $path, 0, $pos );
		return $base . $prefix . '/api/v1/deployments/' . rawurlencode( $uuid );
	}

	public function get_status( array $record ) {
		$uuid = isset( $record['meta']['coolify_deployment'] ) ? (string) $record['meta']['coolify_deployment'] : '';
		$url  = '' === $uuid ? '' : self::status_url( Leiho_Plugin::settings()['coolify_url'], $uuid );
		if ( '' === $url ) {
			$record['status'] = 'triggered';
			return $record;
		}
		$response = Leiho_Plugin::remote(
			'GET',
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array( 'Authorization' => 'Bearer ' . Leiho_Secrets::get( self::SECRET_NAME ) ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $record; // Panne passagère : on redemandera.
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $code, array( 401, 403, 404 ), true ) ) {
			// Jeton sans droit de lecture (ou API différente) : plus de suivi, l'ETA s'affiche.
			$record['status'] = 'triggered';
			return $record;
		}
		if ( $code < 200 || $code >= 300 ) {
			return $record;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return self::apply_status( $record, is_array( $data ) && isset( $data['status'] ) ? (string) $data['status'] : '' );
	}

	/**
	 * Statut Coolify → statut Leiho.
	 *
	 * @param array  $record Record.
	 * @param string $status queued | in_progress | finished | failed | cancelled-by-user.
	 * @return array
	 */
	public static function apply_status( array $record, $status ) {
		switch ( $status ) {
			case 'finished':
				$record['status']  = 'success';
				$record['message'] = '';
				break;
			case 'failed':
				$record['status']  = 'error';
				$record['message'] = __( 'The Coolify build failed. Its logs are in Coolify.', 'leiho' );
				break;
			case 'cancelled-by-user':
			case 'cancelled':
				$record['status']  = 'error';
				$record['message'] = __( 'The deployment was cancelled in Coolify.', 'leiho' );
				break;
			default:
				$record['status'] = 'building';
		}
		return $record;
	}
}
