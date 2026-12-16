# Meta for WooCommerce: Configure Hold/Release Signals with CookieYes

This guide explains how to connect CookieYes to the Hold/Release Signals feature in Meta for WooCommerce. It provides a technical implementation that starts signal delivery in the state that matches the visitor's CookieYes choice and responds when that choice changes.

The setup treats CookieYes's **Advertisement** category as permission to send Meta Signals. If the visitor allows Advertisement cookies, signal delivery is active. If the visitor denies Advertisement cookies or has not completed a choice, signal delivery stays held.

Hold/Release Signals does not provide a cookie banner or determine whether permission is required. CookieYes collects and stores the visitor's choice; this integration communicates that choice to Meta for WooCommerce.

## Before you begin

Confirm that:

* Meta for WooCommerce is installed and connected to Meta.
* CookieYes is installed and its cookie banner is configured.
* CookieYes includes the **Advertisement** category with the `advertisement` slug.
* You can add a file to the site's `wp-content` directory.

The example expects the current CookieYes interfaces:

* The `cookieyes-consent` first-party cookie.
* The `advertisement` category.
* The `cookieyes_consent_update` browser event.
* The `window.getCkyConsent()` browser API.

If the category was renamed, or the site uses a legacy or standalone CookieYes setup, confirm the available category, event and browser API before adapting the example.

## How CookieYes controls Hold/Release Signals

CookieYes remains the source of the visitor's choice. The integration translates that choice into the state used by Meta for WooCommerce:

* `held` means signal delivery is on hold.
* `active` means signal delivery is active.

The setup considers Advertisement cookies allowed only when the visitor has completed a choice and the Advertisement category is enabled:

```js
var allowed =
	choice.isUserActionCompleted &&
	choice.categories.advertisement;
```

This prevents CookieYes default category settings from being treated as permission before the visitor makes a choice.

### State model

| CookieYes state | Meta state | What happens |
| :--- | :--- | :--- |
| The visitor has not made a choice | `held` | Signals stay held. |
| The visitor allows Advertisement cookies | `active` | Signals are released and begin sending normally. |
| The visitor denies Advertisement cookies | `held` | Signals stay held. |
| The visitor withdraws Advertisement permission | Transitioning to `held` | The integration holds signals and reloads the page so the held state takes effect right away. |
| The visitor allows Advertisement cookies again | `active` | Signals are released again. |

The integration uses these first-party cookies:

| Cookie | Purpose |
| :--- | :--- |
| `cookieyes-consent` | Stores the visitor's CookieYes choices. |
| `wc_facebook_signals_state` | Stores whether Meta Signals are `held` or `active`. |
| Cookies whose name starts with `meta_wc_signals_page_` | Set by this integration, one for every page that WordPress generates, with or without a full-page cache. The name ends with a random value that is also printed into the page. The cookie tells the script in that page that the page was generated for the current request, and what the backend decided for it. It contains only that decision and whether the request carried the visitor's Advertisement permission, lasts for one minute at most, and is removed by the page as soon as it has been read. See [Choosing the starting state in the browser](#choosing-the-starting-state-in-the-browser). |

The Meta state cookie contains only the current state. It does not contain event data. The integration recalculates this state from the CookieYes choice on each request that reaches WordPress. A full-page cache can serve a page without running the integration. If the site uses one, also follow [Sites that use a full-page cache](#sites-that-use-a-full-page-cache).

This state model applies to visitor activity on the website's public pages. Backend, administrator and scheduled activity is outside this browser permission flow.

## How the integration works

The integration has three parts:

1. Backend code establishes the signal state before Meta for WooCommerce processes the page.
2. A small script at the top of each page chooses the state in which that page starts in the browser.
3. Browser code responds when the visitor saves or changes their CookieYes choice.

All three parts are required, on sites with and without a page cache, and all of them are in the one file below. The backend code prevents eligible public-page Pixel and Conversions API events from being sent before permission. The browser code can release eligible recent events from the current page after permission is granted and can apply a new hold after permission is withdrawn.

## Add the integration as a must-use plugin

A must-use plugin is appropriate for this integration because it loads before regular plugins, does not depend on the active theme and cannot be accidentally deactivated from the regular Plugins page.

Do not add this code directly to Meta for WooCommerce, CookieYes or the active theme. Plugin and theme updates may overwrite it.

### 1. Create the must-use plugins folder

Inside `wp-content`, create the following folder if it does not already exist:

```text
wp-content/mu-plugins
```

WordPress automatically loads PHP files placed directly inside this folder. It does not automatically discover plugin files inside nested folders.

### 2. Create the integration file

Create this file:

```text
wp-content/mu-plugins/meta-cookieyes-signals.php
```

Add the following code:

```php
<?php
/**
 * Plugin Name: Meta for WooCommerce Hold/Release Signals for CookieYes
 * Description: Connects CookieYes Advertisement permission to Meta for WooCommerce signal delivery.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read the values stored in the CookieYes cookie "cookieyes-consent".
 *
 * @return array<string, string>
 */
function meta_for_woocommerce_cookieyes_get_choice_values() {
	$encoded = isset( $_COOKIE['cookieyes-consent'] )
		&& is_string( $_COOKIE['cookieyes-consent'] )
			// Sanitization must happen after URL decoding.
			? wp_unslash( $_COOKIE['cookieyes-consent'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			: '';

	$raw    = sanitize_text_field( rawurldecode( $encoded ) );
	$values = array();

	foreach ( explode( ',', $raw ) as $entry ) {
		$parts = array_map( 'trim', explode( ':', $entry, 2 ) );

		if ( 2 !== count( $parts ) || '' === $parts[0] ) {
			continue;
		}

		$values[ $parts[0] ] = $parts[1];
	}

	return $values;
}

/**
 * Whether the visitor made a choice and allowed Advertisement cookies.
 *
 * @return bool
 */
function meta_for_woocommerce_cookieyes_allows_advertising() {
	$choice = meta_for_woocommerce_cookieyes_get_choice_values();

	return isset( $choice['action'], $choice['advertisement'] )
		&& 'yes' === $choice['action']
		&& 'yes' === $choice['advertisement'];
}

/**
 * Keep public-page signal delivery held unless CookieYes allows advertising.
 *
 * @param bool $held Whether another integration already holds signals.
 * @return bool
 */
function meta_for_woocommerce_cookieyes_hold_without_advertising( $held ) {
	return $held
		|| ! meta_for_woocommerce_cookieyes_allows_advertising();
}

// PHP_INT_MAX: runs after callbacks with a lower priority, so that they
// cannot remove the CookieYes hold.
add_filter(
	'facebook_signals_held',
	'meta_for_woocommerce_cookieyes_hold_without_advertising',
	PHP_INT_MAX
);

/**
 * Whether signals are held for this visitor. CookieYes is asked first, so
 * that a callback on "facebook_signals_held" can add a hold but not remove
 * the CookieYes one.
 *
 * @return bool
 */
function meta_for_woocommerce_cookieyes_signals_are_held() {
	if ( ! meta_for_woocommerce_cookieyes_allows_advertising() ) {
		return true;
	}

	return (bool) apply_filters( 'facebook_signals_held', false );
}

/**
 * Store the signal state for this request and for the browser.
 *
 * @param string $state 'held' or 'active'.
 */
function meta_for_woocommerce_cookieyes_store_state( $state ) {
	// Make the state available during the current PHP request.
	$_COOKIE['wc_facebook_signals_state'] = $state;

	if ( headers_sent() ) {
		return;
	}

	// Make the state available to JavaScript and later page requests.
	foreach ( meta_for_woocommerce_cookieyes_state_cookie_places() as $place ) {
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
function meta_for_woocommerce_cookieyes_state_cookie_places() {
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
 * Start the current page in the state that matches the CookieYes choice and
 * the site's other hold rules.
 */
function meta_for_woocommerce_cookieyes_set_initial_state() {
	meta_for_woocommerce_cookieyes_store_state(
		meta_for_woocommerce_cookieyes_signals_are_held()
			? 'held'
			: 'active'
	);
}

// Runs before Meta for WooCommerce reads the state. A hold rule from other
// code must be attached before this runs, also for "admin-ajax.php" requests.
add_action(
	'init',
	'meta_for_woocommerce_cookieyes_set_initial_state',
	1
);

/**
 * Refuse a release while signals are held for this visitor. The backend
 * checks the request with the visitor's cookies and every hold rule before
 * Meta for WooCommerce applies the new state.
 */
function meta_for_woocommerce_cookieyes_check_release() {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nothing is changed here. Meta for WooCommerce verifies the nonce before it changes the state.
	$state = isset( $_POST['state'] )
		? sanitize_text_field( wp_unslash( $_POST['state'] ) )
		: '';

	if (
		'active' !== $state ||
		! meta_for_woocommerce_cookieyes_signals_are_held()
	) {
		return;
	}

	// Store the refusal, so that the cookie and the page agree again.
	meta_for_woocommerce_cookieyes_store_state( 'held' );

	wp_send_json_error(
		array(
			'message' => 'Signals are held for this visitor.',
		),
		403
	);
}

add_action(
	'wp_ajax_wc_facebook_update_signals_state',
	'meta_for_woocommerce_cookieyes_check_release',
	0
);

add_action(
	'wp_ajax_nopriv_wc_facebook_update_signals_state',
	'meta_for_woocommerce_cookieyes_check_release',
	0
);

/**
 * React when the visitor saves or changes their CookieYes choice.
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

	function cookieYesAllowsAdvertising() {
		if ( typeof window.getCkyConsent !== 'function' ) {
			return false;
		}

		var choice = window.getCkyConsent();

		return !! (
			choice &&
			choice.isUserActionCompleted &&
			choice.categories &&
			choice.categories.advertisement
		);
	}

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

		// Reload only if the browser stored the held state. Without it, the
		// reloaded page would ask for the hold again and reload without end.
		if ( window.fbwcsignal.getState() !== 'held' ) {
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

	// "choice" is true or false when the caller has already read the stored
	// choice. Without it, the function asks CookieYes.
	function updateMetaTracking( choice ) {
		if (
			! window.fbwcsignal ||
			typeof window.fbwcsignal.getState !== 'function' ||
			typeof window.fbwcsignal.hold !== 'function' ||
			typeof window.fbwcsignal.release !== 'function'
		) {
			return;
		}

		var allowed = typeof choice === 'boolean'
			? choice
			: cookieYesAllowsAdvertising();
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
		'cookieyes_consent_update',
		function () {
			updateMetaTracking();
		}
	);

	// When the visitor closes the banner with its close button or with the
	// Escape key, CookieYes stores a completed choice and sends no event.
	// The script that chooses the starting state watches for this and calls
	// this function when the stored choice has changed.
	tracker.choiceChanged = function () {
		if ( ! storedChoiceAllowsAdvertising() ) {
			// A denial: tell the other tabs and store the hold.
			updateMetaTracking( false );
			return;
		}

		if ( cookieYesAllowsAdvertising() ) {
			updateMetaTracking( true );
		}
	};

	// The visitor has allowed Advertisement cookies on this page before this
	// code was there. Ask for the release now.
	if (
		tracker.grantedHere &&
		cookieYesAllowsAdvertising() &&
		storedChoiceAllowsAdvertising()
	) {
		updateMetaTracking( true );
	}

	// CookieYes sends no event for a choice that was stored on an earlier
	// page, and a page can start held with such a choice, for example on a
	// visit that starts on another website. Ask for the release once the page
	// has loaded. The backend checks that request.
	function releaseStoredChoice() {
		if (
			// The visitor has already changed the choice on this page.
			tracker.lastRelease !== 0 ||
			// The backend saw the choice and holds signals for another
			// reason. A choice made on this page since is newer.
			( tracker.serverHeld && ! tracker.grantedHere ) ||
			// Another tab has asked for a hold while this page was
			// loading.
			( tracker.heldByOtherTab && ! tracker.grantedHere ) ||
			! cookieYesAllowsAdvertising() ||
			// The visitor has withdrawn the permission in another tab
			// since CookieYes read the choice on this page.
			! storedChoiceAllowsAdvertising()
		) {
			return;
		}

		updateMetaTracking();
	}

	if ( document.readyState === 'complete' ) {
		releaseStoredChoice();
	} else {
		window.addEventListener( 'load', releaseStoredChoice );
	}

	// The choice as the browser stores it now. The copy that CookieYes keeps
	// in each page does not change with a choice in another tab.
	function storedChoice() {
		var match = document.cookie.match(
			/(?:^|;\s*)cookieyes-consent=([^;]*)/
		);

		return match ? match[ 1 ] : '';
	}

	function storedChoiceAllowsAdvertising() {
		var raw = storedChoice();

		try {
			raw = decodeURIComponent( raw );
		} catch ( error ) {
			return false;
		}

		var values  = {};
		var entries = raw.split( ',' );

		for ( var i = 0; i < entries.length; i++ ) {
			var separator = entries[ i ].indexOf( ':' );

			if ( separator > 0 ) {
				values[ entries[ i ].substring( 0, separator ).trim() ] =
					entries[ i ].substring( separator + 1 ).trim();
			}
		}

		return values.action === 'yes' && values.advertisement === 'yes';
	}

	function holdIfPermissionIsGone() {
		if ( ! storedChoiceAllowsAdvertising() ) {
			// Remember the hold, so that this page is not released by itself
			// when it has loaded.
			tracker.grantedHere    = false;
			tracker.heldByOtherTab = true;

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
 * stored CookieYes choice. It never turns a held state into an active one:
 * that step goes through the backend.
 */

/**
 * Mark a page that WordPress generates for the current request.
 *
 * A random value goes into the page and into the name of a short-lived
 * cookie. A full-page cache stores the page but not the cookie, so the script
 * below can tell a cached copy from a page the backend has just processed.
 * The cookie's value is two characters: the backend's decision ("h" for held,
 * "a" for active), and whether the backend saw the visitor's CookieYes
 * permission in this request ("1" or "0").
 *
 * @return string The value, or an empty string if the cookie could not be sent.
 */
function meta_for_woocommerce_cookieyes_page_token() {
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
			( meta_for_woocommerce_cookieyes_signals_are_held() ? 'h' : 'a' )
				. ( meta_for_woocommerce_cookieyes_allows_advertising() ? '1' : '0' ),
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
	'meta_for_woocommerce_cookieyes_page_token',
	1
);

add_action(
	'wp_head',
	function () {
		// Whether the site has a hold rule of its own on
		// "facebook_signals_held" besides the CookieYes rule of this file.
		$own_rules = false;

		global $wp_filter;

		if ( isset( $wp_filter['facebook_signals_held'] ) ) {
			foreach ( $wp_filter['facebook_signals_held']->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( 'meta_for_woocommerce_cookieyes_hold_without_advertising' !== $callback['function'] ) {
						$own_rules = true;
					}
				}
			}
		}

		/**
		 * Whether a cached page must ask the backend before signals become
		 * active for a visitor who has allowed Advertisement cookies. The
		 * default is true when the site has a hold rule of its own.
		 *
		 * @param bool $ask_server Whether to ask the backend first.
		 */
		$ask_server = (bool) apply_filters(
			'meta_for_woocommerce_cookieyes_ask_server_on_cached_pages',
			$own_rules
		);
		?>
<script id="meta-wc-signals-initial-state">
( function () {
	'use strict';

	var stateCookie  = 'wc_facebook_signals_state';
	var cookiePlaces = <?php echo wp_json_encode( meta_for_woocommerce_cookieyes_state_cookie_places() ); ?>;

	// Shared with the code that reacts to CookieYes, which loads later.
	var tracker = window.metaWcSignalsTracker = window.metaWcSignalsTracker || {
		lastRelease: 0,
		pendingRelease: 0,
	};
	var askServer   = <?php echo wp_json_encode( $ask_server ); ?>;
	var pageToken   = <?php echo wp_json_encode( meta_for_woocommerce_cookieyes_page_token() ); ?>;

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

	function cookieYesAllowsAdvertising() {
		var raw = readCookie( 'cookieyes-consent' );

		try {
			raw = decodeURIComponent( raw );
		} catch ( error ) {
			return false;
		}

		var values  = {};
		var entries = raw.split( ',' );

		for ( var i = 0; i < entries.length; i++ ) {
			var separator = entries[ i ].indexOf( ':' );

			if ( separator > 0 ) {
				values[ entries[ i ].substring( 0, separator ).trim() ] =
					entries[ i ].substring( separator + 1 ).trim();
			}
		}

		return values.action === 'yes' && values.advertisement === 'yes';
	}

	var allowed = cookieYesAllowsAdvertising();
	var state   = readState();

	// The cookie of this page, named after the random value in the page.
	var pageCookie = 'meta_wc_signals_page_' + pageToken;
	var pageMark   = pageToken !== '' ? readCookie( pageCookie ) : '';

	// True only when WordPress generated this page for the current request.
	var generatedNow = pageMark !== '';

	// The backend's decision for that request. It comes with the page cookie.
	var serverActive = pageMark.charAt( 0 ) === 'a';

	// True when the backend saw the CookieYes permission in that request.
	var serverSawPermission = pageMark.charAt( 1 ) === '1';

	// The value is for one page view. A cached copy of this page must not match.
	if ( pageToken !== '' ) {
		document.cookie = pageCookie + '=;max-age=0;path=/';
	}

	// The backend saw that CookieYes allows Advertisement cookies and holds
	// signals all the same: another hold rule of the site applies.
	var serverHeld =
		generatedNow && ! serverActive && serverSawPermission && allowed;

	if ( serverHeld ) {
		tracker.serverHeld = true;
	}

	var desired;

	if ( ! allowed ) {
		desired = 'held';
	} else if ( generatedNow ) {
		// The backend's decision for this request. A hold is kept, and the
		// browser adds one when the state cookie does not say active. If the
		// backend did not see the CookieYes permission, the page starts held and
		// is released when it has loaded.
		desired = serverActive && state === 'active' ? 'active' : 'held';
	} else if ( state !== 'held' && ! askServer ) {
		// A cached page, and nothing says held.
		desired = 'active';
	} else {
		// A cached page with a stored hold, or a site that asks the backend
		// first: the release is asked for when the page has loaded.
		desired = 'held';
	}

	if ( state !== desired || cookiePlaces.length > 1 ) {
		writeState( desired );
	}

	// Hold this page: after a message from another tab, or after a denial on
	// this page before the code that reacts to CookieYes has loaded.
	function holdThisPage() {
		// The code that reacts to CookieYes has loaded: it holds the page.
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
			// One channel for the whole host: CookieYes stores one choice
			// for it, in a cookie with the path "/".
			tracker.channel = new window.BroadcastChannel( 'meta-wc-signals' );
			tracker.channel.onmessage = function ( event ) {
				if ( event.data === 'held' ) {
					// Remember the hold: the page must not be released by
					// itself when it has loaded.
					tracker.grantedHere    = false;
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

	// Until the code that reacts to CookieYes has loaded, the event is
	// handled here. CookieYes also sends it when it starts for a visitor who
	// has not answered the banner, with the categories that are on by default.
	// So the stored choice must be complete and allow Advertisement cookies
	// as well.
	document.addEventListener(
		'cookieyes_consent_update',
		function ( event ) {
			if ( typeof tracker.holdOpenPage === 'function' ) {
				return;
			}

			var accepted = event && event.detail && event.detail.accepted;

			if (
				accepted &&
				typeof accepted.indexOf === 'function' &&
				accepted.indexOf( 'advertisement' ) !== -1 &&
				cookieYesAllowsAdvertising()
			) {
				// The visitor has completed a choice on this page that
				// allows Advertisement cookies.
				tracker.grantedHere = true;
				return;
			}

			// No completed permission. Tell the other tabs and hold this
			// page.
			tracker.announceHold();
			holdThisPage();
		}
	);

	// When the visitor closes the banner with its close button or with the
	// Escape key, CookieYes stores a completed choice and sends no event.
	// Compare the stored choice before and after a click on a CookieYes
	// control and before and after the Escape key.
	function recheckAfterBannerAction() {
		var before = readCookie( 'cookieyes-consent' );

		window.setTimeout(
			function () {
				if ( readCookie( 'cookieyes-consent' ) === before ) {
					return;
				}

				if ( typeof tracker.choiceChanged === 'function' ) {
					// The code that reacts to CookieYes has loaded and
					// handles the new choice.
					tracker.choiceChanged();
					return;
				}

				if ( cookieYesAllowsAdvertising() ) {
					// The visitor has allowed Advertisement cookies on
					// this page. That code asks for the release as soon
					// as it has loaded.
					tracker.grantedHere = true;
					return;
				}

				// A denial. Tell the other tabs and hold this page.
				tracker.announceHold();
				holdThisPage();
			},
			0
		);
	}

	// These listeners run before CookieYes handles the action, so that the
	// stored choice can be read before it changes.
	window.addEventListener(
		'click',
		function ( event ) {
			var target = event.target;

			if (
				target &&
				typeof target.closest === 'function' &&
				target.closest( '[data-cky-tag]' )
			) {
				recheckAfterBannerAction();
			}
		},
		true
	);

	window.addEventListener(
		'keydown',
		function ( event ) {
			if ( event.key === 'Escape' || event.key === 'Esc' ) {
				recheckAfterBannerAction();
			}
		},
		true
	);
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
Meta for WooCommerce Hold/Release Signals for CookieYes
```

Must-use plugins do not require activation.

### 4. Clear cached pages

Clear any WordPress page cache, server cache and CDN cache after adding or changing the integration. An old cached page may contain signal initialization generated before the integration was installed.

If the site uses a full-page cache, also complete the checks in [Sites that use a full-page cache](#sites-that-use-a-full-page-cache).

## How the backend setup works

### Reading the CookieYes choice

CookieYes stores values in `cookieyes-consent` using entries such as:

```text
action:yes,necessary:yes,functional:no,analytics:no,advertisement:yes
```

The PHP code parses these into exact key/value pairs. Advertisement permission is allowed only when both of these values are present:

```php
'action'        => 'yes'
'advertisement' => 'yes'
```

Using exact values avoids treating an incomplete choice or a similarly named category as permission.

### Establishing the initial state

The must-use plugin sets the state on the WordPress `init` action with priority 1, before Meta for WooCommerce reads it. It asks every hold rule of the site, not only CookieYes:

```php
$state = meta_for_woocommerce_cookieyes_signals_are_held()
	? 'held'
	: 'active';
```

`meta_for_woocommerce_cookieyes_signals_are_held()` asks CookieYes directly first. If CookieYes has not recorded Advertisement permission, signals are held, and no other code can change that. Only then does the function run the Meta for WooCommerce `facebook_signals_held` filter, so that a rule from another integration or from your own code can add a hold. The page starts `active` only when CookieYes allows Advertisement cookies and no rule holds signals. [Adding a hold rule of your own](#adding-a-hold-rule-of-your-own) describes what such a rule must do.

The integration then updates the state for the current PHP request:

```php
$_COOKIE['wc_facebook_signals_state'] = $state;
```

It also sends `wc_facebook_signals_state` to the browser with `setcookie()` so JavaScript and later requests can read it.

Meta for WooCommerce stores this cookie in two ways. Its browser code uses the path `/` and no domain. Its backend uses the cookie path and the cookie domain of WordPress (`COOKIEPATH` and `COOKIE_DOMAIN`). On most sites that is one and the same cookie. On a store in a subdirectory, for example `https://example.com/shop/`, or on a site with a cookie domain set, these are two cookies with the same name, and the browser reads the one with the longer path first. An older value in one of them could then win over a newer value in the other. The integration therefore writes the same value to both places, in the backend and in the script that chooses the starting state, and that script treats a hold in either of them as a hold.

A page is not reloaded for a hold that a newer choice has replaced. When the answer to a hold arrives and the page is active again, or a release is on its way, the page stays as it is.

### Applying the server-side hold

Meta for WooCommerce exposes `facebook_signals_held` so integrations can control whether eligible public-page signals are held. The example returns `true` when CookieYes has not recorded Advertisement permission:

```php
return $held
	|| ! meta_for_woocommerce_cookieyes_allows_advertising();
```

The existing `$held` value is preserved. The CookieYes integration can add a hold, but it does not force signals to become active when another integration has already held them.

The rule is a named function, `meta_for_woocommerce_cookieyes_hold_without_advertising()`. The code that prints the starting-state script uses that name to tell this rule apart from other hold rules on the same filter.

The rule is attached with the priority `PHP_INT_MAX`, so it runs after every callback with a lower priority. Meta for WooCommerce reads the result of this filter when it sends events from the server. A callback with a lower priority that returns `false` without looking at the value it receives would otherwise remove the CookieYes hold from that result.

WordPress runs callbacks with the same priority in the order in which they were attached. A callback that other code attaches with `PHP_INT_MAX` after this integration has attached its rule therefore runs after the rule. Such a callback must return `true` whenever it receives `true`. A callback that was attached with `PHP_INT_MAX` before this integration, for example by a must-use plugin that loads earlier, runs before the rule and cannot remove the hold. If it replaces the value, the release check of this integration still refuses the release, but Meta for WooCommerce no longer treats signals as held when it sends events from the server. Do not attach a callback that replaces the value at this priority after this integration has loaded.

### Checking a release on the server

The browser asks for a release with the `wc_facebook_update_signals_state` request. The integration checks that request before Meta for WooCommerce applies it:

```php
if (
	'active' !== $state ||
	! meta_for_woocommerce_cookieyes_signals_are_held()
) {
	return;
}

meta_for_woocommerce_cookieyes_store_state( 'held' );

wp_send_json_error( /* ... */, 403 );
```

The check uses the same helper as the initial state. It reads the visitor's CookieYes cookie first. Without Advertisement permission there, the release is refused, whatever other code returns. After that, any other hold rule on the `facebook_signals_held` filter can refuse it as well. In both cases the request returns `403` and the page stays held. CookieYes allowing Advertisement cookies is therefore not enough to release signals while another rule holds them. A request to hold signals is never refused.

The refusal also sets the state cookie to `held`. The browser writes `active` to that cookie before it sends the request, so without this step `window.fbwcsignal.getState()` would report `active` on a page that is held. Writing the cookie at this point also covers a rule that becomes known only after the initial state was stored, for example one that other code attaches later in the request.

### Adding a hold rule of your own

Other code can hold signals for certain visitors through the same `facebook_signals_held` filter, for example for visitors from one region or for logged-in staff. The integration applies such a rule to the starting state and to every release request. For that, the rule has to meet five requirements:

* Keep a hold that is already there. Return `true` whenever the value that the callback receives is `true`. The integration protects the CookieYes hold against a callback with a lower priority that does not, but it cannot protect a hold from a third rule.
* Use the default priority, as the example below does, or any priority below `PHP_INT_MAX`. A callback that is attached with `PHP_INT_MAX` after this integration has loaded runs after the CookieYes rule and has the last word on the result that Meta for WooCommerce uses for server events. One that was attached with `PHP_INT_MAX` earlier, for example by a must-use plugin that loads first, runs before the rule. In both cases a lower priority avoids the question.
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

Test the rule in both kinds of request. Use a visitor whom the rule holds and who has allowed Advertisement cookies in the CookieYes banner:

| Step | Expected result |
| :--- | :--- |
| 1. Storefront request: open a product page that is not served from a cache. | `window.fbwcsignal.getState()` returns `held`, and the Network panel shows no request to `facebook.com/tr`. |
| 2. Release request: on the same page, run `window.fbwcsignal.release().catch( function ( error ) { console.log( error ); } );` in the browser Console. | The Network panel shows a `wc_facebook_update_signals_state` request with the status `403`. Its response says that signals are held for this visitor. `getState()` still returns `held`, and no request to `facebook.com/tr` appears. |

If the request in step 2 returns `200` and the page becomes active, the rule did not hold this visitor during the release request. Check two things:

* The rule is attached during `admin-ajax.php` requests.
* The rule returns `true` there. A check that uses data which only a storefront request has, such as the page being viewed, returns `false` during the release request although the callback runs.

## How the browser setup works

The browser code has two parts: the script that chooses the state in which a page starts, described in [Choosing the starting state in the browser](#choosing-the-starting-state-in-the-browser), and the bridge that reacts when the choice changes.

The CookieYes bridge is attached after Meta for WooCommerce's signal helper:

```php
wp_add_inline_script(
	'wc-facebook-signals',
	$script,
	'after'
);
```

This makes `window.fbwcsignal` available before the bridge runs. The `wp_enqueue_scripts` hook uses priority `20` because Meta for WooCommerce normally enqueues its helper at the default priority before the integration attaches the inline script.

### Responding to CookieYes

The bridge listens for:

```text
cookieyes_consent_update
```

When CookieYes dispatches that event, the bridge reads the current choice through:

```js
window.getCkyConsent();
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

### When the visitor closes the banner

CookieYes does not send the `cookieyes_consent_update` event for every way to complete a choice. A banner can show a close button, and a visitor can also close some banners with the Escape key. CookieYes then stores a completed choice and sends no event. The choice allows Advertisement cookies or denies them. That depends on the settings of the banner, and not only on the default of the Advertisement category, so read the result from the `cookieyes-consent` cookie.

The script that chooses the starting state therefore compares the stored choice before and after a click on a CookieYes control, and before and after the Escape key. It does this from the start of the page, so a choice is also noticed before the bridge has loaded:

```js
function recheckAfterBannerAction() {
	var before = readCookie( 'cookieyes-consent' );

	window.setTimeout(
		function () {
			if ( readCookie( 'cookieyes-consent' ) === before ) {
				return;
			}

			if ( typeof tracker.choiceChanged === 'function' ) {
				tracker.choiceChanged();
				return;
			}

			if ( cookieYesAllowsAdvertising() ) {
				tracker.grantedHere = true;
				return;
			}

			tracker.announceHold();
			holdThisPage();
		},
		0
	);
}
```

The step does nothing unless the action has changed the value of the `cookieyes-consent` cookie. A click on a control that completes no choice, or the Escape key while no banner is open, therefore changes nothing on the page. The two listeners are attached to `window` for the capture phase, so that they read the stored choice before CookieYes changes it.

When the bridge has loaded, it handles the new choice in `tracker.choiceChanged()`:

* A denial is handled like a denial that comes with the event. The page sends the message described in [Holding pages that are already open](#holding-pages-that-are-already-open) to the other tabs, also when it is held already. It holds itself if it is active. If it is held and the state cookie says `active`, because another tab has released signals since, it stores the hold again.
* If the new choice allows Advertisement cookies, the bridge asks for the release, and the backend checks that request like every other release.

Before the bridge has loaded, the script acts itself:

* After a denial it sends the message to the other tabs and holds the page.
* After a choice that allows Advertisement cookies it sets `tracker.grantedHere`. The bridge asks for the release as soon as it has loaded. The backend decided for the page before that choice was made, so the bridge asks even when the backend held the page or another tab has reported a hold in the meantime. The backend checks the request, and a hold rule from other code still applies.

A choice on the buttons of the banner, such as **Accept All**, comes with the event. The listener for the event, described in [Holding pages that are already open](#holding-pages-that-are-already-open), sets `tracker.grantedHere` for it in the same way. It does not need a change of the cookie: if the visitor has already chosen **Accept All** in another tab, the same choice on this page stores the same value again.

### Releasing a stored choice after the page has loaded

CookieYes sends the `cookieyes_consent_update` event when the visitor makes or changes a choice. It sends nothing for a choice that was stored on an earlier page. A page can still start `held` with such a choice. The most common case is a visit that starts on another website, for example through an ad, a search result or a link in a newsletter that opens in the browser. CookieYes stores its cookie with `SameSite=Strict`, so the browser leaves it out of that first page request. The backend cannot see the stored choice and starts the page held, while JavaScript on the page can read the cookie.

The bridge therefore compares once more when the page has loaded:

```js
if (
	tracker.lastRelease !== 0 ||
	( tracker.serverHeld && ! tracker.grantedHere ) ||
	( tracker.heldByOtherTab && ! tracker.grantedHere ) ||
	! cookieYesAllowsAdvertising() ||
	! storedChoiceAllowsAdvertising()
) {
	return;
}

updateMetaTracking();
```

`tracker.heldByOtherTab` is set when another tab has reported a hold while this page was loading. The page then stays held until the visitor makes a choice on it or opens the next page. `tracker.grantedHere` is set when the visitor has made such a choice on this page, as described in [When the visitor closes the banner](#when-the-visitor-closes-the-banner). `storedChoiceAllowsAdvertising()` reads the `cookieyes-consent` cookie as it is at that moment. It stops the release when the visitor has withdrawn the permission in another tab after CookieYes read the choice on this page.

If CookieYes allows Advertisement cookies and the page is still held, the bridge asks for the release. That request comes from the store's own page, so the browser sends the CookieYes cookie with it, and the backend decides as described in [Checking a release on the server](#checking-a-release-on-the-server). Another hold rule of the site can still refuse it. The step never holds signals, and it does nothing when the visitor has already changed the choice on this page.

`tracker.serverHeld` is set by the script described in [Choosing the starting state in the browser](#choosing-the-starting-state-in-the-browser), when the backend saw the stored choice in the page request and holds signals for another reason. The bridge then sends no release request on that page.

### Releasing Signals

When Advertisement permission is allowed, the bridge calls:

```js
window.fbwcsignal.release();
```

Release changes the state to `active` and allows Meta for WooCommerce to send eligible recent events held during the current page visit. The page does not reload.

The backend checks the release for this visitor first, as described in [Checking a release on the server](#checking-a-release-on-the-server). If it refuses, the page stays held and the browser Console shows a release error.

### Holding Signals

When Advertisement permission is denied or withdrawn, the bridge calls:

```js
window.fbwcsignal.hold();
```

`window.fbwcsignal.hold()` stops the Meta Pixel in the browser immediately, before the state request completes, so nothing fires while that request is in flight. If a release was still in progress when the hold happened, its response is discarded when it arrives: the Meta Pixel stays stopped, nothing is replayed, and events the server had already accepted are dropped from the browser queue so they are not posted twice.

The page reloads after the hold request so the next request starts in the held state. The error callback also reloads because the backend will recalculate the state from CookieYes when the new request reaches WordPress.

The bridge reloads only if the browser stored the held state. A browser that refuses the cookie would ask for the hold again on the reloaded page and reload without end. In that case the hold applies to the current page, in memory.

### Holding pages that are already open

Each open page keeps the state it started with in memory. When the visitor withdraws Advertisement permission in one tab, a page of the store that is open in another tab would stay active. `window.fbwcsignal.getState()` returns `held` there, because all tabs share the cookie, but events from that page would still be passed to the Meta Pixel. The bridge therefore holds such pages in two ways:

* A page on which CookieYes reports that Advertisement cookies are not allowed sends a message to the other open tabs of the store, through a `BroadcastChannel` named `meta-wc-signals`. CookieYes stores one choice for the whole host, in a cookie with the path `/`, so one channel for the host matches it. It does so even when that page is held already, because a page in another tab can be active at the same time. Every page listens for this message from the start, in the script that chooses the starting state, so the message also reaches a page that is still loading. A page that receives it holds signals at once. A page that receives it while it is still loading also does not release signals by itself when it has loaded, even if the visitor has given the permission again in the other tab in the meantime. It stays held until the visitor makes a choice on it or opens the next page. The message also ends a permission that the visitor gave on that page earlier and that the page has not acted on yet, because its own code had not loaded: that permission is older than the hold. A later choice on the page counts again.
* The same script also listens for the `cookieyes_consent_update` event of CookieYes until the bridge has loaded. From then on the bridge handles the event. CookieYes sends the event when the visitor makes a choice, and also when it starts on a page for a visitor who has not answered the banner. In that second case the event lists the categories that are switched on by default, and CookieYes has just stored the unanswered state. It stores that state also over a choice that the visitor has made in another tab while this page was loading. The script therefore does not trust the list alone. It reads the `cookieyes-consent` cookie and counts the event as a permission only if the stored choice is complete and allows Advertisement cookies. It then sets `tracker.grantedHere`, and the bridge asks for the release as soon as it has loaded. In every other case the script holds the page at once and sends the message to the other tabs. The script also notices a choice that CookieYes stores without the event, as described in [When the visitor closes the banner](#when-the-visitor-closes-the-banner).
* Each page checks the stored choice again when the bridge attaches, and each time the visitor returns to the page: when the tab becomes visible, when the window gets the focus, and when the browser restores the page from its Back/Forward cache. The first check covers a withdrawal in another tab while the page was still loading. These checks also cover a tab that was suspended, a browser without `BroadcastChannel`, and a page that the visitor returns to with the Back button after withdrawing the permission on a later page. A page that finds the permission gone in one of these checks also sends the message to the other tabs. It also remembers the hold, like a page that has received the message: it does not release signals by itself when it has loaded, even if the visitor has given the permission again elsewhere in the meantime.

For this check the bridge reads the `cookieyes-consent` cookie itself. `window.getCkyConsent()` answers from a copy that CookieYes keeps in each page, and that copy does not change when the visitor changes the choice in another tab.

The message reaches only pages of the same origin: the same scheme, host and port. If your site keeps the CookieYes choice for a parent domain, so that several hosts such as `www.example.com` and `shop.example.com` share one choice, a page that is open on another host does not receive it. Such a page reads the shared choice and holds signals when the visitor returns to it, through the check of the stored choice described above, or at its next page load. Until then it can still send browser events.

These pages are held without a reload, so that nothing the visitor has entered on them is lost. Events from such a page are queued and not sent. This step only holds. A permission that the visitor gives in one tab applies to the browser events of the other open tabs from their next page load. Events that Meta for WooCommerce sends from the server follow the new permission at once, because every new request to the store carries the current choice. This includes requests from a tab that is still held, such as adding a product to the cart.

### Choosing the starting state in the browser

In the browser, Meta for WooCommerce takes its starting state from the `wc_facebook_signals_state` cookie alone. That cookie can be wrong for the page that is loading:

* All tabs of the browser share the cookie. Another tab can change it after the backend has answered and before the page starts.
* A page served from a full-page cache did not run the backend code for this visitor.
* A browser can refuse the cookie.

The must-use plugin therefore prints a small script at the top of `<head>`, with the ID `meta-wc-signals-initial-state`. The script is part of every page, and a full-page cache stores it with the page. It runs in the visitor's browser before Meta for WooCommerce reads the signal state. It reads `cookieyes-consent` and `wc_facebook_signals_state` and chooses the starting state:

| `cookieyes-consent` | Page | Result |
| :--- | :--- | :--- |
| Anything other than `action:yes` with `advertisement:yes`, or the cookie is missing | Any | The page starts `held`. |
| Contains `action:yes` and `advertisement:yes` | WordPress generated it for this request | The page keeps the state that the backend has just set. If the backend did not see the CookieYes cookie in that request, the page starts `held` and asks the backend for the release. It does the same if the backend has set `active` but the state cookie does not say `active` when the script runs, for example because another tab has stored a hold since the backend answered. A page that the backend itself has held for a visitor whose permission it saw stays held and asks for nothing. |
| Contains `action:yes` and `advertisement:yes` | Served from the cache | The page starts `active`, unless the state cookie says `held` or the site asks the backend first. In those two cases it starts `held` and asks the backend for the release. |

The cookie is written only when its value has to change. On a store whose state cookie is kept in two places, as described in [Establishing the initial state](#establishing-the-initial-state), the script writes both on every page view, so that they stay the same. The script never changes `held` to `active` by itself when it chooses the starting state. That step always goes through the backend check described in [Checking a release on the server](#checking-a-release-on-the-server).

On a page that WordPress has just generated, the backend has already decided for this visitor, with every hold rule of the site. The script keeps a hold that the backend has set, even when CookieYes allows Advertisement cookies, and nothing on that page releases signals automatically against it.

To tell the two kinds of page apart, the backend prints a random value into the page and sets a short-lived cookie whose name is `meta_wc_signals_page_` followed by that value. A full-page cache stores the page but not the cookie, so the script finds the cookie only on a page that WordPress generated for the current request. Every generated page has a cookie of its own. Two pages that load at the same time, for example in two tabs, therefore do not read or remove each other's cookie. The value of the cookie is two characters. The first is the backend's decision for that request: held or active. The second says whether the backend saw the visitor's CookieYes permission in that request. The cookie contains nothing else and lasts for one minute at most. The script removes it as soon as it has read it.

On a page that WordPress has just generated, the script takes the backend's decision from this cookie and not from the state cookie. All tabs of the browser share the state cookie, and another tab can write `active` to it between the backend's answer and the moment this script runs, for example while it asks for a release that the backend then refuses. The page starts `active` only when the backend decided so for this request and the state cookie says `active` as well. A hold from either side is kept.

The last character separates two cases in which a generated page is held although CookieYes allows Advertisement cookies. If the backend saw the permission, another hold rule of the site applies, and the page sends no release request. If the backend did not see it, the browser left the CookieYes cookie out of the page request, as described in [Releasing a stored choice after the page has loaded](#releasing-a-stored-choice-after-the-page-has-loaded), and the page asks the backend again when it has loaded.

The same step releases a cached page that starts `held` although CookieYes already allows Advertisement cookies. The backend accepts or refuses the request.

A cached page is the same for every visitor, so it cannot contain the result of a PHP rule that depends on the visitor, for example a separate `facebook_signals_held` rule that holds certain visitors. One case remains open by default: a visitor whose CookieYes choice allows Advertisement cookies, and who has no `held` state stored, starts active on a cached page without any request. If the site has hold rules that depend on the visitor, turn that off, so that such a page starts held and becomes active only after the backend has accepted the release:

```php
add_filter(
	'meta_for_woocommerce_cookieyes_ask_server_on_cached_pages',
	'__return_true'
);
```

The script turns this on by itself when a hold rule other than the one of this integration is attached to the `facebook_signals_held` filter at the time the page is generated. Asking the backend helps only if the rule also runs there. The rule must be attached for every request, including the `admin-ajax.php` request that asks for the release, as described in [Adding a hold rule of your own](#adding-a-hold-rule-of-your-own). A rule that is attached for storefront requests only is not applied to a release, with or without this setting. With this setting, every cached page view by a visitor who has allowed Advertisement cookies makes the two release requests to WordPress, and the page's events are sent after the first one has been accepted.

## What happens during each visitor flow

### First visit before the visitor makes a choice

When a visitor opens the website without an existing CookieYes choice:

1. The backend setup does not find a completed choice that allows Advertisement cookies.
2. It sets Meta Signals to `held` before Meta for WooCommerce processes the page.
3. The Meta Pixel does not begin normal event delivery.
4. Eligible Conversions API events generated from activity on that public page are not sent immediately.
5. Eligible event data from the current page visit can be held temporarily in the browser's memory.

If the visitor leaves the page before giving permission, the held browser events are not saved or sent. They are lost when the page closes.

### The visitor allows Advertisement cookies

When the visitor allows Advertisement cookies:

1. CookieYes updates `cookieyes-consent`.
2. CookieYes dispatches `cookieyes_consent_update`.
3. The integration confirms that the visitor completed a choice and allowed the Advertisement category.
4. It calls `window.fbwcsignal.release()`.
5. Meta for WooCommerce changes `wc_facebook_signals_state` to `active`.
6. The plugin can send eligible recent events held during that same page visit.
7. The Meta Pixel begins normal event delivery.
8. Signals remain active on later pages while Advertisement permission remains allowed.

Release does not recover events from an earlier page visit. It can only send eligible events still available from the current page.

### The visitor denies Advertisement cookies

When the visitor completes a choice without allowing Advertisement cookies:

1. CookieYes records the completed choice with Advertisement permission disabled.
2. The desired Meta state remains `held`.
3. The integration does not release signals.
4. Meta Pixel and eligible public-page Conversions API events remain held.

If signals were already held, no additional hold request or page reload is necessary.

### A returning visitor loads another page

At the beginning of each request that reaches WordPress, the backend setup reads the current CookieYes choice:

* If the visitor previously allowed Advertisement cookies, the page starts with signals `active`, unless another hold rule of the site holds signals for this visitor.
* If the visit starts on another website, the browser leaves the CookieYes cookie out of the first request. That page starts with signals `held` and is released when it has loaded, as described in [Releasing a stored choice after the page has loaded](#releasing-a-stored-choice-after-the-page-has-loaded). Later pages of the visit start `active`.
* If the visitor denied Advertisement cookies or has not completed a choice, the page starts with signals `held`.

### The visitor withdraws Advertisement permission

When a visitor disables the Advertisement category after signals were active:

1. CookieYes updates the visitor's choice.
2. The integration detects that Advertisement permission is no longer allowed.
3. It calls `window.fbwcsignal.hold()`.
4. Meta for WooCommerce changes `wc_facebook_signals_state` to `held`.
5. The integration reloads the page after the hold request finishes.
6. The reloaded page begins with signals held.

The reload is required because holding signals does not retract events already sent earlier on the active page. It ensures that subsequent visitor activity is processed from a page that started in the held state.

Pages of the store that are open in other tabs are held as well, without a reload, as described in [Holding pages that are already open](#holding-pages-that-are-already-open).

### The visitor grants permission again

If the visitor later enables Advertisement cookies again:

1. CookieYes records the new choice.
2. The integration calls `release()`.
3. Meta Signals become `active`.
4. Eligible recent events from the current page can be sent.
5. Signals continue normally on later pages.

## How to verify the setup

Test in a private browser window so existing CookieYes and Meta cookies do not affect the result. These Console commands show the current CookieYes choice and Meta state:

```js
window.getCkyConsent();
window.fbwcsignal.getState();
```

Check these scenarios:

| Scenario | Expected result |
| :--- | :--- |
| No choice or Advertisement denied | `getState()` returns `held`. Meta for WooCommerce does not set new `_fbp` or `_fbc` attribution cookies or immediately send eligible public-page events. |
| Advertisement allowed | CookieYes reports a completed choice with `categories.advertisement` set to `true`, and `getState()` returns `active`. The Network panel can show `wc_facebook_update_signals_state` followed by `facebook_release_signals`. |
| Advertisement withdrawn | The page reloads and `getState()` returns `held`. Events sent before withdrawal are not retracted. |
| Later page load | The page starts `active` after permission or `held` after denial or withdrawal. |
| Advertisement permission is withdrawn while a second tab is open. Allow Advertisement cookies, open a product page in two tabs and withdraw the permission in the first tab. Then switch to the second tab without reloading it and add a product to the cart. | The second tab has not reloaded. `getState()` returns `held` there. Its Network panel shows one `wc_facebook_update_signals_state` request with the status `200`, which is the hold of that tab, and no request to `facebook.com/tr` after the withdrawal. |
| The banner is closed without a choice on its buttons. This applies only if your banner shows a close button or can be closed with the Escape key. As a new visitor, open one page and close the banner in that way. Then read the `cookieyes-consent` cookie in the browser's developer tools. | The result follows the value that CookieYes has stored. If the cookie contains `action:yes` and `advertisement:yes`, the page is released: `getState()` returns `active` and the Network panel shows the two release requests with the status `200`. If it contains `advertisement:no`, `getState()` stays `held` and no release request is sent. |
| The banner is closed in a second tab. This applies to the same banners. Open the store in two tabs as a new visitor. Choose **Accept All** in the first tab and note the value of the `cookieyes-consent` cookie. Then close the banner in the second tab without a choice on its buttons and read the cookie again. | The result follows the value that CookieYes has stored after the close. If the cookie contains `advertisement:no`, both tabs are held: `getState()` returns `held` in both, and the first tab sends no further request to `facebook.com/tr`. If it still contains `action:yes` and `advertisement:yes`, the first tab stays active. The second tab is then released, with the two release requests, if the close has changed the value of the cookie in any field. If the value is the same as before, the second tab stays held until its next page load. |
| Advertisement cookies are rejected in a tab that is still held. As a new visitor, open a product page in two tabs and leave the banner open in both. Allow Advertisement cookies in the first tab, then reject them on the banner of the second tab. Switch to the first tab without reloading it and add a product to the cart. | The first tab became `active` when the cookies were allowed. After the rejection in the second tab, `getState()` returns `held` in the first tab, and its Network panel shows no request to `facebook.com/tr` after the rejection. |
| A visitor who has allowed Advertisement cookies arrives through a link on another website. To test, allow Advertisement cookies, open a page of a different website in the same tab and follow a link from there to a page of the store that is not served from a cache. | The page starts `held` and becomes `active` when it has loaded. The Network panel shows `wc_facebook_update_signals_state` followed by `facebook_release_signals`, once each, and the page's events are sent. |

The Meta Pixel library itself may still load while signals are held. The important check is whether event delivery remains held.

## Verify Conversions API events in WooCommerce logs

Browser developer tools cannot show the final server-to-server request from WordPress to Meta. To check it:

1. Go to **Marketing > Facebook**, enable **Enable debug mode**, and save. Leave request headers excluded. Treat the entire log as sensitive because connection details, including access credentials, may still appear in request URLs.
2. While signals are `held`, view a product or generate another controlled event.
3. Go to **WooCommerce > Status > Logs** and open the latest log with the `facebook_for_woocommerce` source. It should not contain a corresponding `/events` request for that controlled public-page event.
4. Return to the same page and allow Advertisement cookies. After release, refresh the log and confirm that a `/{pixel-id}/events` request contains the event name or event identifier, followed by Meta's response.
5. Do not share the log. Turn debug mode off after testing because logs can grow and may contain event payloads or sensitive connection data.

Other plugin and backend activity may appear in the log, so compare the controlled event's name, time or event identifier. Complete request and response information may be unavailable if a custom integration enables non-blocking server requests through `wc_facebook_pixel_events_non_blocking`. Meta Events Manager can provide an additional final check.

## Sites that use a full-page cache

A full-page cache serves stored pages without running WordPress. This includes caching plugins, server caches such as Varnish and CDNs that cache HTML. The backend code of the must-use plugin does not run for those page views, so it cannot set `wc_facebook_signals_state`. The script described in [Choosing the starting state in the browser](#choosing-the-starting-state-in-the-browser) covers these page views: the cache stores it with the page, and it chooses the starting state in the visitor's browser. It can do so only if the cache meets the requirements below. Otherwise a visitor who does not have the state cookie yet can start with signals active before making a choice.

If any public page of the store can be served from a full-page cache, complete the two steps below. If you are not sure whether the site is cached, complete them anyway.

### 1. Check the cache configuration

* Keep the script with the ID `meta-wc-signals-initial-state` inline and where it is. If a caching or performance tool delays, defers, combines or moves JavaScript, exclude this script. It must run before the Meta for WooCommerce code in `<head>`.
* Do not let such a tool delay CookieYes, `wc-facebook-signals` or the bridge until the visitor interacts with the page.
* Do not cache the cart, checkout, order received and My account pages. Most caching plugins exclude WooCommerce's own pages automatically. Add any additional checkout page by hand.
* Make sure the cache stores the page without its `Set-Cookie` response headers. The check for a cached page depends on that: a cache that replays the `meta_wc_signals_page_…` cookie of a page makes the cached copy look like a generated page.
* Do not serve cached pages to visitors who are logged in, and that includes customers. WordPress creates the nonce in a page for the visitor that the page was generated for. A page that was generated for a logged-out visitor contains a nonce that WordPress rejects for a logged-in customer, and the release and hold requests from that page then return `403`, however new the cached copy is. Most caching plugins leave logged-in visitors out by default. On a server cache or a CDN, bypass the cache for every request that carries a cookie whose name starts with `wordpress_logged_in_`.
* Keep cached pages for no longer than 10 hours. The release and hold requests use a WordPress nonce that is printed into the page. A nonce stops working after 12 to 24 hours, and the requests from an older cached page then return `403`.
* Clear every page cache, server cache and CDN cache after adding the code. Pages cached earlier do not contain the script.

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
| A new visitor, prepared as described above, has not answered the banner | `window.fbwcsignal.getState()` returns `held`. There is no `_fbp` cookie, the Network panel shows no request to `facebook.com/tr` and the page does not reload. |
| The visitor adds a product to the cart before answering the banner | The state stays `held` and no request to `facebook.com/tr` appears. |
| The visitor allows Advertisement cookies on that page | `getState()` returns `active`. The Network panel shows `wc_facebook_update_signals_state` followed by `facebook_release_signals`, and the page's events are sent. |
| The visitor opens another cached page after allowing Advertisement cookies | The page starts `active` and sends its events. |
| The visitor withdraws Advertisement permission | The page reloads and `getState()` returns `held`. |
| Only for sites with their own hold rules that depend on the visitor: a visitor who has allowed Advertisement cookies, and whom the rule holds, opens a page that WordPress generates and then a cached page | Both pages stay `held` and no request to `facebook.com/tr` appears. On the cached page, the Network panel shows one `wc_facebook_update_signals_state` request with the status `403`, and `getState()` still returns `held`. If that request returns `200` and the page becomes active, the rule does not hold the visitor during the release request: see [Adding a hold rule of your own](#adding-a-hold-rule-of-your-own). |
| A visitor who has allowed Advertisement cookies arrives through a link on another website and lands on a page that is not served from the cache | The page starts `held` and becomes `active` when it has loaded. The Network panel shows `wc_facebook_update_signals_state` and `facebook_release_signals` once each. |
| Only with `meta_for_woocommerce_cookieyes_ask_server_on_cached_pages` turned on: a visitor who has allowed Advertisement cookies opens a cached page | The page starts `held` and becomes `active` when it has loaded. The Network panel shows `wc_facebook_update_signals_state` and `facebook_release_signals` once each. |
| A logged-in customer. Log in to the store as a customer, open a product page that the cache has stored for logged-out visitors, and allow Advertisement cookies. | The page is not served from the cache. The Network panel shows the two release requests with the status `200`, and `getState()` returns `active`. |

A cached page should never begin active before Advertisement permission. If a result differs, check the cache configuration from step 1 first.

## Troubleshooting

| Problem | What to check |
| :--- | :--- |
| The must-use plugin does not appear in WordPress | Confirm that the PHP file is directly inside `wp-content/mu-plugins`, not in a nested folder. |
| `window.fbwcsignal` is undefined | Confirm that Meta for WooCommerce is connected and `wc-facebook-signals` is enqueued. Check for earlier JavaScript errors. |
| `window.getCkyConsent` is undefined | Confirm that the current CookieYes banner script is loaded. Legacy or standalone CookieYes setups may expose a different interface. |
| Signals remain held after permission | Check that `cookieyes-consent` contains both `action:yes` and `advertisement:yes`. |
| Signals are active before a choice | Confirm that the must-use plugin is loading and clear all cached pages. If the page came from a full-page cache, check the cache configuration as described in [Sites that use a full-page cache](#sites-that-use-a-full-page-cache). |
| Granting permission does not release events | Check the two WordPress AJAX requests and the browser Console for a release error. |
| Withdrawing permission does not reload | Confirm that CookieYes dispatches `cookieyes_consent_update` after the preference is saved. |
| The page repeatedly reloads | The bridge reloads only after the browser has stored the held state. Confirm that the must-use plugin contains the current `reloadPage()` function, then check whether CookieYes saves the updated choice. |
| An AJAX request returns `403` | Clear cached pages and check for an expired nonce or a missing signal-state cookie. Keep cached pages for no longer than 10 hours. Check that logged-in visitors do not receive pages that were cached for logged-out visitors. If the response says that signals are held for this visitor, the backend has refused the release: check the visitor's `cookieyes-consent` cookie and any other code attached to the `facebook_signals_held` filter. |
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
* A page served from a full-page cache does not run the backend code. The script from [Choosing the starting state in the browser](#choosing-the-starting-state-in-the-browser) chooses the starting state there, and it depends on the cache configuration described in [Sites that use a full-page cache](#sites-that-use-a-full-page-cache). If a caching or performance tool delays, moves or removes that script, a visitor without a state cookie starts active on such a page until CookieYes has loaded.
* Meta for WooCommerce reads the starting state from the `wc_facebook_signals_state` cookie alone. In a browser that refuses all cookies the state cannot be stored. A page can then start active, and it is held when CookieYes has loaded.
* After you move the store to another path, or change the cookie domain of WordPress, a returning visitor can keep the state cookie of the former place for up to a year. Pages can start in the wrong state for that visitor.
* On a cached page, a visitor who has allowed Advertisement cookies starts active without a request to WordPress. A separate hold rule that depends on the visitor takes effect there only from the next request that reaches WordPress, unless `meta_for_woocommerce_cookieyes_ask_server_on_cached_pages` is turned on as described in [Sites that use a full-page cache](#sites-that-use-a-full-page-cache).
* On a visit that starts on another website, the first page that WordPress generates starts held and is released when it has loaded, with two background requests to WordPress. If the visitor leaves the page before that, the events of that page view are not sent.
* A permission that the visitor gives in one tab applies to pages that are already open in other tabs from their next page load. Until then the Meta Pixel on those pages stays held, and their browser events are not sent. This limit applies to browser events only. A new request from such a page to the store, for example adding a product to the cart, carries the current choice, so Meta for WooCommerce can send the server event for it.
* A withdrawal holds the open pages of other tabs at once only on the same host. If the CookieYes choice is shared between several hosts through a parent domain, a page that is open on another host is held when the visitor returns to it or loads its next page.
* If the visitor withdraws the permission and gives it again within a moment while the store is open in two tabs, the answers of the backend can arrive out of order. The stored state can then be wrong until the next page load.
* A renamed CookieYes category, legacy CookieYes setup or future API change may require adapting the integration.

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

Hold/Release Signals does not make a site automatically compliant with privacy laws. It provides a technical way to connect CookieYes's Advertisement choice to Meta for WooCommerce signal delivery.

The website owner remains responsible for determining:

* Whether and when permission is required.
* How the cookie banner is presented.
* Which CookieYes category should control Meta Signals.
* How regional privacy requirements are handled.
* How third-party scripts and custom integrations respond to the visitor's choice.

Third-party tools may interfere with or bypass this setup, so the complete site should be tested before the integration is used in production.
