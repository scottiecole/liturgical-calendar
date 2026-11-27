<?php
/**
 * Plugin Name:       Catholic Liturgical Calendar (US)
 * Plugin URI:        https://thecatholiccommunity.com/liturgical-calendar/
 * Description:       Shows today's celebration and a monthly liturgical calendar for the Dioceses of the United States, using the Liturgical Calendar API. Shortcodes: [liturgical_calendar], [litcal_today], [litcal_info], [litcal_month].
 * Version:           1.3.1
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            The Catholic Community
 * Author URI:        https://thecatholiccommunity.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       litcal-us
 *
 * Data source: Liturgical Calendar API (https://litcal.johnromanodorazio.com/), Apache-2.0.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LitCal_US {

	const VERSION       = '1.3.1';
	const API_BASE      = 'https://litcal.johnromanodorazio.com/api/v5';
	const NATION        = 'US';
	const CACHE_TTL     = WEEK_IN_SECONDS;      // fresh copy at most once a week per year
	const FAIL_TTL      = 15 * MINUTE_IN_SECONDS; // back off this long after a failed fetch
	const PAGE_OPTION   = 'litcal_us_page_id';
	const MONTH_PARAM   = 'litcal_m';

	/** Liturgical color => [background, text]. */
	private static $colors = array(
		'green'  => array( '#2e7d32', '#ffffff' ),
		'purple' => array( '#5e2a84', '#ffffff' ),
		'violet' => array( '#5e2a84', '#ffffff' ),
		'white'  => array( '#ddd3b8', '#3a3a3a' ),
		'red'    => array( '#b71c1c', '#ffffff' ),
		'rose'   => array( '#e48aac', '#3a1a28' ),
		'black'  => array( '#222222', '#ffffff' ),
		'gold'   => array( '#c9a227', '#2b2200' ),
	);

	public static function init() {
		add_shortcode( 'liturgical_calendar', array( __CLASS__, 'sc_full' ) );
		add_shortcode( 'litcal_today', array( __CLASS__, 'sc_today' ) );
		add_shortcode( 'litcal_month', array( __CLASS__, 'sc_month' ) );
		add_shortcode( 'litcal_info', array( __CLASS__, 'sc_info' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
	}

	/* ------------------------------------------------------------------
	 * Activation: create a draft page so it can be reviewed before publishing.
	 * ---------------------------------------------------------------- */

	public static function activate() {
		$existing = (int) get_option( self::PAGE_OPTION );
		if ( $existing && get_post( $existing ) ) {
			return;
		}
		$page_id = wp_insert_post(
			array(
				'post_title'   => 'Liturgical Calendar',
				'post_name'    => 'liturgical-calendar',
				'post_status'  => 'draft',
				'post_type'    => 'page',
				'post_content' => "<!-- wp:paragraph -->\n<p>The liturgical calendar for the Dioceses of the United States: today's celebration, the season and liturgical color, and links to the day's Mass readings from the USCCB.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:shortcode -->\n[liturgical_calendar]\n<!-- /wp:shortcode -->",
			),
			true
		);
		if ( ! is_wp_error( $page_id ) ) {
			update_option( self::PAGE_OPTION, (int) $page_id, false );
		}
	}

	/** Deactivation clears cached calendar data (the page is left alone). */
	public static function deactivate() {
		global $wpdb;
		$like = $wpdb->esc_like( 'litcal_us_' ) . '%';
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
		foreach ( (array) $names as $name ) {
			if ( self::PAGE_OPTION === $name ) {
				continue;
			}
			delete_option( $name );
		}
		$t_like = $wpdb->esc_like( '_transient_litcal_us_' ) . '%';
		$t_names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $t_like ) );
		foreach ( (array) $t_names as $name ) {
			delete_transient( substr( $name, strlen( '_transient_' ) ) );
		}
	}

	/* ------------------------------------------------------------------
	 * Data
	 * ---------------------------------------------------------------- */

	/**
	 * Events for a civil year, indexed by 'Y-m-d' => list of events (sorted, vigils removed).
	 * Returns null when no data is available at all.
	 */
	public static function get_year( $year ) {
		$year = (int) $year;
		$key  = 'litcal_us_v4_' . $year;

		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$backup_key = 'litcal_us_v4_backup_' . $year;

		// Recently failed: don't hammer the API, serve the last good copy if we have one.
		if ( get_transient( 'litcal_us_v4_fail_' . $year ) ) {
			$backup = get_option( $backup_key );
			return is_array( $backup ) ? $backup : null;
		}

		$fetched = self::fetch_year( $year );
		if ( is_array( $fetched ) ) {
			set_transient( $key, $fetched, self::CACHE_TTL );
			update_option( $backup_key, $fetched, false ); // non-autoloaded fallback copy
			return $fetched;
		}

		set_transient( 'litcal_us_v4_fail_' . $year, 1, self::FAIL_TTL );
		$backup = get_option( $backup_key );
		return is_array( $backup ) ? $backup : null;
	}

	private static function fetch_year( $year ) {
		$base = apply_filters( 'litcal_us_api_base', self::API_BASE );
		$url  = trailingslashit( $base ) . 'calendar/nation/' . rawurlencode( self::NATION ) . '/' . $year;
		$url  = add_query_arg( array( 'year_type' => 'CIVIL' ), $url );

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 15,
				'redirection'         => 2,
				'limit_response_size' => 4 * MB_IN_BYTES,
				'headers'             => array(
					'Accept'          => 'application/json',
					'Accept-Language' => 'en-US',
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['litcal'] ) || ! is_array( $data['litcal'] ) ) {
			return null;
		}

		return self::index_events( $data['litcal'], $year );
	}

	/** Normalize the API payload down to just what we render. */
	public static function index_events( array $events, $year ) {
		$days = array();
		foreach ( $events as $e ) {
			if ( ! is_array( $e ) || ! empty( $e['is_vigil_mass'] ) ) {
				continue;
			}
			$y = isset( $e['year'] ) ? (int) $e['year'] : 0;
			$m = isset( $e['month'] ) ? (int) $e['month'] : 0;
			$d = isset( $e['day'] ) ? (int) $e['day'] : 0;
			if ( $y !== (int) $year || ! checkdate( $m, $d, $y ) ) {
				continue;
			}
			$grade_label = '';
			if ( ! empty( $e['grade_display'] ) && is_string( $e['grade_display'] ) ) {
				$grade_label = $e['grade_display'];
			} elseif ( ! empty( $e['grade_lcl'] ) && is_string( $e['grade_lcl'] ) ) {
				$grade_label = $e['grade_lcl'];
			}
			$colors = array();
			if ( ! empty( $e['color'] ) && is_array( $e['color'] ) ) {
				foreach ( $e['color'] as $c ) {
					if ( is_string( $c ) ) {
						$colors[] = strtolower( $c );
					}
				}
			}
			$key  = isset( $e['event_key'] ) ? (string) $e['event_key'] : '';
			$name = isset( $e['name'] ) ? (string) $e['name'] : '';
			$name = trim( preg_replace( '/^\[\s*USA?\s*\]\s*/i', '', $name ) ); // whole calendar is US; drop the tag
			$is_sunday = 0 === (int) gmdate( 'w', gmmktime( 12, 0, 0, $m, $d, $y ) ) && false !== stripos( $name, 'Sunday' );
			if ( $is_sunday ) {
				$grade_label = 'Sunday';
			} elseif ( 'AllSouls' === $key ) {
				$grade_label = 'Commemoration';
			}
			$hdo        = ! empty( $e['holy_day_of_obligation'] );
			$hdo_lifted = false;
			if ( $hdo ) {
				$dow = (int) gmdate( 'w', gmmktime( 12, 0, 0, $m, $d, $y ) );
				$md  = sprintf( '%02d-%02d', $m, $d );
				// USCCB complementary norm: Jan 1, Aug 15 and Nov 1 are not obligatory when they fall on a Saturday or Monday.
				if ( in_array( $md, array( '01-01', '08-15', '11-01' ), true ) && ( 1 === $dow || 6 === $dow ) ) {
					$hdo_lifted = true;
				}
				// Immaculate Conception transferred off Dec 8 (Dec 8 on a Sunday of Advent): the obligation does not transfer.
				if ( false !== stripos( $name, 'Immaculate Conception' ) && '12-08' !== $md ) {
					$hdo_lifted = true;
				}
				if ( $hdo_lifted ) {
					$hdo = false;
				}
			}
			$days[ sprintf( '%04d-%02d-%02d', $y, $m, $d ) ][] = array(
				'key'     => $key,
				'sunday'  => $is_sunday,
				'name'    => $name,
				'grade'   => isset( $e['grade'] ) ? (int) $e['grade'] : 0,
				'glabel'  => (string) $grade_label,
				'colors'  => $colors,
				'season'  => isset( $e['liturgical_season_lcl'] ) ? (string) $e['liturgical_season_lcl'] : '',
				'cycle'   => isset( $e['liturgical_year'] ) ? (string) $e['liturgical_year'] : '',
				'skey'    => isset( $e['liturgical_season'] ) ? strtoupper( (string) $e['liturgical_season'] ) : '',
				'hdo'     => $hdo,
				'lifted'  => $hdo_lifted,
				'idx'     => isset( $e['event_idx'] ) ? (int) $e['event_idx'] : 0,
			);
		}
		foreach ( $days as &$list ) {
			usort(
				$list,
				function ( $a, $b ) {
					return ( $b['grade'] <=> $a['grade'] ) ?: ( $a['idx'] <=> $b['idx'] );
				}
			);
		}
		unset( $list );
		ksort( $days );
		return $days;
	}

	/**
	 * Split one day's events into the principal celebration and optional memorials.
	 * Optional memorials (grade 2) never become the principal celebration over the weekday.
	 */
	private static function split_day( array $events ) {
		$primary  = null;
		$optional = array();
		foreach ( $events as $e ) {
			if ( 2 === $e['grade'] ) {
				$optional[] = $e;
			} elseif ( null === $primary ) {
				$primary = $e;
			}
		}
		if ( null === $primary && $optional ) {
			$primary = array_shift( $optional );
		}
		return array( $primary, $optional );
	}

	/** [localized name, KEY] of the season on a day, walking back to the nearest event that carries one. */
	private static function season_info( array $days, $ymd ) {
		foreach ( isset( $days[ $ymd ] ) ? $days[ $ymd ] : array() as $e ) {
			if ( '' !== $e['season'] ) {
				return array( $e['season'], $e['skey'] );
			}
		}
		$found = array( '', '' );
		foreach ( $days as $k => $list ) {
			if ( $k > $ymd ) {
				break;
			}
			foreach ( $list as $e ) {
				if ( '' !== $e['season'] ) {
					$found = array( $e['season'], $e['skey'] );
					break;
				}
			}
		}
		return $found;
	}

	private static function season_for( array $days, $ymd ) {
		$info = self::season_info( $days, $ymd );
		return $info[0];
	}

	/** Short catechetical note for each season. Filterable: 'litcal_us_season_blurbs'. */
	private static function season_blurb( $skey ) {
		$blurbs = apply_filters(
			'litcal_us_season_blurbs',
			array(
				'ADVENT'         => 'Advent opens the Church’s year: four weeks of hopeful preparation for Christ’s coming, both at Christmas and at the end of time. Violet vestments signal watchful waiting; rose may be worn on the Third Sunday, Gaudete Sunday.',
				'CHRISTMAS'      => 'The Christmas season celebrates the Incarnation, God made man, from the Nativity of the Lord through the Baptism of the Lord. White and gold vestments express the joy of the season.',
				'LENT'           => 'Lent is forty days of prayer, fasting, and almsgiving that prepare the Church to celebrate Easter and renew our baptismal promises. Violet vestments mark this season of penance and conversion.',
				'EASTER_TRIDUUM' => 'The Sacred Paschal Triduum, from the Evening Mass of the Lord’s Supper on Holy Thursday through Easter Sunday, is the summit of the liturgical year: Christ’s Passion, death, and Resurrection celebrated as one great feast.',
				'EASTER'         => 'The fifty days from Easter Sunday to Pentecost are celebrated as one joyful feast of the Resurrection. The Alleluia returns, and white vestments are worn.',
				'ORDINARY_TIME'  => 'Ordinary Time takes its name from its numbered (“ordinal”) weeks, not from being ordinary. The Church walks through Christ’s life and teaching, and green vestments symbolize hope and growth.',
			)
		);
		return isset( $blurbs[ $skey ] ) ? $blurbs[ $skey ] : '';
	}

	/** Next season change within $window days of $ymd: [localized season name, 'Y-m-d'] or null. */
	private static function next_season_change( $ymd, $window = 21 ) {
		$year = (int) substr( $ymd, 0, 4 );
		$days = self::get_year( $year );
		if ( null === $days ) {
			return null;
		}
		$cur = self::season_info( $days, $ymd );
		$ts  = strtotime( $ymd . ' 12:00:00 UTC' );
		for ( $i = 1; $i <= $window; $i++ ) {
			$d = gmdate( 'Y-m-d', $ts + $i * DAY_IN_SECONDS );
			if ( (int) substr( $d, 0, 4 ) !== $year ) {
				break; // seasons never change between Dec 31 and Jan 1
			}
			if ( empty( $days[ $d ] ) ) {
				continue;
			}
			$info = self::season_info( $days, $d );
			if ( '' !== $info[1] && $info[1] !== $cur[1] ) {
				return array( $info[0], $d );
			}
		}
		return null;
	}

	/** Upcoming Holy Days of Obligation (today included), up to $limit, spanning into next year when needed. */
	private static function upcoming_hdos( $ymd, $limit = 3 ) {
		$out  = array();
		$year = (int) substr( $ymd, 0, 4 );
		foreach ( array( $year, $year + 1 ) as $y ) {
			$days = self::get_year( $y );
			if ( null === $days ) {
				continue;
			}
			foreach ( $days as $d => $list ) {
				if ( $d < $ymd ) {
					continue;
				}
				foreach ( $list as $e ) {
					if ( $e['hdo'] ) {
						$out[] = array( 'date' => $d, 'name' => self::short_name( $e['name'] ) );
						break;
					}
				}
				if ( count( $out ) >= $limit ) {
					return $out;
				}
			}
		}
		return $out;
	}

	/**
	 * US penitential discipline for a day: 'fast' (fast and abstinence), 'abstain' (abstinence), or ''.
	 * Ash Wednesday and Good Friday: fast + abstinence. Fridays of Lent: abstinence, unless a solemnity (c. 1251).
	 */
	private static function penance( $ymd, $primary, $skey ) {
		if ( ! $primary ) {
			return '';
		}
		$dow  = (int) gmdate( 'w', strtotime( $ymd . ' 12:00:00 UTC' ) );
		$name = $primary['name'];
		if ( 'AshWednesday' === $primary['key'] || false !== stripos( $name, 'Ash Wednesday' ) ) {
			return 'fast';
		}
		if ( 5 === $dow && ( 'GoodFri' === $primary['key'] || false !== stripos( $name, 'Good Friday' ) || false !== stripos( $name, 'Passion of the Lord' ) ) ) {
			return 'fast';
		}
		if ( 5 === $dow && 'LENT' === $skey && $primary['grade'] < 6 ) {
			return 'abstain';
		}
		return '';
	}

	/** Drop trailing titles such as ", Patronal feastday of the United States of America" for compact spots. */
	private static function short_name( $name ) {
		// "The Commemoration of ... (All Souls' Day)" -> "All Souls' Day"; "Friday of the Passion of the Lord (Good Friday)" -> "Good Friday".
		if ( preg_match( '/\(([^()]{3,40})\)\s*$/u', $name, $m ) ) {
			return trim( $m[1] );
		}
		return trim( preg_replace( '/,\s*Patronal\b.*$/iu', '', $name ) );
	}

	private static function penance_badge( $kind ) {
		if ( '' === $kind ) {
			return '';
		}
		$label = 'fast' === $kind ? 'Fast &amp; abstinence' : 'Abstinence';
		return '<span class="litcal-fast">' . self::icon( 'fish' ) . $label . '</span>';
	}

	private static function icon( $name ) {
		$icons = array(
			'fish' => '<svg class="litcal-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M2 12c2.4-3.4 5.7-5 9.2-5 3.6 0 6.5 1.8 8.3 4.2L22 9v6l-2.5-2.2C17.7 15.2 14.8 17 11.2 17 7.7 17 4.4 15.4 2 12zm6.5-.9a1 1 0 1 0 0-2 1 1 0 0 0 0 2z"/></svg>',
			'book' => '<svg class="litcal-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" d="M12 6.5C10.3 5 7.9 4.5 4 4.5v13c3.9 0 6.3.5 8 2m0-13c1.7-1.5 4.1-2 8-2v13c-3.9 0-6.3.5-8 2m0-13v13"/></svg>',
			'tap'  => '<svg class="litcal-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" d="M9 11V5.5a1.5 1.5 0 0 1 3 0V10m0-.5a1.5 1.5 0 0 1 3 0v1m0-.2a1.5 1.5 0 0 1 3 0V15a6 6 0 0 1-6 6h-.6a6 6 0 0 1-4.6-2.2L4.5 15.6a1.6 1.6 0 0 1 2.4-2.1L9 15.5"/></svg>',
		);
		return isset( $icons[ $name ] ) ? $icons[ $name ] : '';
	}

	public static function readings_url( $ymd ) {
		$ts = strtotime( $ymd . ' 12:00:00 UTC' );
		return 'https://bible.usccb.org/bible/readings/' . gmdate( 'mdy', $ts ) . '.cfm';
	}

	/* ------------------------------------------------------------------
	 * Rendering
	 * ---------------------------------------------------------------- */

	public static function register_assets() {
		wp_register_style( 'litcal-us', false, array(), self::VERSION );
		wp_add_inline_style( 'litcal-us', self::css() );
	}

	private static function enqueue() {
		if ( ! wp_style_is( 'litcal-us', 'registered' ) ) {
			self::register_assets();
		}
		wp_enqueue_style( 'litcal-us' );
	}

	public static function sc_full( $atts = array() ) {
		return '<div lang="en" class="litcal-wrap">' . self::today_html() . self::month_html() . self::info_html() . '</div>';
	}

	public static function sc_info( $atts = array() ) {
		return '<div lang="en" class="litcal-wrap">' . self::info_html() . '</div>';
	}

	public static function sc_today( $atts = array() ) {
		return '<div lang="en" class="litcal-wrap litcal-wrap--today">' . self::today_html() . '</div>';
	}

	public static function sc_month( $atts = array() ) {
		return '<div lang="en" class="litcal-wrap">' . self::month_html() . '</div>';
	}

	private static function today_html() {
		self::enqueue();
		$ymd  = wp_date( 'Y-m-d' );
		$days = self::get_year( (int) substr( $ymd, 0, 4 ) );
		if ( null === $days ) {
			return self::unavailable();
		}
		list( $primary, $optional ) = self::split_day( isset( $days[ $ymd ] ) ? $days[ $ymd ] : array() );
		list( $season, $skey ) = self::season_info( $days, $ymd );
		$color  = ( $primary && $primary['colors'] ) ? $primary['colors'][0] : 'green';
		list( $bg ) = self::color( $color );
		$ts = strtotime( $ymd . ' 12:00:00 UTC' );
		$penance = self::penance( $ymd, $primary, $skey );

		ob_start();
		?>
		<section class="litcal litcal-today" style="--litcal-c:<?php echo esc_attr( $bg ); ?>" aria-labelledby="litcal-today-title">
			<p class="litcal-today__eyebrow">
				<span><?php echo esc_html( gmdate( 'l, F j, Y', $ts ) ); ?></span>
				<?php if ( $season ) : ?>
					<span class="litcal-dot" aria-hidden="true">&middot;</span><span><?php echo esc_html( $season ); ?></span>
				<?php endif; ?>
			</p>
			<h2 id="litcal-today-title" class="litcal-today__name"><?php echo esc_html( $primary ? $primary['name'] : 'Weekday' ); ?></h2>
			<p class="litcal-today__meta">
				<?php if ( $primary && $primary['glabel'] ) : ?>
					<span class="litcal-pill"><?php echo esc_html( $primary['glabel'] ); ?></span>
				<?php endif; ?>
				<span class="litcal-pill"><span class="litcal-swatch" style="background:<?php echo esc_attr( $bg ); ?>"></span><?php echo esc_html( ucfirst( $color ) ); ?></span>
				<?php if ( $primary && $primary['cycle'] ) : ?>
					<span class="litcal-pill"><?php echo esc_html( $primary['cycle'] ); ?></span>
				<?php endif; ?>
				<?php if ( $primary && $primary['hdo'] ) : ?>
					<span class="litcal-hdo">Holy Day of Obligation</span>
				<?php endif; ?>
				<?php echo self::penance_badge( $penance ); // phpcs:ignore WordPress.Security.EscapeOutput -- static markup. ?>
			</p>
			<?php if ( $optional ) : ?>
				<p class="litcal-today__optional">
					Optional memorial<?php echo count( $optional ) > 1 ? 's' : ''; ?>:
					<em><?php echo esc_html( implode( '; ', wp_list_pluck( $optional, 'name' ) ) ); ?></em>
				</p>
			<?php endif; ?>
			<a class="litcal-btn" href="<?php echo esc_url( self::readings_url( $ymd ) ); ?>" target="_blank" rel="noopener">Read today's Mass readings &rarr;</a>
		</section>
		<?php
		return ob_get_clean();
	}

	private static function info_html() {
		self::enqueue();
		$ymd  = wp_date( 'Y-m-d' );
		$days = self::get_year( (int) substr( $ymd, 0, 4 ) );
		if ( null === $days ) {
			return '';
		}
		list( $season, $skey ) = self::season_info( $days, $ymd );
		$blurb  = self::season_blurb( $skey );
		$change = self::next_season_change( $ymd );
		$hdos   = self::upcoming_hdos( $ymd, 3 );

		ob_start();
		?>
		<div class="litcal litcal-info">
			<?php if ( $blurb ) : ?>
				<section class="litcal-panel" aria-labelledby="litcal-season-title">
					<h3 id="litcal-season-title" class="litcal-panel__title"><?php echo esc_html( $season ); ?></h3>
					<p class="litcal-panel__text"><?php echo esc_html( $blurb ); ?></p>
					<?php if ( $change ) : $cts = strtotime( $change[1] . ' 12:00:00 UTC' ); ?>
						<p class="litcal-panel__next">
							<strong><?php echo esc_html( $change[0] ); ?></strong> begins <?php echo esc_html( gmdate( 'l, F j', $cts ) ); ?>.
						</p>
					<?php endif; ?>
				</section>
			<?php endif; ?>
			<section class="litcal-panel" aria-labelledby="litcal-hdo-title">
				<h3 id="litcal-hdo-title" class="litcal-panel__title">Upcoming Holy Days of Obligation</h3>
				<?php if ( $hdos ) : ?>
					<ul class="litcal-hdo-list">
						<?php foreach ( $hdos as $h ) : $hts = strtotime( $h['date'] . ' 12:00:00 UTC' ); ?>
							<li>
								<span class="litcal-hdo-list__date">
									<span class="litcal-hdo-list__mon"><?php echo esc_html( gmdate( 'M', $hts ) ); ?></span>
									<span class="litcal-hdo-list__day"><?php echo esc_html( gmdate( 'j', $hts ) ); ?></span>
								</span>
								<span class="litcal-hdo-list__text">
									<span class="litcal-hdo-list__name"><?php echo esc_html( $h['name'] ); ?></span>
									<span class="litcal-hdo-list__when"><?php echo esc_html( gmdate( 'l, Y', $hts ) ); ?><?php echo $h['date'] === $ymd ? ' &middot; <strong>Today</strong>' : ''; ?></span>
								</span>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<p class="litcal-panel__text">No upcoming holy days found.</p>
				<?php endif; ?>
				<p class="litcal-panel__note">Every Sunday is also a day of obligation.</p>
			</section>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function month_html() {
		self::enqueue();
		$today     = wp_date( 'Y-m-d' );
		$this_year = (int) substr( $today, 0, 4 );
		list( $year, $month ) = self::requested_month( $today, $this_year );

		$days = self::get_year( $year );
		if ( null === $days ) {
			return self::unavailable();
		}

		$first      = gmmktime( 12, 0, 0, $month, 1, $year );
		$days_in    = (int) gmdate( 't', $first );
		$lead       = (int) gmdate( 'w', $first ); // 0 = Sunday
		$trail      = ( 7 - ( ( $lead + $days_in ) % 7 ) ) % 7;
		$prev       = self::shift_month( $year, $month, -1 );
		$next       = self::shift_month( $year, $month, 1 );
		$min_year   = $this_year - 1;
		$max_year   = $this_year + 2;
		$month_name = gmdate( 'F Y', $first );
		$is_current = ( sprintf( '%04d-%02d', $year, $month ) === substr( $today, 0, 7 ) );
		$season     = self::season_for( $days, sprintf( '%04d-%02d-15', $year, $month ) );

		ob_start();
		?>
		<section class="litcal litcal-month" id="litcal-month" aria-label="<?php echo esc_attr( 'Liturgical calendar, ' . $month_name ); ?>">
			<header class="litcal-month__head">
				<?php if ( $prev[0] >= $min_year ) : ?>
					<a class="litcal-nav" href="<?php echo esc_url( self::month_link( $prev ) ); ?>" aria-label="Previous month">&#8249;</a>
				<?php else : ?>
					<span class="litcal-nav is-off" aria-hidden="true">&#8249;</span>
				<?php endif; ?>
				<div class="litcal-month__titles">
					<h2 class="litcal-month__title"><?php echo esc_html( $month_name ); ?></h2>
					<?php if ( ! $is_current ) : ?>
						<a class="litcal-today-link" href="<?php echo esc_url( get_permalink() . '#litcal-month' ); ?>">Back to today</a>
					<?php endif; ?>
				</div>
				<?php if ( $next[0] <= $max_year ) : ?>
					<a class="litcal-nav" href="<?php echo esc_url( self::month_link( $next ) ); ?>" aria-label="Next month">&#8250;</a>
				<?php else : ?>
					<span class="litcal-nav is-off" aria-hidden="true">&#8250;</span>
				<?php endif; ?>
			</header>
			<p class="litcal-hint"><?php echo self::icon( 'tap' ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?>Tap or click any day to read that day's Mass readings.</p>
			<div class="litcal-grid" role="list">
				<?php foreach ( array( 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' ) as $dow ) : ?>
					<div class="litcal-dow" aria-hidden="true"><?php echo esc_html( $dow ); ?></div>
				<?php endforeach; ?>
				<?php for ( $i = 0; $i < $lead; $i++ ) : ?>
					<div class="litcal-cell is-pad" aria-hidden="true"></div>
				<?php endfor; ?>
				<?php
				for ( $d = 1; $d <= $days_in; $d++ ) :
					$ymd = sprintf( '%04d-%02d-%02d', $year, $month, $d );
					list( $primary, $optional ) = self::split_day( isset( $days[ $ymd ] ) ? $days[ $ymd ] : array() );
					$color   = ( $primary && $primary['colors'] ) ? $primary['colors'][0] : 'green';
					list( $bg ) = self::color( $color );
					$ts      = gmmktime( 12, 0, 0, $month, $d, $year );
					$show    = $primary && $primary['grade'] > 0; // plain weekdays stay quiet; the color bar shows the season
					$classes = 'litcal-cell';
					if ( $ymd === $today ) {
						$classes .= ' is-today';
					}
					if ( $primary && ( $primary['grade'] >= 4 || $primary['sunday'] ) ) {
						$classes .= ' is-major';
					}
					if ( ! $show && ! $optional ) {
						$classes .= ' is-plain';
					}
					$skey    = self::season_info( $days, $ymd )[1];
					$penance = self::penance( $ymd, $primary, $skey );
					if ( $penance ) {
						$classes = str_replace( ' is-plain', '', $classes );
					}
					$label = gmdate( 'l, F j', $ts ) . ': ' . ( $primary ? $primary['name'] : 'Weekday' ) . '. Mass readings (USCCB)';
					?>
					<div class="<?php echo esc_attr( $classes ); ?>" role="listitem" style="--litcal-c:<?php echo esc_attr( $bg ); ?>">
						<a class="litcal-cell__day" href="<?php echo esc_url( self::readings_url( $ymd ) ); ?>" target="_blank" rel="noopener" aria-label="<?php echo esc_attr( $label ); ?>">
							<span class="litcal-cell__num"><?php echo (int) $d; ?></span>
							<span class="litcal-cell__dow"><?php echo esc_html( gmdate( 'D', $ts ) ); ?></span>
							<?php if ( $ymd === $today ) : ?>
								<span class="litcal-cell__today">Today</span>
							<?php endif; ?>
							<span class="litcal-cell__book"><?php echo self::icon( 'book' ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?></span>
						</a>
						<?php if ( $show ) : ?>
							<span class="litcal-cell__name"><?php echo esc_html( self::short_name( $primary['name'] ) ); ?></span>
							<?php if ( $primary['glabel'] && ( $primary['grade'] >= 3 || 'Commemoration' === $primary['glabel'] ) && ! $primary['sunday'] ) : ?>
								<span class="litcal-cell__grade"><?php echo esc_html( $primary['glabel'] ); ?></span>
							<?php endif; ?>
						<?php endif; ?>
						<?php
						$shown = array_slice( $optional, 0, 2 );
						foreach ( $shown as $o ) :
							?>
							<span class="litcal-cell__opt"><?php echo esc_html( $o['name'] ); ?></span>
						<?php endforeach; ?>
						<?php if ( count( $optional ) > 2 ) : ?>
							<span class="litcal-cell__more">+<?php echo (int) ( count( $optional ) - 2 ); ?> more</span>
						<?php endif; ?>
						<?php if ( $primary && $primary['hdo'] ) : ?>
							<span class="litcal-hdo">Holy Day of Obligation</span>
						<?php endif; ?>
						<?php echo self::penance_badge( $penance ); // phpcs:ignore WordPress.Security.EscapeOutput -- static markup. ?>
					</div>
				<?php endfor; ?>
				<?php for ( $i = 0; $i < $trail; $i++ ) : ?>
					<div class="litcal-cell is-pad" aria-hidden="true"></div>
				<?php endfor; ?>
			</div>
			<footer class="litcal-legend">
				<?php if ( $season ) : ?>
					<span class="litcal-legend__season"><?php echo esc_html( $season ); ?></span>
				<?php endif; ?>
				<?php foreach ( array( 'green', 'purple', 'white', 'red', 'rose' ) as $c ) : list( $cbg ) = self::color( $c ); ?>
					<span class="litcal-legend__item"><span class="litcal-swatch" style="background:<?php echo esc_attr( $cbg ); ?>"></span><?php echo esc_html( ucfirst( $c ) ); ?></span>
				<?php endforeach; ?>
				<span class="litcal-legend__item"><em>Italic</em>&nbsp;= optional memorial</span>
				<span class="litcal-legend__item litcal-legend__fast"><?php echo self::icon( 'fish' ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?>Fast or abstinence day</span>
			</footer>
			<p class="litcal-foot">
				Calendar for the Dioceses of the United States. Fasting and abstinence follow the US norms for ages 14+ (abstinence) and 18–59 (fasting).
				Data: <a href="https://litcal.johnromanodorazio.com/" target="_blank" rel="noopener">Liturgical Calendar Project</a>.
			</p>
		</section>
		<?php
		return ob_get_clean();
	}

	/** Parse ?litcal_m=YYYY-MM, clamped to last year .. two years ahead so visitors can't trigger arbitrary fetches. */
	private static function requested_month( $today, $this_year ) {
		$year  = $this_year;
		$month = (int) substr( $today, 5, 2 );
		if ( isset( $_GET[ self::MONTH_PARAM ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
			$raw = sanitize_text_field( wp_unslash( $_GET[ self::MONTH_PARAM ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( preg_match( '/^(\d{4})-(\d{2})$/', $raw, $m ) ) {
				$y  = (int) $m[1];
				$mo = (int) $m[2];
				if ( $mo >= 1 && $mo <= 12 && $y >= $this_year - 1 && $y <= $this_year + 2 ) {
					$year  = $y;
					$month = $mo;
				}
			}
		}
		return array( $year, $month );
	}

	private static function shift_month( $year, $month, $delta ) {
		$month += $delta;
		if ( $month < 1 ) {
			$month = 12;
			$year--;
		} elseif ( $month > 12 ) {
			$month = 1;
			$year++;
		}
		return array( $year, $month );
	}

	private static function month_link( array $ym ) {
		$url = add_query_arg( self::MONTH_PARAM, sprintf( '%04d-%02d', $ym[0], $ym[1] ), get_permalink() );
		return $url . '#litcal-month';
	}

	private static function color( $name ) {
		return isset( self::$colors[ $name ] ) ? self::$colors[ $name ] : self::$colors['green'];
	}

	private static function unavailable() {
		return '<div lang="en" class="litcal-wrap"><div class="litcal litcal-unavailable"><p>The liturgical calendar is temporarily unavailable. Today&#8217;s readings are always at <a href="https://bible.usccb.org/daily-bible-reading" target="_blank" rel="noopener">bible.usccb.org</a>.</p></div></div>';
	}

	private static function css() {
		return <<<'CSS'
.litcal-wrap{display:block;float:none;clear:both;width:100%;max-width:1120px;margin:0 auto 3rem !important;padding:0;box-sizing:border-box}
.litcal{--litcal-ink:#1f2937;--litcal-muted:#6b7280;--litcal-line:#e7e2d6;--litcal-paper:#ffffff;--litcal-cream:#f7f4ec;--litcal-navy:#13284a;--litcal-gold:#a07d2c;color:var(--litcal-ink);font-size:1rem;line-height:1.45;margin:0 0 2.25rem;hyphens:auto;-webkit-hyphens:auto;overflow-wrap:break-word;word-break:normal}
.litcal *,.litcal *::before,.litcal *::after{box-sizing:border-box}
.litcal p,.litcal h2{margin:0;padding:0}
.litcal a{color:inherit}
.litcal-swatch{display:inline-block;width:.8rem;height:.8rem;border-radius:50%;border:1px solid rgba(0,0,0,.2);flex:none}
.litcal-hdo{display:inline-block;background:#8a1c1c;color:#fff;border-radius:4px;padding:.12rem .5rem;font-size:.7rem;font-weight:600;letter-spacing:.04em;text-transform:uppercase;line-height:1.3;hyphens:manual}

/* Today */
.litcal-today{max-width:760px;margin-left:auto;margin-right:auto;text-align:center;background:var(--litcal-paper);border:1px solid var(--litcal-line);border-top:6px solid var(--litcal-c);border-radius:12px;padding:2rem 1.5rem 2.1rem;box-shadow:0 1px 2px rgba(19,40,74,.04),0 8px 24px rgba(19,40,74,.06)}
.litcal .litcal-today__eyebrow{font-size:.8rem;letter-spacing:.12em;text-transform:uppercase;color:var(--litcal-muted);margin-bottom:.6rem}
.litcal-dot{margin:0 .5rem}
.litcal .litcal-today__name{font-family:inherit;font-size:clamp(1.6rem,3.4vw,2.3rem);line-height:1.15;margin-bottom:.9rem;hyphens:manual}
.litcal .litcal-today__meta{display:flex;flex-wrap:wrap;justify-content:center;gap:.5rem;margin-bottom:1rem}
.litcal-pill{display:inline-flex;align-items:center;gap:.4rem;padding:.25rem .7rem;border:1px solid var(--litcal-line);border-radius:999px;font-size:.85rem;color:var(--litcal-ink);background:var(--litcal-cream)}
.litcal .litcal-today__meta .litcal-hdo{display:inline-flex;align-items:center;border-radius:999px;padding:.25rem .7rem}
.litcal .litcal-today__optional{color:var(--litcal-muted);font-size:.95rem;margin-bottom:1.2rem}
.litcal .litcal-btn{display:inline-block;padding:.7rem 1.4rem;border-radius:999px;background:var(--litcal-navy);color:#fff;text-decoration:none;font-weight:600;font-size:.95rem;transition:background .15s}
.litcal .litcal-btn:hover,.litcal .litcal-btn:focus-visible{background:var(--litcal-gold);color:#fff}

/* Month */
.litcal-month__head{display:flex;align-items:center;justify-content:space-between;gap:1rem;margin-bottom:1rem}
.litcal-month__titles{flex:1;text-align:center}
.litcal .litcal-month__title{font-family:inherit;font-size:clamp(1.5rem,3vw,2rem);line-height:1.2}
.litcal .litcal-today-link{font-size:.85rem;color:var(--litcal-gold);text-decoration:underline;text-underline-offset:2px}
.litcal .litcal-nav{display:inline-flex;align-items:center;justify-content:center;width:2.75rem;height:2.75rem;flex:none;border:1px solid var(--litcal-line);border-radius:50%;background:var(--litcal-paper);text-decoration:none;font-size:1.6rem;line-height:1;color:var(--litcal-navy);transition:all .15s}
.litcal .litcal-nav:hover,.litcal .litcal-nav:focus-visible{background:var(--litcal-navy);border-color:var(--litcal-navy);color:#fff}
.litcal-nav.is-off{opacity:.3}
.litcal-grid{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:1px;background:var(--litcal-line);border:1px solid var(--litcal-line);border-radius:12px;overflow:hidden}
.litcal-dow{padding:.6rem .25rem;text-align:center;font-size:.72rem;font-weight:600;text-transform:uppercase;letter-spacing:.1em;color:var(--litcal-muted);background:var(--litcal-cream)}
.litcal-cell{position:relative;min-height:7.25rem;padding:.55rem .6rem .7rem;background:var(--litcal-paper);display:flex;flex-direction:column;gap:.25rem;font-size:.8rem;line-height:1.3;box-shadow:inset 0 4px 0 var(--litcal-c);transition:background .15s}
.litcal-cell:not(.is-pad):hover{background:#fbf9f3}
.litcal-cell.is-pad{background:var(--litcal-cream);box-shadow:none}
.litcal-cell.is-today{background:#fdf8ea;box-shadow:inset 0 4px 0 var(--litcal-c),inset 0 0 0 2px var(--litcal-gold)}
.litcal-cell__day{display:flex;align-items:center;gap:.35rem;text-decoration:none}
.litcal-cell__day::after{content:"";position:absolute;inset:0;z-index:1}
.litcal-cell__day:focus-visible{outline:none}
.litcal-cell__day:focus-visible::after{outline:2px solid var(--litcal-navy);outline-offset:-2px}
.litcal-cell__num{font-weight:700;font-size:1rem;color:var(--litcal-navy)}
.litcal-cell__dow{display:none;color:var(--litcal-muted);font-size:.8rem}
.litcal-cell__today{margin-left:auto;font-size:.62rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:#fff;background:var(--litcal-gold);border-radius:999px;padding:.1rem .45rem}
.litcal-cell__name{color:var(--litcal-ink)}
.litcal-cell.is-major .litcal-cell__name{font-weight:700;color:var(--litcal-navy)}
.litcal-cell__grade{color:var(--litcal-muted);font-size:.68rem;font-variant-caps:normal;letter-spacing:.01em;hyphens:none;-webkit-hyphens:none;overflow-wrap:normal;word-break:keep-all}
.litcal-cell__opt{color:var(--litcal-muted);font-style:italic}
.litcal-cell__more{color:var(--litcal-muted);font-size:.72rem}
.litcal-cell .litcal-hdo{align-self:flex-start;font-size:.6rem;margin-top:.15rem}
.litcal-legend{display:flex;flex-wrap:wrap;justify-content:center;align-items:center;gap:.5rem 1.1rem;margin-top:1rem;font-size:.82rem;color:var(--litcal-muted)}
.litcal-legend__item{display:inline-flex;align-items:center;gap:.35rem}
.litcal-legend__season{font-weight:600;color:var(--litcal-navy);text-transform:uppercase;letter-spacing:.08em;font-size:.75rem}
.litcal .litcal-foot{margin-top:.6rem;text-align:center;font-size:.78rem;color:var(--litcal-muted)}
.litcal-unavailable{text-align:center;padding:1.5rem;border:1px solid var(--litcal-line);border-radius:12px}

@media (max-width:900px){
 .litcal-cell{min-height:6rem;font-size:.74rem;padding:.45rem .45rem .6rem}
 .litcal-cell__grade{display:none}
}
@media (max-width:640px){
 .litcal-today{padding:1.5rem 1.1rem 1.6rem}
 .litcal-grid{grid-template-columns:1fr;border-radius:10px}
 .litcal-dow,.litcal-cell.is-pad{display:none}
 .litcal-cell{min-height:0;box-shadow:inset 5px 0 0 var(--litcal-c);padding:.7rem .9rem .7rem 1.15rem;font-size:.92rem}
 .litcal-cell.is-today{box-shadow:inset 5px 0 0 var(--litcal-c),inset 0 0 0 2px var(--litcal-gold)}
 .litcal-cell.is-plain{padding-top:.45rem;padding-bottom:.45rem}
 .litcal-cell__dow{display:inline}
 .litcal-cell__grade{display:block}
}
/* Icons, hint, penance */
.litcal-icon{width:1em;height:1em;flex:none;vertical-align:-.12em}
.litcal .litcal-hint{display:flex;align-items:center;justify-content:center;gap:.4rem;margin:-.35rem 0 .9rem;font-size:.88rem;color:var(--litcal-muted)}
.litcal-hint .litcal-icon{width:1.1rem;height:1.1rem;color:var(--litcal-gold)}
.litcal-cell__book{margin-left:auto;display:inline-flex;color:var(--litcal-gold);opacity:0;transform:translateY(2px);transition:opacity .15s,transform .15s}
.litcal-cell__book .litcal-icon{width:1.05rem;height:1.05rem}
.litcal-cell__today+.litcal-cell__book{margin-left:.25rem}
.litcal-cell:hover .litcal-cell__book,.litcal-cell__day:focus-visible .litcal-cell__book{opacity:1;transform:none}
.litcal-fast{display:inline-flex;align-items:center;gap:.3rem;align-self:flex-start;color:#1f4e79;background:#e8f0f8;border:1px solid #c9dbec;border-radius:999px;padding:.1rem .5rem;font-size:.66rem;font-weight:600;letter-spacing:.02em;line-height:1.4;hyphens:manual}
.litcal .litcal-today__meta .litcal-fast{font-size:.85rem;padding:.25rem .7rem;align-self:auto}
.litcal-legend__fast{color:#1f4e79}

/* Season + holy days */
.litcal-info{display:grid;grid-template-columns:minmax(0,1.35fr) minmax(0,1fr);align-items:start;gap:1.25rem;max-width:1120px;margin:.5rem auto 0}
.litcal-panel{background:var(--litcal-paper);border:1px solid var(--litcal-line);border-radius:12px;padding:1.4rem 1.5rem}
.litcal .litcal-panel__title{font-family:inherit;font-size:1.2rem;line-height:1.25;margin:0 0 .6rem;color:var(--litcal-navy)}
.litcal .litcal-panel__text{color:var(--litcal-ink);font-size:.95rem;line-height:1.6}
.litcal .litcal-panel__next{margin-top:.8rem;padding-top:.8rem;border-top:1px dashed var(--litcal-line);font-size:.92rem;color:var(--litcal-muted)}
.litcal .litcal-panel__next strong{color:var(--litcal-navy)}
.litcal .litcal-panel__note{margin-top:.75rem;font-size:.8rem;color:var(--litcal-muted)}
.litcal-hdo-list{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:.7rem}
.litcal-hdo-list li{display:flex;align-items:center;gap:.85rem;margin:0}
.litcal-hdo-list__date{display:flex;flex-direction:column;align-items:center;justify-content:center;width:3.1rem;height:3.1rem;flex:none;border-radius:10px;background:var(--litcal-cream);border:1px solid var(--litcal-line);line-height:1}
.litcal-hdo-list__mon{font-size:.62rem;font-weight:700;text-transform:uppercase;letter-spacing:.1em;color:#8a1c1c}
.litcal-hdo-list__day{font-size:1.2rem;font-weight:700;color:var(--litcal-navy);margin-top:.15rem}
.litcal-hdo-list__text{display:flex;flex-direction:column;gap:.1rem;min-width:0}
.litcal-hdo-list__name{font-weight:600;font-size:.95rem;line-height:1.3;hyphens:manual}
.litcal-hdo-list__when{font-size:.82rem;color:var(--litcal-muted)}
@media (max-width:760px){.litcal-info{grid-template-columns:1fr}}
@media (max-width:640px){
 .litcal-panel{padding:1.15rem 1.1rem}
 .litcal-cell__book{opacity:1;transform:none}
 .litcal-cell.is-plain .litcal-cell__book{opacity:.55}
}
CSS;
	}
}

LitCal_US::init();
register_activation_hook( __FILE__, array( 'LitCal_US', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'LitCal_US', 'deactivate' ) );
