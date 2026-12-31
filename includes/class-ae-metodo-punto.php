<?php
/**
 * Los tres métodos de envío de entrega en punto (los carga AquiEnvia_Metodo::cargar cuando WooCommerce ya tiene WC_Shipping_Method).
 */

defined( 'ABSPATH' ) || exit;

abstract class AquiEnvia_Metodo_Punto extends WC_Shipping_Method {

	/** 'correos', 'gls' o 'ups' */
	protected $transportista = '';

	public function __construct( $instance_id = 0 ) {
		parent::__construct( $instance_id );
		$this->id                 = 'aquienvia_' . $this->transportista;
		$this->method_title       = $this->titulo_por_defecto();
		$this->method_description = __( 'Entrega en un punto de recogida con AquiEnvia. El precio es el de AquiEnvia para cada carrito (sin IVA) y el comprador elige el punto en una lista y en un mapa.', 'aquienvia' );
		$this->supports           = array( 'shipping-zones', 'instance-settings', 'instance-settings-modal' );
		$this->instance_form_fields = array(
			'title'      => array(
				'title'   => __( 'Nombre en el pago', 'aquienvia' ),
				'type'    => 'text',
				'default' => $this->titulo_por_defecto(),
			),
			'tax_status' => array(
				'title'   => __( 'Impuestos', 'aquienvia' ),
				'type'    => 'select',
				'default' => 'taxable',
				'options' => array( 'taxable' => __( 'Sujeto a impuestos', 'aquienvia' ), 'none' => _x( 'Ninguno', 'Tax status', 'aquienvia' ) ),
			),
		);
		$this->init_settings();
		$this->title      = $this->get_option( 'title', $this->titulo_por_defecto() );
		$this->tax_status = $this->get_option( 'tax_status', 'taxable' );
		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	abstract protected function titulo_por_defecto();

	public function calculate_shipping( $package = array() ) {
		if ( '' === (string) AquiEnvia_Ajustes::get( 'token' ) ) {
			return;
		}
		$pais = isset( $package['destination']['country'] ) ? strtoupper( (string) $package['destination']['country'] ) : '';
		$cp   = isset( $package['destination']['postcode'] ) ? trim( (string) $package['destination']['postcode'] ) : '';
		if ( '' === $pais || '' === $cp ) {
			return;
		}
		$e = new AquiEnvia_Envios();
		$r = $e->cotizar_pago( array( 'pais' => $pais, 'cp' => $cp ), $e->paquete( $e->lineas_paquete( $package ) ) );
		if ( empty( $r['ok'] ) ) {
			return;
		}
		$el = $e->elegir( (array) $r['datos']['ofertas'], 0, 0, $this->transportista );
		if ( ! $el['oferta'] ) {
			return;
		}
		$this->add_rate( array(
			'id'        => $this->get_rate_id(),
			'label'     => $this->title,
			'cost'      => (float) $el['oferta']['base'],
			'package'   => $package,
			'meta_data' => array( '_aquienvia_transportista' => $this->transportista ),
		) );
	}
}

class AquiEnvia_Metodo_Correos extends AquiEnvia_Metodo_Punto {
	protected $transportista = 'correos';
	protected function titulo_por_defecto() {
		return __( 'Correos: recogida en oficina o CityPaq', 'aquienvia' );
	}
}

class AquiEnvia_Metodo_Gls extends AquiEnvia_Metodo_Punto {
	protected $transportista = 'gls';
	protected function titulo_por_defecto() {
		return __( 'GLS ParcelShop: recogida en tienda', 'aquienvia' );
	}
}

class AquiEnvia_Metodo_Ups extends AquiEnvia_Metodo_Punto {
	protected $transportista = 'ups';
	protected function titulo_por_defecto() {
		return __( 'UPS Access Point: recogida en punto', 'aquienvia' );
	}
}
