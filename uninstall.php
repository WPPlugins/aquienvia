<?php
/**
 * Al borrar el plugin se van los ajustes (con el token), la tarea y la caché. Se quedan la tabla de envíos y los datos
 * de los pedidos (seguimiento, punto de recogida): son de pedidos que ya existen y los sigue viendo el cliente.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'aquienvia_ajustes' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'aquienvia_seguimiento' );
}
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_aquienvia\_%' OR option_name LIKE '\_transient\_timeout\_aquienvia\_%'" ); // phpcs:ignore
