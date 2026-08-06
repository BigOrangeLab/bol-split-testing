<?php
/**
 * Plugin Name: BOL Split Testing
 * Description: A/B split testing tool to randomly route visitors between the WordPress homepage and the payments app, tracking results.
 * Version: 1.0.3
 * Author: George Stephanis / Big Orange Lab
 * License: GPL2
 * Text Domain: bol-split-testing
 * Domain Path: /languages
 *
 * @package BOL_Split_Testing
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BOL_ST_VERSION', '1.0.3' );
define( 'BOL_ST_FILE', __FILE__ );

/**
 * Load translations from the plugin's own /languages directory.
 */
function bol_load_textdomain() {
	load_plugin_textdomain( 'bol-split-testing', false, dirname( plugin_basename( BOL_ST_FILE ) ) . '/languages' );
}
add_action( 'init', 'bol_load_textdomain' );

/**
 * Helper function to detect if the current request is from a search bot.
 * Bypassing search bots protects SEO rankings and prevents indexing anomalies.
 *
 * @return bool
 */
function bol_is_search_bot() {
	if ( empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
		return false;
	}

	$bot_list = array(
		'googlebot',
		'bingbot',
		'slurp',
		'duckduckgo',
		'baiduspider',
		'yandexbot',
		'sogou',
		'exabot',
		'facebot',
		'ia_archiver',
		'twitterbot',
		'linkedinbot',
	);

	$user_agent = strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) );
	foreach ( $bot_list as $bot ) {
		if ( strpos( $user_agent, $bot ) !== false ) {
			return true;
		}
	}

	return false;
}

/**
 * Whether the current user should always bypass the split test (never redirected,
 * never counted) and instead see the admin-bar summary -- Editors and above always
 * qualify; Contributors and Authors also qualify when the "Exclude logged-in users"
 * setting is enabled. See bol_should_bypass_for_role() for the 100%-rollout override.
 *
 * @return bool
 */
function bol_is_privileged_user() {
	if ( current_user_can( 'edit_others_posts' ) ) {
		return true;
	}

	return (bool) get_option( 'bol_exclude_contributors', false ) && current_user_can( 'edit_posts' );
}

/**
 * Whether this visitor should be skipped by the split-test roll because of their role,
 * per bol_is_privileged_user() -- unless the split is set to 100%, in which case a full
 * rollout should include everyone, including privileged/logged-in users.
 *
 * @return bool
 */
function bol_should_bypass_for_role() {
	if ( ! bol_is_privileged_user() ) {
		return false;
	}

	return (int) get_option( 'bol_percentage', 50 ) < 100;
}

/**
 * Resolve the tri-state enable status, falling back to the legacy on/off option
 * for installs that saved settings before Conditionally Enabled existed.
 *
 * @return string 'disabled'|'enabled'|'conditional'
 */
function bol_get_status() {
	$legacy_default = get_option( 'bol_enabled', 0 ) ? 'enabled' : 'disabled';
	$status         = get_option( 'bol_status', $legacy_default );

	return in_array( $status, array( 'disabled', 'enabled', 'conditional' ), true ) ? $status : 'disabled';
}

/**
 * Determine whether the current moment falls within the configured schedule,
 * evaluated in the site's local timezone. Used both by the PHP routing method
 * and mirrored in JS for the client-side method (see bol_client_side_script()).
 *
 * @param int|null $timestamp Optional. A WP "local" timestamp (as from current_time('timestamp')). Defaults to now.
 * @return bool
 */
function bol_is_schedule_active( $timestamp = null ) {
	if ( null === $timestamp ) {
		// phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- intentional: this is WP's site-local-time-as-UTC-epoch value, compared below using gmdate() to avoid a second timezone shift.
		$timestamp = current_time( 'timestamp' );
	}

	$start = get_option( 'bol_schedule_start', '' );
	if ( $start && $timestamp < strtotime( $start ) ) {
		return false;
	}

	$end = get_option( 'bol_schedule_end', '' );
	if ( $end && $timestamp > strtotime( $end ) ) {
		return false;
	}

	$days      = get_option( 'bol_schedule_days', array( 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' ) );
	$today     = strtolower( gmdate( 'D', $timestamp ) );
	$yesterday = strtolower( gmdate( 'D', $timestamp - DAY_IN_SECONDS ) );

	$time_start = get_option( 'bol_schedule_time_start', '00:00' );
	$time_end   = get_option( 'bol_schedule_time_end', '23:59' );
	$now_time   = gmdate( 'H:i', $timestamp );

	// If the end time is not after the start time, the window wraps past midnight.
	if ( $time_end > $time_start ) {
		return in_array( $today, $days, true ) && $now_time >= $time_start && $now_time <= $time_end;
	}

	$in_first_leg  = in_array( $today, $days, true ) && $now_time >= $time_start;
	$in_second_leg = in_array( $yesterday, $days, true ) && $now_time <= $time_end;

	return $in_first_leg || $in_second_leg;
}

/**
 * Whether the split test should run at all right now, folding the tri-state
 * status together with the schedule check for Conditionally Enabled.
 *
 * @return bool
 */
function bol_is_test_active() {
	$status = bol_get_status();

	if ( 'enabled' === $status ) {
		return true;
	}

	if ( 'conditional' === $status ) {
		return bol_is_schedule_active();
	}

	return false;
}

/**
 * Hook into template_redirect to run server-side redirection when PHP method is selected.
 */
function bol_server_side_redirect() {
	// Only execute if the plugin is enabled (or conditionally active) and set to server-side PHP mode.
	if ( ! bol_is_test_active() || get_option( 'bol_method', 'js_hybrid' ) !== 'php' ) {
		return;
	}

	// Only redirect on the front-end homepage.
	if ( ! is_front_page() || is_admin() ) {
		return;
	}

	// Bypass if the bypass query parameter is present (e.g. ?bypass_ab=1).
	$bypass_param = get_option( 'bol_bypass_param', 'bypass_ab' );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only bypass toggle, not a state-changing form submission.
	if ( ! empty( $bypass_param ) && isset( $_GET[ $bypass_param ] ) ) {
		return;
	}

	// Bypass privileged/logged-in users -- unless the split is at 100%, in which case everyone goes.
	if ( bol_should_bypass_for_role() ) {
		return;
	}

	// Bypass search engines to protect index/SEO ranking.
	if ( bol_is_search_bot() ) {
		return;
	}

	$cookie_name = 'bol_landing_variant';
	$variant     = isset( $_COOKIE[ $cookie_name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $cookie_name ] ) ) : '';
	$target_url  = get_option( 'bol_target_url', 'https://payments.example.com' );

	// If variant is already decided, perform the routing action.
	if ( 'redirect' === $variant ) {
		nocache_headers();
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- target is an admin-configured settings value, not user input.
		wp_redirect( $target_url, 307 );
		exit;
	} elseif ( 'keep' === $variant ) {
		nocache_headers();
		return;
	}

	// If no variant is decided yet, roll a random percentage.
	$percentage = (int) get_option( 'bol_percentage', 50 );
	$roll       = wp_rand( 0, 99 );

	if ( $roll < $percentage ) {
		// Increment Redirects stats.
		$count = (int) get_option( 'bol_count_redirects', 0 );
		update_option( 'bol_count_redirects', $count + 1 );

		// Set cookie (expire in 7 days).
		setcookie( $cookie_name, 'redirect', time() + ( 7 * DAY_IN_SECONDS ), COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true );

		nocache_headers();
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- target is an admin-configured settings value, not user input.
		wp_redirect( $target_url, 307 );
		exit;
	} else {
		// Increment Displays stats.
		$count = (int) get_option( 'bol_count_displays', 0 );
		update_option( 'bol_count_displays', $count + 1 );

		// Set cookie (expire in 7 days).
		setcookie( $cookie_name, 'keep', time() + ( 7 * DAY_IN_SECONDS ), COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true );

		nocache_headers();
		return;
	}
}
add_action( 'template_redirect', 'bol_server_side_redirect', 5 );

/**
 * Enqueue the frontend script that decides the split-test variant client-side
 * when the Client-side JS Hybrid method is selected.
 */
function bol_client_side_script() {
	$status = bol_get_status();

	// Only execute if A/B test is enabled (or conditionally scheduled) and set to client-side JS Hybrid.
	if ( 'disabled' === $status || get_option( 'bol_method', 'js_hybrid' ) !== 'js_hybrid' ) {
		return;
	}

	// Only run on front-end homepage.
	if ( ! is_front_page() || is_admin() ) {
		return;
	}

	// Bypass privileged/logged-in users -- unless the split is at 100%, in which case everyone goes.
	if ( bol_should_bypass_for_role() ) {
		return;
	}

	// Bypass search engines to protect index/SEO ranking.
	if ( bol_is_search_bot() ) {
		return;
	}

	$target_url   = esc_url_raw( get_option( 'bol_target_url', 'https://payments.example.com' ) );
	$percentage   = (int) get_option( 'bol_percentage', 50 );
	$bypass_param = get_option( 'bol_bypass_param', 'bypass_ab' );
	$track_url    = esc_url_raw( rest_url( 'bol-split-testing/v1/track' ) );
	$redirect_url = esc_url_raw( rest_url( 'bol-split-testing/v1/redirect-and-track' ) );

	// For Conditionally Enabled, ship the schedule down so the browser can re-check it on
	// every pageview -- the page itself may be cached, so PHP can't be the one deciding
	// whether "now" falls inside the window.
	$schedule = null;
	if ( 'conditional' === $status ) {
		$tz       = wp_timezone();
		$schedule = array(
			'start'     => get_option( 'bol_schedule_start', '' ),
			'end'       => get_option( 'bol_schedule_end', '' ),
			'days'      => array_values( get_option( 'bol_schedule_days', array( 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' ) ) ),
			'timeStart' => get_option( 'bol_schedule_time_start', '00:00' ),
			'timeEnd'   => get_option( 'bol_schedule_time_end', '23:59' ),
			'timezone'  => $tz->getName(),
			'gmtOffset' => (float) get_option( 'gmt_offset', 0 ),
		);
	}

	wp_enqueue_script( 'bol-split-testing-frontend', plugins_url( 'assets/js/frontend.js', BOL_ST_FILE ), array(), BOL_ST_VERSION, false );
	wp_localize_script(
		'bol-split-testing-frontend',
		'bolFrontendData',
		array(
			'bypassParam'         => $bypass_param,
			'targetUrl'           => $target_url,
			'redirectEndpoint'    => $redirect_url,
			'trackUrl'            => $track_url,
			'percentage'          => $percentage,
			'schedule'            => $schedule,
			'redirectJs'          => get_option( 'bol_redirect_js', '' ),
			'keepJs'              => get_option( 'bol_keep_js', '' ),
			'redirectJsFireEvery' => 'every' === get_option( 'bol_redirect_js_fire', 'once' ),
			'redirectDelay'       => (int) get_option( 'bol_redirect_delay', 250 ),
		)
	);
}
add_action( 'wp_enqueue_scripts', 'bol_client_side_script', 1 );

/**
 * Register the WP REST API routes for tracking split decisions.
 */
function bol_register_routes() {
	register_rest_route(
		'bol-split-testing/v1',
		'/track',
		array(
			'methods'             => 'POST',
			'callback'            => 'bol_track_callback',
			'permission_callback' => '__return_true', // Public tracking endpoint.
		)
	);

	register_rest_route(
		'bol-split-testing/v1',
		'/redirect-and-track',
		array(
			'methods'             => 'GET',
			'callback'            => 'bol_redirect_and_track_callback',
			'permission_callback' => '__return_true', // Public tracking + redirect endpoint.
		)
	);
}
add_action( 'rest_api_init', 'bol_register_routes' );

/**
 * REST API Callback for async display tracking.
 *
 * @param WP_REST_Request $request The REST request.
 * @return WP_REST_Response
 */
function bol_track_callback( $request ) {
	nocache_headers();
	$params = $request->get_json_params();
	$event  = isset( $params['event'] ) ? sanitize_text_field( $params['event'] ) : '';

	if ( 'display' === $event ) {
		$count = (int) get_option( 'bol_count_displays', 0 );
		update_option( 'bol_count_displays', $count + 1 );
		return new WP_REST_Response(
			array(
				'success' => true,
				'event'   => 'display',
			),
			200
		);
	}

	return new WP_REST_Response(
		array(
			'success' => false,
			'message' => 'Invalid event',
		),
		400
	);
}

/**
 * REST API Callback for tracking redirect assignment and performing 307 temporary redirect.
 *
 * @return void
 */
function bol_redirect_and_track_callback() {
	nocache_headers();

	// Increment count.
	$count = (int) get_option( 'bol_count_redirects', 0 );
	update_option( 'bol_count_redirects', $count + 1 );

	// Redirect to the target URL.
	$target_url = get_option( 'bol_target_url', 'https://payments.example.com' );

	// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- target is an admin-configured settings value, not user input.
	wp_redirect( $target_url, 307 );
	exit;
}

/**
 * Callback to render the Settings and Stats Dashboard in the WP Admin.
 */
function bol_settings_page() {
	// Settings management stays Editor-and-above only, regardless of bol_exclude_contributors --
	// that option only controls who is bypassed from the split test itself.
	if ( ! current_user_can( 'edit_others_posts' ) ) {
		return;
	}

	// Save Settings Form.
	if ( isset( $_POST['bol_save_settings'] ) && check_admin_referer( 'bol_settings_nonce', 'bol_nonce' ) ) {
		$valid_statuses       = array( 'disabled', 'enabled', 'conditional' );
		$status               = isset( $_POST['bol_status'] ) ? sanitize_text_field( wp_unslash( $_POST['bol_status'] ) ) : 'disabled';
		$status               = in_array( $status, $valid_statuses, true ) ? $status : 'disabled';
		$schedule_start       = isset( $_POST['bol_schedule_start'] ) ? sanitize_text_field( wp_unslash( $_POST['bol_schedule_start'] ) ) : '';
		$schedule_end         = isset( $_POST['bol_schedule_end'] ) ? sanitize_text_field( wp_unslash( $_POST['bol_schedule_end'] ) ) : '';
		$valid_days           = array( 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' );
		$schedule_days        = isset( $_POST['bol_schedule_days'] ) ? array_values( array_intersect( array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['bol_schedule_days'] ) ), $valid_days ) ) : array();
		$schedule_time_start  = isset( $_POST['bol_schedule_time_start'] ) ? sanitize_text_field( wp_unslash( $_POST['bol_schedule_time_start'] ) ) : '00:00';
		$schedule_time_end    = isset( $_POST['bol_schedule_time_end'] ) ? sanitize_text_field( wp_unslash( $_POST['bol_schedule_time_end'] ) ) : '23:59';
		$target_url           = isset( $_POST['bol_target_url'] ) ? esc_url_raw( wp_unslash( $_POST['bol_target_url'] ) ) : '';
		$percentage           = isset( $_POST['bol_percentage'] ) ? min( 100, max( 0, (int) $_POST['bol_percentage'] ) ) : 0;
		$method               = isset( $_POST['bol_method'] ) ? sanitize_text_field( wp_unslash( $_POST['bol_method'] ) ) : 'js_hybrid';
		$bypass_param         = isset( $_POST['bol_bypass_param'] ) ? sanitize_text_field( wp_unslash( $_POST['bol_bypass_param'] ) ) : 'bypass_ab';
		$exclude_contributors = isset( $_POST['bol_exclude_contributors'] );
		$valid_js_fire        = array( 'once', 'every' );
		$redirect_js_fire     = isset( $_POST['bol_redirect_js_fire'] ) ? sanitize_text_field( wp_unslash( $_POST['bol_redirect_js_fire'] ) ) : 'once';
		$redirect_js_fire     = in_array( $redirect_js_fire, $valid_js_fire, true ) ? $redirect_js_fire : 'once';
		$redirect_delay       = isset( $_POST['bol_redirect_delay'] ) ? min( 5000, max( 0, (int) $_POST['bol_redirect_delay'] ) ) : 250;

		// The custom JS fields require unfiltered_html specifically (not just edit_others_posts,
		// which every Editor already passed to reach this form) since raw JS is stored and later
		// executed verbatim in every visitor's browser via `new Function()` -- the same trust
		// boundary WordPress itself uses to decide who may save unsanitized script/HTML. Users
		// without the capability simply can't change these two fields; everything else on the
		// form still saves normally.
		if ( current_user_can( 'unfiltered_html' ) ) {
			// phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Intentionally stored raw: these are admin-authored JS snippets (e.g. Google Analytics events) executed verbatim in visitors' browsers via `new Function()`. Sanitizing would corrupt valid JS syntax. Gated behind the unfiltered_html capability check above, in addition to the edit_others_posts + nonce trust boundary shared with bol_target_url; escaped via esc_textarea() on redisplay.
			$redirect_js = isset( $_POST['bol_redirect_js'] ) ? wp_unslash( $_POST['bol_redirect_js'] ) : '';
			$keep_js     = isset( $_POST['bol_keep_js'] ) ? wp_unslash( $_POST['bol_keep_js'] ) : '';
			// phpcs:enable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		} else {
			$redirect_js = get_option( 'bol_redirect_js', '' );
			$keep_js     = get_option( 'bol_keep_js', '' );
		}

		update_option( 'bol_status', $status );
		update_option( 'bol_schedule_start', $schedule_start );
		update_option( 'bol_schedule_end', $schedule_end );
		update_option( 'bol_schedule_days', $schedule_days );
		update_option( 'bol_schedule_time_start', $schedule_time_start );
		update_option( 'bol_schedule_time_end', $schedule_time_end );
		update_option( 'bol_target_url', $target_url );
		update_option( 'bol_percentage', $percentage );
		update_option( 'bol_method', $method );
		update_option( 'bol_bypass_param', $bypass_param );
		update_option( 'bol_exclude_contributors', $exclude_contributors );
		update_option( 'bol_redirect_js', $redirect_js );
		update_option( 'bol_keep_js', $keep_js );
		update_option( 'bol_redirect_js_fire', $redirect_js_fire );
		update_option( 'bol_redirect_delay', $redirect_delay );

		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved successfully.', 'bol-split-testing' ) . '</p></div>';
	}

	// Reset Statistics.
	if ( isset( $_POST['bol_reset_stats'] ) && check_admin_referer( 'bol_settings_nonce', 'bol_nonce' ) ) {
		update_option( 'bol_count_displays', 0 );
		update_option( 'bol_count_redirects', 0 );
		echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Statistics have been reset.', 'bol-split-testing' ) . '</p></div>';
	}

	// Retrieve active values.
	$status               = bol_get_status();
	$schedule_start       = get_option( 'bol_schedule_start', '' );
	$schedule_end         = get_option( 'bol_schedule_end', '' );
	$all_days             = array( 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' );
	$schedule_days        = get_option( 'bol_schedule_days', $all_days );
	$schedule_time_start  = get_option( 'bol_schedule_time_start', '00:00' );
	$schedule_time_end    = get_option( 'bol_schedule_time_end', '23:59' );
	$target_url           = get_option( 'bol_target_url', 'https://payments.example.com' );
	$percentage           = get_option( 'bol_percentage', 50 );
	$method               = get_option( 'bol_method', 'js_hybrid' );
	$bypass_param         = get_option( 'bol_bypass_param', 'bypass_ab' );
	$exclude_contributors = get_option( 'bol_exclude_contributors', false );
	$redirect_js          = get_option( 'bol_redirect_js', '' );
	$keep_js              = get_option( 'bol_keep_js', '' );
	$redirect_js_fire     = get_option( 'bol_redirect_js_fire', 'once' );
	$redirect_delay       = get_option( 'bol_redirect_delay', 250 );
	$can_edit_js          = current_user_can( 'unfiltered_html' );

	$tz         = wp_timezone();
	$tz_now     = new DateTime( 'now', $tz );
	$tz_label   = $tz->getName() . ' (UTC' . $tz_now->format( 'P' ) . ')';
	$day_labels = array(
		'sun' => __( 'Sun', 'bol-split-testing' ),
		'mon' => __( 'Mon', 'bol-split-testing' ),
		'tue' => __( 'Tue', 'bol-split-testing' ),
		'wed' => __( 'Wed', 'bol-split-testing' ),
		'thu' => __( 'Thu', 'bol-split-testing' ),
		'fri' => __( 'Fri', 'bol-split-testing' ),
		'sat' => __( 'Sat', 'bol-split-testing' ),
	);

	$displays  = (int) get_option( 'bol_count_displays', 0 );
	$redirects = (int) get_option( 'bol_count_redirects', 0 );
	$total     = $displays + $redirects;

	$display_percent  = $total > 0 ? round( ( $displays / $total ) * 100, 1 ) : 0;
	$redirect_percent = $total > 0 ? round( ( $redirects / $total ) * 100, 1 ) : 0;

	$logo_url = plugins_url( 'assets/plugin-icon.svg', __FILE__ );
	?>
	<div class="wrap bol-split-testing-wrap">
		<h1><img src="<?php echo esc_url( $logo_url ); ?>" alt="" /> <?php esc_html_e( 'BOL Split Testing', 'bol-split-testing' ); ?></h1>
		<p><?php esc_html_e( 'Configure the random landing redirect split test and view visitor routing statistics.', 'bol-split-testing' ); ?></p>

		<div class="bol-flex-row">
			<!-- Settings Form Box -->
			<div class="bol-box bol-box-primary">
				<h2><?php esc_html_e( 'Configuration', 'bol-split-testing' ); ?></h2>
				<form method="post" action="">
					<?php wp_nonce_field( 'bol_settings_nonce', 'bol_nonce' ); ?>

					<table class="form-table">
						<tr valign="top">
							<th scope="row"><?php esc_html_e( 'Enable Split Test', 'bol-split-testing' ); ?></th>
							<td>
								<fieldset id="bol-status-fieldset">
									<label>
										<input type="radio" name="bol_status" value="disabled" <?php checked( 'disabled', $status ); ?> />
										<?php esc_html_e( 'Disabled', 'bol-split-testing' ); ?>
									</label><br />
									<label>
										<input type="radio" name="bol_status" value="enabled" <?php checked( 'enabled', $status ); ?> />
										<?php esc_html_e( 'Enabled', 'bol-split-testing' ); ?>
									</label><br />
									<label>
										<input type="radio" name="bol_status" value="conditional" <?php checked( 'conditional', $status ); ?> />
										<?php esc_html_e( 'Conditionally Enabled', 'bol-split-testing' ); ?>
									</label>
								</fieldset>
							</td>
						</tr>
						<tr valign="top" id="bol-schedule-row" style="<?php echo 'conditional' === $status ? '' : 'display:none;'; ?>">
							<th scope="row"><?php esc_html_e( 'Schedule', 'bol-split-testing' ); ?></th>
							<td>
								<p class="description">
									<?php
									/* translators: %s: site timezone label, e.g. "America/Denver (UTC-06:00)" */
									echo wp_kses_post( sprintf( esc_html__( "Times below are evaluated in the site's configured timezone: %s.", 'bol-split-testing' ), '<strong>' . esc_html( $tz_label ) . '</strong>' ) );
									?>
								</p>
								<p class="description" id="bol-tz-mismatch-notice" style="display:none; color:#D65A1F;"></p>

								<table class="bol-schedule-table">
									<tr>
										<td><label for="bol_schedule_start"><?php esc_html_e( 'Start Date / Time', 'bol-split-testing' ); ?></label></td>
										<td>
											<input type="datetime-local" id="bol_schedule_start" name="bol_schedule_start" value="<?php echo esc_attr( $schedule_start ); ?>" />
										</td>
									</tr>
									<tr>
										<td><label for="bol_schedule_end"><?php esc_html_e( 'End Date / Time', 'bol-split-testing' ); ?></label></td>
										<td>
											<input type="datetime-local" id="bol_schedule_end" name="bol_schedule_end" value="<?php echo esc_attr( $schedule_end ); ?>" />
										</td>
									</tr>
								</table>

								<p><strong><?php esc_html_e( 'Active Days of the Week', 'bol-split-testing' ); ?></strong></p>
								<p>
									<?php foreach ( $day_labels as $day_key => $day_label ) : ?>
										<label style="margin-right: 12px; display: inline-block;">
											<input type="checkbox" class="bol-schedule-day" name="bol_schedule_days[]" value="<?php echo esc_attr( $day_key ); ?>" <?php checked( in_array( $day_key, (array) $schedule_days, true ) ); ?> />
											<?php echo esc_html( $day_label ); ?>
										</label>
									<?php endforeach; ?>
								</p>

								<p><strong><?php esc_html_e( 'Active Times of Day', 'bol-split-testing' ); ?></strong></p>
								<p>
									<input type="time" id="bol_schedule_time_start" name="bol_schedule_time_start" value="<?php echo esc_attr( $schedule_time_start ); ?>" />
									<?php esc_html_e( 'to', 'bol-split-testing' ); ?>
									<input type="time" id="bol_schedule_time_end" name="bol_schedule_time_end" value="<?php echo esc_attr( $schedule_time_end ); ?>" />
									<span class="description"><?php esc_html_e( '(a start time later than the end time is treated as spanning midnight)', 'bol-split-testing' ); ?></span>
								</p>
								<p class="description" id="bol-time-tz-translation" style="display:none;"></p>

								<p><strong><?php esc_html_e( 'Weekly Preview', 'bol-split-testing' ); ?></strong></p>
								<div id="bol-calendar"></div>
							</td>
						</tr>
						<tr valign="top">
							<th scope="row"><?php esc_html_e( 'Redirect Target URL', 'bol-split-testing' ); ?></th>
							<td>
								<input type="url" name="bol_target_url" value="<?php echo esc_url( $target_url ); ?>" class="regular-text" placeholder="https://payments.example.com" required />
								<p class="description"><?php esc_html_e( 'Target payments destination page (Group B redirect landing spot).', 'bol-split-testing' ); ?></p>
							</td>
						</tr>
						<tr valign="top">
							<th scope="row"><?php esc_html_e( 'Redirect Split Percentage', 'bol-split-testing' ); ?></th>
							<td>
								<div class="bol-percentage-control">
									<input type="range" id="bol_percentage_range" min="0" max="100" step="1" value="<?php echo esc_attr( $percentage ); ?>" list="bol_percentage_ticks" class="bol-range" />
									<datalist id="bol_percentage_ticks">
										<option value="0"></option>
										<option value="50"></option>
										<option value="100"></option>
									</datalist>
									<input type="number" name="bol_percentage" id="bol-percentage-number" value="<?php echo esc_attr( $percentage ); ?>" min="0" max="100" step="1" class="small-text" required /> %
								</div>
								<p class="description"><?php esc_html_e( 'Percentage of visitors redirected to the payments target URL (Group B). Drag the slider or type a value in 1% increments (e.g. 50 for a 50/50 split).', 'bol-split-testing' ); ?></p>
							</td>
						</tr>
						<tr valign="top">
							<th scope="row"><?php esc_html_e( 'Routing Method', 'bol-split-testing' ); ?></th>
							<td>
								<fieldset>
									<label>
										<input type="radio" name="bol_method" value="js_hybrid" <?php checked( 'js_hybrid', $method ); ?> />
										<strong>
											<?php esc_html_e( 'Client-side (JS Hybrid) -', 'bol-split-testing' ); ?>
											<em class="bol-recommended"><?php esc_html_e( 'Recommended', 'bol-split-testing' ); ?></em>
										</strong>
									</label><br />
									<span class="description bol-method-description">
										<?php esc_html_e( 'Executes inline in the browser `<head>` immediately. Fully compatible with WP Engine server-side page caching. Bypasses database connection for returning visitors.', 'bol-split-testing' ); ?>
									</span><br />

									<label>
										<input type="radio" name="bol_method" value="php" <?php checked( 'php', $method ); ?> />
										<strong><?php esc_html_e( 'Server-side (PHP)', 'bol-split-testing' ); ?></strong>
									</label><br />
									<span class="description bol-method-description">
										<?php
										echo wp_kses_post(
											sprintf(
												/* translators: %s: literal homepage path "/" wrapped in <code> */
												esc_html__( 'Checks routing at the PHP layer. Requires requesting a WP Engine cache exclusion rule for the homepage %s, otherwise caching will deliver stale redirect actions.', 'bol-split-testing' ),
												'<code>/</code>'
											)
										);
										?>
									</span>
								</fieldset>
							</td>
						</tr>
						<tr valign="top">
							<th scope="row"><?php esc_html_e( 'Bypass Query Parameter', 'bol-split-testing' ); ?></th>
							<td>
								<input type="text" name="bol_bypass_param" value="<?php echo esc_attr( $bypass_param ); ?>" class="regular-text" required />
								<p class="description">
									<?php
									/* translators: %s: example URL with the bypass query parameter applied */
									echo wp_kses_post( sprintf( esc_html__( 'Query param key to bypass redirection and test the homepage (e.g. lets you access %s).', 'bol-split-testing' ), '<code>' . esc_html( add_query_arg( $bypass_param, '1', home_url( '/' ) ) ) . '</code>' ) );
									?>
								</p>
							</td>
						</tr>
						<tr valign="top">
							<th scope="row"><?php esc_html_e( 'Exclude Logged-In Users', 'bol-split-testing' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="bol_exclude_contributors" value="1" <?php checked( true, (bool) $exclude_contributors ); ?> />
									<?php esc_html_e( 'Also exclude Contributors and Authors (not just Editors and above) from the split test', 'bol-split-testing' ); ?>
								</label>
								<p class="description"><?php esc_html_e( "Excluded users always see the real homepage and aren't counted in the tallies, but get an admin bar link to preview the alternate test if it's active. This is ignored -- everyone is redirected, including excluded roles -- when the split is set to 100%.", 'bol-split-testing' ); ?></p>
							</td>
						</tr>
						<tr valign="top" id="bol-custom-js-row" class="<?php echo ( 'js_hybrid' !== $method ) ? 'bol-row-inactive' : ''; ?>">
							<th scope="row"><?php esc_html_e( 'Custom Tracking JavaScript', 'bol-split-testing' ); ?></th>
							<td>
								<p class="description">
									<?php
									echo wp_kses_post(
										sprintf(
											/* translators: %s: literal "Client-side (JS Hybrid)" method name wrapped in <strong> */
											esc_html__( 'Only applies to the %s routing method above -- the Server-side (PHP) method redirects via a raw HTTP header before any JavaScript can run. Use this to fire third-party analytics events (e.g. a GA4 "redirected" event) at the moment a visitor is routed.', 'bol-split-testing' ),
											'<strong>' . esc_html__( 'Client-side (JS Hybrid)', 'bol-split-testing' ) . '</strong>'
										)
									);
									?>
								</p>

								<?php if ( ! $can_edit_js ) : ?>
									<p class="description"><em><?php esc_html_e( 'Editing these fields requires the unfiltered_html capability, since the JavaScript entered here runs verbatim in every visitor\'s browser. Your account can view the currently saved snippets below but not change them.', 'bol-split-testing' ); ?></em></p>
								<?php endif; ?>

								<p class="description"><?php esc_html_e( 'If your site loads analytics through Google Tag Manager (a container ID like GTM-XXXXXXX), there is no global gtag() function available -- use dataLayer.push( { event: \'your_event_name\' } ) instead, then add a Custom Event trigger in GTM for that event name. This plugin guarantees window.dataLayer exists before your snippet runs. Only call gtag() directly if your site loads the standalone gtag.js library (a measurement ID like G-XXXXXXX) without Tag Manager.', 'bol-split-testing' ); ?></p>

								<p><label for="bol_redirect_js"><strong><?php esc_html_e( 'When redirected to the payments app (Group B)', 'bol-split-testing' ); ?></strong></label></p>
								<textarea id="bol_redirect_js" name="bol_redirect_js" rows="4" class="large-text code" placeholder="dataLayer.push( { event: 'ab_test_redirected' } );" <?php disabled( ! $can_edit_js ); ?>><?php echo esc_textarea( $redirect_js ); ?></textarea>
								<p class="description"><?php esc_html_e( 'Note: Because redirection normally navigates the browser away immediately, standard tracking requests may be aborted before completion. Setting an adequate Redirection Delay below allows these requests to finish, or you can use beacon-based APIs (e.g., navigator.sendBeacon()) for instant redirects.', 'bol-split-testing' ); ?></p>

								<fieldset style="margin-top: 8px;">
									<span class="description"><?php esc_html_e( 'Fire this on:', 'bol-split-testing' ); ?></span><br />
									<label>
										<input type="radio" name="bol_redirect_js_fire" value="once" <?php checked( 'once', $redirect_js_fire ); ?> <?php disabled( ! $can_edit_js ); ?> />
										<?php esc_html_e( 'Only the first time a visitor is assigned to redirect', 'bol-split-testing' ); ?>
									</label><br />
									<label>
										<input type="radio" name="bol_redirect_js_fire" value="every" <?php checked( 'every', $redirect_js_fire ); ?> <?php disabled( ! $can_edit_js ); ?> />
										<?php esc_html_e( 'Every time a redirected visitor lands on the homepage (including repeat visits)', 'bol-split-testing' ); ?>
									</label>
								</fieldset>

								<p style="margin-top: 16px;"><label for="bol_redirect_delay"><strong><?php esc_html_e( 'Redirection Delay (milliseconds)', 'bol-split-testing' ); ?></strong></label></p>
								<input type="number" id="bol_redirect_delay" name="bol_redirect_delay" value="<?php echo (int) $redirect_delay; ?>" min="0" max="5000" class="small-text" <?php disabled( ! $can_edit_js ); ?> />
								<p class="description"><?php esc_html_e( 'Delay redirection by this many milliseconds to give standard tracking scripts (which queue and dispatch requests asynchronously) enough time to complete. Only applies if custom tracking JS is set above. Set to 0 for instant redirection. Default: 250.', 'bol-split-testing' ); ?></p>

								<p style="margin-top: 16px;"><label for="bol_keep_js"><strong><?php esc_html_e( 'When kept on the homepage (Group A)', 'bol-split-testing' ); ?></strong></label></p>
								<textarea id="bol_keep_js" name="bol_keep_js" rows="4" class="large-text code" placeholder="dataLayer.push( { event: 'ab_test_kept' } );" <?php disabled( ! $can_edit_js ); ?>><?php echo esc_textarea( $keep_js ); ?></textarea>
								<p class="description"><?php esc_html_e( 'Fires once, the first time a visitor is assigned to stay on the homepage.', 'bol-split-testing' ); ?></p>

								<div id="bol-csp-warning" class="notice notice-warning inline" style="display: none; margin-top: 12px; margin-left: 0; margin-right: 0;">
									<p></p>
								</div>
							</td>
						</tr>
					</table>

					<p class="submit">
						<input type="submit" name="bol_save_settings" class="button button-primary" value="<?php esc_attr_e( 'Save Settings', 'bol-split-testing' ); ?>" />
					</p>
				</form>
			</div>

			<!-- Statistics Box -->
			<div class="bol-box bol-box-secondary">
				<div>
					<h2><?php esc_html_e( 'Tracking Stats', 'bol-split-testing' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Unique visitor assignments recorded during the active test.', 'bol-split-testing' ); ?></p>

					<table class="widefat striped" style="margin-top: 15px; border: none;">
						<tbody>
							<tr>
								<td style="padding: 10px; font-weight: bold;"><?php esc_html_e( 'Displays (Group A - Homepage):', 'bol-split-testing' ); ?></td>
								<td style="padding: 10px; text-align: right;"><?php echo esc_html( $displays ); ?> (<?php echo esc_html( $display_percent ); ?>%)</td>
							</tr>
							<tr>
								<td style="padding: 10px; font-weight: bold;"><?php esc_html_e( 'Redirects (Group B - Payments):', 'bol-split-testing' ); ?></td>
								<td style="padding: 10px; text-align: right;"><?php echo esc_html( $redirects ); ?> (<?php echo esc_html( $redirect_percent ); ?>%)</td>
							</tr>
							<tr style="border-top: 2px solid #ccd0d4;">
								<td style="padding: 10px; font-weight: bold;"><?php esc_html_e( 'Total Assignments:', 'bol-split-testing' ); ?></td>
								<td style="padding: 10px; text-align: right; font-weight: bold;"><?php echo esc_html( $total ); ?></td>
							</tr>
						</tbody>
					</table>
				</div>

				<div style="margin-top: 30px; border-top: 1px solid #eee; padding-top: 20px;">
					<form method="post" action="" onsubmit="return confirm('<?php echo esc_js( __( 'Are you sure you want to reset all tracking statistics? This cannot be undone.', 'bol-split-testing' ) ); ?>');">
						<?php wp_nonce_field( 'bol_settings_nonce', 'bol_nonce' ); ?>
						<input type="submit" name="bol_reset_stats" class="button button-secondary" style="color: #d63638; border-color: #d63638;" value="<?php esc_attr_e( 'Reset Statistics', 'bol-split-testing' ); ?>" />
					</form>
				</div>
			</div>
		</div>

		<div style="margin-top: 30px; background: #FDE4D2; border-left: 4px solid #F4793A; padding: 15px; border-radius: 4px;">
			<h3><?php esc_html_e( 'Development & Operational Guidelines:', 'bol-split-testing' ); ?></h3>
			<ul style="list-style-type: disc; margin-left: 20px;">
				<li>
					<strong><?php esc_html_e( 'Search Bots Protected:', 'bol-split-testing' ); ?></strong>
					<?php esc_html_e( 'Crawlers from Google, Bing, Yahoo, DuckDuckGo, and others are automatically served the homepage and never redirected or cookie-marked, protecting your SEO profile.', 'bol-split-testing' ); ?>
				</li>
				<li>
					<strong><?php esc_html_e( 'Admin Exclusions:', 'bol-split-testing' ); ?></strong>
					<?php esc_html_e( 'Logged-in administrators are allowed to browse the homepage without triggering the A/B test decision.', 'bol-split-testing' ); ?>
				</li>
				<li>
					<strong><?php esc_html_e( 'Cookie Lifetime:', 'bol-split-testing' ); ?></strong>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: cookie name "bol_landing_variant" wrapped in <code> */
							esc_html__( 'The selection cookie is called %s and has a lifetime of 7 days, ensuring visitors maintain the same layout throughout the A/B test duration.', 'bol-split-testing' ),
							'<code>bol_landing_variant</code>'
						)
					);
					?>
				</li>
			</ul>
		</div>
	</div>
	<?php
}

/**
 * Register settings sub-menu under Tools in WP Admin -- Tools (unlike Settings) is
 * reachable by Editors, so `edit_others_posts` users can manage the split test too.
 */
function bol_register_menu() {
	add_management_page(
		__( 'BOL Split Testing Settings', 'bol-split-testing' ),
		__( 'BOL Split Testing', 'bol-split-testing' ),
		'edit_others_posts',
		'bol-split-testing',
		'bol_settings_page'
	);
}
add_action( 'admin_menu', 'bol_register_menu' );

/**
 * Enqueue the settings-page CSS/JS, scoped to our own admin screen only.
 *
 * @param string $hook Current admin page hook suffix.
 */
function bol_admin_enqueue_scripts( $hook ) {
	if ( 'tools_page_bol-split-testing' !== $hook ) {
		return;
	}

	wp_enqueue_style( 'bol-split-testing-admin', plugins_url( 'assets/css/admin.css', BOL_ST_FILE ), array(), BOL_ST_VERSION );

	// Adds CodeMirror syntax highlighting to the custom tracking JS textareas below. Returns
	// false if the user has disabled syntax highlighting in their profile, in which case the
	// fields simply remain plain textareas -- no separate fallback needed.
	$code_editor_settings = wp_enqueue_code_editor( array( 'type' => 'text/javascript' ) );

	$admin_js_deps = array( 'wp-i18n' );
	if ( $code_editor_settings ) {
		$admin_js_deps[] = 'code-editor';
	}

	wp_enqueue_script( 'bol-split-testing-admin', plugins_url( 'assets/js/admin.js', BOL_ST_FILE ), $admin_js_deps, BOL_ST_VERSION, true );
	wp_set_script_translations( 'bol-split-testing-admin', 'bol-split-testing', plugin_dir_path( BOL_ST_FILE ) . 'languages' );
	wp_localize_script(
		'bol-split-testing-admin',
		'bolAdminData',
		array(
			'siteTz'             => wp_timezone()->getName(),
			'dayLabels'          => array(
				'sun' => __( 'Sun', 'bol-split-testing' ),
				'mon' => __( 'Mon', 'bol-split-testing' ),
				'tue' => __( 'Tue', 'bol-split-testing' ),
				'wed' => __( 'Wed', 'bol-split-testing' ),
				'thu' => __( 'Thu', 'bol-split-testing' ),
				'fri' => __( 'Fri', 'bol-split-testing' ),
				'sat' => __( 'Sat', 'bol-split-testing' ),
			),
			'codeEditorSettings' => $code_editor_settings,
			'homeUrl'            => home_url( '/' ),
			'canEditJs'          => current_user_can( 'unfiltered_html' ),
		)
	);
}
add_action( 'admin_enqueue_scripts', 'bol_admin_enqueue_scripts' );

/**
 * Show Editors and above a toolbar summary of the split test on the homepage,
 * since they're bypassed from the test itself and never see a rolled variant.
 * Also surfaces conditionally-enabled tests that are configured but currently
 * outside their schedule window, since those are otherwise invisible to staff.
 *
 * @param WP_Admin_Bar $wp_admin_bar Core admin bar instance.
 */
function bol_admin_bar_menu( $wp_admin_bar ) {
	if ( is_admin() || ! is_front_page() ) {
		return;
	}

	if ( ! bol_is_privileged_user() ) {
		return;
	}

	$status = bol_get_status();
	if ( 'disabled' === $status ) {
		return;
	}

	$percentage = (int) get_option( 'bol_percentage', 50 );
	$target_url = get_option( 'bol_target_url', 'https://payments.example.com' );

	if ( bol_is_test_active() ) {
		/* translators: %d: percentage of visitors currently redirected to the payments app */
		$title = sprintf( __( 'A/B Test: %d%% &rarr; Payments', 'bol-split-testing' ), $percentage );
		/* translators: %d: percentage of visitors currently redirected to the payments app */
		$meta_title = sprintf( __( '%d%% of visitors are currently redirected to the payments app. Click to preview it.', 'bol-split-testing' ), $percentage );
	} else {
		// 'conditional' status, but outside the configured schedule window right now.
		$title = __( 'A/B Test: Scheduled (inactive)', 'bol-split-testing' );
		/* translators: %d: percentage of visitors that will be redirected once the schedule window reopens */
		$meta_title = sprintf( __( 'Conditionally enabled at %d%%, but outside the configured schedule right now -- all visitors are seeing the homepage. Click to preview the payments app.', 'bol-split-testing' ), $percentage );
	}

	$wp_admin_bar->add_node(
		array(
			'id'    => 'bol-split-testing',
			'title' => $title,
			'href'  => esc_url( $target_url ),
			'meta'  => array(
				'title'  => $meta_title,
				'target' => '_blank',
				'rel'    => 'noopener noreferrer',
			),
		)
	);
}
add_action( 'admin_bar_menu', 'bol_admin_bar_menu', 100 );

/**
 * Register privacy policy suggestions for the plugin.
 */
function bol_add_privacy_policy_content() {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}

	$content = sprintf(
		'<p>%s</p>',
		sprintf(
			/* translators: %s: cookie name "bol_landing_variant" wrapped in <code> */
			esc_html__( 'This website utilizes the BOL Split Testing plugin to conduct A/B testing and optimize user experience. To ensure you receive a consistent layout, the plugin sets a local cookie on your browser named %s. This cookie holds no personally identifiable information (only the name of the layout variant you have been assigned, e.g., Group A or Group B) and persists for 7 days.', 'bol-split-testing' ),
			'<code>bol_landing_variant</code>'
		)
	);
	$content .= sprintf(
		'<p>%s</p>',
		esc_html__( 'Anonymous aggregate redirection and display tallies are logged to help us analyze the performance of our site layouts. No personal data is collected, stored, or shared during this process.', 'bol-split-testing' )
	);

	wp_add_privacy_policy_content(
		__( 'BOL Split Testing', 'bol-split-testing' ),
		wp_kses_post( $content )
	);
}
add_action( 'admin_init', 'bol_add_privacy_policy_content' );

