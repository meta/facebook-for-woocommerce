# Meta for WooCommerce: Configure Hold/Release Signals with Complianz

This guide explains how to connect Complianz to the Hold/Release Signals feature in Meta for WooCommerce. It provides a technical implementation that starts signal delivery in the state that matches the visitor's Complianz choice and responds when that choice changes.

The setup treats Complianz's **Marketing** category as permission to send Meta Signals. If Complianz reports that Marketing is allowed, signal delivery is active. If Complianz reports that Marketing is denied, signal delivery stays held.

Hold/Release Signals does not provide a cookie banner or determine whether permission is required. Complianz applies the site's regional configuration and stores the visitor's choice; this integration communicates Complianz's result to Meta for WooCommerce.

## Before you begin

Confirm that:

* Meta for WooCommerce is installed and connected to Meta.
* Complianz is installed and its cookie banner is configured.
* Complianz uses the **Marketing** category for Meta Signals.
* You can add a file to the site's `wp-content` directory.

The example expects the current Complianz interfaces:

* The PHP function `cmplz_has_consent( 'marketing' )`.
* The browser function `window.cmplz_has_consent( 'marketing' )`.
* The `cmplz_status_change` browser event.
* Event details containing `category` and `value`.
* The PHP function `cmplz_dnt_enabled()` and the Complianz option `respect_dnt`, which tell whether a browser privacy signal applies.
* The `cmplz_cookie_banner_data` browser event, which Complianz sends once while it starts.
* The browser functions `window.cmplz_set_consent()` and `window.cmplz_set_banner_status()`.
* The `cmplz_policy_id` cookie and the PHP method `COMPLIANZ::$banner_loader->get_active_policy_id()`, which give the policy number of the stored choice and the current one.
* The PHP method `COMPLIANZ::$banner_loader->get_cookie_path()`, which gives the path of the Complianz cookies.

The implementation was prepared against Complianz 7.5.3.1. If the site uses a substantially different version, confirm these interfaces before adapting the example.

### Configure the Complianz banner

Complete the Complianz setup wizard before adding the integration. In the wizard:

1. Select the region and the opt-in or opt-out behavior that apply to the site. For an opt-in flow, use an opt-in configuration such as the EU region or another Complianz option that requires permission before Marketing is allowed.
2. Confirm that the site uses advertising or marketing cookies so the Marketing category appears in the banner.
3. Enable the cookie banner and cookie blocker, then finish the wizard.

Do not select a region only to force a particular test result. The site's Complianz configuration should reflect the regions it targets and its privacy requirements.

For an opt-in test, open a private browser window before making a choice and confirm:

```js
window.cmplz_has_consent( 'marketing' );
```

The result should be `false`. If it is `true`, review Complianz's region settings and its opt-in or opt-out type before continuing.

### Avoid overlapping script blocking

Complianz can detect Facebook for WooCommerce and separately block matching browser scripts until Marketing is allowed. Hold/Release Signals needs Meta for WooCommerce's browser helper to load while signal delivery is held so eligible current-page events can be kept temporarily in memory.

For this setup, go to **Complianz > Integrations > Plugins** and disable the automatic **Facebook for WooCommerce** integration. Also check the Complianz Script Center for a custom rule that blocks `wc-facebook-signals`, `FacebookSignals` or the Meta for WooCommerce event scripts.

Complianz can also delay the Meta Pixel base code as a social media service. In the wizard, under **Services**, the question **Select which social media are used on the website.** lists Facebook, and Complianz can preselect it when it finds the Meta Pixel on the site. With Facebook selected there, Complianz keeps the Meta Pixel base code from running until Marketing is allowed, even when the plugin integration is disabled. Meta for WooCommerce starts the Meta Pixel as soon as Complianz runs the base code, so signals are held and released as this guide describes. If Meta for WooCommerce is the only Facebook service on the site, you can clear the Facebook selection in that question.

This does not make signal delivery active before permission. The must-use plugin below establishes the held state before Meta for WooCommerce processes the page. The Meta Pixel library itself may still load while signals are held; the important check is whether event delivery remains held.

## How Complianz controls Hold/Release Signals

Complianz remains the source of the visitor's choice. The integration translates the result of Complianz's Marketing check into the state used by Meta for WooCommerce:

* `held` means signal delivery is on hold.
* `active` means signal delivery is active.

The backend asks Complianz directly whether Marketing is allowed:

```php
cmplz_has_consent( 'marketing' );
```

The result is region-aware. For an opt-in configuration, Marketing normally remains denied until the visitor allows it. For an opt-out configuration, Complianz may report Marketing as allowed before a category cookie exists. The integration follows that Complianz result instead of imposing a separate rule.

Complianz also numbers its policy. It raises the number when a change to its settings requires visitors to make their choice again, and it stores the number with each visitor's choice in the `cmplz_policy_id` cookie. A choice that was stored under an older number is withdrawn by Complianz in the browser, after the page has loaded. The integration checks the number itself, so a page starts held when the stored choice belongs to an older policy.

Complianz can also be set to respect Global Privacy Control and Do Not Track (**Respect Do Not Track and Global Privacy Control?** in the Complianz wizard). For a browser that sends one of these signals, Complianz then shows no banner and counts only a choice the visitor has stored, also in an opt-out region. Complianz applies this rule in the browser. The integration applies the same rule on the backend, so such a visitor starts held unless Marketing was allowed explicitly.

### State model

| Complianz result | Meta state | What happens |
| :--- | :--- | :--- |
| Marketing is not allowed | `held` | Signals stay held. |
| Marketing is allowed | `active` | Signals are released and begin sending normally. |
| The visitor changes Marketing from allowed to denied | Transitioning to `held` | The integration holds signals and reloads the page so the held state takes effect right away. |
| The visitor changes Marketing from denied to allowed | `active` | Signals are released again and eligible current-page events can be sent. |

The integration uses these first-party cookies:

| Cookie | Purpose |
| :--- | :--- |
| Complianz category cookies, normally including `cmplz_marketing` | Store the visitor's Complianz choices. Complianz can use a different prefix on some multisite configurations. |
| `cmplz_policy_id` | Stores the number of the Complianz policy that the visitor's choices were made under. |
| `wc_facebook_signals_state` | Stores whether Meta Signals are `held` or `active`. |
| Cookies whose name starts with `meta_wc_signals_page_` | Set by this integration, one for every page that WordPress generates, with or without a full-page cache. The name ends with a random value that is also printed into the page. The cookie tells the script in that page that the page was generated for the current request, and what the backend decided for it. It contains only that decision, lasts for one minute at most, and is removed by the page as soon as it has been read. See [Choosing the starting state in the browser](#choosing-the-starting-state-in-the-browser). |

The Meta state cookie contains only the current state. It does not contain event data. The integration recalculates the state through Complianz on each request that reaches WordPress. A full-page cache can serve a page without running the integration. If the site uses one, also follow [Sites that use a full-page cache](#sites-that-use-a-full-page-cache).

This state model applies to visitor activity on the website's public pages. Backend, administrator and scheduled activity is outside this browser permission flow.

## How the integration works

The integration has three parts:

1. Backend code asks Complianz whether Marketing is allowed and establishes the signal state before public-page events are processed.
2. A small script at the top of each page chooses the state in which that page starts in the browser.
3. Browser code responds when Complianz changes the Marketing choice.

All three parts are required, on sites with and without a page cache, and all of them are in the one file below. The backend code prevents eligible public-page Pixel and Conversions API events from being sent when Complianz reports that Marketing is denied. The browser code can release eligible recent events from the current page after permission is granted and can apply a new hold after permission is withdrawn.

## Add the integration as a must-use plugin

A must-use plugin is appropriate for this integration because it loads before regular plugins, does not depend on the active theme and cannot be accidentally deactivated from the regular Plugins page.

Do not add this code directly to Meta for WooCommerce, Complianz or the active theme. Plugin and theme updates may overwrite it.

### 1. Create the must-use plugins folder

Inside `wp-content`, create the following folder if it does not already exist:

```text
wp-content/mu-plugins
```

WordPress automatically loads PHP files placed directly inside this folder. It does not automatically discover plugin files inside nested folders.

### 2. Create the integration file

Create this file:

```text
wp-content/mu-plugins/meta-complianz-signals.php
```

Add the following code:

```php
<?php
/**
 * Plugin Name: Meta for WooCommerce Hold/Release Signals for Complianz
 * Description: Connects Complianz Marketing permission to Meta for WooCommerce signal delivery.
 */

defined( 'ABSPATH' ) || exit;

/**
 * The prefix of the Complianz cookie names.
 *
 * @return string
 */
function meta_for_woocommerce_complianz_cookie_prefix() {
	if (
		class_exists( 'COMPLIANZ' ) &&
		isset( COMPLIANZ::$banner_loader ) &&
		method_exists( COMPLIANZ::$banner_loader, 'get_cookie_prefix' )
	) {
		return (string) COMPLIANZ::$banner_loader->get_cookie_prefix();
	}

	return 'cmplz_';
}

/**
 * Read a Complianz cookie, such as "marketing" or "policy_id".
 *
 * @param string $name The cookie name without the Complianz prefix.
 * @return string The value, or an empty string if the cookie is missing.
 */
function meta_for_woocommerce_complianz_cookie( $name ) {
	$cookie_name = meta_for_woocommerce_complianz_cookie_prefix() . $name;

	return isset( $_COOKIE[ $cookie_name ] )
		&& is_string( $_COOKIE[ $cookie_name ] )
			? sanitize_text_field( wp_unslash( $_COOKIE[ $cookie_name ] ) )
			: '';
}

/**
 * The number of the Complianz policy that visitors are currently asked about.
 *
 * @return int The number, or 0 if Complianz is unavailable.
 */
function meta_for_woocommerce_complianz_current_policy() {
	if (
		class_exists( 'COMPLIANZ' ) &&
		isset( COMPLIANZ::$banner_loader ) &&
		method_exists( COMPLIANZ::$banner_loader, 'get_active_policy_id' )
	) {
		return (int) COMPLIANZ::$banner_loader->get_active_policy_id();
	}

	return 0;
}

/**
 * Whether the visitor's stored choice belongs to an older Complianz policy.
 * Complianz withdraws such a choice only later, in the browser.
 *
 * @return bool
 */
function meta_for_woocommerce_complianz_choice_is_outdated() {
	$current = meta_for_woocommerce_complianz_current_policy();
	$stored  = meta_for_woocommerce_complianz_cookie( 'policy_id' );

	// Like Complianz, accept a choice that has no policy number stored.
	if ( 0 === $current || '' === $stored ) {
		return false;
	}

	return (int) $stored !== $current;
}

/**
 * Whether Complianz currently allows the Marketing category. If Complianz
 * is unavailable, signals stay held.
 *
 * @return bool
 */
function meta_for_woocommerce_complianz_allows_marketing() {
	if ( meta_for_woocommerce_complianz_choice_is_outdated() ) {
		return false;
	}

	// Complianz is not among the loaded plugins: keep signals held.
	if (
		did_action( 'plugins_loaded' ) &&
		! function_exists( 'cmplz_has_consent' )
	) {
		return false;
	}

	if ( did_action( 'init' ) ) {
		// Complianz's result always counts, including a denial that another
		// plugin or the site's own code adds through its filter.
		$allowed = (bool) cmplz_has_consent( 'marketing' );

		// With Global Privacy Control or Do Not Track respected, Complianz
		// requires a stored choice, but applies this in the browser alone.
		if (
			$allowed &&
			function_exists( 'cmplz_dnt_enabled' ) &&
			cmplz_dnt_enabled()
		) {
			$allowed = 'allow' === meta_for_woocommerce_complianz_cookie( 'marketing' );
		}

		return $allowed;
	}

	// Before init, Complianz cannot answer yet. Use the stored value.
	return 'allow' === meta_for_woocommerce_complianz_cookie( 'marketing' );
}

/**
 * Keep public-page signal delivery held unless Complianz allows Marketing.
 *
 * @param bool $held Whether another integration already holds signals.
 * @return bool
 */
function meta_for_woocommerce_complianz_hold_without_marketing( $held ) {
	return $held
		|| ! meta_for_woocommerce_complianz_allows_marketing();
}

// PHP_INT_MAX: runs after callbacks with a lower priority, so that they
// cannot remove the Complianz hold.
add_filter(
	'facebook_signals_held',
	'meta_for_woocommerce_complianz_hold_without_marketing',
	PHP_INT_MAX
);

/**
 * Whether signals are held for this visitor. Complianz is asked first, so
 * that a callback on "facebook_signals_held" can add a hold but not remove
 * the Complianz one.
 *
 * @return bool
 */
function meta_for_woocommerce_complianz_signals_are_held() {
	if ( ! meta_for_woocommerce_complianz_allows_marketing() ) {
		return true;
	}

	return (bool) apply_filters( 'facebook_signals_held', false );
}

/**
 * Store the signal state for this request and for the browser.
 *
 * @param string $state 'held' or 'active'.
 */
function meta_for_woocommerce_complianz_store_state( $state ) {
	// Make the state available during the current PHP request.
	$_COOKIE['wc_facebook_signals_state'] = $state;

	if ( headers_sent() ) {
		return;
	}

	// Make the state available to JavaScript and later page requests.
	foreach ( meta_for_woocommerce_complianz_state_cookie_places() as $place ) {
		setcookie(
			'wc_facebook_signals_state',
			$state,
			array(
				'expires'  => time() + YEAR_IN_SECONDS,
				'path'     => $place['path'],
				'domain'   => $place['domain'],
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);
	}
}

/**
 * The places where the state cookie is stored. The browser code of Meta for
 * WooCommerce uses the path "/", its backend the cookie path and domain of
 * WordPress. On a store in a subdirectory these are two cookies, and the
 * integration writes both.
 *
 * @return array[] Each with a 'path' and a 'domain'.
 */
function meta_for_woocommerce_complianz_state_cookie_places() {
	$places = array(
		array(
			'path'   => '/',
			'domain' => '',
		),
	);

	$path   = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
	$domain = defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '';

	if ( '/' !== $path || '' !== $domain ) {
		$places[] = array(
			'path'   => $path,
			'domain' => $domain,
		);
	}

	return $places;
}

/**
 * Start the current page in the state that matches the Complianz choice and
 * the site's other hold rules.
 */
function meta_for_woocommerce_complianz_set_initial_state() {
	meta_for_woocommerce_complianz_store_state(
		meta_for_woocommerce_complianz_signals_are_held()
			? 'held'
			: 'active'
	);
}

// Wait until Complianz is ready. A hold rule from other code must be
// attached before this runs, also for "admin-ajax.php" requests.
add_action(
	'init',
	'meta_for_woocommerce_complianz_set_initial_state',
	1
);

/**
 * Withdraw a Marketing permission that belongs to an older Complianz policy.
 *
 * Complianz does this itself, except when it allows statistics without
 * asking: then it keeps the old permission. This script notes the older
 * permission before Complianz starts and denies Marketing through Complianz
 * if the permission is still stored afterwards.
 */
add_action(
	'wp_head',
	function () {
		$policy = meta_for_woocommerce_complianz_current_policy();

		if ( 0 === $policy ) {
			return;
		}

		$prefix = meta_for_woocommerce_complianz_cookie_prefix();
		?>
<script id="meta-wc-signals-policy-renewal" data-category="functional">
( function () {
	'use strict';

	var choiceCookie = <?php echo wp_json_encode( $prefix . 'marketing' ); ?>;
	var policyCookie = <?php echo wp_json_encode( $prefix . 'policy_id' ); ?>;
	var policy       = <?php echo (int) $policy; ?>;

	function readCookie( name ) {
		var parts = document.cookie ? document.cookie.split( '; ' ) : [];

		for ( var i = 0; i < parts.length; i++ ) {
			if ( parts[ i ].indexOf( name + '=' ) === 0 ) {
				return parts[ i ].substring( name.length + 1 );
			}
		}

		return '';
	}

	// Whether the stored Marketing permission belongs to an older policy.
	// Like Complianz, accept a permission that has no policy number stored.
	function permissionIsOlder() {
		var storedPolicy = readCookie( policyCookie );

		return readCookie( choiceCookie ) === 'allow' &&
			storedPolicy !== '' &&
			parseInt( storedPolicy, 10 ) !== policy;
	}

	// Read the cookies before Complianz starts: it can store the current
	// policy number while it starts.
	var older = permissionIsOlder();
	var done  = false;

	function whenComplianzHasStarted() {
		if ( done ) {
			return;
		}

		done = true;

		if ( ! older ) {
			return;
		}

		// Act only if the old permission is still stored. When Complianz has
		// withdrawn it, the visitor's stored choice must not change.
		if (
			typeof window.cmplz_has_consent !== 'function' ||
			typeof window.cmplz_set_consent !== 'function' ||
			readCookie( choiceCookie ) !== 'allow' ||
			! window.cmplz_has_consent( 'marketing' )
		) {
			return;
		}

		if ( typeof window.cmplz_set_banner_status === 'function' ) {
			window.cmplz_set_banner_status( 'show' );
		}

		window.cmplz_set_consent( 'marketing', 'deny' );
	}

	// Complianz sends one of these events when it has started. The first of
	// the two is used.
	document.addEventListener( 'cmplz_cookie_banner_data', whenComplianzHasStarted );
	document.addEventListener( 'cmplz_cookie_warning_loaded', whenComplianzHasStarted );
} )();
</script>
		<?php
	},
	1
);

/**
 * Refuse a release while signals are held for this visitor. The backend
 * checks the request with the visitor's cookies and every hold rule before
 * Meta for WooCommerce applies the new state.
 */
function meta_for_woocommerce_complianz_check_release() {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nothing is changed here. Meta for WooCommerce verifies the nonce before it changes the state.
	$state = isset( $_POST['state'] )
		? sanitize_text_field( wp_unslash( $_POST['state'] ) )
		: '';

	if (
		'active' !== $state ||
		! meta_for_woocommerce_complianz_signals_are_held()
	) {
		return;
	}

	// Store the refusal, so that the cookie and the page agree again.
	meta_for_woocommerce_complianz_store_state( 'held' );

	wp_send_json_error(
		array(
			'message' => 'Signals are held for this visitor.',
		),
		403
	);
}

add_action(
	'wp_ajax_wc_facebook_update_signals_state',
	'meta_for_woocommerce_complianz_check_release',
	0
);

add_action(
	'wp_ajax_nopriv_wc_facebook_update_signals_state',
	'meta_for_woocommerce_complianz_check_release',
	0
);

/**
 * React when the visitor changes their Complianz Marketing choice.
 */
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( ! wp_script_is( 'wc-facebook-signals', 'enqueued' ) ) {
			return;
		}

		$script = <<<'JS'
( function () {
	'use strict';

	function reportError( action, error ) {
		if (
			window.console &&
			typeof window.console.error === 'function'
		) {
			window.console.error(
				'Meta for WooCommerce could not ' +
					action +
					' signals.',
				error
			);
		}
	}

	function reloadPage() {
		// A newer choice has released signals: an active page needs no reload.
		if ( currentState() !== 'held' ) {
			return;
		}

		window.location.reload();
	}

	// The release that this page has started and that has not finished yet.
	// Shared with the script that chooses the starting state.
	var tracker = window.metaWcSignalsTracker = window.metaWcSignalsTracker || {
		lastRelease: 0,
		pendingRelease: 0,
	};

	function startRelease() {
		var id = ++tracker.lastRelease;

		tracker.pendingRelease = id;

		function finished() {
			if ( tracker.pendingRelease === id ) {
				tracker.pendingRelease = 0;
			}
		}

		return window.fbwcsignal.release().then(
			function ( response ) {
				finished();
				return response;
			},
			function ( error ) {
				finished();
				throw error;
			}
		);
	}

	function startHold() {
		// The hold makes Meta for WooCommerce discard the response of a
		// release that is still on its way.
		tracker.pendingRelease = 0;

		return window.fbwcsignal.hold();
	}

	// The state of this page. The cookie is shared between browser tabs.
	function currentState() {
		// Treat the page as active from the moment a release starts, so that
		// a withdrawal in the meantime is not skipped.
		if ( tracker.pendingRelease ) {
			return 'active';
		}

		var api = window.FacebookSignals;

		if ( api && typeof api._held === 'boolean' ) {
			return api._held ? 'held' : 'active';
		}

		return window.fbwcsignal.getState();
	}

	// Hold this page after a withdrawal somewhere else. This never releases
	// signals and does not reload the page.
	function holdOpenPage() {
		if (
			! window.fbwcsignal ||
			typeof window.fbwcsignal.getState !== 'function' ||
			typeof window.fbwcsignal.hold !== 'function' ||
			currentState() !== 'active'
		) {
			return;
		}

		startHold().catch(
			function ( error ) {
				reportError( 'hold', error );
			}
		);
	}

	// The script that chooses the starting state uses this function too.
	tracker.holdOpenPage = holdOpenPage;

	// Tell the pages of the store that are open in other tabs that the
	// visitor does not allow signals.
	function announceHold() {
		if ( typeof tracker.announceHold === 'function' ) {
			tracker.announceHold();
		}
	}

	function updateMetaTracking( allowed ) {
		if (
			! window.fbwcsignal ||
			typeof window.fbwcsignal.getState !== 'function' ||
			typeof window.fbwcsignal.hold !== 'function' ||
			typeof window.fbwcsignal.release !== 'function'
		) {
			return;
		}

		var desired = allowed ? 'active' : 'held';

		// Announce a denial even when this page is held already: a page in
		// another tab can be active while this one is not.
		if ( ! allowed ) {
			announceHold();
		}

		if (
			currentState() === desired &&
			// A held page with a state cookie that says active: another tab
			// has released signals since. Store the hold again.
			( allowed || window.fbwcsignal.getState() !== 'active' )
		) {
			return;
		}

		if ( allowed ) {
			startRelease().catch(
				function ( error ) {
					reportError( 'release', error );
				}
			);
			return;
		}

		startHold().then(
			reloadPage,
			function ( error ) {
				reportError( 'hold', error );
				reloadPage();
			}
		);
	}

	document.addEventListener(
		'cmplz_status_change',
		function ( event ) {
			if (
				! event.detail ||
				event.detail.category !== 'marketing'
			) {
				return;
			}

			if (
				event.detail.value === 'allow' &&
				typeof tracker.grantedOnPage === 'function'
			) {
				// Tell the script that chooses the starting state.
				tracker.grantedOnPage();
			}

			updateMetaTracking( event.detail.value === 'allow' );
		}
	);

	// Ask Complianz only when it has started: before that, it does not know
	// the region yet.
	function holdIfPermissionIsGone() {
		if (
			! tracker.complianzStarted ||
			typeof window.cmplz_has_consent !== 'function'
		) {
			return;
		}

		if ( ! window.cmplz_has_consent( 'marketing' ) ) {
			// Remember the hold, so that this page is not released by itself
			// when it has loaded.
			if ( typeof tracker.rememberHold === 'function' ) {
				tracker.rememberHold();
			}

			announceHold();
			holdOpenPage();
		}
	}

	// The message above reaches only the tabs that are open and running at
	// that moment. Check again when the visitor returns to this page.
	document.addEventListener(
		'visibilitychange',
		function () {
			if ( document.visibilityState === 'visible' ) {
				holdIfPermissionIsGone();
			}
		}
	);

	window.addEventListener( 'focus', holdIfPermissionIsGone );

	// Check once now, for a withdrawal while this page was loading.
	holdIfPermissionIsGone();

	window.addEventListener(
		'pageshow',
		function ( event ) {
			// The browser has restored this page from its Back/Forward cache.
			if ( event.persisted ) {
				holdIfPermissionIsGone();
			}
		}
	);
} )();
JS;

		wp_add_inline_script(
			'wc-facebook-signals',
			$script,
			'after'
		);
	},
	20
);

/**
 * Choose the starting state in the browser.
 *
 * Meta for WooCommerce reads its starting state from the state cookie alone.
 * A page from a full-page cache does not run the code above, and another tab
 * can change the cookie. This script is part of every page. It runs before
 * Meta for WooCommerce reads the state and writes the state cookie from the
 * stored Complianz choice. When Complianz has started, it applies
 * Complianz's own result.
 */

/**
 * Mark a page that WordPress generates for the current request.
 *
 * A random value goes into the page and into the name of a short-lived
 * cookie. A full-page cache stores the page but not the cookie, so the script
 * below can tell a cached copy from a page the backend has just processed.
 * The cookie's value is the backend's decision: "h" for held, "a" for active.
 *
 * @return string The value, or an empty string if the cookie could not be sent.
 */
function meta_for_woocommerce_complianz_page_token() {
	static $token = null;

	if ( null !== $token ) {
		return $token;
	}

	$token = '';

	if ( ! headers_sent() ) {
		$token = wp_generate_password( 20, false );

		setcookie(
			// Each page has a cookie of its own, named after its random value.
			'meta_wc_signals_page_' . $token,
			meta_for_woocommerce_complianz_signals_are_held() ? 'h' : 'a',
			array(
				'expires'  => time() + MINUTE_IN_SECONDS,
				'path'     => '/',
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);
	}

	return $token;
}

add_action(
	'template_redirect',
	'meta_for_woocommerce_complianz_page_token',
	1
);

add_action(
	'wp_head',
	function () {
		$prefix = meta_for_woocommerce_complianz_cookie_prefix();

		// The path for which Complianz stores its cookies.
		$cookie_path =
			class_exists( 'COMPLIANZ' ) &&
			isset( COMPLIANZ::$banner_loader ) &&
			method_exists( COMPLIANZ::$banner_loader, 'get_cookie_path' )
				? (string) COMPLIANZ::$banner_loader->get_cookie_path()
				: '/';

		// The policy that visitors are currently asked about.
		$policy = meta_for_woocommerce_complianz_current_policy();

		// Whether Complianz respects Global Privacy Control and Do Not Track.
		$respect_signal =
			function_exists( 'cmplz_get_option' ) &&
			'no' !== cmplz_get_option( 'respect_dnt' );

		// Whether the site has PHP rules of its own on "cmplz_has_consent" or
		// "facebook_signals_held".
		$own_rules = (bool) has_filter( 'cmplz_has_consent' );

		global $wp_filter;

		if ( ! $own_rules && isset( $wp_filter['facebook_signals_held'] ) ) {
			foreach ( $wp_filter['facebook_signals_held']->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( 'meta_for_woocommerce_complianz_hold_without_marketing' !== $callback['function'] ) {
						$own_rules = true;
					}
				}
			}
		}

		/**
		 * Whether a cached page must ask the backend before signals become
		 * active for a visitor who has allowed Marketing. The default is true
		 * when the site has PHP rules of its own.
		 *
		 * @param bool $ask_server Whether to ask the backend first.
		 */
		$ask_server = (bool) apply_filters(
			'meta_for_woocommerce_complianz_ask_server_on_cached_pages',
			$own_rules
		);
		?>
<script id="meta-wc-signals-initial-state" data-category="functional">
( function () {
	'use strict';

	var stateCookie  = 'wc_facebook_signals_state';
	var cookiePlaces = <?php echo wp_json_encode( meta_for_woocommerce_complianz_state_cookie_places() ); ?>;
	var channelName  = <?php echo wp_json_encode( 'meta-wc-signals:' . $prefix . ':' . $cookie_path ); ?>;

	// True when the visitor allows Marketing on this page before the code
	// that reacts to Complianz has loaded.
	var grantedHere  = false;

	// Shared with the code that reacts to Complianz, which loads later.
	var tracker = window.metaWcSignalsTracker = window.metaWcSignalsTracker || {
		lastRelease: 0,
		pendingRelease: 0,
	};
	var choiceCookie = <?php echo wp_json_encode( $prefix . 'marketing' ); ?>;
	var policyCookie = <?php echo wp_json_encode( $prefix . 'policy_id' ); ?>;
	var policy       = <?php echo (int) $policy; ?>;
	var respectSignal = <?php echo $respect_signal ? 'true' : 'false'; ?>;
	var askServer    = <?php echo $ask_server ? 'true' : 'false'; ?>;
	var pageToken    = <?php echo wp_json_encode( meta_for_woocommerce_complianz_page_token() ); ?>;
	var available    = <?php echo function_exists( 'cmplz_has_consent' ) ? 'true' : 'false'; ?>;

	function readCookie( name ) {
		var parts = document.cookie ? document.cookie.split( '; ' ) : [];

		for ( var i = 0; i < parts.length; i++ ) {
			if ( parts[ i ].indexOf( name + '=' ) === 0 ) {
				return parts[ i ].substring( name.length + 1 );
			}
		}

		return '';
	}

	// The stored signal state. With two state cookies, a hold in either of
	// them counts.
	function readState() {
		var parts = document.cookie ? document.cookie.split( '; ' ) : [];
		var found = '';

		for ( var i = 0; i < parts.length; i++ ) {
			if ( parts[ i ].indexOf( stateCookie + '=' ) !== 0 ) {
				continue;
			}

			if ( parts[ i ].substring( stateCookie.length + 1 ) !== 'active' ) {
				return 'held';
			}

			found = 'active';
		}

		return found;
	}

	// Write the state to every place where Meta for WooCommerce stores it.
	function writeState( value ) {
		for ( var i = 0; i < cookiePlaces.length; i++ ) {
			document.cookie =
				stateCookie + '=' + value +
				';max-age=31536000;path=' + cookiePlaces[ i ].path +
				( cookiePlaces[ i ].domain ? ';domain=' + cookiePlaces[ i ].domain : '' ) +
				';SameSite=Lax' +
				( window.location.protocol === 'https:' ? ';Secure' : '' );
		}
	}

	var state   = readState();
	var choice  = readCookie( choiceCookie );
	var desired = state;

	// A choice that was stored for an older policy must not count. Like
	// Complianz, accept a choice that has no policy number stored.
	var storedPolicy = readCookie( policyCookie );
	var outdated     =
		policy > 0 &&
		storedPolicy !== '' &&
		parseInt( storedPolicy, 10 ) !== policy;

	// Remember this for the whole page view: Complianz can store the current
	// policy number before it has withdrawn the old choice.
	var obsoleteGrant = outdated && choice === 'allow';

	// The cookie of this page, named after the random value in the page.
	var pageCookie = 'meta_wc_signals_page_' + pageToken;
	var pageMark   = pageToken !== '' ? readCookie( pageCookie ) : '';

	// True only when WordPress generated this page for the current request.
	var generatedNow = pageMark !== '';

	// The backend's decision for that request. It comes with the page cookie.
	var serverActive = pageMark === 'a';

	// The value is for one page view. A cached copy of this page must not match.
	if ( pageToken !== '' ) {
		document.cookie = pageCookie + '=;max-age=0;path=/';
	}

	// Global Privacy Control or Do Not Track, when Complianz is set to respect
	// them. Complianz then shows no banner, and only a stored choice counts.
	var privacySignal =
		respectSignal &&
		( !! navigator.globalPrivacyControl || navigator.doNotTrack === '1' );

	// The backend has just decided to hold signals for this visitor.
	var serverHeld = generatedNow && ! serverActive;

	if ( ! available || outdated ) {
		// Complianz was unavailable when the page was generated, or the
		// stored choice belongs to an older policy.
		desired = 'held';
	} else if ( generatedNow ) {
		// The backend has just decided for this visitor. A hold is kept, and the
		// browser can only add one.
		if (
			serverActive &&
			state === 'active' &&
			! ( choice ? choice !== 'allow' : privacySignal )
		) {
			desired = 'active';
		} else {
			desired = 'held';
		}
	} else if ( choice === 'allow' && state !== 'held' && ! askServer ) {
		// A cached page, a stored permission and no hold from an earlier
		// request: start active.
		desired = 'active';
	} else {
		// A cached page in every other case: start held. If Complianz allows
		// Marketing, the code further down asks the backend for a release.
		desired = 'held';
	}

	if ( desired !== state || cookiePlaces.length > 1 ) {
		writeState( desired );
	}

	// Hold this page: after a message from another tab, or after a denial on
	// this page before the code that reacts to Complianz has loaded.
	function holdThisPage() {
		// The code that reacts to Complianz has loaded: it holds the page.
		if ( typeof tracker.holdOpenPage === 'function' ) {
			tracker.holdOpenPage();
			return;
		}

		// Earlier than that, hold the page directly, if Meta for WooCommerce
		// has started. If it has not, it reads the hold that is stored below.
		var api = window.FacebookSignals;

		if ( api && typeof api.hold === 'function' ) {
			api.hold();
		}

		// Store the hold in every place where the state is kept.
		writeState( 'held' );
	}

	// Other tabs say on this channel that the visitor does not allow signals.
	try {
		if ( typeof window.BroadcastChannel === 'function' ) {
			// The name contains the prefix and the path of the Complianz
			// cookies, so another store on the same host uses its own channel.
			tracker.channel = new window.BroadcastChannel( channelName );
			tracker.channel.onmessage = function ( event ) {
				if ( event.data === 'held' ) {
					// Remember the hold: the check further down must not
					// release this page by itself afterwards.
					grantedHere            = false;
					tracker.heldByOtherTab = true;
					holdThisPage();
				}
			};
		}
	} catch ( error ) {
		tracker.channel = null;
	}

	// Tell the pages of the store that are open in other tabs that the
	// visitor does not allow signals.
	tracker.announceHold = function () {
		if ( ! tracker.channel ) {
			return;
		}

		try {
			tracker.channel.postMessage( 'held' );
		} catch ( error ) {
			// The channel is closed. The other pages check the stored choice
			// themselves when the visitor returns to them.
		}
	};

	// The visitor has allowed Marketing on this page. The code that reacts
	// to Complianz calls this too.
	tracker.grantedOnPage = function () {
		grantedHere   = true;
		obsoleteGrant = false;
	};

	// The code that reacts to Complianz calls this when it finds that the
	// permission is gone.
	tracker.rememberHold = function () {
		grantedHere            = false;
		tracker.heldByOtherTab = true;
	};

	// Until the code that reacts to Complianz has loaded, a choice of the
	// visitor is handled here.
	document.addEventListener(
		'cmplz_status_change',
		function ( event ) {
			if (
				typeof tracker.holdOpenPage === 'function' ||
				! event.detail ||
				event.detail.category !== 'marketing'
			) {
				return;
			}

			if ( event.detail.value === 'allow' ) {
				// The visitor has allowed Marketing on this page. Ask the
				// backend for the release as soon as the signal helper is there.
				tracker.grantedOnPage();

				if ( window.fbwcsignal ) {
					applyComplianzResult();
				} else {
					window.addEventListener( 'load', applyComplianzResult );
				}

				return;
			}

			tracker.announceHold();
			holdThisPage();
		}
	);

	// Complianz knows the region's default only after it has started.
	function applyComplianzResult() {
		var signal = window.fbwcsignal;

		if (
			! signal ||
			typeof signal.getState !== 'function' ||
			typeof window.cmplz_has_consent !== 'function'
		) {
			return;
		}

		// A Marketing permission from an older policy never releases signals.
		var allowed =
			! obsoleteGrant &&
			!! window.cmplz_has_consent( 'marketing' );

		if (
			allowed &&
			( serverHeld || tracker.heldByOtherTab ) &&
			! grantedHere
		) {
			// Keep a hold that the backend or another tab has just set. The
			// page stays held until the visitor makes a choice on it or opens
			// the next page.
			return;
		}

		if ( allowed && tracker.lastRelease !== 0 ) {
			// This page has already asked for a release.
			return;
		}

		// Compare with the state of this page, not with the cookie, which
		// another tab can change.
		var api  = window.FacebookSignals;
		var held = api && typeof api._held === 'boolean'
			? api._held
			: desired === 'held';

		if ( held === ! allowed ) {
			return;
		}

		if ( allowed ) {
			// Tell the bridge that a release is on its way, so that a
			// withdrawal before the response arrives cancels it.
			var id = ++tracker.lastRelease;
			var finished = function () {
				if ( tracker.pendingRelease === id ) {
					tracker.pendingRelease = 0;
				}
			};

			tracker.pendingRelease = id;
			signal.release().then( finished, finished );
			return;
		}

		var reload = function () {
			var current = window.FacebookSignals;

			// A newer choice has released signals: no reload is needed.
			if (
				tracker.pendingRelease ||
				( current && current._held === false )
			) {
				return;
			}

			// Reload only if the browser stored the held state. Otherwise
			// the page would reload again and again.
			if ( signal.getState() === 'held' ) {
				window.location.reload();
			}
		};

		tracker.announceHold();

		signal.hold().then( reload, reload );
	}

	var applied = false;

	function whenComplianzHasStarted() {
		if ( applied ) {
			return;
		}

		applied = true;

		// From here on the choice is checked again on the visitor's return.
		tracker.complianzStarted = true;

		if ( window.fbwcsignal ) {
			applyComplianzResult();
			return;
		}

		// The signal helper loads in the footer and may not be there yet.
		window.addEventListener( 'load', applyComplianzResult );
	}

	// Complianz sends one of these events when it has started, also when it
	// shows no banner. The first of the two is used.
	document.addEventListener( 'cmplz_cookie_banner_data', whenComplianzHasStarted );
	document.addEventListener( 'cmplz_cookie_warning_loaded', whenComplianzHasStarted );
} )();
</script>
		<?php
	},
	1
);
```

Do not add a closing `?>` tag to the file. Avoiding it helps prevent accidental output before WordPress sends cookies and other response headers.

### 3. Confirm that WordPress loaded it

In WordPress, go to **Plugins** and open the **Must-Use** section. The following entry should appear:

```text
Meta for WooCommerce Hold/Release Signals for Complianz
```

Must-use plugins do not require activation.

### 4. Clear cached pages

Clear any WordPress page cache, server cache and CDN cache after adding or changing the integration. An old cached page may contain signal initialization generated before the integration was installed.

If the site uses a full-page cache, also complete the checks in [Sites that use a full-page cache](#sites-that-use-a-full-page-cache).

## How the backend setup works

### Reading the Complianz result

After WordPress reaches `init`, the must-use plugin asks Complianz directly:

```php
cmplz_has_consent( 'marketing' );
```

Complianz uses its configured opt-in or opt-out type and cookie prefix when producing this result. This is important for regional opt-out behavior and multisite configurations.

`cmplz_has_consent()` does not look at the policy number. On the backend, a Marketing choice from an older policy still counts as allowed, and Complianz withdraws it only later, in the browser. Before asking Complianz, the helper therefore compares the number in the `cmplz_policy_id` cookie with Complianz's current policy number:

```php
meta_for_woocommerce_complianz_choice_is_outdated();
```

If the numbers differ, the helper reports Marketing as not allowed. The page starts held and no Conversions API event is sent for that page view. Complianz then shows its banner again, and signals are released when the visitor allows Marketing under the current policy. Like Complianz, the helper accepts a choice that has no policy number stored.

`cmplz_has_consent()` also does not look at Global Privacy Control or Do Not Track. In an opt-out region it reports Marketing as allowed for a visitor without a stored choice, while Complianz's browser check reports it as not allowed. The helper therefore also asks Complianz whether a privacy signal applies to the request:

```php
cmplz_dnt_enabled();
```

This is `true` when Complianz is set to respect the signals and the request carries the `Sec-GPC` or `DNT: 1` header. The helper then requires two things: `cmplz_has_consent( 'marketing' )` reports Marketing as allowed, and the visitor has stored `allow`. The privacy signal can only add a hold. A denial that `cmplz_has_consent()` returns, for example one that another plugin or the site's own code adds through the `cmplz_has_consent` filter, stays in force with or without a privacy signal.

Meta for WooCommerce can inspect signal state while regular plugins are still loading. Before `init`, the helper reads only Complianz's stored Marketing category value and defaults to denied when no value exists. This early, fail-closed check prevents attribution cookies from being written before the complete Complianz API is ready.

The initial-state callback runs on `init` at priority `1`. Complianz has loaded its API and WordPress translations by then, while WordPress can still send the state cookie before page output begins. From that point onward, the helper uses `cmplz_has_consent( 'marketing' )`, including Complianz's configured regional behavior.

If Complianz is missing or inactive, the helper returns `false` as soon as WordPress has loaded the regular plugins, and signals stay held. This also applies to a visitor whose browser still has an `allow` value from the time when Complianz was active. The stored value alone counts only before that point, while the plugins are still loading.

### Establishing the initial state

The integration asks every hold rule of the site, not only Complianz:

```php
$state = meta_for_woocommerce_complianz_signals_are_held()
	? 'held'
	: 'active';
```

`meta_for_woocommerce_complianz_signals_are_held()` asks Complianz directly first. If Complianz does not allow Marketing, signals are held, and no other code can change that. Only then does the function run the Meta for WooCommerce `facebook_signals_held` filter, so that a rule from another integration or from your own code can add a hold. The page starts `active` only when Complianz allows Marketing and no rule holds signals. [Adding a hold rule of your own](#adding-a-hold-rule-of-your-own) describes what such a rule must do.

The integration then updates the state for the current PHP request:

```php
$_COOKIE['wc_facebook_signals_state'] = $state;
```

It also sends `wc_facebook_signals_state` to the browser with `setcookie()` so JavaScript and later requests can read it.

Meta for WooCommerce stores this cookie in two ways. Its browser code uses the path `/` and no domain. Its backend uses the cookie path and the cookie domain of WordPress (`COOKIEPATH` and `COOKIE_DOMAIN`). On most sites that is one and the same cookie. On a store in a subdirectory, for example `https://example.com/shop/`, or on a site with a cookie domain set, these are two cookies with the same name, and the browser reads the one with the longer path first. An older value in one of them could then win over a newer value in the other. The integration therefore writes the same value to both places, in the backend and in the script that chooses the starting state, and that script treats a hold in either of them as a hold.

A page is not reloaded for a hold that a newer choice has replaced. When the answer to a hold arrives and the page is active again, or a release is on its way, the page stays as it is.

### Applying the server-side hold

Meta for WooCommerce exposes `facebook_signals_held` so integrations can control whether eligible public-page signals are held. The example returns `true` when Complianz does not allow Marketing:

```php
return $held
	|| ! meta_for_woocommerce_complianz_allows_marketing();
```

The existing `$held` value is preserved. The Complianz integration can add a hold, but it does not force signals to become active when another integration has already held them.

The rule is a named function, `meta_for_woocommerce_complianz_hold_without_marketing()`. The code that prints the starting-state script uses that name to tell this rule apart from other hold rules on the same filter.

The rule is attached with the priority `PHP_INT_MAX`, so it runs after every callback with a lower priority. Meta for WooCommerce reads the result of this filter when it sends events from the server. A callback with a lower priority that returns `false` without looking at the value it receives would otherwise remove the Complianz hold from that result.

WordPress runs callbacks with the same priority in the order in which they were attached. A callback that other code attaches with `PHP_INT_MAX` after this integration has attached its rule therefore runs after the rule. Such a callback must return `true` whenever it receives `true`. A callback that was attached with `PHP_INT_MAX` before this integration, for example by a must-use plugin that loads earlier, runs before the rule and cannot remove the hold. If it replaces the value, the release check of this integration still refuses the release, but Meta for WooCommerce no longer treats signals as held when it sends events from the server. Do not attach a callback that replaces the value at this priority after this integration has loaded.

### Checking a release on the server

The browser asks for a release with the `wc_facebook_update_signals_state` request. The integration checks that request before Meta for WooCommerce applies it:

```php
if (
	'active' !== $state ||
	! meta_for_woocommerce_complianz_signals_are_held()
) {
	return;
}

meta_for_woocommerce_complianz_store_state( 'held' );

wp_send_json_error( /* ... */, 403 );
```

The check uses the same helper as the initial state. It asks Complianz first, with the visitor's cookies, the privacy signal and any rule that the site adds through the `cmplz_has_consent` filter. A denial there refuses the release, whatever other code returns. After that, any other hold rule on the `facebook_signals_held` filter can refuse it as well. In both cases the request returns `403` and the page stays held.

The refusal also sets the state cookie to `held`. The browser writes `active` to that cookie before it sends the request, so without this step `window.fbwcsignal.getState()` would report `active` on a page that is held. Writing the cookie at this point also covers a rule that becomes known only after the initial state was stored, for example one that other code attaches later in the request. Complianz allowing Marketing is therefore not enough to release signals while another rule holds them. A request to hold signals is never refused.

### Adding a hold rule of your own

Other code can hold signals for certain visitors through the same `facebook_signals_held` filter, for example for visitors from one region or for logged-in staff. The integration applies such a rule to the starting state and to every release request. For that, the rule has to meet five requirements:

* Keep a hold that is already there. Return `true` whenever the value that the callback receives is `true`. The integration protects the Complianz hold against a callback with a lower priority that does not, but it cannot protect a hold from a third rule.
* Use the default priority, as the example below does, or any priority below `PHP_INT_MAX`. A callback that is attached with `PHP_INT_MAX` after this integration has loaded runs after the Complianz rule and has the last word on the result that Meta for WooCommerce uses for server events. One that was attached with `PHP_INT_MAX` earlier, for example by a must-use plugin that loads first, runs before the rule. In both cases a lower priority avoids the question.
* Attach the rule before WordPress runs `init`, for example while the plugin file loads.
* Attach the rule for every request. The release request goes to `admin-ajax.php`, and WordPress treats that as an admin request: `is_admin()` returns `true` there, and the hooks of a page view, such as `wp` or `template_redirect`, do not run. A rule that is attached for storefront requests only holds the page and then lets the release through.
* Decide from data that both requests carry, such as a cookie, the logged-in user or the visitor's IP address. The release request does not know which page the visitor is viewing.

```php
add_filter(
	'facebook_signals_held',
	function ( $held ) {
		return $held || my_site_holds_this_visitor();
	}
);
```

`my_site_holds_this_visitor()` stands for your own check.

The same requirements apply to code that denies Marketing for certain visitors through Complianz's `cmplz_has_consent` filter: attach it for every request, and decide from data that both requests carry.

Test the rule in both kinds of request. Use a visitor whom the rule holds and who has allowed Marketing in the Complianz banner:

| Step | Expected result |
| :--- | :--- |
| 1. Storefront request: open a product page that is not served from a cache. | `window.fbwcsignal.getState()` returns `held`, and the Network panel shows no request to `facebook.com/tr`. |
| 2. Release request: on the same page, run `window.fbwcsignal.release().catch( function ( error ) { console.log( error ); } );` in the browser Console. | The Network panel shows a `wc_facebook_update_signals_state` request with the status `403`. Its response says that signals are held for this visitor. `getState()` still returns `held`, and no request to `facebook.com/tr` appears. |

If the request in step 2 returns `200` and the page becomes active, the rule did not hold this visitor during the release request. Check two things:

* The rule is attached during `admin-ajax.php` requests.
* The rule returns `true` there. A check that uses data which only a storefront request has, such as the page being viewed, returns `false` during the release request although the callback runs.

## How the browser setup works

The browser code has two parts: the script that chooses the state in which a page starts, described in [Choosing the starting state in the browser](#choosing-the-starting-state-in-the-browser), and the bridge that reacts when the choice changes.

The Complianz bridge is attached after Meta for WooCommerce's signal helper:

```php
wp_add_inline_script(
	'wc-facebook-signals',
	$script,
	'after'
);
```

This makes `window.fbwcsignal` available before the bridge runs. The `wp_enqueue_scripts` hook uses priority `20` because Meta for WooCommerce normally enqueues its helper at the default priority before the integration attaches the inline script.

### Withdrawing a permission from an older policy

The backend holds a page when the visitor's Marketing permission belongs to an older policy, and Complianz normally withdraws that permission in the browser while it starts. In one configuration it does not: when Complianz allows statistics without asking, which it does on an opt-in site whose statistics need no permission. Complianz then stores the current policy number first, compares the numbers afterwards, finds nothing to withdraw and keeps the old Marketing permission. From the next page on, the backend would see a permission with the current policy number and accept it, although the visitor was never asked again.

The integration therefore prints a small script with the ID `meta-wc-signals-policy-renewal` at the top of `<head>`. The script reads the two cookies before Complianz starts and notes whether the stored `allow` belongs to an older policy. When Complianz has started and that `allow` is still stored, the script finishes the withdrawal through Complianz:

```js
window.cmplz_set_banner_status( 'show' );
window.cmplz_set_consent( 'marketing', 'deny' );
```

Complianz reloads the page and shows its banner again. The script does not change the other Complianz categories.

The script does nothing when Complianz has withdrawn the permission itself, so it never stores a choice that the visitor did not make. It checks the stored value for this, not only `cmplz_has_consent( 'marketing' )`. In an opt-out region that function returns `true` again as soon as Complianz has removed the old choice, because Marketing is allowed there by default. The visitor is then treated like a new visitor of that region.

The script contains only Complianz's current policy number and cookie names, so a full-page cache can store it. Keep it inline and where it is. If a caching or performance tool delays, defers, combines or moves JavaScript, exclude this script, because it must run before Complianz starts.

### Responding to Complianz

The bridge listens for:

```text
cmplz_status_change
```

Complianz dispatches this event when a category value changes. The bridge ignores other categories and reads the Marketing result from:

```js
event.detail.category === 'marketing'
event.detail.value === 'allow'
```

It calculates the desired Meta state and compares it with the current state:

```js
if ( currentState() === desired ) {
	return;
}
```

`currentState()` returns the state of the page that is open, not the value of the cookie. The cookie is shared between browser tabs. When another tab changes it, the cookie can already match the desired state while this page has not changed yet, and the page would then keep its old state.

A release takes two requests, and the page's own state says held until the second response arrives. The bridge therefore remembers a release from the moment it starts, and `currentState()` reports `active` while that release is pending. If the visitor withdraws permission in that time, the bridge calls `hold()`, and Meta for WooCommerce discards the late release response instead of initializing the Meta Pixel.

This avoids unnecessary AJAX requests and prevents an initial denial from causing a reload when signals are already held.

### Releasing Signals

When Marketing is allowed, the bridge calls:

```js
window.fbwcsignal.release();
```

Release changes the state to `active` and allows Meta for WooCommerce to send eligible recent events held during the current page visit. The page does not reload.

The backend checks the release for this visitor first, as described in [Checking a release on the server](#checking-a-release-on-the-server). If it refuses, the page stays held and the browser Console shows a release error.

### Holding Signals

When Marketing is denied or withdrawn, the bridge calls:

```js
window.fbwcsignal.hold();
```

`window.fbwcsignal.hold()` stops the Meta Pixel in the browser immediately, before the state request completes, so nothing fires while that request is in flight. If a release was still in progress when the hold happened, its response is discarded when it arrives: the Meta Pixel stays stopped, nothing is replayed, and events the server had already accepted are dropped from the browser queue so they are not posted twice.

The page reloads after the hold request so the next request starts in the held state. Complianz can also reload after Marketing is withdrawn. The bridge keeps its own reload because some Complianz flows do not reload when changing from a default opt-out state to an explicit denial.

The error callback also reloads because the backend will recalculate the state through Complianz when the new request reaches WordPress.

### Holding pages that are already open

Each open page keeps the state it started with in memory. When the visitor withdraws Marketing permission in one tab, a page of the store that is open in another tab would stay active. `window.fbwcsignal.getState()` returns `held` there, because all tabs share the cookie, but events from that page would still be passed to the Meta Pixel. The bridge therefore holds such pages in two ways:

* A page on which Complianz reports that Marketing is not allowed sends a message to the other open tabs of the store, through a `BroadcastChannel`. The name of the channel starts with `meta-wc-signals` and also contains the prefix and the path of the Complianz cookies. Two stores on the same host that each keep a Complianz choice of their own, for example in `/store-a/` and `/store-b/`, therefore use different channels and do not hold each other's pages. It does so even when that page is held already, because a page in another tab can be active at the same time. Every page listens for this message from the start, in the script that chooses the starting state, so the message also reaches a page that is still loading. A page that receives it holds signals at once. A page that receives it while it is still loading also does not release signals by itself when it has loaded, even if the visitor has given the permission again in the other tab in the meantime. It stays held until the visitor makes a choice on it or opens the next page. The message also ends a permission that the visitor gave on that page earlier and that the page has not acted on yet, because its own code had not loaded: that permission is older than the hold. A later choice on the page counts again.
* The same script also listens for the `cmplz_status_change` event of Complianz until the bridge has loaded. If the visitor denies Marketing on the banner in that short time, the script holds the page at once and sends the message to the other tabs. If the visitor allows Marketing in that time, the script asks the backend for the release as soon as the signal helper has loaded. It also does this on a generated page that the backend has held, because the backend decided before the visitor made this choice. The backend checks the request like every other release, so a hold rule from other code still applies. From then on the bridge handles the event.
* Each page checks the stored choice again when the bridge attaches, and each time the visitor returns to the page: when the tab becomes visible, when the window gets the focus, and when the browser restores the page from its Back/Forward cache. The first check covers a withdrawal in another tab while the page was still loading. These checks also cover a tab that was suspended, a browser without `BroadcastChannel`, and a page that the visitor returns to with the Back button after withdrawing the permission on a later page. A page that finds the permission gone in one of these checks also sends the message to the other tabs. It also remembers the hold, like a page that has received the message: it does not release signals by itself when it has loaded, even if the visitor has given the permission again elsewhere in the meantime.

For this check the bridge calls `window.cmplz_has_consent( 'marketing' )`, which reads the stored choice each time it is called. It asks only after Complianz has started on the page.

### Choosing the starting state in the browser

In the browser, Meta for WooCommerce takes its starting state from the `wc_facebook_signals_state` cookie alone. That cookie can be wrong for the page that is loading:

* All tabs of the browser share the cookie. Another tab can change it after the backend has answered and before the page starts.
* A page served from a full-page cache did not run the backend code for this visitor.
* A browser can refuse the cookie.

The must-use plugin therefore prints a small script at the top of `<head>`, with the ID `meta-wc-signals-initial-state`. The script is part of every page, and a full-page cache stores it with the page. It runs in the visitor's browser before Meta for WooCommerce reads the signal state:

| Stored Complianz Marketing choice | Page | Result |
| :--- | :--- | :--- |
| Any choice from an older Complianz policy | Any | The script sets `wc_facebook_signals_state` to `held`. |
| Any | Generated by WordPress for this request, and the backend has set the state to `held` | The script keeps `held`. |
| `allow` | Generated by WordPress for this request, and the backend has set the state to `active` | The script keeps `active`. If the state cookie does not say `active` when the script runs, for example because another tab has stored a hold since the backend answered, the script sets `held`. The page is then released once Complianz has started and the backend has accepted the release. |
| `allow` | Served from a cache | The script sets `wc_facebook_signals_state` to `active`. It sets `held` instead if the cookie already says `held`, or if the site asks the backend first (see below). The page is then released once Complianz has started and the backend has accepted the release. |
| `deny` | Any | The script sets `wc_facebook_signals_state` to `held`. |
| No stored choice, and the browser sends Global Privacy Control or Do Not Track while Complianz respects them | Any | The script sets `wc_facebook_signals_state` to `held`. |
| No stored choice | Served from a cache | The script sets `wc_facebook_signals_state` to `held`, also when the cookie already says `active`. |
| No stored choice, no privacy signal | Generated by WordPress for this request | The script keeps the state that the backend has just set through Complianz. If the backend has set `active` and the state cookie does not say `active` when the script runs, the script sets `held`, and the page is released as in the row for a stored `allow`. |

Without a stored choice, an existing `active` state proves nothing on a cached page: the Marketing cookie may have expired, or Complianz may be asking visitors to choose again. The page therefore starts held.

A stored `allow` counts only for the current Complianz policy. The backend prints Complianz's current policy number into the script, and the script compares it with the number in the visitor's `cmplz_policy_id` cookie. If they differ, the page starts held, because Complianz is about to withdraw that choice and show its banner again. Like Complianz, the script accepts a choice that has no policy number stored.

The script remembers this result for the whole page view, and a Marketing permission from an older policy never releases signals on that page. This matters when Complianz allows statistics without asking and keeps the old permission, as described in [Withdrawing a permission from an older policy](#withdrawing-a-permission-from-an-older-policy). The `meta-wc-signals-policy-renewal` script withdraws that permission. The script here only makes sure that the page is not released before. A page that started held because of an older permission stays held until its next page load, also when the visitor has made a new choice in another tab in the meantime.

On a page that WordPress has just generated, the backend has already decided for this visitor, with the site's own PHP rules. The script keeps a hold that the backend has set, even when the visitor has a stored `allow`, and nothing on that page releases signals automatically against it. Only a choice that the visitor makes on that page leads to a release request, and the backend checks that request. The browser can only add a hold of its own, for a stored denial or for a privacy signal without a stored choice.

A cached page is the same for every visitor, so it cannot contain the result of a PHP rule that depends on the visitor, for example a `cmplz_has_consent` filter that denies Marketing for certain visitors, or a separate `facebook_signals_held` rule that holds certain visitors. For that reason every automatic release goes through the backend check described in [Checking a release on the server](#checking-a-release-on-the-server), and a cached page starts held when the state cookie already says `held`. One case remains: a visitor with a stored `allow` and no `held` state starts active on a cached page without any request. If the site has PHP rules that depend on the visitor, turn that off, so that such a page starts held and becomes active only after the backend has accepted the release:

```php
add_filter(
	'meta_for_woocommerce_complianz_ask_server_on_cached_pages',
	'__return_true'
);
```

The script turns this on by itself when the site has such a rule at the time the page is generated: code attached to the `cmplz_has_consent` filter, or a hold rule on the `facebook_signals_held` filter other than the one of this integration. Asking the backend helps only if the rule also runs there. The rule must be attached for every request, including the `admin-ajax.php` request that asks for the release, as described in [Adding a hold rule of your own](#adding-a-hold-rule-of-your-own). A rule that is attached for storefront requests only is not applied to a release, with or without this setting. With this setting, every cached page view by a visitor who has allowed Marketing makes the two release requests to WordPress, and the page's events are sent after the first one has been accepted.

To tell the two kinds of page apart, the backend prints a random value into the page and sets a short-lived cookie whose name is `meta_wc_signals_page_` followed by that value. A full-page cache stores the page but not the cookie, so the script finds the cookie only on a page that WordPress generated for the current request. Every generated page has a cookie of its own. Two pages that load at the same time, for example in two tabs, therefore do not read or remove each other's cookie. The value of the cookie is one character with the backend's decision for that request: held or active. The cookie contains nothing else and lasts for one minute at most. The script removes it as soon as it has read it.

On a page that WordPress has just generated, the script takes the backend's decision from this cookie and not from the state cookie. All tabs of the browser share the state cookie, and another tab can write `active` to it between the backend's answer and the moment this script runs, for example while it asks for a release that the backend then refuses. The page starts `active` only when the backend decided so for this request and the state cookie says `active` as well. A hold from either side is kept.

The page also records whether Complianz was available when it was generated. A page that was generated without Complianz starts `held`.

Starting held is not the final answer in every region, because Complianz can allow Marketing by default in an opt-out region. The script therefore waits until Complianz has started and then compares `window.cmplz_has_consent( 'marketing' )` with the state of the page that is open. It does not use the cookie for this, because another browser tab can change the cookie while this page is still held. If Complianz allows Marketing and signals are held, it releases them. If Complianz does not allow Marketing and signals are active, it holds them and reloads the page. It reloads only if the browser stored the held state, so a browser that refuses the cookie does not reload again and again.

Complianz reports that it has started with the `cmplz_cookie_banner_data` browser event. It sends the event once per page view, after it has compared the policy numbers. The event is also sent when Complianz shows no banner, as it does for a visitor with Global Privacy Control and for a visitor in a region where Complianz asks for no choice. `cmplz_cookie_warning_loaded` follows only when there is a banner. The script listens to both and acts on the first one. It does not use `cmplz_fire_categories` for this, because that event marks the startup with `source: init` only from Complianz 7.5.7, and Complianz sends it again after every change by the visitor.

If the Meta for WooCommerce signal helper has not loaded when Complianz starts, for example because an optimisation plugin delays it, the script waits for the page's `load` event and applies the Complianz result then. A choice that the visitor makes on the page before that event is newer than this check. When the visitor has allowed Marketing on the page, the bridge tells the script so. The check then does not hold a page that this choice has released, and it does not ask for a release a second time.

The script reads the browser's privacy signal itself as well (`navigator.globalPrivacyControl` and `navigator.doNotTrack`), together with the Complianz setting that the backend prints into the page. Without a stored `allow`, such a visitor starts held on cached and generated pages, before the Meta Pixel is initialized. Complianz's own check then gives the same answer, so the page stays held.

The `data-category="functional"` attribute tells Complianz's cookie blocker to leave the script alone.

## What happens during each visitor flow

### First visit

On each request that reaches WordPress:

1. The backend asks Complianz whether Marketing is allowed for that visitor and region.
2. It sets Meta Signals to `active` or `held` before Meta for WooCommerce processes public-page events.
3. If signals are held, eligible current-page event data can be kept temporarily in the browser's memory.

In an opt-in region, a visitor who has not made a choice normally begins held. In an opt-out region, Complianz may report Marketing as allowed before the visitor makes a choice, so the page can begin active. Configure Complianz according to the site's requirements before relying on this integration.

If Complianz respects Global Privacy Control and Do Not Track, a visitor whose browser sends one of them begins held in every region and sees no banner. Signals stay held until that visitor allows Marketing, for example on the cookie policy page.

If a visitor leaves a held page before giving permission, the held browser events are not saved or sent. They are lost when the page closes.

### The visitor allows Marketing

When the visitor allows Marketing:

1. Complianz stores the Marketing result.
2. Complianz dispatches `cmplz_status_change` with `category: marketing` and `value: allow`.
3. The integration calls `window.fbwcsignal.release()` if signals are not already active.
4. Meta for WooCommerce changes `wc_facebook_signals_state` to `active`.
5. The plugin can send eligible recent events held during that same page visit.
6. Signals remain active on later pages while Complianz continues to allow Marketing.

Release does not recover events from an earlier page visit. It can only send eligible events still available from the current page.

### The visitor denies Marketing

When the visitor denies Marketing:

1. Complianz stores the denial.
2. Complianz dispatches `cmplz_status_change` with `category: marketing` and `value: deny`.
3. If signals are already held, the integration does not make another hold request.
4. Meta Pixel and eligible public-page Conversions API events remain held.

### The visitor withdraws Marketing permission

When a visitor changes Marketing from allowed to denied:

1. The integration calls `window.fbwcsignal.hold()`.
2. Meta for WooCommerce changes `wc_facebook_signals_state` to `held`.
3. The integration reloads the page after the hold request finishes.
4. The reloaded page asks Complianz for the current Marketing result and begins with signals held.

The reload does not retract events already sent earlier on the active page. It ensures that subsequent visitor activity is processed from a page that started in the held state.

Pages of the store that are open in other tabs are held as well, without a reload, as described in [Holding pages that are already open](#holding-pages-that-are-already-open).

### The visitor grants permission again

If the visitor later allows Marketing again:

1. Complianz records the new choice.
2. The integration calls `release()`.
3. Meta Signals become `active`.
4. Eligible recent events from the current page can be sent.
5. Signals continue normally on later pages.

## How to verify the setup

Test in a private browser window so existing Complianz and Meta cookies do not affect the result. These Console commands show the current Complianz result and Meta state:

```js
window.cmplz_has_consent( 'marketing' );
window.fbwcsignal.getState();
```

Check these scenarios:

| Scenario | Expected result |
| :--- | :--- |
| Complianz denies Marketing | `cmplz_has_consent( 'marketing' )` is `false` and `getState()` returns `held`. Eligible public-page events are not sent immediately. |
| Complianz allows Marketing | Both checks indicate permission/`active`. The Network panel can show `wc_facebook_update_signals_state` followed by `facebook_release_signals`. |
| Marketing is withdrawn | The page reloads and `getState()` returns `held`. Events sent before withdrawal are not retracted. |
| A later page loads | The page starts in the state that matches Complianz's current Marketing result. |
| Marketing is withdrawn while a second tab is open. Allow Marketing, open a product page in two tabs and withdraw Marketing in the first tab. Then switch to the second tab without reloading it and add a product to the cart. | The second tab has not reloaded. `getState()` returns `held` there. Its Network panel shows one `wc_facebook_update_signals_state` request with the status `200`, which is the hold of that tab, and no request to `facebook.com/tr` after the withdrawal. |
| Marketing is denied in a tab that is still held. As a new visitor, open a product page in two tabs and leave the banner open in both. Allow Marketing in the first tab, then deny it on the banner of the second tab. Switch to the first tab without reloading it and add a product to the cart. | The first tab became `active` when Marketing was allowed. After the denial in the second tab, `getState()` returns `held` in the first tab, and its Network panel shows no request to `facebook.com/tr` after the denial. |
| Global Privacy Control in an opt-out region, with Complianz set to respect it. Open a page as a new visitor in a browser that has Global Privacy Control turned on. | `cmplz_has_consent( 'marketing' )` is `false` and `getState()` returns `held`. Complianz shows no banner, and the Network panel shows no request to `facebook.com/tr`. No Conversions API event for the page view appears in the log. |
| The Marketing choice belongs to an older policy. After allowing Marketing, change the value of the `cmplz_policy_id` cookie to a lower number in the browser's developer tools and open a page. | The page starts with `getState()` returning `held`, and the Network panel shows no request to `facebook.com/tr`. Complianz shows its banner again and may reload the page once. Open a second page without answering the banner: it stays `held`. The result is the same when Complianz allows statistics without asking. |

Also confirm that `window.FacebookSignals` exists while signals are held. If it is missing, review the overlapping script-blocking settings described earlier.

## Verify Conversions API events in WooCommerce logs

Browser developer tools cannot show the final server-to-server request from WordPress to Meta. To check it:

1. Go to **Marketing > Facebook**, enable **Enable debug mode**, and save. Leave request headers excluded. Treat the entire log as sensitive because connection details, including access credentials, may still appear in request URLs.
2. While signals are `held`, generate a controlled public-page event and confirm the latest `facebook_for_woocommerce` log does not contain its `/events` request.
3. Allow Marketing on the same page, then confirm the log contains the released event name or identifier and Meta's response.
4. Do not share the log. Turn debug mode off after testing because logs can grow and may contain event payloads or sensitive connection data.

Other plugin and backend activity may appear in the log, so compare the controlled event's name, time or event identifier. Complete request and response information may be unavailable if a custom integration enables non-blocking server requests through `wc_facebook_pixel_events_non_blocking`. Meta Events Manager can provide an additional final check.

## Sites that use a full-page cache

A full-page cache serves stored pages without running WordPress. This includes caching plugins, server caches such as Varnish and CDNs that cache HTML. The backend code of the must-use plugin does not run for those page views, so it cannot set `wc_facebook_signals_state`. The script described in [Choosing the starting state in the browser](#choosing-the-starting-state-in-the-browser) covers these page views: the cache stores it with the page, and it chooses the starting state in the visitor's browser. It can do so only if the cache meets the requirements below. Otherwise a visitor who does not have the state cookie yet can start with signals active, whatever Complianz reports.

If any public page of the store can be served from a full-page cache, complete the two steps below. If you are not sure whether the site is cached, complete them anyway.

### 1. Check the cache configuration

* Keep the scripts with the IDs `meta-wc-signals-initial-state` and `meta-wc-signals-policy-renewal` inline and where they are. If a caching or performance tool delays, defers, combines or moves JavaScript, exclude these scripts. The first must run before the Meta for WooCommerce code in `<head>`, and the second before Complianz starts.
* Do not let such a tool delay Complianz, `wc-facebook-signals` or the bridge until the visitor interacts with the page.
* Make sure the cache stores the page without its `Set-Cookie` response headers. The check for a cached page depends on that: a cache that replays the `meta_wc_signals_page_…` cookie of a page makes the cached copy look like a generated page.
* Do not cache the cart, checkout, order received and My account pages. Most caching plugins exclude WooCommerce's own pages automatically. Add any additional checkout page by hand.
* Do not serve cached pages to visitors who are logged in, and that includes customers. WordPress creates the nonce in a page for the visitor that the page was generated for. A page that was generated for a logged-out visitor contains a nonce that WordPress rejects for a logged-in customer, and the release and hold requests from that page then return `403`, however new the cached copy is. Most caching plugins leave logged-in visitors out by default. On a server cache or a CDN, bypass the cache for every request that carries a cookie whose name starts with `wordpress_logged_in_`.
* Keep cached pages for no longer than 10 hours. The release and hold requests use a WordPress nonce that is printed into the page. A nonce stops working after 12 to 24 hours, and the requests from an older cached page then return `403`.
* Clear every page cache, server cache and CDN cache after adding the code. Pages cached earlier do not contain the script.
* Clear them again when you deactivate, remove or reactivate Complianz. Pages that were cached while Complianz was active still contain its scripts and the instruction to start active for a stored permission. Pages that were cached while it was inactive stay held and do not contain the banner.
* Clear them again each time Complianz starts asking visitors to choose again, which happens after certain changes to its settings. A cached page contains the policy number from the time it was stored, both in this script and in Complianz's own data. Until the cache is cleared, such a page still accepts choices that were made under the previous policy. Clear them as well after changing **Respect Do Not Track and Global Privacy Control?**, because the script contains that setting too.

### 2. Test cached pages

A new-visitor check proves something only if the visitor's very first request is answered from the cache. If that request reaches WordPress instead, the must-use plugin sets `wc_facebook_signals_state`, and every later page then looks correct even when the script does not work on cached pages. Loading a page twice in the same window is therefore not a valid test.

Prepare each check that starts with a new visitor like this:

1. Warm the cache in a different session. Use another browser in which you are not logged in to WordPress, or request the pages with a command-line tool. Load each test page there until the cache's response header or its marker in the page source shows a cached copy.
2. Start a session without cookies. Close every private window of the test browser, then open a new one. In most browsers, private windows that are open at the same time share their cookies.
3. Open the developer tools with the Network panel before loading anything, then load the test page.
4. Confirm that this first request was a cache hit. The response to the page request shows the cache's hit marker and has no `Set-Cookie` header for `wc_facebook_signals_state`. If that header is present, WordPress generated the page: go back to step 1.

The checks that follow a new-visitor check continue in the same window.

| Check on a cached page | Expected result |
| :--- | :--- |
| Page source | The `meta-wc-signals-initial-state` script appears before `FacebookSignals.init`. |
| A new visitor, prepared as described above, has not answered the banner (opt-in configuration) | `window.fbwcsignal.getState()` returns `held`. There is no `_fbp` cookie and the Network panel shows no request to `facebook.com/tr`. |
| The visitor adds a product to the cart before answering the banner | The state stays `held` and no request to `facebook.com/tr` appears. |
| The visitor allows Marketing on that page | `getState()` returns `active`. The Network panel shows `wc_facebook_update_signals_state` followed by `facebook_release_signals`, and the page's events are sent. |
| The visitor opens another cached page after allowing Marketing | The page starts `active` and sends its events. |
| Only for sites with PHP rules that depend on the visitor: a visitor who has allowed Marketing, and whom the PHP rule denies or holds, opens a page that WordPress generates and then a cached page | Both pages stay `held` and no request to `facebook.com/tr` appears. On the cached page, the Network panel shows one `wc_facebook_update_signals_state` request with the status `403`. If that request returns `200` and the page becomes active, the rule does not hold the visitor during the release request: see [Adding a hold rule of your own](#adding-a-hold-rule-of-your-own). |
| Only with `meta_for_woocommerce_complianz_ask_server_on_cached_pages` turned on: a visitor who has allowed Marketing opens a cached page | The page starts `held` and becomes `active` as soon as Complianz has started. The Network panel shows `wc_facebook_update_signals_state` and `facebook_release_signals` once each. For a visitor whom the PHP rule denies or holds, the first request returns `403` and the page stays `held`. |
| The visitor withdraws Marketing permission | The page reloads and `getState()` returns `held`. |
| The Marketing choice is gone but the state is still `active` (opt-in configuration). After allowing Marketing, delete the `cmplz_marketing` cookie in the browser's developer tools and open a cached page. | `getState()` returns `held`. The page does not reload and the Network panel shows no request to `facebook.com/tr`. |
| The Marketing choice belongs to an older policy. After allowing Marketing, change the value of the `cmplz_policy_id` cookie to a lower number in the browser's developer tools and open a cached page. | The page starts with `getState()` returning `held`, and the Network panel shows no request to `facebook.com/tr`. Complianz shows its banner again and may reload the page once. Allowing Marketing on the banner releases signals. The result is the same when Complianz allows statistics without asking. |
| A new visitor, prepared as described above, in an opt-out region | The page starts `held` and becomes `active` without a reload as soon as Complianz has started. The Network panel shows `wc_facebook_update_signals_state` and `facebook_release_signals` once each. |
| A new visitor, prepared as described above, in a region where Complianz shows no banner and asks for no choice | The same result as in an opt-out region. If another plugin delays the Meta for WooCommerce scripts, the page becomes `active` when it has finished loading. |
| A new visitor, prepared as described above, in an opt-out region, with Global Privacy Control turned on in the browser and Complianz set to respect it. Check a cached page, then a page that WordPress generates, for example the same page with an unused query string. | On both pages `getState()` returns `held`, there is no `_fbp` cookie and the Network panel shows no request to `facebook.com/tr`. Complianz shows no banner. |
| A logged-in customer. Log in to the store as a customer, open a product page that the cache has stored for logged-out visitors, and allow Marketing. | The page is not served from the cache. The Network panel shows the two release requests with the status `200`, and `getState()` returns `active`. |

If a result differs, check the cache configuration from step 1 first.

### What stays different on cached pages

* In an opt-out region, a visitor without a stored Marketing choice starts held on every cached page and is released a moment later, when Complianz has loaded. The page's events are sent at that point, with two background requests to WordPress (`wc_facebook_update_signals_state` and `facebook_release_signals`). If the visitor leaves the page before Complianz has loaded, the events of that page view are not sent.
* A visitor with a stored choice, and any page that WordPress generates for the request, starts in the final state without those requests. There are two exceptions. On a site that asks the backend first, as described above, a visitor who has allowed Marketing starts held on every cached page and is released with those two requests. The same happens on any page, cached or generated, that would start active while the shared state cookie says `held`, for example because another tab has just stored a hold: the page starts held and is released with those two requests.

## Troubleshooting

| Problem | What to check |
| :--- | :--- |
| The must-use plugin does not appear in WordPress | Confirm that the PHP file is directly inside `wp-content/mu-plugins`, not in a nested folder. |
| `window.fbwcsignal` is undefined | Confirm that Meta for WooCommerce is connected and `wc-facebook-signals` is enqueued. Check for earlier JavaScript errors. |
| `window.FacebookSignals` is undefined while held | Disable Complianz's automatic Facebook for WooCommerce script integration for this setup, check custom Script Center rules and clear cached pages. |
| `window.cmplz_has_consent` is undefined | Confirm that the current Complianz banner script is loaded and the Complianz setup is complete. |
| Signals remain held after permission | Confirm that Complianz reports `cmplz_has_consent( 'marketing' )` as `true` and dispatches a Marketing `cmplz_status_change` event. |
| Signals are active unexpectedly before a choice | Check Complianz's regional opt-in or opt-out type. In an opt-out configuration, Complianz can allow Marketing when no category cookie exists. If the page came from a full-page cache, check the cache configuration as described in [Sites that use a full-page cache](#sites-that-use-a-full-page-cache) and clear the cache. |
| A returning visitor starts active although Complianz is asking visitors to choose again | Confirm that the must-use plugin contains the current code from this guide. On a site with a full-page cache, clear the cache: cached pages still contain the previous policy number. |
| Granting permission does not release events | Check the two WordPress AJAX requests and the browser Console for a release error. |
| Withdrawing permission does not reload | Confirm that Complianz dispatches `cmplz_status_change` with `category: marketing` and `value: deny`. |
| The page repeatedly reloads | Check whether Complianz saves the updated choice and whether `wc_facebook_signals_state` can be written. |
| An AJAX request returns `403` | Clear cached pages and check for an expired nonce or a missing signal-state cookie. Keep cached pages for no longer than 10 hours. Check that logged-in visitors do not receive pages that were cached for logged-out visitors. If the response says that signals are held for this visitor, the backend has refused the release: check the visitor's Complianz cookies, any code attached to the `cmplz_has_consent` filter, and any other code attached to the `facebook_signals_held` filter. |
| Events from an earlier page are missing | Only eligible events from the current page can be released. Previous-page events are not recovered. |
| A Conversions API event is missing from the debug log | Confirm debug mode is enabled, reproduce a controlled event and check whether non-blocking server requests were enabled through a custom filter. |

## Limitations

* Held event data exists only in the current page's browser memory.
* The event data is not stored in the WordPress database or in long-term browser storage.
* Closing or leaving the page before release discards the held events.
* The current Meta for WooCommerce release endpoint processes no more than 20 queued events per release request.
* Held events older than 30 minutes are not accepted by the release endpoint.
* Calling `hold()` does not retract events already sent from an active page.
* Existing Meta attribution cookies are not deleted when signals are held. Meta for WooCommerce avoids setting new attribution cookies while held.
* Visitors with JavaScript disabled may still register the basic Meta Pixel `noscript` PageView.
* Backend, administrator and scheduled events are outside this public-page permission flow.
* If release fails because of a network or server error, held events may be lost when the visitor leaves or reloads the page.
* Custom events and events sent directly through `fbq` or a separate Conversions API integration may bypass this flow.
* A page served from a full-page cache does not run the backend code. The script from [Choosing the starting state in the browser](#choosing-the-starting-state-in-the-browser) chooses the starting state there, and it depends on the cache configuration described in [Sites that use a full-page cache](#sites-that-use-a-full-page-cache). If a caching or performance tool delays, moves or removes that script, a visitor without a state cookie starts active on such a page.
* Meta for WooCommerce reads the starting state from the `wc_facebook_signals_state` cookie alone. In a browser that refuses all cookies the state cannot be stored. A page can then start active, and it is held when Complianz has started and reports that Marketing is not allowed.
* The backend learns about Global Privacy Control and Do Not Track from the `Sec-GPC` and `DNT` request headers. If a proxy or CDN removes these headers, the backend treats the visitor like any other, and in an opt-out region the Conversions API events of a generated page are sent. The browser side still starts held, because the script from [Choosing the starting state in the browser](#choosing-the-starting-state-in-the-browser) reads the signal in the browser.
* On a cached page, a visitor who has allowed Marketing starts active without a request to WordPress. A PHP rule that depends on the visitor takes effect there only from the next request that reaches WordPress, unless `meta_for_woocommerce_complianz_ask_server_on_cached_pages` is turned on as described in [Sites that use a full-page cache](#sites-that-use-a-full-page-cache).
* A permission that the visitor gives in one tab applies to pages that are already open in other tabs from their next page load. Until then the Meta Pixel on those pages stays held, and their browser events are not sent. This limit applies to browser events only. A new request from such a page to the store, for example adding a product to the cart, carries the current choice, so Meta for WooCommerce can send the server event for it.
* Complianz stores its cookies with `SameSite=Lax`. The browser leaves them out of some requests that come from another site: a form that another site posts to the store, such as the return from some payment pages, and a page of the store that another site shows in a frame. The backend then has no stored choice for that request and uses Complianz's default for the region. In an opt-in configuration signals are held for that request. In an opt-out region they are active, also for a visitor who has denied Marketing. The next request from a page of the store carries the cookies again.
* A withdrawal holds the open pages of other tabs at once only on the same host. If the Complianz choice is shared between several hosts through a parent domain, a page that is open on another host is held when the visitor returns to it or loads its next page.
* The integration expects that the browser sends the Complianz cookies to `admin-ajax.php`. If WordPress is installed in another directory than the storefront, so that **Site Address** and **WordPress Address** have different paths, Complianz stores its cookies for the path of the storefront. The release requests then do not carry the visitor's choice, and this integration does not cover that setup.
* After you move the store to another path, or change the cookie domain of WordPress, a returning visitor can keep the state cookie of the former place for up to a year. Pages can start in the wrong state for that visitor.
* If the banner is open in two tabs and the visitor chooses **Accept** in both, the second tab stays held until its next page load.
* A page that was opened, or stored in a cache, before the Complianz policy changed treats a choice for the new policy as outdated. It holds signals, also on pages of the store that are open in other tabs, and the visitor is asked again. Clear cached pages when the policy changes.
* If the visitor withdraws the permission and gives it again within a moment while the store is open in two tabs, the answers of the backend can arrive out of order. The stored state can then be wrong until the next page load.
* A different Complianz category, older Complianz version or future API change may require adapting the integration.

The current release flow recognizes these event names:

```text
PageView
ViewContent
ViewCategory
Search
AddToCart
InitiateCheckout
Purchase
Lead
Subscribe
```

## Privacy responsibility

Hold/Release Signals does not make a site automatically compliant with privacy laws. It provides a technical way to connect Complianz's Marketing result to Meta for WooCommerce signal delivery.

The website owner remains responsible for determining:

* Whether and when permission is required.
* How the cookie banner is presented.
* Which Complianz category should control Meta Signals.
* How Complianz regions and opt-in or opt-out types are configured.
* How third-party scripts and custom integrations respond to the visitor's choice.

Third-party tools may interfere with or bypass this setup, so the complete site should be tested before the integration is used in production.
