<?php
/**
 * Administración: WooCommerce > AquiEnvia (pestañas Envíos y Ajustes), la caja de AquiEnvia en cada pedido (opciones,
 * crear, etiqueta, cancelar…) y las descargas de etiquetas, QR y facturas (el token no sale nunca al navegador).
 */

defined( 'ABSPATH' ) || exit;

class AquiEnvia_Admin {

	const PAGINA = 'aquienvia';
	const CAP    = 'manage_woocommerce';

	public static function iniciar() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'add_meta_boxes', array( __CLASS__, 'caja' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( AQUIENVIA_FILE ), array( __CLASS__, 'enlaces_plugin' ) );
		foreach ( array( 'opciones', 'puntos', 'crear', 'cancelar', 'actualizar', 'quitar_aviso' ) as $a ) {
			add_action( 'wp_ajax_aquienvia_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
		add_action( 'admin_post_aquienvia_documento', array( __CLASS__, 'descargar_documento' ) );
		add_action( 'admin_post_aquienvia_etiquetas', array( __CLASS__, 'descargar_etiquetas' ) );
		add_action( 'admin_notices', array( __CLASS__, 'aviso_configurar' ) );
	}

	public static function menu() {
		add_submenu_page( 'woocommerce', 'AquiEnvia', 'AquiEnvia', self::CAP, self::PAGINA, array( __CLASS__, 'pagina' ) );
	}

	public static function url( $pestana = 'envios', array $extra = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGINA, 'pestana' => $pestana ), $extra ), admin_url( 'admin.php' ) );
	}

	public static function enlaces_plugin( $l ) {
		array_unshift( $l, '<a href="' . esc_url( self::url( 'ajustes' ) ) . '">' . esc_html__( 'Ajustes', 'aquienvia' ) . '</a>' );
		return $l;
	}

	public static function aviso_configurar() {
		$s = get_current_screen();
		if ( ! $s || 'plugins' !== $s->id || '' !== (string) AquiEnvia_Ajustes::get( 'token' ) || ! current_user_can( self::CAP ) ) {
			return;
		}
		echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'AquiEnvia: pega el token de tu cuenta para empezar a enviar.', 'aquienvia' ) . ' <a href="' . esc_url( self::url( 'ajustes' ) ) . '">' . esc_html__( 'Configurar', 'aquienvia' ) . '</a></p></div>';
	}

	private static function enlace_pedido( $id ) {
		$o = wc_get_order( $id );
		return $o ? $o->get_edit_order_url() : '#';
	}

	/* ================================================================ página WooCommerce > AquiEnvia */

	public static function pagina() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo elige la pestaña que se enseña
		$pestana = isset( $_GET['pestana'] ) && 'ajustes' === sanitize_key( wp_unslash( $_GET['pestana'] ) ) ? 'ajustes' : 'envios';
		wp_enqueue_style( 'aquienvia-admin', AQUIENVIA_URL . 'assets/css/admin.css', array(), AQUIENVIA_VERSION );
		echo '<div class="wrap aquienvia-wrap"><h1>AquiEnvia</h1>';
		echo '<nav class="nav-tab-wrapper"><a class="nav-tab' . ( 'envios' === $pestana ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( 'envios' ) ) . '">' . esc_html__( 'Envíos', 'aquienvia' ) . '</a>'
			. '<a class="nav-tab' . ( 'ajustes' === $pestana ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( 'ajustes' ) ) . '">' . esc_html__( 'Ajustes', 'aquienvia' ) . '</a></nav>';
		if ( AquiEnvia_Api::es_pruebas() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Modo de pruebas: los envíos no son reales y no se cobran.', 'aquienvia' ) . '</p></div>';
		}
		'ajustes' === $pestana ? self::pagina_ajustes() : self::pagina_envios();
		echo '</div>';
	}

	/* ---------------------------------------------------------------- ajustes */

	/** Solo se llama desde pagina_ajustes(), después de check_admin_referer( 'aquienvia_ajustes' ). Cada campo se valida o limpia abajo. */
	private static function guardar_ajustes() {
		$c       = AquiEnvia_Ajustes::todos();
		$errores = array();
		$p       = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce comprobado por quien llama; cada campo se limpia al usarlo
		$token   = trim( (string) ( isset( $p['token'] ) ? $p['token'] : '' ) );
		if ( '' !== $token ) {
			if ( ! AquiEnvia_Api::formato_token( $token ) ) {
				$errores[] = __( 'El token no tiene la forma de un token de AquiEnvia (ae_live_… o ae_test_…). Cópialo entero de Mi cuenta > API.', 'aquienvia' );
			} else {
				$c['token'] = $token;
			}
		}
		$url = trim( (string) ( isset( $p['api_url'] ) ? $p['api_url'] : '' ) );
		if ( '' === $url || AquiEnvia_Api::url_valida( $url ) ) {
			$c['api_url'] = $url;
		} else {
			$errores[] = __( 'La dirección de la API tiene que ser de AquiEnvia (https://www.aquienvia.com/v1/). Déjala vacía para usar la de siempre.', 'aquienvia' );
		}
		foreach ( array_keys( $c['remitente'] ) as $k ) {
			$c['remitente'][ $k ] = sanitize_text_field( isset( $p[ 'remitente_' . $k ] ) ? $p[ 'remitente_' . $k ] : '' );
		}
		$c['remitente']['pais'] = strtoupper( substr( $c['remitente']['pais'], 0, 2 ) );
		if ( '' !== $c['remitente']['email'] && ! is_email( $c['remitente']['email'] ) ) {
			$errores[] = __( 'El correo del remitente no es válido.', 'aquienvia' );
		}
		$c['contenido'] = substr( sanitize_text_field( isset( $p['contenido'] ) ? $p['contenido'] : '' ), 0, 100 );
		foreach ( array( 'peso', 'largo', 'ancho', 'alto' ) as $k ) {
			$v = (float) str_replace( ',', '.', (string) ( isset( $p[ 'paquete_' . $k ] ) ? $p[ 'paquete_' . $k ] : '' ) );
			if ( $v <= 0 ) {
				$errores[] = __( 'El paquete por defecto necesita peso y medidas mayores que 0.', 'aquienvia' );
				break;
			}
			$c['paquete'][ $k ] = $v;
		}
		$c['medidas_producto'] = empty( $p['medidas_producto'] ) ? 0 : 1;
		$c['recogida']         = isset( $p['recogida'] ) && in_array( $p['recogida'], array( 'cualquiera', 'domicilio', 'oficina' ), true ) ? $p['recogida'] : 'cualquiera';
		$c['reglas']           = array();
		$zonas                 = isset( $p['regla_zona'] ) ? (array) $p['regla_zona'] : array();
		foreach ( $zonas as $i => $z ) {
			$crit = isset( $p['regla_criterio'][ $i ] ) ? (string) $p['regla_criterio'][ $i ] : '';
			if ( ! in_array( $crit, array( 'barato', 'rapido', 'servicio', 'manual' ), true ) ) {
				continue;
			}
			$serv = sanitize_text_field( isset( $p['regla_servicio'][ $i ] ) ? $p['regla_servicio'][ $i ] : '' );
			if ( 'servicio' === $crit && '' === $serv ) {
				$errores[] = __( 'Una regla «Este servicio» no tiene servicio elegido.', 'aquienvia' );
				continue;
			}
			$c['reglas'][] = array( 'zona' => (int) $z, 'peso_hasta' => max( 0, (float) str_replace( ',', '.', (string) ( isset( $p['regla_peso'][ $i ] ) ? $p['regla_peso'][ $i ] : 0 ) ) ), 'criterio' => $crit, 'servicio' => 'servicio' === $crit ? $serv : '' );
		}
		$c['regla_defecto'] = isset( $p['regla_defecto'] ) && in_array( $p['regla_defecto'], array( 'barato', 'rapido', 'manual' ), true ) ? $p['regla_defecto'] : 'barato';
		$estados            = AquiEnvia_Ajustes::estados();
		foreach ( array( 'estado_auto', 'estado_creado', 'estado_entregado' ) as $k ) {
			$v       = isset( $p[ $k ] ) ? sanitize_key( $p[ $k ] ) : '';
			$c[ $k ] = isset( $estados[ $v ] ) ? $v : '';
		}
		if ( '' !== $c['estado_auto'] && $c['estado_auto'] === $c['estado_creado'] ) {
			$errores[]          = __( 'El estado que crea el envío automático y el estado que se pone al crearlo tienen que ser distintos.', 'aquienvia' );
			$c['estado_creado'] = '';
		}
		$c['formato'] = isset( $p['formato'] ) && '10x15' === $p['formato'] ? '10x15' : 'a4';
		$c['mapa']    = empty( $p['mapa'] ) ? 0 : 1;
		$c['pie']     = empty( $p['pie'] ) ? 0 : 1;
		if ( '' === $c['cron_token'] ) {
			$c['cron_token'] = AquiEnvia_Ajustes::nuevo_token();
		}
		AquiEnvia_Ajustes::guardar( $c );
		AquiEnvia_Tarea::programar();
		return $errores;
	}

	private static function activar_webhook( $reemplazar ) {
		$api     = new AquiEnvia_Api();
		$nuestra = rest_url( 'aquienvia/v1/aviso' );
		$w       = $api->get( 'webhook' );
		$wd      = AquiEnvia_Api::webhook( $w );
		$actual  = $w['ok'] && isset( $wd['url'] ) ? (string) $wd['url'] : '';
		if ( '' !== $actual && $actual !== $nuestra && ! $reemplazar ) {
			/* translators: %s: dirección actual de los avisos */
			return array( false, sprintf( __( 'Tu cuenta de AquiEnvia ya manda los avisos a %s. Marca la casilla para cambiarlo a esta tienda (esa dirección dejará de recibirlos).', 'aquienvia' ), $actual ) );
		}
		$r = $api->put( 'webhook', array( 'url' => $nuestra ) );
		$rd = AquiEnvia_Api::webhook( $r );
		if ( ! $r['ok'] || empty( $rd['secreto'] ) ) {
			return array( false, AquiEnvia_Api::texto_error( $r ) );
		}
		$c                    = AquiEnvia_Ajustes::todos();
		$c['webhook_secreto'] = (string) $rd['secreto'];
		AquiEnvia_Ajustes::guardar( $c );
		return array( true, __( 'Hecho: AquiEnvia avisará a esta tienda cada vez que cambie el estado de un envío.', 'aquienvia' ) );
	}

	/** Servicios de la cuenta para las reglas «Este servicio»: cotizando a unos destinos de ejemplo, un día. */
	private static function servicios() {
		$c     = AquiEnvia_Ajustes::todos();
		$lista = array();
		foreach ( (array) $c['reglas'] as $r ) {
			if ( '' !== $r['servicio'] ) {
				$lista[ $r['servicio'] ] = true;
			}
		}
		if ( '' !== $c['token'] && '' !== $c['remitente']['cp'] ) {
			$e = new AquiEnvia_Envios();
			foreach ( array( array( 'pais' => 'ES', 'cp' => '28001' ), array( 'pais' => 'ES', 'cp' => '07001' ), array( 'pais' => 'PT', 'cp' => '1000-001' ), array( 'pais' => 'FR', 'cp' => '75001' ) ) as $d ) {
				$r = $e->cotizar( $d, $c['paquete'], DAY_IN_SECONDS );
				if ( $r['ok'] ) {
					foreach ( (array) $r['datos']['ofertas'] as $o ) {
						if ( 'domicilio' === $o['entrega'] ) {
							$lista[ $o['transportista'] . ' · ' . $o['servicio'] ] = true;
						}
					}
				}
			}
		}
		$lista = array_keys( $lista );
		sort( $lista );
		return $lista;
	}

	private static function pagina_ajustes() {
		$mensajes = array();
		if ( isset( $_POST['aquienvia_guardar'] ) && check_admin_referer( 'aquienvia_ajustes' ) ) {
			$err        = self::guardar_ajustes();
			$mensajes[] = $err ? array( 'error', implode( '<br>', array_map( 'esc_html', $err ) ) ) : array( 'success', esc_html__( 'Configuración guardada.', 'aquienvia' ) );
		} elseif ( isset( $_POST['aquienvia_webhook'] ) && check_admin_referer( 'aquienvia_ajustes' ) ) {
			$r          = self::activar_webhook( ! empty( $_POST['webhook_reemplazar'] ) );
			$mensajes[] = array( $r[0] ? 'success' : 'error', esc_html( $r[1] ) );
		} elseif ( isset( $_POST['aquienvia_cron_token'] ) && check_admin_referer( 'aquienvia_ajustes' ) ) {
			$c               = AquiEnvia_Ajustes::todos();
			$c['cron_token'] = AquiEnvia_Ajustes::nuevo_token();
			AquiEnvia_Ajustes::guardar( $c );
			$mensajes[] = array( 'success', esc_html__( 'Token de la tarea cambiado: actualiza la tarea programada de tu servidor con el nuevo.', 'aquienvia' ) );
		}
		foreach ( $mensajes as $m ) {
			echo '<div class="notice notice-' . esc_attr( $m[0] ) . ' inline"><p>' . wp_kses_post( $m[1] ) . '</p></div>';
		}
		$c   = AquiEnvia_Ajustes::todos();
		$api = new AquiEnvia_Api();

		// Conexión
		$saldo = null;
		$fallo = '';
		if ( '' !== $c['token'] ) {
			$r = $api->get( 'saldo' );
			if ( $r['ok'] ) {
				$saldo = $r['datos'];
			} else {
				$fallo = AquiEnvia_Api::texto_error( $r );
			}
		}
		$webhook = null;
		if ( '' !== $c['token'] ) {
			$w       = $api->get( 'webhook' );
			$wd      = AquiEnvia_Api::webhook( $w );
			$webhook = $w['ok'] ? ( isset( $wd['url'] ) ? (string) $wd['url'] : '' ) : null;
		}
		$estados    = AquiEnvia_Ajustes::estados();
		$zonas      = array();
		foreach ( WC_Shipping_Zones::get_zones() as $z ) {
			$zonas[ (int) $z['id'] ] = $z['zone_name'];
		}
		$servicios = self::servicios();
		$sel       = function ( $a, $b ) {
			return (string) $a === (string) $b ? ' selected' : '';
		};
		$fila_regla = function ( $r ) use ( $zonas, $servicios, $sel ) {
			$h = '<tr><td><select name="regla_zona[]"><option value="0">' . esc_html__( 'Todas las zonas', 'aquienvia' ) . '</option>';
			foreach ( $zonas as $id => $n ) {
				$h .= '<option value="' . (int) $id . '"' . $sel( $id, $r['zona'] ) . '>' . esc_html( $n ) . '</option>';
			}
			$h .= '</select></td><td><input type="text" name="regla_peso[]" size="5" value="' . ( (float) $r['peso_hasta'] > 0 ? esc_attr( $r['peso_hasta'] ) : '' ) . '" placeholder="' . esc_attr__( 'sin límite', 'aquienvia' ) . '"></td><td><select name="regla_criterio[]">';
			foreach ( array( 'barato' => __( 'El más barato', 'aquienvia' ), 'rapido' => __( 'El más rápido', 'aquienvia' ), 'servicio' => __( 'Este servicio', 'aquienvia' ), 'manual' => __( 'Elegir a mano', 'aquienvia' ) ) as $k => $n ) {
				$h .= '<option value="' . esc_attr( $k ) . '"' . $sel( $k, $r['criterio'] ) . '>' . esc_html( $n ) . '</option>';
			}
			$h .= '</select></td><td><select name="regla_servicio[]"><option value="">—</option>';
			foreach ( $servicios as $s ) {
				$h .= '<option value="' . esc_attr( $s ) . '"' . $sel( $s, $r['servicio'] ) . '>' . esc_html( $s ) . '</option>';
			}
			return $h . '</select></td><td><button type="button" class="button ae-regla-quitar">' . esc_html__( 'Quitar', 'aquienvia' ) . '</button></td></tr>';
		};
		$campo = function ( $nombre, $etiqueta, $valor, $ayuda = '', array $extra = array() ) {
			echo '<tr><th scope="row"><label for="ae_' . esc_attr( $nombre ) . '">' . esc_html( $etiqueta ) . '</label></th><td><input type="text" class="regular-text" id="ae_' . esc_attr( $nombre ) . '" name="' . esc_attr( $nombre ) . '" value="' . esc_attr( $valor ) . '"';
			foreach ( $extra as $atributo => $v ) {
				echo ' ' . esc_attr( $atributo ) . '="' . esc_attr( $v ) . '"';
			}
			echo '>' . ( '' !== $ayuda ? '<p class="description">' . wp_kses_post( $ayuda ) . '</p>' : '' ) . '</td></tr>';
		};
		$desplegable = function ( $nombre, $etiqueta, array $opciones, $valor, $ayuda = '' ) use ( $sel ) {
			echo '<tr><th scope="row"><label for="ae_' . esc_attr( $nombre ) . '">' . esc_html( $etiqueta ) . '</label></th><td><select id="ae_' . esc_attr( $nombre ) . '" name="' . esc_attr( $nombre ) . '">';
			foreach ( $opciones as $k => $n ) {
				echo '<option value="' . esc_attr( $k ) . '"' . $sel( $k, $valor ) . '>' . esc_html( $n ) . '</option>'; // phpcs:ignore
			}
			echo '</select>' . ( '' !== $ayuda ? '<p class="description">' . wp_kses_post( $ayuda ) . '</p>' : '' ) . '</td></tr>';
		};

		echo '<form method="post" class="aquienvia-ajustes">';
		wp_nonce_field( 'aquienvia_ajustes' );
		echo '<p><a href="https://www.aquienvia.com/modulo-woocommerce/" target="_blank" rel="noopener">' . esc_html__( 'Manual del módulo, paso a paso', 'aquienvia' ) . '</a></p>';

		echo '<h2>' . esc_html__( 'Conexión con AquiEnvia', 'aquienvia' ) . '</h2>';
		if ( $saldo ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Conexión correcta.', 'aquienvia' ) . ' ' . ( AquiEnvia_Api::es_pruebas() ? '<strong>' . esc_html__( 'Modo de pruebas: no se crean etiquetas reales ni se cobra.', 'aquienvia' ) . '</strong> ' : '' )
				. esc_html__( 'Saldo disponible:', 'aquienvia' ) . ' <strong>' . esc_html( wc_format_decimal( $saldo['disponible'], 2 ) ) . ' €</strong> (' . esc_html__( 'reserva', 'aquienvia' ) . ' ' . esc_html( wc_format_decimal( $saldo['reserva'], 2 ) ) . ' €). '
				. esc_html( ! empty( $saldo['recarga_automatica']['activa'] ) ? __( 'Recarga automática encendida.', 'aquienvia' ) : __( 'Recarga automática apagada: si te quedas sin saldo, los envíos automáticos se pararán.', 'aquienvia' ) )
				. ( ! empty( $saldo['enlace'] ) ? ' <a href="' . esc_url( $saldo['enlace'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Ir al monedero', 'aquienvia' ) . '</a>' : '' ) . '</p></div>';
		} elseif ( '' !== $fallo ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Sin conexión:', 'aquienvia' ) . ' ' . esc_html( $fallo ) . '</p></div>';
		} else {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Pega el token de tu cuenta de AquiEnvia. Lo generas en aquienvia.com, en Mi cuenta > API. Con el token de pruebas (empieza por ae_test_) puedes probarlo todo sin crear etiquetas reales ni pagar.', 'aquienvia' ) . '</p></div>';
		}
		echo '<table class="form-table">';
		/* translators: %s: los cuatro últimos caracteres del token */
		$campo( 'token', __( 'Token', 'aquienvia' ), '', '' !== $c['token'] ? sprintf( __( 'Guardado (termina en %s). Déjalo vacío para conservarlo o pega otro para cambiarlo.', 'aquienvia' ), '<code>' . esc_html( substr( $c['token'], -4 ) ) . '</code>' ) : '', array( 'autocomplete' => 'off', 'spellcheck' => 'false', 'placeholder' => '' !== $c['token'] ? __( 'Guardado: déjalo vacío para conservarlo', 'aquienvia' ) : 'ae_live_…' ) );
		$campo( 'api_url', __( 'Dirección de la API', 'aquienvia' ), $c['api_url'], esc_html__( 'Déjala vacía. Solo se cambia para hacer pruebas con AquiEnvia.', 'aquienvia' ), array( 'placeholder' => 'https://www.aquienvia.com/v1/' ) );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Remitente (desde dónde se recogen los paquetes)', 'aquienvia' ) . '</h2><table class="form-table">';
		foreach ( array( 'nombre' => __( 'Nombre de contacto', 'aquienvia' ), 'empresa' => __( 'Empresa', 'aquienvia' ), 'direccion' => __( 'Dirección', 'aquienvia' ), 'direccion2' => __( 'Dirección (2)', 'aquienvia' ), 'cp' => __( 'Código postal', 'aquienvia' ), 'poblacion' => __( 'Población', 'aquienvia' ), 'telefono' => __( 'Teléfono', 'aquienvia' ), 'email' => __( 'Correo', 'aquienvia' ) ) as $k => $n ) {
			$campo( 'remitente_' . $k, $n, $c['remitente'][ $k ] );
		}
		$desplegable( 'remitente_pais', __( 'País', 'aquienvia' ), WC()->countries->get_countries(), $c['remitente']['pais'] );
		$campo( 'contenido', __( 'Contenido de los paquetes', 'aquienvia' ), $c['contenido'], esc_html__( 'Por ejemplo «Ropa» o «Libros». Vacío: el nombre del primer producto del pedido.', 'aquienvia' ), array( 'maxlength' => '100' ) );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Paquete', 'aquienvia' ) . '</h2><table class="form-table"><tr><th scope="row">' . esc_html__( 'Paquete por defecto', 'aquienvia' ) . '</th><td>';
		foreach ( array( 'peso' => 'kg', 'largo' => '×', 'ancho' => '×', 'alto' => 'cm' ) as $k => $u ) {
			echo '<input type="text" size="5" name="paquete_' . esc_attr( $k ) . '" value="' . esc_attr( $c['paquete'][ $k ] ) . '"> ' . esc_html( $u ) . ' ';
		}
		echo '<p class="description">' . esc_html__( 'El peso del pedido es la suma del de sus productos. Si no tienen peso, se usa este. Las medidas son las de este paquete, salvo lo de abajo.', 'aquienvia' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Medidas del producto', 'aquienvia' ) . '</th><td><label><input type="checkbox" name="medidas_producto" value="1"' . checked( $c['medidas_producto'], 1, false ) . '> ' . esc_html__( 'Si el pedido es de un solo producto con medidas, usar las suyas', 'aquienvia' ) . '</label></td></tr>';
		$desplegable( 'recogida', __( 'Recogida', 'aquienvia' ), array( 'cualquiera' => __( 'Cualquiera: que pasen a recogerlo o llevarlo yo a una oficina', 'aquienvia' ), 'domicilio' => __( 'Que pasen a recogerlo', 'aquienvia' ), 'oficina' => __( 'Lo llevo yo a una oficina o punto', 'aquienvia' ) ), $c['recogida'], esc_html__( 'Para las reglas y los envíos automáticos. En el pedido se ven siempre todas las opciones.', 'aquienvia' ) );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Reglas: qué envío se elige solo', 'aquienvia' ) . '</h2><p>' . esc_html__( 'Para los envíos automáticos y en lote, y la opción marcada en el pedido. Gana la primera regla que encaja con la zona del pedido (las zonas de tu tienda) y su peso. Los pedidos con entrega en punto van siempre con el transportista del punto.', 'aquienvia' ) . '</p>';
		echo '<table class="widefat striped" id="ae_reglas" style="max-width:900px"><thead><tr><th>' . esc_html__( 'Zona', 'aquienvia' ) . '</th><th>' . esc_html__( 'Hasta (kg)', 'aquienvia' ) . '</th><th>' . esc_html__( 'Envío', 'aquienvia' ) . '</th><th>' . esc_html__( 'Servicio', 'aquienvia' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( (array) $c['reglas'] as $r ) {
			echo $fila_regla( $r ); // phpcs:ignore
		}
		echo '</tbody></table><template id="ae_regla_nueva">' . $fila_regla( array( 'zona' => 0, 'peso_hasta' => 0, 'criterio' => 'barato', 'servicio' => '' ) ) . '</template>'; // phpcs:ignore
		echo '<p><button type="button" class="button" id="ae_regla_mas">' . esc_html__( 'Añadir regla', 'aquienvia' ) . '</button></p>';
		if ( ! $servicios ) {
			echo '<p class="description">' . esc_html__( 'Para elegir un servicio concreto, guarda antes el token y el código postal del remitente: la lista sale de AquiEnvia.', 'aquienvia' ) . '</p>';
		}
		echo '<table class="form-table">';
		$desplegable( 'regla_defecto', __( 'Si ninguna regla encaja', 'aquienvia' ), array( 'barato' => __( 'El más barato', 'aquienvia' ), 'rapido' => __( 'El más rápido', 'aquienvia' ), 'manual' => __( 'Marcar el pedido para elegir a mano', 'aquienvia' ) ), $c['regla_defecto'] );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Envío automático y estados', 'aquienvia' ) . '</h2><table class="form-table">';
		$con_nunca = array_merge( array( '' => __( '— Nunca —', 'aquienvia' ) ), $estados );
		$desplegable( 'estado_auto', __( 'Crear el envío al pasar a', 'aquienvia' ), $con_nunca, $c['estado_auto'], esc_html__( 'Cuando un pedido pase a este estado, se crea su envío con la regla, con la etiqueta y el seguimiento. Si no se puede (regla, saldo, punto), el pedido queda marcado.', 'aquienvia' ) );
		$desplegable( 'estado_creado', __( 'Al crear el envío, pasar a', 'aquienvia' ), $con_nunca, $c['estado_creado'], esc_html__( 'Opcional. Por ejemplo «Completado»: WooCommerce manda al cliente el correo, que lleva el seguimiento.', 'aquienvia' ) );
		$desplegable( 'estado_entregado', __( 'Al entregarse, pasar a', 'aquienvia' ), $con_nunca, $c['estado_entregado'], esc_html__( 'Opcional. Lo pone la tarea de seguimiento cuando el transportista lo da por entregado.', 'aquienvia' ) );
		$desplegable( 'formato', __( 'Etiquetas en lote', 'aquienvia' ), array( 'a4' => __( 'A4: cuatro etiquetas por hoja', 'aquienvia' ), '10x15' => __( '10 × 15 cm: una por página (impresora de etiquetas)', 'aquienvia' ) ), $c['formato'] );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Entrega en punto en el pago', 'aquienvia' ) . '</h2><p>' . wp_kses_post( sprintf(
			/* translators: %s: enlace a WooCommerce > Ajustes > Envío */
			__( 'Añade los métodos «Correos: recogida en oficina o CityPaq», «GLS ParcelShop: recogida en tienda» y «UPS Access Point: recogida en punto» a tus zonas en %s. Salen en el pago con el precio de AquiEnvia (sin IVA, más el impuesto si el método está sujeto a impuestos) y el comprador elige el punto en una lista y en un mapa.', 'aquienvia' ),
			'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping' ) ) . '">' . esc_html__( 'WooCommerce > Ajustes > Envío', 'aquienvia' ) . '</a>'
		) ) . '</p><table class="form-table"><tr><th scope="row">' . esc_html__( 'Mapa', 'aquienvia' ) . '</th><td><label><input type="checkbox" name="mapa" value="1"' . checked( $c['mapa'], 1, false ) . '> ' . esc_html__( 'Enseñar los puntos también en un mapa (OpenStreetMap)', 'aquienvia' ) . '</label></td></tr></table>';

		echo '<h2>' . esc_html__( 'Pie de la tienda', 'aquienvia' ) . '</h2><table class="form-table"><tr><th scope="row">' . esc_html__( 'Pedidos enviados por aquienvia.com', 'aquienvia' ) . '</th><td><label><input type="checkbox" name="pie" value="1"' . checked( $c['pie'], 1, false ) . '> ' . esc_html__( 'Poner «Pedidos enviados por aquienvia.com», en letra pequeña y con el enlace a AquiEnvia, al pie de todas las páginas de la tienda', 'aquienvia' ) . '</label></td></tr></table>';

		submit_button( __( 'Guardar', 'aquienvia' ), 'primary', 'aquienvia_guardar' );

		echo '<h2>' . esc_html__( 'Seguimiento de los envíos', 'aquienvia' ) . '</h2><p>' . esc_html__( 'El estado de cada envío se consulta al abrir el pedido y con una tarea cada 15 minutos, que hace WordPress solo. Si tu servidor tiene cron, puedes llamarla también así, con el token en la cabecera X-AquiEnvia-Token:', 'aquienvia' ) . '</p>';
		echo '<pre class="ae-cron">curl -s -H "X-AquiEnvia-Token: ' . esc_html( $c['cron_token'] ) . '" "' . esc_html( rest_url( 'aquienvia/v1/seguimiento' ) ) . '"</pre>';
		echo '<p><button type="submit" name="aquienvia_cron_token" class="button" onclick="return confirm(\'' . esc_js( __( 'La tarea que tengas programada dejará de funcionar hasta que le pongas el token nuevo. ¿Seguir?', 'aquienvia' ) ) . '\');">' . esc_html__( 'Cambiar el token de la tarea', 'aquienvia' ) . '</button></p>';
		echo '<p>' . esc_html__( 'Además, AquiEnvia puede avisar a la tienda en el momento en que cambia el estado de un envío (recogido, en reparto, entregado, incidencia). Tu cuenta tiene una sola dirección para estos avisos.', 'aquienvia' ) . '</p>';
		if ( null === $webhook ) {
			echo '<p class="description">' . esc_html__( 'Guarda antes el token.', 'aquienvia' ) . '</p>';
		} elseif ( rest_url( 'aquienvia/v1/aviso' ) === $webhook && '' !== $c['webhook_secreto'] ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Activados: AquiEnvia avisa a esta tienda.', 'aquienvia' ) . '</p></div>';
		} else {
			if ( '' !== $webhook ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Ahora tu cuenta manda los avisos a:', 'aquienvia' ) . ' <code>' . esc_html( $webhook ) . '</code><br><label><input type="checkbox" name="webhook_reemplazar" value="1"> ' . esc_html__( 'Cambiarlo a esta tienda (esa dirección dejará de recibirlos)', 'aquienvia' ) . '</label></p></div>';
			}
			echo '<p><button type="submit" name="aquienvia_webhook" class="button">' . esc_html__( 'Recibir los avisos en esta tienda', 'aquienvia' ) . '</button></p>';
		}
		echo '</form>';
		wp_enqueue_script( 'aquienvia-ajustes', AQUIENVIA_URL . 'assets/js/ajustes.js', array(), AQUIENVIA_VERSION, true );
	}

	/* ---------------------------------------------------------------- envíos en lote */

	private static function pagina_envios() {
		$c         = AquiEnvia_Ajustes::todos();
		$resultado = array();
		$creados   = array();
		if ( '' === (string) $c['token'] || '' === (string) $c['remitente']['cp'] ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Para crear envíos, configura antes el módulo (token y remitente).', 'aquienvia' ) . ' <a href="' . esc_url( self::url( 'ajustes' ) ) . '">' . esc_html__( 'Configurar', 'aquienvia' ) . '</a></p></div>';
		}
		if ( isset( $_POST['aquienvia_lote'] ) && check_admin_referer( 'aquienvia_lote' ) ) {
			$ids = array_map( 'intval', isset( $_POST['pedidos'] ) ? (array) $_POST['pedidos'] : array() );
			if ( ! $ids ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Marca los pedidos que quieres enviar.', 'aquienvia' ) . '</p></div>';
			} else {
				@set_time_limit( 0 ); // phpcs:ignore
				$e = new AquiEnvia_Envios();
				foreach ( $ids as $id ) {
					$o = wc_get_order( $id );
					if ( ! $o ) {
						continue;
					}
					$r           = $e->crear( $id );
					$resultado[] = array( 'id' => $id, 'numero' => $o->get_order_number(), 'ok' => $r['ok'], 'mensaje' => $r['mensaje'] );
					if ( $r['ok'] && $r['fila'] ) {
						$creados[] = (int) $r['fila']['id'];
					}
				}
				/* translators: 1: creados, 2: total */
				echo '<div class="notice notice-success inline"><p>' . esc_html( sprintf( __( '%1$d de %2$d envíos creados. Las etiquetas tardan unos segundos: después márcalas abajo y bájalas en un PDF.', 'aquienvia' ), count( $creados ), count( $resultado ) ) ) . '</p></div>';
			}
		} elseif ( isset( $_POST['aquienvia_actualizar'] ) && check_admin_referer( 'aquienvia_lote' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
			$n = ( new AquiEnvia_Envios() )->pasada( 200 );
			/* translators: %d: envíos consultados */
			echo '<div class="notice notice-success inline"><p>' . esc_html( sprintf( __( 'Estados actualizados: %d envíos consultados.', 'aquienvia' ), $n ) ) . '</p></div>';
		}
		if ( isset( $_GET['ae_error'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['ae_error'] ) ) ) . '</p></div>';
		}
		if ( $resultado ) {
			echo '<h2>' . esc_html__( 'Resultado', 'aquienvia' ) . '</h2><ul>';
			foreach ( $resultado as $r ) {
				echo '<li class="' . ( $r['ok'] ? 'ae-ok' : 'ae-mal' ) . '"><a href="' . esc_url( self::enlace_pedido( $r['id'] ) ) . '">#' . esc_html( $r['numero'] ) . '</a>: ' . esc_html( $r['mensaje'] ) . '</li>';
			}
			echo '</ul>';
		}

		// Pedidos para enviar: en el estado elegido, de los últimos 60 días y sin envío vivo
		global $wpdb;
		$estados = AquiEnvia_Ajustes::estados();
		$estado  = isset( $_REQUEST['estado'] ) ? sanitize_key( wp_unslash( $_REQUEST['estado'] ) ) : ( '' !== (string) $c['estado_auto'] ? $c['estado_auto'] : 'processing' );
		$estado  = isset( $estados[ $estado ] ) ? $estado : 'processing';
		$con     = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT id_order FROM %i WHERE estado NOT IN ('cancelado', 'sin_etiqueta')", AquiEnvia_Ajustes::tabla() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia del plugin, sin cache de objetos que valga aqui
		$pedidos = array_filter( wc_get_orders( array( 'status' => $estado, 'limit' => 500, 'orderby' => 'date', 'order' => 'DESC', 'date_created' => '>' . ( time() - 60 * DAY_IN_SECONDS ) ) ), function ( $o ) use ( $con ) {
			return ! in_array( $o->get_id(), $con, true );
		} );
		echo '<form method="post">';
		wp_nonce_field( 'aquienvia_lote' );
		echo '<h2>' . esc_html__( 'Pedidos para enviar', 'aquienvia' ) . ' (' . count( $pedidos ) . ')</h2><p>' . esc_html__( 'Pedidos de los últimos 60 días en el estado', 'aquienvia' ) . ' <select name="estado" onchange="window.location=\'' . esc_js( self::url( 'envios' ) ) . '&estado=\'+this.value">';
		foreach ( $estados as $k => $n ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $k, $estado, false ) . '>' . esc_html( $n ) . '</option>';
		}
		echo '</select> ' . esc_html__( 'y sin envío de AquiEnvia. Cada uno se crea con su regla (o con el punto que eligió el comprador). Los que no se pueden quedan marcados con el motivo.', 'aquienvia' ) . '</p>';
		if ( $pedidos ) {
			echo '<table class="widefat striped"><thead><tr><td class="check-column"><input type="checkbox" onclick="var c=this.checked;document.querySelectorAll(\'.ae-pedido\').forEach(function(x){x.checked=c;});"></td><th>' . esc_html__( 'Pedido', 'aquienvia' ) . '</th><th>' . esc_html__( 'Fecha', 'aquienvia' ) . '</th><th>' . esc_html__( 'Cliente', 'aquienvia' ) . '</th><th>' . esc_html__( 'Destino', 'aquienvia' ) . '</th><th>' . esc_html__( 'Método de envío', 'aquienvia' ) . '</th><th>' . esc_html__( 'Aviso', 'aquienvia' ) . '</th></tr></thead><tbody>';
			foreach ( $pedidos as $o ) {
				$d  = AquiEnvia_Envios::destino( $o );
				$av = $o->get_meta( '_aquienvia_aviso' );
				echo '<tr><th class="check-column"><input type="checkbox" class="ae-pedido" name="pedidos[]" value="' . (int) $o->get_id() . '"></th><td><a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . esc_html( $o->get_order_number() ) . '</a></td><td>' . esc_html( wc_format_datetime( $o->get_date_created(), 'Y-m-d H:i' ) ) . '</td><td>' . esc_html( $o->get_formatted_billing_full_name() ) . '</td><td>' . esc_html( $d['cp'] . ' ' . ( $o->get_shipping_city() ? $o->get_shipping_city() : $o->get_billing_city() ) . ' (' . $d['pais'] . ')' ) . '</td><td>' . esc_html( $o->get_shipping_method() ) . '</td><td class="ae-mal">' . esc_html( is_array( $av ) ? $av['mensaje'] : '' ) . '</td></tr>';
			}
			echo '</tbody></table><p><button type="submit" name="aquienvia_lote" class="button button-primary" onclick="return confirm(\'' . esc_js( __( 'Se crearán y se pagarán con tu monedero los envíos de los pedidos marcados. ¿Seguir?', 'aquienvia' ) ) . '\');">' . esc_html__( 'Crear los envíos de los marcados', 'aquienvia' ) . '</button></p>';
		} else {
			echo '<p class="description">' . esc_html__( 'No hay pedidos en ese estado sin envío.', 'aquienvia' ) . '</p>';
		}
		echo '</form>';

		// Pedidos marcados
		$marcados = wc_get_orders( array( 'limit' => 200, 'meta_key' => '_aquienvia_aviso', 'meta_compare' => 'EXISTS', 'orderby' => 'date', 'order' => 'DESC' ) ); // phpcs:ignore
		if ( $marcados ) {
			echo '<h2>' . esc_html__( 'Pedidos marcados para mirar a mano', 'aquienvia' ) . ' (' . count( $marcados ) . ')</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Pedido', 'aquienvia' ) . '</th><th>' . esc_html__( 'Fecha', 'aquienvia' ) . '</th><th>' . esc_html__( 'Motivo', 'aquienvia' ) . '</th></tr></thead><tbody>';
			foreach ( $marcados as $o ) {
				$av = $o->get_meta( '_aquienvia_aviso' );
				echo '<tr><td><a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . esc_html( $o->get_order_number() ) . '</a></td><td>' . esc_html( isset( $av['fecha'] ) ? $av['fecha'] : '' ) . '</td><td>' . esc_html( isset( $av['mensaje'] ) ? $av['mensaje'] : '' ) . ( ! empty( $av['enlace'] ) ? ' <a href="' . esc_url( $av['enlace'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Abrir', 'aquienvia' ) . '</a>' : '' ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		// Envíos recientes y etiquetas en un PDF
		$envios = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE date_add > %s ORDER BY id DESC LIMIT 300', AquiEnvia_Ajustes::tabla(), gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia del plugin, sin cache de objetos que valga aqui
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" target="_blank"><input type="hidden" name="action" value="aquienvia_etiquetas">';
		wp_nonce_field( 'aquienvia_etiquetas' );
		echo '<h2>' . esc_html__( 'Envíos de los últimos 30 días', 'aquienvia' ) . ' (' . count( $envios ) . ')</h2>';
		if ( $envios ) {
			echo '<table class="widefat striped"><thead><tr><td class="check-column"><input type="checkbox" onclick="var c=this.checked;document.querySelectorAll(\'.ae-envio-lote\').forEach(function(x){if(!x.disabled){x.checked=c;}});"></td><th>' . esc_html__( 'Pedido', 'aquienvia' ) . '</th><th>' . esc_html__( 'Envío', 'aquienvia' ) . '</th><th>' . esc_html__( 'Transportista', 'aquienvia' ) . '</th><th>' . esc_html__( 'Estado', 'aquienvia' ) . '</th><th>' . esc_html__( 'Seguimiento', 'aquienvia' ) . '</th><th>' . esc_html__( 'Precio', 'aquienvia' ) . '</th></tr></thead><tbody>';
			foreach ( $envios as $f ) {
				$o   = wc_get_order( (int) $f['id_order'] );
				$off = in_array( $f['estado'], array( 'cancelado', 'sin_etiqueta' ), true );
				echo '<tr><th class="check-column"><input type="checkbox" class="ae-envio-lote" name="envios[]" value="' . (int) $f['id'] . '"' . ( in_array( (int) $f['id'], $creados, true ) ? ' checked' : '' ) . ( $off ? ' disabled' : '' ) . '></th>'
					. '<td>' . ( $o ? '<a href="' . esc_url( $o->get_edit_order_url() ) . '" target="_self">#' . esc_html( $o->get_order_number() ) . '</a>' : '#' . (int) $f['id_order'] ) . '</td>'
					. '<td>' . esc_html( $f['referencia'] ) . ( 'pruebas' === $f['modo'] ? ' <span class="ae-prueba">' . esc_html__( 'prueba', 'aquienvia' ) . '</span>' : '' ) . '</td>'
					. '<td>' . esc_html( $f['transportista'] . ' · ' . $f['servicio'] ) . '</td><td>' . esc_html( $f['estado_texto'] . ( '' !== $f['transporte_texto'] ? ' · ' . $f['transporte_texto'] : '' ) ) . '</td>'
					. '<td>' . ( '' !== $f['enlace'] ? '<a href="' . esc_url( $f['enlace'] ) . '" target="_blank" rel="noopener">' . esc_html( $f['seguimiento'] ) . '</a>' : esc_html( $f['seguimiento'] ) ) . '</td><td>' . esc_html( wc_format_decimal( $f['total'], 2 ) ) . ' €</td></tr>';
			}
			/* translators: %d: máximo de etiquetas por PDF */
			echo '</tbody></table><p><button type="submit" class="button button-primary">' . esc_html__( 'Bajar las etiquetas de los marcados en un PDF', 'aquienvia' ) . '</button> <span class="description">' . esc_html( sprintf( __( 'Como mucho %d por PDF. Los que aún no tienen etiqueta no van, y el nombre del fichero dice cuántos faltan.', 'aquienvia' ), AquiEnvia_Envios::MAX_ETIQUETAS ) ) . '</span></p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Todavía no hay envíos.', 'aquienvia' ) . '</p>';
		}
		echo '</form><form method="post">';
		wp_nonce_field( 'aquienvia_lote' );
		echo '<p><button type="submit" name="aquienvia_actualizar" class="button">' . esc_html__( 'Actualizar ahora el estado de los envíos', 'aquienvia' ) . '</button></p></form>';
	}

	/* ================================================================ caja del pedido */

	public static function caja() {
		$pantallas = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$pantallas[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $pantallas ) as $p ) {
			add_meta_box( 'aquienvia-caja', 'AquiEnvia', array( __CLASS__, 'pintar_caja' ), $p, 'normal', 'high' );
		}
	}

	public static function pintar_caja( $objeto ) {
		$order = $objeto instanceof WC_Order ? $objeto : wc_get_order( $objeto->ID );
		if ( ! $order ) {
			return;
		}
		wp_enqueue_style( 'aquienvia-admin', AQUIENVIA_URL . 'assets/css/admin.css', array(), AQUIENVIA_VERSION );
		wp_enqueue_script( 'aquienvia-pedido', AQUIENVIA_URL . 'assets/js/pedido.js', array(), AQUIENVIA_VERSION, true );
		wp_localize_script( 'aquienvia-pedido', 'aquienviaPedido', array( 'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'aquienvia_pedido' ), 'textos' => self::textos_pedido() ) );
		$c        = AquiEnvia_Ajustes::todos();
		$activo   = AquiEnvia_Envios::envio_activo( $order->get_id() );
		$e        = new AquiEnvia_Envios();
		// Al abrir el pedido se mira el estado del envío (si no se ha mirado en los últimos 10 minutos)
		if ( $activo && strtotime( $activo['date_upd'] ) < strtotime( current_time( 'mysql' ) ) - 600 && ! in_array( $activo['transporte'], AquiEnvia_Ajustes::TRANSPORTE_FINAL, true ) ) {
			$n      = $e->consultar( $activo );
			$activo = $n ? $n : $activo;
		}
		$punto    = AquiEnvia_Envios::punto_pedido( $order );
		$punto_tr = AquiEnvia_Ajustes::punto_de_pedido( $order );
		$aviso    = $order->get_meta( '_aquienvia_aviso' );
		echo '<div class="aquienvia-caja" id="aquienvia-pedido" data-order="' . (int) $order->get_id() . '" data-punto="' . esc_attr( $punto ? $punto['id'] : '' ) . '" data-punto-cp="' . esc_attr( $punto && isset( $punto['datos']['cp'] ) ? $punto['datos']['cp'] : '' ) . '">';
		if ( AquiEnvia_Api::es_pruebas() ) {
			echo '<p><span class="ae-prueba">' . esc_html__( 'Modo de pruebas', 'aquienvia' ) . '</span></p>';
		}
		if ( '' === (string) $c['token'] || '' === (string) $c['remitente']['cp'] ) {
			echo '<p>' . esc_html__( 'Para crear envíos, configura antes el módulo (token y remitente).', 'aquienvia' ) . ' <a href="' . esc_url( self::url( 'ajustes' ) ) . '">' . esc_html__( 'Configurar', 'aquienvia' ) . '</a></p></div>';
			return;
		}
		if ( is_array( $aviso ) ) {
			echo '<div class="notice notice-warning inline ae-aviso"><p><strong>' . esc_html__( 'Necesita que lo mires:', 'aquienvia' ) . '</strong> ' . esc_html( $aviso['mensaje'] )
				. ( ! empty( $aviso['enlace'] ) ? ' <a href="' . esc_url( $aviso['enlace'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Abrir', 'aquienvia' ) . '</a>' : '' )
				. ' <button type="button" class="button-link ae-quitar-aviso">' . esc_html__( 'Quitar el aviso', 'aquienvia' ) . '</button></p></div>';
		}
		if ( $punto && '' !== $punto_tr ) {
			echo '<p class="ae-punto-comprador"><span class="dashicons dashicons-location"></span> <strong>' . esc_html__( 'Punto elegido por el comprador:', 'aquienvia' ) . '</strong> ' . esc_html( $punto['datos']['nombre'] . ' — ' . $punto['datos']['direccion'] . ', ' . $punto['datos']['cp'] . ' ' . $punto['datos']['poblacion'] ) . '</p>';
		}
		if ( $activo ) {
			$docs = explode( ',', (string) $activo['documentos'] );
			$doc  = function ( $tipo ) use ( $activo ) {
				return wp_nonce_url( add_query_arg( array( 'action' => 'aquienvia_documento', 'id' => (int) $activo['id'], 'tipo' => $tipo ), admin_url( 'admin-post.php' ) ), 'aquienvia_documento' );
			};
			echo '<table class="widefat ae-envio"><tbody>'
				. '<tr><th>' . esc_html__( 'Envío', 'aquienvia' ) . '</th><td>' . esc_html( $activo['referencia'] ) . ( 'pruebas' === $activo['modo'] ? ' <span class="ae-prueba">' . esc_html__( 'prueba', 'aquienvia' ) . '</span>' : '' ) . '</td></tr>'
				. '<tr><th>' . esc_html__( 'Transportista', 'aquienvia' ) . '</th><td>' . esc_html( $activo['transportista'] . ' · ' . $activo['servicio'] ) . ( 'punto' === $activo['entrega'] ? ' · ' . esc_html__( 'entrega en punto', 'aquienvia' ) : '' ) . '</td></tr>'
				. '<tr><th>' . esc_html__( 'Estado', 'aquienvia' ) . '</th><td>' . esc_html( $activo['estado_texto'] . ( '' !== $activo['transporte_texto'] ? ' · ' . $activo['transporte_texto'] : '' ) ) . '</td></tr>'
				. '<tr><th>' . esc_html__( 'Seguimiento', 'aquienvia' ) . '</th><td>' . ( '' === $activo['seguimiento'] ? '—' : ( '' !== $activo['enlace'] ? '<a href="' . esc_url( $activo['enlace'] ) . '" target="_blank" rel="noopener">' . esc_html( $activo['seguimiento'] ) . '</a>' : esc_html( $activo['seguimiento'] ) ) ) . '</td></tr>'
				. '<tr><th>' . esc_html__( 'Precio', 'aquienvia' ) . '</th><td>' . esc_html( wc_format_decimal( $activo['total'], 2 ) ) . ' € ' . esc_html__( 'con IVA', 'aquienvia' ) . ' (' . esc_html( wc_format_decimal( $activo['base'], 2 ) ) . ' € ' . esc_html__( 'sin IVA', 'aquienvia' ) . ')</td></tr>'
				. '</tbody></table><p class="ae-botones">';
			if ( in_array( 'etiqueta', $docs, true ) ) {
				echo '<a class="button button-primary" target="_blank" href="' . esc_url( $doc( 'etiqueta' ) ) . '">' . esc_html__( 'Etiqueta', 'aquienvia' ) . '</a> ';
			}
			if ( in_array( 'qr', $docs, true ) ) {
				echo '<a class="button" target="_blank" href="' . esc_url( $doc( 'qr' ) ) . '">' . esc_html__( 'Código QR', 'aquienvia' ) . '</a> ';
			}
			if ( in_array( 'factura', $docs, true ) ) {
				echo '<a class="button" target="_blank" href="' . esc_url( $doc( 'factura' ) ) . '">' . esc_html__( 'Factura', 'aquienvia' ) . '</a> ';
			}
			echo '<button type="button" class="button ae-actualizar">' . esc_html__( 'Actualizar estado', 'aquienvia' ) . '</button> ';
			if ( (int) $activo['cancelable'] ) {
				echo '<button type="button" class="button ae-cancelar">' . esc_html__( 'Cancelar envío', 'aquienvia' ) . '</button>';
			}
			echo '</p>';
			if ( 'pagado' === $activo['estado'] ) {
				echo '<p class="description">' . esc_html__( 'La etiqueta tarda unos segundos: pulsa «Actualizar estado».', 'aquienvia' ) . '</p>';
			}
		} else {
			echo '<div class="ae-opciones"><button type="button" class="button button-primary ae-ver-opciones">' . esc_html__( 'Ver opciones de envío', 'aquienvia' ) . '</button></div>';
		}
		$todos = AquiEnvia_Envios::envios_pedido( $order->get_id() );
		$antes = array_filter( $todos, function ( $f ) use ( $activo ) {
			return ! $activo || (int) $f['id'] !== (int) $activo['id'];
		} );
		if ( $antes ) {
			echo '<details class="ae-historial"><summary>' . esc_html__( 'Envíos anteriores de este pedido', 'aquienvia' ) . '</summary><ul>';
			foreach ( $antes as $f ) {
				echo '<li>' . esc_html( $f['date_add'] . ' · ' . $f['referencia'] . ' · ' . $f['transportista'] . ' · ' . $f['estado_texto'] ) . '</li>';
			}
			echo '</ul></details>';
		}
		echo '<div class="ae-mensaje"></div></div>';
	}

	public static function textos_pedido() {
		return array(
			'cargando' => __( 'Consultando AquiEnvia…', 'aquienvia' ), 'ver_opciones' => __( 'Ver opciones de envío', 'aquienvia' ), 'recalcular' => __( 'Volver a calcular', 'aquienvia' ),
			'transportista' => __( 'Transportista y servicio', 'aquienvia' ), 'recogida' => __( 'Recogida', 'aquienvia' ), 'entrega' => __( 'Entrega', 'aquienvia' ), 'plazo' => __( 'Plazo', 'aquienvia' ),
			'fechas' => __( 'Recogida / entrega', 'aquienvia' ), 'precio' => __( 'Precio', 'aquienvia' ), 'sin_iva' => __( 'sin IVA', 'aquienvia' ), 'con_iva' => __( 'con IVA', 'aquienvia' ),
			'domicilio' => __( 'En domicilio', 'aquienvia' ), 'oficina' => __( 'Lo llevas a una oficina', 'aquienvia' ), 'punto' => __( 'En un punto', 'aquienvia' ), 'regla' => __( 'La de tu regla', 'aquienvia' ),
			'peso' => __( 'Peso (kg)', 'aquienvia' ), 'medidas' => __( 'Medidas (cm)', 'aquienvia' ), 'contenido' => __( 'Contenido', 'aquienvia' ), 'elige_punto' => __( 'Punto de entrega', 'aquienvia' ),
			'cargar_puntos' => __( 'Ver puntos', 'aquienvia' ), 'sin_puntos' => __( 'No hay puntos cerca de ese código postal.', 'aquienvia' ), 'cp_puntos' => __( 'Código postal de los puntos', 'aquienvia' ),
			'crear' => __( 'Crear envío', 'aquienvia' ), 'creando' => __( 'Creando el envío…', 'aquienvia' ), 'elige_oferta' => __( 'Elige una opción de envío.', 'aquienvia' ), 'falta_punto' => __( 'Elige el punto de entrega.', 'aquienvia' ),
			'confirmar_cancelar' => __( '¿Cancelar este envío? Se anula la etiqueta y el importe vuelve a tu monedero.', 'aquienvia' ), 'error' => __( 'No se ha podido hacer:', 'aquienvia' ),
			'ir_monedero' => __( 'Ir al monedero', 'aquienvia' ), 'km' => __( 'km', 'aquienvia' ),
		);
	}

	/* ---------------------------------------------------------------- llamadas de la caja del pedido */

	private static function pedido_ajax() {
		if ( ! check_ajax_referer( 'aquienvia_pedido', 'nonce', false ) || ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json( array( 'ok' => false, 'mensaje' => __( 'No tienes permiso.', 'aquienvia' ) ), 403 );
		}
		$order = wc_get_order( isset( $_POST['id_order'] ) ? (int) $_POST['id_order'] : 0 );
		if ( ! $order ) {
			wp_send_json( array( 'ok' => false, 'mensaje' => __( 'No existe ese pedido.', 'aquienvia' ) ) );
		}
		return $order;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- todo lo de abajo pasa antes por pedido_ajax(), que comprueba nonce y permiso

	private static function paquete_post() {
		$p = array();
		foreach ( array( 'peso', 'largo', 'ancho', 'alto' ) as $k ) {
			$v = isset( $_POST[ $k ] ) ? (float) str_replace( ',', '.', sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) ) : 0;
			if ( $v <= 0 ) {
				return array();
			}
			$p[ $k ] = $v;
		}
		return $p;
	}

	public static function ajax_opciones() {
		$order = self::pedido_ajax();
		wp_send_json( ( new AquiEnvia_Envios() )->opciones( $order, self::paquete_post() ) );
	}

	public static function ajax_puntos() {
		$order = self::pedido_ajax();
		$tr    = isset( $_POST['transportista'] ) ? sanitize_key( wp_unslash( $_POST['transportista'] ) ) : '';
		if ( ! in_array( $tr, AquiEnvia_Ajustes::PUNTOS, true ) ) {
			wp_send_json( array( 'ok' => false, 'mensaje' => __( 'Ese transportista no tiene entrega en punto en AquiEnvia.', 'aquienvia' ) ) );
		}
		$d  = AquiEnvia_Envios::destino( $order );
		$cp = isset( $_POST['cp'] ) ? sanitize_text_field( wp_unslash( $_POST['cp'] ) ) : '';
		$r  = ( new AquiEnvia_Envios() )->puntos( $tr, $d['pais'], '' !== $cp ? $cp : $d['cp'] );
		wp_send_json( $r['ok'] ? array( 'ok' => true, 'puntos' => (array) $r['datos']['puntos'] ) : array( 'ok' => false, 'mensaje' => AquiEnvia_Api::texto_error( $r ) ) );
	}

	public static function ajax_crear() {
		$order = self::pedido_ajax();
		$e     = new AquiEnvia_Envios();
		$t     = function ( $k ) {
			return isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : '';
		};
		$op    = array( 'cotizacion' => $t( 'cotizacion' ), 'oferta' => $t( 'oferta' ), 'entrega' => 'punto' === $t( 'entrega' ) ? 'punto' : 'domicilio', 'contenido' => $t( 'contenido' ), 'paquete' => self::paquete_post() );
		if ( 'punto' === $op['entrega'] ) {
			$op['punto']    = $t( 'punto' );
			$op['punto_cp'] = $t( 'punto_cp' );
			// El punto elegido aquí pasa a ser el del pedido (lo ve el cliente en su cuenta y en los correos)
			$tr = $t( 'transportista' );
			if ( '' !== $op['punto'] && in_array( $tr, AquiEnvia_Ajustes::PUNTOS, true ) ) {
				$d = AquiEnvia_Envios::destino( $order );
				$r = $e->puntos( $tr, $d['pais'], '' !== $op['punto_cp'] ? $op['punto_cp'] : $d['cp'] );
				foreach ( $r['ok'] ? (array) $r['datos']['puntos'] : array() as $p ) {
					if ( (string) $p['id'] === $op['punto'] ) {
						AquiEnvia_Envios::guardar_punto( $order, $tr, $p );
						break;
					}
				}
			}
		}
		$r = $e->crear( $order->get_id(), $op );
		wp_send_json( array( 'ok' => $r['ok'], 'mensaje' => $r['mensaje'], 'enlace' => $r['enlace'] ) );
	}

	// phpcs:enable WordPress.Security.NonceVerification.Missing

	public static function ajax_cancelar() {
		$order = self::pedido_ajax();
		$f     = AquiEnvia_Envios::envio_activo( $order->get_id() );
		if ( ! $f ) {
			wp_send_json( array( 'ok' => false, 'mensaje' => __( 'El pedido no tiene ningún envío vivo.', 'aquienvia' ) ) );
		}
		wp_send_json( ( new AquiEnvia_Envios() )->cancelar( $f ) );
	}

	public static function ajax_actualizar() {
		$order = self::pedido_ajax();
		$f     = AquiEnvia_Envios::envio_activo( $order->get_id() );
		$n     = $f ? ( new AquiEnvia_Envios() )->consultar( $f ) : null;
		wp_send_json( array( 'ok' => null !== $n, 'mensaje' => null !== $n ? '' : __( 'AquiEnvia no contesta ahora. Inténtalo de nuevo en unos minutos.', 'aquienvia' ) ) );
	}

	public static function ajax_quitar_aviso() {
		$order = self::pedido_ajax();
		AquiEnvia_Ajustes::quitar_aviso( $order );
		wp_send_json( array( 'ok' => true ) );
	}

	/* ---------------------------------------------------------------- descargas */

	private static function enviar_fichero( $cuerpo, $mime, $nombre ) {
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: inline; filename="' . preg_replace( '/[^A-Za-z0-9._-]/', '', $nombre ) . '"' );
		header( 'Content-Length: ' . strlen( $cuerpo ) );
		echo $cuerpo; // phpcs:ignore
		exit;
	}

	private static function volver_con_error( $mensaje ) {
		wp_safe_redirect( self::url( 'envios', array( 'ae_error' => rawurlencode( $mensaje ) ) ) );
		exit;
	}

	public static function descargar_documento() {
		check_admin_referer( 'aquienvia_documento' );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'No tienes permiso.', 'aquienvia' ) );
		}
		$f = AquiEnvia_Envios::envio( isset( $_GET['id'] ) ? (int) $_GET['id'] : 0 );
		if ( ! $f ) {
			self::volver_con_error( __( 'No existe ese envío.', 'aquienvia' ) );
		}
		$tipo = isset( $_GET['tipo'] ) ? sanitize_key( wp_unslash( $_GET['tipo'] ) ) : 'etiqueta';
		$r    = ( new AquiEnvia_Envios() )->documento( $f, $tipo );
		if ( ! $r['ok'] ) {
			self::volver_con_error( $r['mensaje'] );
		}
		self::enviar_fichero( $r['cuerpo'], $r['mime'], $tipo . '-' . $f['referencia'] . ( 'image/png' === $r['mime'] ? '.png' : '.pdf' ) );
	}

	public static function descargar_etiquetas() {
		check_admin_referer( 'aquienvia_etiquetas' );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'No tienes permiso.', 'aquienvia' ) );
		}
		$ids = array_filter( array_map( 'intval', isset( $_POST['envios'] ) ? (array) $_POST['envios'] : array() ) );
		if ( ! $ids ) {
			self::volver_con_error( __( 'Marca los envíos de los que quieres las etiquetas.', 'aquienvia' ) );
		}
		if ( count( $ids ) > AquiEnvia_Envios::MAX_ETIQUETAS ) {
			/* translators: %d: máximo de envíos por PDF */
			self::volver_con_error( sprintf( __( 'Como mucho %d envíos en cada PDF: márcalos en varias veces.', 'aquienvia' ), AquiEnvia_Envios::MAX_ETIQUETAS ) );
		}
		global $wpdb;
		$en      = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$codigos = (array) $wpdb->get_col( $wpdb->prepare( "SELECT envio FROM %i WHERE id IN ($en)", array_merge( array( AquiEnvia_Ajustes::tabla() ), $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabla propia; $en son solo marcadores %d
		$r       = ( new AquiEnvia_Envios() )->etiquetas( $codigos );
		if ( ! $r['ok'] ) {
			self::volver_con_error( $r['mensaje'] );
		}
		// Los que aún no tenían etiqueta no van: se dice en el nombre del fichero (la descarga no puede enseñar un aviso)
		self::enviar_fichero( $r['cuerpo'], 'application/pdf', 'etiquetas-' . gmdate( 'Ymd-His' ) . ( $r['sin_etiqueta'] ? '-faltan-' . count( $r['sin_etiqueta'] ) : '' ) . '.pdf' );
	}
}
