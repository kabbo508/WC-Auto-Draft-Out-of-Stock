<?php
/**
 * Plugin Name: Kabbo WC Auto Draft Out of Stock
 * Description: Automatically changes WooCommerce products from Publish to Draft when they become out of stock, and switches back to Publish when they are in stock or on backorder. Supports variable products by updating the parent product based on variation stock.
 * Version: 1.0.0
 * Author: Sumon Rahman Kabbo
 * Author URI: https://sumonrahmankabbo.com/
 * License: GPLv2 or later
 * Text Domain: kabbo-wc-auto-draft-outofstock
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class Kabbo_WC_Auto_Draft_Out_Of_Stock {

	/**
	 * Boot
	 */
	public static function init() {

		// Simple products stock status changes
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'on_product_stock_status_change' ), 20, 2 );

		// Variation stock status changes, keep parent aligned
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'on_variation_stock_status_change' ), 20, 2 );

		// Safety net on save, catches manual edits
		add_action( 'save_post_product', array( __CLASS__, 'on_save_product' ), 20, 3 );
	}

	/**
	 * Avoid recursion loops
	 */
	private static function lock( $product_id ) {
		static $locks = array();
		$product_id = absint( $product_id );
		if ( ! $product_id ) return false;

		if ( isset( $locks[ $product_id ] ) ) return false;
		$locks[ $product_id ] = true;
		return true;
	}

	private static function unlock( $product_id ) {
		static $locks = array();
		$product_id = absint( $product_id );
		if ( isset( $locks[ $product_id ] ) ) {
			unset( $locks[ $product_id ] );
		}
	}

	/**
	 * Set post status safely
	 */
	private static function set_status( $product_id, $new_status ) {
		$product_id = absint( $product_id );
		if ( ! $product_id ) return;

		$post = get_post( $product_id );
		if ( ! $post || $post->post_type !== 'product' ) return;

		// Only switch publish <-> draft
		if ( $new_status !== 'publish' && $new_status !== 'draft' ) return;

		// Nothing to do
		if ( $post->post_status === $new_status ) return;

		// Lock to prevent loops
		if ( ! self::lock( $product_id ) ) return;

		// Update
		wp_update_post( array(
			'ID'          => $product_id,
			'post_status' => $new_status,
		) );

		self::unlock( $product_id );
	}

	/**
	 * Simple product stock status change
	 */
	public static function on_product_stock_status_change( $product_id, $stock_status ) {
		if ( is_admin() && defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;

		$stock_status = (string) $stock_status;

		if ( $stock_status === 'outofstock' ) {
			self::set_status( $product_id, 'draft' );
		} else {
			// instock or onbackorder
			self::set_status( $product_id, 'publish' );
		}
	}

	/**
	 * Variation stock status change, align parent status
	 */
	public static function on_variation_stock_status_change( $variation_id, $stock_status ) {
		$variation_id = absint( $variation_id );
		if ( ! $variation_id ) return;

		$parent_id = wp_get_post_parent_id( $variation_id );
		if ( ! $parent_id ) return;

		self::sync_variable_parent_status( $parent_id );
	}

	/**
	 * Safety net on product save
	 */
	public static function on_save_product( $post_id, $post, $update ) {
		$post_id = absint( $post_id );
		if ( ! $post_id ) return;

		if ( wp_is_post_revision( $post_id ) ) return;
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
		if ( ! current_user_can( 'edit_post', $post_id ) ) return;

		// If variable, do parent sync
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
		if ( $product && $product->is_type( 'variable' ) ) {
			self::sync_variable_parent_status( $post_id );
			return;
		}

		// Simple product, align with _stock_status
		$stock_status = get_post_meta( $post_id, '_stock_status', true );
		if ( $stock_status === 'outofstock' ) {
			self::set_status( $post_id, 'draft' );
		} elseif ( $stock_status ) {
			self::set_status( $post_id, 'publish' );
		}
	}

	/**
	 * For variable products: publish parent if any variation is instock or onbackorder, otherwise draft it.
	 * Memory-safe: pulls only IDs, then checks a small meta value per variation.
	 */
	private static function sync_variable_parent_status( $parent_id ) {
		$parent_id = absint( $parent_id );
		if ( ! $parent_id ) return;

		$variation_ids = get_posts( array(
			'post_type'      => 'product_variation',
			'post_parent'    => $parent_id,
			'fields'         => 'ids',
			'posts_per_page' => -1,
			'post_status'    => array( 'publish', 'private' ),
			'no_found_rows'  => true,
		) );

		if ( empty( $variation_ids ) ) {
			// No variations found, fall back to parent meta
			$stock_status = get_post_meta( $parent_id, '_stock_status', true );
			if ( $stock_status === 'outofstock' ) self::set_status( $parent_id, 'draft' );
			elseif ( $stock_status ) self::set_status( $parent_id, 'publish' );
			return;
		}

		$has_available = false;

		foreach ( $variation_ids as $vid ) {
			$s = get_post_meta( (int) $vid, '_stock_status', true );
			if ( $s && $s !== 'outofstock' ) {
				$has_available = true;
				break;
			}
		}

		if ( $has_available ) {
			self::set_status( $parent_id, 'publish' );
		} else {
			self::set_status( $parent_id, 'draft' );
		}
	}

	/**
	 * On activation, optionally sync all products once.
	 * Runs in small batches to avoid memory issues.
	 */
	public static function activate() {
		update_option( 'kabbo_wc_ad_oos_sync_offset', 0, false );
		update_option( 'kabbo_wc_ad_oos_sync_done', 0, false );
	}

	public static function deactivate() {
		// no-op
	}

	/**
	 * Background-like sync that runs only in admin page loads, in small chunks.
	 * This is optional but useful right after activating, to align existing products.
	 */
	public static function maybe_batch_sync() {
		if ( ! is_admin() ) return;
		if ( ! current_user_can( 'manage_woocommerce' ) ) return;

		if ( get_option( 'kabbo_wc_ad_oos_sync_done' ) ) return;

		$offset = absint( get_option( 'kabbo_wc_ad_oos_sync_offset', 0 ) );
		$limit  = 40;

		$ids = get_posts( array(
			'post_type'      => 'product',
			'post_status'    => array( 'publish', 'draft' ),
			'fields'         => 'ids',
			'posts_per_page' => $limit,
			'offset'         => $offset,
			'no_found_rows'  => true,
		) );

		if ( empty( $ids ) ) {
			update_option( 'kabbo_wc_ad_oos_sync_done', 1, false );
			return;
		}

		foreach ( $ids as $pid ) {
			$pid = (int) $pid;

			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
			if ( $product && $product->is_type( 'variable' ) ) {
				self::sync_variable_parent_status( $pid );
			} else {
				$stock_status = get_post_meta( $pid, '_stock_status', true );
				if ( $stock_status === 'outofstock' ) self::set_status( $pid, 'draft' );
				elseif ( $stock_status ) self::set_status( $pid, 'publish' );
			}
		}

		update_option( 'kabbo_wc_ad_oos_sync_offset', $offset + $limit, false );
	}
}

Kabbo_WC_Auto_Draft_Out_Of_Stock::init();
add_action( 'admin_init', array( 'Kabbo_WC_Auto_Draft_Out_Of_Stock', 'maybe_batch_sync' ) );

register_activation_hook( __FILE__, array( 'Kabbo_WC_Auto_Draft_Out_Of_Stock', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Kabbo_WC_Auto_Draft_Out_Of_Stock', 'deactivate' ) );
