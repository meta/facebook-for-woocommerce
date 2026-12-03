<?php
/**
 * Copyright (c) Facebook, Inc. and its affiliates. All Rights Reserved
 *
 * This source code is licensed under the license found in the
 * LICENSE file in the root directory of this source tree.
 */

declare( strict_types=1 );

namespace WooCommerce\Facebook\Tests\Framework\Utilities;

use WooCommerce\Facebook\Framework\Utilities\AsyncRequest;
use WP_UnitTestCase;

/**
 * Unit tests for the AsyncRequest class.
 */
class AsyncRequestTest extends WP_UnitTestCase {

    /** @var array Tracks HTTP requests */
    private $http_requests = [];

    /**
     * Set up test environment
     */
    protected function setUp(): void {
        parent::setUp();
        
        // Reset HTTP request tracking
        $this->http_requests = [];
        
        // Add filter to intercept HTTP requests
        add_filter('pre_http_request', [$this, 'interceptHttpRequest'], 10, 3);
    }
    
    /**
     * Clean up after tests
     */
    protected function tearDown(): void {
        // Remove our filter
        remove_filter('pre_http_request', [$this, 'interceptHttpRequest'], 10);

        unset( $_REQUEST['token'] );

        parent::tearDown();
    }
    
    /**
     * Intercept HTTP requests and record them
     */
    public function interceptHttpRequest($_preempt, $args, $url) {
        $this->http_requests[] = [
            'url' => $url,
            'args' => $args
        ];
        
        // Return a fake response
        return [
            'headers' => [],
            'body' => '',
            'response' => [
                'code' => 200,
                'message' => 'OK'
            ],
            'cookies' => [],
            'filename' => ''
        ];
    }

    /**
     * Tests that child classes can override query args, query URL, and request args.
     */
    public function test_child_class_can_override_properties() {
        // Create a mock child class that overrides the properties
        $child = new class extends AsyncRequest {
            protected $prefix = 'test';
            protected $action = 'test_action';
            
            // Define the properties with the same visibility as parent
            protected $query_args = ['custom' => 'query_arg'];
            protected $query_url = 'https://example.com/custom-endpoint';
            protected $request_args = ['custom' => 'request_arg'];
            
            // Implementation of abstract method
            protected function handle() {
                // No-op for testing
            }
        };
        
        // Test that the child class properties are correctly accessed
        $this->assertEquals(
            ['custom' => 'query_arg'],
            $this->invokeMethod($child, 'get_query_args'),
            'Custom query args should be used'
        );
        
        $this->assertEquals(
            'https://example.com/custom-endpoint',
            $this->invokeMethod($child, 'get_query_url'),
            'Custom query URL should be used'
        );
        
        $this->assertEquals(
            ['custom' => 'request_arg'],
            $this->invokeMethod($child, 'get_request_args'),
            'Custom request args should be used'
        );
    }
    
    /**
     * Test that the default methods work correctly when properties are null.
     */
    public function test_default_methods_when_properties_are_null() {
        // Create a child class without setting the properties
        $child = new class extends AsyncRequest {
            protected $prefix = 'test';
            protected $action = 'test_action';
            
            // Implementation of abstract method
            protected function handle() {
                // No-op for testing
            }
        };
        
        // Test that the default implementations are used
        $query_args = $this->invokeMethod($child, 'get_query_args');
        $this->assertIsArray($query_args, 'Query args should be an array');
        $this->assertArrayHasKey('action', $query_args, 'Query args should have action key');
        $this->assertArrayHasKey('token', $query_args, 'Query args should have token key');
        $this->assertEquals('test_test_action', $query_args['action'], 'Action should be prefixed correctly');
        
        $query_url = $this->invokeMethod($child, 'get_query_url');
        $this->assertStringContainsString('admin-ajax.php', $query_url, 'Query URL should contain admin-ajax.php');
        
        $request_args = $this->invokeMethod($child, 'get_request_args');
        $this->assertIsArray($request_args, 'Request args should be an array');
        $this->assertArrayHasKey('timeout', $request_args, 'Request args should have timeout key');
        $this->assertArrayHasKey('blocking', $request_args, 'Request args should have blocking key');
        $this->assertArrayHasKey('body', $request_args, 'Request args should have body key');
    }
    
    /**
     * Test that the request is actually executed.
     */
    public function test_request_execution() {
        // Create a testable async request class
        $request = new class extends AsyncRequest {
            protected $prefix = 'test';
            protected $action = 'test_action';
            public $handled = false;
            
            protected function handle() {
                $this->handled = true;
            }
        };
        
        // Dispatch the request
        $request->dispatch();
        
        // Verify the HTTP request was made
        $this->assertCount(1, $this->http_requests, 'One HTTP request should be made');
        
        if (!empty($this->http_requests)) {
            $http_request = $this->http_requests[0];
            
            // Verify the URL contains the expected action
            $this->assertStringContainsString('test_test_action', $http_request['url'], 'URL should contain the action');
            
            // Verify request args - note that we're checking for existence, not exact values
            $this->assertIsArray($http_request['args'], 'Request args should be an array');
            $this->assertArrayHasKey('timeout', $http_request['args'], 'Request args should contain timeout');
        }
    }
    
    /**
     * Test that the request is actually executed with custom properties.
     */
    public function test_request_execution_with_custom_properties() {
        // Create a testable async request class with custom properties
        $request = new class extends AsyncRequest {
            protected $prefix = 'test';
            protected $action = 'test_action';
            public $handled = false;
            
            // Define custom properties with the same visibility as parent
            protected $query_args = ['custom' => 'query_arg'];
            protected $query_url = 'https://example.com/custom-endpoint';
            protected $request_args = [
                'timeout' => 0.5,
                'blocking' => true,
                'body' => ['test' => 'data'],
                'cookies' => [],
                'sslverify' => false,
            ];
            
            protected function handle() {
                $this->handled = true;
            }
        };
        
        // Dispatch the request
        $request->dispatch();
        
        // Verify the HTTP request was made
        $this->assertCount(1, $this->http_requests, 'One HTTP request should be made');
        
        if (!empty($this->http_requests)) {
            $http_request = $this->http_requests[0];
            
            // Verify custom URL was used (base URL without checking query params)
            $this->assertStringStartsWith('https://example.com/custom-endpoint', $http_request['url'], 'Custom URL should be used');
            
            // Verify query args are appended
            $this->assertStringContainsString('custom=query_arg', $http_request['url'], 'Query args should be appended to URL');
            
            // Verify custom request args - check for existence and key values
            $this->assertArrayHasKey('timeout', $http_request['args'], 'Request args should contain timeout');
            $this->assertEquals(0.5, $http_request['args']['timeout'], 'Custom timeout should be used');
            $this->assertArrayHasKey('body', $http_request['args'], 'Request args should contain body');
            $this->assertEquals(['test' => 'data'], $http_request['args']['body'], 'Custom body should be used');
        }
    }
    
    /**
     * Builds a token for the test request, signed as the given request would sign it.
     */
    private function build_token( AsyncRequest $request, int $expires ): string {
        return $expires . '-' . $this->invokeMethod( $request, 'sign_dispatch_token', [ $expires ] );
    }

    /**
     * Verifies the given token as the test request would.
     *
     * @param mixed $token token in the request, or null for none
     */
    private function verify_token( AsyncRequest $request, $token ): bool {
        unset( $_REQUEST['token'] );

        if ( null !== $token ) {
            $_REQUEST['token'] = $token;
        }

        return $this->invokeMethod( $request, 'verify_dispatch_token' );
    }

    /**
     * Tests that a dispatch carries a signed token that expires shortly, and no nonce.
     */
    public function test_dispatch_sends_signed_token() {
        $request = $this->get_request();
        $request->dispatch();

        $this->assertCount( 1, $this->http_requests );
        parse_str( (string) wp_parse_url( $this->http_requests[0]['url'], PHP_URL_QUERY ), $query );

        $this->assertArrayNotHasKey( 'nonce', $query );
        $this->assertMatchesRegularExpression( '/^\d+-[0-9a-f]{64}$/', $query['token'] );
        $this->assertEqualsWithDelta( time() + AsyncRequest::DISPATCH_TOKEN_TTL, (int) explode( '-', $query['token'] )[0], 2 );
        $this->assertTrue( $this->verify_token( $request, $query['token'] ) );
    }

    /**
     * Tests that the dispatch asks Polylang to handle the request as an admin one, without a language filter.
     */
    public function test_dispatch_asks_polylang_for_backend_request() {
        $this->get_request()->dispatch();

        parse_str( (string) wp_parse_url( $this->http_requests[0]['url'], PHP_URL_QUERY ), $query );

        $this->assertSame( '1', $query['pll_ajax_backend'] );
    }

    /**
     * Tests that the URL is built in the default language, then the current language is restored, so a storefront
     * request on a secondary language's domain still dispatches to the default language's domain.
     */
    public function test_query_url_is_built_in_default_language() {
        $current = 'fr';
        $filters = [
            [ 'wpml_default_language', static function () { return 'en'; }, 10, 0 ],
            [ 'wpml_current_language', static function () use ( &$current ) { return $current; }, 10, 0 ],
            [ 'admin_url', static function ( $url, $path ) use ( &$current ) {
                return 'admin-ajax.php' === $path ? "https://{$current}.example.com/wp-admin/admin-ajax.php" : $url;
            }, 10, 2 ],
        ];
        $switch = static function ( $language ) use ( &$current ) {
            $current = $language;
        };

        foreach ( $filters as $filter ) {
            add_filter( ...$filter );
        }
        add_action( 'wpml_switch_language', $switch );

        try {
            $url = $this->invokeMethod( $this->get_request(), 'get_query_url' );
        } finally {
            foreach ( $filters as $filter ) {
                remove_filter( $filter[0], $filter[1], $filter[2] );
            }
            remove_action( 'wpml_switch_language', $switch );
        }

        $this->assertSame( 'https://en.example.com/wp-admin/admin-ajax.php', $url );
        $this->assertSame( 'fr', $current, 'The current language should be restored' );
    }

    /**
     * Tests that the URL is the plain admin-ajax.php URL without a multilingual plugin.
     */
    public function test_query_url_without_multilingual_plugin() {
        $this->assertSame( admin_url( 'admin-ajax.php' ), $this->invokeMethod( $this->get_request(), 'get_query_url' ) );
    }

    /**
     * Tests that creating and verifying a token touches no database table.
     */
    public function test_dispatch_token_needs_no_database_queries() {
        global $wpdb;

        $request = $this->get_request();
        wp_salt( 'nonce' ); // load the salt, which a site without salts in wp-config.php reads from its options
        $queries = $wpdb->num_queries;

        $token = $this->invokeMethod( $request, 'create_dispatch_token' );
        $this->verify_token( $request, $token );

        $this->assertSame( $queries, $wpdb->num_queries );
    }

    /**
     * Tests that the dispatching request's cookies are not forwarded.
     */
    public function test_dispatch_does_not_forward_cookies() {
        $_COOKIE['wp_woocommerce_session_test'] = 'shopper-session';

        $this->get_request()->dispatch();

        unset( $_COOKIE['wp_woocommerce_session_test'] );

        $this->assertSame( [], $this->http_requests[0]['args']['cookies'] );
    }

    /**
     * Tests that an expired token is rejected.
     */
    public function test_verify_dispatch_token_rejects_expired_token() {
        $request = $this->get_request();

        $this->assertFalse( $this->verify_token( $request, $this->build_token( $request, time() - 1 ) ) );
    }

    /**
     * Tests that a token whose expiry was pushed back is rejected, as its signature no longer matches.
     */
    public function test_verify_dispatch_token_rejects_tampered_expiry() {
        $request   = $this->get_request();
        $signature = explode( '-', $this->build_token( $request, time() - 1 ) )[1];

        $this->assertFalse( $this->verify_token( $request, ( time() + 60 ) . '-' . $signature ) );
    }

    /**
     * Tests that a token signed for another async request is rejected.
     */
    public function test_verify_dispatch_token_rejects_token_for_another_request() {
        $other = new class extends AsyncRequest {
            protected $prefix = 'test';
            protected $action = 'other_action';

            protected function handle() {}
        };

        $this->assertFalse( $this->verify_token( $this->get_request(), $this->build_token( $other, time() + 60 ) ) );
    }

    /**
     * Tests that malformed tokens are rejected.
     *
     * @dataProvider provide_malformed_tokens
     *
     * @param mixed $token token in the request, or null for none
     */
    public function test_verify_dispatch_token_rejects_malformed_token( $token ) {
        $this->assertFalse( $this->verify_token( $this->get_request(), $token ) );
    }

    /**
     * Provides tokens that must be rejected.
     */
    public function provide_malformed_tokens(): array {
        $future = time() + 60;

        return [
            'missing'           => [ null ],
            'empty'             => [ '' ],
            'no signature'      => [ (string) $future ],
            'wrong signature'   => [ $future . '-' . str_repeat( 'a', 64 ) ],
            'short signature'   => [ $future . '-abc' ],
            'uppercase hex'     => [ $future . '-' . str_repeat( 'A', 64 ) ],
            'trailing newline'  => [ $future . '-' . str_repeat( 'a', 64 ) . "\n" ],
            'array'             => [ [ 'not-a-token' ] ],
        ];
    }

    /**
     * Tests that a request without a valid token is rejected before it is handled.
     */
    public function test_maybe_handle_rejects_request_without_valid_token() {
        $request           = $this->get_request();
        $_REQUEST['token'] = 'not-a-token';

        try {
            $request->maybe_handle();
            $this->fail( 'The request should have been rejected' );
        } catch ( \WPDieException $e ) {
            $this->assertSame( '-1', $e->getMessage() );
        }

        $this->assertFalse( $request->handled );
    }

    /**
     * Tests that a request with a valid token is handled.
     */
    public function test_maybe_handle_handles_request_with_valid_token() {
        $request           = $this->get_request();
        $_REQUEST['token'] = $this->build_token( $request, time() + 60 );

        try {
            $request->maybe_handle();
        } catch ( \WPDieException $e ) {
            unset( $e );
        }

        $this->assertTrue( $request->handled );
    }

    /**
     * Gets a minimal async request for the tests above.
     */
    private function get_request(): AsyncRequest {
        return new class extends AsyncRequest {
            protected $prefix = 'test';
            protected $action = 'test_action';
            public $handled = false;

            protected function handle() {
                $this->handled = true;
            }
        };
    }

    /**
     * Helper method to invoke protected/private methods
     */
    private function invokeMethod($object, $methodName, array $parameters = []) {
        $reflection = new \ReflectionClass(get_class($object));
        $method = $reflection->getMethod($methodName);
        $method->setAccessible(true);
        
        return $method->invokeArgs($object, $parameters);
    }
}