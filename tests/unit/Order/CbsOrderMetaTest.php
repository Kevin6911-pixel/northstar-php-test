<?php

namespace CBSNorthStar\Tests\Order;

use Brain\Monkey\Functions;
use CBSNorthStar\Order\CbsOrderMeta;
use CBSNorthStar\Tests\TestCase;
use Mockery;

/**
 * Unit tests for CbsOrderMeta.
 *
 * Verifies the CBS order meta keys are written/read through the WC_Order CRUD
 * API. wc_get_order() and esc_attr() are faked with Brain Monkey; the WC_Order
 * itself is a Mockery double whose CRUD calls are asserted.
 */
final class CbsOrderMetaTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        // esc_attr() is not under test here; pass the value straight through so
        // assertions compare against the raw input (htmlspecialchars() is a
        // native PHP function and needs no stubbing).
        Functions\when( 'esc_attr' )->returnArg();
    }

    public function test_save_submission_writes_the_three_keys_through_crud_and_saves(): void {
        $order = Mockery::mock( 'WC_Order' );
        $order->shouldReceive( 'update_meta_data' )->once()->with( 'cbs_orderid', 'CHK-1' );
        $order->shouldReceive( 'update_meta_data' )->once()->with( 'cbs_siteid', 'site-9' );
        $order->shouldReceive( 'update_meta_data' )->once()->with( 'cbs_checknumber', '4242' );
        $order->shouldReceive( 'save' )->once();

        Functions\when( 'wc_get_order' )->justReturn( $order );

        CbsOrderMeta::saveSubmission( 123, 'CHK-1', 'site-9', '4242' );
    }

    public function test_save_finalized_writes_the_finalized_key_and_saves(): void {
        $order = Mockery::mock( 'WC_Order' );
        $order->shouldReceive( 'update_meta_data' )->once()->with( 'cbs_orderFinalized', 'CHK-1' );
        $order->shouldReceive( 'save' )->once();

        Functions\when( 'wc_get_order' )->justReturn( $order );

        CbsOrderMeta::saveFinalized( 123, 'CHK-1' );
    }

    public function test_save_submission_is_a_no_op_when_order_is_not_found(): void {
        // wc_get_order() returns false for an invalid id; nothing should be written.
        Functions\when( 'wc_get_order' )->justReturn( false );

        CbsOrderMeta::saveSubmission( 999, 'X', 'Y', 'Z' );

        $this->addToAssertionCount( 1 );
    }

    public function test_get_order_id_reads_through_the_crud_api(): void {
        $order = Mockery::mock( 'WC_Order' );
        $order->shouldReceive( 'get_meta' )->once()->with( 'cbs_orderid' )->andReturn( 'CHK-77' );

        Functions\when( 'wc_get_order' )->justReturn( $order );

        $this->assertSame( 'CHK-77', CbsOrderMeta::getOrderId( 123 ) );
    }

    public function test_is_finalized_reflects_presence_of_the_finalized_meta(): void {
        $order = Mockery::mock( 'WC_Order' );
        $order->shouldReceive( 'get_meta' )->once()->with( 'cbs_orderFinalized' )->andReturn( 'CHK-1' );

        Functions\when( 'wc_get_order' )->justReturn( $order );

        $this->assertTrue( CbsOrderMeta::isFinalized( 123 ) );
    }
}
