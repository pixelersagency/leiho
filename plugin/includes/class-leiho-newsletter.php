<?php
defined( 'ABSPATH' ) || exit;

/**
 * Newsletter : les inscrits viennent d'un formulaire Leiho, un article peut
 * être envoyé aux inscrits à sa publication (case dans l'éditeur), et un
 * récap de la semaine part à jour et heure fixes (articles des 7 derniers
 * jours, rendez-vous à venir fournis par le thème, une nouveauté facultative).
 *
 * Envoi par wp_mail() (donc par le SMTP ou l'extension d'envoi du site), un
 * e-mail par inscrit pour un lien de désinscription personnel, par lots
 * successifs dans le cron. La désinscription supprime l'inscrit.
 */
class Leiho_Newsletter {

	const OPTION      = 'leiho_newsletter';
	const CAMPAIGNS   = 'leiho_newsletter_campaigns';
	const LAST_RECAP  = 'leiho_newsletter_last_recap';
	const POST_TYPE   = 'leiho_subscriber';
	const HOOK_POST   = 'leiho_newsletter_post';
	const HOOK_RECAP  = 'leiho_newsletter_recap';
	const HOOK_BATCH  = 'leiho_newsletter_batch';
	const META_NOTIFY = '_leiho_nl_notify';
	const META_STATUS = '_leiho_nl_status';
	const META_AT     = '_leiho_nl_at';
	const BATCH_GAP   = 60;
	const KEEP        = 20;
	const PLACEHOLDER = '%%leiho_unsubscribe%%';
	const IMPORT_MAX  = 20000;

	/** Envoi en cours : en-têtes ajoutés à PHPMailer (texte brut, désinscription). */
	private static $alt = null;

	/**
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ), 20 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'leiho_form_received', array( __CLASS__, 'on_form' ), 10, 2 );
		add_action( 'wp_after_insert_post', array( __CLASS__, 'maybe_queue' ), 20, 2 );
		add_action( self::HOOK_POST, array( __CLASS__, 'send_post' ) );
		add_action( self::HOOK_RECAP, array( __CLASS__, 'run_recap' ) );
		add_action( self::HOOK_BATCH, array( __CLASS__, 'process' ) );
		add_action( 'admin_post_leiho_newsletter_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_leiho_newsletter_preview', array( __CLASS__, 'handle_preview' ) );
		add_action( 'admin_post_leiho_newsletter_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_leiho_newsletter_send_recap', array( __CLASS__, 'handle_send_recap' ) );
		add_action( 'admin_post_leiho_newsletter_remove', array( __CLASS__, 'handle_remove' ) );
		add_action( 'admin_post_leiho_newsletter_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_leiho_newsletter_export', array( __CLASS__, 'handle_export' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/**
	 * Inscrits : un post privé par adresse, jamais public.
	 *
	 * @return void
	 */
	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'label'               => __( 'Newsletter subscribers', 'leiho' ),
				'public'              => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'publicly_queryable'  => false,
				'rewrite'             => false,
				'query_var'           => false,
				'supports'            => array( 'title' ),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Réglages
	 * ------------------------------------------------------------------- */

	/**
	 * @return array
	 */
	public static function defaults() {
		return array(
			'on'             => false,
			'name'           => '',
			'double_optin'   => true,
			'form'           => 'newsletter',
			'post_types'     => array( 'post' ),
			'delay'          => 20,
			'recap_on'       => true,
			'recap_day'      => 5,
			'recap_hour'     => 17,
			'intro'          => __( 'Hello everyone! Here is the latest news, the upcoming events and what is new.', 'leiho' ),
			'news_title'     => '',
			'news_text'      => '',
			'news_url'       => '',
			'news_button'    => '',
			'logo'           => '',
			'logo_light'     => '',
			'accent'         => '#184395',
			'ink'            => '#16244A',
			'paper'          => '#FFFAF3',
			'page'           => '#EFE6D8',
			'title_font'     => 'Georgia, serif',
			'title_font_url' => '',
			'text_font'      => 'Arial, Helvetica, sans-serif',
			'footer'         => '',
			'signature'      => '',
			'batch'          => 40,
		);
	}

	/**
	 * @return array
	 */
	public static function settings() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * @param array $input Valeurs du formulaire.
	 * @return array
	 */
	public static function sanitize( array $input ) {
		$d     = self::defaults();
		$text  = static function ( $key ) use ( $input, $d ) {
			return isset( $input[ $key ] ) ? sanitize_text_field( (string) $input[ $key ] ) : $d[ $key ];
		};
		$area  = static function ( $key ) use ( $input, $d ) {
			return isset( $input[ $key ] ) ? sanitize_textarea_field( (string) $input[ $key ] ) : $d[ $key ];
		};
		$url   = static function ( $key ) use ( $input ) {
			return isset( $input[ $key ] ) ? esc_url_raw( trim( (string) $input[ $key ] ), array( 'https', 'http' ) ) : '';
		};
		$color = static function ( $key ) use ( $input, $d ) {
			$c = isset( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : '';
			return preg_match( '/^#[0-9a-fA-F]{6}$/', $c ) ? strtoupper( $c ) : $d[ $key ];
		};
		$font  = static function ( $key ) use ( $input, $d ) {
			$f = isset( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : '';
			return '' !== $f && preg_match( '/^[A-Za-z0-9 ,\'"_-]{1,160}$/', $f ) ? $f : $d[ $key ];
		};
		$types = array();
		foreach ( (array) ( isset( $input['post_types'] ) ? $input['post_types'] : array() ) as $type ) {
			$type = sanitize_key( (string) $type );
			if ( '' !== $type && post_type_exists( $type ) ) {
				$types[] = $type;
			}
		}
		return array(
			'on'             => ! empty( $input['on'] ),
			'name'           => $text( 'name' ),
			'double_optin'   => ! empty( $input['double_optin'] ),
			'form'           => isset( $input['form'] ) ? Leiho_Forms::clean_name( (string) $input['form'] ) : $d['form'],
			'post_types'     => $types ? array_values( array_unique( $types ) ) : $d['post_types'],
			'delay'          => isset( $input['delay'] ) ? max( 0, min( 1440, (int) $input['delay'] ) ) : $d['delay'],
			'recap_on'       => ! empty( $input['recap_on'] ),
			'recap_day'      => isset( $input['recap_day'] ) ? max( 0, min( 6, (int) $input['recap_day'] ) ) : $d['recap_day'],
			'recap_hour'     => isset( $input['recap_hour'] ) ? max( 0, min( 23, (int) $input['recap_hour'] ) ) : $d['recap_hour'],
			'intro'          => $area( 'intro' ),
			'news_title'     => $text( 'news_title' ),
			'news_text'      => $area( 'news_text' ),
			'news_url'       => $url( 'news_url' ),
			'news_button'    => $text( 'news_button' ),
			'logo'           => $url( 'logo' ),
			'logo_light'     => $url( 'logo_light' ),
			'accent'         => $color( 'accent' ),
			'ink'            => $color( 'ink' ),
			'paper'          => $color( 'paper' ),
			'page'           => $color( 'page' ),
			'title_font'     => $font( 'title_font' ),
			'title_font_url' => $url( 'title_font_url' ),
			'text_font'      => $font( 'text_font' ),
			'footer'         => $area( 'footer' ),
			'signature'      => $text( 'signature' ),
			'batch'          => isset( $input['batch'] ) ? max( 1, min( 200, (int) $input['batch'] ) ) : $d['batch'],
		);
	}

	/**
	 * Nom court dans les e-mails (« Cette semaine à … »), sinon le nom du site.
	 *
	 * @return string
	 */
	public static function site_name() {
		$name = trim( (string) self::settings()['name'] );
		return '' !== $name ? $name : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Le contenu peut-il être envoyé aux inscrits ?
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public static function covers( $post ) {
		$s = self::settings();
		return $s['on'] && $post && in_array( $post->post_type, (array) $s['post_types'], true );
	}

	/* ---------------------------------------------------------------------
	 * Inscrits
	 * ------------------------------------------------------------------- */

	/**
	 * Formulaire d'inscription reçu.
	 *
	 * @param array $fields Champs.
	 * @param array $form   Formulaire.
	 * @return void
	 */
	public static function on_form( $fields, $form ) {
		$s = self::settings();
		if ( ! is_array( $form ) || empty( $form['id'] ) || $form['id'] !== $s['form'] ) {
			return;
		}
		$key = '' !== (string) $form['email_field'] ? $form['email_field'] : 'email';
		if ( isset( $fields[ $key ] ) ) {
			self::subscribe( (string) $fields[ $key ], (string) $form['id'] );
		}
	}

	/**
	 * Inscription. Avec la double confirmation (réglage par défaut),
	 * l'adresse attend (statut « pending ») et reçoit un e-mail de
	 * confirmation ; elle ne reçoit rien d'autre tant qu'elle n'a pas
	 * confirmé. Les adresses importées avec consentement sont confirmées.
	 *
	 * @param string $email     Adresse.
	 * @param string $source    Formulaire d'origine.
	 * @param bool   $confirmed Déjà confirmée (import).
	 * @return int Inscrit (0 : adresse refusée).
	 */
	public static function subscribe( $email, $source = '', $confirmed = false ) {
		$email = strtolower( trim( sanitize_email( $email ) ) );
		if ( ! is_email( $email ) ) {
			return 0;
		}
		$double = ! $confirmed && self::settings()['double_optin'];
		$found  = self::find( $email );
		if ( $found ) {
			if ( 'pending' === get_post_status( $found ) ) {
				if ( $double ) {
					self::send_optin( $found ); // Nouvelle demande : le lien repart.
				} else {
					self::confirm( $found, false );
				}
			}
			return $found;
		}
		$id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => $double ? 'pending' : 'private',
				'post_title'  => $email,
				'meta_input'  => array(
					'_leiho_token'  => self::token(),
					'_leiho_source' => $source,
				),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return 0;
		}
		if ( $double ) {
			self::send_optin( (int) $id );
		}
		return (int) $id;
	}

	/**
	 * Adresse confirmée : elle rejoint la liste, et reçoit le mail de bienvenue.
	 *
	 * @param int  $id      Inscrit.
	 * @param bool $welcome Envoyer le mail de bienvenue.
	 * @return bool
	 */
	public static function confirm( $id, $welcome = true ) {
		if ( self::POST_TYPE !== get_post_type( $id ) || 'pending' !== get_post_status( $id ) ) {
			return false;
		}
		wp_update_post(
			array(
				'ID'          => (int) $id,
				'post_status' => 'private',
			)
		);
		update_post_meta( $id, '_leiho_confirmed', time() );
		if ( $welcome ) {
			self::deliver( (int) $id, self::welcome_subject(), self::render_welcome(), self::text_welcome() );
		}
		return true;
	}

	/**
	 * E-mail « Confirmez votre inscription ».
	 *
	 * @param int $id Inscrit.
	 * @return bool
	 */
	public static function send_optin( $id ) {
		$token = (string) get_post_meta( $id, '_leiho_token', true );
		$to    = (string) get_the_title( $id );
		if ( '' === $token || ! is_email( $to ) ) {
			return false;
		}
		// Une demande toutes les 10 minutes au plus par adresse.
		$last = (int) get_post_meta( $id, '_leiho_optin_at', true );
		if ( $last && time() - $last < 600 ) {
			return false;
		}
		update_post_meta( $id, '_leiho_optin_at', time() );
		$url = self::confirm_url( $token );
		/* translators: %s: site name. */
		$subject = sprintf( __( 'Confirm your subscription to the newsletter of %s', 'leiho' ), self::site_name() );
		return self::send( $to, $subject, self::render_optin( $url ), self::text_optin( $url ), '' );
	}

	/**
	 * @param string $token Jeton.
	 * @return string
	 */
	public static function confirm_url( $token ) {
		return add_query_arg( 't', rawurlencode( (string) $token ), rest_url( 'leiho/v1/newsletter/confirm' ) );
	}

	/**
	 * Adresses jamais confirmées : effacées au bout de 7 jours.
	 *
	 * @return int Nombre effacé.
	 */
	public static function purge_pending() {
		$ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'pending',
				'fields'         => 'ids',
				'posts_per_page' => 500,
				'no_found_rows'  => true,
				'date_query'     => array(
					array(
						'column' => 'post_date_gmt',
						'before' => gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			wp_delete_post( (int) $id, true );
		}
		return count( $ids );
	}

	/**
	 * @return string
	 */
	public static function token() {
		return wp_generate_password( 32, false, false );
	}

	/**
	 * @param string $email Adresse.
	 * @return int
	 */
	public static function find( $email ) {
		$ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => array( 'private', 'pending' ),
				'title'          => strtolower( (string) $email ),
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * @param string $token Jeton de désinscription.
	 * @return int
	 */
	public static function by_token( $token ) {
		$token = (string) $token;
		if ( ! preg_match( '/^[A-Za-z0-9]{32}$/', $token ) ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => array( 'private', 'pending' ),
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
				'meta_key'       => '_leiho_token', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Une recherche par désinscription.
				'meta_value'     => $token, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * @return int
	 */
	public static function count_pending() {
		$counts = wp_count_posts( self::POST_TYPE );
		return isset( $counts->pending ) ? (int) $counts->pending : 0;
	}

	/**
	 * @return int
	 */
	public static function count() {
		$counts = wp_count_posts( self::POST_TYPE );
		return isset( $counts->private ) ? (int) $counts->private : 0;
	}

	/**
	 * @param int $limit Nombre.
	 * @return array<int,array{id:int,email:string,date:string,source:string}>
	 */
	public static function subscribers( $limit = 500 ) {
		$out = array();
		foreach ( get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => $limit,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		) as $p ) {
			$out[] = array(
				'id'     => (int) $p->ID,
				'email'  => (string) $p->post_title,
				'date'   => (string) $p->post_date,
				'source' => (string) get_post_meta( $p->ID, '_leiho_source', true ),
			);
		}
		return $out;
	}

	/**
	 * Tous les inscrits, du plus ancien au plus récent.
	 *
	 * @return int[]
	 */
	public static function audience() {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => self::POST_TYPE,
					'post_status'    => 'private',
					'posts_per_page' => -1,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			)
		);
	}

	/**
	 * @param int $id Inscrit.
	 * @return bool
	 */
	public static function remove( $id ) {
		$id = (int) $id;
		if ( ! $id || self::POST_TYPE !== get_post_type( $id ) ) {
			return false;
		}
		return (bool) wp_delete_post( $id, true );
	}

	/* ---------------------------------------------------------------------
	 * Désinscription
	 * ------------------------------------------------------------------- */

	/**
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			'leiho/v1',
			'/newsletter/confirm',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( __CLASS__, 'rest_confirm' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'leiho/v1',
			'/newsletter/unsubscribe',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( __CLASS__, 'rest_unsubscribe' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * @param string $token Jeton.
	 * @return string
	 */
	public static function unsubscribe_url( $token ) {
		return add_query_arg( 't', rawurlencode( (string) $token ), rest_url( 'leiho/v1/newsletter/unsubscribe' ) );
	}

	/**
	 * GET : page de confirmation (les antivirus de messagerie ouvrent les
	 * liens, un simple clic ne doit pas désinscrire). POST : désinscription,
	 * aussi en un clic depuis le bouton de la messagerie (RFC 8058).
	 *
	 * @param WP_REST_Request $request Requête.
	 * @return void
	 */
	public static function rest_unsubscribe( $request ) {
		$token = (string) $request->get_param( 't' );
		$id    = self::by_token( $token );
		$post  = 'POST' === $request->get_method();
		$site  = self::site_name();

		if ( $post && $id ) {
			self::remove( $id );
		}
		if ( $post ) {
			$title = __( 'You are unsubscribed', 'leiho' );
			/* translators: %s: site name. */
			$body = '<p>' . esc_html( sprintf( __( 'You will no longer receive the newsletter of %s.', 'leiho' ), $site ) ) . '</p>';
		} elseif ( ! $id ) {
			$title = __( 'Already unsubscribed', 'leiho' );
			$body  = '<p>' . esc_html__( 'This address is no longer on the list, or the link has expired.', 'leiho' ) . '</p>';
		} else {
			$title = __( 'Unsubscribe from the newsletter', 'leiho' );
			$body  = '<p>' . esc_html( sprintf( /* translators: 1: e-mail address, 2: site name. */ __( 'Stop sending the newsletter of %2$s to %1$s?', 'leiho' ), get_the_title( $id ), $site ) ) . '</p>'
				. '<form method="post" action="' . esc_url( self::unsubscribe_url( $token ) ) . '"><button type="submit">' . esc_html__( 'Unsubscribe', 'leiho' ) . '</button></form>';
		}
		self::page( $title, $body );
	}

	/**
	 * GET : la page confirme d'elle-même (formulaire envoyé par le
	 * navigateur ; les antivirus de messagerie qui ouvrent les liens
	 * n'exécutent pas le script), bouton si le script est bloqué. POST :
	 * confirmation et mail de bienvenue.
	 *
	 * @param WP_REST_Request $request Requête.
	 * @return void
	 */
	public static function rest_confirm( $request ) {
		$token = (string) $request->get_param( 't' );
		$id    = self::by_token( $token );
		$site  = self::site_name();
		if ( ! $id ) {
			self::page( __( 'Link expired', 'leiho' ), '<p>' . esc_html__( 'This confirmation link is no longer valid. Subscribe again on the website to receive a new one.', 'leiho' ) . '</p>' );
		}
		if ( 'POST' === $request->get_method() || 'private' === get_post_status( $id ) ) {
			self::confirm( $id );
			/* translators: %s: site name. */
			self::page( __( 'Subscription confirmed', 'leiho' ), '<p>' . esc_html( sprintf( __( 'Thank you! You will receive the newsletter of %s. A welcome e-mail is on its way.', 'leiho' ), $site ) ) . '</p>' );
		}
		self::page(
			__( 'Confirm your subscription', 'leiho' ),
			'<form id="leiho-confirm" method="post" action="' . esc_url( self::confirm_url( $token ) ) . '"><p>' . esc_html( get_the_title( $id ) ) . '</p><button type="submit">' . esc_html__( 'I confirm my subscription', 'leiho' ) . '</button></form>'
			. '<script>document.getElementById("leiho-confirm").submit();</script>'
		);
	}

	/**
	 * Page HTML autonome, puis fin de la requête.
	 *
	 * @param string $title Titre.
	 * @param string $body  HTML déjà échappé.
	 * @return void
	 */
	private static function page( $title, $body ) {
		$s = self::settings();
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex' );
		$front = Leiho_Plugin::settings()['front_url'];
		echo '<!doctype html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title>'
			. '<style>body{margin:0;background:' . esc_attr( $s['page'] ) . ';color:' . esc_attr( $s['ink'] ) . ';font:18px/1.55 ' . esc_attr( $s['text_font'] ) . '}main{max-width:520px;margin:12vh auto;padding:40px;background:' . esc_attr( $s['paper'] ) . ';border-radius:28px}h1{font-family:' . esc_attr( $s['title_font'] ) . ';font-weight:400;font-size:34px;line-height:1.1;margin:0 0 16px}button{font:inherit;font-weight:700;border:0;border-radius:999px;padding:14px 26px;background:' . esc_attr( $s['accent'] ) . ';color:#fff;cursor:pointer}a{color:' . esc_attr( $s['accent'] ) . '}img{display:block;max-width:160px;margin-bottom:28px}</style></head><body><main>'
			. ( '' !== $s['logo'] ? '<img src="' . esc_url( $s['logo'] ) . '" alt="">' : '' )
			. '<h1>' . esc_html( $title ) . '</h1>' . $body // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Échappé par l'appelant.
			. ( '' !== $front ? '<p><a href="' . esc_url( $front ) . '">' . esc_html__( 'Back to the website', 'leiho' ) . '</a></p>' : '' )
			. '</main></body></html>';
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Article : envoi à la publication
	 * ------------------------------------------------------------------- */

	/**
	 * État d'envoi d'un article, pour l'éditeur.
	 *
	 * @param int $post_id Post.
	 * @return array{notify:bool,status:string,at:int}
	 */
	public static function state( $post_id ) {
		return array(
			'notify' => '1' === (string) get_post_meta( $post_id, self::META_NOTIFY, true ),
			'status' => (string) get_post_meta( $post_id, self::META_STATUS, true ),
			'at'     => (int) get_post_meta( $post_id, self::META_AT, true ),
		);
	}

	/**
	 * Case cochée dans l'éditeur (pas de changement une fois envoyé).
	 *
	 * @param int  $post_id Post.
	 * @param bool $notify  Envoyer.
	 * @return bool Enregistré.
	 */
	public static function set_notify( $post_id, $notify ) {
		if ( 'sent' === self::state( $post_id )['status'] ) {
			return false;
		}
		if ( $notify ) {
			update_post_meta( $post_id, self::META_NOTIFY, '1' );
		} else {
			delete_post_meta( $post_id, self::META_NOTIFY );
		}
		return true;
	}

	/**
	 * Article en ligne et case cochée : envoi programmé après le délai
	 * (le temps que le site soit reconstruit).
	 *
	 * @param int     $post_id Post.
	 * @param WP_Post $post    Post.
	 * @return void
	 */
	public static function maybe_queue( $post_id, $post ) {
		if ( ! $post || 'publish' !== $post->post_status || ! self::covers( $post ) ) {
			return;
		}
		$state = self::state( $post_id );
		if ( ! $state['notify'] || '' !== $state['status'] ) {
			return;
		}
		$at = time() + 60 * (int) self::settings()['delay'];
		update_post_meta( $post_id, self::META_STATUS, 'queued' );
		update_post_meta( $post_id, self::META_AT, $at );
		wp_schedule_single_event( $at, self::HOOK_POST, array( (int) $post_id ) );
	}

	/**
	 * @param int $post_id Post.
	 * @return void
	 */
	public static function send_post( $post_id ) {
		$post  = get_post( $post_id );
		$state = self::state( $post_id );
		if ( 'queued' !== $state['status'] ) {
			return;
		}
		// Décoché ou dépublié entre-temps : rien ne part.
		if ( ! $post || 'publish' !== $post->post_status || ! $state['notify'] || ! self::covers( $post ) ) {
			delete_post_meta( $post_id, self::META_STATUS );
			delete_post_meta( $post_id, self::META_AT );
			return;
		}
		$item = self::item( $post );
		self::enqueue( 'post', $item['title'], self::render_post( $item ), self::text_post( $item ), (int) $post_id );
		update_post_meta( $post_id, self::META_STATUS, 'sent' );
		update_post_meta( $post_id, self::META_AT, time() );
	}

	/* ---------------------------------------------------------------------
	 * Récap de la semaine
	 * ------------------------------------------------------------------- */

	/**
	 * Prochain envoi du récap, à l'heure du site.
	 *
	 * @param int $now  Horodatage.
	 * @param int $day  0 (dimanche) à 6.
	 * @param int $hour 0 à 23.
	 * @param DateTimeZone|null $tz Fuseau.
	 * @return int
	 */
	public static function next_recap( $now, $day, $hour, $tz = null ) {
		$tz   = $tz ? $tz : wp_timezone();
		$date = ( new DateTimeImmutable( '@' . (int) $now ) )->setTimezone( $tz );
		$at   = $date->setTime( (int) $hour, 0, 0 );
		$diff = ( (int) $day - (int) $date->format( 'w' ) + 7 ) % 7;
		$at   = $at->modify( '+' . $diff . ' days' );
		if ( $at->getTimestamp() <= (int) $now ) {
			$at = $at->modify( '+7 days' );
		}
		return $at->getTimestamp();
	}

	/**
	 * Le récap est programmé si la newsletter et le récap sont actifs.
	 *
	 * @param bool $reset Reprogrammer (réglages changés).
	 * @return void
	 */
	public static function ensure_schedule( $reset = false ) {
		$s    = self::settings();
		$next = wp_next_scheduled( self::HOOK_RECAP );
		if ( $reset || ! ( $s['on'] && $s['recap_on'] ) ) {
			if ( $next ) {
				wp_clear_scheduled_hook( self::HOOK_RECAP );
			}
			$next = false;
		}
		if ( ! $next && $s['on'] && $s['recap_on'] ) {
			wp_schedule_single_event( self::next_recap( time(), $s['recap_day'], $s['recap_hour'] ), self::HOOK_RECAP );
		}
	}

	/**
	 * Cron : récap de la semaine, puis le suivant.
	 *
	 * @return void
	 */
	public static function run_recap() {
		self::purge_pending();
		self::send_recap();
		self::ensure_schedule( true );
	}

	/**
	 * Prépare et met en file le récap. Rien ne part s'il est vide.
	 *
	 * @return bool Mis en file.
	 */
	public static function send_recap() {
		$data = self::recap_data();
		$s    = self::settings();
		if ( ! $s['on'] || self::recap_empty( $data ) ) {
			update_option(
				self::LAST_RECAP,
				array(
					'at'     => time(),
					'status' => 'empty',
				),
				false
			);
			return false;
		}
		self::enqueue( 'recap', $data['subject'], self::render_recap( $data ), self::text_recap( $data ) );
		// La nouveauté ne sert qu'une fois.
		update_option( self::OPTION, array_merge( $s, array( 'news_title' => '', 'news_text' => '', 'news_url' => '', 'news_button' => '' ) ), false );
		update_option(
			self::LAST_RECAP,
			array(
				'at'     => time(),
				'status' => 'sent',
			),
			false
		);
		return true;
	}

	/**
	 * @param array $data Contenu du récap.
	 * @return bool
	 */
	public static function recap_empty( array $data ) {
		return ! $data['posts'] && ! $data['events'] && empty( $data['news'] );
	}

	/**
	 * Contenu du récap : articles des 7 derniers jours, rendez-vous, nouveauté.
	 *
	 * @param int|null $now Horodatage.
	 * @return array
	 */
	public static function recap_data( $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$since = $now - 7 * DAY_IN_SECONDS;
		$s     = self::settings();
		$posts = get_posts(
			array(
				'post_type'      => (array) $s['post_types'],
				'post_status'    => 'publish',
				'posts_per_page' => 7,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
				'date_query'     => array(
					array(
						'column' => 'post_date_gmt',
						'after'  => gmdate( 'Y-m-d H:i:s', $since ),
					),
				),
			)
		);
		/**
		 * Rendez-vous à venir du récap, fournis par le thème.
		 *
		 * Chaque élément : title, url, day (« 16 »), month (« déc. »), info
		 * (« Mercredi 10 h – 11 h 30 · Lieu »), color et tint (facultatifs).
		 *
		 * @param array $events Rendez-vous.
		 * @param int   $now    Horodatage de l'envoi.
		 */
		$events = array_slice( array_values( array_filter( (array) apply_filters( 'leiho_newsletter_events', array(), $now ), 'is_array' ) ), 0, 5 );
		$news   = '' !== $s['news_title'] ? array(
			'title'  => $s['news_title'],
			'text'   => $s['news_text'],
			'url'    => $s['news_url'],
			'button' => '' !== $s['news_button'] ? $s['news_button'] : __( 'Find out more', 'leiho' ),
		) : array();
		$site   = self::site_name();
		return array(
			/* translators: %s: site name. */
			'subject' => sprintf( __( 'This week at %s', 'leiho' ), $site ),
			/* translators: 1: start date, 2: end date. */
			'period'  => sprintf( __( 'From %1$s to %2$s', 'leiho' ), wp_date( 'j F', $since ), wp_date( 'j F', $now ) ),
			'intro'   => $s['intro'],
			'posts'   => array_map( array( __CLASS__, 'item' ), $posts ),
			'events'  => $events,
			'news'    => $news,
		);
	}

	/**
	 * Aperçu d'un article pour un e-mail.
	 *
	 * @param WP_Post $post Post.
	 * @return array{title:string,url:string,image:string,excerpt:string,date:string,label:string,color:string,tint:string}
	 */
	public static function item( $post ) {
		$s       = self::settings();
		$url     = ( new Leiho_Url_Mapper() )->front_url( $post );
		$image   = get_the_post_thumbnail_url( $post, 'medium_large' );
		$excerpt = has_excerpt( $post ) ? $post->post_excerpt : $post->post_content;
		$excerpt = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( (string) $excerpt ) ) ) );
		$label   = '';
		$terms   = get_the_terms( $post, 'category' );
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				if ( (int) get_option( 'default_category' ) !== (int) $term->term_id ) {
					$label = $term->name;
					break;
				}
			}
		}
		$item = array(
			'id'      => (int) $post->ID,
			'title'   => wp_specialchars_decode( get_the_title( $post ), ENT_QUOTES ),
			'url'     => '' !== $url ? $url : (string) get_permalink( $post ),
			'image'   => $image ? (string) $image : '',
			'excerpt' => self::cut( $excerpt, 200 ),
			'date'    => wp_date( 'j F Y', (int) get_post_time( 'U', true, $post ) ),
			'short'   => wp_date( 'j M', (int) get_post_time( 'U', true, $post ) ),
			'label'   => wp_specialchars_decode( $label, ENT_QUOTES ),
			'color'   => $s['accent'],
			'tint'    => $s['paper'],
		);
		/**
		 * Aperçu d'un article dans un e-mail (couleur de rubrique, image…).
		 *
		 * @param array   $item Aperçu.
		 * @param WP_Post $post Post.
		 */
		return (array) apply_filters( 'leiho_newsletter_item', $item, $post );
	}

	/**
	 * @param string $text Texte.
	 * @param int    $max  Caractères.
	 * @return string
	 */
	public static function cut( $text, $max ) {
		$text = trim( (string) $text );
		if ( function_exists( 'mb_strlen' ) ? mb_strlen( $text ) <= $max : strlen( $text ) <= $max ) {
			return $text;
		}
		$cut = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
		$cut = preg_replace( '/\s+\S*$/u', '', $cut );
		return rtrim( $cut, " ,;:.-–" ) . '…';
	}

	/* ---------------------------------------------------------------------
	 * Gabarits HTML (tableaux et styles en ligne pour les messageries)
	 * ------------------------------------------------------------------- */

	/**
	 * @param string $html  Contenu.
	 * @param string $pre   Texte d'aperçu (boîte de réception).
	 * @param array  $o     header (HTML), dark (bandeau foncé ?).
	 * @return string
	 */
	private static function layout( $html, $pre, $title, $list = true ) {
		$s    = self::settings();
		$site = self::site_name();
		$font = '' !== $s['title_font_url'] ? "@font-face{font-family:'LeihoTitle';src:url('" . esc_url( $s['title_font_url'] ) . "') format('woff2');font-weight:400;font-style:normal}" : '';
		$tf   = ( '' !== $s['title_font_url'] ? "'LeihoTitle'," : '' ) . $s['title_font'];
		$foot = '' !== trim( $s['footer'] ) ? nl2br( esc_html( $s['footer'] ) ) : esc_html( $site );
		$front = Leiho_Plugin::settings()['front_url'];
		/* translators: %s: site name. */
		$why = sprintf( __( 'You receive this e-mail because you subscribed to the newsletter of %s.', 'leiho' ), $site );
		return '<!doctype html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="x-apple-disable-message-reformatting"><meta name="color-scheme" content="light"><title>' . esc_html( $title ) . '</title>'
			. '<style>' . $font . 'body{margin:0;padding:0}a{color:' . esc_attr( $s['accent'] ) . '}.lt{font-family:' . esc_attr( $tf ) . '}@media (max-width:620px){.wrap{padding:16px 8px!important}.pad{padding-left:22px!important;padding-right:22px!important}.col{display:block!important;width:100%!important;padding:0 0 14px!important}.h1{font-size:32px!important}.hero{height:auto!important}}</style></head>'
			. '<body style="margin:0;padding:0;background:' . esc_attr( $s['page'] ) . '">'
			. '<div style="display:none;max-height:0;overflow:hidden;opacity:0">' . esc_html( $pre ) . '</div>'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . esc_attr( $s['page'] ) . '"><tr><td class="wrap" align="center" style="padding:32px 12px">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px">'
			. '<tr><td style="padding:0 0 12px;text-align:center;font:13px/1.5 ' . esc_attr( $s['text_font'] ) . ';color:#56607D">' . esc_html( $pre ) . '</td></tr>'
			. '<tr><td style="background:' . esc_attr( $s['paper'] ) . ';border-radius:28px;overflow:hidden;color:' . esc_attr( $s['ink'] ) . ';font-family:' . esc_attr( $s['text_font'] ) . '">' . $html
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td class="pad" style="background:' . esc_attr( $s['ink'] ) . ';color:#E6ECFA;padding:30px 40px;font:14px/1.6 ' . esc_attr( $s['text_font'] ) . '">'
			. ( '' !== $s['logo_light'] ? '<img src="' . esc_url( $s['logo_light'] ) . '" width="120" alt="' . esc_attr( $site ) . '" style="display:block;width:120px;height:auto;border:0;margin:0 0 14px">' : '' )
			. '<p style="margin:0 0 12px">' . $foot . '</p>'
			. ( $list
				? '<p style="margin:0;font-size:13px;color:#C9D5F2">' . esc_html( $why ) . ' <a href="' . self::PLACEHOLDER . '" style="color:#FFFFFF">' . esc_html__( 'Unsubscribe', 'leiho' ) . '</a>'
				. ( '' !== $front ? ' · <a href="' . esc_url( $front ) . '" style="color:#FFFFFF">' . esc_html( preg_replace( '#^https?://#', '', untrailingslashit( $front ) ) ) . '</a>' : '' ) . '</p>'
				: '<p style="margin:0;font-size:13px;color:#C9D5F2">' . esc_html__( 'If you did not ask for this, ignore this e-mail: without confirmation, the address is not added and is deleted within 7 days.', 'leiho' ) . '</p>' )
			. '</td></tr></table></td></tr></table></td></tr></table></body></html>';
	}

	/**
	 * @param string $url   Lien.
	 * @param string $label Texte.
	 * @param string $bg    Fond.
	 * @return string
	 */
	private static function button( $url, $label, $bg ) {
		return '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td style="border-radius:999px;background:' . esc_attr( $bg ) . '"><a href="' . esc_url( $url ) . '" style="display:inline-block;padding:15px 28px;border-radius:999px;color:#FFFFFF;font-weight:700;font-size:16px;text-decoration:none">' . esc_html( $label ) . ' &rarr;</a></td></tr></table>';
	}

	/**
	 * @param array $e Rendez-vous.
	 * @return string
	 */
	private static function event_row( array $e ) {
		$s     = self::settings();
		$color = isset( $e['color'] ) && '' !== $e['color'] ? $e['color'] : $s['accent'];
		$tint  = isset( $e['tint'] ) && '' !== $e['tint'] ? $e['tint'] : $s['page'];
		$title = isset( $e['title'] ) ? (string) $e['title'] : '';
		$url   = isset( $e['url'] ) ? (string) $e['url'] : '';
		$name  = '' !== $url ? '<a href="' . esc_url( $url ) . '" style="color:' . esc_attr( $s['ink'] ) . ';text-decoration:none">' . esc_html( $title ) . '</a>' : esc_html( $title );
		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 10px;background:#FFFFFF;border-radius:18px"><tr>'
			. '<td width="64" style="padding:10px 0 10px 10px;vertical-align:middle"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td width="60" height="60" align="center" style="width:60px;height:60px;border-radius:16px;background:' . esc_attr( $tint ) . ';color:' . esc_attr( $color ) . ';line-height:1">'
			. '<span class="lt" style="display:block;font-size:26px">' . esc_html( isset( $e['day'] ) ? (string) $e['day'] : '' ) . '</span><span style="display:block;font-size:12px;font-weight:700;letter-spacing:.06em;text-transform:uppercase">' . esc_html( isset( $e['month'] ) ? (string) $e['month'] : '' ) . '</span></td></tr></table></td>'
			. '<td style="padding:10px 14px;vertical-align:middle"><strong style="display:block;font-size:17px;line-height:1.3">' . $name . '</strong><span style="display:block;font-size:14px;line-height:1.45;color:#56607D">' . esc_html( isset( $e['info'] ) ? (string) $e['info'] : '' ) . '</span></td></tr></table>';
	}

	/**
	 * @param array $events Rendez-vous.
	 * @param string $title Titre de la section.
	 * @return string
	 */
	private static function events_block( array $events, $title ) {
		if ( ! $events ) {
			return '';
		}
		$s     = self::settings();
		$front = Leiho_Plugin::settings()['front_url'];
		/** Lien « Tout l'agenda » du récap (vide : pas de lien). */
		$all  = (string) apply_filters( 'leiho_newsletter_agenda_url', '' !== $front ? trailingslashit( $front ) . 'agenda/' : '' );
		$html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 12px"><tr><td style="font-size:13px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#56607D">' . esc_html( $title ) . '</td>'
			. ( '' !== $all ? '<td align="right" style="font-size:15px;font-weight:700"><a href="' . esc_url( $all ) . '" style="color:' . esc_attr( $s['accent'] ) . ';text-decoration:none">' . esc_html__( 'Full calendar', 'leiho' ) . '</a></td>' : '' ) . '</tr></table>';
		foreach ( $events as $e ) {
			$html .= self::event_row( $e );
		}
		return $html;
	}

	/**
	 * @param array $item Aperçu.
	 * @return string
	 */
	private static function label_line( array $item, $size = 14 ) {
		$bits = array_filter( array( $item['short'] ?? '', $item['label'] ?? '' ) );
		return '<span style="display:block;font-size:' . (int) $size . 'px;font-weight:700;color:' . esc_attr( $item['color'] ) . '">' . esc_html( implode( ' · ', $bits ) ) . '</span>';
	}

	/**
	 * Mail A : un article.
	 *
	 * @param array $item Aperçu.
	 * @return string
	 */
	public static function render_post( array $item ) {
		$s    = self::settings();
		$site = self::site_name();
		$top  = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td class="pad" style="padding:26px 40px">'
			. ( '' !== $s['logo'] ? '<img src="' . esc_url( $s['logo'] ) . '" width="150" alt="' . esc_attr( $site ) . '" style="display:block;width:150px;height:auto;border:0">' : '<strong class="lt" style="font-size:22px">' . esc_html( $site ) . '</strong>' )
			. '</td><td class="pad" align="right" style="padding:26px 40px;font-size:13px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:#56607D">' . esc_html__( 'New article', 'leiho' ) . '</td></tr></table>';
		$img  = '' !== $item['image'] ? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td style="padding:0 20px"><a href="' . esc_url( $item['url'] ) . '"><img class="hero" src="' . esc_url( $item['image'] ) . '" width="560" alt="" style="display:block;width:100%;max-width:560px;height:300px;object-fit:cover;border:0;border-radius:22px"></a></td></tr></table>' : '';
		$chip = array_filter( array( $item['label'], $item['date'] ) );
		$body = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td class="pad" style="padding:30px 40px 36px">'
			. ( $chip ? '<span style="display:inline-block;padding:6px 14px;border-radius:999px;background:' . esc_attr( $item['tint'] ) . ';color:' . esc_attr( $item['color'] ) . ';font-size:14px;font-weight:700">' . esc_html( implode( ' · ', $chip ) ) . '</span>' : '' )
			. '<h1 class="lt h1" style="margin:16px 0 14px;font-weight:400;font-size:38px;line-height:1.08;letter-spacing:-0.02em">' . esc_html( $item['title'] ) . '</h1>'
			. ( '' !== $item['excerpt'] ? '<p style="margin:0 0 24px;font-size:18px;line-height:1.55;color:#56607D">' . esc_html( $item['excerpt'] ) . '</p>' : '' )
			. self::button( $item['url'], __( 'Read the article', 'leiho' ), $s['accent'] )
			. '</td></tr></table>';
		$events = (array) apply_filters( 'leiho_newsletter_events', array(), time() );
		$agenda = $events ? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td style="padding:0 20px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td style="padding:24px 20px 14px;background:' . esc_attr( $s['page'] ) . ';border-radius:22px">' . self::events_block( array_slice( $events, 0, 2 ), __( 'Upcoming events', 'leiho' ) ) . '</td></tr></table></td></tr></table>' : '';
		$sign = self::signature();
		return self::layout( $top . $img . $body . $agenda . $sign, $item['title'], $item['title'] );
	}

	/**
	 * @return string
	 */
	private static function signature() {
		$s    = self::settings();
		$site = self::site_name();
		/* translators: %s: site name. */
		$who = '' !== $s['signature'] ? $s['signature'] : sprintf( __( 'The %s team', 'leiho' ), $site );
		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td class="pad" style="padding:30px 40px 34px;font-size:17px;line-height:1.5">' . esc_html__( 'See you soon,', 'leiho' ) . '<br><strong>' . esc_html( $who ) . '</strong></td></tr></table>';
	}

	/**
	 * Mail B : récap de la semaine, en cartes.
	 *
	 * @param array $data Contenu (recap_data()).
	 * @return string
	 */
	public static function render_recap( array $data ) {
		$s     = self::settings();
		$site  = self::site_name();
		$tint2 = '#12A19A';
		$head  = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td class="pad" style="background:' . esc_attr( $s['accent'] ) . ';color:#FFFFFF;padding:30px 40px 34px">'
			. ( '' !== $s['logo_light'] ? '<img src="' . esc_url( $s['logo_light'] ) . '" width="140" alt="' . esc_attr( $site ) . '" style="display:block;width:140px;height:auto;border:0;margin:0 0 22px">' : '' )
			. '<span style="display:block;font-size:13px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#E6ECFA">' . esc_html( $data['period'] ) . '</span>'
			. '<h1 class="lt h1" style="margin:10px 0 12px;font-weight:400;font-size:42px;line-height:1.04;letter-spacing:-0.03em;color:#FFFFFF">' . esc_html( $data['subject'] ) . '</h1>'
			. ( '' !== trim( $data['intro'] ) ? '<p style="margin:0;font-size:17px;line-height:1.55;color:#E6ECFA">' . nl2br( esc_html( $data['intro'] ) ) . '</p>' : '' )
			. '</td></tr></table>';
		unset( $tint2 );

		$posts = $data['posts'];
		$html  = '';
		if ( $posts ) {
			$first = array_shift( $posts );
			$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td style="padding:30px 20px 6px">'
				. '<span style="display:block;padding:0 14px 12px;font-size:13px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#56607D">' . esc_html__( 'Featured', 'leiho' ) . '</span>'
				. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#FFFFFF;border-radius:24px"><tr><td style="padding:14px">'
				. ( '' !== $first['image'] ? '<a href="' . esc_url( $first['url'] ) . '"><img class="hero" src="' . esc_url( $first['image'] ) . '" width="532" alt="" style="display:block;width:100%;height:250px;object-fit:cover;border:0;border-radius:18px"></a>' : '' )
				. '<div style="padding:14px 4px 6px">' . self::label_line( $first )
				. '<a href="' . esc_url( $first['url'] ) . '" class="lt" style="display:block;margin:8px 0;font-size:28px;line-height:1.12;color:' . esc_attr( $s['ink'] ) . ';text-decoration:none">' . esc_html( $first['title'] ) . '</a>'
				. ( '' !== $first['excerpt'] ? '<span style="display:block;font-size:16px;line-height:1.5;color:#56607D">' . esc_html( self::cut( $first['excerpt'], 140 ) ) . '</span>' : '' )
				. '<a href="' . esc_url( $first['url'] ) . '" style="display:inline-block;margin-top:10px;font-size:16px;font-weight:700;color:' . esc_attr( $s['accent'] ) . ';text-decoration:none">' . esc_html__( 'Read the article', 'leiho' ) . ' &rarr;</a></div>'
				. '</td></tr></table></td></tr></table>';
		}
		if ( $posts ) {
			$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td style="padding:22px 20px 6px">'
				. '<span style="display:block;padding:0 14px 12px;font-size:13px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#56607D">' . esc_html__( 'Also this week', 'leiho' ) . '</span>'
				. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">';
			foreach ( array_chunk( $posts, 2 ) as $pair ) {
				$html .= '<tr>';
				foreach ( $pair as $i => $p ) {
					$html .= '<td class="col" width="50%" valign="top" style="width:50%;padding:0 ' . ( 0 === $i ? '7px' : '0' ) . ' 14px ' . ( 0 === $i ? '0' : '7px' ) . '"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#FFFFFF;border-radius:22px"><tr><td style="padding:12px 12px 18px">'
						. ( '' !== $p['image'] ? '<a href="' . esc_url( $p['url'] ) . '"><img src="' . esc_url( $p['image'] ) . '" width="250" alt="" style="display:block;width:100%;height:150px;object-fit:cover;border:0;border-radius:16px"></a>' : '' )
						. '<div style="padding:10px 4px 0">' . self::label_line( $p, 13 )
						. '<a href="' . esc_url( $p['url'] ) . '" class="lt" style="display:block;margin:6px 0;font-size:20px;line-height:1.15;color:' . esc_attr( $s['ink'] ) . ';text-decoration:none">' . esc_html( $p['title'] ) . '</a>'
						. ( '' !== $p['excerpt'] ? '<span style="display:block;font-size:14px;line-height:1.45;color:#56607D">' . esc_html( self::cut( $p['excerpt'], 90 ) ) . '</span>' : '' )
						. '</div></td></tr></table></td>';
				}
				if ( 1 === count( $pair ) ) {
					$html .= '<td class="col" width="50%" style="width:50%;padding:0 0 14px 7px"></td>';
				}
				$html .= '</tr>';
			}
			$html .= '</table></td></tr></table>';
		}
		if ( $data['events'] ) {
			$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td style="padding:22px 34px 6px">' . self::events_block( $data['events'], __( 'Coming up', 'leiho' ) ) . '</td></tr></table>';
		}
		if ( $data['news'] ) {
			$n     = $data['news'];
			$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td style="padding:22px 20px 6px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#EDF5D6;border-radius:24px"><tr><td style="padding:26px 28px">'
				. '<span style="display:inline-block;padding:6px 14px;border-radius:999px;background:#FFFFFF;color:#50700F;font-size:13px;font-weight:700;letter-spacing:.04em;text-transform:uppercase">' . esc_html__( 'What is new', 'leiho' ) . '</span>'
				. '<span class="lt" style="display:block;margin:12px 0 8px;font-size:26px;line-height:1.12">' . esc_html( $n['title'] ) . '</span>'
				. ( '' !== $n['text'] ? '<span style="display:block;margin:0 0 16px;font-size:16px;line-height:1.5;color:#3A4A1A">' . nl2br( esc_html( $n['text'] ) ) . '</span>' : '' )
				. ( '' !== $n['url'] ? self::button( $n['url'], $n['button'], $s['ink'] ) : '' )
				. '</td></tr></table></td></tr></table>';
		}
		return self::layout( $head . $html . self::signature(), $data['subject'], $data['subject'] );
	}

	/**
	 * Carte simple : logo, titre, texte, bouton (opt-in, bienvenue).
	 *
	 * @param string $kicker Surtitre.
	 * @param string $title  Titre.
	 * @param string $text   Texte.
	 * @param string $url    Lien du bouton.
	 * @param string $label  Bouton.
	 * @param string $note   Petite ligne sous le bouton.
	 * @return string
	 */
	private static function card( $kicker, $title, $text, $url, $label, $note = '' ) {
		$s    = self::settings();
		$site = self::site_name();
		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td class="pad" style="padding:26px 40px">'
			. ( '' !== $s['logo'] ? '<img src="' . esc_url( $s['logo'] ) . '" width="150" alt="' . esc_attr( $site ) . '" style="display:block;width:150px;height:auto;border:0">' : '<strong class="lt" style="font-size:22px">' . esc_html( $site ) . '</strong>' )
			. '</td><td class="pad" align="right" style="padding:26px 40px;font-size:13px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:#56607D">' . esc_html( $kicker ) . '</td></tr></table>'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td class="pad" style="padding:6px 40px 40px">'
			. '<h1 class="lt h1" style="margin:0 0 14px;font-weight:400;font-size:36px;line-height:1.08;letter-spacing:-0.02em">' . esc_html( $title ) . '</h1>'
			. '<p style="margin:0 0 24px;font-size:18px;line-height:1.55;color:#56607D">' . nl2br( esc_html( $text ) ) . '</p>'
			. self::button( $url, $label, $s['accent'] )
			. ( '' !== $note ? '<p style="margin:18px 0 0;font-size:14px;line-height:1.5;color:#56607D">' . esc_html( $note ) . '</p>' : '' )
			. '</td></tr></table>';
	}

	/**
	 * @param string $url Lien de confirmation.
	 * @return string
	 */
	public static function render_optin( $url ) {
		$site = self::site_name();
		/* translators: %s: site name. */
		$title = __( 'One click to confirm', 'leiho' );
		$html  = self::card(
			__( 'Newsletter', 'leiho' ),
			$title,
			/* translators: %s: site name. */
			sprintf( __( 'Hello! You asked to receive the newsletter of %s. To be sure it is really you, confirm your address with the button below.', 'leiho' ), $site ),
			$url,
			__( 'I confirm my subscription', 'leiho' ),
			__( 'The link is valid for 7 days.', 'leiho' )
		);
		return self::layout( $html . self::signature(), $title, $title, false );
	}

	/**
	 * @param string $url Lien de confirmation.
	 * @return string
	 */
	public static function text_optin( $url ) {
		/* translators: %s: site name. */
		return sprintf( __( 'Hello! You asked to receive the newsletter of %s. To be sure it is really you, confirm your address with the button below.', 'leiho' ), self::site_name() ) . "\n\n" . __( 'I confirm my subscription', 'leiho' ) . ' : ' . $url . "\n\n" . __( 'If you did not ask for this, ignore this e-mail: without confirmation, the address is not added and is deleted within 7 days.', 'leiho' ) . "\n";
	}

	/**
	 * @return string
	 */
	public static function welcome_subject() {
		/* translators: %s: site name. */
		return sprintf( __( 'Welcome to the newsletter of %s', 'leiho' ), self::site_name() );
	}

	/**
	 * Ce que l'inscrit va recevoir, d'après les réglages.
	 *
	 * @return string
	 */
	private static function welcome_text() {
		$s    = self::settings();
		$days = array( __( 'Sunday', 'leiho' ), __( 'Monday', 'leiho' ), __( 'Tuesday', 'leiho' ), __( 'Wednesday', 'leiho' ), __( 'Thursday', 'leiho' ), __( 'Friday', 'leiho' ), __( 'Saturday', 'leiho' ) );
		/* translators: %s: site name. */
		$text = sprintf( __( 'Your subscription is confirmed. Thank you for following %s!', 'leiho' ), self::site_name() );
		if ( $s['recap_on'] ) {
			/* translators: 1: weekday, 2: hour. */
			$text .= "\n" . sprintf( __( 'Every %1$s around %2$s, you will receive the recap of the week: the new articles and the upcoming events.', 'leiho' ), function_exists( 'mb_strtolower' ) ? mb_strtolower( $days[ (int) $s['recap_day'] ] ) : strtolower( $days[ (int) $s['recap_day'] ] ), wp_date( (string) get_option( 'time_format', 'G:i' ), ( new DateTimeImmutable( 'today', wp_timezone() ) )->setTime( (int) $s['recap_hour'], 0 )->getTimestamp() ) );
		}
		return $text;
	}

	/**
	 * @return string
	 */
	public static function render_welcome() {
		$front = Leiho_Plugin::settings()['front_url'];
		$title = __( 'Welcome!', 'leiho' );
		$html  = self::card( __( 'Newsletter', 'leiho' ), $title, self::welcome_text(), '' !== $front ? $front : home_url( '/' ), __( 'Visit the website', 'leiho' ) );
		return self::layout( $html . self::signature(), self::welcome_subject(), $title );
	}

	/**
	 * @return string
	 */
	public static function text_welcome() {
		return self::welcome_text() . "\n\n--\n" . __( 'Unsubscribe', 'leiho' ) . ' : ' . self::PLACEHOLDER . "\n";
	}

	/**
	 * @param array $item Aperçu.
	 * @return string
	 */
	public static function text_post( array $item ) {
		return $item['title'] . "\n\n" . $item['excerpt'] . "\n\n" . __( 'Read the article', 'leiho' ) . ' : ' . $item['url'] . "\n\n--\n" . __( 'Unsubscribe', 'leiho' ) . ' : ' . self::PLACEHOLDER . "\n";
	}

	/**
	 * @param array $data Récap.
	 * @return string
	 */
	public static function text_recap( array $data ) {
		$lines = array( $data['subject'], $data['period'], '', $data['intro'], '' );
		foreach ( $data['posts'] as $p ) {
			$lines[] = '• ' . $p['title'] . ' — ' . $p['url'];
		}
		if ( $data['events'] ) {
			$lines[] = '';
			$lines[] = __( 'Coming up', 'leiho' );
			foreach ( $data['events'] as $e ) {
				$lines[] = '• ' . trim( ( $e['day'] ?? '' ) . ' ' . ( $e['month'] ?? '' ) ) . ' : ' . ( $e['title'] ?? '' ) . ( ! empty( $e['info'] ) ? ' (' . $e['info'] . ')' : '' );
			}
		}
		if ( $data['news'] ) {
			$lines[] = '';
			$lines[] = $data['news']['title'];
			$lines[] = $data['news']['text'];
			if ( '' !== $data['news']['url'] ) {
				$lines[] = $data['news']['url'];
			}
		}
		$lines[] = '';
		$lines[] = '--';
		$lines[] = __( 'Unsubscribe', 'leiho' ) . ' : ' . self::PLACEHOLDER;
		return implode( "\n", $lines ) . "\n";
	}

	/* ---------------------------------------------------------------------
	 * Envoi par lots
	 * ------------------------------------------------------------------- */

	/**
	 * @return array[]
	 */
	public static function campaigns() {
		$list = get_option( self::CAMPAIGNS, array() );
		return is_array( $list ) ? $list : array();
	}

	/**
	 * Met un envoi en file pour tous les inscrits (ou une liste d'adresses).
	 *
	 * @param string     $kind    post | recap | test.
	 * @param string     $subject Objet.
	 * @param string     $html    HTML.
	 * @param string     $text    Texte brut.
	 * @param int        $post_id Article.
	 * @param array|null $to      Adresses (test) ; null : les inscrits.
	 * @return string Identifiant de l'envoi.
	 */
	public static function enqueue( $kind, $subject, $html, $text, $post_id = 0, $to = null ) {
		$id = $kind . '-' . gmdate( 'YmdHis' ) . '-' . wp_generate_password( 4, false, false );
		update_option( 'leiho_nl_body_' . $id, array( 'html' => $html, 'text' => $text ), false );
		$list   = self::campaigns();
		$list[] = array(
			'id'      => $id,
			'kind'    => $kind,
			'subject' => $subject,
			'post'    => (int) $post_id,
			'created' => time(),
			'to'      => null === $to ? self::audience() : array_values( (array) $to ),
			'pos'     => 0,
			'sent'    => 0,
			'failed'  => 0,
			'done'    => false,
		);
		// Les plus anciens envois terminés s'effacent.
		while ( count( $list ) > self::KEEP && ! empty( $list[0]['done'] ) ) {
			array_shift( $list );
		}
		update_option( self::CAMPAIGNS, $list, false );
		if ( ! wp_next_scheduled( self::HOOK_BATCH ) ) {
			wp_schedule_single_event( time(), self::HOOK_BATCH );
		}
		return $id;
	}

	/**
	 * Cron : envoie le lot suivant du premier envoi pas terminé.
	 *
	 * @return void
	 */
	public static function process() {
		$list = self::campaigns();
		$s    = self::settings();
		foreach ( $list as $k => $c ) {
			if ( ! empty( $c['done'] ) ) {
				continue;
			}
			$body  = get_option( 'leiho_nl_body_' . $c['id'], array() );
			$slice = array_slice( (array) $c['to'], (int) $c['pos'], (int) $s['batch'] );
			foreach ( $slice as $recipient ) {
				$ok = is_array( $body ) && isset( $body['html'] ) ? self::deliver( $recipient, $c['subject'], $body['html'], $body['text'] ) : false;
				$list[ $k ]['sent']   += $ok ? 1 : 0;
				$list[ $k ]['failed'] += $ok ? 0 : 1;
				$list[ $k ]['pos']++;
			}
			if ( $list[ $k ]['pos'] >= count( (array) $c['to'] ) ) {
				$list[ $k ]['done'] = true;
				$list[ $k ]['to']   = array(); // Liste d'adresses inutile une fois fini.
				delete_option( 'leiho_nl_body_' . $c['id'] );
			}
			update_option( self::CAMPAIGNS, $list, false );
			break;
		}
		foreach ( $list as $c ) {
			if ( empty( $c['done'] ) ) {
				wp_schedule_single_event( time() + self::BATCH_GAP, self::HOOK_BATCH );
				break;
			}
		}
	}

	/**
	 * Un e-mail : un inscrit (identifiant) ou une adresse (test).
	 *
	 * @param int|string $recipient Inscrit ou adresse.
	 * @param string     $subject   Objet.
	 * @param string     $html      HTML.
	 * @param string     $text      Texte brut.
	 * @return bool
	 */
	public static function deliver( $recipient, $subject, $html, $text ) {
		if ( is_numeric( $recipient ) ) {
			$id = (int) $recipient;
			if ( self::POST_TYPE !== get_post_type( $id ) || 'private' !== get_post_status( $id ) ) {
				return true; // Désinscrit entre-temps : rien à envoyer, pas un échec.
			}
			$to    = (string) get_the_title( $id );
			$token = (string) get_post_meta( $id, '_leiho_token', true );
			$unsub = '' !== $token ? self::unsubscribe_url( $token ) : '';
		} else {
			$to    = (string) $recipient;
			$unsub = Leiho_Plugin::settings()['front_url'];
		}
		return self::send( $to, $subject, $html, $text, $unsub, is_numeric( $recipient ) );
	}

	/**
	 * Envoi d'un e-mail HTML avec sa version texte.
	 *
	 * @param string $to      Adresse.
	 * @param string $subject Objet.
	 * @param string $html    HTML.
	 * @param string $text    Texte brut.
	 * @param string $unsub   Lien de désinscription.
	 * @param bool   $list    E-mail de liste (en-têtes de désinscription).
	 * @return bool
	 */
	public static function send( $to, $subject, $html, $text, $unsub, $list = false ) {
		if ( ! is_email( $to ) ) {
			return false;
		}
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( $list && '' !== $unsub ) {
			$headers[] = 'List-Unsubscribe: <' . esc_url_raw( $unsub ) . '>';
			$headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
		}
		self::$alt = str_replace( self::PLACEHOLDER, $unsub, $text );
		add_action( 'phpmailer_init', array( __CLASS__, 'alt_body' ) );
		$ok = (bool) wp_mail( $to, $subject, str_replace( self::PLACEHOLDER, esc_url( $unsub ), $html ), $headers );
		remove_action( 'phpmailer_init', array( __CLASS__, 'alt_body' ) );
		self::$alt = null;
		return $ok;
	}

	/**
	 * Version texte du message (lecteurs d'écran, messageries en texte).
	 *
	 * @param PHPMailer\PHPMailer\PHPMailer $mailer PHPMailer.
	 * @return void
	 */
	public static function alt_body( $mailer ) {
		if ( null !== self::$alt ) {
			$mailer->AltBody = self::$alt; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer.
		}
	}

	/* ---------------------------------------------------------------------
	 * Écran (onglet Newsletter de Formulaires)
	 * ------------------------------------------------------------------- */

	/**
	 * Dernier article (pour l'aperçu du mail A).
	 *
	 * @return WP_Post|null
	 */
	private static function sample_post() {
		$posts = get_posts(
			array(
				'post_type'      => (array) self::settings()['post_types'],
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);
		return $posts ? $posts[0] : null;
	}

	/**
	 * Aperçu dans un nouvel onglet.
	 *
	 * @return void
	 */
	public static function handle_preview() {
		if ( ! Leiho_Roles::can_view( 'forms' ) ) {
			wp_die( esc_html__( 'Access denied.', 'leiho' ) );
		}
		check_admin_referer( 'leiho_newsletter_preview' );
		$kind = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : 'recap';
		$html = self::preview_html( $kind );
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		echo str_replace( self::PLACEHOLDER, '#', $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Gabarit échappé.
		exit;
	}

	/**
	 * @param string $kind post | recap.
	 * @return string
	 */
	public static function preview_html( $kind ) {
		if ( 'optin' === $kind ) {
			return self::render_optin( '#' );
		}
		if ( 'welcome' === $kind ) {
			return self::render_welcome();
		}
		if ( 'post' === $kind ) {
			$post = self::sample_post();
			return $post ? self::render_post( self::item( $post ) ) : self::layout( '<p style="padding:40px">' . esc_html__( 'No article yet.', 'leiho' ) . '</p>', '', '' );
		}
		return self::render_recap( self::preview_recap() );
	}

	/**
	 * Récap d'aperçu : s'il n'y a rien cette semaine, les derniers articles.
	 *
	 * @return array
	 */
	private static function preview_recap() {
		$data = self::recap_data();
		if ( ! $data['posts'] ) {
			$data['posts'] = array_map(
				array( __CLASS__, 'item' ),
				get_posts(
					array(
						'post_type'      => (array) self::settings()['post_types'],
						'post_status'    => 'publish',
						'posts_per_page' => 5,
						'no_found_rows'  => true,
					)
				)
			);
		}
		return $data;
	}

	/**
	 * Envoi d'essai à l'utilisateur connecté.
	 *
	 * @return void
	 */
	public static function handle_test() {
		if ( ! Leiho_Roles::can( 'manage_forms' ) ) {
			wp_die( esc_html__( 'Access denied.', 'leiho' ) );
		}
		check_admin_referer( 'leiho_newsletter_test' );
		$kind = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : 'recap';
		$to   = wp_get_current_user()->user_email;
		$test = '[' . __( 'Test', 'leiho' ) . '] ';
		if ( 'optin' === $kind ) {
			/* translators: %s: site name. */
			$ok = self::send( $to, $test . sprintf( __( 'Confirm your subscription to the newsletter of %s', 'leiho' ), self::site_name() ), self::render_optin( '#' ), self::text_optin( '#' ), '' );
		} elseif ( 'welcome' === $kind ) {
			$ok = self::deliver( $to, $test . self::welcome_subject(), self::render_welcome(), self::text_welcome() );
		} elseif ( 'post' === $kind ) {
			$post = self::sample_post();
			$item = $post ? self::item( $post ) : null;
			$ok   = $item && self::deliver( $to, '[' . __( 'Test', 'leiho' ) . '] ' . $item['title'], self::render_post( $item ), self::text_post( $item ) );
		} else {
			$data = self::preview_recap();
			$ok   = self::deliver( $to, '[' . __( 'Test', 'leiho' ) . '] ' . $data['subject'], self::render_recap( $data ), self::text_recap( $data ) );
		}
		set_transient(
			'leiho_nl_notice_' . get_current_user_id(),
			array(
				'ok'      => (bool) $ok,
				/* translators: %s: e-mail address. */
				'message' => $ok ? sprintf( __( 'Test sent to %s.', 'leiho' ), $to ) : __( 'The test could not be sent. Check the E-mail sending tab.', 'leiho' ),
			),
			300
		);
		wp_safe_redirect( Leiho_App::url( 'forms', array( 'tab' => 'newsletter' ) ) );
		exit;
	}

	/**
	 * Récap envoyé tout de suite.
	 *
	 * @return void
	 */
	public static function handle_send_recap() {
		if ( ! Leiho_Roles::can( 'manage_forms' ) ) {
			wp_die( esc_html__( 'Access denied.', 'leiho' ) );
		}
		check_admin_referer( 'leiho_newsletter_send_recap' );
		$ok = self::settings()['on'] && self::count() && self::send_recap();
		set_transient(
			'leiho_nl_notice_' . get_current_user_id(),
			array(
				'ok'      => (bool) $ok,
				'message' => $ok ? __( 'The recap is being sent to the subscribers.', 'leiho' ) : __( 'Nothing was sent: the newsletter is off, there are no subscribers, or there is nothing new this week.', 'leiho' ),
			),
			300
		);
		wp_safe_redirect( Leiho_App::url( 'forms', array( 'tab' => 'newsletter' ) ) );
		exit;
	}

	/**
	 * @return void
	 */
	public static function handle_save() {
		if ( ! Leiho_Roles::can( 'manage_forms' ) ) {
			wp_die( esc_html__( 'Access denied.', 'leiho' ) );
		}
		check_admin_referer( 'leiho_newsletter_save' );
		$input = isset( $_POST['leiho_newsletter'] ) && is_array( $_POST['leiho_newsletter'] ) ? wp_unslash( $_POST['leiho_newsletter'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nettoyé par sanitize().
		update_option( self::OPTION, self::sanitize( $input ), false );
		self::ensure_schedule( true );
		wp_safe_redirect( Leiho_App::url( 'forms', array( 'tab' => 'newsletter', 'leiho_saved' => '1' ) ) );
		exit;
	}

	/**
	 * @return void
	 */
	public static function handle_remove() {
		if ( ! Leiho_Roles::can( 'delete_messages' ) ) {
			wp_die( esc_html__( 'Access denied.', 'leiho' ) );
		}
		$id = isset( $_POST['subscriber'] ) ? absint( $_POST['subscriber'] ) : 0;
		check_admin_referer( 'leiho_newsletter_remove_' . $id );
		self::remove( $id );
		wp_safe_redirect( Leiho_App::url( 'forms', array( 'tab' => 'newsletter' ) ) );
		exit;
	}

	/**
	 * Import d'une liste (CSV ou adresses collées) : la première adresse
	 * valide de chaque ligne, quelle que soit la colonne.
	 *
	 * @param string $text Contenu.
	 * @return array{added:int,known:int,invalid:int}
	 */
	public static function import( $text ) {
		$out   = array(
			'added'   => 0,
			'known'   => 0,
			'invalid' => 0,
		);
		$text  = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $text );
		$lines = preg_split( '/\r\n|\r|\n/', $text );
		foreach ( array_slice( $lines, 0, self::IMPORT_MAX ) as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			if ( ! preg_match( '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $line, $m ) || ! is_email( $m[0] ) ) {
				// Ligne d'en-tête (« email;nom ») ou adresse invalide.
				$out['invalid'] += false === stripos( $line, 'mail' ) ? 1 : 0;
				continue;
			}
			if ( self::find( strtolower( $m[0] ) ) ) {
				$out['known']++;
			} elseif ( self::subscribe( $m[0], 'import', true ) ) {
				$out['added']++;
			} else {
				$out['invalid']++;
			}
		}
		return $out;
	}

	/**
	 * @return void
	 */
	public static function handle_import() {
		if ( ! Leiho_Roles::can( 'manage_forms' ) ) {
			wp_die( esc_html__( 'Access denied.', 'leiho' ) );
		}
		check_admin_referer( 'leiho_newsletter_import' );
		$text = isset( $_POST['leiho_paste'] ) ? (string) wp_unslash( $_POST['leiho_paste'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Seules les adresses valides sont gardées.
		if ( ! empty( $_FILES['leiho_csv']['tmp_name'] ) && is_uploaded_file( $_FILES['leiho_csv']['tmp_name'] ) && (int) $_FILES['leiho_csv']['size'] <= 2 * MB_IN_BYTES ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$text .= "\n" . (string) file_get_contents( $_FILES['leiho_csv']['tmp_name'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		if ( empty( $_POST['leiho_consent'] ) ) {
			$notice = array(
				'ok'      => false,
				'message' => __( 'Nothing was imported: confirm that these people agreed to receive the newsletter.', 'leiho' ),
			);
		} else {
			$r      = self::import( $text );
			$notice = array(
				'ok'      => $r['added'] > 0 || $r['known'] > 0,
				/* translators: 1: added, 2: already on the list, 3: ignored lines. */
				'message' => sprintf( __( 'Import: %1$d added, %2$d already on the list, %3$d lines ignored.', 'leiho' ), $r['added'], $r['known'], $r['invalid'] ),
			);
		}
		set_transient( 'leiho_nl_notice_' . get_current_user_id(), $notice, 300 );
		wp_safe_redirect( Leiho_App::url( 'forms', array( 'tab' => 'newsletter' ) ) );
		exit;
	}

	/**
	 * Liste des inscrits en CSV.
	 *
	 * @return void
	 */
	public static function handle_export() {
		if ( ! Leiho_Roles::can( 'manage_forms' ) ) {
			wp_die( esc_html__( 'Access denied.', 'leiho' ) );
		}
		check_admin_referer( 'leiho_newsletter_export' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="newsletter-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Excel lit l'UTF-8.
		fputcsv( $out, array( 'email', 'date', 'source' ), ';' );
		foreach ( self::subscribers( -1 ) as $sub ) {
			fputcsv( $out, array( $sub['email'], $sub['date'], $sub['source'] ), ';' );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Onglet Newsletter.
	 *
	 * @return void
	 */
	public static function render_admin() {
		$s      = self::settings();
		$manage = Leiho_Roles::can( 'manage_forms' );
		$count  = self::count();
		$next   = wp_next_scheduled( self::HOOK_RECAP );
		$notice = get_transient( 'leiho_nl_notice_' . get_current_user_id() );
		delete_transient( 'leiho_nl_notice_' . get_current_user_id() );
		$days   = array( __( 'Sunday', 'leiho' ), __( 'Monday', 'leiho' ), __( 'Tuesday', 'leiho' ), __( 'Wednesday', 'leiho' ), __( 'Thursday', 'leiho' ), __( 'Friday', 'leiho' ), __( 'Saturday', 'leiho' ) );
		$forms  = Leiho_Forms::config()['forms'];
		$prev   = static function ( $kind ) {
			return wp_nonce_url( admin_url( 'admin-post.php?action=leiho_newsletter_preview&kind=' . $kind ), 'leiho_newsletter_preview' );
		};
		?>
		<?php if ( is_array( $notice ) ) : ?>
			<div class="leiho-notice leiho-notice--<?php echo $notice['ok'] ? 'ok' : 'error'; ?>" role="<?php echo $notice['ok'] ? 'status' : 'alert'; ?>">
				<span class="leiho-dot leiho-dot--<?php echo $notice['ok'] ? 'ok' : 'error'; ?>"></span>
				<strong><?php echo esc_html( $notice['message'] ); ?></strong>
			</div>
		<?php endif; ?>

		<div class="leiho-card leiho-mailsum">
			<div class="leiho-mailsum__status">
				<span class="leiho-dot leiho-dot--<?php echo $s['on'] ? 'ok' : 'warn'; ?>" aria-hidden="true"></span>
				<div>
					<strong>
						<?php
						if ( ! $s['on'] ) {
							esc_html_e( 'The newsletter is off: subscriptions are collected, nothing is sent.', 'leiho' );
						} elseif ( $next ) {
							/* translators: %s: date and time. */
							echo esc_html( sprintf( __( 'Next recap: %s.', 'leiho' ), wp_date( 'l j F, G:i', $next ) ) );
						} else {
							esc_html_e( 'The weekly recap is off. Articles are sent when you tick the box in the editor.', 'leiho' );
						}
						?>
					</strong>
					<p class="leiho-muted"><?php esc_html_e( 'A recap with no new article, no upcoming event and nothing new is not sent.', 'leiho' ); ?></p>
				</div>
			</div>
			<dl class="leiho-mailsum__stats">
				<div><dt><?php esc_html_e( 'Subscribers', 'leiho' ); ?></dt><dd><?php echo esc_html( number_format_i18n( $count ) ); ?></dd></div>
				<div><dt><?php esc_html_e( 'Waiting for confirmation', 'leiho' ); ?></dt><dd><?php echo esc_html( number_format_i18n( self::count_pending() ) ); ?></dd></div>
				<?php $sent = 0; foreach ( self::campaigns() as $c ) { $sent += 'test' === $c['kind'] ? 0 : (int) $c['sent']; } ?>
				<div><dt><?php esc_html_e( 'E-mails sent', 'leiho' ); ?></dt><dd><?php echo esc_html( number_format_i18n( $sent ) ); ?></dd></div>
			</dl>
			<p style="display:flex;flex-wrap:wrap;gap:8px;margin:0">
				<a class="leiho-btn leiho-btn--quiet leiho-btn--small" target="_blank" rel="noopener" href="<?php echo esc_url( $prev( 'recap' ) ); ?>"><?php esc_html_e( 'Preview the recap', 'leiho' ); ?></a>
				<a class="leiho-btn leiho-btn--quiet leiho-btn--small" target="_blank" rel="noopener" href="<?php echo esc_url( $prev( 'post' ) ); ?>"><?php esc_html_e( 'Preview the article e-mail', 'leiho' ); ?></a>
				<a class="leiho-btn leiho-btn--quiet leiho-btn--small" target="_blank" rel="noopener" href="<?php echo esc_url( $prev( 'optin' ) ); ?>"><?php esc_html_e( 'Preview the confirmation request', 'leiho' ); ?></a>
				<a class="leiho-btn leiho-btn--quiet leiho-btn--small" target="_blank" rel="noopener" href="<?php echo esc_url( $prev( 'welcome' ) ); ?>"><?php esc_html_e( 'Preview the welcome e-mail', 'leiho' ); ?></a>
			</p>
			<?php if ( $manage ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;flex-wrap:wrap;gap:8px;margin:0">
					<input type="hidden" name="action" value="leiho_newsletter_test">
					<?php wp_nonce_field( 'leiho_newsletter_test' ); ?>
					<button type="submit" name="kind" value="recap" class="leiho-btn leiho-btn--quiet leiho-btn--small"><?php esc_html_e( 'Send me the recap', 'leiho' ); ?></button>
					<button type="submit" name="kind" value="post" class="leiho-btn leiho-btn--quiet leiho-btn--small"><?php esc_html_e( 'Send me the article e-mail', 'leiho' ); ?></button>
					<button type="submit" name="kind" value="optin" class="leiho-btn leiho-btn--quiet leiho-btn--small"><?php esc_html_e( 'Send me the confirmation request', 'leiho' ); ?></button>
					<button type="submit" name="kind" value="welcome" class="leiho-btn leiho-btn--quiet leiho-btn--small"><?php esc_html_e( 'Send me the welcome e-mail', 'leiho' ); ?></button>
				</form>
				<?php if ( $s['on'] && $count ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( sprintf( /* translators: %d: number of subscribers. */ _n( 'Send this week\'s recap to %d subscriber now?', 'Send this week\'s recap to %d subscribers now?', $count, 'leiho' ), $count ) ) ); ?>)" style="margin:0">
						<input type="hidden" name="action" value="leiho_newsletter_send_recap">
						<?php wp_nonce_field( 'leiho_newsletter_send_recap' ); ?>
						<button type="submit" class="leiho-btn leiho-btn--small"><?php esc_html_e( 'Send the recap now', 'leiho' ); ?></button>
					</form>
				<?php endif; ?>
			<?php endif; ?>
		</div>

		<?php $campaigns = array_reverse( array_filter( self::campaigns(), static function ( $c ) { return 'test' !== $c['kind']; } ) ); ?>
		<?php if ( $campaigns ) : ?>
			<h2 class="leiho-heading"><?php esc_html_e( 'Last sends', 'leiho' ); ?></h2>
			<div class="leiho-card leiho-card--flush">
				<table class="leiho-table">
					<tbody>
						<?php foreach ( array_slice( $campaigns, 0, 10 ) as $c ) : ?>
							<tr>
								<td><?php echo esc_html( wp_date( 'j M, G:i', (int) $c['created'] ) ); ?></td>
								<td><?php echo esc_html( 'recap' === $c['kind'] ? __( 'Recap', 'leiho' ) : __( 'Article', 'leiho' ) ); ?> · <?php echo esc_html( $c['subject'] ); ?></td>
								<td>
									<?php
									if ( empty( $c['done'] ) ) {
										/* translators: 1: e-mails sent, 2: total. */
										echo esc_html( sprintf( __( 'Sending: %1$d / %2$d', 'leiho' ), (int) $c['pos'], count( (array) $c['to'] ) ) );
									} else {
										/* translators: %d: number of e-mails. */
										echo esc_html( sprintf( _n( '%d sent', '%d sent', (int) $c['sent'], 'leiho' ), (int) $c['sent'] ) );
										if ( $c['failed'] ) {
											/* translators: %d: number of e-mails. */
											echo ' · ' . esc_html( sprintf( _n( '%d failed', '%d failed', (int) $c['failed'], 'leiho' ), (int) $c['failed'] ) );
										}
									}
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>

		<?php if ( $manage ) : ?>
			<h2 class="leiho-heading"><?php esc_html_e( 'Settings', 'leiho' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="leiho-card">
				<input type="hidden" name="action" value="leiho_newsletter_save">
				<?php wp_nonce_field( 'leiho_newsletter_save' ); ?>
				<?php
				$row = static function ( $label, $html, $help = '', $for = '' ) {
					echo '<div class="leiho-row">' . ( '' !== $for ? '<label for="' . esc_attr( $for ) . '">' . esc_html( $label ) . '</label>' : '<span class="leiho-row__label">' . esc_html( $label ) . '</span>' ) . '<div class="leiho-checks">' . $html . ( '' !== $help ? '<span class="leiho-help">' . esc_html( $help ) . '</span>' : '' ) . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Champs échappés ci-dessous.
				};
				$input = static function ( $key, $value, $type = 'text' ) {
					return '<input type="' . esc_attr( $type ) . '" id="leiho_nl_' . esc_attr( $key ) . '" name="leiho_newsletter[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $value ) . '" class="regular-text">';
				};
				$area = static function ( $key, $value ) {
					return '<textarea id="leiho_nl_' . esc_attr( $key ) . '" name="leiho_newsletter[' . esc_attr( $key ) . ']" rows="3" class="large-text">' . esc_textarea( (string) $value ) . '</textarea>';
				};
				$check = static function ( $key, $on, $label ) {
					return '<label class="leiho-inline-check"><input type="checkbox" name="leiho_newsletter[' . esc_attr( $key ) . ']" value="1" ' . checked( $on, true, false ) . '> ' . esc_html( $label ) . '</label>';
				};

				$row( __( 'Newsletter', 'leiho' ), $check( 'on', $s['on'], __( 'Send e-mails to subscribers', 'leiho' ) ), __( 'Off: subscriptions are still collected.', 'leiho' ) );

				$options = '';
				foreach ( $forms as $form ) {
					$options .= '<option value="' . esc_attr( $form['id'] ) . '" ' . selected( $s['form'], $form['id'], false ) . '>' . esc_html( $form['label'] . ' (' . $form['id'] . ')' ) . '</option>';
				}
				if ( ! isset( $forms[ $s['form'] ] ) ) {
					$options .= '<option value="' . esc_attr( $s['form'] ) . '" selected>' . esc_html( $s['form'] ) . '</option>';
				}
				$row( __( 'Double opt-in', 'leiho' ), $check( 'double_optin', $s['double_optin'], __( 'Ask new subscribers to confirm their address by e-mail', 'leiho' ) ), __( 'Recommended: only confirmed addresses receive the newsletter; the others are deleted after 7 days. A welcome e-mail follows the confirmation.', 'leiho' ) );
				$row( __( 'Subscription form', 'leiho' ), '<select id="leiho_nl_form" name="leiho_newsletter[form]">' . $options . '</select>', __( 'Each message received by this form adds its e-mail address to the list.', 'leiho' ), 'leiho_nl_form' );

				$types = '';
				foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
					if ( 'attachment' === $type->name ) {
						continue;
					}
					$types .= '<label class="leiho-inline-check"><input type="checkbox" name="leiho_newsletter[post_types][]" value="' . esc_attr( $type->name ) . '" ' . checked( in_array( $type->name, (array) $s['post_types'], true ), true, false ) . '> ' . esc_html( $type->labels->name ) . '</label>';
				}
				$row( __( 'Content sent', 'leiho' ), $types, __( 'These entries get a "Send to subscribers" switch in the editor and appear in the recap.', 'leiho' ) );
				$row( __( 'Delay after publishing', 'leiho' ), $input( 'delay', $s['delay'], 'number' ), __( 'Minutes, so the site is rebuilt before the e-mail leaves.', 'leiho' ), 'leiho_nl_delay' );

				$day = '<select name="leiho_newsletter[recap_day]">';
				foreach ( $days as $i => $name ) {
					$day .= '<option value="' . (int) $i . '" ' . selected( (int) $s['recap_day'], $i, false ) . '>' . esc_html( $name ) . '</option>';
				}
				$day .= '</select> <select name="leiho_newsletter[recap_hour]">';
				for ( $h = 0; $h < 24; $h++ ) {
					$day .= '<option value="' . (int) $h . '" ' . selected( (int) $s['recap_hour'], $h, false ) . '>' . esc_html( sprintf( '%02d:00', $h ) ) . '</option>';
				}
				$day .= '</select>';
				$row( __( 'Weekly recap', 'leiho' ), $check( 'recap_on', $s['recap_on'], __( 'Send the recap of the week', 'leiho' ) ) . $day );
				$row( __( 'Recap introduction', 'leiho' ), $area( 'intro', $s['intro'] ), '', 'leiho_nl_intro' );
				$row( __( 'What is new', 'leiho' ), $input( 'news_title', $s['news_title'] ) . $area( 'news_text', $s['news_text'] ) . $input( 'news_url', $s['news_url'], 'url' ) . $input( 'news_button', $s['news_button'] ), __( 'Title, text, link and button. Shown in the next recap only, then cleared.', 'leiho' ), 'leiho_nl_news_title' );
				$row( __( 'Short name', 'leiho' ), $input( 'name', $s['name'] ), __( 'Used in the e-mails ("This week at …"). Empty: the site name.', 'leiho' ), 'leiho_nl_name' );
				$row( __( 'Signature', 'leiho' ), $input( 'signature', $s['signature'] ), '', 'leiho_nl_signature' );
				$row( __( 'Footer', 'leiho' ), $area( 'footer', $s['footer'] ), __( 'Name and postal address of the sender.', 'leiho' ), 'leiho_nl_footer' );
				$row( __( 'Logo', 'leiho' ), $input( 'logo', $s['logo'], 'url' ) . $input( 'logo_light', $s['logo_light'], 'url' ), __( 'Image addresses: the logo on a light background, then the logo on a dark background.', 'leiho' ), 'leiho_nl_logo' );
				$row( __( 'Colors', 'leiho' ), $input( 'accent', $s['accent'] ) . $input( 'ink', $s['ink'] ) . $input( 'paper', $s['paper'] ) . $input( 'page', $s['page'] ), __( 'Accent, text, card and background (#RRGGBB).', 'leiho' ), 'leiho_nl_accent' );
				$row( __( 'Fonts', 'leiho' ), $input( 'title_font', $s['title_font'] ) . $input( 'title_font_url', $s['title_font_url'], 'url' ) . $input( 'text_font', $s['text_font'] ), __( 'Title font, its .woff2 file (optional, shown by Apple Mail), text font.', 'leiho' ), 'leiho_nl_title_font' );
				$row( __( 'E-mails per batch', 'leiho' ), $input( 'batch', $s['batch'], 'number' ), __( 'One batch a minute, to stay within the limits of the sending account.', 'leiho' ), 'leiho_nl_batch' );
				?>
				<p><button type="submit" class="leiho-btn"><?php esc_html_e( 'Save', 'leiho' ); ?></button></p>
			</form>
		<?php endif; ?>

		<h2 class="leiho-heading"><?php esc_html_e( 'Subscribers', 'leiho' ); ?></h2>
		<?php if ( $manage ) : ?>
			<details class="leiho-acc">
				<summary><span class="leiho-acc__title"><strong><?php esc_html_e( 'Import or export', 'leiho' ); ?></strong></span></summary>
				<div class="leiho-acc__body">
					<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="leiho_newsletter_import">
						<?php wp_nonce_field( 'leiho_newsletter_import' ); ?>
						<div class="leiho-row">
							<label for="leiho_csv"><?php esc_html_e( 'CSV file', 'leiho' ); ?></label>
							<div class="leiho-checks">
								<input type="file" id="leiho_csv" name="leiho_csv" accept=".csv,.txt,text/csv,text/plain">
								<span class="leiho-help"><?php esc_html_e( 'Any CSV (Excel, Google Sheets, another newsletter tool): the e-mail address is found on each line, whatever the column. 2 MB at most.', 'leiho' ); ?></span>
							</div>
						</div>
						<div class="leiho-row">
							<label for="leiho_paste"><?php esc_html_e( 'Or paste addresses', 'leiho' ); ?></label>
							<div class="leiho-checks"><textarea id="leiho_paste" name="leiho_paste" rows="4" class="large-text" placeholder="ada@example.org"></textarea></div>
						</div>
						<div class="leiho-row">
							<span class="leiho-row__label"><?php esc_html_e( 'Consent', 'leiho' ); ?></span>
							<div class="leiho-checks">
								<label class="leiho-inline-check"><input type="checkbox" name="leiho_consent" value="1" required> <?php esc_html_e( 'These people agreed to receive this newsletter', 'leiho' ); ?></label>
								<span class="leiho-help"><?php esc_html_e( 'Required by the GDPR. Every e-mail has an unsubscribe link.', 'leiho' ); ?></span>
							</div>
						</div>
						<p><button type="submit" class="leiho-btn leiho-btn--small"><?php esc_html_e( 'Import', 'leiho' ); ?></button>
						<a class="leiho-btn leiho-btn--quiet leiho-btn--small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=leiho_newsletter_export' ), 'leiho_newsletter_export' ) ); ?>"><?php esc_html_e( 'Export the list (CSV)', 'leiho' ); ?></a></p>
					</form>
				</div>
			</details>
		<?php endif; ?>
		<div class="leiho-card leiho-card--flush">
			<?php $subs = self::subscribers( 500 ); ?>
			<?php if ( ! $subs ) : ?>
				<div class="leiho-empty"><p><?php esc_html_e( 'No subscribers yet.', 'leiho' ); ?></p></div>
			<?php else : ?>
				<table class="leiho-table">
					<tbody>
						<?php foreach ( $subs as $sub ) : ?>
							<tr>
								<td><?php echo esc_html( $sub['email'] ); ?></td>
								<td><?php echo esc_html( mysql2date( get_option( 'date_format' ), $sub['date'] ) ); ?></td>
								<td>
									<?php if ( Leiho_Roles::can( 'delete_messages' ) ) : ?>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Remove this address from the list?', 'leiho' ) ) ); ?>)" style="margin:0">
											<input type="hidden" name="action" value="leiho_newsletter_remove">
											<input type="hidden" name="subscriber" value="<?php echo esc_attr( (string) $sub['id'] ); ?>">
											<?php wp_nonce_field( 'leiho_newsletter_remove_' . $sub['id'] ); ?>
											<button type="submit" class="leiho-btn leiho-btn--quiet leiho-btn--small"><?php esc_html_e( 'Remove', 'leiho' ); ?></button>
										</form>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Données personnelles (Outils › Exporter / Effacer)
	 * ------------------------------------------------------------------- */

	public static function register_exporter( $exporters ) {
		$exporters['leiho-newsletter'] = array(
			'exporter_friendly_name' => __( 'Newsletter subscription', 'leiho' ),
			'callback'               => array( __CLASS__, 'export_personal_data' ),
		);
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['leiho-newsletter'] = array(
			'eraser_friendly_name' => __( 'Newsletter subscription', 'leiho' ),
			'callback'             => array( __CLASS__, 'erase_personal_data' ),
		);
		return $erasers;
	}

	public static function export_personal_data( $email, $page = 1 ) {
		$id   = self::find( $email );
		$data = array();
		if ( $id ) {
			$data[] = array(
				'group_id'    => 'leiho-newsletter',
				'group_label' => __( 'Newsletter subscription', 'leiho' ),
				'item_id'     => 'leiho-subscriber-' . $id,
				'data'        => array(
					array(
						'name'  => __( 'E-mail', 'leiho' ),
						'value' => get_the_title( $id ),
					),
					array(
						'name'  => __( 'Date', 'leiho' ),
						'value' => get_post_field( 'post_date', $id ),
					),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	public static function erase_personal_data( $email, $page = 1 ) {
		$id = self::find( $email );
		return array(
			'items_removed'  => $id ? self::remove( $id ) : false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
