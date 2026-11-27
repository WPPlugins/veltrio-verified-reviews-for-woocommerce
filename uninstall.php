<?php
/**
 * Desinstalación.
 *
 * Por defecto NO borra nada. Solo elimina datos si el ajuste
 * «Eliminar datos al desinstalar» estaba activado.
 *
 * @package Veltrio_Opiniones
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Las dos ediciones comparten opciones, metadatos y tabla. Si la otra está instalada (no
// hace falta que esté activa), desinstalar esta no puede borrar nada que aquella utiliza.
$vopi_plugins_dir    = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : dirname( __DIR__ );
$vopi_es_pago        = ! is_file( __DIR__ . '/veltrio-opina.php' );
$vopi_fichero_otro   = $vopi_es_pago ? 'veltrio-opina.php' : 'veltrio-opiniones.php';
$vopi_otra_instalada = false;
// La otra edición se reconoce por su fichero principal en CUALQUIER carpeta de plugins (una
// instalación puede llamarla `veltrio-opiniones-main/`), nunca en la carpeta de esta.
$vopi_candidatos     = glob( $vopi_plugins_dir . '/*/' . $vopi_fichero_otro );
foreach ( is_array( $vopi_candidatos ) ? $vopi_candidatos : array() as $vopi_candidato ) {
	if ( realpath( dirname( (string) $vopi_candidato ) ) !== realpath( __DIR__ ) ) {
		$vopi_otra_instalada = true;
		break;
	}
}

// Limpiar el cron (no es un dato del usuario), salvo que la otra edición lo siga usando: el
// gancho `vopi_cron_scan` es el mismo en las dos.
if ( ! $vopi_otra_instalada ) {
	wp_clear_scheduled_hook( 'vopi_cron_scan' );
}

// 12-sep-2026, hallazgo MEDIO #6 de Codex: el ZIP verificado que el canal nuevo de
// actualizaciones cachea en un directorio privado fuera del webroot no es un dato del
// comerciante (es codigo del propio plugin, ya publico) -- se limpia SIEMPRE al
// desinstalar, sin depender del ajuste «Eliminar datos al desinstalar» (ese ajuste es para
// datos de la tienda: reseñas, log, ajustes).
if ( file_exists( __DIR__ . '/plugin-core/loader.php' ) && file_exists( __DIR__ . '/includes/class-vopi-cc-artifact-storage.php' ) ) {
	require_once __DIR__ . '/plugin-core/loader.php';
	require_once __DIR__ . '/includes/class-vopi-cc-artifact-storage.php';
	if ( class_exists( 'VOPI_Cc_Artifact_Storage' ) ) {
		( new VOPI_Cc_Artifact_Storage() )->borrar_todo();
	}
}

$vopi_settings = get_option( 'veltrio_opiniones_settings' );

if ( ! is_array( $vopi_settings ) || empty( $vopi_settings['delete_on_uninstall'] ) || 'yes' !== $vopi_settings['delete_on_uninstall'] ) {
	// El usuario no ha pedido borrar datos: no tocamos nada más.
	return;
}

// La otra edición sigue instalada: los datos COMPARTIDOS (ajustes, registro, marcas de pedidos,
// testimonios, fecha de alta) se quedan porque ella los usa. Pero las credenciales de licencia y
// del Control Center solo las usa la edición de pago, y el comerciante pidió borrarlas
// (revisión independiente 0.18.5, MEDIO 1; mismo motivo que el MEDIO 13 de Codex del 23-sep).
if ( $vopi_otra_instalada ) {
	if ( $vopi_es_pago ) {
		foreach ( array(
			'vopi_artifact_storage_indice',
			'vopi_cc_base_url',
			'vopi_cc_canal_actualizaciones_operativo',
			'vopi_cc_canje_pendiente',
			'vopi_cc_codigo_canjeado',
			'vopi_cc_install_id',
			'vopi_cc_license_key',
			'vopi_cc_license_secret',
			'vopi_cc_modo',
			'vopi_cc_ultima',
			'vopi_cc_ultimo',
			'vopi_cc_ultimo_ok_solo_nuevo',
			'vopi_licencia',
			'vopi_licencia_estado',
			'vopi_pro_activo',
		) as $vopi_opcion_pago ) {
			delete_option( $vopi_opcion_pago );
		}
		foreach ( array( 'vopi_cc_canje_backoff', 'vopi_update_check' ) as $vopi_transitorio_pago ) {
			delete_transient( $vopi_transitorio_pago );
		}
	}
	return;
}

global $wpdb;

// 1) Ajustes.
delete_option( 'veltrio_opiniones_settings' );

// 2) Tabla de log.
$vopi_table = $wpdb->prefix . 'vopi_log';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$vopi_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Desinstalación con borrado solicitado: no hay API ni caché útil; identificador construido solo con $wpdb->prefix.

// 3) Marcas en pedidos (post meta clásico y tabla de metadatos HPOS si existe).
$vopi_like = '\_veltrio\_reviews\_%';

// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query(
	$wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $vopi_like )
);

$vopi_hpos_meta = $wpdb->prefix . 'wc_orders_meta';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$vopi_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $vopi_hpos_meta ) );
if ( $vopi_exists === $vopi_hpos_meta ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Desinstalación con borrado solicitado: no hay API ni caché útil; identificador de $wpdb->prefix y tabla comprobada.
		$wpdb->prepare( "DELETE FROM {$vopi_hpos_meta} WHERE meta_key LIKE %s", $vopi_like ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WordPress 6.0 no admite %i; el identificador se construye solo con $wpdb->prefix.
	);
}

// 4) Opciones propias, credenciales incluidas (revisión Codex, MEDIO 13, 23-sep-2026). Antes se
// quedaban la licencia, el secreto del Control Center y la clave de Google: credenciales que el
// comerciante creía borradas, y una reinstalación que heredaba un estado de licencia viejo.
// La lista la vigila `tests/test-u2-desinstalar-borra-secretos.php`: una opción `vopi_*` nueva
// en el código que no esté aquí pone la suite en rojo.
foreach ( array(
	'vopi_artifact_storage_indice',
	'vopi_cc_base_url',
	'vopi_cc_canal_actualizaciones_operativo',
	'vopi_cc_canje_pendiente',
	'vopi_cc_codigo_canjeado',
	'vopi_cc_install_id',
	'vopi_cc_license_key',
	'vopi_cc_license_secret',
	'vopi_cc_modo',
	'vopi_cc_ultima',
	'vopi_cc_ultimo',
	'vopi_cc_ultimo_ok_solo_nuevo',
	'vopi_db_version',
	'vopi_google_key',
	'vopi_google_place',
	'vopi_instalado_en',
	'vopi_licencia',
	'vopi_licencia_estado',
	'vopi_limpieza_metas_respaldo',
	'vopi_pagina_transparencia',
	'vopi_pro_activo',
	'vopi_red_desde',
	'vopi_scan_lock',
	'vopi_testimonios',
) as $vopi_opcion ) {
	delete_option( $vopi_opcion );
}

foreach ( array( 'vopi_cc_canje_backoff', 'vopi_google_aviso', 'vopi_import_informe', 'vopi_scan_lock', 'vopi_update_check' ) as $vopi_transitorio ) {
	delete_transient( $vopi_transitorio );
}

// 5) Opciones con nombre dinámico. No pueden enumerarse arriba porque incorporan el id del
// pedido o una clave del Control Center. Se borran por prefijo escapado: reservas de cupón,
// candados que sobrevivieran a un fatal y cachés `vopi__`.
foreach ( array( 'vopi_cupon_emitido_', 'vopi_lock_', 'vopi__' ) as $vopi_prefijo_opcion ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $vopi_prefijo_opcion ) . '%' ) );
}

// El pase de la página de gracias también tiene nombre dinámico. Los transitorios viven en
// wp_options con dos filas (valor y timeout), así que se limpian ambas familias.
foreach ( array( '_transient_vopi_gracias_', '_transient_timeout_vopi_gracias_' ) as $vopi_prefijo_transitorio ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $vopi_prefijo_transitorio ) . '%' ) );
}
