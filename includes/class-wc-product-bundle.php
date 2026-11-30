<?php

defined( 'ABSPATH' ) || exit;

/**
 * A bundle product whose displayed unit price is calculated from its components.
 */
class WC_Product_Bundle extends WC_Product {
	public function get_type() {
		return 'bundle';
	}

	/**
	 * @return int[]
	 */
	public function get_component_ids() {
		$ids = get_post_meta( $this->get_id(), '_bundle_product_ids', true );

		if ( ! is_array( $ids ) ) {
			return array();
		}

		$valid_ids = array();

		foreach ( $ids as $id ) {
			if ( ! is_string( $id ) && ! is_int( $id ) ) {
				continue;
			}

			$id = filter_var(
				(string) $id,
				FILTER_VALIDATE_INT,
				array( 'options' => array( 'min_range' => 1 ) )
			);

			if ( false !== $id ) {
				$valid_ids[] = $id;
			}
		}

		return array_values( array_unique( $valid_ids ) );
	}

	/**
	 * @return WC_Product[]
	 */
	public function get_component_products() {
		$products = array();

		foreach ( $this->get_component_ids() as $component_id ) {
			$product = wc_get_product( $component_id );

			if ( $product && WC_Bundles::is_eligible_component( $product ) ) {
				$products[] = $product;
			}
		}

		return $products;
	}

	public function get_price( $context = 'view' ) {
		if ( 'edit' === $context ) {
			return parent::get_price( $context );
		}

		$total = 0;

		foreach ( $this->get_component_products() as $component ) {
			$price = $component->get_price();

			if ( '' !== $price && is_numeric( $price ) ) {
				$total += (float) $price;
			}
		}

		return wc_format_decimal( $total, wc_get_price_decimals() );
	}

	public function is_purchasable() {
		if ( ! parent::is_purchasable() ) {
			return false;
		}

		$components = $this->get_component_products();

		if ( empty( $components ) || count( $components ) !== count( $this->get_component_ids() ) ) {
			return false;
		}

		foreach ( $components as $component ) {
			if ( ! WC_Bundles::is_eligible_component( $component, true ) ) {
				return false;
			}
		}

		return true;
	}
}
