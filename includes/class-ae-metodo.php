<?php
/**
 * Métodos de envío de entrega en punto: «Correos (oficina o CityPaq)», «GLS ParcelShop» y «UPS Access Point». Se añaden
 * a las zonas de envío de WooCommerce como cualquier otro método. El precio es el de la entrega en punto más barata de
 * ese transportista para el carrito (sin IVA; WooCommerce le pone el impuesto si el método está como «Sujeto a impuestos»).
 */

defined( 'ABSPATH' ) || exit;

class AquiEnvia_Metodo {

	public static function iniciar() {
		add_action( 'woocommerce_shipping_init', array( __CLASS__, 'cargar' ) );
		add_filter( 'woocommerce_shipping_methods', function ( $m ) {
			AquiEnvia_Metodo::cargar();
			$m['aquienvia_correos'] = 'AquiEnvia_Metodo_Correos';
			$m['aquienvia_gls']     = 'AquiEnvia_Metodo_Gls';
			$m['aquienvia_ups']     = 'AquiEnvia_Metodo_Ups';
			return $m;
		} );
	}

	public static function cargar() {
		if ( ! class_exists( 'AquiEnvia_Metodo_Punto' ) && class_exists( 'WC_Shipping_Method' ) ) {
			require_once AQUIENVIA_DIR . 'includes/class-ae-metodo-punto.php';
		}
	}

	/** 'correos', 'gls', 'ups' o '' para un id de tarifa («aquienvia_gls:5») o de método («aquienvia_gls»). */
	public static function transportista_de( $id ) {
		$id = (string) $id;
		if ( 0 !== strpos( $id, 'aquienvia_' ) ) {
			return '';
		}
		$t = substr( $id, 10 );
		$t = false !== strpos( $t, ':' ) ? substr( $t, 0, strpos( $t, ':' ) ) : $t;
		return in_array( $t, AquiEnvia_Ajustes::PUNTOS, true ) ? $t : '';
	}
}
