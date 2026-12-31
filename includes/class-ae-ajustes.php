<?php
/**
 * Ajustes del plugin AquiEnvia (una opción «aquienvia_ajustes») y utilidades comunes: avisos de pedido, unidades,
 * caché y la tabla de envíos.
 */

defined( 'ABSPATH' ) || exit;

class AquiEnvia_Ajustes {

	const OPCION    = 'aquienvia_ajustes';
	const VERSION_BD = 1;

	/** Transportistas con entrega en punto en el pago (los de GET /v1/puntos). */
	const PUNTOS = array( 'correos', 'gls', 'ups' );

	/** Estados del transporte en los que ya no se consulta el envío. */
	const TRANSPORTE_FINAL = array( 'entregado', 'devuelto' );

	public static function por_defecto() {
		return array(
			'token'            => '',
			'api_url'          => '',
			'remitente'        => array( 'nombre' => '', 'empresa' => '', 'direccion' => '', 'direccion2' => '', 'cp' => '', 'poblacion' => '', 'pais' => 'ES', 'telefono' => '', 'email' => '' ),
			'contenido'        => '',
			'paquete'          => array( 'peso' => 1, 'largo' => 30, 'ancho' => 20, 'alto' => 15 ),
			'medidas_producto' => 1,
			'recogida'         => 'cualquiera',
			'reglas'           => array(),
			'regla_defecto'    => 'barato',
			'estado_auto'      => '',
			'estado_creado'    => '',
			'estado_entregado' => '',
			'formato'          => 'a4',
			'mapa'             => 1,
			// Apagado de serie: WordPress.org (norma 10) solo deja poner créditos en la tienda si el dueño lo elige
			'pie'              => 0,
			'cron_token'       => '',
			'webhook_secreto'  => '',
		);
	}

	/** La web de AquiEnvia en el idioma del comprador (la de España si no la hay en el suyo). */
	public static function web( $locale ) {
		$iso = strtolower( substr( (string) $locale, 0, 2 ) );
		return 'https://www.aquienvia.com/' . ( in_array( $iso, array( 'en', 'pt', 'fr', 'de', 'it' ), true ) ? $iso . '/' : '' );
	}

	/** «Pedidos enviados por aquienvia.com», en letra pequeña al pie de la tienda (solo si se enciende en los ajustes). */
	public static function pie() {
		if ( empty( self::get( 'pie' ) ) ) {
			return;
		}
		echo '<p class="aquienvia-pie" style="font-size:12px;text-align:center;margin:4px auto 8px;opacity:.8;letter-spacing:normal;word-spacing:normal;">' . esc_html__( 'Pedidos enviados por', 'aquienvia' )
			. ' <a href="' . esc_url( self::web( determine_locale() ) ) . '" target="_blank" rel="nofollow noopener">aquienvia.com</a></p>';
	}

	public static function todos() {
		$c    = get_option( self::OPCION, array() );
		$base = self::por_defecto();
		if ( ! is_array( $c ) ) {
			return $base;
		}
		foreach ( $base as $k => $v ) {
			if ( ! array_key_exists( $k, $c ) ) {
				$c[ $k ] = $v;
			} elseif ( is_array( $v ) && 'reglas' !== $k ) {
				$c[ $k ] = array_merge( $v, is_array( $c[ $k ] ) ? $c[ $k ] : array() );
			}
		}
		return $c;
	}

	public static function get( $clave ) {
		$c = self::todos();
		return isset( $c[ $clave ] ) ? $c[ $clave ] : null;
	}

	public static function guardar( array $c ) {
		return update_option( self::OPCION, $c, false );
	}

	public static function nuevo_token() {
		return bin2hex( random_bytes( 20 ) );
	}

	/* ---------------------------------------------------------------- tabla de envíos */

	public static function tabla() {
		global $wpdb;
		return $wpdb->prefix . 'aquienvia_envios';
	}

	public static function instalar_tabla() {
		if ( (int) get_option( 'aquienvia_version_bd' ) >= self::VERSION_BD ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( 'CREATE TABLE ' . self::tabla() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			id_order bigint(20) unsigned NOT NULL,
			envio varchar(200) NOT NULL,
			referencia varchar(32) NOT NULL DEFAULT '',
			modo varchar(8) NOT NULL DEFAULT 'real',
			estado varchar(16) NOT NULL DEFAULT '',
			estado_texto varchar(128) NOT NULL DEFAULT '',
			transporte varchar(16) NOT NULL DEFAULT '',
			transporte_texto varchar(128) NOT NULL DEFAULT '',
			transportista varchar(64) NOT NULL DEFAULT '',
			servicio varchar(128) NOT NULL DEFAULT '',
			entrega varchar(16) NOT NULL DEFAULT 'domicilio',
			seguimiento varchar(64) NOT NULL DEFAULT '',
			enlace varchar(255) NOT NULL DEFAULT '',
			documentos varchar(64) NOT NULL DEFAULT '',
			cancelable tinyint(1) NOT NULL DEFAULT 0,
			base decimal(10,2) NOT NULL DEFAULT 0,
			total decimal(10,2) NOT NULL DEFAULT 0,
			date_add datetime NOT NULL,
			date_upd datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY envio (envio),
			KEY id_order (id_order),
			KEY abiertos (estado, transporte, date_add)
		) " . $wpdb->get_charset_collate() . ';' );
		update_option( 'aquienvia_version_bd', self::VERSION_BD, false );
	}

	/* ---------------------------------------------------------------- avisos de pedido */

	/** Marca el pedido para mirarlo a mano (el último aviso; sale en el pedido y en WooCommerce > AquiEnvia). */
	public static function avisar( $order, $codigo, $mensaje, $enlace = '' ) {
		$order = is_object( $order ) ? $order : wc_get_order( $order );
		if ( ! $order ) {
			return;
		}
		$order->update_meta_data( '_aquienvia_aviso', array( 'codigo' => (string) $codigo, 'mensaje' => (string) $mensaje, 'enlace' => (string) $enlace, 'fecha' => current_time( 'mysql' ) ) );
		$order->save();
	}

	public static function quitar_aviso( $order ) {
		$order = is_object( $order ) ? $order : wc_get_order( $order );
		if ( $order && $order->get_meta( '_aquienvia_aviso' ) ) {
			$order->delete_meta_data( '_aquienvia_aviso' );
			$order->save();
		}
	}

	/* ---------------------------------------------------------------- transportistas de punto */

	/** 'correos', 'gls', 'ups' o '' según el método de envío del pedido (aquienvia_correos…). */
	public static function punto_de_pedido( $order ) {
		foreach ( $order->get_shipping_methods() as $m ) {
			$id = (string) $m->get_method_id();
			if ( 0 === strpos( $id, 'aquienvia_' ) && in_array( substr( $id, 10 ), self::PUNTOS, true ) ) {
				return substr( $id, 10 );
			}
		}
		return '';
	}

	/** Si una oferta de la API es de ese transportista (por su nombre: «Correos», «GLS», «UPS»). */
	public static function oferta_de( array $o, $tr ) {
		$n = strtolower( isset( $o['transportista'] ) ? (string) $o['transportista'] : '' );
		if ( 'correos' === $tr ) {
			// Correos Express es otra empresa y no entrega en las oficinas de Correos
			return false !== strpos( $n, 'correos' ) && false === strpos( $n, 'express' );
		}
		return false !== strpos( $n, $tr );
	}

	public static function nombre_transportista( $tr ) {
		$n = array( 'correos' => 'Correos', 'gls' => 'GLS', 'ups' => 'UPS' );
		return isset( $n[ $tr ] ) ? $n[ $tr ] : (string) $tr;
	}

	/* ---------------------------------------------------------------- unidades */

	public static function kg( $peso ) {
		return (float) wc_get_weight( (float) $peso, 'kg' );
	}

	public static function cm( $medida ) {
		return (float) wc_get_dimension( (float) $medida, 'cm' );
	}

	/** Estados de pedido de WooCommerce para los desplegables: slug sin «wc-» => nombre. */
	public static function estados() {
		$r = array();
		foreach ( wc_get_order_statuses() as $k => $n ) {
			$r[ 0 === strpos( $k, 'wc-' ) ? substr( $k, 3 ) : $k ] = $n;
		}
		return $r;
	}
}
