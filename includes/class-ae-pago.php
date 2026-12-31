<?php
/**
 * Entrega en punto en el pago de la tienda: el selector de puntos (lista y mapa) debajo del método de punto elegido, en
 * el pago clásico (woocommerce_after_shipping_rate) y en el de bloques (assets/js/puntos-bloques.js), el punto guardado
 * en la sesión y después en el pedido (meta _aquienvia_punto), y no dejar terminar el pedido sin punto.
 * También enseña al cliente el punto y el seguimiento en su cuenta y en los correos.
 */

defined( 'ABSPATH' ) || exit;

class AquiEnvia_Pago {

	const SESION = 'aquienvia_punto';

	public static function iniciar() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'scripts' ) );
		add_action( 'woocommerce_after_shipping_rate', array( __CLASS__, 'selector_clasico' ), 10, 2 );
		add_action( 'wc_ajax_aquienvia_puntos', array( __CLASS__, 'ajax_puntos' ) );
		// Pago clásico
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validar_clasico' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'guardar_clasico' ), 10, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'despues_del_pedido' ), 10, 1 );
		// Pago de bloques (Store API)
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'guardar_bloques' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'despues_del_pedido' ), 10, 1 );
		// Lo que ve el cliente
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'en_la_cuenta' ), 10, 1 );
		add_action( 'woocommerce_email_order_meta', array( __CLASS__, 'en_el_correo' ), 20, 3 );
	}

	/* ---------------------------------------------------------------- scripts */

	public static function scripts() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() ) {
			return;
		}
		$mapa = (bool) AquiEnvia_Ajustes::get( 'mapa' );
		$deps = array();
		if ( $mapa ) {
			wp_enqueue_style( 'aquienvia-leaflet', AQUIENVIA_URL . 'assets/leaflet/leaflet.css', array(), '1.9.4' );
			wp_enqueue_script( 'aquienvia-leaflet', AQUIENVIA_URL . 'assets/leaflet/leaflet.js', array(), '1.9.4', true );
			$deps[] = 'aquienvia-leaflet';
		}
		wp_enqueue_style( 'aquienvia-puntos', AQUIENVIA_URL . 'assets/css/puntos.css', array(), AQUIENVIA_VERSION );
		wp_enqueue_script( 'aquienvia-puntos', AQUIENVIA_URL . 'assets/js/puntos.js', $deps, AQUIENVIA_VERSION, true );
		wp_localize_script( 'aquienvia-puntos', 'aquienviaPuntos', array(
			'url'    => WC_AJAX::get_endpoint( 'aquienvia_puntos' ),
			'nonce'  => wp_create_nonce( 'aquienvia-puntos' ),
			'mapa'   => $mapa ? 1 : 0,
			'textos' => array(
				'cargando'   => __( 'Buscando puntos cerca de tu dirección…', 'aquienvia' ),
				'elige'      => __( 'Elige dónde quieres recoger tu pedido:', 'aquienvia' ),
				'elegido'    => __( 'Recogerás tu pedido en:', 'aquienvia' ),
				'sin_puntos' => __( 'No hay puntos cerca de tu dirección. Elige otro método de envío.', 'aquienvia' ),
				'error'      => __( 'Ahora mismo no podemos enseñar los puntos. Inténtalo de nuevo en unos minutos.', 'aquienvia' ),
				'km'         => __( 'km', 'aquienvia' ),
				'dias'       => array( '', __( 'Lunes', 'aquienvia' ), __( 'Martes', 'aquienvia' ), __( 'Miércoles', 'aquienvia' ), __( 'Jueves', 'aquienvia' ), __( 'Viernes', 'aquienvia' ), __( 'Sábado', 'aquienvia' ), __( 'Domingo', 'aquienvia' ) ),
				'cerrado'    => __( 'Cerrado', 'aquienvia' ),
				'horario'    => __( 'Horario', 'aquienvia' ),
			),
		) );
		if ( wp_script_is( 'wc-blocks-checkout', 'registered' ) && has_block( 'woocommerce/checkout', (int) wc_get_page_id( 'checkout' ) ) ) {
			wp_enqueue_script( 'aquienvia-puntos-bloques', AQUIENVIA_URL . 'assets/js/puntos-bloques.js', array( 'aquienvia-puntos', 'wp-plugins', 'wp-element', 'wp-data', 'wc-blocks-checkout' ), AQUIENVIA_VERSION, true );
		}
	}

	/* ---------------------------------------------------------------- pago clásico */

	public static function selector_clasico( $metodo, $indice ) {
		$tr = AquiEnvia_Metodo::transportista_de( $metodo->get_id() );
		if ( '' === $tr || ! WC()->session ) {
			return;
		}
		$elegidos = (array) WC()->session->get( 'chosen_shipping_methods' );
		if ( ! isset( $elegidos[ $indice ] ) || $elegidos[ $indice ] !== $metodo->get_id() ) {
			return;
		}
		echo '<div class="aquienvia-puntos" data-transportista="' . esc_attr( $tr ) . '"><div class="ae-puntos-contenido"></div></div>';
	}

	/** El punto guardado en la sesión para ese transportista, o null. */
	private static function punto_sesion( $tr ) {
		$p = WC()->session ? WC()->session->get( self::SESION ) : null;
		return is_array( $p ) && isset( $p['transportista'] ) && $p['transportista'] === $tr && ! empty( $p['id'] ) ? $p : null;
	}

	/** Lista de puntos para la dirección del carrito (action=lista) o elegir uno (action=elegir). */
	public static function ajax_puntos() {
		if ( ! check_ajax_referer( 'aquienvia-puntos', 'nonce', false ) ) {
			wp_send_json( array( 'ok' => false, 'error' => 'nonce' ), 403 );
		}
		$tr = isset( $_REQUEST['transportista'] ) ? sanitize_key( wp_unslash( $_REQUEST['transportista'] ) ) : '';
		if ( ! in_array( $tr, AquiEnvia_Ajustes::PUNTOS, true ) || ! WC()->customer ) {
			wp_send_json( array( 'ok' => false, 'error' => 'transportista' ) );
		}
		$pais = WC()->customer->get_shipping_country() ? WC()->customer->get_shipping_country() : WC()->customer->get_billing_country();
		$cp   = WC()->customer->get_shipping_postcode() ? WC()->customer->get_shipping_postcode() : WC()->customer->get_billing_postcode();
		if ( '' === trim( (string) $cp ) ) {
			wp_send_json( array( 'ok' => false, 'error' => 'cp' ) );
		}
		$r = ( new AquiEnvia_Envios() )->puntos( $tr, strtoupper( (string) $pais ), trim( (string) $cp ) );
		if ( empty( $r['ok'] ) ) {
			wp_send_json( array( 'ok' => false, 'error' => $r['error'] ) );
		}
		$puntos = (array) $r['datos']['puntos'];
		if ( isset( $_REQUEST['accion'] ) && 'elegir' === $_REQUEST['accion'] ) {
			$id = isset( $_REQUEST['punto'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['punto'] ) ) : '';
			foreach ( $puntos as $p ) {
				if ( (string) $p['id'] === $id ) {
					WC()->session->set( self::SESION, array_merge( $p, array( 'transportista' => $tr ) ) );
					wp_send_json( array( 'ok' => true, 'punto' => $p ) );
				}
			}
			wp_send_json( array( 'ok' => false, 'error' => 'punto' ) );
		}
		$s = self::punto_sesion( $tr );
		wp_send_json( array( 'ok' => true, 'puntos' => $puntos, 'elegido' => $s ? (string) $s['id'] : '' ) );
	}

	public static function validar_clasico( $data, $errors ) {
		foreach ( (array) ( isset( $data['shipping_method'] ) ? $data['shipping_method'] : array() ) as $m ) {
			$tr = AquiEnvia_Metodo::transportista_de( $m );
			if ( '' !== $tr && ! self::punto_sesion( $tr ) ) {
				$errors->add( 'aquienvia_sin_punto', __( 'Elige el punto donde quieres recoger tu pedido.', 'aquienvia' ) );
				return;
			}
		}
	}

	public static function guardar_clasico( $order, $data ) {
		$tr = AquiEnvia_Ajustes::punto_de_pedido( $order );
		$p  = '' !== $tr ? self::punto_sesion( $tr ) : null;
		if ( $p ) {
			$order->update_meta_data( '_aquienvia_punto', $p );
		}
	}

	/* ---------------------------------------------------------------- pago de bloques */

	public static function guardar_bloques( $order ) {
		$tr = AquiEnvia_Ajustes::punto_de_pedido( $order );
		if ( '' === $tr ) {
			return;
		}
		$p = self::punto_sesion( $tr );
		if ( ! $p ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'aquienvia_sin_punto', esc_html__( 'Elige el punto donde quieres recoger tu pedido.', 'aquienvia' ), 400 );
		}
		$order->update_meta_data( '_aquienvia_punto', $p );
	}

	/** Pedido hecho: se olvida el punto de la sesión; si va a un punto y no lo tiene, se marca. */
	public static function despues_del_pedido( $order ) {
		$order = is_object( $order ) ? $order : wc_get_order( $order );
		if ( WC()->session ) {
			WC()->session->set( self::SESION, null );
		}
		if ( $order && '' !== AquiEnvia_Ajustes::punto_de_pedido( $order ) && ! AquiEnvia_Envios::punto_pedido( $order ) ) {
			AquiEnvia_Ajustes::avisar( $order, 'sin_punto', __( 'El pedido va a un punto de entrega pero el comprador no eligió ninguno. Elige uno en el pedido antes de crear el envío.', 'aquienvia' ) );
		}
	}

	/* ---------------------------------------------------------------- lo que ve el cliente */

	private static function datos_cliente( WC_Order $order ) {
		$p   = AquiEnvia_Envios::punto_pedido( $order );
		$seg = (string) $order->get_meta( '_aquienvia_seguimiento' );
		return array( 'punto' => $p && '' !== AquiEnvia_Ajustes::punto_de_pedido( $order ) ? $p['datos'] : null, 'seguimiento' => $seg, 'enlace' => (string) $order->get_meta( '_aquienvia_enlace' ), 'transportista' => (string) $order->get_meta( '_aquienvia_transportista' ) );
	}

	public static function en_la_cuenta( $order ) {
		$d = self::datos_cliente( $order );
		if ( ! $d['punto'] && '' === $d['seguimiento'] ) {
			return;
		}
		echo '<section class="woocommerce-aquienvia">';
		if ( $d['punto'] ) {
			echo '<h2>' . esc_html__( 'Punto de recogida', 'aquienvia' ) . '</h2><p><strong>' . esc_html( $d['punto']['nombre'] ) . '</strong><br>' . esc_html( $d['punto']['direccion'] ) . '<br>' . esc_html( $d['punto']['cp'] . ' ' . $d['punto']['poblacion'] ) . '</p>';
		}
		if ( '' !== $d['seguimiento'] ) {
			echo '<h2>' . esc_html__( 'Seguimiento', 'aquienvia' ) . '</h2><p>' . esc_html( $d['transportista'] ) . ' · ' . ( '' !== $d['enlace'] ? '<a href="' . esc_url( $d['enlace'] ) . '" target="_blank" rel="noopener">' . esc_html( $d['seguimiento'] ) . '</a>' : esc_html( $d['seguimiento'] ) ) . '</p>';
		}
		echo '</section>';
	}

	public static function en_el_correo( $order, $para_admin, $texto_plano ) {
		$d = self::datos_cliente( $order );
		if ( ! $d['punto'] && '' === $d['seguimiento'] ) {
			return;
		}
		if ( $texto_plano ) {
			if ( $d['punto'] ) {
				echo "\n" . esc_html__( 'Punto de recogida', 'aquienvia' ) . ': ' . esc_html( $d['punto']['nombre'] . ', ' . $d['punto']['direccion'] . ', ' . $d['punto']['cp'] . ' ' . $d['punto']['poblacion'] ) . "\n";
			}
			if ( '' !== $d['seguimiento'] ) {
				echo esc_html__( 'Seguimiento', 'aquienvia' ) . ': ' . esc_html( $d['transportista'] . ' ' . $d['seguimiento'] . ( '' !== $d['enlace'] ? ' ' . $d['enlace'] : '' ) ) . "\n";
			}
			return;
		}
		self::en_la_cuenta( $order );
	}
}
