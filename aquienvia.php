<?php
/**
 * Plugin Name:       AquiEnvia
 * Plugin URI:        https://www.aquienvia.com/modulo-woocommerce/
 * Description:       Envía tus pedidos con AquiEnvia: compara transportistas, crea el envío y la etiqueta desde el pedido, envíos automáticos y en lote, y entrega en punto en el pago.
 * Version:           1.0.3
 * Author:            AquiEnvia
 * Author URI:        https://www.aquienvia.com/
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       aquienvia
 * Domain Path:       /languages
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.2
 * WC tested up to:   11.3
 * License:           GPLv2 or later
 *
 * Hermano del módulo «aquienvia» de PrestaShop, sobre la API de AquiEnvia para clientes (https://www.aquienvia.com/api/):
 *  - en cada pedido, todas las opciones de la API (transportista, servicio, recogida, entrega, plazo, fechas y precio con
 *    y sin IVA), crear el envío, etiqueta, seguimiento, cancelar;
 *  - reglas por zona de envío de WooCommerce y peso, envío automático al pasar al estado elegido y envíos en lote con
 *    las etiquetas en un solo PDF (WooCommerce > AquiEnvia);
 *  - entrega en punto en el pago: tres métodos de envío (Correos, GLS ParcelShop, UPS Access Point) que se añaden a las
 *    zonas, con el precio de la API y la lista y el mapa de puntos, en el pago clásico y en el de bloques;
 *  - seguimiento con una tarea cada 15 minutos (Action Scheduler) y, si se activan, los avisos firmados de la API.
 */

defined( 'ABSPATH' ) || exit;

define( 'AQUIENVIA_VERSION', '1.0.3' );
define( 'AQUIENVIA_FILE', __FILE__ );
define( 'AQUIENVIA_DIR', plugin_dir_path( __FILE__ ) );
define( 'AQUIENVIA_URL', plugin_dir_url( __FILE__ ) );

// Compatible con HPOS y con el pago de bloques.
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
} );

add_action( 'init', function () {
	load_plugin_textdomain( 'aquienvia', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
} );

add_action( 'plugins_loaded', function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		// Norma 11 de WordPress.org: el aviso solo sale en la pantalla de plugins.
		add_action( 'admin_notices', function () {
			$pantalla = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $pantalla || 'plugins' !== $pantalla->id || ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>' . esc_html__( 'AquiEnvia necesita WooCommerce activo.', 'aquienvia' ) . '</p></div>';
		} );
		return;
	}
	foreach ( array( 'ajustes', 'api', 'envios', 'metodo', 'pago', 'tarea' ) as $f ) {
		require_once AQUIENVIA_DIR . 'includes/class-ae-' . $f . '.php';
	}
	AquiEnvia_Ajustes::instalar_tabla();
	AquiEnvia_Metodo::iniciar();
	AquiEnvia_Pago::iniciar();
	AquiEnvia_Tarea::iniciar();
	add_action( 'wp_footer', array( 'AquiEnvia_Ajustes', 'pie' ) );
	if ( is_admin() ) {
		require_once AQUIENVIA_DIR . 'includes/class-ae-admin.php';
		AquiEnvia_Admin::iniciar();
	}

	// Envío automático al pasar al estado elegido (después de guardarse el cambio)
	add_action( 'woocommerce_order_status_changed', function ( $id_order, $de, $a ) {
		$c = AquiEnvia_Ajustes::todos();
		if ( '' === (string) $c['estado_auto'] || $a !== $c['estado_auto'] || '' === (string) $c['token'] || AquiEnvia_Envios::envio_activo( $id_order ) ) {
			return;
		}
		( new AquiEnvia_Envios( get_locale() ) )->crear( $id_order );
	}, 20, 3 );
} );

register_activation_hook( __FILE__, function () {
	require_once AQUIENVIA_DIR . 'includes/class-ae-ajustes.php';
	AquiEnvia_Ajustes::instalar_tabla();
	$c = AquiEnvia_Ajustes::todos();
	if ( '' === $c['cron_token'] ) {
		$c['cron_token'] = AquiEnvia_Ajustes::nuevo_token();
		AquiEnvia_Ajustes::guardar( $c );
	}
} );

register_deactivation_hook( __FILE__, function () {
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'aquienvia_seguimiento' );
	}
} );
