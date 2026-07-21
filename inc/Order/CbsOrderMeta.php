<?php

namespace CBSNorthStar\Order;

/**
 * Single owner of the CBS order meta keys (cbs_orderid, cbs_siteid,
 * cbs_checknumber, cbs_orderFinalized).
 *
 * Reads and writes go through the WC_Order CRUD API (wc_get_order() +
 * update_meta_data()/get_meta() + save()) instead of update_post_meta()/
 * get_post_meta(), so the plugin behaves correctly whether orders live in
 * wp_posts or in the HPOS custom order tables.
 *
 * Values are escaped on write with esc_attr(htmlspecialchars()) purely to
 * preserve the exact behaviour of the previous update_post_meta() call sites.
 */
class CbsOrderMeta {

    public const ORDER_ID        = 'cbs_orderid';
    public const SITE_ID         = 'cbs_siteid';
    public const CHECK_NUMBER    = 'cbs_checknumber';
    public const ORDER_FINALIZED = 'cbs_orderFinalized';

    /**
     * Resolve an order id (or order object) to a WC_Order via wc_get_order(),
     * which is HPOS-aware. Returns null for an invalid id (wc_get_order()
     * returns false), so callers can no-op safely.
     *
     * @param int|\WC_Order $orderId
     * @return \WC_Order|null
     */
    private static function resolve( $orderId ) {
        $order = wc_get_order( $orderId );
        return $order ?: null;
    }

    /**
     * Escape a value the same way the previous update_post_meta() calls did.
     */
    private static function escape( $value ): string {
        return esc_attr( htmlspecialchars( (string) $value ) );
    }

    /**
     * Persist the submission identifiers written after a successful
     * submit/payment: order (check) id, site id and check number.
     *
     * @param int|\WC_Order $orderId
     */
    public static function saveSubmission( $orderId, $checkId, $siteId, $checkNumber ): void {
        $order = self::resolve( $orderId );
        if ( null === $order ) {
            return;
        }
        $order->update_meta_data( self::ORDER_ID, self::escape( $checkId ) );
        $order->update_meta_data( self::SITE_ID, self::escape( $siteId ) );
        $order->update_meta_data( self::CHECK_NUMBER, self::escape( $checkNumber ) );
        $order->save();
    }

    /**
     * Persist the finalized check id.
     *
     * @param int|\WC_Order $orderId
     */
    public static function saveFinalized( $orderId, $checkId ): void {
        $order = self::resolve( $orderId );
        if ( null === $order ) {
            return;
        }
        $order->update_meta_data( self::ORDER_FINALIZED, self::escape( $checkId ) );
        $order->save();
    }

    /**
     * Read accessors — single source of truth for these keys. The current
     * codebase only writes them; these HPOS-safe getters establish the read
     * path for consumers going forward.
     *
     * @param int|\WC_Order $orderId
     */
    public static function getOrderId( $orderId ): string {
        $order = self::resolve( $orderId );
        return $order ? (string) $order->get_meta( self::ORDER_ID ) : '';
    }

    public static function getSiteId( $orderId ): string {
        $order = self::resolve( $orderId );
        return $order ? (string) $order->get_meta( self::SITE_ID ) : '';
    }

    public static function getCheckNumber( $orderId ): string {
        $order = self::resolve( $orderId );
        return $order ? (string) $order->get_meta( self::CHECK_NUMBER ) : '';
    }

    public static function isFinalized( $orderId ): bool {
        $order = self::resolve( $orderId );
        return $order ? '' !== (string) $order->get_meta( self::ORDER_FINALIZED ) : false;
    }
}
