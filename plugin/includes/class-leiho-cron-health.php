<?php
defined( 'ABSPATH' ) || exit;

/**
 * Le cron de WordPress tourne-t-il ?
 *
 * WP-Cron ne tourne que quand quelqu'un charge WordPress. Sur un site
 * headless, presque personne ne le fait : un article programmé, une date de
 * fin, une alerte attendent la prochaine visite de wp-admin. Leiho note
 * chaque passage du cron et prévient l'administrateur quand des tâches sont
 * en retard, avec la ligne à ajouter au cron de l'hébergeur.
 */
class Leiho_Cron_Health {

	/** Option : dernier passage du cron (timestamp). */
	const OPTION_SEEN = 'leiho_cron_seen';

	/** Retard toléré avant de prévenir. */
	const LATE_AFTER = HOUR_IN_SECONDS;

	/** Un article programmé en retard de plus que ça est « manqué ». */
	const MISSED_AFTER = 15 * MINUTE_IN_SECONDS;

	/** Où la documentation explique le vrai cron. */
	const DOCS_URL = 'https://github.com/pixelersagency/leiho#scheduled-posts-and-a-real-cron';

	/**
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'note_run' ), 1 );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
	}

	/**
	 * Note le passage du cron (au plus une écriture par minute).
	 *
	 * @return void
	 */
	public static function note_run() {
		if ( ! wp_doing_cron() ) {
			return;
		}
		$seen = (int) get_option( self::OPTION_SEEN, 0 );
		if ( time() - $seen >= MINUTE_IN_SECONDS ) {
			update_option( self::OPTION_SEEN, time(), false );
		}
	}

	/**
	 * État du cron.
	 *
	 * @return array{late:bool,seen:int,overdue:int,missed:int,disabled:bool}
	 *   overdue : date de la plus vieille tâche en retard (0 : aucune) ;
	 *   missed  : articles programmés dont la date est passée.
	 */
	public static function status() {
		$now     = time();
		$overdue = 0;
		$crons   = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		foreach ( is_array( $crons ) ? $crons : array() as $time => $hooks ) {
			if ( (int) $time < $now - self::LATE_AFTER ) {
				$overdue = $overdue ? min( $overdue, (int) $time ) : (int) $time;
			}
		}
		$missed = self::missed_posts( $now );
		$seen   = (int) get_option( self::OPTION_SEEN, 0 );
		// Une tâche en retard ne suffit pas : une visite peut lancer le cron à
		// l'instant. Il faut aussi qu'il ne soit pas passé depuis longtemps.
		$quiet = ! $seen || $seen < $now - self::LATE_AFTER;
		return array(
			'late'     => ( $missed > 0 || $overdue > 0 ) && $quiet,
			'seen'     => $seen,
			'overdue'  => $overdue,
			'missed'   => $missed,
			'disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
		);
	}

	/**
	 * Articles programmés dont l'heure est passée depuis plus de 15 minutes.
	 *
	 * @param int $now Maintenant.
	 * @return int
	 */
	public static function missed_posts( $now ) {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'future' AND post_date_gmt < %s",
				gmdate( 'Y-m-d H:i:s', $now - self::MISSED_AFTER )
			)
		);
	}

	/**
	 * Explication courte, pour wp-admin et l'accueil de Leiho.
	 *
	 * @param array $status Cf. status().
	 * @return string
	 */
	public static function message( $status ) {
		if ( $status['missed'] > 0 ) {
			$text = sprintf(
				/* translators: %d: number of posts. */
				_n( '%d scheduled post is late: WordPress has not run its scheduled tasks.', '%d scheduled posts are late: WordPress has not run its scheduled tasks.', $status['missed'], 'leiho' ),
				$status['missed']
			);
		} elseif ( $status['seen'] ) {
			/* translators: %s: relative time (e.g. 3 hours). */
			$text = sprintf( __( 'WordPress has not run its scheduled tasks for %s.', 'leiho' ), human_time_diff( $status['seen'] ) );
		} else {
			$text = __( 'WordPress is not running its scheduled tasks.', 'leiho' );
		}
		$text .= ' ' . ( $status['disabled']
			? __( 'WP-Cron is turned off in wp-config.php and nothing calls it: add a cron job on your host.', 'leiho' )
			: __( 'On a headless site nobody loads WordPress, so scheduled posts, dates in fields and alerts wait. Add a cron job on your host.', 'leiho' ) );
		return $text;
	}

	/**
	 * Lignes à ajouter au cron de l'hébergeur.
	 *
	 * @return string[]
	 */
	public static function cron_lines() {
		return array(
			'*/5 * * * * cd ' . untrailingslashit( ABSPATH ) . ' && wp cron event run --due-now --quiet',
			'*/5 * * * * curl -s ' . site_url( 'wp-cron.php?doing_wp_cron' ) . ' > /dev/null',
		);
	}

	/**
	 * Avertissement dans wp-admin (l'application Leiho a le sien, à l'accueil).
	 *
	 * @return void
	 */
	public static function admin_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$status = self::status();
		if ( ! $status['late'] ) {
			return;
		}
		$lines = self::cron_lines();
		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s</p><p>%3$s</p><p><code>%4$s</code></p><p>%5$s</p><p><code>%6$s</code></p><p><a href="%7$s" target="_blank" rel="noopener">%8$s</a></p></div>',
			esc_html__( 'Leiho:', 'leiho' ),
			esc_html( self::message( $status ) ),
			esc_html__( 'With WP-CLI (works behind a password or a firewall):', 'leiho' ),
			esc_html( $lines[0] ),
			esc_html__( 'Without WP-CLI:', 'leiho' ),
			esc_html( $lines[1] ),
			esc_url( self::DOCS_URL ),
			esc_html__( 'How to set up a real cron', 'leiho' )
		);
	}
}
