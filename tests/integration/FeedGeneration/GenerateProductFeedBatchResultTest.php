<?php
/**
 * Copyright (c) Facebook, Inc. and its affiliates. All Rights Reserved
 *
 * This source code is licensed under the license found in the
 * LICENSE file in the root directory of this source tree.
 */

declare( strict_types=1 );

namespace WooCommerce\Facebook\Tests\Integration\FeedGeneration;

use Automattic\WooCommerce\ActionSchedulerJobFramework\Proxies\ActionScheduler;
use WooCommerce\Facebook\Jobs\GenerateProductFeed;
use WooCommerce\Facebook\Tests\Integration\IntegrationTestCase;

/**
 * Tests what a batch of the feed generation job does with the result of its product query,
 * which extensions can replace through WooCommerce's woocommerce_product_object_query filter.
 */
class GenerateProductFeedBatchResultTest extends IntegrationTestCase {

	/** @var string|null where the job writes its batches during the test */
	private $temp_feed_file;

	/** @var callable|null the filter that replaces the query result during the test */
	private $result_filter;

	public function setUp(): void {
		parent::setUp();

		$this->temp_feed_file = tempnam( sys_get_temp_dir(), 'fb-feed-' );
		add_filter( 'wc_facebook_product_catalog_temp_feed_file_path', array( $this, 'get_temp_feed_file' ) );
	}

	public function tearDown(): void {
		if ( $this->result_filter ) {
			remove_filter( 'woocommerce_product_object_query', $this->result_filter );
		}
		remove_filter( 'wc_facebook_product_catalog_temp_feed_file_path', array( $this, 'get_temp_feed_file' ) );
		if ( $this->temp_feed_file && file_exists( $this->temp_feed_file ) ) {
			unlink( $this->temp_feed_file );
		}

		parent::tearDown();
	}

	public function get_temp_feed_file(): string {
		return $this->temp_feed_file;
	}

	/**
	 * Replaces the result of every product query until the test ends.
	 *
	 * @param callable $filter receives the query result and returns its replacement
	 */
	private function replace_query_result( callable $filter ): void {
		$this->result_filter = $filter;
		add_filter( 'woocommerce_product_object_query', $this->result_filter );
	}

	/**
	 * Runs one batch of the job and returns the feed rows it wrote.
	 *
	 * @param \WC_Product $product the product the batch holds
	 */
	private function write_feed_batch( \WC_Product $product ): string {
		$job           = new GenerateProductFeed( new ActionScheduler() );
		$process_items = new \ReflectionMethod( $job, 'process_items' );
		$process_items->setAccessible( true );
		$process_items->invoke( $job, array( $product->get_id() ), array() );

		return (string) file_get_contents( $this->temp_feed_file );
	}

	public function test_batch_writes_the_products_of_an_array_result(): void {
		$product = $this->create_simple_product( array( 'name' => 'Product in an array' ) );

		$this->assertStringContainsString( 'Product in an array', $this->write_feed_batch( $product ) );
	}

	public function test_batch_writes_the_products_of_an_iterable_result(): void {
		$product = $this->create_simple_product( array( 'name' => 'Product in an iterator' ) );
		$this->replace_query_result(
			static function ( $products ) {
				return new \ArrayIterator( $products );
			}
		);

		$this->assertStringContainsString( 'Product in an iterator', $this->write_feed_batch( $product ) );
	}

	/**
	 * A lazy result runs its query when the feed writer reads it, which is after the product
	 * query returned. It still gets the products the feed query asked for.
	 */
	public function test_batch_writes_the_products_of_a_lazy_result_that_reuses_the_query(): void {
		$product = $this->create_simple_product( array( 'name' => 'Product behind a generator' ) );

		$started          = false;
		$return_generator = static function ( $products, $query_vars ) use ( &$return_generator, &$started ) {
			return ( static function () use ( $query_vars, &$return_generator, &$started ) {
				// Once, or the query below would hand back a generator of its own.
				remove_filter( 'woocommerce_product_object_query', $return_generator );
				$started = true;

				yield from wc_get_products( $query_vars );
			} )();
		};
		$this->result_filter = $return_generator;
		add_filter( 'woocommerce_product_object_query', $return_generator, 10, 2 );

		$feed = $this->write_feed_batch( $product );

		$this->assertTrue( $started, 'The lazy result must have been read.' );
		$this->assertStringContainsString( 'Product behind a generator', $feed );
	}

	/**
	 * A batch that cannot read its products must not pass for an empty one: the job would go
	 * on and replace the feed with a file those products are missing from.
	 *
	 * @dataProvider provide_results_that_are_no_list
	 *
	 * @param mixed $result what the product query returns
	 */
	public function test_batch_fails_when_the_result_is_not_a_list_of_products( $result ): void {
		$product = $this->create_simple_product( array( 'name' => 'Product behind a broken query' ) );
		$this->replace_query_result(
			static function () use ( $result ) {
				return $result;
			}
		);

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'instead of a list of products' );

		$this->write_feed_batch( $product );
	}

	public function provide_results_that_are_no_list(): array {
		return array(
			'null'             => array( null ),
			'false'            => array( false ),
			'a WP_Error'       => array( new \WP_Error( 'broken', 'Broken query' ) ),
			'a paginated list' => array( (object) array( 'products' => array(), 'total' => 0, 'max_num_pages' => 0 ) ),
		);
	}
}
