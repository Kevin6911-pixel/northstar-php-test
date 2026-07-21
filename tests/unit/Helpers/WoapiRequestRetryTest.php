<?php

namespace CBSNorthStar\Tests\Helpers;

use Brain\Monkey\Functions;
use CBSNorthStar\Helpers\WoapiRequest;
use CBSNorthStar\Tests\TestCase;
use WP_Error;

/**
 * Unit tests for the bounded submit retry (Task 3).
 *
 * wp_remote_request() is the transport seam: it is faked with Brain Monkey to
 * return controlled sequences (transient failure, timeout, success). Retry state
 * and the internal loop are exercised through the reflection helpers on the base
 * TestCase so production call sites are left untouched.
 */
final class WoapiRequestRetryTest extends TestCase {

    private function makeRequest( int $maxAttempts ): WoapiRequest {
        $req = WoapiRequest::create();
        $this->setProperty( $req, 'url', 'https://woapi.test/checks/x/submit' );
        $this->setProperty( $req, 'maxAttempts', $maxAttempts );
        $this->setProperty( $req, 'retryBackoffMs', [ 0, 0 ] ); // no real sleeping in tests
        return $req;
    }

    private function connectionError(): WP_Error {
        return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to host' );
    }

    private function timeoutError(): WP_Error {
        return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 45000 ms' );
    }

    // ---- classifier ------------------------------------------------------

    public function test_classifier_retries_connection_error_but_not_timeout(): void {
        $req = WoapiRequest::create();
        $this->assertTrue( $this->callMethod( $req, 'isRetryableTransportFailure', [ $this->connectionError() ] ) );
        $this->assertFalse( $this->callMethod( $req, 'isRetryableTransportFailure', [ $this->timeoutError() ] ) );
    }

    public function test_classifier_retries_503_but_not_500_or_200(): void {
        $req = WoapiRequest::create();
        $this->assertTrue( $this->callMethod( $req, 'isRetryableTransportFailure', [ [ 'response' => [ 'code' => 503 ] ] ] ) );
        $this->assertFalse( $this->callMethod( $req, 'isRetryableTransportFailure', [ [ 'response' => [ 'code' => 500 ] ] ] ) );
        $this->assertFalse( $this->callMethod( $req, 'isRetryableTransportFailure', [ [ 'response' => [ 'code' => 200 ] ] ] ) );
    }

    // ---- retry loop ------------------------------------------------------

    public function test_retries_transient_failure_then_returns_success(): void {
        $success = [ 'response' => [ 'code' => 200 ], 'body' => '{"Ok":true}' ];

        Functions\expect( 'wp_remote_request' )
            ->times( 3 )
            ->andReturn( $this->connectionError(), $this->connectionError(), $success );

        $req    = $this->makeRequest( 3 );
        $result = $this->callMethod( $req, 'requestWithRetry', [ [ 'method' => 'POST' ] ] );

        $this->assertSame( $success, $result );
    }

    public function test_does_not_retry_an_ambiguous_timeout(): void {
        $timeout = $this->timeoutError();

        // Called exactly once: a timeout may have reached the POS, so we stop.
        Functions\expect( 'wp_remote_request' )->once()->andReturn( $timeout );

        $req    = $this->makeRequest( 3 );
        $result = $this->callMethod( $req, 'requestWithRetry', [ [ 'method' => 'POST' ] ] );

        $this->assertSame( $timeout, $result );
    }

    public function test_gives_up_after_max_attempts(): void {
        // All three attempts fail transiently; the loop stops at the ceiling.
        Functions\expect( 'wp_remote_request' )
            ->times( 3 )
            ->andReturn( $this->connectionError(), $this->connectionError(), $this->connectionError() );

        $req    = $this->makeRequest( 3 );
        $result = $this->callMethod( $req, 'requestWithRetry', [ [ 'method' => 'POST' ] ] );

        $this->assertTrue( is_wp_error( $result ) );
    }

    public function test_non_submit_request_is_not_retried(): void {
        // maxAttempts === 1 (the default for non-submit calls): a single attempt
        // even for a normally-retryable connection error.
        Functions\expect( 'wp_remote_request' )->once()->andReturn( $this->connectionError() );

        $req    = $this->makeRequest( 1 );
        $result = $this->callMethod( $req, 'requestWithRetry', [ [ 'method' => 'GET' ] ] );

        $this->assertTrue( is_wp_error( $result ) );
    }
}
