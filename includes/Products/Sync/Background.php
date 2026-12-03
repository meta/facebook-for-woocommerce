<?php
/**
 * Copyright (c) Facebook, Inc. and its affiliates. All Rights Reserved
 *
 * This source code is licensed under the license found in the
 * LICENSE file in the root directory of this source tree.
 */

declare( strict_types=1 );

namespace WooCommerce\Facebook\Products\Sync;

defined( 'ABSPATH' ) || exit;

use WooCommerce\Facebook\Framework\Api\Exception as ApiException;
use WooCommerce\Facebook\Framework\Plugin\Exception as PluginException;
use WooCommerce\Facebook\Framework\Utilities\BackgroundJobHandler;
use WooCommerce\Facebook\Products;
use WooCommerce\Facebook\Products\Sync;

/**
 * The background sync handler.
 */
class Background extends BackgroundJobHandler {

	/** @var int maximum number of completed jobs deleted each time the queue empties */
	const COMPLETED_JOBS_CLEANUP_BATCH_SIZE = 500;

	/** @var string async request prefix */
	protected $prefix = 'wc_facebook';

	/** @var string async request action */
	protected $action = 'background_product_sync';

	/** @var string data key */
	protected $data_key = 'requests';

	/**
	 * Processes a job.
	 *
	 * Product data is built as the catalog feed builds it in WP-Cron, whatever request the job runs in, so that the
	 * feed and the real-time sync send Meta the same prices: see add_catalog_context_filters().
	 *
	 * @since 2.0.0
	 *
	 * @param \stdClass|object $job
	 * @param int|null         $items_per_batch number of items to process in a single request (defaults to null for unlimited)
	 * @throws \Exception When job data is incorrect.
	 * @return \stdClass $job
	 */
	public function process_job( $job, $items_per_batch = null ) {
		$this->add_catalog_context_filters();

		try {
			return $this->process_job_in_catalog_context( $job, $items_per_batch );
		} finally {
			$this->remove_catalog_context_filters();
		}
	}

	/**
	 * Makes prices independent of the request the job runs in.
	 *
	 * The request is an admin-ajax loopback, where WooCommerce sets up a guest customer whose location may be
	 * geolocated from the server's own IP address, and where WooCommerce Multilingual may pick a client currency the
	 * same way. Neither exists in WP-Cron, where the catalog feed is generated, so prices are computed as there: tax
	 * for the location WooCommerce uses when there is no customer, and the store currency's price format.
	 *
	 * @since 3.7.10
	 */
	private function add_catalog_context_filters() {
		add_filter( 'woocommerce_get_tax_location', array( $this, 'filter_tax_location' ), 10, 3 );
		add_filter( 'wcml_client_currency', array( $this, 'filter_client_currency' ) );
	}

	/**
	 * Removes the filters added by add_catalog_context_filters().
	 *
	 * @since 3.7.10
	 */
	private function remove_catalog_context_filters() {
		remove_filter( 'woocommerce_get_tax_location', array( $this, 'filter_tax_location' ), 10 );
		remove_filter( 'wcml_client_currency', array( $this, 'filter_client_currency' ) );
	}

	/**
	 * Uses the tax location WooCommerce uses when there is no customer, instead of the request's guest customer's.
	 *
	 * @internal
	 *
	 * @since 3.7.10
	 *
	 * @param array                  $location  tax location: country, state, postcode and city
	 * @param string                 $tax_class tax class
	 * @param \WC_Customer|null|bool $customer  customer the location was computed for
	 * @return array
	 */
	public function filter_tax_location( $location, $tax_class, $customer ) {
		// Only the request's own customer is replaced; WC_Tax::get_tax_location() ignores a false customer, so the
		// call below computes the no-customer location and runs this filter again with a customer that is left alone.
		if ( ! $customer instanceof \WC_Customer || WC()->customer !== $customer ) {
			return $location;
		}

		return \WC_Tax::get_tax_location( $tax_class, false );
	}

	/**
	 * Uses the store currency as WooCommerce Multilingual's client currency, instead of one picked for the request.
	 *
	 * @internal
	 *
	 * @since 3.7.10
	 *
	 * @param string $currency client currency
	 * @return string
	 */
	public function filter_client_currency( $currency ) {
		return function_exists( 'wcml_get_woocommerce_currency_option' ) ? wcml_get_woocommerce_currency_option() : $currency;
	}

	/**
	 * Processes a job, with the catalog context filters added.
	 *
	 * @param \stdClass|object $job
	 * @param int|null         $items_per_batch number of items to process in a single request (defaults to null for unlimited)
	 * @throws \Exception When job data is incorrect.
	 * @return \stdClass $job
	 */
	private function process_job_in_catalog_context( $job, $items_per_batch = null ) {
		$profiling_logger = facebook_for_woocommerce()->get_profiling_logger();
		$profiling_logger->start( 'background_product_sync__process_job' );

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
			$this->process_items( $job, $data, (int) $items_per_batch );
		}

		// complete current job
		if ( $job->progress >= count( $job->{$data_key} ) ) {
			$job = $this->complete_job( $job );
		}

		$profiling_logger->stop( 'background_product_sync__process_job' );

		return $job;
	}


	/**
	 * Processes multiple items.
	 *
	 * @since 2.0.0
	 *
	 * @param \stdClass|object $job
	 * @param array            $data
	 * @param int|null         $items_per_batch number of items to process in a single request (defaults to null for unlimited)
	 */
	public function process_items( $job, $data, $items_per_batch = null ) {
		$processed = 0;
		$requests  = [];

		foreach ( $data as $item_id => $method ) {
			try {
				$request = $this->process_item( [ $item_id, $method ], $job );
				if ( $request ) {
					$requests[] = $request;
				}
			} catch ( PluginException $e ) {
				facebook_for_woocommerce()->log( "Background sync error: {$e->getMessage()}" );
			}

			++$processed;
			++$job->progress;
			// job limits reached
			if ( ( $items_per_batch && $processed >= $items_per_batch ) || $this->time_exceeded() || $this->memory_exceeded() ) {
				break;
			}
		}

		// send item updates to Facebook and update the job with the returned array of batch handles
		if ( ! empty( $requests ) ) {
			try {
				$handles      = $this->send_item_updates( $requests );
				$job->handles = ! isset( $job->handles ) || ! is_array( $job->handles ) ? $handles : array_merge( $job->handles, $handles );
			} catch ( ApiException $e ) {
				/* translators: Placeholders: %1$s - <string  job ID, %2$s - <strong> error message */
				$message = sprintf( __( 'There was an error trying sync products using the Catalog Batch API for job %1$s: %2$s', 'facebook-for-woocommerce' ), $job->id, $e->getMessage() );
				facebook_for_woocommerce()->log( $message );
			}
		}

		// Save progress once per batch, after the batch was sent: the items are only sent together at the end, so saving
		// after each item rewrote the whole job once per item and, on a crash before sending, marked unsent items as done.
		// Progress advances on an API error as before, so a batch Meta rejects is not retried forever.
		$this->update_job( $job );
	}

	/**
	 * Processes a single item.
	 *
	 * @param mixed            $item
	 * @param object|\stdClass $job
	 * @return array|null
	 * @throws PluginException In case of invalid sync request method.
	 */
	public function process_item( $item, $job ) {
		list( $item_id, $method ) = $item;
		if ( ! in_array( $method, [ Sync::ACTION_UPDATE, Sync::ACTION_DELETE ], true ) ) {
			throw new PluginException( esc_html( "Invalid sync request method: {$method}." ) );
		}

		if ( Sync::ACTION_UPDATE === $method ) {
			$request = $this->process_item_update( $item_id );
		} else {
			$request = $this->process_item_delete( $item_id );
		}
		return $request;
	}

	/**
	 * Processes an UPDATE sync request for the given product.
	 *
	 * @since 2.0.0
	 *
	 * @param string $prefixed_product_id prefixed product ID
	 * @return array|null
	 * @throws PluginException In case no product was found.
	 */
	private function process_item_update( $prefixed_product_id ) {
		$product_id = (int) str_replace( Sync::PRODUCT_INDEX_PREFIX, '', $prefixed_product_id );
		$product    = wc_get_product( $product_id );

		if ( ! $product instanceof \WC_Product ) {
			throw new PluginException( esc_html( "No product found with ID equal to {$product_id}." ) );
		}

		$request = null;
		if ( Products::product_should_be_synced( $product ) ) {

			if ( $product->is_type( 'variation' ) ) {
				$product_data = \WC_Facebookcommerce_Utils::prepare_product_variation_data_items_batch( $product );
			} else {
				$product_data = \WC_Facebookcommerce_Utils::prepare_product_data_items_batch( $product );
			}

			// extract the retailer_id
			$retailer_id = $product_data['retailer_id'];

			// NB: Changing this to get items_batch to work
			// retailer_id cannot be included in the data object
			unset( $product_data['retailer_id'] );
			$product_data['id'] = $retailer_id;

			$request = [
				'method' => Sync::ACTION_UPDATE,
				'data'   => $product_data,
			];

			/**
			 * Filters the data that will be included in a UPDATE sync request.
			 *
			 * @since 2.0.0
			 *
			 * @param array $request request data
			 * @param \WC_Product $product product object
			 */
			$request = apply_filters( 'wc_facebook_sync_background_item_update_request', $request, $product );
		}

		return $request;
	}

	/**
	 * Processes a DELETE sync request for the given product.
	 *
	 * @param string $prefixed_retailer_id Product retailer ID.
	 */
	private function process_item_delete( $prefixed_retailer_id ) {
		$retailer_id = str_replace( Sync::PRODUCT_INDEX_PREFIX, '', $prefixed_retailer_id );
		$request     = [
			'data'   => [ 'id' => $retailer_id ],
			'method' => Sync::ACTION_DELETE,
		];

		/**
		 * Filters the data that will be included in a DELETE sync request.
		 *
		 * @since 2.0.0
		 *
		 * @param array $request request data
		 * @param string $retailer prefixed product retailer ID
		 */
		return apply_filters( 'wc_facebook_sync_background_item_delete_request', $request, $prefixed_retailer_id );
	}

	/**
	 * Completes a job and deletes it.
	 *
	 * Nothing reads completed sync jobs, and keeping one row per sync made every queue query scan an ever-growing
	 * number of rows. The job_complete action still runs before the job is deleted.
	 *
	 * @since 3.7.10
	 *
	 * @param \stdClass|object|string $job Job instance or ID
	 * @return \stdClass|object|false on failure
	 */
	public function complete_job( $job ) {
		$job = parent::complete_job( $job );

		if ( $job ) {
			$this->delete_job( $job );
		}

		return $job;
	}

	/**
	 * Handles job queue completion.
	 *
	 * Also deletes a batch of completed jobs left behind by versions that kept them.
	 *
	 * @since 3.7.10
	 */
	protected function complete() {
		parent::complete();

		$this->delete_jobs_by_status( 'completed', self::COMPLETED_JOBS_CLEANUP_BATCH_SIZE );
	}

	/**
	 * Sends item updates to Facebook.
	 *
	 * @param array $requests Array of JSON objects containing batch requests. Each batch request consists of method and data fields.
	 * @return array An array of handles.
	 * @throws ApiException In case of failed API request.
	 */
	private function send_item_updates( array $requests ): array {
		$facebook_catalog_id = facebook_for_woocommerce()->get_integration()->get_product_catalog_id();
		$response            = facebook_for_woocommerce()->get_api()->send_item_updates( $facebook_catalog_id, $requests );
		$response_handles    = $response->handles;
		$handles             = ( isset( $response_handles ) && is_array( $response_handles ) ) ? $response_handles : array();
		return $handles;
	}
}
