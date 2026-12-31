<?php
/**
 * Seguimiento de los envíos:
 *  - tarea de Action Scheduler cada 15 minutos (va sola con el WP-Cron de WordPress; con un cron real, mejor);
 *  - dirección REST /wp-json/aquienvia/v1/seguimiento para un cron del servidor, con el token en X-AquiEnvia-Token;
 *  - avisos firmados de la API (webhook) en /wp-json/aquienvia/v1/aviso, si se activan en los ajustes.
 */

defined( 'ABSPATH' ) || exit;

class AquiEnvia_Tarea {

	const ACCION = 'aquienvia_seguimiento';

	/** Margen para la hora de la firma de los avisos (los reintentos de la API llegan hasta horas después). */
	const MARGEN_FIRMA = 86400;

	public static function iniciar() {
		add_action( self::ACCION, array( __CLASS__, 'pasada' ) );
		add_action( 'init', array( __CLASS__, 'programar' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'rutas' ) );
	}

	public static function programar() {
		if ( function_exists( 'as_has_scheduled_action' ) && '' !== (string) AquiEnvia_Ajustes::get( 'token' ) && ! as_has_scheduled_action( self::ACCION ) ) {
			as_schedule_recurring_action( time() + 300, 15 * MINUTE_IN_SECONDS, self::ACCION, array(), 'aquienvia' );
		}
	}

	public static function pasada() {
		return ( new AquiEnvia_Envios( get_locale() ) )->pasada( 200 );
	}

	public static function rutas() {
		register_rest_route( 'aquienvia/v1', '/seguimiento', array(
			'methods'             => 'GET,POST',
			// Sin sesión de WordPress: la llama un cron del servidor con el token de la tarea
			'permission_callback' => array( __CLASS__, 'permiso_seguimiento' ),
			'callback'            => array( __CLASS__, 'rest_seguimiento' ),
		) );
		register_rest_route( 'aquienvia/v1', '/aviso', array(
			'methods'             => 'POST',
			// Sin sesión de WordPress: la llama la API de AquiEnvia y se comprueba su firma
			'permission_callback' => array( __CLASS__, 'permiso_aviso' ),
			'callback'            => array( __CLASS__, 'rest_aviso' ),
		) );
	}

	/** El token de la tarea en la cabecera X-AquiEnvia-Token (o en ?token=, como en las versiones de antes). */
	public static function permiso_seguimiento( WP_REST_Request $req ) {
		$token = (string) $req->get_header( 'x_aquienvia_token' );
		$token = '' !== $token ? $token : (string) $req->get_param( 'token' );
		$bueno = (string) AquiEnvia_Ajustes::get( 'cron_token' );
		if ( '' === $bueno || '' === $token || ! hash_equals( $bueno, $token ) ) {
			return new WP_Error( 'aquienvia_token', 'Bad token', array( 'status' => 403 ) );
		}
		return true;
	}

	public static function rest_seguimiento( WP_REST_Request $req ) {
		if ( get_transient( 'aquienvia_pasada' ) ) {
			return new WP_REST_Response( 'Ya hay una pasada en marcha', 200 );
		}
		set_transient( 'aquienvia_pasada', 1, 5 * MINUTE_IN_SECONDS );
		$n = self::pasada();
		delete_transient( 'aquienvia_pasada' );
		return new WP_REST_Response( 'OK: ' . (int) $n . ' envios consultados', 200 );
	}

	/**
	 * La API manda {"evento":"envio.estado","envio":…} con la cabecera X-AquiEnvia-Firma: t=…,v1=… (HMAC-SHA256 de
	 * "t.cuerpo" con el secreto). Si la firma vale, se vuelve a pedir el envío a la API (no se fía del aviso) y se aplica.
	 */
	public static function permiso_aviso( WP_REST_Request $req ) {
		$secreto = (string) AquiEnvia_Ajustes::get( 'webhook_secreto' );
		$cuerpo  = (string) $req->get_body();
		$firma   = (string) $req->get_header( 'x_aquienvia_firma' );
		if ( '' === $secreto || ! preg_match( '/^t=(\d+),v1=([0-9a-f]{64})$/', $firma, $m )
			|| abs( time() - (int) $m[1] ) > self::MARGEN_FIRMA || ! hash_equals( hash_hmac( 'sha256', $m[1] . '.' . $cuerpo, $secreto ), $m[2] ) ) {
			return new WP_Error( 'aquienvia_firma', 'firma', array( 'status' => 401 ) );
		}
		return true;
	}

	public static function rest_aviso( WP_REST_Request $req ) {
		$d = json_decode( (string) $req->get_body(), true );
		if ( is_array( $d ) && ! empty( $d['envio'] ) ) {
			global $wpdb;
			$fila = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE envio = %s', AquiEnvia_Ajustes::tabla(), (string) $d['envio'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia del plugin, sin cache de objetos que valga aqui
			if ( $fila ) {
				( new AquiEnvia_Envios( get_locale() ) )->consultar( $fila );
			}
		}
		// Un envío que no es de esta tienda (la cuenta puede tener otras) también se da por recibido
		return new WP_REST_Response( 'ok', 200 );
	}
}
