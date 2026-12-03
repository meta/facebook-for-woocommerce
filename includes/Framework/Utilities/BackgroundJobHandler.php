<?php
/**
 * Copyright (c) Facebook, Inc. and its affiliates. All Rights Reserved
 *
 * This source code is licensed under the license found in the
 * LICENSE file in the root directory of this source tree.
 */

/**
 * Meta for WooCommerce.
 */

namespace WooCommerce\Facebook\Framework\Utilities;

use WooCommerce\Facebook\Framework\Plugin\Compatibility;
use WooCommerce\Facebook\Framework\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * SkyVerge WordPress Background Job Handler class
 *
 * Based on the wonderful WP_Background_Process class by deliciousbrains:
 * https://github.com/A5hleyRich/wp-background-processing
 *
 * Subclasses SV_WP_Async_Request. Instead of the concept of `batches` used in
 * the Delicious Brains' version, however, this takes a more object-oriented approach
 * of background `jobs`, allowing greater control over manipulating job data and
 * processing.
 *
 * A batch implicitly expected an array of items to process, whereas a job does
 * not expect any particular data structure (although it does default to
 * looping over job data) and allows subclasses to provide their own
 * processing logic.
 *
 * # Sample usage:
 *
 * $background_job_handler = new SV_WP_Background_Job_Handler();
 * $job = $background_job_handler->create_job( $attrs );
 * $background_job_handler->dispatch();
 *
 * @since 4.4.0
 */
abstract class BackgroundJobHandler extends AsyncRequest {


	/** @var string async request prefix */
	protected $prefix = 'sv_wp';

	/** @var string async request action */
	protected $action = 'background_job';

	/** @var string data key */
	protected $data_key = 'data';

	/** @var int start time of current process */
	protected $start_time = 0;

	/** @var string cron hook identifier */
	protected $cron_hook_identifier;

	/** @var string cron interval identifier */
	protected $cron_interval_identifier;

	/** @var string debug message, used by the system status tool */
	protected $debug_message;

	/** @var string option name of the row caching whether the queue is empty, see is_queue_empty() */
	protected $queue_empty_cache_key;

	/** @var string transient key for caching sync in progress status */
	protected $sync_in_progress_cache_key;

	/** @var string value of the process lock row this instance holds, empty when it holds none */
	protected $lock_value = '';

	/** @var bool whether another process took over the lock this instance held, see renew_lock() */
	protected $lock_lost = false;

	/** @var string prefix of the previous version's transient lock when this version writes it, see mirror_legacy_lock() */
	const LEGACY_LOCK_MIRROR_PREFIX = 'token-auth|';


	/**
	 * Initiate new background job handler
	 *
	 * @since 4.4.0
	 */
	public function __construct() {
		parent::__construct();
		$this->cron_hook_identifier       = $this->identifier . '_cron';
		$this->cron_interval_identifier   = $this->identifier . '_cron_interval';
		$this->queue_empty_cache_key      = $this->identifier . '_queue_empty';
		$this->sync_in_progress_cache_key = $this->identifier . '_sync_in_progress';
		$this->add_hooks();
	}


	/**
	 * Adds the necessary action and filter hooks.
	 *
	 * @since 4.8.0
	 */
	protected function add_hooks() {
		// cron healthcheck
		add_action( $this->cron_hook_identifier, [ $this, 'handle_cron_healthcheck' ] );
		/* phpcs:ignore WordPress.WP.CronInterval.ChangeDetected */
		add_filter( 'cron_schedules', [ $this, 'schedule_cron_healthcheck' ] );

		// debugging & testing
		add_action( "wp_ajax_nopriv_{$this->identifier}_test", [ $this, 'handle_connection_test_response' ] );
		add_filter( 'woocommerce_debug_tools', [ $this, 'add_debug_tool' ] );
		add_filter( 'gettext', [ $this, 'translate_success_message' ], 10, 3 );
	}


	/**
	 * Dispatch
	 *
	 * @since 4.4.0
	 * @return array|\WP_Error
	 */
	public function dispatch() {
		// schedule the cron healthcheck
		$this->schedule_event();

		// A running process picks up newly queued jobs by itself: handle() releases the lock before it checks the
		// queue for the last time and dispatches again, so a job queued while the lock is held is never stranded.
		// Dispatching anyway would only occupy another PHP worker that exits on the lock.
		if ( $this->is_process_running() ) {
			return new \WP_Error( 'process_running', 'The background process is already running.' );
		}

		// perform remote post
		return parent::dispatch();
	}


	/**
	 * Maybe processes job queue.
	 *
	 * Checks whether data exists within the job queue and that the background process is not already running.
	 *
	 * @since 4.4.0
	 *
	 * @throws \Exception Upon error.
	 */
	public function maybe_handle() {

		// The token is verified before anything else, so unauthenticated requests do no database work.
		if ( ! $this->verify_dispatch_token() ) {
			$this->maybe_handle_legacy_dispatch();

			wp_die( -1, 403 );
		}

		if ( $this->is_process_running() ) {
			// background process already running
			wp_die();
		}

		if ( $this->is_queue_empty() ) {
			// no data to process
			wp_die();
		}

		$this->handle();

		wp_die();
	}


	/**
	 * Handles a request dispatched by a version that authenticated requests with a nonce instead of a dispatch token.
	 *
	 * Such requests are only in flight right after the plugin is updated. A nonce stays valid for up to a day, so a
	 * valid one does not process the queue here: it only dispatches a token-authenticated request, as the cron
	 * healthcheck would, so the queue keeps moving without waiting for the healthcheck. Accepted only during the legacy grace
	 * period; this method can be removed in a later version.
	 *
	 * @since 3.7.10
	 */
	protected function maybe_handle_legacy_dispatch() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is verified below.
		if ( ! isset( $_REQUEST['nonce'] ) || ! $this->is_legacy_grace_period() ) {
			return;
		}

		/**
		 * WooCommerce filters nonces for logged-out users to use the customer session ID instead of 0 for the user ID,
		 * without checking the nonce action. Legacy requests were dispatched with a nonce created for user 0, so the
		 * filter is paused while the nonce is verified.
		 *
		 * @see \WC_Session_Handler::init() when the action is hooked
		 * @see \WC_Session_Handler::nonce_user_logged_out() WC < 5.3 callback
		 * @see \WC_Session_Handler::maybe_update_nonce_user_logged_out() WC >= 5.3 callback
		 */
		$session = function_exists( 'WC' ) ? WC()->session : null;

		if ( $session ) {
			if ( Compatibility::is_wc_version_gte( '5.3' ) ) {
				$callback  = [ $session, 'maybe_update_nonce_user_logged_out' ];
				$arguments = 2;
			} else {
				$callback  = [ $session, 'nonce_user_logged_out' ];
				$arguments = 1;
			}

			remove_filter( 'nonce_user_logged_out', $callback );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonces are compared as-is.
		$is_valid_nonce = wp_verify_nonce( wp_unslash( $_REQUEST['nonce'] ), $this->identifier );

		if ( $session ) {
			add_filter( 'nonce_user_logged_out', $callback, 10, $arguments );
		}

		if ( ! $is_valid_nonce ) {
			return;
		}

		if ( ! $this->is_queue_empty() ) {
			$this->dispatch();
		}

		wp_die();
	}


	/**
	 * Determines whether requests and locks from the version before dispatch tokens are still honored.
	 *
	 * The grace period starts the first time this version checks it, rather than in an upgrade routine, as those only
	 * run on admin page loads, which a store managed over the REST API may not see for days. An hour covers any
	 * request dispatched or process lock taken by the previous version.
	 *
	 * @since 3.7.10
	 * @return bool
	 */
	protected function is_legacy_grace_period() {
		$option = "{$this->identifier}_token_auth_since";
		$since  = get_option( $option );

		if ( false === $since ) {
			add_option( $option, time() );

			return true;
		}

		return time() < (int) $since + HOUR_IN_SECONDS;
	}


	/**
	 * Determines whether a process running the previous version holds its transient-based lock.
	 *
	 * The transient is ignored when this version wrote it, see mirror_legacy_lock().
	 *
	 * @since 3.7.10
	 * @return bool
	 */
	protected function is_legacy_lock_held() {
		if ( ! $this->is_legacy_grace_period() ) {
			return false;
		}

		$legacy_lock = get_transient( $this->get_legacy_lock_name() );

		return false !== $legacy_lock && 0 !== strpos( (string) $legacy_lock, self::LEGACY_LOCK_MIRROR_PREFIX );
	}


	/**
	 * Gets the name of the transient the previous version used as its process lock.
	 *
	 * @since 3.7.10
	 * @return string
	 */
	protected function get_legacy_lock_name() {
		return "{$this->identifier}_process_lock";
	}


	/**
	 * Writes the previous version's transient lock for the lock this process holds, during the legacy grace period.
	 *
	 * A process still running the previous version right after an update only checks that transient, so without it
	 * such a process would claim the job this one is processing. The value is prefixed so this version can tell it
	 * from a lock the previous version holds.
	 *
	 * @since 3.7.10
	 */
	protected function mirror_legacy_lock() {
		if ( '' === $this->lock_value || ! $this->is_legacy_grace_period() ) {
			return;
		}

		$parts = explode( '|', $this->lock_value );

		set_transient( $this->get_legacy_lock_name(), self::LEGACY_LOCK_MIRROR_PREFIX . $parts[0], max( 1, (int) $parts[1] - time() ) );
	}


	/**
	 * Deletes the previous version's transient lock if this process wrote it.
	 *
	 * @since 3.7.10
	 */
	protected function release_legacy_lock_mirror() {
		if ( '' === $this->lock_value ) {
			return;
		}

		$parts  = explode( '|', $this->lock_value );
		$mirror = self::LEGACY_LOCK_MIRROR_PREFIX . $parts[0];

		if ( get_transient( $this->get_legacy_lock_name() ) === $mirror ) {
			delete_transient( $this->get_legacy_lock_name() );
		}
	}


	/**
	 * Check whether job queue is empty or not
	 *
	 * The result is cached in an options row, to avoid counting jobs on every check. The row is deleted whenever a job
	 * is created or changes status, see invalidate_queue_cache(). A count can race with such a change: it may start
	 * before a job is queued and finish after the cache was invalidated for it, and caching that count would hide the
	 * job, and lead the cron healthcheck to unschedule itself, until the next change. So the row is claimed before
	 * counting and the count is only written over that claim: if the cache was invalidated meanwhile, the claim is
	 * gone and the count is not cached. The table is queried directly so these writes stay atomic with a persistent
	 * object cache.
	 *
	 * @since 4.4.0
	 * @return bool True if queue is empty, false otherwise
	 */
	protected function is_queue_empty() {
		// Skip expensive query on frontend - only needed in admin/ajax/cron/process contexts.
		// The method runs if ANY of these is true: is_admin(), wp_doing_ajax(), wp_doing_cron(), or is_process_request().
		// On pure frontend requests (none of those conditions), we return true to skip the expensive query.
		if ( ! is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() && ! $this->is_process_request() ) {
			return true; // Assume empty on frontend to avoid query
		}

		$cached = $this->get_queue_state();

		if ( null !== $cached && preg_match( '/^(empty|not_empty)\|(\d+)\z/', $cached, $matches ) && (int) $matches[2] > time() ) {
			return 'empty' === $matches[1];
		}

		// Claim the row, replacing an expired result or the claim of a process that died while counting.
		$claim   = 'counting|' . wp_generate_password( 12, false );
		$claimed = $this->replace_queue_state( $cached, $claim );

		global $wpdb;

		$key = $this->identifier . '_job_%';

		// only queued or processing jobs count
		$queued     = '%"status":"queued"%';
		$processing = '%"status":"processing"%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counts queued/processing background jobs stored as options; reflects live queue state, caching not applicable.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				FROM {$wpdb->options}
				WHERE option_name LIKE %s
				AND ( option_value LIKE %s OR option_value LIKE %s )",
				$key,
				$queued,
				$processing
			)
		);

		$is_empty = intval( $count ) === 0;

		// Cache the result for 1 hour as a safety net, unless the cache was invalidated while counting.
		if ( $claimed ) {
			$this->replace_queue_state( $claim, ( $is_empty ? 'empty' : 'not_empty' ) . '|' . ( time() + HOUR_IN_SECONDS ) );
		}

		return $is_empty;
	}


	/**
	 * Gets the value of the row caching whether the queue is empty, read from the database.
	 *
	 * @since 3.7.10
	 * @return string|null The cached value, or null when nothing is cached
	 */
	protected function get_queue_state() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the live queue cache row; must bypass the object cache.
		return $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				$this->queue_empty_cache_key
			)
		);
	}


	/**
	 * Sets the value of the row caching whether the queue is empty, only if it still holds the expected value.
	 *
	 * @since 3.7.10
	 * @param string|null $expected the value the row must hold, or null if the row must not exist
	 * @param string      $value    the new value
	 * @return bool Whether the value was written
	 */
	protected function replace_queue_state( $expected, $value ) {
		global $wpdb;

		if ( null === $expected ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic creation of the queue cache row; must bypass the object cache.
			return 1 === $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
					$this->queue_empty_cache_key,
					$value
				)
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-swap of the queue cache row; must bypass the object cache.
		return 1 === $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$value,
				$this->queue_empty_cache_key,
				$expected
			)
		);
	}


	/**
	 * Deletes the row caching whether the queue is empty, so the next check counts the jobs.
	 *
	 * @since 3.7.10
	 */
	protected function forget_queue_state() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deletes the queue cache row; must bypass the object cache.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s",
				$this->queue_empty_cache_key
			)
		);
	}

	/**
	 * Invalidate the queue empty cache.
	 *
	 * Should be called when job status changes (create, update, complete, fail, delete), after the change is written.
	 *
	 * @since 3.5.0
	 */
	protected function invalidate_queue_cache() {
		$this->forget_queue_state();
		delete_transient( $this->sync_in_progress_cache_key );
		// Also clear the is_sync_in_progress cache used by Sync class
		delete_transient( 'wc_facebook_sync_in_progress' );
	}


	/**
	 * Check whether the current request is a background process request.
	 *
	 * Checks if the request action matches this handler's identifier,
	 * indicating it's an actual background processing request.
	 *
	 * @since 3.5.0
	 * @return bool True if this is a background process request, false otherwise
	 */
	protected function is_process_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified in maybe_handle()
		return isset( $_REQUEST['action'] ) && $_REQUEST['action'] === $this->identifier;
	}


	/**
	 * Check whether background process is running or not
	 *
	 * Reports whether another process holds an unexpired lock. Only lock_process() decides who runs, atomically,
	 * so this is merely a cheap early exit for callers that would otherwise do wasted work.
	 *
	 * @since 4.4.0
	 * @return bool True if processing is running, false otherwise
	 */
	protected function is_process_running() {
		if ( $this->is_legacy_lock_held() ) {
			return true;
		}

		$lock_value = $this->get_lock_value();

		return null !== $lock_value && ! $this->is_lock_expired( $lock_value );
	}


	/**
	 * Lock process
	 *
	 * Lock the process so that multiple instances can't run simultaneously. The lock is a row in the options table
	 * holding a random token and an expiry time. It is created with INSERT IGNORE, which succeeds for exactly one
	 * process, and released only by the process whose token it holds. A lock left behind by a process that died is
	 * taken over once it has expired. The table is queried directly rather than through the options or transients
	 * API, so a persistent object cache can't serve a stale lock or make the check-then-set non-atomic.
	 *
	 * Override if applicable, but the duration should be greater than that defined in the time_exceeded() method.
	 *
	 * @since 4.4.0
	 * @return bool True if the lock was acquired, false if another process holds it
	 */
	protected function lock_process() {
		global $wpdb;

		// a process running the previous version may still be working through the queue right after an update
		if ( $this->is_legacy_lock_held() ) {
			return false;
		}

		$lock_name  = $this->get_lock_name();
		$lock_value = wp_generate_password( 32, false ) . '|' . ( time() + $this->get_lock_duration() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock acquisition; must bypass the object cache.
		$acquired = 1 === $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$lock_name,
				$lock_value
			)
		);

		if ( ! $acquired ) {
			$current_value = $this->get_lock_value();

			if ( null === $current_value || ! $this->is_lock_expired( $current_value ) ) {
				return false;
			}

			// take over the expired lock, unless another process took it over first
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-swap of the lock; must bypass the object cache.
			$acquired = 1 === $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
					$lock_value,
					$lock_name,
					$current_value
				)
			);

			if ( ! $acquired ) {
				return false;
			}
		}

		$this->lock_value = $lock_value;
		$this->lock_lost  = false;
		// set start time of current process
		$this->start_time = time();

		$this->mirror_legacy_lock();

		// Sending a batch can outlast the lock: see renew_lock_before_http_request().
		add_filter( 'pre_http_request', [ $this, 'renew_lock_before_http_request' ], PHP_INT_MAX, 3 );

		return true;
	}


	/**
	 * Extends the lock this process holds, so that it doesn't expire within the given number of seconds.
	 *
	 * The lock only covers a process for as long as its duration, which a slow batch request can outlast, and another
	 * process would then take it over and send the same items again. The extension is a compare-and-swap on the value
	 * this process wrote, so it fails if another process took the lock over already, and this process then stops
	 * writing job state, see has_lost_lock().
	 *
	 * @since 3.7.10
	 * @param int|null $duration seconds the lock must remain valid for, defaults to the lock duration
	 * @return bool Whether this process still holds the lock
	 */
	protected function renew_lock( $duration = null ) {
		global $wpdb;

		if ( '' === $this->lock_value ) {
			return false;
		}

		list( $token, $expires ) = explode( '|', $this->lock_value );

		$expires    = max( (int) $expires, time() + ( null === $duration ? $this->get_lock_duration() : (int) $duration ) );
		$lock_value = $token . '|' . $expires;

		// Nothing to extend, and the lock can't have been taken over, as it hasn't expired.
		if ( $lock_value === $this->lock_value ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-swap of the lock; must bypass the object cache.
		$renewed = 1 === $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$lock_value,
				$this->get_lock_name(),
				$this->lock_value
			)
		);

		if ( ! $renewed ) {
			remove_filter( 'pre_http_request', [ $this, 'renew_lock_before_http_request' ], PHP_INT_MAX );

			$this->lock_value = '';
			$this->lock_lost  = true;

			return false;
		}

		$this->lock_value = $lock_value;

		$this->mirror_legacy_lock();

		return true;
	}


	/**
	 * Extends the lock before each HTTP request made while this process holds it, to cover the request's timeout.
	 *
	 * Items are prepared within the lock, then sent to Meta in a request that may wait up to its timeout, and be
	 * retried, so the lock is extended before every attempt rather than once for the whole job. If another process took
	 * the lock over meanwhile, it is processing the same job, so the request is not sent.
	 *
	 * @internal
	 *
	 * @since 3.7.10
	 *
	 * @param false|array|\WP_Error $preempt whether to preempt the request's return value
	 * @param array                 $args    HTTP request arguments
	 * @param string                $url     request URL
	 * @return false|array|\WP_Error
	 */
	public function renew_lock_before_http_request( $preempt, $args, $url ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Filter signature.
		$timeout = isset( $args['timeout'] ) ? (int) ceil( (float) $args['timeout'] ) : 5;

		if ( ! $this->renew_lock( $this->get_lock_duration() + $timeout ) ) {
			return new \WP_Error( 'background_process_lock_lost', 'Another background process took over the job.' );
		}

		return $preempt;
	}


	/**
	 * Determines whether another process took over the lock this process held while it was processing a job.
	 *
	 * That process works through the same job, from the progress saved last, so this one must not save job state.
	 *
	 * @since 3.7.10
	 * @return bool
	 */
	protected function has_lost_lock() {
		return $this->lock_lost;
	}


	/**
	 * Unlock process
	 *
	 * Unlock the process so that other instances can spawn. Only releases the lock this instance holds, so a process
	 * that outlived its lock can't release the lock of the process that took it over.
	 *
	 * @since 4.4.0
	 * @return BackgroundJobHandler
	 */
	protected function unlock_process() {
		global $wpdb;

		if ( '' === $this->lock_value ) {
			return $this;
		}

		remove_filter( 'pre_http_request', [ $this, 'renew_lock_before_http_request' ], PHP_INT_MAX );

		$this->release_legacy_lock_mirror();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases the lock only if this process still holds it; must bypass the object cache.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$this->get_lock_name(),
				$this->lock_value
			)
		);

		$this->lock_value = '';

		return $this;
	}


	/**
	 * Gets the option name of the process lock row.
	 *
	 * @since 3.7.10
	 * @return string
	 */
	protected function get_lock_name() {
		return "{$this->identifier}_process_lock";
	}


	/**
	 * Gets how long, in seconds, a process lock is valid for.
	 *
	 * @since 3.7.10
	 * @return int
	 */
	protected function get_lock_duration() {
		// set lock duration to 1 minute by default
		$lock_duration = ( property_exists( $this, 'queue_lock_time' ) ) ? $this->queue_lock_time : 60;

		/**
		 * Filter the queue lock time
		 *
		 * @since 4.4.0
		 * @param int $lock_duration Lock duration in seconds
		 */
		return (int) apply_filters( "{$this->identifier}_queue_lock_time", $lock_duration );
	}


	/**
	 * Gets the value of the process lock row, read from the database.
	 *
	 * @since 3.7.10
	 * @return string|null The lock value, or null when no process holds the lock
	 */
	protected function get_lock_value() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the live lock state; must bypass the object cache.
		return $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				$this->get_lock_name()
			)
		);
	}


	/**
	 * Determines whether a process lock value has expired.
	 *
	 * @since 3.7.10
	 * @param string $lock_value the lock value, formatted as "{token}|{expiry timestamp}"
	 * @return bool
	 */
	protected function is_lock_expired( $lock_value ) {
		$parts = explode( '|', (string) $lock_value );

		return ! isset( $parts[1] ) || (int) $parts[1] <= time();
	}


	/**
	 * Check if memory limit is exceeded
	 *
	 * Ensures the background job handler process never exceeds 90%
	 * of the maximum WordPress memory.
	 *
	 * @since 4.4.0
	 *
	 * @return bool True if exceeded memory limit, false otherwise
	 */
	protected function memory_exceeded() {
		$memory_limit   = $this->get_memory_limit() * 0.9; // 90% of max memory
		$current_memory = memory_get_usage( true );
		$return         = false;

		if ( $current_memory >= $memory_limit ) {
			$return = true;
		}

		/**
		 * Filter whether memory limit has been exceeded or not
		 *
		 * @since 4.4.0
		 *
		 * @param bool $exceeded
		 */
		return apply_filters( "{$this->identifier}_memory_exceeded", $return );
	}


	/**
	 * Get memory limit
	 *
	 * @since 4.4.0
	 *
	 * @return int memory limit in bytes
	 */
	protected function get_memory_limit() {
		if ( function_exists( 'ini_get' ) ) {
			$memory_limit = ini_get( 'memory_limit' );
		} else {
			// sensible default
			$memory_limit = '128M';
		}

		if ( ! $memory_limit || -1 === (int) $memory_limit ) {
			// unlimited, set to 32GB
			$memory_limit = '32G';
		}

		return Compatibility::convert_hr_to_bytes( $memory_limit );
	}


	/**
	 * Check whether request time limit has been exceeded or not
	 *
	 * Ensures the background job handler never exceeds a sensible time limit.
	 * A timeout limit of 30s is common on shared hosting.
	 *
	 * @since 4.4.0
	 *
	 * @return bool True, if time limit exceeded, false otherwise
	 */
	protected function time_exceeded() {
		/**
		 * Filter default time limit for background job execution, defaults to
		 * 20 seconds
		 *
		 * @since 4.4.0
		 *
		 * @param int $time Time in seconds
		 */
		$finish = $this->start_time + apply_filters( "{$this->identifier}_default_time_limit", 20 );
		$return = false;

		if ( time() >= $finish ) {
			$return = true;
		}

		/**
		 * Filter whether maximum execution time has exceeded or not
		 *
		 * @since 4.4.0
		 * @param bool $exceeded true if execution time exceeded, false otherwise
		 */
		return apply_filters( "{$this->identifier}_time_exceeded", $return );
	}


	/**
	 * Create a background job
	 *
	 * Delicious Brains' versions alternative would be using ->data()->save().
	 * Allows passing in any kind of job attributes, which will be available at item data processing time.
	 * This allows sharing common options between items without the need to repeat
	 * the same information for every single item in queue.
	 *
	 * Instead of returning self, returns the job instance, which gives greater
	 * control over the job.
	 *
	 * @since 4.4.0
	 *
	 * @param array|mixed $attrs Job attributes.
	 * @return \stdClass|object|null
	 */
	public function create_job( $attrs ) {
		global $wpdb;

		if ( empty( $attrs ) ) {
			return null;
		}

		// generate a unique ID for the job
		$job_id = md5( microtime() . wp_rand() );

		/**
		 * Filter new background job attributes
		 *
		 * @since 4.4.0
		 *
		 * @param array $attrs Job attributes
		 * @param string $id Job ID
		 */
		$attrs = apply_filters( "{$this->identifier}_new_job_attrs", $attrs, $job_id );

		// ensure a few must-have attributes
		$attrs = wp_parse_args(
			[
				'id'         => $job_id,
				'created_at' => current_time( 'mysql' ),
				'created_by' => get_current_user_id(),
				'status'     => 'queued',
			],
			$attrs
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Persists a new background job to the options table; write operation, caching not applicable.
		$wpdb->insert(
			$wpdb->options,
			[
				'option_name'  => "{$this->identifier}_job_{$job_id}",
				'option_value' => wp_json_encode( $attrs ),
				'autoload'     => 'no',
			]
		);

		// Invalidate cache since a new job was created
		$this->invalidate_queue_cache();

		$job = new \stdClass();

		foreach ( $attrs as $key => $value ) {
			$job->{$key} = $value;
		}

		/**
		 * Runs when a job is created.
		 *
		 * @since 4.4.0
		 *
		 * @param \stdClass|object $job the created job
		 */
		do_action( "{$this->identifier}_job_created", $job );

		return $job;
	}


	/**
	 * Get a job (by default the first in the queue)
	 *
	 * @since 4.4.0
	 *
	 * @param string $id Optional. Job ID. Will return first job in queue if not
	 *                   provided. Will not return completed or failed jobs from queue.
	 * @return \stdClass|object|null The found job object or null
	 */
	public function get_job( $id = null ) {
		global $wpdb;

		if ( ! $id ) {

			$key        = $this->identifier . '_job_%';
			$queued     = '%"status":"queued"%';
			$processing = '%"status":"processing"%';

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the next queued/processing background job from the options table; reflects live queue state, caching not applicable.
			$results = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT option_value
					FROM {$wpdb->options}
					WHERE option_name LIKE %s
					AND ( option_value LIKE %s OR option_value LIKE %s )
					ORDER BY option_id ASC
					LIMIT 1",
					$key,
					$queued,
					$processing
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads a single background job by id from the options table; reflects live queue state, caching not applicable.
			$results = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT option_value
					FROM {$wpdb->options}
					WHERE option_name = %s",
					"{$this->identifier}_job_{$id}"
				)
			);
		}

		if ( ! empty( $results ) ) {
			$job = new \stdClass();
			foreach ( json_decode( $results, true ) as $key => $value ) {
				$job->{$key} = $value;
			}
		} else {
			return null;
		}

		/**
		 * Filters the job as returned from the database.
		 *
		 * @since 4.4.0
		 *
		 * @param \stdClass|object $job
		 */
		return apply_filters( "{$this->identifier}_returned_job", $job );
	}


	/**
	 * Gets jobs.
	 *
	 * Uses transient caching for common queries (like checking for processing jobs)
	 * to avoid expensive database queries on every request.
	 *
	 * @since 4.4.2
	 *
	 * @param array $args {
	 *     Optional. An array of arguments
	 *
	 *     @type string|array $status Job status(es) to include
	 *     @type string $order ASC or DESC. Defaults to DESC
	 *     @type string $orderby Field to order by. Defaults to option_id
	 *     @type bool $use_cache Whether to use caching. Defaults to true.
	 * }
	 * @return \stdClass[]|object[]|null Found jobs or null if none found
	 */
	public function get_jobs( $args = [] ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			[
				'order'   => 'DESC',
				'orderby' => 'option_id',
			]
		);

		// Skip expensive query on frontend - only needed in admin/ajax/cron contexts.
		// The method runs if ANY of these is true: is_admin(), wp_doing_ajax(), or wp_doing_cron().
		// On pure frontend requests (none of those conditions), we return null to skip the expensive query.
		if ( ! is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() ) {
			return null; // Return no jobs on frontend to avoid query
		}

		$replacements = [ $this->identifier . '_job_%' ];
		$status_query = '';

		// prepare status query
		if ( ! empty( $args['status'] ) ) {
			$statuses     = (array) $args['status'];
			$placeholders = [];
			foreach ( $statuses as $status ) {
				$placeholders[] = '%s';
				$replacements[] = '%"status":"' . sanitize_key( $status ) . '"%';
			}
			$status_query = 'AND ( option_value LIKE ' . implode( ' OR option_value LIKE ', $placeholders ) . ' )';
		}

		// prepare sorting vars
		$order   = sanitize_key( $args['order'] );
		$orderby = sanitize_key( $args['orderby'] );

		// put it all together now
		$query = $wpdb->prepare(
			/* phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared */
			"SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s {$status_query} ORDER BY {$orderby} {$order}",
			$replacements
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query is built via $wpdb->prepare(); the interpolated ORDER BY identifiers are sanitized with sanitize_key(); reflects live queue state, caching not applicable.
		$results = $wpdb->get_col( $query );

		if ( empty( $results ) ) {
			return null;
		}

		$jobs = [];
		foreach ( $results as $result ) {
			$job = new \stdClass();
			foreach ( json_decode( $result, true ) as $key => $value ) {
				$job->{$key} = $value;
			}
			/** This filter is documented above */
			$job    = apply_filters( "{$this->identifier}_returned_job", $job );
			$jobs[] = $job;
		}

		return $jobs;
	}


	/**
	 * Handles jobs.
	 *
	 * Process jobs while remaining within server memory and time limit constraints.
	 *
	 * @since 4.4.0
	 *
	 * @throws \Exception Upon error.
	 */
	protected function handle() {
		// Called after maybe_handle() verified the request's token, so unauthenticated requests can't hold the lock.
		$this->process_queue();

		wp_die();
	}


	/**
	 * Processes jobs while this process holds the lock and remains within server memory and time limits.
	 *
	 * @since 3.7.10
	 *
	 * @throws \Exception Upon error.
	 */
	protected function process_queue() {
		if ( ! $this->lock_process() ) {
			// another process is handling the queue
			return;
		}

		do {
			// Get next job in the queue
			$job = $this->get_job();
			if ( ! $job ) {
				break;
			}
			// handle PHP errors from here on out
			register_shutdown_function( [ $this, 'handle_shutdown' ], $job );
			// Start processing
			$this->process_job( $job );
			// Renewing the lock covers preparing the next job's items, and stops if another process took the lock over.
		} while ( ! $this->time_exceeded() && ! $this->memory_exceeded() && ! $this->is_queue_empty() && $this->renew_lock() );

		// Unlock before the final queue check: dispatch() skips the loopback request while the lock is held, so a job
		// queued until now relies on this check, and one queued after the unlock dispatches by itself.
		$this->unlock_process();

		// Count the jobs again rather than rely on a result cached while running.
		$this->forget_queue_state();

		// Start next job or complete process
		if ( ! $this->is_queue_empty() ) {
			$this->dispatch();
		} else {
			$this->complete();
		}
	}


	/**
	 * Process a job
	 *
	 * Default implementation is to loop over job data and passing each item to
	 * the item processor. Subclasses are, however, welcome to override this method
	 * to create totally different job processing implementations - see
	 * WC_CSV_Import_Suite_Background_Import in CSV Import for an example.
	 *
	 * If using the default implementation, the job must have a $data_key property set.
	 * Subclasses can override the data key, but the contents must be an array which
	 * the job processor can loop over. By default, the data key is `data`.
	 *
	 * If no data is set, the job will completed right away.
	 *
	 * @since 4.4.0
	 *
	 * @param \stdClass|object $job
	 * @param int              $items_per_batch number of items to process in a single request. Defaults to unlimited.
	 * @throws \Exception When job data is incorrect.
	 * @return \stdClass $job
	 */
	public function process_job( $job, $items_per_batch = null ) {
		if ( ! $this->start_time ) {
			$this->start_time = time();
		}

		// Indicate that the job has started processing
		if ( 'processing' !== $job->status ) {

			$job->status                = 'processing';
			$job->started_processing_at = current_time( 'mysql' );

			// Invalidate cache when status changes to processing
			$job = $this->update_job( $job, true );
		}

		$data_key = $this->data_key;

		if ( ! isset( $job->{$data_key} ) ) {
			/* translators: Placeholders: %s - user-friendly error message */
			throw new \Exception( esc_html( sprintf( __( 'Job data key "%s" not set', 'facebook-for-woocommerce' ), $data_key ) ) );
		}

		if ( ! is_array( $job->{$data_key} ) ) {
			/* translators: Placeholders: %s - user-friendly error message */
			throw new \Exception( esc_html( sprintf( __( 'Job data key "%s" is not an array', 'facebook-for-woocommerce' ), $data_key ) ) );
		}

		$data = $job->{$data_key};

		$job->total = count( $data );

		// progress indicates how many items have been processed, it
		// does NOT indicate the processed item key in any way
		if ( ! isset( $job->progress ) ) {
			$job->progress = 0;
		}

		// skip already processed items
		if ( $job->progress && ! empty( $data ) ) {
			$data = array_slice( $data, $job->progress, null, true );
		}

		// loop over unprocessed items and process them
		if ( ! empty( $data ) ) {

			$processed       = 0;
			$items_per_batch = (int) $items_per_batch;

			foreach ( $data as $item ) {

				// process the item
				$this->process_item( $item, $job );

				++$processed;
				++$job->progress;

				// update job progress
				$job = $this->update_job( $job );

				// job limits reached
				if ( ( $items_per_batch && $processed >= $items_per_batch ) || $this->time_exceeded() || $this->memory_exceeded() ) {
					break;
				}
			}
		}

		// complete current job
		if ( $job->progress >= count( $job->{$data_key} ) ) {
			$job = $this->complete_job( $job );
		}

		return $job;
	}


	/**
	 * Update job attrs
	 *
	 * @since 4.4.0
	 *
	 * @param \stdClass|object|string $job Job instance or ID
	 * @param bool                    $invalidate_cache Whether to invalidate the queue cache. Defaults to false
	 *                                                   to avoid cache thrashing during progress updates.
	 * @return \stdClass|object|false on failure
	 */
	public function update_job( $job, $invalidate_cache = false ) {
		if ( is_string( $job ) ) {
			$job = $this->get_job( $job );
		}
		if ( ! $job || $this->has_lost_lock() ) {
			return false;
		}
		$job->updated_at = current_time( 'mysql' );
		$this->update_job_option( $job );

		// Only invalidate cache when explicitly requested (e.g., status changes)
		// to avoid cache thrashing during frequent progress updates
		if ( $invalidate_cache ) {
			$this->invalidate_queue_cache();
		}

		/**
		 * Runs when a job is updated.
		 *
		 * @since 4.4.0
		 *
		 * @param \stdClass|object $job the updated job
		 */
		do_action( "{$this->identifier}_job_updated", $job );
		return $job;
	}


	/**
	 * Handles job completion.
	 *
	 * @since 4.4.0
	 *
	 * @param \stdClass|object|string $job Job instance or ID
	 * @return \stdClass|object|false on failure
	 */
	public function complete_job( $job ) {
		if ( is_string( $job ) ) {
			$job = $this->get_job( $job );
		}
		if ( ! $job || $this->has_lost_lock() ) {
			return false;
		}
		$job->status       = 'completed';
		$job->completed_at = current_time( 'mysql' );
		$this->update_job_option( $job );

		// Invalidate cache since job status changed
		$this->invalidate_queue_cache();

		/**
		 * Runs when a job is completed.
		 *
		 * @since 4.4.0
		 *
		 * @param \stdClass|object $job the completed job
		 */
		do_action( "{$this->identifier}_job_complete", $job );
		return $job;
	}


	/**
	 * Handle job failure
	 *
	 * Default implementation does not call this method directly, but it's
	 * provided as a convenience method for subclasses that may call this to
	 * indicate that a particular job has failed for some reason.
	 *
	 * @since 4.4.0
	 *
	 * @param \stdClass|object|string $job Job instance or ID
	 * @param string                  $reason Optional. Reason for failure.
	 * @return \stdClass|false on failure
	 */
	public function fail_job( $job, $reason = '' ) {
		if ( is_string( $job ) ) {
			$job = $this->get_job( $job );
		}
		if ( ! $job || $this->has_lost_lock() ) {
			return false;
		}
		$job->status    = 'failed';
		$job->failed_at = current_time( 'mysql' );
		if ( $reason ) {
			$job->failure_reason = $reason;
		}
		$this->update_job_option( $job );

		// Invalidate cache since job status changed
		$this->invalidate_queue_cache();

		/**
		 * Runs when a job is failed.
		 *
		 * @since 4.4.0
		 *
		 * @param \stdClass|object $job the failed job
		 */
		do_action( "{$this->identifier}_job_failed", $job );
		return $job;
	}


	/**
	 * Delete a job
	 *
	 * @since 4.4.2
	 *
	 * @param \stdClass|object|string $job Job instance or ID
	 * @return false on failure
	 */
	public function delete_job( $job ) {
		global $wpdb;
		if ( is_string( $job ) ) {
			$job = $this->get_job( $job );
		}
		if ( ! $job ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deletes a completed background job from the options table; write operation, caching not applicable.
		$wpdb->delete( $wpdb->options, [ 'option_name' => "{$this->identifier}_job_{$job->id}" ] );

		// Invalidate cache since a job was deleted
		$this->invalidate_queue_cache();

		/**
		* Runs after a job is deleted.
		*
		* @since 4.4.2
		*
		* @param \stdClass|object $job the job that was deleted from database
		*/
		do_action( "{$this->identifier}_job_deleted", $job );
	}


	/**
	 * Deletes jobs with the given status, at most $limit of them, oldest first.
	 *
	 * Does not run the job_deleted action, as it is meant for bulk cleanup.
	 *
	 * @since 3.7.10
	 *
	 * @param string $status job status
	 * @param int    $limit maximum number of jobs to delete
	 * @return int number of jobs deleted
	 */
	protected function delete_jobs_by_status( $status, $limit ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk-deletes background jobs stored as options; write operation, caching not applicable.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options}
				WHERE option_name LIKE %s
				AND option_value LIKE %s
				ORDER BY option_id ASC
				LIMIT %d",
				$wpdb->esc_like( "{$this->identifier}_job_" ) . '%',
				'%' . $wpdb->esc_like( '"status":"' . sanitize_key( $status ) . '"' ) . '%',
				$limit
			)
		);

		if ( $deleted ) {
			$this->invalidate_queue_cache();
		}

		return (int) $deleted;
	}


	/**
	 * Handle job queue completion
	 *
	 * Override if applicable, but ensure that the below actions are
	 * performed, or, call parent::complete().
	 *
	 * @since 4.4.0
	 */
	protected function complete() {
		$this->unschedule_healthcheck_if_queue_empty();
	}


	/**
	 * Unschedules the healthcheck and restores it if a job arrived during cancellation.
	 */
	private function unschedule_healthcheck_if_queue_empty() {
		$this->clear_scheduled_event();

		// A job queued since the queue was last checked may have scheduled the healthcheck just before it was cleared,
		// so it is restored if the queue holds a job now. A job queued after this check schedules it again by itself.
		if ( ! $this->is_queue_empty() ) {
			$this->schedule_event();
		}
	}


	/**
	 * Schedule cron healthcheck
	 *
	 * @since 4.4.0
	 * @param array $schedules
	 * @return array
	 */
	public function schedule_cron_healthcheck( $schedules ) {
		$interval = property_exists( $this, 'cron_interval' ) ? $this->cron_interval : 5;
		/**
		 * Filter cron health check interval
		 *
		 * @since 4.4.0
		 * @param int $interval Interval in minutes
		 */
		$interval = apply_filters( "{$this->identifier}_cron_interval", $interval );
		// adds every 5 minutes to the existing schedules.
		$schedules[ $this->identifier . '_cron_interval' ] = [
			'interval' => MINUTE_IN_SECONDS * $interval,
			/* translators: %d - interval in minutes. */
			'display'  => sprintf( __( 'Every %d Minutes', 'facebook-for-woocommerce' ), $interval ),
		];
		return $schedules;
	}


	/**
	 * Handle cron healthcheck
	 *
	 * Processes the queue if it holds jobs and no process is already working through it.
	 *
	 * The queue is processed in the cron request itself rather than in a loopback request to admin-ajax.php. Loopback
	 * requests are sent without cookies, and some stores block logged-out requests to admin-ajax.php, with a security
	 * plugin, a firewall rule or HTTP authentication. There, no loopback request ever runs, and this healthcheck is what
	 * keeps the queue moving.
	 *
	 * @since 4.4.0
	 */
	public function handle_cron_healthcheck() {
		if ( $this->is_process_running() ) {
			// background process already running
			return;
		}
		if ( $this->is_queue_empty() ) {
			$this->unschedule_healthcheck_if_queue_empty();
			return;
		}
		$this->process_queue();
	}


	/**
	 * Schedule cron health check event
	 *
	 * @since 4.4.0
	 */
	protected function schedule_event() {
		if ( ! wp_next_scheduled( $this->cron_hook_identifier ) ) {
			// schedule the health check to fire after 30 seconds from now, as to not create a race condition
			// with job process lock on servers that fire & handle cron events instantly
			wp_schedule_event( time() + 30, $this->cron_interval_identifier, $this->cron_hook_identifier );
		}
	}


	/**
	 * Clear scheduled health check event
	 *
	 * @since 4.4.0
	 */
	protected function clear_scheduled_event() {
		$timestamp = wp_next_scheduled( $this->cron_hook_identifier );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, $this->cron_hook_identifier );
		}
	}


	/**
	 * Process an item from job data
	 *
	 * Implement this method to perform any actions required on each
	 * item in job data.
	 *
	 * @since 4.4.2
	 *
	 * @param mixed            $item Job data item to iterate over
	 * @param \stdClass|object $job Job instance
	 * @return mixed
	 */
	abstract protected function process_item( $item, $job );


	/**
	 * Handles PHP shutdown, say after a fatal error.
	 *
	 * @since 4.5.0
	 *
	 * @param \stdClass|object $job the job being processed
	 */
	public function handle_shutdown( $job ) {
		$error = error_get_last();
		// if shutting down because of a fatal error, fail the job
		if ( $error && E_ERROR === $error['type'] ) {
			$this->fail_job( $job, $error['message'] );
			$this->unlock_process();
		}
	}


	/**
	 * Update a job option in options database.
	 *
	 * @since 4.6.3
	 *
	 * @param \stdClass|object $job the job instance to update in database
	 * @return int|bool number of rows updated or false on failure, see wpdb::update()
	 */
	private function update_job_option( $job ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Updates a background job's stored state in the options table; write operation, caching not applicable.
		return $wpdb->update(
			$wpdb->options,
			[ 'option_value' => wp_json_encode( $job ) ],
			[ 'option_name' => "{$this->identifier}_job_{$job->id}" ]
		);
	}


	/** Debug & Testing Methods ***********************************************/


	/**
	 * Tests the background handler's connection.
	 *
	 * @since 4.8.0
	 *
	 * @return bool
	 */
	public function test_connection() {
		$test_url = add_query_arg( 'action', "{$this->identifier}_test", admin_url( 'admin-ajax.php' ) );
		$result   = wp_safe_remote_get( $test_url );
		$body     = ! is_wp_error( $result ) ? wp_remote_retrieve_body( $result ) : null;
		// some servers may add a UTF8-BOM at the beginning of the response body, so we check if our test
		// string is included in the body, as an equal check would produce a false negative test result
		return $body && Helper::str_exists( $body, '[TEST_LOOPBACK]' );
	}


	/**
	 * Handles the connection test request.
	 *
	 * @since 4.8.0
	 */
	public function handle_connection_test_response() {
		echo '[TEST_LOOPBACK]';
		exit;
	}


	/**
	 * Adds the WooCommerce debug tool.
	 *
	 * @since 4.8.0
	 *
	 * @param array $tools WooCommerce core tools
	 * @return array
	 */
	public function add_debug_tool( $tools ) {
		// this key is not unique to the plugin to avoid duplicate tools
		$tools['sv_wc_background_job_test'] = [
			'name'     => __( 'Background Processing Test', 'facebook-for-woocommerce' ),
			'button'   => __( 'Run Test', 'facebook-for-woocommerce' ),
			'desc'     => __( 'This tool will test whether your server is capable of processing background jobs.', 'facebook-for-woocommerce' ),
			'callback' => [ $this, 'run_debug_tool' ],
		];

		return $tools;
	}


	/**
	 * Runs the test connection debug tool.
	 *
	 * @since 4.8.0
	 *
	 * @return string
	 */
	public function run_debug_tool() {
		if ( $this->test_connection() ) {
			$this->debug_message = esc_html__( 'Success! You should be able to process background jobs.', 'facebook-for-woocommerce' );
			$result              = true;
		} else {
			$this->debug_message = esc_html__( 'Could not connect. Please ask your hosting company to ensure your server has loopback connections enabled.', 'facebook-for-woocommerce' );
			$result              = false;
		}

		return $result;
	}


	/**
	 * Translate the tool success message.
	 *
	 * This can be removed in favor of returning the message string in `run_debug_tool()`
	 *  when WC 3.1 is required, though that means the message will always be "success" styled.
	 *
	 * @since 4.8.0
	 *
	 * @param string $translated the text to output
	 * @param string $original the original text
	 * @param string $domain the textdomain
	 * @return string the updated text
	 */
	public function translate_success_message( $translated, $original, $domain ) {
		if ( 'woocommerce' === $domain && ( 'Tool ran.' === $original || 'There was an error calling %s' === $original ) ) {
			$translated = $this->debug_message;
		}
		return $translated;
	}


	/** Helper Methods ********************************************************/


	/**
	 * Gets the job handler identifier.
	 *
	 * @since 4.8.0
	 *
	 * @return string
	 */
	public function get_identifier() {
		return $this->identifier;
	}
}
