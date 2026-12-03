<?php
/**
 * Copyright (c) Facebook, Inc. and its affiliates. All Rights Reserved
 *
 * This source code is licensed under the license found in the
 * LICENSE file in the root directory of this source tree.
 */

declare( strict_types=1 );

namespace WooCommerce\Facebook\Tests\Products\Sync;

use WooCommerce\Facebook\Products\Sync\Background;
use WooCommerce\Facebook\Tests\AbstractWPUnitTestWithOptionIsolationAndSafeFiltering;

/**
 * Unit tests for the product sync background handler.
 */
class BackgroundTest extends AbstractWPUnitTestWithOptionIsolationAndSafeFiltering {

	/**
	 * Clean up any test jobs
	 */
	public function tearDown(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'wc\_facebook\_background\_product\_sync\_job\_%'" );

		parent::tearDown();
	}

	/**
	 * Helper to invoke protected/private methods
	 */
	private function invokeMethod( $object, $methodName, array $parameters = [] ) {
		$reflection = new \ReflectionClass( get_class( $object ) );
		$method     = $reflection->getMethod( $methodName );
		$method->setAccessible( true );

		return $method->invokeArgs( $object, $parameters );
	}

	/**
	 * Test that a completed job is deleted after the job_complete action runs
	 */
	public function test_complete_job_deletes_job() {
		$handler = new Background();
		$job     = $handler->create_job( [ 'requests' => [ 'wc_post_id_1' => 'UPDATE' ] ] );

		$completed_job_status = null;
		$this->add_filter_with_safe_teardown(
			'wc_facebook_background_product_sync_job_complete',
			function ( $completed_job ) use ( &$completed_job_status ) {
				$completed_job_status = $completed_job->status;
			}
		);

		$result = $handler->complete_job( $job );

		$this->assertSame( 'completed', $completed_job_status );
		$this->assertSame( 'completed', $result->status );
		$this->assertNull( $handler->get_job( $job->id ) );
	}

	/**
	 * Test that progress is saved once per batch instead of once per item
	 */
	public function test_process_items_saves_job_once_per_batch() {
		$handler = $this->getMockBuilder( Background::class )
			->onlyMethods( [ 'process_item' ] )
			->getMock();
		$handler->method( 'process_item' )->willReturn( null );

		$requests = [
			'wc_post_id_1' => 'UPDATE',
			'wc_post_id_2' => 'UPDATE',
			'wc_post_id_3' => 'DELETE',
		];
		$job      = $handler->create_job( [ 'requests' => $requests ] );
		// process_job() initializes the progress before it calls process_items()
		$job->progress = 0;

		$updates = 0;
		$this->add_filter_with_safe_teardown(
			'wc_facebook_background_product_sync_job_updated',
			function () use ( &$updates ) {
				++$updates;
			}
		);

		// process_job() sets the start time that time_exceeded() measures from
		$start_time = new \ReflectionProperty( Background::class, 'start_time' );
		$start_time->setAccessible( true );
		$start_time->setValue( $handler, time() );

		$handler->process_items( $job, $requests );

		$this->assertSame( 1, $updates );
		$this->assertSame( 3, $handler->get_job( $job->id )->progress );
	}

	/**
	 * Test that the request's own customer is replaced by the location WooCommerce uses without a customer
	 */
	public function test_filter_tax_location_uses_location_without_customer_for_request_customer() {
		$handler           = new Background();
		$original_customer = WC()->customer;
		WC()->customer     = new \WC_Customer();
		WC()->customer->set_billing_country( 'FR' );
		WC()->customer->set_shipping_country( 'FR' );
		$this->mock_set_option( 'woocommerce_default_country', 'US:CA' );
		$this->mock_set_option( 'woocommerce_default_customer_address', 'base' );

		try {
			$location = $handler->filter_tax_location( [ 'FR', '', '', '' ], '', WC()->customer );
		} finally {
			WC()->customer = $original_customer;
		}

		$this->assertSame( 'US', $location[0] );
		$this->assertSame( 'CA', $location[1] );
	}

	/**
	 * Test that a location computed for another customer is left alone
	 */
	public function test_filter_tax_location_keeps_location_of_other_customer() {
		$handler  = new Background();
		$location = [ 'FR', '', '75001', 'Paris' ];

		$this->assertSame( $location, $handler->filter_tax_location( $location, '', new \WC_Customer() ) );
		$this->assertSame( $location, $handler->filter_tax_location( $location, '', false ) );
	}

	/**
	 * Test that the client currency is left alone without WooCommerce Multilingual
	 */
	public function test_filter_client_currency_without_wcml() {
		if ( function_exists( 'wcml_get_woocommerce_currency_option' ) ) {
			$this->markTestSkipped( 'WooCommerce Multilingual is loaded' );
		}

		$this->assertSame( 'EUR', ( new Background() )->filter_client_currency( 'EUR' ) );
	}

	/**
	 * Test that the catalog context filters apply while a job is processed, and only then
	 */
	public function test_process_job_applies_catalog_context_filters_while_processing() {
		$handler = $this->getMockBuilder( Background::class )
			->onlyMethods( [ 'process_item' ] )
			->getMock();

		$during = null;
		$handler->method( 'process_item' )->willReturnCallback(
			function () use ( &$during, $handler ) {
				$during = false !== has_filter( 'woocommerce_get_tax_location', [ $handler, 'filter_tax_location' ] )
					&& false !== has_filter( 'wcml_client_currency', [ $handler, 'filter_client_currency' ] );
				return null;
			}
		);

		$job = $handler->create_job( [ 'requests' => [ 'wc_post_id_1' => 'UPDATE' ] ] );
		$handler->process_job( $job );

		$this->assertTrue( $during );
		$this->assertFalse( has_filter( 'woocommerce_get_tax_location', [ $handler, 'filter_tax_location' ] ) );
		$this->assertFalse( has_filter( 'wcml_client_currency', [ $handler, 'filter_client_currency' ] ) );
	}

	/**
	 * Test that queue completion deletes completed jobs left behind by previous versions, and keeps the others
	 */
	public function test_complete_deletes_leftover_completed_jobs() {
		global $wpdb;

		$handler = new Background();

		$leftover = $handler->create_job( [ 'requests' => [ 'wc_post_id_1' => 'UPDATE' ] ] );
		$leftover->status = 'completed';
		$wpdb->update(
			$wpdb->options,
			[ 'option_value' => wp_json_encode( $leftover ) ],
			[ 'option_name' => "wc_facebook_background_product_sync_job_{$leftover->id}" ]
		);
		$failed = $handler->fail_job( $handler->create_job( [ 'requests' => [ 'wc_post_id_2' => 'UPDATE' ] ] ) );
		$queued = $handler->create_job( [ 'requests' => [ 'wc_post_id_3' => 'UPDATE' ] ] );

		$this->invokeMethod( $handler, 'complete' );

		$this->assertNull( $handler->get_job( $leftover->id ) );
		$this->assertNotNull( $handler->get_job( $failed->id ) );
		$this->assertNotNull( $handler->get_job( $queued->id ) );
	}
}
