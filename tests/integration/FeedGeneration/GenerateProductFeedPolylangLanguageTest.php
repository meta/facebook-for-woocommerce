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
use WooCommerce\Facebook\Tests\Integration\PolylangLanguagesTrait;

/**
 * Tests which products a batch of the feed generation job writes on a real Polylang.
 *
 * Runs only when Polylang is active (FB_TEST_PLUGIN=polylang).
 */
class GenerateProductFeedPolylangLanguageTest extends IntegrationTestCase {

	use PolylangLanguagesTrait;

	/** @var string|null where the job writes its batches during the test */
	private $temp_feed_file;

	public function setUp(): void {
		parent::setUp();
		$this->set_up_polylang_languages();

		$this->temp_feed_file = tempnam( sys_get_temp_dir(), 'fb-feed-' );
		add_filter( 'wc_facebook_product_catalog_temp_feed_file_path', array( $this, 'get_temp_feed_file' ) );
	}

	public function tearDown(): void {
		remove_filter( 'wc_facebook_product_catalog_temp_feed_file_path', array( $this, 'get_temp_feed_file' ) );
		if ( $this->temp_feed_file && file_exists( $this->temp_feed_file ) ) {
			unlink( $this->temp_feed_file );
		}

		parent::tearDown();
		$this->restore_polylang_languages();
	}

	public function get_temp_feed_file(): string {
		return $this->temp_feed_file;
	}

	/**
	 * Runs one batch of the job and returns the feed rows it wrote.
	 *
	 * @param \WC_Product[] $products the products the batch holds
	 */
	private function write_feed_batch( array $products ): string {
		$job           = new GenerateProductFeed( new ActionScheduler() );
		$process_items = new \ReflectionMethod( $job, 'process_items' );
		$process_items->setAccessible( true );
		$process_items->invoke(
			$job,
			array_map(
				static function ( \WC_Product $product ) {
					return $product->get_id();
				},
				$products
			),
			array()
		);

		return (string) file_get_contents( $this->temp_feed_file );
	}

	public function test_batch_writes_the_default_language_products(): void {
		$original    = $this->create_simple_product( array( 'name' => 'Original in English' ) );
		$translation = $this->create_simple_product( array( 'name' => 'Translation in Spanish' ) );
		pll_set_post_language( $original->get_id(), 'en' );
		pll_set_post_language( $translation->get_id(), 'es' );

		$feed = $this->write_feed_batch( array( $original, $translation ) );

		$this->assertStringContainsString( 'Original in English', $feed, 'The batch query must find the default language products.' );
		$this->assertStringNotContainsString( 'Translation in Spanish', $feed );
	}

	/**
	 * Polylang slugs are free text, so 'br' for pt_BR shares nothing with the locale.
	 */
	public function test_batch_writes_the_default_language_products_when_the_slug_is_unlike_the_locale(): void {
		$this->add_language( 'br', 'pt_BR' );
		$this->set_default_language( 'br' );

		$original    = $this->create_simple_product( array( 'name' => 'Original in Portuguese' ) );
		$translation = $this->create_simple_product( array( 'name' => 'Translation in English' ) );
		pll_set_post_language( $original->get_id(), 'br' );
		pll_set_post_language( $translation->get_id(), 'en' );

		$feed = $this->write_feed_batch( array( $original, $translation ) );

		$this->assertStringContainsString( 'Original in Portuguese', $feed, 'The batch query must find the default language products.' );
		$this->assertStringNotContainsString( 'Translation in English', $feed );
	}

	/**
	 * Strips the language Polylang gave a post, as on a product nobody assigned one to.
	 *
	 * @param int $post_id product or variation ID
	 */
	private function remove_language( int $post_id ): void {
		wp_delete_object_term_relationships( $post_id, 'language' );

		$this->assertFalse( pll_get_post_language( $post_id ) );
	}

	/**
	 * Creates a variable product in a language whose variations have no language of their
	 * own, which is how they are stored without Polylang for WooCommerce.
	 *
	 * @param string $language Polylang slug of the parent's language
	 * @return \WC_Product[] the variations
	 */
	private function create_variations_without_a_language( string $language ): array {
		$parent = $this->create_variable_product();
		pll_set_post_language( $parent->get_id(), $language );

		$variations = array_map( 'wc_get_product', $parent->get_children() );
		$this->assertNotEmpty( $variations );
		foreach ( $variations as $variation ) {
			$this->remove_language( $variation->get_id() );
		}

		return $variations;
	}

	public function test_batch_writes_the_variations_of_a_default_language_product(): void {
		$variations = $this->create_variations_without_a_language( 'en' );

		$feed = $this->write_feed_batch( $variations );

		foreach ( $variations as $variation ) {
			$this->assertStringContainsString(
				\WC_Facebookcommerce_Utils::get_fb_retailer_id( $variation ),
				$feed,
				'A variation takes the language of its parent.'
			);
		}
	}

	public function test_batch_leaves_out_the_variations_of_a_translated_product(): void {
		$variations = $this->create_variations_without_a_language( 'es' );

		$feed = $this->write_feed_batch( $variations );

		foreach ( $variations as $variation ) {
			$this->assertStringNotContainsString( \WC_Facebookcommerce_Utils::get_fb_retailer_id( $variation ), $feed );
		}
	}

	public function test_batch_writes_the_products_without_a_language(): void {
		$product = $this->create_simple_product( array( 'name' => 'Product without a language' ) );
		$this->remove_language( $product->get_id() );

		$feed = $this->write_feed_batch( array( $product ) );

		$this->assertStringContainsString( 'Product without a language', $feed );
	}

	/**
	 * An extension can run a product query of its own from a callback WooCommerce fires while
	 * the feed query runs. That query keeps the language it asked for.
	 */
	public function test_batch_leaves_the_language_of_a_nested_product_query_alone(): void {
		$english = $this->create_simple_product( array( 'name' => 'Nested query English' ) );
		$spanish = $this->create_simple_product( array( 'name' => 'Nested query Spanish' ) );
		pll_set_post_language( $english->get_id(), 'en' );
		pll_set_post_language( $spanish->get_id(), 'es' );

		$nested_ids       = null;
		$run_nested_query = static function ( $query_vars ) use ( &$nested_ids, &$run_nested_query, $english, $spanish ) {
			// Once, or the nested query would start itself again.
			remove_filter( 'woocommerce_product_object_query_args', $run_nested_query );

			$nested_ids = wc_get_products(
				array(
					'include' => array( $english->get_id(), $spanish->get_id() ),
					'lang'    => 'es',
					'return'  => 'ids',
					'limit'   => -1,
				)
			);

			return $query_vars;
		};
		add_filter( 'woocommerce_product_object_query_args', $run_nested_query );

		try {
			$feed = $this->write_feed_batch( array( $english, $spanish ) );
		} finally {
			remove_filter( 'woocommerce_product_object_query_args', $run_nested_query );
		}

		$this->assertIsArray( $nested_ids, 'The nested query must have run during the feed query.' );
		$this->assertSame( array( $spanish->get_id() ), array_map( 'intval', $nested_ids ) );
		$this->assertStringContainsString( 'Nested query English', $feed, 'The feed query itself still reads every language.' );
	}

	/**
	 * WooCommerce hands the feed query's arguments to the callbacks on its result. An extension
	 * can copy them, ask for one language and query again; it gets that language.
	 */
	public function test_batch_leaves_the_language_of_a_copied_feed_query_alone(): void {
		$english = $this->create_simple_product( array( 'name' => 'Copied query English' ) );
		$spanish = $this->create_simple_product( array( 'name' => 'Copied query Spanish' ) );
		pll_set_post_language( $english->get_id(), 'en' );
		pll_set_post_language( $spanish->get_id(), 'es' );

		$copied_ids       = null;
		$run_copied_query = static function ( $results, $query_vars ) use ( &$copied_ids, &$run_copied_query ) {
			// Once, or the copied query would start itself again.
			remove_filter( 'woocommerce_product_object_query', $run_copied_query );

			$query_vars['lang']   = 'es';
			$query_vars['return'] = 'ids';
			$copied_ids           = wc_get_products( $query_vars );

			return $results;
		};
		add_filter( 'woocommerce_product_object_query', $run_copied_query, 10, 2 );

		try {
			$feed = $this->write_feed_batch( array( $english, $spanish ) );
		} finally {
			remove_filter( 'woocommerce_product_object_query', $run_copied_query );
		}

		$this->assertIsArray( $copied_ids, 'The copied query must have run during the feed query.' );
		$this->assertSame( array( $spanish->get_id() ), array_map( 'intval', $copied_ids ) );
		$this->assertStringContainsString( 'Copied query English', $feed, 'The feed query itself still reads every language.' );
	}
}
