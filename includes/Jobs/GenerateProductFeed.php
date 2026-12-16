<?php
/**
 * Copyright (c) Facebook, Inc. and its affiliates. All Rights Reserved
 *
 * This source code is licensed under the license found in the
 * LICENSE file in the root directory of this source tree.
 */

namespace WooCommerce\Facebook\Jobs;

use Automattic\WooCommerce\ActionSchedulerJobFramework\Utilities\BatchQueryOffset;
use Exception;
use WC_Facebookcommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Class GenerateProductFeed
 *
 * @since 2.5.0
 */
class GenerateProductFeed extends AbstractChainedJob {

	use BatchQueryOffset;
	use LoggingTrait;

	/**
	 * Value of 'lang' that asks get_products_in_every_language() to lift the language restriction.
	 *
	 * @since 3.7.10
	 *
	 * @var string
	 */
	private const EVERY_LANGUAGE = 'wc-facebook-feed-every-language';

	/**
	 * Called before starting the job.
	 */
	protected function handle_start() {
		$feed_handler = new \WC_Facebook_Product_Feed();
		$feed_handler->create_files_to_protect_product_feed_directory();
		$feed_handler->prepare_temporary_feed_file();
		facebook_for_woocommerce()->get_tracker()->reset_batch_generation_time();
	}

	/**
	 * Called after the finishing the job.
	 */
	protected function handle_end() {
		$feed_handler = new \WC_Facebook_Product_Feed();
		$feed_handler->rename_temporary_feed_file_to_final_feed_file();
		facebook_for_woocommerce()->get_tracker()->save_batch_generation_time();

		do_action( 'wc_facebook_feed_generation_completed' );
	}

	/**
	 * Get a set of items for the batch.
	 *
	 * NOTE: when using an OFFSET based query to retrieve items it's recommended to order by the item ID while
	 * ASCENDING. This is so that any newly added items will not disrupt the query offset.
	 *
	 * @param int   $batch_number The batch number increments for each new batch in the job cycle.
	 * @param array $args         The args for the job.
	 *
	 * @throws Exception On error. The failure will be logged by Action Scheduler and the job chain will stop.
	 */
	protected function get_items_for_batch( int $batch_number, array $args ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- batch job query paging product IDs for feed generation; caching not applicable
		$product_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post.ID
				FROM {$wpdb->posts} as post
				LEFT JOIN {$wpdb->posts} as parent ON post.post_parent = parent.ID
				WHERE
					( post.post_type = 'product_variation' AND parent.post_status = 'publish' )
				OR
					( post.post_type = 'product' AND post.post_status = 'publish' )
				ORDER BY post.ID ASC
				LIMIT %d OFFSET %d",
				$this->get_batch_size(),
				$this->get_query_offset( $batch_number )
			)
		);

		return array_map( 'intval', $product_ids );
	}

	/**
	 * Processes a batch of items.
	 *
	 * @since 1.1.0
	 *
	 * @param array $items The items of the current batch.
	 * @param array $args  The args for the job.
	 *
	 * @throws Exception On error. The failure will be logged by Action Scheduler and the job chain will stop.
	 */
	protected function process_items( array $items, array $args ) {
		// Grab start time.
		$start_time = microtime( true );

		/*
		 * Pre-fetch full product objects.
		 * Variable products will be filtered out here since we don't need them for the feed. It's important to not
		 * filter out variable products in ::get_items_for_batch() because if a batch only contains variable products
		 * the job will end prematurely thinking it has nothing more to process.
		 */
		$query_args = array(
			'type'    => array( 'simple', 'variation' ),
			'include' => $items,
			'orderby' => 'none',
			'limit'   => $this->get_batch_size(),
		);

		/*
		 * Read the batch in every language and leave the choice of language to the product
		 * validator, which write_products_feed_to_temp_file() runs for each row, as the legacy
		 * generator and the background sync do. With language override feeds on, this query
		 * asked for the default language instead, and Polylang then returns only the products
		 * that carry that language themselves. That left out the products without a language
		 * and, on a store without Polylang for WooCommerce, every variation, since a variation
		 * has no language of its own and takes its parent's. Meta deletes the feed's items that
		 * are missing from the file.
		 */
		$products     = $this->get_products_in_every_language( $query_args );
		$feed_handler = new \WC_Facebook_Product_Feed();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$temp_feed_file = fopen( $feed_handler->get_temp_file_path(), 'a' );
		$feed_handler->write_products_feed_to_temp_file( $products, $temp_feed_file );
		if ( is_resource( $temp_feed_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $temp_feed_file );
		}
		facebook_for_woocommerce()->get_tracker()->increment_batch_generation_time( microtime( true ) - $start_time );
	}

	/**
	 * Runs wc_get_products() with Polylang's language restriction lifted.
	 *
	 * An empty 'lang' is Polylang's documented way to lift its filter, and core ignores the
	 * argument. WooCommerce drops empty arguments before it builds its query, so the argument
	 * is added to the query WooCommerce built. The value 'all', used here before, is only taken
	 * out by Polylang where it filters the query by the request's language: in the admin, in
	 * WP-Cron, and on the front end once the language is known. Anywhere else it was read as a
	 * language slug and matched no product. WPML ignores the argument and narrows the query to
	 * its current language.
	 *
	 * Only this query is changed. WooCommerce fires callbacks while it runs, and a product
	 * query an extension starts from one of them passes through the same filter. So the request
	 * travels in 'lang' itself, as a value no language has, and the filter empties 'lang' only
	 * where it still holds that value. A query with a language of its own keeps it, also when
	 * the extension built it from a copy of the feed query's arguments, which WooCommerce hands
	 * to those callbacks.
	 *
	 * A filter on the query may hand back any iterable in place of the array. A lazy one, such
	 * as a generator, runs its own query only when it is read, so it is read here, while the
	 * filter is still in place: read later, by the feed writer, a query that reuses the feed
	 * query's arguments would reach Polylang with the placeholder in 'lang' and find nothing.
	 * Anything that cannot be iterated stops the job. Passing it on as an empty batch would let
	 * the job finish and replace the feed with a file those products are missing from.
	 *
	 * @since 3.7.10
	 *
	 * @param array $query_args The wc_get_products() arguments.
	 * @return \WC_Product[]
	 * @throws Exception If the query result is not a list of products.
	 */
	private function get_products_in_every_language( array $query_args ): array {
		$query_args['lang'] = self::EVERY_LANGUAGE;

		$lift_language_restriction = static function ( $wp_query_args ) {
			if ( is_array( $wp_query_args ) && isset( $wp_query_args['lang'] ) && self::EVERY_LANGUAGE === $wp_query_args['lang'] ) {
				$wp_query_args['lang'] = '';
			}

			return $wp_query_args;
		};

		// Runs last, so it judges 'lang' as the other filters on the query left it.
		add_filter( 'woocommerce_product_data_store_cpt_get_products_query', $lift_language_restriction, PHP_INT_MAX );
		try {
			$products = wc_get_products( $query_args );

			if ( $products instanceof \Traversable ) {
				// Without the keys: the parts of a generator can each start counting from 0.
				$products = iterator_to_array( $products, false );
			}
		} finally {
			remove_filter( 'woocommerce_product_data_store_cpt_get_products_query', $lift_language_restriction, PHP_INT_MAX );
		}

		if ( ! is_array( $products ) ) {
			throw new Exception(
				esc_html(
					sprintf(
						'The product query of the feed generation job returned %s instead of a list of products.',
						is_object( $products ) ? get_class( $products ) : gettype( $products )
					)
				)
			);
		}

		return $products;
	}

	/**
	 * Empty function to satisfy parent class requirements.
	 * We don't use it because we are processing the whole batch at once in process_items.
	 *
	 * @param mixed $item The item to process.
	 * @param array $args The args for the job.
	 */
	protected function process_item( $item, array $args ) {}

	/**
	 * Get the name/slug of the job.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'generate_feed';
	}

	/**
	 * Get the name/slug of the plugin that owns the job.
	 *
	 * @return string
	 */
	public function get_plugin_name(): string {
		return WC_Facebookcommerce::PLUGIN_ID;
	}

	/**
	 * Get the job's batch size.
	 *
	 * @return int
	 */
	protected function get_batch_size(): int {
		return 15;
	}
}
