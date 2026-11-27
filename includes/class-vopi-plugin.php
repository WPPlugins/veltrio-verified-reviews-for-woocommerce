<?php
/**
 * Orquestador del plugin: instancia los componentes y engancha los hooks.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

class VOPI_Plugin {

	/**
	 * Instancia única.
	 *
	 * @var VOPI_Plugin|null
	 */
	protected static $instance = null;

	/**
	 * @var VOPI_Settings
	 */
	public $settings;
	/** @var VOPI_Pendientes */
	protected $pendientes;
	/** @var VOPI_Actualizaciones */
	protected $updates = null;
	/** @var VOPI_Licencia */
	protected $licencia = null;

	/**
	 * @var VOPI_Scheduler
	 */
	public $scheduler;

	/**
	 * @var VOPI_Sender
	 */
	public $sender;

	/**
	 * @var VOPI_Review_Page
	 */
	public $review_page;

	/**
	 * @var VOPI_Privacy
	 */
	public $privacy;

	/**
	 * @var VOPI_Importador
	 */
	public $importador;

	/**
	 * @var VOPI_Testimonios
	 */
	public $testimonios;

	/**
	 * 3-sep-2026. Estas dos se asignaban en el constructor SIN declararlas, junto a todas sus
	 * hermanas que sí lo están. Eran propiedades dinámicas: **obsoletas desde PHP 8.2 y error
	 * en PHP 9**. Se declaran igual que el resto, sin cambiar nada más.
	 *
	 * @var VOPI_Exclusion
	 */
	public $exclusion;

	/**
	 * @var VOPI_Aviso_Moderacion
	 */
	public $aviso_mod;

	/**
	 * Obtener (o crear) la instancia.
	 *
	 * @return VOPI_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Engancha lo que se pinta bajo cada reseña: el sello de «Compra verificada» y la foto.
	 *
	 * 🔑 ESTE MÉTODO EXISTE POR UN FALLO QUE ESTUVO OCULTO: las dos clases enganchan su
	 * pintado en su propio constructor, pero NADIE las instanciaba desde aquí. Resultado: ni
	 * el sello ni las fotos salían nunca en la ficha, en ninguna tienda. Las pruebas no lo
	 * cazaban porque llamaban a `pintar()` a mano —probaban la pieza, no el camino—.
	 *
	 * Está en un método aparte, y no suelto en el constructor, para que una prueba pueda
	 * arrancarlo igual que producción, disparar el hook y comprobar que el sello sale de
	 * verdad. Los objetos no se pierden aunque no se guarden: el propio hook conserva la
	 * referencia a cada uno.
	 */
	public static function init_display() {
		new VOPI_Prueba();
		new VOPI_Foto();
		// Registra el shortcode de la página de transparencia (art. 20.4). Sin esto, la página
		// legal enseñaba «[veltrio_opiniones_transparencia]» en crudo: la ley sin cumplir por
		// una clase sin instanciar, el mismo fallo que el sello.
		new VOPI_Transparencia();
		// La respuesta de la tienda: la pinta bajo la reseña y recibe el guardado del panel.
		if ( class_exists( 'VOPI_Respuesta' ) ) {
			new VOPI_Respuesta();
		}
	}

	protected function __construct() {
		$this->settings    = new VOPI_Settings();
		$this->pendientes  = new VOPI_Pendientes();
		if ( class_exists( 'VOPI_Actualizaciones' ) ) {
			$this->updates = new VOPI_Actualizaciones();
		}
		if ( class_exists( 'VOPI_Licencia' ) ) {
			$this->licencia = new VOPI_Licencia();
		}
		// Pieza 1 del traspaso (12-sep-2026): el canje del código pegado en el campo de
		// licencia. Va ANTES de `VOPI_Validacion::enganchar()` -- si el canje cuaja al
		// guardar, la corroboración que sigue en el mismo `vopi_cron_scan` ya ve las
		// credenciales nuevas (prioridades 15 y 20 respectivamente).
		if ( class_exists( 'VOPI_Cc_Canje' ) ) {
			VOPI_Cc_Canje::enganchar();
		}
		// Traspaso al Control Center: SEGUNDO suscriptor del mismo cron que la licencia,
		// con prioridad 20 para que el panel viejo —que es la autoridad— corra primero.
		// Apagado por defecto: con la marcha `solo_viejo` no emite ni una peticion.
		if ( class_exists( 'VOPI_Validacion' ) ) {
			VOPI_Validacion::enganchar();
		}
		if ( class_exists( 'VOPI_Cupon' ) ) {
			VOPI_Cupon::enganchar();
		}
		// 12-sep-2026, hallazgo MEDIO #6 de Codex: `limpiar_canal()`/`limpiar_caducados()`
		// existian y estaban probadas, pero nadie las llamaba en produccion -- ver el
		// docblock de `VOPI_Cc_Artifact_Storage::enganchar()`.
		if ( class_exists( 'VOPI_Cc_Artifact_Storage' ) ) {
			VOPI_Cc_Artifact_Storage::enganchar();
		}
		$this->scheduler   = new VOPI_Scheduler();
		$this->sender      = new VOPI_Sender();
		$this->review_page = new VOPI_Review_Page();
		$this->privacy     = new VOPI_Privacy();
		$this->importador  = new VOPI_Importador();
		$this->testimonios = new VOPI_Testimonios();
		if ( class_exists( 'VOPI_Exclusion' ) ) {
			$this->exclusion = new VOPI_Exclusion();
		}
		$this->aviso_mod   = new VOPI_Aviso_Moderacion();

		// Lo que se PINTA debajo de cada reseña: el sello de compra verificada y la foto.
		self::init_display();

		// Red de seguridad: si el plugin se actualizó sin re-activar, asegurar
		// el cron Y el esquema de la tabla (WordPress no ejecuta el hook de
		// activación en una actualización).
		add_action(
			'init',
			function () {
				VOPI_Install::maybe_upgrade();

				if ( ! wp_next_scheduled( VOPI_CRON_HOOK ) ) {
					wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', VOPI_CRON_HOOK );
				}
			}
		);

		// Enlace rápido a los ajustes desde la lista de plugins.
		add_filter(
			'plugin_action_links_' . VOPI_BASENAME,
			function ( $links ) {
				$url  = admin_url( 'admin.php?page=' . VOPI_Settings::PAGE_SLUG );
				$link = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Ajustes', 'veltrio-verified-reviews-for-woocommerce' ) . '</a>';
				array_unshift( $links, $link );
				return $links;
			}
		);

		// Y el del Pro, en la misma fila. Es donde más gente pasa sin llegar a abrir los
		// ajustes: quien acaba de instalar el plugin ve esa fila antes que ninguna pantalla.
		// Se retira solo en cuanto la tienda tiene licencia.
		add_filter( 'plugin_action_links_' . VOPI_BASENAME, array( 'VOPI_Pro', 'enlaces_del_plugin' ) );
	}
}
