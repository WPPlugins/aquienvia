<?php
/**
 * Los envíos de los pedidos con la API de AquiEnvia: cotizar, elegir la oferta (a mano o con las reglas), crear,
 * guardar, poner el seguimiento en el pedido, consultar el estado, cancelar y bajar etiquetas. Es la misma lógica que el
 * módulo de PrestaShop (classes/AquienviaEnvios.php): el plugin no calcula precios ni plazos, todo sale de la API.
 */

defined( 'ABSPATH' ) || exit;

class AquiEnvia_Envios {

	/** Envíos por PDF: el máximo de POST /v1/etiquetas. */
	const MAX_ETIQUETAS = 100;

	private $c;
	private $api;

	public function __construct( $idioma = null, $timeout = 25 ) {
		$this->c   = AquiEnvia_Ajustes::todos();
		$this->api = new AquiEnvia_Api( null, null, $idioma, $timeout );
	}

	public function api() {
		return $this->api;
	}

	/* ================================================================ paquete, origen y destino */

	/**
	 * Peso (kg) y medidas (cm): la suma del peso de los productos y, si es un solo producto con medidas, las suyas;
	 * si no, las del paquete por defecto. Sin peso, el del paquete por defecto.
	 *
	 * @param array $lineas array( array( 'peso' => por unidad, 'cantidad', 'largo', 'ancho', 'alto', 'nombre' ) ) en unidades de la tienda
	 */
	public function paquete( array $lineas ) {
		$p        = $this->c['paquete'];
		$peso     = 0;
		$unidades = 0;
		foreach ( $lineas as $l ) {
			$peso     += AquiEnvia_Ajustes::kg( $l['peso'] ) * max( 1, (int) $l['cantidad'] );
			$unidades += max( 1, (int) $l['cantidad'] );
		}
		$r = array( 'peso' => $peso > 0 ? round( $peso, 3 ) : (float) $p['peso'], 'largo' => (float) $p['largo'], 'ancho' => (float) $p['ancho'], 'alto' => (float) $p['alto'] );
		if ( ! empty( $this->c['medidas_producto'] ) && 1 === count( $lineas ) && 1 === $unidades ) {
			$m = array( AquiEnvia_Ajustes::cm( $lineas[0]['largo'] ), AquiEnvia_Ajustes::cm( $lineas[0]['ancho'] ), AquiEnvia_Ajustes::cm( $lineas[0]['alto'] ) );
			if ( min( $m ) > 0 ) {
				rsort( $m );
				$r['largo'] = round( $m[0], 1 );
				$r['ancho'] = round( $m[1], 1 );
				$r['alto']  = round( $m[2], 1 );
			}
		}
		return $r;
	}

	private static function linea( $producto, $cantidad, $nombre ) {
		return array(
			'peso'     => $producto ? (float) $producto->get_weight() : 0,
			'cantidad' => (int) $cantidad,
			'largo'    => $producto ? (float) $producto->get_length() : 0,
			'ancho'    => $producto ? (float) $producto->get_width() : 0,
			'alto'     => $producto ? (float) $producto->get_height() : 0,
			'nombre'   => (string) $nombre,
		);
	}

	public function lineas_pedido( WC_Order $order ) {
		$lineas = array();
		foreach ( $order->get_items() as $item ) {
			$p = $item->get_product();
			if ( $p && $p->is_virtual() ) {
				continue;
			}
			$lineas[] = self::linea( $p, $item->get_quantity(), $item->get_name() );
		}
		return $lineas;
	}

	/** Las líneas de un paquete del carrito (calculate_shipping de los métodos de punto). */
	public function lineas_paquete( array $package ) {
		$lineas = array();
		foreach ( (array) $package['contents'] as $c ) {
			$p = isset( $c['data'] ) ? $c['data'] : null;
			if ( $p && $p->is_virtual() ) {
				continue;
			}
			$lineas[] = self::linea( $p, isset( $c['quantity'] ) ? $c['quantity'] : 1, $p ? $p->get_name() : '' );
		}
		return $lineas;
	}

	public function origen() {
		return array( 'pais' => strtoupper( (string) $this->c['remitente']['pais'] ), 'cp' => trim( (string) $this->c['remitente']['cp'] ) );
	}

	public static function destino( WC_Order $order ) {
		$pais = $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country();
		$cp   = $order->get_shipping_postcode() ? $order->get_shipping_postcode() : $order->get_billing_postcode();
		return array( 'pais' => strtoupper( (string) $pais ), 'cp' => trim( (string) $cp ) );
	}

	/** La zona de envío de WooCommerce de la dirección del pedido (para las reglas). */
	public static function zona( WC_Order $order ) {
		$d    = self::destino( $order );
		$zona = WC_Shipping_Zones::get_zone_matching_package( array( 'destination' => array( 'country' => $d['pais'], 'state' => $order->get_shipping_state() ? $order->get_shipping_state() : $order->get_billing_state(), 'postcode' => $d['cp'] ) ) );
		return $zona ? (int) $zona->get_id() : 0;
	}

	/* ================================================================ cotizar y elegir */

	/** POST /v1/cotizar. Con $cache (segundos) se guarda la respuesta: el pago de la tienda pregunta lo mismo muchas veces. */
	public function cotizar( array $destino, array $paquete, $cache = 0 ) {
		$cuerpo = array( 'origen' => $this->origen(), 'destino' => $destino, 'peso' => (float) $paquete['peso'], 'largo' => (float) $paquete['largo'], 'ancho' => (float) $paquete['ancho'], 'alto' => (float) $paquete['alto'] );
		$clave  = 'aquienvia_cot_' . md5( wp_json_encode( $cuerpo ) . '|' . $this->c['token'] );
		if ( $cache > 0 ) {
			$g = get_transient( $clave );
			if ( is_array( $g ) ) {
				return $g;
			}
		}
		$r = $this->api->post( 'cotizar', $cuerpo );
		if ( $r['ok'] && $cache > 0 ) {
			set_transient( $clave, $r, $cache );
		}
		return $r;
	}

	/**
	 * cotizar para el pago de la tienda: poco tiempo de espera (si la API tarda, el método no sale y el pago sigue), la
	 * respuesta guardada media hora y, si falla, el fallo dos minutos (para no esperar en cada carga de la página).
	 */
	public function cotizar_pago( array $destino, array $paquete ) {
		$clave = 'aquienvia_fallo_' . md5( wp_json_encode( array( $destino, $paquete ) ) );
		if ( get_transient( $clave ) ) {
			return array( 'ok' => false, 'datos' => array() );
		}
		$api       = $this->api;
		$this->api = new AquiEnvia_Api( null, null, null, 6 );
		$r         = $this->cotizar( $destino, $paquete, 1800 );
		$this->api = $api;
		if ( ! $r['ok'] ) {
			set_transient( $clave, 1, 120 );
		}
		return $r;
	}

	/**
	 * La oferta que toca con las reglas. array( 'oferta' => array|null, 'motivo' => texto si no hay ).
	 *  - Con entrega en punto (el comprador eligió un punto en el pago): la más barata de ese transportista en punto.
	 *  - Si no, entrega en domicilio, con la primera regla que encaje por zona y peso, o la de por defecto.
	 */
	public function elegir( array $ofertas, $zona, $peso, $punto = '' ) {
		$recogida = (string) $this->c['recogida'];
		$validas  = array();
		foreach ( $ofertas as $o ) {
			if ( 'cualquiera' !== $recogida && (string) $o['recogida'] !== $recogida ) {
				continue;
			}
			if ( '' !== $punto ) {
				if ( 'punto' === (string) $o['entrega'] && AquiEnvia_Ajustes::oferta_de( $o, $punto ) ) {
					$validas[] = $o;
				}
			} elseif ( 'domicilio' === (string) $o['entrega'] ) {
				$validas[] = $o;
			}
		}
		if ( ! $validas ) {
			return array(
				'oferta' => null,
				/* translators: %s: Correos, GLS o UPS */
				'motivo' => '' !== $punto ? sprintf( __( 'AquiEnvia no tiene ahora entrega en punto de %s para este envío.', 'aquienvia' ), AquiEnvia_Ajustes::nombre_transportista( $punto ) )
					: __( 'No hay ofertas de entrega a domicilio para este envío con la recogida configurada.', 'aquienvia' ),
			);
		}
		if ( '' !== $punto ) {
			return array( 'oferta' => self::mas_barata( $validas ), 'motivo' => '' );
		}
		$regla = null;
		foreach ( (array) $this->c['reglas'] as $r ) {
			if ( (int) $r['zona'] > 0 && (int) $r['zona'] !== (int) $zona ) {
				continue;
			}
			if ( (float) $r['peso_hasta'] > 0 && (float) $peso > (float) $r['peso_hasta'] ) {
				continue;
			}
			$regla = $r;
			break;
		}
		$criterio = $regla ? (string) $regla['criterio'] : (string) $this->c['regla_defecto'];
		if ( 'manual' === $criterio ) {
			return array( 'oferta' => null, 'motivo' => __( 'La regla de esta zona dice que el envío se elige a mano.', 'aquienvia' ) );
		}
		if ( 'rapido' === $criterio ) {
			return array( 'oferta' => self::mas_rapida( $validas ), 'motivo' => '' );
		}
		if ( 'servicio' === $criterio ) {
			$quiero = strtolower( trim( (string) $regla['servicio'] ) );
			foreach ( $validas as $o ) {
				if ( strtolower( $o['transportista'] . ' · ' . $o['servicio'] ) === $quiero ) {
					return array( 'oferta' => $o, 'motivo' => '' );
				}
			}
			/* translators: %s: transportista · servicio */
			return array( 'oferta' => null, 'motivo' => sprintf( __( 'La regla pide «%s» y AquiEnvia no lo ofrece para este envío (destino, peso o medidas).', 'aquienvia' ), (string) $regla['servicio'] ) );
		}
		return array( 'oferta' => self::mas_barata( $validas ), 'motivo' => '' );
	}

	public static function mas_barata( array $ofertas ) {
		usort( $ofertas, function ( $a, $b ) {
			if ( (float) $a['total'] == (float) $b['total'] ) {
				return strcmp( (string) $a['entrega_hasta'], (string) $b['entrega_hasta'] );
			}
			return (float) $a['total'] < (float) $b['total'] ? -1 : 1;
		} );
		return $ofertas[0];
	}

	public static function mas_rapida( array $ofertas ) {
		usort( $ofertas, function ( $a, $b ) {
			$x = strcmp( (string) $a['entrega_hasta'], (string) $b['entrega_hasta'] );
			if ( 0 === $x ) {
				$x = strcmp( (string) $a['entrega_desde'], (string) $b['entrega_desde'] );
			}
			if ( 0 !== $x ) {
				return $x;
			}
			return (float) $a['total'] == (float) $b['total'] ? 0 : ( (float) $a['total'] < (float) $b['total'] ? -1 : 1 );
		} );
		return $ofertas[0];
	}

	/* ================================================================ puntos de entrega */

	/** GET /v1/puntos, guardado una hora (por transportista, país, cp y paquetes). */
	public function puntos( $transportista, $pais, $cp, $bultos = 1 ) {
		$consulta = array( 'pais' => $pais, 'cp' => $cp, 'transportista' => $transportista );
		if ( (int) $bultos > 1 ) {
			$consulta['bultos'] = (int) $bultos;
		}
		$clave = 'aquienvia_pun_' . md5( wp_json_encode( $consulta ) . '|' . $this->c['token'] );
		$g     = get_transient( $clave );
		if ( is_array( $g ) ) {
			return $g;
		}
		$r = $this->api->get( 'puntos', $consulta );
		if ( $r['ok'] ) {
			set_transient( $clave, $r, HOUR_IN_SECONDS );
		}
		return $r;
	}

	/** El punto que eligió el comprador (meta _aquienvia_punto): array( 'transportista', 'id', 'datos' ) o null. */
	public static function punto_pedido( WC_Order $order ) {
		$p = $order->get_meta( '_aquienvia_punto' );
		if ( ! is_array( $p ) || empty( $p['id'] ) ) {
			return null;
		}
		return array( 'transportista' => (string) $p['transportista'], 'id' => (string) $p['id'], 'datos' => $p );
	}

	public static function guardar_punto( WC_Order $order, $transportista, array $punto ) {
		$punto['transportista'] = $transportista;
		$order->update_meta_data( '_aquienvia_punto', $punto );
		$order->save();
	}

	/* ================================================================ envíos guardados */

	public static function envio_activo( $id_order ) {
		global $wpdb;
		$f = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id_order = %d AND estado NOT IN ('cancelado', 'sin_etiqueta') ORDER BY id DESC LIMIT 1", AquiEnvia_Ajustes::tabla(), $id_order ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia del plugin, sin cache de objetos que valga aqui
		return $f ? $f : null;
	}

	public static function envios_pedido( $id_order ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id_order = %d ORDER BY id DESC', AquiEnvia_Ajustes::tabla(), $id_order ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia del plugin, sin cache de objetos que valga aqui
	}

	public static function envio( $id ) {
		global $wpdb;
		$f = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', AquiEnvia_Ajustes::tabla(), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia del plugin, sin cache de objetos que valga aqui
		return $f ? $f : null;
	}

	/* ================================================================ crear */

	/** Datos para la caja del pedido: paquete, destino, punto del comprador y ofertas, con la de la regla marcada. */
	public function opciones( WC_Order $order, array $paquete = array() ) {
		$paq      = $paquete ? $paquete : $this->paquete( $this->lineas_pedido( $order ) );
		$destino  = self::destino( $order );
		$punto_tr = AquiEnvia_Ajustes::punto_de_pedido( $order );
		$r        = $this->cotizar( $destino, $paq );
		$res      = array( 'ok' => $r['ok'], 'paquete' => $paq, 'destino' => $destino, 'punto_transportista' => $punto_tr, 'punto' => self::punto_pedido( $order ), 'ofertas' => array(), 'cotizacion' => '', 'sugerida' => '', 'motivo' => '', 'error' => '' );
		if ( ! $r['ok'] ) {
			$res['error'] = AquiEnvia_Api::texto_error( $r );
			return $res;
		}
		$res['cotizacion'] = (string) $r['datos']['cotizacion'];
		$res['ofertas']    = array_values( (array) $r['datos']['ofertas'] );
		$e                 = $this->elegir( $res['ofertas'], self::zona( $order ), $paq['peso'], $punto_tr );
		$res['sugerida']   = $e['oferta'] ? (string) $e['oferta']['id'] : '';
		$res['motivo']     = $e['motivo'];
		return $res;
	}

	/**
	 * Crea el envío de un pedido. Sin oferta elegida, cotiza y aplica la regla. Devuelve array( 'ok', 'error', 'mensaje', 'enlace', 'fila' ).
	 * Si no se puede, el pedido queda marcado con el aviso (código y mensaje de la API) para mirarlo a mano.
	 *
	 * @param array $op 'cotizacion', 'oferta', 'entrega', 'punto', 'punto_cp', 'paquete', 'contenido'
	 */
	public function crear( $id_order, array $op = array() ) {
		$order = wc_get_order( $id_order );
		if ( ! $order ) {
			return $this->fallo( null, 'pedido', __( 'No existe ese pedido.', 'aquienvia' ) );
		}
		if ( self::envio_activo( $order->get_id() ) ) {
			return array( 'ok' => false, 'error' => 'ya_tiene', 'mensaje' => __( 'Este pedido ya tiene un envío de AquiEnvia. Cancélalo antes si quieres crear otro.', 'aquienvia' ), 'enlace' => '', 'fila' => null );
		}
		if ( '' === trim( (string) $this->c['token'] ) ) {
			return $this->fallo( $order, 'sin_token', __( 'Falta el token de AquiEnvia en la configuración del módulo.', 'aquienvia' ) );
		}
		$lineas   = $this->lineas_pedido( $order );
		$paq      = ! empty( $op['paquete'] ) ? $op['paquete'] : $this->paquete( $lineas );
		$punto_tr = AquiEnvia_Ajustes::punto_de_pedido( $order );

		$cotizacion = isset( $op['cotizacion'] ) ? (string) $op['cotizacion'] : '';
		$oferta_id  = isset( $op['oferta'] ) ? (string) $op['oferta'] : '';
		$oferta     = null;
		if ( '' === $cotizacion || '' === $oferta_id ) {
			$r = $this->cotizar( self::destino( $order ), $paq );
			if ( ! $r['ok'] ) {
				return $this->fallo_api( $order, $r );
			}
			$e = $this->elegir( (array) $r['datos']['ofertas'], self::zona( $order ), $paq['peso'], $punto_tr );
			if ( ! $e['oferta'] ) {
				return $this->fallo( $order, 'regla', $e['motivo'] . ' ' . __( 'Elige el envío a mano en el pedido.', 'aquienvia' ) );
			}
			$oferta     = $e['oferta'];
			$cotizacion = (string) $r['datos']['cotizacion'];
			$oferta_id  = (string) $oferta['id'];
		}

		$s = function ( $metodo_envio, $metodo_fact ) use ( $order ) {
			$v = (string) $order->{$metodo_envio}();
			return '' !== trim( $v ) ? $v : (string) $order->{$metodo_fact}();
		};
		$telefono = method_exists( $order, 'get_shipping_phone' ) && '' !== (string) $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone();
		$cuerpo   = array(
			'cotizacion'   => $cotizacion,
			'oferta'       => $oferta_id,
			'pedido'       => substr( (string) $order->get_order_number(), 0, 64 ),
			'remitente'    => array(
				'nombre' => (string) $this->c['remitente']['nombre'], 'empresa' => (string) $this->c['remitente']['empresa'],
				'direccion' => (string) $this->c['remitente']['direccion'], 'direccion2' => (string) $this->c['remitente']['direccion2'],
				'telefono' => (string) $this->c['remitente']['telefono'], 'email' => (string) $this->c['remitente']['email'],
			),
			'destinatario' => array(
				'nombre' => trim( $s( 'get_shipping_first_name', 'get_billing_first_name' ) . ' ' . $s( 'get_shipping_last_name', 'get_billing_last_name' ) ),
				'empresa' => $s( 'get_shipping_company', 'get_billing_company' ),
				'direccion' => $s( 'get_shipping_address_1', 'get_billing_address_1' ), 'direccion2' => $s( 'get_shipping_address_2', 'get_billing_address_2' ),
				'telefono' => (string) $telefono, 'email' => (string) $order->get_billing_email(),
				'observaciones' => trim( preg_replace( '/\s+/', ' ', (string) $order->get_customer_note() ) ),
			),
			'contenido'    => $this->contenido( $op, $lineas ),
			'seguro_valor' => 0,
		);

		// Entrega en punto: el que eligió el comprador (o el que se elija en el pedido)
		$es_punto = $oferta ? 'punto' === (string) $oferta['entrega'] : ( isset( $op['entrega'] ) ? 'punto' === $op['entrega'] : '' !== $punto_tr );
		if ( $es_punto ) {
			$p        = self::punto_pedido( $order );
			$punto    = ! empty( $op['punto'] ) ? (string) $op['punto'] : ( $p ? $p['id'] : '' );
			$punto_cp = ! empty( $op['punto_cp'] ) ? (string) $op['punto_cp'] : ( $p && isset( $p['datos']['cp'] ) ? (string) $p['datos']['cp'] : '' );
			if ( '' === $punto ) {
				return $this->fallo( $order, 'sin_punto', __( 'El pedido va a un punto de entrega pero no tiene punto elegido. Elige uno en el pedido antes de crear el envío.', 'aquienvia' ) );
			}
			$cuerpo['punto_entrega'] = $punto;
			if ( '' !== $punto_cp ) {
				$cuerpo['punto_cp'] = $punto_cp;
			}
		}

		$r = $this->api->post( 'envios', $cuerpo );
		if ( ! $r['ok'] && 429 === $r['http'] ) {
			// Límite de la API (30 envíos por minuto): se espera lo que dice y se reintenta una vez
			$espera = isset( $r['cabeceras']['retry-after'] ) ? (int) $r['cabeceras']['retry-after'] : 10;
			sleep( max( 1, min( 60, $espera ) ) );
			$r = $this->api->post( 'envios', $cuerpo );
		}
		if ( ! $r['ok'] ) {
			return $this->fallo_api( $order, $r );
		}
		$fila = $this->guardar( $order, $r['datos'] );
		AquiEnvia_Ajustes::quitar_aviso( $order );
		/* translators: 1: referencia del envío, 2: transportista · servicio */
		$order->add_order_note( sprintf( __( 'AquiEnvia: envío %1$s creado (%2$s).', 'aquienvia' ), $fila['referencia'], $fila['transportista'] . ' · ' . $fila['servicio'] ) );
		$this->aplicar( $order, $fila, null );
		if ( '' !== (string) $this->c['estado_creado'] ) {
			$this->cambiar_estado( $order, (string) $this->c['estado_creado'] );
		}
		/* translators: %s: referencia del envío */
		return array( 'ok' => true, 'error' => '', 'mensaje' => sprintf( __( 'Envío creado: %s.', 'aquienvia' ), $fila['referencia'] ), 'enlace' => '', 'fila' => $fila );
	}

	private function contenido( array $op, array $lineas ) {
		if ( ! empty( $op['contenido'] ) ) {
			return substr( trim( (string) $op['contenido'] ), 0, 100 );
		}
		if ( '' !== trim( (string) $this->c['contenido'] ) ) {
			return (string) $this->c['contenido'];
		}
		return $lineas ? substr( (string) $lineas[0]['nombre'], 0, 100 ) : '';
	}

	private function fallo( $order, $codigo, $mensaje, $enlace = '' ) {
		if ( $order ) {
			AquiEnvia_Ajustes::avisar( $order, $codigo, $mensaje, $enlace );
		}
		return array( 'ok' => false, 'error' => $codigo, 'mensaje' => $mensaje, 'enlace' => $enlace, 'fila' => null );
	}

	private function fallo_api( $order, array $r ) {
		$enlace = isset( $r['json']['enlace'] ) ? (string) $r['json']['enlace'] : '';
		return $this->fallo( $order, '' !== $r['error'] ? $r['error'] : 'error', AquiEnvia_Api::texto_error( $r ), $enlace );
	}

	/* ================================================================ guardar y actualizar */

	/** Guarda (o actualiza) el envío con lo que devuelve la API (POST /v1/envios o GET /v1/envios/{envio}). */
	public function guardar( WC_Order $order, array $d ) {
		global $wpdb;
		$t     = isset( $d['transporte'] ) && is_array( $d['transporte'] ) ? $d['transporte'] : array();
		$v     = function ( $a, $k, $max ) {
			return substr( (string) ( isset( $a[ $k ] ) ? $a[ $k ] : '' ), 0, $max );
		};
		$campos = array(
			'referencia'       => $v( $d, 'referencia', 32 ),
			'modo'             => AquiEnvia_Api::es_pruebas( $this->c['token'] ) ? 'pruebas' : 'real',
			'estado'           => $v( $d, 'estado', 16 ),
			'estado_texto'     => $v( $d, 'estado_texto', 128 ),
			'transporte'       => $v( $t, 'estado', 16 ),
			'transporte_texto' => $v( $t, 'estado_texto', 128 ),
			'transportista'    => $v( $d, 'transportista', 64 ),
			'servicio'         => $v( $d, 'servicio', 128 ),
			'entrega'          => ! empty( $d['destino']['punto'] ) ? 'punto' : 'domicilio',
			'seguimiento'      => $v( $d, 'seguimiento', 64 ),
			'enlace'           => $v( $d, 'enlace_seguimiento', 255 ),
			'documentos'       => implode( ',', isset( $d['documentos'] ) ? (array) $d['documentos'] : array() ),
			'cancelable'       => ! empty( $d['cancelable'] ) ? 1 : 0,
			'base'             => (float) ( isset( $d['base'] ) ? $d['base'] : 0 ),
			'total'            => (float) ( isset( $d['total'] ) ? $d['total'] : 0 ),
			'date_upd'         => current_time( 'mysql' ),
		);
		$envio = (string) $d['envio'];
		$id    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE envio = %s', AquiEnvia_Ajustes::tabla(), $envio ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia del plugin, sin cache de objetos que valga aqui
		if ( $id > 0 ) {
			$wpdb->update( AquiEnvia_Ajustes::tabla(), $campos, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia del plugin, sin cache de objetos que valga aqui
		} else {
			$campos['id_order'] = $order->get_id();
			$campos['envio']    = $envio;
			$campos['date_add'] = current_time( 'mysql' );
			$wpdb->insert( AquiEnvia_Ajustes::tabla(), $campos ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia del plugin, sin cache de objetos que valga aqui
		}
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE envio = %s', AquiEnvia_Ajustes::tabla(), $envio ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia del plugin, sin cache de objetos que valga aqui
	}

	/**
	 * Lo que cambia en el pedido con el estado del envío: el seguimiento (meta, que ve el cliente en su cuenta y en los
	 * correos), el aviso si no se pudo hacer la etiqueta o hay incidencia, y el estado «entregado» si se configuró.
	 */
	public function aplicar( WC_Order $order, array $fila, $antes ) {
		if ( '' !== (string) $fila['seguimiento'] && (string) $order->get_meta( '_aquienvia_seguimiento' ) !== (string) $fila['seguimiento'] ) {
			$order->update_meta_data( '_aquienvia_seguimiento', (string) $fila['seguimiento'] );
			$order->update_meta_data( '_aquienvia_enlace', (string) $fila['enlace'] );
			$order->update_meta_data( '_aquienvia_transportista', (string) $fila['transportista'] );
			$order->save();
		}
		$cambia = function ( $k ) use ( $fila, $antes ) {
			return ! $antes || (string) $antes[ $k ] !== (string) $fila[ $k ];
		};
		if ( 'sin_etiqueta' === (string) $fila['estado'] && $cambia( 'estado' ) ) {
			AquiEnvia_Ajustes::avisar( $order, 'sin_etiqueta', __( 'AquiEnvia no ha podido crear la etiqueta y ha devuelto el importe al monedero. Vuelve a crear el envío (puedes elegir otra opción).', 'aquienvia' ) );
		}
		if ( 'incidencia' === (string) $fila['transporte'] && $cambia( 'transporte' ) ) {
			/* translators: %s: referencia del envío */
			AquiEnvia_Ajustes::avisar( $order, 'incidencia', sprintf( __( 'El transportista avisa de una incidencia en el envío %s. Mira el seguimiento.', 'aquienvia' ), $fila['referencia'] ), (string) $fila['enlace'] );
		}
		if ( 'entregado' === (string) $fila['transporte'] && $cambia( 'transporte' ) && '' !== (string) $this->c['estado_entregado'] ) {
			$this->cambiar_estado( $order, (string) $this->c['estado_entregado'] );
		}
	}

	/** GET /v1/envios/{envio}: actualiza la fila y el pedido. Devuelve la fila nueva o null si la API no contesta. */
	public function consultar( array $fila ) {
		$r = $this->api->get( 'envios/' . rawurlencode( (string) $fila['envio'] ) );
		$order = wc_get_order( (int) $fila['id_order'] );
		if ( ! $r['ok'] || ! $order ) {
			return null;
		}
		$nueva = $this->guardar( $order, $r['datos'] );
		$this->aplicar( $order, $nueva, $fila );
		return $nueva;
	}

	public function cancelar( array $fila ) {
		$r = $this->api->post( 'envios/' . rawurlencode( (string) $fila['envio'] ) . '/cancelar', array() );
		if ( ! $r['ok'] ) {
			return array( 'ok' => false, 'mensaje' => AquiEnvia_Api::texto_error( $r ) );
		}
		$order = wc_get_order( (int) $fila['id_order'] );
		if ( $order ) {
			$this->guardar( $order, $r['datos'] );
			$order->delete_meta_data( '_aquienvia_seguimiento' );
			$order->delete_meta_data( '_aquienvia_enlace' );
			/* translators: %s: referencia del envío */
			$order->add_order_note( sprintf( __( 'AquiEnvia: envío %s cancelado.', 'aquienvia' ), $fila['referencia'] ) );
			$order->save();
		}
		return array( 'ok' => true, 'mensaje' => __( 'Envío cancelado. El importe vuelve a tu monedero de AquiEnvia.', 'aquienvia' ) );
	}

	/** Etiqueta, QR o factura: array( 'ok', 'cuerpo', 'mime', 'mensaje' ). */
	public function documento( array $fila, $tipo ) {
		$tipo = in_array( $tipo, array( 'etiqueta', 'qr', 'factura' ), true ) ? $tipo : 'etiqueta';
		$r    = $this->api->get( 'envios/' . rawurlencode( (string) $fila['envio'] ) . '/' . $tipo );
		if ( ! $r['ok'] || '' === $r['cuerpo'] ) {
			return array( 'ok' => false, 'mensaje' => AquiEnvia_Api::texto_error( $r ) );
		}
		return array( 'ok' => true, 'cuerpo' => $r['cuerpo'], 'mime' => 'qr' === $tipo ? 'image/png' : 'application/pdf', 'mensaje' => '' );
	}

	/** Las etiquetas de varios envíos (como mucho MAX_ETIQUETAS) en un PDF: array( 'ok', 'cuerpo', 'sin_etiqueta', 'mensaje' ). */
	public function etiquetas( array $envios, $formato = null ) {
		$formato = null === $formato ? (string) $this->c['formato'] : (string) $formato;
		$envios  = array_slice( array_values( array_unique( array_filter( array_map( 'strval', $envios ) ) ) ), 0, self::MAX_ETIQUETAS );
		$r       = $this->api->post( 'etiquetas', array( 'envios' => $envios, 'formato' => '10x15' === $formato ? '10x15' : 'a4' ) );
		if ( $r['ok'] && '' !== $r['cuerpo'] ) {
			$sin = ! empty( $r['cabeceras']['x-aquienvia-sin-etiqueta'] ) ? explode( ',', $r['cabeceras']['x-aquienvia-sin-etiqueta'] ) : array();
			return array( 'ok' => true, 'cuerpo' => $r['cuerpo'], 'sin_etiqueta' => $sin, 'mensaje' => '' );
		}
		return array( 'ok' => false, 'cuerpo' => '', 'sin_etiqueta' => isset( $r['json']['sin_etiqueta'] ) ? (array) $r['json']['sin_etiqueta'] : array(), 'mensaje' => AquiEnvia_Api::texto_error( $r ) );
	}

	/** Cambia el estado del pedido (slug sin «wc-»), con nota. */
	public function cambiar_estado( WC_Order $order, $estado ) {
		$estado = 0 === strpos( $estado, 'wc-' ) ? substr( $estado, 3 ) : $estado;
		if ( '' === $estado || $order->get_status() === $estado || ! array_key_exists( 'wc-' . $estado, wc_get_order_statuses() ) ) {
			return;
		}
		$order->update_status( $estado, __( 'AquiEnvia:', 'aquienvia' ) . ' ' );
	}

	/* ================================================================ tarea de seguimiento */

	/** Consulta los envíos abiertos (últimos 60 días, sin entregar, devolver ni cancelar), los menos recientes primero. */
	public function pasada( $max = 100 ) {
		global $wpdb;
		$filas = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE estado IN ('pagado', 'listo') AND transporte NOT IN ('entregado', 'devuelto') AND date_add > %s ORDER BY date_upd ASC LIMIT %d", AquiEnvia_Ajustes::tabla(), gmdate( 'Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS ), $max ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia del plugin, sin cache de objetos que valga aqui
		$n     = 0;
		foreach ( $filas as $f ) {
			if ( null !== $this->consultar( $f ) ) {
				$n++;
			}
		}
		return $n;
	}
}
