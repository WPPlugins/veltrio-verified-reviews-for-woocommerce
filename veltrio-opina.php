<?php
/**
 * Plugin Name:        Veltrio Verified Reviews for WooCommerce
 * Description:        Solicita opiniones honestas tras pedidos completados, las guarda como reseñas nativas de WooCommerce y muestra las fechas de compra y opinión que puede comprobar.
 * Version:           0.18.5
 * Requires at least: 6.0
 * Requires Plugins:   woocommerce
 * Requires PHP:      7.4
 * Author:            Veltrio
 * Author URI:        https://veltrio.es/
 * Text Domain:        veltrio-verified-reviews-for-woocommerce
 * Domain Path:       /languages
 * License:            GPLv2 or later
 * WC requires at least: 6.0
 * WC tested up to:    11.1
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'vopi_pantalla_admite_avisos' ) ) {
	/**
	 * ¿Puede salir aquí un aviso del plugin? Solo en la lista de plugins y en las pantallas
	 * del propio plugin: un aviso en cada pantalla del escritorio es ruido que se aprende a
	 * ignorar, y las normas de wordpress.org (guía 11) lo prohíben. Las dos ediciones cargan
	 * este fichero, de ahí el `function_exists`.
	 *
	 * @return bool
	 */
	function vopi_pantalla_admite_avisos() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$pantalla = get_current_screen();
		if ( ! is_object( $pantalla ) || ! isset( $pantalla->id ) ) {
			return false;
		}
		$id = (string) $pantalla->id;
		if ( in_array( $id, array( 'plugins', 'plugins-network' ), true ) ) {
			return true;
		}
		// Importador y testimonios (`vopi-*`) y los ajustes. El slug de los ajustes se lee de la
		// clase y no se escribe aquí: el empaquetador de wordpress.org lo cambia en la gratuita.
		if ( false !== strpos( $id, '_page_vopi-' ) ) {
			return true;
		}
		return class_exists( 'VOPI_Settings' ) && false !== strpos( $id, '_page_' . VOPI_Settings::PAGE_SLUG );
	}
}

if ( ! function_exists( 'vopi_avisar' ) ) {
	/**
	 * Engancha un aviso del plugin en la administración normal y en la de red (multisitio,
	 * donde WordPress dispara `network_admin_notices` y no `admin_notices`).
	 *
	 * @param callable $pintar Pinta el aviso; decide él si procede con vopi_pantalla_admite_avisos().
	 */
	function vopi_avisar( $pintar ) {
		add_action( 'admin_notices', $pintar );
		add_action( 'network_admin_notices', $pintar );
	}
}

// Los dos paquetes comparten código y datos, pero nunca pueden arrancar a la vez. El
// empaquetador de wordpress.org renombra este fichero a `veltrio-opina.php`. La identidad
// se calcula por fichero: NO se define la constante gratuita hasta haber descartado que la
// edición de pago esté activa, porque esa constante también sería visible al PHP de pago.
$vopi_es_wporg = 'veltrio-opina.php' === basename( __FILE__ );
if ( $vopi_es_wporg ) {
	$vopi_pago_activo = defined( 'VOPI_VERSION' );
	if ( ! $vopi_pago_activo ) {
		$vopi_plugins_activos = (array) get_option( 'active_plugins', array() );
		$vopi_red_activos     = is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', array() ) : array();
		// Se reconoce la edición de pago por su fichero principal, en la carpeta que sea (una
		// instalación puede llamarla `veltrio-opiniones-main/`, por ejemplo).
		foreach ( array_merge( $vopi_plugins_activos, array_keys( $vopi_red_activos ) ) as $vopi_activo ) {
			if ( 'veltrio-opiniones.php' === basename( (string) $vopi_activo ) ) {
				$vopi_pago_activo = true;
				break;
			}
		}
	}

	if ( $vopi_pago_activo ) {
		vopi_avisar(
			function () {
				if ( ! current_user_can( 'manage_woocommerce' ) || ! vopi_pantalla_admite_avisos() ) {
					return;
				}
				echo '<div class="notice notice-info"><p>' . esc_html__( 'Tienes activa la versión de pago de Veltrio Verified Reviews; esta versión gratuita no hace nada y puedes borrarla sin perder datos.', 'veltrio-verified-reviews-for-woocommerce' ) . '</p></div>';
			}
		);
		return;
	}

	define( 'VOPI_WPORG_FREE', true );
} elseif ( defined( 'VOPI_VERSION' ) ) {
	// La gratuita ya arrancó en esta petición. Pasa en la petición que activa la de pago (en
	// las siguientes, la gratuita ve la de pago en active_plugins y se retira sola, aunque
	// WordPress la cargue antes por orden alfabético). Si persiste es que la gratuita no
	// reconoce a esta como edición de pago: se avisa de que hay que desactivar la gratuita.
	// Salir evita redeclarar clases.
	vopi_avisar(
		function () {
			if ( ! current_user_can( 'manage_woocommerce' ) || ! vopi_pantalla_admite_avisos() ) {
				return;
			}
			echo '<div class="notice notice-info"><p>' . esc_html__( 'La versión gratuita de Veltrio Verified Reviews está funcionando y la versión de pago no puede arrancar a la vez. Si este aviso sigue al recargar la página, desactiva la versión gratuita: tus datos no se pierden.', 'veltrio-verified-reviews-for-woocommerce' ) . '</p></div>';
		}
	);
	return;
}

define( 'VOPI_VERSION', '0.18.5' );
define( 'VOPI_FILE', __FILE__ );
define( 'VOPI_PATH', plugin_dir_path( __FILE__ ) );
define( 'VOPI_URL', plugin_dir_url( __FILE__ ) );
define( 'VOPI_BASENAME', plugin_basename( __FILE__ ) );
define( 'VOPI_OPTION', 'veltrio_opiniones_settings' );
define( 'VOPI_CRON_HOOK', 'vopi_cron_scan' );
// Cuando se instalo el plugin en esta tienda. La red de seguridad no rescata pedidos
// anteriores: no son «pendientes», son de antes de que existieramos aqui.
// OJO: solo se escribe al ACTIVAR. En una tienda que ya lo tenia puesto no se inventa
// una fecha, porque seria mentira y ademas dejaria fuera pedidos legitimos.
define( 'VOPI_INSTALADO_OPTION', 'vopi_instalado_en' );

/**
 * Declarar compatibilidad con HPOS (almacenamiento de pedidos en tablas propias).
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', VOPI_FILE, true );
		}
	}
);

/**
 * Cargar las clases del plugin.
 */
if ( ! function_exists( 'vopi_require_modulo' ) ) {
	/**
	 * Carga un módulo de pago (Pro, licencia, Control Center o actualizador).
	 *
	 * Solo el paquete de wordpress.org puede no traerlo: allí se omite. En la edición de pago
	 * el fichero es obligatorio y su ausencia debe fallar como siempre (fallo cerrado): una
	 * instalación de pago a medias no puede seguir funcionando sin comprobar la licencia.
	 *
	 * @param string $relativo Ruta relativa a VOPI_PATH.
	 */
	function vopi_require_modulo( $relativo ) {
		$ruta = VOPI_PATH . $relativo;
		if ( defined( 'VOPI_WPORG_FREE' ) && ! is_readable( $ruta ) ) {
			return;
		}
		require_once $ruta;
	}
}

if ( ! function_exists( 'vopi_require_files' ) ) {
function vopi_require_files() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
	require_once VOPI_PATH . 'includes/class-vopi-logger.php';
	require_once VOPI_PATH . 'includes/class-vopi-install.php';
	require_once VOPI_PATH . 'includes/class-vopi-settings.php';
	require_once VOPI_PATH . 'includes/class-vopi-pendientes.php';
	require_once VOPI_PATH . 'includes/class-vopi-pro.php';
	// Traspaso al Control Center (feat/traspaso-control-center). El nucleo vendorizado va
	// ANTES: `VOPI_Validacion` declara `use` de sus clases.
	//
	// 9-sep-2026: esta clase (y sus dos ficheros de apoyo) SOLO se cargaba en
	// tests/bootstrap.php -- el arranque real (este fichero) nunca las requeria, pero
	// VOPI_Plugin::__construct() llama a VOPI_Validacion::enganchar() sin condicion. El
	// resultado: fatal «Class "VOPI_Validacion" not found» en CUALQUIER tienda con
	// WooCommerce activo, en cada carga. La lista de comprobacion del arnes de pruebas no lo
	// detecto porque se auto-verifica contra SU PROPIA lista manual de requires (la que
	// falta aqui abajo), nunca contra esta funcion real -- verde ciego clasico. Demostrado
	// con un canario que reproduce este orden exacto sin el bootstrap de pruebas: fatal sin
	// estas tres lineas, limpio con ellas.
	vopi_require_modulo( 'plugin-core/loader.php' );
	vopi_require_modulo( 'includes/class-vopi-cc-http.php' );
	vopi_require_modulo( 'includes/class-vopi-cc-token.php' );
	vopi_require_modulo( 'includes/class-vopi-validacion.php' );
	vopi_require_modulo( 'includes/class-vopi-cupon.php' );
	vopi_require_modulo( 'includes/class-vopi-recordatorio.php' );
	vopi_require_modulo( 'includes/class-vopi-firma.php' );
	vopi_require_modulo( 'includes/class-vopi-licencia.php' );
	vopi_require_modulo( 'includes/class-vopi-cc-canje.php' );
	vopi_require_modulo( 'includes/class-vopi-cc-storage.php' );
	vopi_require_modulo( 'includes/class-vopi-cc-http-client.php' );
	vopi_require_modulo( 'includes/class-vopi-cc-artifact-storage.php' );
	vopi_require_modulo( 'includes/class-vopi-cc-artifacts.php' );
	vopi_require_modulo( 'includes/class-vopi-actualizaciones.php' );
	require_once VOPI_PATH . 'includes/class-vopi-mailer.php';
	vopi_require_modulo( 'includes/class-vopi-exclusion.php' );
	require_once VOPI_PATH . 'includes/class-vopi-aviso-moderacion.php';
	require_once VOPI_PATH . 'includes/class-vopi-tokens.php';
	vopi_require_modulo( 'includes/class-vopi-respuesta.php' );
	vopi_require_modulo( 'includes/class-vopi-alerta.php' );
	require_once VOPI_PATH . 'includes/class-vopi-foto.php';
	require_once VOPI_PATH . 'includes/class-vopi-prueba.php';
	require_once VOPI_PATH . 'includes/class-vopi-transparencia.php';
	require_once VOPI_PATH . 'includes/class-vopi-cumplimiento.php';
	require_once VOPI_PATH . 'includes/class-vopi-importador.php';
	require_once VOPI_PATH . 'includes/class-vopi-testimonios.php';
	require_once VOPI_PATH . 'includes/class-vopi-review-page.php';
	require_once VOPI_PATH . 'includes/class-vopi-scheduler.php';
	require_once VOPI_PATH . 'includes/class-vopi-sender.php';
	require_once VOPI_PATH . 'includes/class-vopi-privacy.php';
	require_once VOPI_PATH . 'includes/class-vopi-plugin.php';
}
}

/**
 * Activación / desactivación.
 */
register_activation_hook(
	__FILE__,
	function () {
		require_once VOPI_PATH . 'includes/class-vopi-logger.php';
		require_once VOPI_PATH . 'includes/class-vopi-install.php';
		VOPI_Install::activate();
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		require_once VOPI_PATH . 'includes/class-vopi-install.php';
		VOPI_Install::deactivate();
	}
);

/**
 * Arranque: solo si WooCommerce está activo.
 */

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			vopi_avisar(
				function () {
					if ( ! current_user_can( 'activate_plugins' ) || ! vopi_pantalla_admite_avisos() ) {
						return;
					}
					echo '<div class="notice notice-error"><p>' . wp_kses_post(
						__( '<strong>Veltrio Verified Reviews para WooCommerce</strong> necesita que WooCommerce esté instalado y activo para funcionar.', 'veltrio-verified-reviews-for-woocommerce' )
					) . '</p></div>';
				}
			);
			return;
		}

		vopi_require_files();
		VOPI_Plugin::instance();
	}
);
