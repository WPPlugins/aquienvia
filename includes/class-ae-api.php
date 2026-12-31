<?php
/**
 * Cliente de la API de AquiEnvia para clientes (https://www.aquienvia.com/api/). El mismo contrato que el módulo de
 * PrestaShop:
 *  - token en la cabecera Authorization: Bearer (nunca en la dirección); ae_live_… real, ae_test_… pruebas;
 *  - los POST llevan siempre cuerpo JSON, aunque sea {} (la ModSecurity del servidor rechaza un POST sin cuerpo);
 *  - los mensajes de error llegan en el idioma pedido (Accept-Language) y se enseñan tal cual.
 * Respuesta: array( 'http', 'ok', 'datos', 'error', 'mensaje', 'campos', 'json', 'cabeceras', 'cuerpo' ).
 */

defined( 'ABSPATH' ) || exit;

class AquiEnvia_Api {

	const URL     = 'https://www.aquienvia.com/v1/';
	const IDIOMAS = array( 'es', 'en', 'pt', 'fr', 'de', 'it' );

	private $url;
	private $token;
	private $idioma;
	private $timeout;

	public function __construct( $token = null, $url = null, $idioma = null, $timeout = 25 ) {
		$this->token   = trim( (string) ( null !== $token ? $token : AquiEnvia_Ajustes::get( 'token' ) ) );
		$url           = null !== $url ? $url : AquiEnvia_Ajustes::get( 'api_url' );
		$this->url     = self::url_valida( $url ) ? trailingslashit( trim( $url ) ) : self::URL;
		$iso           = strtolower( substr( (string) ( $idioma ? $idioma : determine_locale() ), 0, 2 ) );
		$this->idioma  = in_array( $iso, self::IDIOMAS, true ) ? $iso : 'es';
		$this->timeout = (int) $timeout;
	}

	/** Solo https de aquienvia.com (www o test): el token no debe salir hacia otro sitio por una dirección mal puesta. */
	public static function url_valida( $url ) {
		return (bool) preg_match( '#^https://(www|test)\.aquienvia\.com/v1/?$#', trim( (string) $url ) );
	}

	public static function formato_token( $token ) {
		return (bool) preg_match( '/^ae_(live|test)_[A-Za-z0-9_-]{43}$/', trim( (string) $token ) );
	}

	public static function es_pruebas( $token = null ) {
		return 0 === strpos( trim( (string) ( null !== $token ? $token : AquiEnvia_Ajustes::get( 'token' ) ) ), 'ae_test_' );
	}

	public function get( $ruta, array $consulta = array() ) {
		return $this->llamar( 'GET', $ruta, null, $consulta );
	}

	public function post( $ruta, array $cuerpo = array() ) {
		return $this->llamar( 'POST', $ruta, $cuerpo );
	}

	public function put( $ruta, array $cuerpo = array() ) {
		return $this->llamar( 'PUT', $ruta, $cuerpo );
	}

	public function llamar( $metodo, $ruta, $cuerpo = null, array $consulta = array() ) {
		$r = array( 'http' => 0, 'ok' => false, 'datos' => array(), 'error' => '', 'mensaje' => '', 'campos' => array(), 'json' => array(), 'cabeceras' => array(), 'cuerpo' => '' );
		if ( '' === $this->token ) {
			$r['error']   = 'sin_token';
			$r['mensaje'] = __( 'Falta el token de AquiEnvia en la configuración del módulo.', 'aquienvia' );
			return $r;
		}
		$args = array(
			'method'      => $metodo,
			'timeout'     => $this->timeout,
			'redirection' => 0,
			'headers'     => array(
				'Authorization'   => 'Bearer ' . $this->token,
				'Accept'          => 'application/json',
				'Accept-Language' => $this->idioma,
				'User-Agent'      => 'AquiEnvia-WooCommerce/' . AQUIENVIA_VERSION . ' (WooCommerce ' . ( defined( 'WC_VERSION' ) ? WC_VERSION : '?' ) . ')',
			),
		);
		if ( 'GET' !== $metodo && 'DELETE' !== $metodo ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $cuerpo ? $cuerpo : new stdClass() );
		}
		$url  = $this->url . ltrim( $ruta, '/' ) . ( $consulta ? '?' . http_build_query( $consulta ) : '' );
		$resp = wp_remote_request( $url, $args );
		if ( is_wp_error( $resp ) ) {
			$r['error']   = 'conexion';
			/* translators: %s: el error de la conexión */
			$r['mensaje'] = sprintf( __( 'No hemos podido hablar con AquiEnvia (%s). Inténtalo de nuevo en unos minutos.', 'aquienvia' ), $resp->get_error_message() );
			return $r;
		}
		$r['http'] = (int) wp_remote_retrieve_response_code( $resp );
		// WordPress devuelve las cabeceras como un objeto (CaseInsensitiveDictionary): getAll() da el array
		$cabeceras = wp_remote_retrieve_headers( $resp );
		$cabeceras = is_object( $cabeceras ) && method_exists( $cabeceras, 'getAll' ) ? $cabeceras->getAll() : (array) $cabeceras;
		foreach ( $cabeceras as $k => $v ) {
			$r['cabeceras'][ strtolower( $k ) ] = is_array( $v ) ? implode( ',', $v ) : (string) $v;
		}
		$cuerpo_resp = (string) wp_remote_retrieve_body( $resp );
		$tipo        = strtolower( (string) wp_remote_retrieve_header( $resp, 'content-type' ) );
		if ( 200 === $r['http'] && false === strpos( $tipo, 'application/json' ) ) {
			// Etiqueta, QR o factura: el fichero tal cual
			$r['ok']     = true;
			$r['cuerpo'] = $cuerpo_resp;
			return $r;
		}
		$j = json_decode( $cuerpo_resp, true );
		if ( ! is_array( $j ) ) {
			$r['error']   = 403 === $r['http'] ? 'bloqueado' : 'respuesta';
			/* translators: %d: el código HTTP */
			$r['mensaje'] = sprintf( __( 'AquiEnvia ha contestado algo que no esperábamos (HTTP %d). Inténtalo de nuevo en unos minutos.', 'aquienvia' ), $r['http'] );
			return $r;
		}
		$r['json'] = $j;
		if ( ! empty( $j['ok'] ) ) {
			$r['ok']    = true;
			$r['datos'] = isset( $j['datos'] ) && is_array( $j['datos'] ) ? $j['datos'] : array();
			return $r;
		}
		$r['error']   = isset( $j['error'] ) ? (string) $j['error'] : 'error';
		$r['mensaje'] = isset( $j['mensaje'] ) ? (string) $j['mensaje'] : '';
		$r['campos']  = isset( $j['campos'] ) && is_array( $j['campos'] ) ? $j['campos'] : array();
		return $r;
	}

	/** Texto del error para la persona: el mensaje de la API y, si los hay, los campos que fallan. */
	/**
	 * Los datos del webhook de una respuesta de GET/PUT /v1/webhook: la API los manda dentro de "webhook" (null si no
	 * hay); se aceptan también sueltos, como los describía el contrato.
	 */
	public static function webhook( array $r ) {
		$d = isset( $r['datos'] ) && is_array( $r['datos'] ) ? $r['datos'] : array();
		if ( array_key_exists( 'webhook', $d ) ) {
			return is_array( $d['webhook'] ) ? $d['webhook'] : array();
		}
		return $d;
	}

	public static function texto_error( array $r ) {
		$t      = '' !== $r['mensaje'] ? $r['mensaje'] : $r['error'];
		$campos = array();
		foreach ( $r['campos'] as $k => $v ) {
			if ( is_string( $v ) && '' !== $v && $v !== $t ) {
				$campos[] = $k . ': ' . $v;
			}
		}
		return $campos ? $t . ' (' . implode( '; ', $campos ) . ')' : $t;
	}
}
