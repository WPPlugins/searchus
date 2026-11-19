<?php
/**
 * Setup Wizard — guided onboarding for new users (Phase A: Activation).
 *
 * State is stored in wp_options as fw_si_setup_wizard_state.
 * Driver.js (bundled in admin/vendor/driver/) powers the step highlights.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* =========================================================
   WIZARD STATE HELPERS
========================================================= */

/**
 * Default wizard state shape.
 */
function fw_si_wizard_state_defaults(): array {
	return [
		'phase'     => 'a',
		'step'      => 0,
		'completed' => false,
		'dismissed' => false,
	];
}

function fw_si_get_wizard_state(): array {
	$state = get_option( 'fw_si_setup_wizard_state', [] );
	if ( ! is_array( $state ) ) {
		$state = [];
	}
	return array_merge( fw_si_wizard_state_defaults(), $state );
}

function fw_si_update_wizard_state( array $partial ): array {
	$state = fw_si_get_wizard_state();
	$state = array_merge( $state, $partial );
	update_option( 'fw_si_setup_wizard_state', $state, false );
	wp_cache_delete( 'fw_si_setup_wizard_state', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	return $state;
}

function fw_si_is_wizard_active(): bool {
	$state = fw_si_get_wizard_state();
	return ! $state['completed'] && ! $state['dismissed'];
}

/**
 * Localized strings for admin/js/setup-wizard.js (passed via wp_localize_script).
 *
 * @return array<string, mixed>
 */
function fw_si_wizard_get_script_i18n(): array {
	return [
		'welcomeTitle'    => __( 'Welcome to SearchUs by FunnelWon', 'searchus' ),
		'welcomeIntro'    => __( 'Let’s get your site search up and running in just a few steps.', 'searchus' ),
		'welcomeQuestion' => __( 'Do you already have a SearchUs API key?', 'searchus' ),
		'btnHasKey'       => __( 'Yes, I Have an API Key', 'searchus' ),
		'btnNeedRegister' => __( 'No, I need to register (Get FREE account)', 'searchus' ),
		'skipWizard'      => __( 'Skip Setup Wizard', 'searchus' ),
		'leaveTitle'      => __( 'Leave setup?', 'searchus' ),
		'leaveBody'       => __( 'You can pick this up later, or turn the walkthrough off for this site.', 'searchus' ),
		'leaveLater'      => __( 'Continue Setup Later', 'searchus' ),
		'leaveForever'    => __( 'Exit Setup Forever', 'searchus' ),
		'phaseA'          => [
			'registerTitle' => __( 'Step 1: Create Your Account', 'searchus' ),
			'registerDesc'  => __( 'Enter your email and a password to register. We will email a 6-digit code — type it on this screen to verify, then activate with your API key.', 'searchus' ),
			'licenseTitle'  => __( 'Enter Your API Key', 'searchus' ),
			'licenseDesc'   => __( 'Paste your API key below, select your environment type, and click Activate.', 'searchus' ),
			'checkEmailTitle' => __( 'Enter Your 6-Digit Code', 'searchus' ),
			'checkEmailDesc'  => __( 'Check your email for the 6-digit code and type it here. After it verifies, your API key is filled in below — select an environment and click Activate.', 'searchus' ),
		],
		'phaseB'          => [
			'nextBtn'  => __( 'Next →', 'searchus' ),
			'unlockBtn' => __( 'Unlock Settings', 'searchus' ),
			'prevBtn'  => __( '← Back', 'searchus' ),
			'doneBtn'  => __( 'Finish Setup', 'searchus' ),
			'steps'    => [
				[
					'title'       => __( 'Step 1 of 11 — Unlock Settings', 'searchus' ),
					'description' => __( 'Settings are locked by default to prevent accidental changes. Click this button to unlock and enable editing. You’ll need to unlock before making any configuration changes.', 'searchus' ),
				],
				[
					'title'       => __( 'Step 2 of 11 — Save Changes', 'searchus' ),
					'description' => __( 'After making any settings changes, always click Save Changes here. Your changes won’t take effect until saved.', 'searchus' ),
				],
				[
					'title'       => __( 'Step 3 of 11 — Crawl Settings', 'searchus' ),
					'description' => __( 'This is where you define what content gets crawled into the search index — pages, posts, products, and media. Choose what your visitors can find.', 'searchus' ),
				],
				[
					'title'       => __( 'Step 4 of 11 — Ranking', 'searchus' ),
					'description' => __( 'Ranking is pre-tuned with sensible defaults, but you can fine-tune weights and multipliers to match your specific content. Most sites won’t need to change anything here.', 'searchus' ),
				],
				[
					'title'       => __( 'Step 5 of 11 — Intent & Synonyms', 'searchus' ),
					'description' => __( 'Manage synonyms so searches for “laptop” also find “notebook.” Intent detection helps understand what visitors are really looking for and improves result relevance.', 'searchus' ),
				],
				[
					'title'       => __( 'Step 6 of 11 — Search Results (SERP)', 'searchus' ),
					'description' => __( 'Under Results → Design & UX, control how search results display to your visitors. Fine-tune the layout, colors, highlight, and style to match your site’s design.', 'searchus' ),
				],
				[
					'title'       => __( 'Step 7 of 11 — Smart 404s', 'searchus' ),
					'description' => __( 'Instead of showing a generic 404 page on broken links, Smart 404s detect visitor intent and display pages that match — giving your visitors a much better experience.', 'searchus' ),
				],
				[
					'title'       => __( 'Step 8 of 11 — Analytics', 'searchus' ),
					'description' => __( 'See what your visitors are searching for, which searches return zero results, and what they’re clicking on. Use this data to improve your content and search experience.', 'searchus' ),
				],
				[
					'title'       => __( 'Step 9 of 11 — Plugin Settings', 'searchus' ),
					'description' => __( 'Manage your subscription, save or restore configurations, manage search cache, and access other plugin-level settings here.', 'searchus' ),
				],
				[
					'title'       => __( 'Step 10 of 11 — Auto-Crawl', 'searchus' ),
					'description' => __( 'When enabled, pages that are added or edited are automatically crawled to keep your search results up to date. No manual action needed — your index stays current.', 'searchus' ),
				],
				[
					'title'       => __( 'Step 11 of 11 — Full Reindex', 'searchus' ),
					'description' => __( 'This triggers a full reindex of your entire site. Use it after initial setup or if you’ve made major content changes. Your site remains searchable while the reindex runs.', 'searchus' ),
				],
			],
		],
	];
}

/* =========================================================
   AJAX — SAVE WIZARD STEP
========================================================= */

add_action( 'wp_ajax_fw_si_wizard_save_state', function () {
	check_ajax_referer( 'fw_si_wizard_state', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( [ 'message' => 'Unauthorized' ] );
	}

	$phase     = isset( $_POST['phase'] ) ? sanitize_text_field( wp_unslash( $_POST['phase'] ) ) : null;
	$step      = isset( $_POST['step'] ) ? (int) $_POST['step'] : null;
	$completed = isset( $_POST['completed'] ) ? ( $_POST['completed'] === 'true' || $_POST['completed'] === '1' ) : null;
	$dismissed = isset( $_POST['dismissed'] ) ? ( $_POST['dismissed'] === 'true' || $_POST['dismissed'] === '1' ) : null;

	$partial = [];
	if ( $phase !== null ) {
		$partial['phase'] = $phase;
	}
	if ( $step !== null ) {
		$partial['step'] = $step;
	}
	if ( $completed !== null ) {
		$partial['completed'] = $completed;
	}
	if ( $dismissed !== null ) {
		$partial['dismissed'] = $dismissed;
	}

	$state = fw_si_update_wizard_state( $partial );
	wp_send_json_success( [ 'state' => $state ] );
} );

/* =========================================================
   AJAX — RESTART WIZARD
========================================================= */

add_action( 'wp_ajax_fw_si_wizard_restart', function () {
	check_ajax_referer( 'fw_si_wizard_restart', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( [ 'message' => 'Unauthorized' ] );
	}

	$state = fw_si_update_wizard_state( fw_si_wizard_state_defaults() );
	wp_send_json_success( [ 'state' => $state ] );
} );

/* =========================================================
   RESTART WIZARD (GET + nonce) — unlicensed only
   Lets merchants reopen Phase A when dismissed; no Driver required.
========================================================= */

add_action(
	'admin_init',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! isset( $_GET['page'] ) || sanitize_key( wp_unslash( $_GET['page'] ) ) !== 'searchus' ) {
			return;
		}
		if ( ! isset( $_GET['fw_si_restart_wizard'] ) || sanitize_key( wp_unslash( (string) $_GET['fw_si_restart_wizard'] ) ) !== '1' ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'fw_si_restart_wizard' ) ) {
			return;
		}
		if ( function_exists( 'fw_si_is_license_activated' ) && fw_si_is_license_activated() ) {
			return;
		}
		update_option( 'fw_si_setup_wizard_state', fw_si_wizard_state_defaults(), false );
		wp_cache_delete( 'fw_si_setup_wizard_state', 'options' );
		wp_safe_redirect( admin_url( 'admin.php?page=searchus' ) );
		exit;
	},
	1
);

/* =========================================================
   ENQUEUE WIZARD ASSETS (admin page only)
========================================================= */

add_action( 'admin_enqueue_scripts', function ( string $hook ) {
	if ( $hook !== 'toplevel_page_searchus' ) {
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$is_activated = function_exists( 'fw_si_is_license_activated' ) && fw_si_is_license_activated();

	// Auto-initialize wizard state for existing installs that haven't gone through it yet.
	if ( get_option( 'fw_si_setup_wizard_state' ) === false && ! $is_activated ) {
		update_option( 'fw_si_setup_wizard_state', fw_si_wizard_state_defaults() );
	}

	// Phase B restart (FAQs link) needs Driver + wizard JS even when the tour was completed or dismissed.
	if ( ! fw_si_is_wizard_active() && ! $is_activated ) {
		return;
	}

	$plugin_dir = defined( 'FW_SI_PLUGIN_DIR' ) ? FW_SI_PLUGIN_DIR : dirname( __DIR__ );
	$plugin_url = plugin_dir_url( $plugin_dir . '/fw-search-indexer.php' );

	$driver_js_path  = $plugin_dir . '/admin/vendor/driver/driver.js';
	$driver_css_path = $plugin_dir . '/admin/vendor/driver/driver.css';
	$wizard_js_path  = $plugin_dir . '/admin/js/setup-wizard.js';
	$wizard_css_path = $plugin_dir . '/admin/css/setup-wizard.css';

	wp_enqueue_style(
		'fw-si-driver-css',
		$plugin_url . 'admin/vendor/driver/driver.css',
		[],
		file_exists( $driver_css_path ) ? (string) filemtime( $driver_css_path ) : '1.4.0'
	);

	wp_enqueue_style(
		'fw-si-wizard-css',
		$plugin_url . 'admin/css/setup-wizard.css',
		[ 'fw-si-driver-css' ],
		file_exists( $wizard_css_path ) ? (string) filemtime( $wizard_css_path ) : '1.0.0'
	);

	wp_enqueue_script(
		'fw-si-driver-js',
		$plugin_url . 'admin/vendor/driver/driver.js',
		[],
		file_exists( $driver_js_path ) ? (string) filemtime( $driver_js_path ) : '1.4.0',
		true
	);

	wp_enqueue_script(
		'fw-si-wizard-js',
		$plugin_url . 'admin/js/setup-wizard.js',
		[ 'fw-si-driver-js' ],
		file_exists( $wizard_js_path ) ? (string) filemtime( $wizard_js_path ) : '1.0.0',
		true
	);

	wp_localize_script(
		'fw-si-wizard-js',
		'fwSiWizard',
		[
			'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
			'stateNonce'   => wp_create_nonce( 'fw_si_wizard_state' ),
			'restartNonce' => wp_create_nonce( 'fw_si_wizard_restart' ),
			'state'        => fw_si_get_wizard_state(),
			'isActivated'  => $is_activated,
			'i18n'         => fw_si_wizard_get_script_i18n(),
		]
	);
}, 20 );

/* =========================================================
   SET WIZARD STATE ON PLUGIN ACTIVATION (first install only)
========================================================= */

if ( defined( 'FW_SI_PLUGIN_DIR' ) ) {
	register_activation_hook(
		FW_SI_PLUGIN_DIR . '/fw-search-indexer.php',
		function () {
			$existing = get_option( 'fw_si_setup_wizard_state' );
			if ( $existing !== false ) {
				return;
			}
			update_option( 'fw_si_setup_wizard_state', fw_si_wizard_state_defaults() );
		}
	);
}
