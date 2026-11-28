<?php
defined( 'ABSPATH' ) || exit;

/**
 * Republie le site quand une date d'un champ est passée.
 *
 * Un événement qui se termine, une offre qui expire : la date est dans un
 * champ (ACF, SCF, JetEngine, Leiho Collections), aucun statut ne change, donc
 * rien ne déclenche de build. Un front statique continuerait d'afficher
 * l'événement comme à venir.
 *
 * À chaque enregistrement d'un contenu publié, Leiho relève les dates à venir
 * de ses champs (conteneurs compris) et programme un passage du cron juste
 * après chacune. Ce passage publie le site comme un contenu programmé : tout
 * de suite, sans délai de calme (avec la publication automatique ; sinon le
 * changement est seulement signalé comme non publié).
 *
 * Une date seule (sans heure) est passée à minuit, à la fin de ce jour, dans
 * le fuseau du site.
 */
class Leiho_Date_Rebuild {

	/** Événement cron : args ( post_id, timestamp ). */
	const HOOK = 'leiho_date_passed';

	/** Méta : timestamps programmés pour ce contenu (pour les retirer ensuite). */
	const META = '_leiho_date_events';

	/** Dates programmées au plus, par contenu (les plus proches). */
	const MAX_PER_POST = 20;

	/** Horizon : une date plus lointaine sera reprise au prochain enregistrement. */
	const HORIZON = 2 * YEAR_IN_SECONDS;

	/** Marge après la date, pour que le front la voie bien passée. */
	const MARGIN = 60;

	/** @var array<int,true> Contenus à relire en fin de requête. */
	private static $queue = array();

	/** @var bool Passage du cron déclenché par une date. */
	private static $running = false;

	/**
	 * @return void
	 */
	public static function init() {
		add_action( 'leiho_content_changed', array( __CLASS__, 'queue' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ), 10, 2 );
		add_action( 'before_delete_post', array( __CLASS__, 'clear' ) );
	}

	/**
	 * Désactivable : add_filter( 'leiho_rebuild_on_dates', '__return_false' ).
	 *
	 * @return bool
	 */
	public static function enabled() {
		/**
		 * Republier le site quand une date d'un champ est passée.
		 *
		 * @param bool $enabled Oui par défaut.
		 */
		return (bool) apply_filters( 'leiho_rebuild_on_dates', true );
	}

	/**
	 * Note le contenu ; les dates sont relues une fois, en fin de requête,
	 * quand toutes les métas sont écrites (ACF enregistre après save_post).
	 *
	 * @param int $post_id Contenu modifié.
	 * @return void
	 */
	public static function queue( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || self::$running ) {
			return;
		}
		if ( ! self::$queue ) {
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 5 );
		}
		self::$queue[ $post_id ] = true;
	}

	/**
	 * @return void
	 */
	public static function flush() {
		$ids         = array_keys( self::$queue );
		self::$queue = array();
		foreach ( $ids as $post_id ) {
			self::sync( $post_id );
		}
	}

	/**
	 * Programme les dates à venir d'un contenu, retire celles qui n'y sont plus.
	 *
	 * @param int $post_id Contenu.
	 * @return int[] Timestamps programmés.
	 */
	public static function sync( $post_id ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );
		$times   = array();
		if ( self::enabled() && $post && 'publish' === $post->post_status ) {
			$times = self::upcoming( self::field_dates( $post_id ), time() );
		}

		$old = get_post_meta( $post_id, self::META, true );
		foreach ( is_array( $old ) ? $old : array() as $time ) {
			if ( ! in_array( (int) $time, $times, true ) ) {
				wp_unschedule_event( (int) $time + self::MARGIN, self::HOOK, array( $post_id, (int) $time ) );
			}
		}
		foreach ( $times as $time ) {
			$args = array( $post_id, $time );
			if ( ! wp_next_scheduled( self::HOOK, $args ) ) {
				wp_schedule_single_event( $time + self::MARGIN, self::HOOK, $args );
			}
		}

		if ( $times ) {
			update_post_meta( $post_id, self::META, $times );
		} else {
			delete_post_meta( $post_id, self::META );
		}
		return $times;
	}

	/**
	 * Contenu supprimé : plus rien à programmer.
	 *
	 * @param int $post_id Contenu.
	 * @return void
	 */
	public static function clear( $post_id ) {
		$old = get_post_meta( (int) $post_id, self::META, true );
		foreach ( is_array( $old ) ? $old : array() as $time ) {
			wp_unschedule_event( (int) $time + self::MARGIN, self::HOOK, array( (int) $post_id, (int) $time ) );
		}
	}

	/**
	 * Une date est passée : le contenu servi change sans que rien ne bouge
	 * dans WordPress. On publie comme pour un contenu programmé.
	 *
	 * @param int $post_id Contenu.
	 * @param int $time    Date passée.
	 * @return void
	 */
	public static function run( $post_id, $time = 0 ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );
		$left    = array_values( array_diff( array_map( 'intval', (array) get_post_meta( $post_id, self::META, true ) ), array( (int) $time ) ) );
		if ( $left ) {
			update_post_meta( $post_id, self::META, $left );
		} else {
			delete_post_meta( $post_id, self::META );
		}
		if ( ! self::enabled() || ! $post || 'publish' !== $post->post_status ) {
			return;
		}
		self::$running = true;
		Leiho_Content::invalidate();
		Leiho_Deploy_Manager::date_passed();
		self::$running = false;
	}

	/**
	 * Timestamps à programmer : à venir, sous l'horizon, les plus proches d'abord.
	 *
	 * @param int[] $times Dates relevées.
	 * @param int   $now   Maintenant.
	 * @return int[]
	 */
	public static function upcoming( $times, $now ) {
		$out = array();
		foreach ( $times as $time ) {
			$time = (int) $time;
			if ( $time > $now && $time <= $now + self::HORIZON ) {
				$out[ $time ] = $time;
			}
		}
		sort( $out );
		return array_slice( array_values( $out ), 0, self::MAX_PER_POST );
	}

	/**
	 * Dates des champs d'un contenu, toutes sources confondues.
	 *
	 * @param int $post_id Contenu.
	 * @return int[]
	 */
	public static function field_dates( $post_id ) {
		$times = array();
		foreach ( Leiho_Plugin::instance()->adapters() as $adapter ) {
			foreach ( (array) $adapter->get_schema( $post_id ) as $group ) {
				$fields = isset( $group['fields'] ) ? (array) $group['fields'] : array();
				foreach ( $fields as $field ) {
					self::collect( $field, isset( $field['value'] ) ? $field['value'] : null, $times );
				}
			}
		}
		/**
		 * Dates après lesquelles republier le site, pour un contenu.
		 *
		 * @param int[] $times   Timestamps relevés dans les champs.
		 * @param int   $post_id Contenu.
		 */
		return array_map( 'intval', (array) apply_filters( 'leiho_rebuild_dates', $times, (int) $post_id ) );
	}

	/**
	 * Parcourt un champ du schéma et ses sous-champs.
	 *
	 * @param array $field Champ normalisé (cf. Leiho_Adapter_Interface).
	 * @param mixed $value Sa valeur.
	 * @param int[] $times Dates relevées (sortie).
	 * @return void
	 */
	private static function collect( $field, $value, &$times ) {
		$type = isset( $field['type'] ) ? $field['type'] : '';
		switch ( $type ) {
			case 'date_picker':
			case 'date_time_picker':
				$time = self::to_time( $value, 'date_picker' === $type );
				if ( $time ) {
					$times[] = $time;
				}
				return;

			case 'group':
			case 'clone':
				self::collect_row( isset( $field['sub_fields'] ) ? $field['sub_fields'] : array(), $value, $times );
				return;

			case 'repeater':
				foreach ( is_array( $value ) ? $value : array() as $row ) {
					self::collect_row( isset( $field['sub_fields'] ) ? $field['sub_fields'] : array(), $row, $times );
				}
				return;

			case 'flexible_content':
				$layouts = array();
				foreach ( (array) ( isset( $field['layouts'] ) ? $field['layouts'] : array() ) as $layout ) {
					$layouts[ $layout['name'] ] = isset( $layout['sub_fields'] ) ? $layout['sub_fields'] : array();
				}
				foreach ( is_array( $value ) ? $value : array() as $row ) {
					$name = is_array( $row ) && isset( $row['_layout'] ) ? $row['_layout'] : '';
					if ( isset( $layouts[ $name ] ) ) {
						self::collect_row( $layouts[ $name ], $row, $times );
					}
				}
				return;
		}
	}

	/**
	 * @param array $subs  Sous-champs.
	 * @param mixed $row   Valeurs indexées par nom de sous-champ.
	 * @param int[] $times Dates relevées (sortie).
	 * @return void
	 */
	private static function collect_row( $subs, $row, &$times ) {
		if ( ! is_array( $row ) ) {
			return;
		}
		foreach ( (array) $subs as $sub ) {
			$name = isset( $sub['path'] ) ? $sub['path'] : '';
			if ( '' !== $name && array_key_exists( $name, $row ) ) {
				self::collect( $sub, $row[ $name ], $times );
			}
		}
	}

	/**
	 * Valeur de date → moment où elle est passée.
	 *
	 * Formats stockés : Ymd (ACF), Y-m-d (Collections), Y-m-d H:i:s, ou un
	 * timestamp. Heure du site, comme ACF. Une date seule est passée à la fin
	 * de ce jour.
	 *
	 * @param mixed $value    Valeur.
	 * @param bool  $day_only Champ date sans heure.
	 * @return int 0 si illisible.
	 */
	public static function to_time( $value, $day_only ) {
		if ( is_int( $value ) || ( is_string( $value ) && preg_match( '/^\d{10}$/', $value ) ) ) {
			$time = (int) $value;
			if ( $day_only ) {
				$day  = new DateTimeImmutable( '@' . $time );
				$day  = $day->setTimezone( wp_timezone() )->setTime( 0, 0 );
				$time = $day->modify( '+1 day' )->getTimestamp();
			}
			return $time;
		}
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return 0;
		}
		if ( preg_match( '/^(\d{4})-?(\d{2})-?(\d{2})$/', $value, $m ) ) {
			$date = DateTimeImmutable::createFromFormat( '!Y-m-d', "{$m[1]}-{$m[2]}-{$m[3]}", wp_timezone() );
			return $date ? $date->modify( '+1 day' )->getTimestamp() : 0;
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $value ) ) {
			$date = date_create_immutable( str_replace( 'T', ' ', $value ), wp_timezone() );
			return $date ? $date->getTimestamp() : 0;
		}
		return 0;
	}
}
