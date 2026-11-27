<?php
/**
 * Ajustes y panel de administración (WooCommerce → Veltrio Verified Reviews).
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

class VOPI_Settings {

	const PAGE_SLUG = 'veltrio-verified-reviews-for-woocommerce';
	const CAP       = 'manage_woocommerce';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'estilos' ) );
		add_action( 'admin_init', array( $this, 'handle_post' ) );
	}

	/**
	 * Ajustes actuales (con valores por defecto).
	 *
	 * @return array
	 */
	public static function get_settings() {
		$defaults = VOPI_Install::default_settings();
		$saved    = get_option( VOPI_OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, $defaults );
	}

	/**
	 * ¿La configuración deja opinar fuera de la ventana legal?
	 *
	 * Suma los días de espera y lo que dura el enlace. Si eso pasa de la ventana, hay
	 * clientes que podrán dejar su reseña fuera de plazo, y el comerciante tiene que
	 * enterarse ANTES de que ocurra, no cuando le llegue una reclamación.
	 *
	 * @param array|null $settings Ajustes (si no, los guardados).
	 * @return bool
	 */
	public static function configuracion_fuera_de_ventana( $settings = null ) {
		if ( ! class_exists( 'VOPI_Tokens' ) ) {
			return false;
		}
		$ventana = VOPI_Tokens::dias_ventana_legal();
		if ( $ventana <= 0 ) {
			return false;
		}

		$s      = is_array( $settings ) ? $settings : self::get_settings();
		$espera = isset( $s['delay_days'] ) ? max( 0, absint( $s['delay_days'] ) ) : 0;

		// LO QUE SE VIGILA AQUI, y por que NO es lo que parecia.
		//
		// El primer intento sumaba la espera y los dias que dura el enlace. Eso saltaba
		// SIEMPRE —90 dias de enlace ya se pasan solos de los 30— y un aviso que sale
		// siempre no es un aviso, es ruido que se aprende a ignorar.
		//
		// Desde que el enlace se cierra al llegar a la ventana, lo unico que puede dejar al
		// cliente sin poder opinar es la ESPERA: si el correo sale el dia 25 de una ventana
		// de 30, le quedan cinco dias, y si sale el 31 le llega un enlace ya cerrado.
		//
		// Se avisa cuando quedan MENOS DE UNA SEMANA de margen. Una semana es lo razonable
		// para que a alguien le de tiempo a ver el correo, abrirlo y contestar.
		$margen = $ventana - $espera;

		return $margen < 7;
	}

	/**
	 * Submenú bajo WooCommerce.
	 */
	public function add_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Veltrio Verified Reviews', 'veltrio-verified-reviews-for-woocommerce' ),
			__( 'Veltrio Verified Reviews', 'veltrio-verified-reviews-for-woocommerce' ),
			self::CAP,
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Hoja del cabecero de Veltrio, solo en la pantalla de ajustes del plugin.
	 *
	 * @param string $hook Sufijo de la pantalla que se está cargando.
	 */
	public function estilos( $hook ) {
		if ( false === strpos( (string) $hook, '_page_' . self::PAGE_SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'vopi-cabecero', VOPI_URL . 'assets/cabecero.css', array(), VOPI_VERSION );
	}

	/**
	 * URL de la página de ajustes.
	 *
	 * @param array $args Query args extra.
	 * @return string
	 */
	protected function page_url( $args = array() ) {
		return add_query_arg(
			array_merge( array( 'page' => self::PAGE_SLUG ), $args ),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Procesar guardado y prueba (patrón PRG).
	 */
	public function handle_post() {
		if ( empty( $_POST['vopi_action'] ) ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'No tienes permisos para esta acción.', 'veltrio-verified-reviews-for-woocommerce' ) );
		}

		$action = sanitize_key( wp_unslash( $_POST['vopi_action'] ) );

		if ( 'save' === $action ) {
			check_admin_referer( 'vopi_save_settings' );
			$this->save_settings();
			wp_safe_redirect( $this->page_url( array( 'vopi_notice' => 'saved' ) ) );
			exit;
		}

		if ( 'test' === $action ) {
			check_admin_referer( 'vopi_send_test' );
			$ok = $this->send_test();
			wp_safe_redirect( $this->page_url( array( 'vopi_notice' => $ok ? 'test_ok' : 'test_fail' ) ) );
			exit;
		}

		if ( 'crear_pagina' === $action ) {
			check_admin_referer( 'vopi_crear_pagina' );
			$r = VOPI_Transparencia::crear_pagina();
			wp_safe_redirect( $this->page_url( array( 'vopi_notice' => is_wp_error( $r ) ? 'pagina_error' : 'pagina_ok' ) ) );
			exit;
		}

		if ( 'rescatar' === $action ) {
			check_admin_referer( 'vopi_rescatar' );
			$sender  = new VOPI_Sender();
			$puestos = $sender->rescatar_a_mano( self::get_settings() );
			wp_safe_redirect( $this->page_url( array( 'vopi_notice' => 'rescatados', 'vopi_n' => $puestos ) ) );
			exit;
		}

		if ( 'vaciar_cola' === $action ) {
			check_admin_referer( 'vopi_vaciar_cola' );
			$sender     = new VOPI_Sender();
			$cancelados = $sender->vaciar_cola();
			wp_safe_redirect( $this->page_url( array( 'vopi_notice' => 'cola_vaciada', 'vopi_n' => $cancelados ) ) );
			exit;
		}

		if ( 'borrar_registro' === $action ) {
			check_admin_referer( 'vopi_borrar_registro' );
			$borradas = VOPI_Logger::clear();
			wp_safe_redirect( $this->page_url( array( 'vopi_notice' => 'registro_borrado', 'vopi_n' => $borradas ) ) );
			exit;
		}

		if ( 'licencia' === $action && class_exists( 'VOPI_Licencia' ) ) {
			check_admin_referer( 'vopi_guardar_licencia' );
			$clave = isset( $_POST['vopi_licencia'] ) ? sanitize_text_field( wp_unslash( $_POST['vopi_licencia'] ) ) : '';
			update_option( VOPI_Licencia::OPCION_CLAVE, $clave );

			// 🔴 12-sep-2026, hallazgo ALTO #3 de Codex: `update_option()` de arriba ya disparó
			// (síncrono, dentro de WordPress) el canje de `VOPI_Cc_Canje` si `$clave` es un
			// código `VLT-…`. Antes de esto, la línea de abajo llamaba SIEMPRE a
			// `VOPI_Licencia::comprobar()` -- el panel VIEJO, que nunca ha visto un código
			// `VLT-…` -- así que un canje que acababa de tener éxito (Pro concedido por el
			// panel nuevo) se enseñaba en pantalla como "no se pudo contactar", y si había una
			// gracia vieja ya caducada, la apagaba en el acto. Un código `VLT-…` comprueba el
			// panel NUEVO en este mismo POST y nunca toca el viejo (que no puede reconocerlo);
			// cualquier otro valor sigue exactamente igual que siempre.
			$es_codigo_del_cc = class_exists( 'VOPI_Cc_Canje' )
				&& class_exists( 'VOPI_Validacion' )
				&& 0 === strpos( $clave, VOPI_Cc_Canje::PREFIJO_CODIGO_NUEVO );
			if ( $es_codigo_del_cc ) {
				VOPI_Validacion::corroborar();
			} else {
				// Se comprueba EN EL ACTO, no en el siguiente cron. Quien acaba de pegar su
				// clave tiene que ver si vale o no sin esperar doce horas; si esperase, leería
				// «Sin comprobar todavía» justo después de guardar y pensaría que algo falla.
				VOPI_Licencia::comprobar();
			}

			wp_safe_redirect( $this->page_url( array( 'vopi_notice' => $es_codigo_del_cc ? 'licencia_cc' : 'licencia' ) ) );
			exit;
		}

		if ( 'traspaso_cc' === $action && class_exists( 'VOPI_Validacion' ) ) {
			check_admin_referer( 'vopi_guardar_traspaso_cc' );
			$this->guardar_traspaso_cc();
			wp_safe_redirect( $this->page_url( array( 'vopi_notice' => 'traspaso_cc' ) ) );
			exit;
		}
	}

	/**
	 * Guarda la marcha y las tres credenciales del traspaso al Control Center.
	 *
	 * TRES DECISIONES DE SEGURIDAD, ninguna de adorno (condición del Jefe, 9-sep-2026):
	 *
	 * 1. **La marcha se valida contra una lista cerrada.** `solo_nuevo` NO se ofrece en el
	 *    formulario ni se acepta si llegara por POST -- todavía cae siempre a `solo_viejo`
	 *    (ver `VOPI_Validacion::modo()`), así que guardarla sería un estado optimista que no
	 *    hace nada. Cualquier valor fuera de `MODO_SOLO_VIEJO`/`MODO_TRASPASO` se rechaza al
	 *    valor más seguro, nunca se escribe a ciegas.
	 * 2. **El secreto nunca sale del formulario para volver a entrar.** `render_traspaso_
	 *    control_center()` nunca lo re-enseña (ni entero ni recortado -- «recortar no es
	 *    filtrar»), así que un campo vacío en el POST significa «no lo toques», no
	 *    «bórralo». Borrarlo de verdad exige la casilla `vopi_cc_borrar_secreto`, explícita.
	 * 3. **Cambiar la clave invalida el `install_id` guardado.** Ese identificador lo asignó
	 *    UN panel concreto para UNA licencia concreta; si cambia, seguir usándolo sería
	 *    preguntarle al panel nuevo por una instalación que no es la suya -- el mismo «qué
	 *    hace cuando no puede saber la respuesta» de siempre, aplicado a una identidad que
	 *    dejó de ser válida. `base_url` YA NO es un campo de este formulario (ver el punto
	 *    siguiente), así que no puede invalidar nada por sí sola.
	 *
	 * 🔴 4ª decisión, añadida el 12-sep-2026 (hallazgo ALTO #2 de Codex): `vopi_cc_base_url`
	 * YA NO se lee del `$_POST`. Antes de esto, cualquier `manage_woocommerce` (Shop Manager,
	 * no admin) podía escribir aquí un servidor propio, y el canal de artefactos descargaba
	 * de ESE servidor tanto las claves de firma como el ZIP -- un Shop Manager podía
	 * convertir el campo de licencia en una fuente de código ejecutable, autofirmando su
	 * propio paquete. `base_url` es ahora fija (`VOPI_Validacion::base_url_efectiva()`); el
	 * único sitio donde puede cambiar es una constante en `wp-config.php`, fuera del alcance
	 * de cualquier pantalla de WordPress.
	 */
	protected function guardar_traspaso_cc() {
		if ( ! class_exists( 'VOPI_Validacion' ) ) {
			return;
		}

		// H2 (revision adversarial 0.18.2, 23-sep-2026): un comprador `VLT-` vive en
		// `solo_nuevo`, y sus credenciales las pone el canje, no este formulario. Guardarlo le
		// degradaba a `solo_viejo` (el formulario no ofrece `solo_nuevo`) o le dejaba sin
		// secreto, y en las dos el panel nuevo dejaba de consultarse: el Pro se CONGELABA
		// (revocado seguía encendido; apagado no volvía nunca). En `solo_nuevo` este formulario
		// no cambia nada: solo vuelve a comprobar, que es lo único útil que puede hacer aquí.
		if ( VOPI_Validacion::MODO_SOLO_NUEVO === get_option( VOPI_Validacion::OPCION_MODO ) ) {
			VOPI_Validacion::corroborar();
			return;
		}

		$modos_permitidos = array( VOPI_Validacion::MODO_SOLO_VIEJO, VOPI_Validacion::MODO_TRASPASO );
		$modo             = isset( $_POST['vopi_cc_modo'] ) ? sanitize_key( wp_unslash( $_POST['vopi_cc_modo'] ) ) : VOPI_Validacion::MODO_SOLO_VIEJO; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_guardar_traspaso_cc antes de llamar a este método protegido.
		if ( ! in_array( $modo, $modos_permitidos, true ) ) {
			$modo = VOPI_Validacion::MODO_SOLO_VIEJO;
		}
		update_option( VOPI_Validacion::OPCION_MODO, $modo );

		// Se mantiene la opción en sincronía con el valor efectivo SOLO para que la base de
		// datos y la pantalla lo reflejen -- nada lee esta opción para construir una petición
		// real (ver `VOPI_Validacion::base_url_efectiva()`), así que un `vopi_cc_base_url`
		// falsificado en el POST no tiene ningún efecto.
		update_option( VOPI_Validacion::OPCION_BASE_URL, VOPI_Validacion::base_url_efectiva() );

		$license_key_anterior = (string) get_option( VOPI_Validacion::OPCION_LICENSE_KEY, '' );

		$license_key = isset( $_POST['vopi_cc_license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['vopi_cc_license_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_guardar_traspaso_cc antes de llamar a este método protegido.
		update_option( VOPI_Validacion::OPCION_LICENSE_KEY, $license_key );

		$secreto_nuevo  = isset( $_POST['vopi_cc_license_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['vopi_cc_license_secret'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_guardar_traspaso_cc antes de llamar a este método protegido.
		$borrar_secreto = ! empty( $_POST['vopi_cc_borrar_secreto'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_guardar_traspaso_cc antes de llamar a este método protegido.
		if ( '' !== trim( $secreto_nuevo ) ) {
			update_option( VOPI_Validacion::OPCION_LICENSE_SECRET, $secreto_nuevo );
		} elseif ( $borrar_secreto ) {
			delete_option( VOPI_Validacion::OPCION_LICENSE_SECRET );
		}

		if ( $license_key !== $license_key_anterior ) {
			delete_option( VOPI_Validacion::OPCION_INSTALL_ID );
			delete_option( VOPI_Validacion::OPCION_ULTIMO );
		}

		// Se comprueba EN EL ACTO, igual que la licencia vieja: quien acaba de guardar tiene
		// que ver si el panel nuevo contesta, sin esperar a la siguiente vuelta del cron.
		VOPI_Validacion::corroborar();
	}

	/**
	 * Guardar ajustes saneados.
	 */
	protected function save_settings() {
		$settings = self::get_settings();

		$settings['enabled']             = ! empty( $_POST['enabled'] ) ? 'yes' : 'no'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.
		$settings['delay_days']          = isset( $_POST['delay_days'] ) ? min( 365, max( 0, absint( wp_unslash( $_POST['delay_days'] ) ) ) ) : 7; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.
		$settings['review_mode']         = ( isset( $_POST['review_mode'] ) && 'custom' === $_POST['review_mode'] ) ? 'custom' : 'product'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido; lista cerrada.
		$settings['review_url']          = isset( $_POST['review_url'] ) ? esc_url_raw( trim( wp_unslash( $_POST['review_url'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- handle_post() verifica vopi_save_settings antes; esc_url_raw() sanea y trim() va antes porque esc_url_raw solo recorta por la izquierda (sanitize_text_field borraría los %XX de una URL).
		$settings['subject']             = isset( $_POST['subject'] ) ? sanitize_text_field( wp_unslash( $_POST['subject'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.
		$settings['body']                = isset( $_POST['body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['body'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.
		$settings['button_text']         = isset( $_POST['button_text'] ) ? sanitize_text_field( wp_unslash( $_POST['button_text'] ) ) : 'Dejar una opinión'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.
		$btn_color                       = isset( $_POST['button_color'] ) ? sanitize_hex_color( wp_unslash( $_POST['button_color'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.
		$settings['button_color']        = $btn_color ? $btn_color : '#7c5cfc';
		$settings['test_email']          = isset( $_POST['test_email'] ) ? sanitize_email( wp_unslash( $_POST['test_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.
		$settings['delete_on_uninstall'] = ! empty( $_POST['delete_on_uninstall'] ) ? 'yes' : 'no'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.
		$settings['fotos_activo']        = ! empty( $_POST['fotos_activo'] ) ? 'yes' : 'no'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.

		// En la edición de pago se guardan SIEMPRE, tenga licencia o no: quien la active
		// mañana encuentra su configuración tal como la dejó. En wordpress.org las clases no
		// existen; conservar las claves previas evita pisar datos compartidos al cambiar de
		// una edición a otra.
		if ( class_exists( 'VOPI_Cupon' ) && class_exists( 'VOPI_Alerta' ) && class_exists( 'VOPI_Recordatorio' ) ) {
			$settings['cupon_activo'] = ! empty( $_POST['cupon_activo'] ) ? 'yes' : 'no'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.
			$settings['cupon_tipo']   = ( isset( $_POST['cupon_tipo'] ) && 'fixed_cart' === $_POST['cupon_tipo'] ) ? 'fixed_cart' : 'percent'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido; lista cerrada.
			// El tope de 100 no es cosmético: con «porcentaje» un 500 mal tecleado regalaría la
			// compra entera, y el descuento sale de la caja del comerciante.
			$settings['cupon_importe'] = isset( $_POST['cupon_importe'] ) ? min( 100, max( 0, absint( wp_unslash( $_POST['cupon_importe'] ) ) ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.
			$settings['cupon_dias']    = isset( $_POST['cupon_dias'] ) ? min( 365, max( 1, absint( wp_unslash( $_POST['cupon_dias'] ) ) ) ) : 30; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.

			$settings['alerta_activa'] = ! empty( $_POST['alerta_activa'] ) ? 'yes' : 'no'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.
			// Entre 1 y 4: un umbral de 5 avisaría de TODAS las opiniones, incluidas las buenas,
			// y un aviso que llega siempre deja de leerse.
			$settings['alerta_umbral'] = isset( $_POST['alerta_umbral'] ) ? min( 4, max( 1, absint( wp_unslash( $_POST['alerta_umbral'] ) ) ) ) : 2; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.
			$settings['alerta_email']  = isset( $_POST['alerta_email'] ) ? sanitize_email( wp_unslash( $_POST['alerta_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.

			$settings['recordatorio_activo'] = ! empty( $_POST['recordatorio_activo'] ) ? 'yes' : 'no'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.
			$settings['recordatorio_dias']   = isset( $_POST['recordatorio_dias'] ) ? min( 60, max( 1, absint( wp_unslash( $_POST['recordatorio_dias'] ) ) ) ) : 5; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_save_settings antes de llamar a este método protegido.
		}

		update_option( VOPI_OPTION, $settings );
	}

	/**
	 * Enviar email de prueba.
	 *
	 * @return bool
	 */
	protected function send_test() {
		$settings = self::get_settings();
		$to       = isset( $_POST['test_email'] ) ? sanitize_email( wp_unslash( $_POST['test_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verifica vopi_send_test antes de llamar a este método protegido.
		if ( ! $to || ! is_email( $to ) ) {
			$to = get_option( 'admin_email' );
		}

		$ok = VOPI_Mailer::send_test( $to, $settings );
		VOPI_Logger::log(
			0,
			$ok ? 'test' : 'error',
			$ok ? __( 'Email de prueba entregado al servidor de correo. wp_mail OK; no confirma la entrega al buzón.', 'veltrio-verified-reviews-for-woocommerce' ) : __( 'Fallo al enviar el email de prueba (wp_mail devolvió false).', 'veltrio-verified-reviews-for-woocommerce' ),
			$to
		);
		return $ok;
	}

	/**
	 * Render de la página.
	 */
	public function render_page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}

		$s      = self::get_settings();
		$notice = isset( $_GET['vopi_notice'] ) ? sanitize_key( wp_unslash( $_GET['vopi_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		// Que pestaña se esta viendo. Por defecto, los ajustes.
		$tab        = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'ajustes'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$pendientes = class_exists( 'VOPI_Pendientes' ) ? VOPI_Pendientes::cuantas_pendientes() : 0;
		?>
		<div class="wrap">
			<?php $this->render_cabecero( $s ); ?>

			<?php
			/*
			 * DONDE CAEN LOS AVISOS DE WORDPRESS. No es decoración.
			 *
			 * WordPress mete todos los `admin_notices` —los suyos, los de WooCommerce y los de
			 * cualquier otro plugin instalado— al principio de la página. Con el cabecero de
			 * Veltrio ahí arriba, los avisos aparecían ENCIMA del cabecero y lo primero que veía
			 * el comerciante era una pila de cajas amarillas de otros plugins tapando la marca.
			 *
			 * `wp-header-end` es la marca oficial de WordPress para decir «los avisos van
			 * después de esto». Con ella, el cabecero se queda arriba y los avisos caen debajo,
			 * que es su sitio. El `<hr>` no se ve: WordPress lo oculta.
			 */
			?>
			<hr class="wp-header-end">

			<?php if ( 'saved' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Ajustes guardados.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p></div>
			<?php elseif ( 'test_ok' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Email de prueba entregado al servidor de correo (wp_mail OK). No confirma la entrega al buzón.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p></div>
			<?php elseif ( 'test_fail' === $notice ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'No se pudo enviar el email de prueba. Revisa la configuración de correo (SMTP) y los logs.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p></div>
			<?php elseif ( 'pagina_ok' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Página creada y publicada. Enlázala desde el pie de tu tienda para que la vean tus clientes.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p></div>
			<?php elseif ( 'pagina_error' === $notice ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'No se pudo crear la página. Comprueba que tienes permisos para publicar páginas.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p></div>
			<?php elseif ( 'rescatados' === $notice ) : ?>
				<?php
				// Se dice lo que ha pasado DE VERDAD: puestos en cola, no «enviados». El
				// correo sale en la siguiente vuelta del cron y solo si el envío está activado.
				$n_rescatados = isset( $_GET['vopi_n'] ) ? absint( wp_unslash( $_GET['vopi_n'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				?>
				<div class="notice notice-success is-dismissible"><p>
					<?php
					printf(
						/* translators: %d: número de pedidos. */
						esc_html( _n(
							'%d pedido puesto en la cola. El correo sale en la siguiente vuelta del cron.',
							'%d pedidos puestos en la cola. Los correos salen en la siguiente vuelta del cron.',
							$n_rescatados,
							'veltrio-verified-reviews-for-woocommerce'
						) ),
						esc_html( $n_rescatados )
					);
					?>
					<?php if ( 'yes' !== $s['enabled'] ) : ?>
						<strong><?php esc_html_e( 'Ojo: las solicitudes están desactivadas, así que no saldrá nada hasta que las actives.', 'veltrio-verified-reviews-for-woocommerce' ); ?></strong>
					<?php endif; ?>
				</p></div>
			<?php elseif ( 'cola_vaciada' === $notice ) : ?>
				<?php $n_cola = isset( $_GET['vopi_n'] ) ? absint( wp_unslash( $_GET['vopi_n'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p>
					<?php
					printf(
						/* translators: %d: solicitudes canceladas. */
						esc_html( _n(
							'%d solicitud cancelada. No saldrá ese correo.',
							'%d solicitudes canceladas. No saldrán esos correos.',
							$n_cola,
							'veltrio-verified-reviews-for-woocommerce'
						) ),
						esc_html( $n_cola )
					);
					?>
					<?php esc_html_e( 'Los pedidos afectados quedan cerrados: la red de seguridad no los volverá a poner en cola.', 'veltrio-verified-reviews-for-woocommerce' ); ?>
				</p></div>
			<?php elseif ( 'registro_borrado' === $notice ) : ?>
				<?php $n_reg = isset( $_GET['vopi_n'] ) ? absint( wp_unslash( $_GET['vopi_n'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p>
					<?php
					printf(
						/* translators: %d: eventos borrados. */
						esc_html( _n( '%d evento borrado del registro.', '%d eventos borrados del registro.', $n_reg, 'veltrio-verified-reviews-for-woocommerce' ) ),
						esc_html( $n_reg )
					);
					?>
					<?php esc_html_e( 'No se ha tocado ninguna opinión ni ningún pedido.', 'veltrio-verified-reviews-for-woocommerce' ); ?>
				</p></div>
			<?php elseif ( 'respuesta_ok' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Respuesta guardada. Ya se ve debajo de la opinión en la ficha del producto.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p></div>
			<?php elseif ( 'respuesta_quitada' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Respuesta retirada. Queda en la papelera de Comentarios por si la necesitas.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p></div>
			<?php elseif ( 'respuesta_vacia' === $notice ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'No se ha guardado nada: la respuesta estaba vacía y no había ninguna anterior que retirar.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p></div>
			<?php elseif ( 'respuesta_error' === $notice && class_exists( 'VOPI_Respuesta' ) ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'No se pudo guardar la respuesta. Comprueba que la licencia Pro está activa y que tienes permiso para moderar comentarios.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p></div>
			<?php elseif ( 'licencia' === $notice && class_exists( 'VOPI_Licencia' ) ) : ?>
				<?php
				// El aviso NO dice «licencia activada»: dice lo que contestó el servidor. Si
				// no se pudo preguntar, se lee tal cual, en vez de dar por bueno un verde.
				$estado_lic = VOPI_Licencia::resumen_estado();
				$clase_lic  = ( 'ok' === $estado_lic['tono'] ) ? 'notice-success' : ( 'error' === $estado_lic['tono'] ? 'notice-error' : 'notice-warning' );
				?>
				<div class="notice <?php echo esc_attr( $clase_lic ); ?> is-dismissible"><p><?php echo esc_html( $estado_lic['texto'] ); ?></p></div>
			<?php elseif ( 'licencia_cc' === $notice && class_exists( 'VOPI_Validacion' ) ) : ?>
				<?php
				// Un código VLT- se comprueba contra el panel NUEVO (ver handle_post()) --
				// aquí se enseña SU resultado, nunca el del panel viejo (que nunca llegó a
				// consultarse: no puede reconocer un código de este tipo).
				$estado_cc_lic = VOPI_Validacion::resumen_estado();
				$clase_cc_lic  = ( 'ok' === $estado_cc_lic['tono'] ) ? 'notice-success' : ( 'error' === $estado_cc_lic['tono'] ? 'notice-error' : 'notice-warning' );
				?>
				<div class="notice <?php echo esc_attr( $clase_cc_lic ); ?> is-dismissible"><p><?php echo esc_html( $estado_cc_lic['texto'] ); ?></p></div>
			<?php elseif ( 'traspaso_cc' === $notice && class_exists( 'VOPI_Validacion' ) ) : ?>
				<?php
				$estado_cc = VOPI_Validacion::resumen_estado();
				$clase_cc  = ( 'ok' === $estado_cc['tono'] ) ? 'notice-success' : ( 'error' === $estado_cc['tono'] ? 'notice-error' : 'notice-warning' );
				?>
				<div class="notice <?php echo esc_attr( $clase_cc ); ?> is-dismissible"><p><?php echo esc_html( $estado_cc['texto'] ); ?></p></div>
			<?php endif; ?>

			<?php if ( 'aprobada' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Opinión aprobada: ya se ve en la ficha del producto.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p></div>
			<?php elseif ( 'rechazada' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Opinión enviada a la papelera. No se ha borrado: se puede recuperar desde Comentarios.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p></div>
			<?php elseif ( 'no_existe' === $notice || 'no_es_opinion' === $notice ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'No se ha podido moderar: esa opinión ya no está o no es una valoración de producto.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p></div>
			<?php endif; ?>

			<?php if ( 'yes' !== $s['enabled'] ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'Las solicitudes de opinión están DESACTIVADAS: no se enviará ningún correo hasta que marques la casilla de abajo y guardes.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p></div>
			<?php endif; ?>

			<?php if ( class_exists( 'VOPI_Pendientes' ) ) { VOPI_Pendientes::render_resumen(); } ?>

			<h2 class="nav-tab-wrapper" style="margin-top:18px;">
				<a href="<?php echo esc_url( $this->page_url() ); ?>" class="nav-tab <?php echo 'pendientes' === $tab ? '' : 'nav-tab-active'; ?>">
					<?php esc_html_e( 'Ajustes', 'veltrio-verified-reviews-for-woocommerce' ); ?>
				</a>
				<a href="<?php echo esc_url( $this->page_url( array( 'tab' => 'pendientes' ) ) ); ?>" class="nav-tab <?php echo 'pendientes' === $tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Pendientes', 'veltrio-verified-reviews-for-woocommerce' ); ?>
					<?php if ( $pendientes > 0 ) : ?>
						<span class="update-plugins count-<?php echo esc_attr( $pendientes ); ?>" style="margin-left:6px;"><span class="plugin-count"><?php echo esc_html( $pendientes ); ?></span></span>
					<?php endif; ?>
				</a>
				<a href="<?php echo esc_url( $this->page_url( array( 'tab' => 'publicadas' ) ) ); ?>" class="nav-tab <?php echo 'publicadas' === $tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Publicadas', 'veltrio-verified-reviews-for-woocommerce' ); ?>
				</a>
			</h2>

			<?php
			// La pestaña de moderación no comparte nada con la de ajustes: se pinta y se sale.
			if ( 'pendientes' === $tab ) {
				VOPI_Pendientes::render();
				echo '</div>';
				return;
			}
			if ( 'publicadas' === $tab ) {
				VOPI_Pendientes::render_publicadas();
				echo '</div>';
				return;
			}
			?>

			<?php if ( 'product' === $s['review_mode'] && 'yes' !== get_option( 'woocommerce_enable_reviews' ) ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'Tienes las valoraciones desactivadas en WooCommerce → Ajustes → Productos. Con el destino «ficha del producto», las opiniones no se podrán guardar.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p></div>
			<?php endif; ?>

			<?php if ( 'yes' === $s['enabled'] && 'custom' === $s['review_mode'] && empty( $s['review_url'] ) ) : ?>
				<div class="notice notice-warning"><p><?php echo wp_kses_post( __( 'Has elegido <strong>enlace fijo</strong> como destino pero está vacío. Los pedidos que se completen quedarán <strong>en espera</strong> y se les enviará el correo en cuanto pongas el enlace (se reintenta cada hora, hasta 10 veces). También puedes cambiar el destino a «ficha del producto».', 'veltrio-verified-reviews-for-woocommerce' ) ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="">
				<?php wp_nonce_field( 'vopi_save_settings' ); ?>
				<input type="hidden" name="vopi_action" value="save">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Activar solicitudes de opinión', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
						<td>
							<label><input type="checkbox" name="enabled" value="yes" <?php checked( 'yes', $s['enabled'] ); ?>> <?php esc_html_e( 'Enviar solicitudes de opinión tras completar pedidos.', 'veltrio-verified-reviews-for-woocommerce' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="vopi_delay"><?php esc_html_e( 'Días de espera', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
						<td>
							<input type="number" id="vopi_delay" name="delay_days" min="0" max="365" value="<?php echo esc_attr( $s['delay_days'] ); ?>" class="small-text"> <?php esc_html_e( 'días tras completar el pedido.', 'veltrio-verified-reviews-for-woocommerce' ); ?>
							<p class="description"><?php esc_html_e( 'Se aplica a pedidos nuevos. 0 = en la próxima ejecución del cron.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Destino de la opinión', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
						<td>
							<label style="display:block;margin-bottom:6px;"><input type="radio" name="review_mode" value="product" <?php checked( 'custom' !== $s['review_mode'] ); ?>> <?php echo wp_kses_post( __( '<strong>La ficha del producto comprado</strong> (recomendado) — la valoración queda visible en el producto.', 'veltrio-verified-reviews-for-woocommerce' ) ); ?></label>
							<label style="display:block;"><input type="radio" name="review_mode" value="custom" <?php checked( 'custom' === $s['review_mode'] ); ?>> <?php esc_html_e( 'Un enlace fijo (Google u otra página).', 'veltrio-verified-reviews-for-woocommerce' ); ?></label>
							<p class="description"><?php echo wp_kses_post( __( 'En modo «ficha del producto», el botón lleva a la sección de valoraciones del producto que compró el cliente. Requiere tener activadas las valoraciones en <em>WooCommerce → Ajustes → Productos</em>.', 'veltrio-verified-reviews-for-woocommerce' ) ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="vopi_url"><?php esc_html_e( 'Enlace fijo', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
						<td>
							<input type="url" id="vopi_url" name="review_url" value="<?php echo esc_attr( $s['review_url'] ); ?>" class="regular-text" placeholder="https://g.page/r/...">
							<p class="description"><?php echo wp_kses_post( __( 'Solo se usa si eliges «enlace fijo» arriba (por ejemplo, tu página de reseñas de Google). La variable <code>{review_link}</code> del texto se rellena sola según el modo.', 'veltrio-verified-reviews-for-woocommerce' ) ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="vopi_subject"><?php esc_html_e( 'Asunto del email', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="vopi_subject" name="subject" value="<?php echo esc_attr( $s['subject'] ); ?>" class="large-text" required>
							<p class="description"><?php esc_html_e( 'No lo dejes vacío: el cliente recibiría un correo sin asunto.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="vopi_body"><?php esc_html_e( 'Texto del email', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
						<td>
							<textarea id="vopi_body" name="body" rows="12" class="large-text"><?php echo esc_textarea( $s['body'] ); ?></textarea>
							<p class="description">
								<?php esc_html_e( 'Variables:', 'veltrio-verified-reviews-for-woocommerce' ); ?>
								<code>{customer_name}</code> · <code>{order_id}</code> · <code>{shop_name}</code> · <code>{review_link}</code>
								<br><?php echo wp_kses_post( __( '<code>{review_link}</code> solo funciona en el texto, no en el asunto.', 'veltrio-verified-reviews-for-woocommerce' ) ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="vopi_btn"><?php esc_html_e( 'Texto del botón', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="vopi_btn" name="button_text" value="<?php echo esc_attr( $s['button_text'] ); ?>" class="regular-text" required>
							<p class="description"><?php esc_html_e( 'No lo dejes vacío: el botón del correo saldría sin texto.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="vopi_btn_color"><?php esc_html_e( 'Color del botón', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
						<td>
							<input type="color" id="vopi_btn_color" name="button_color" value="<?php echo esc_attr( $s['button_color'] ); ?>" style="width:60px;height:34px;vertical-align:middle;padding:2px;">
							<code style="margin-left:8px;"><?php echo esc_html( $s['button_color'] ); ?></code>
							<p class="description">
								<?php
								printf(
									/* translators: %s: texto del botón. */
									esc_html__( 'Color de fondo del botón «%s» en el correo. El texto va siempre en blanco, así que elige un color oscuro para que se lea.', 'veltrio-verified-reviews-for-woocommerce' ),
									esc_html( $s['button_text'] )
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="vopi_test"><?php esc_html_e( 'Email de prueba', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
						<td>
							<input type="email" id="vopi_test" name="test_email" value="<?php echo esc_attr( $s['test_email'] ); ?>" class="regular-text" placeholder="tu@correo.com">
							<p class="description"><?php esc_html_e( 'Si lo dejas vacío, la prueba se envía al email del administrador.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Fotos en las opiniones', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
						<td>
							<label><input type="checkbox" name="fotos_activo" value="yes" <?php checked( 'yes', isset( $s['fotos_activo'] ) ? $s['fotos_activo'] : 'no' ); ?>> <?php esc_html_e( 'Dejar que el cliente adjunte una foto del producto con su opinión.', 'veltrio-verified-reviews-for-woocommerce' ); ?></label>
							<p class="description">
								<?php
								printf(
									/* translators: %d: megabytes. */
									esc_html__( 'Una foto por producto, en JPG, PNG o WEBP y hasta %d MB. Se comprueba que el fichero sea de verdad una imagen, se le quitan los datos de localización que guarda la cámara y no se publica hasta que apruebes la opinión.', 'veltrio-verified-reviews-for-woocommerce' ),
									(int) ( VOPI_Foto::MAX_BYTES / 1048576 )
								);
								?>
							</p>
							<p class="description">
								<?php esc_html_e( 'Apagado de serie: aceptar ficheros de gente sin registrar es una decisión tuya.', 'veltrio-verified-reviews-for-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Al desinstalar', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
						<td>
							<label><input type="checkbox" name="delete_on_uninstall" value="yes" <?php checked( 'yes', $s['delete_on_uninstall'] ); ?>> <?php esc_html_e( 'Eliminar todos los datos del plugin al desinstalarlo (ajustes, registro y marcas en pedidos).', 'veltrio-verified-reviews-for-woocommerce' ); ?></label>
							<p class="description"><?php esc_html_e( 'Si está desmarcado, al desinstalar no se borra nada. Las opiniones ya publicadas no se borran nunca.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>

				<?php if ( class_exists( 'VOPI_Cupon' ) && class_exists( 'VOPI_Alerta' ) && class_exists( 'VOPI_Recordatorio' ) && class_exists( 'VOPI_Exclusion' ) && class_exists( 'VOPI_Respuesta' ) ) : ?>
					<?php $this->render_campos_pro( $s ); ?>
				<?php else : ?>
					<?php VOPI_Pro::render_aviso(); ?>
				<?php endif; ?>

				<?php submit_button( __( 'Guardar cambios', 'veltrio-verified-reviews-for-woocommerce' ) ); ?>
			</form>

			<?php $this->render_cumplimiento( $s ); ?>

			<?php $this->render_pendientes_de_antes( $s ); ?>

			<?php if ( class_exists( 'VOPI_Licencia' ) ) { $this->render_licencia(); } ?>

			<?php if ( class_exists( 'VOPI_Validacion' ) ) { $this->render_traspaso_control_center(); } ?>

			<hr>
			<h2><?php esc_html_e( 'Enviar email de prueba', 'veltrio-verified-reviews-for-woocommerce' ); ?></h2>
			<p><?php echo wp_kses_post( __( 'Envía una muestra (con datos de ejemplo) a la dirección de «Email de prueba». <em>Guarda los cambios antes si has modificado el texto.</em>', 'veltrio-verified-reviews-for-woocommerce' ) ); ?></p>
			<?php if ( 'custom' !== $s['review_mode'] ) : ?>
				<p class="description"><?php esc_html_e( 'Aviso: en modo «ficha del producto» el correo de prueba no lleva un enlace real, porque el enlace se genera para cada pedido concreto.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
			<?php endif; ?>
			<form method="post" action="">
				<?php wp_nonce_field( 'vopi_send_test' ); ?>
				<input type="hidden" name="vopi_action" value="test">
				<input type="email" name="test_email" value="<?php echo esc_attr( $s['test_email'] ); ?>" class="regular-text" placeholder="tu@correo.com">
				<?php submit_button( __( 'Enviar prueba', 'veltrio-verified-reviews-for-woocommerce' ), 'secondary', 'submit', false ); ?>
			</form>

			<hr>
			<h2><?php esc_html_e( 'Últimos eventos', 'veltrio-verified-reviews-for-woocommerce' ); ?></h2>
			<?php $this->render_logs(); ?>
		</div>
		<?php
	}

	/**
	 * EL CABECERO DE VELTRIO. El mismo que llevan los demás plugios de la casa.
	 *
	 * POR QUE ESTE Y NO OTRO (13-ago-2026)
	 *
	 * Aquí había una barra azul plana de fondo `#171450`, con la «V» del logo y la palabra
	 * «eltrio» escrita AL LADO en texto. No era el cabecero de Veltrio: era una versión
	 * pobre que se le parecía. Y tenía un fallo feo: si la imagen no cargaba —un bloqueador,
	 * un fallo de red, el correo del cliente— en la pantalla se leía «eltrio».
	 *
	 * El cabecero de la casa es el que llevan el conector de Quipu y el de B2Brouter:
	 * `admin/admin-settings.php` del conector, clase `.wcqc-vah`, anotado ahí como «Header
	 * premium Veltrio - copia literal de B2B». Se trae tal cual, cambiando solo el prefijo
	 * a `vopi-vah` para que las reglas no choquen si dos plugins de Veltrio conviven en la
	 * misma pantalla.
	 *
	 * 🔑 Si ese cabecero cambia allí, cambia aquí. Es el sello de la marca, no la decoración
	 * de este plugin: no se retoca por gusto en un producto suelto.
	 *
	 * LOS DOS DISTINTIVOS DICEN LA VERDAD. No hay ningún «todo en orden» de adorno: uno dice
	 * si las solicitudes están activadas —que es un ajuste real, leído de la base de datos— y
	 * el otro si el Pro está activo. Nada más. Un distintivo verde que no responde a una
	 * comprobación real es peor que no tener distintivo.
	 *
	 * @param array $s Ajustes actuales.
	 */
	protected function render_cabecero( $s ) {
		$activo = isset( $s['enabled'] ) && 'yes' === $s['enabled'];
		$pro    = class_exists( 'VOPI_Pro' ) && VOPI_Pro::es_pro();
		$logo   = defined( 'VOPI_URL' ) ? VOPI_URL . 'assets/veltrio-logo.webp' : '';
		?>
		<div class="vopi-vah">
			<div class="vah-top">
				<div class="vah-brand">
					<?php if ( $logo ) : ?>
						<img class="vah-logo" src="<?php echo esc_url( $logo ); ?>" alt="Veltrio">
					<?php endif; ?>
					<div class="vah-title-block">
						<h1>
							<?php esc_html_e( 'Veltrio Verified Reviews para WooCommerce', 'veltrio-verified-reviews-for-woocommerce' ); ?>
							<?php if ( defined( 'VOPI_VERSION' ) ) : ?>
								<span class="vah-version">v<?php echo esc_html( VOPI_VERSION ); ?></span>
							<?php endif; ?>
						</h1>
						<div class="vah-subtitle">
							<?php esc_html_e( 'Pide opiniones a tus clientes por email después de la compra. Valoran con estrellas sin registrarse y la reseña queda en la ficha del producto.', 'veltrio-verified-reviews-for-woocommerce' ); ?>
						</div>
					</div>
				</div>
			</div>
			<div class="vah-bottom">
				<div class="vah-badges">
					<span class="vah-badge <?php echo $activo ? 'ok' : 'idle'; ?>">
						<span class="dot"></span>
						<?php
						echo esc_html(
							$activo
								? __( 'Solicitudes activadas', 'veltrio-verified-reviews-for-woocommerce' )
								: __( 'Solicitudes desactivadas', 'veltrio-verified-reviews-for-woocommerce' )
						);
						?>
					</span>
					<span class="vah-badge <?php echo $pro ? 'ok' : 'idle'; ?>">
						<span class="dot"></span>
						<?php
						echo esc_html(
							$pro
								? __( 'Pro activo', 'veltrio-verified-reviews-for-woocommerce' )
								: __( 'Versión base', 'veltrio-verified-reviews-for-woocommerce' )
						);
						?>
					</span>
				</div>
				<div class="vah-actions">
					<?php
					/*
					 * EL BOTÓN CAMBIA SEGÚN LA TIENDA, y no es un adorno: a quien todavía no
					 * tiene el Pro se le ofrece; a quien ya lo ha comprado se le deja de
					 * vender y se le enseña el resto del catálogo. Seguir ofreciendo lo que
					 * alguien ya ha pagado es la forma más rápida de parecer un plugin que no
					 * se entera de nada.
					 */
					if ( ! $pro ) :
						?>
						<a class="vah-btn primary" href="<?php echo esc_url( VOPI_Pro::url_comprar() ); ?>" target="_blank" rel="noopener">
							<?php esc_html_e( 'Conseguir el Pro', 'veltrio-verified-reviews-for-woocommerce' ); ?>
						</a>
					<?php endif; ?>
					<a class="vah-btn<?php echo $pro ? ' primary' : ''; ?>" href="https://veltrio.es/productos/" target="_blank" rel="noopener">
						<?php esc_html_e( 'Ver los plugins de Veltrio', 'veltrio-verified-reviews-for-woocommerce' ); ?>
					</a>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Los ajustes de las funciones de pago.
	 *
	 * DOS DECISIONES QUE PARECEN DETALLES Y NO LO SON
	 *
	 * 1. Los campos NO van `disabled` cuando la tienda no tiene Pro. Un campo deshabilitado
	 *    no se envía con el formulario, así que al guardar cualquier otra cosa se perdería
	 *    lo que hubiera configurado — y el día que active la licencia se encontraría el
	 *    cupón apagado sin saber por qué. Se dejan editables y se guardan; lo que no corre
	 *    es la función, y de eso ya se encargan `VOPI_Cupon` y `VOPI_Recordatorio`.
	 *
	 * 2. El aviso dice la verdad completa: que se guardan y que NO tienen efecto todavía.
	 *    Enseñar campos que parecen funcionar y no hacen nada es peor que no enseñarlos.
	 *
	 * @param array $s Ajustes actuales.
	 */
	protected function render_campos_pro( $s ) {
		$pro = VOPI_Pro::es_pro();
		?>
		<h2 style="margin-top:28px;"><?php esc_html_e( 'Funciones Pro', 'veltrio-verified-reviews-for-woocommerce' ); ?></h2>
		<?php if ( ! $pro ) : ?>
			<div class="notice notice-info inline" style="margin:12px 0;">
				<p><?php echo wp_kses_post( __( 'Esta tienda <strong>no tiene el Pro activo</strong>. Puedes dejarlo configurado: se guarda, pero <strong>no se envía ningún cupón ni ningún recordatorio</strong> hasta que introduzcas una licencia válida abajo.', 'veltrio-verified-reviews-for-woocommerce' ) ); ?></p>
			</div>
		<?php endif; ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Avisarme de las opiniones malas', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
				<td>
					<label><input type="checkbox" name="alerta_activa" value="yes" <?php checked( 'yes', isset( $s['alerta_activa'] ) ? $s['alerta_activa'] : 'no' ); ?>> <?php esc_html_e( 'Recibir un correo en cuanto entre una valoración baja.', 'veltrio-verified-reviews-for-woocommerce' ); ?></label>
					<p class="description">
						<?php echo wp_kses_post( __( 'Llega <strong>antes de que la opinión se apruebe</strong>, con la nota, el producto, lo que ha escrito y el correo del cliente. Una llamada el mismo día vale más que la respuesta más educada dentro de dos semanas.', 'veltrio-verified-reviews-for-woocommerce' ) ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="vopi_alerta_umbral"><?php esc_html_e( 'A partir de cuántas estrellas', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
				<td>
					<select id="vopi_alerta_umbral" name="alerta_umbral">
						<?php
						$umbral_actual = isset( $s['alerta_umbral'] ) ? (int) $s['alerta_umbral'] : 2;
						for ( $u = 1; $u <= 4; $u++ ) :
							?>
							<option value="<?php echo esc_attr( $u ); ?>" <?php selected( $umbral_actual, $u ); ?>>
								<?php
								printf(
									/* translators: %d: número de estrellas. */
									esc_html( _n( '%d estrella o menos', '%d estrellas o menos', $u, 'veltrio-verified-reviews-for-woocommerce' ) ),
									esc_html( $u )
								);
								?>
							</option>
						<?php endfor; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="vopi_alerta_email"><?php esc_html_e( 'Avisarme a', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
				<td>
					<input type="email" id="vopi_alerta_email" name="alerta_email" value="<?php echo esc_attr( isset( $s['alerta_email'] ) ? $s['alerta_email'] : '' ); ?>" class="regular-text" placeholder="tu@correo.com">
					<p class="description"><?php esc_html_e( 'Si lo dejas vacío, al correo del administrador.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Cupón por opinar', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
				<td>
					<label><input type="checkbox" name="cupon_activo" value="yes" <?php checked( 'yes', $s['cupon_activo'] ); ?>> <?php esc_html_e( 'Enviar un cupón de descuento a quien deje su opinión.', 'veltrio-verified-reviews-for-woocommerce' ); ?></label>
					<p class="description">
						<?php echo wp_kses_post( __( 'Se emite <strong>uno por pedido</strong> y <strong>sin mirar si la opinión es buena o mala</strong>: premiar solo las valoraciones positivas es ilegal en la UE y además se acaba notando.', 'veltrio-verified-reviews-for-woocommerce' ) ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="vopi_cupon_tipo"><?php esc_html_e( 'Tipo de descuento', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
				<td>
					<select id="vopi_cupon_tipo" name="cupon_tipo">
						<option value="percent" <?php selected( 'percent', $s['cupon_tipo'] ); ?>><?php esc_html_e( 'Porcentaje sobre el total', 'veltrio-verified-reviews-for-woocommerce' ); ?></option>
						<option value="fixed_cart" <?php selected( 'fixed_cart', $s['cupon_tipo'] ); ?>><?php esc_html_e( 'Importe fijo en euros', 'veltrio-verified-reviews-for-woocommerce' ); ?></option>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="vopi_cupon_importe"><?php esc_html_e( 'Cuánto', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
				<td>
					<input type="number" id="vopi_cupon_importe" name="cupon_importe" value="<?php echo esc_attr( $s['cupon_importe'] ); ?>" min="0" max="100" step="1" class="small-text">
					<p class="description"><?php esc_html_e( 'Un 0 no emite ningún cupón. El máximo es 100, para que un dedazo no regale la compra entera.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="vopi_cupon_dias"><?php esc_html_e( 'Días que vale el cupón', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
				<td>
					<input type="number" id="vopi_cupon_dias" name="cupon_dias" value="<?php echo esc_attr( $s['cupon_dias'] ); ?>" min="1" max="365" step="1" class="small-text">
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Segundo aviso', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
				<td>
					<label><input type="checkbox" name="recordatorio_activo" value="yes" <?php checked( 'yes', $s['recordatorio_activo'] ); ?>> <?php esc_html_e( 'Recordárselo a quien no contestó al primer correo.', 'veltrio-verified-reviews-for-woocommerce' ); ?></label>
					<p class="description">
						<?php echo wp_kses_post( __( 'Se envía <strong>una sola vez</strong>, nunca a quien ya opinó y nunca fuera del plazo legal para dejar la reseña.', 'veltrio-verified-reviews-for-woocommerce' ) ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="vopi_recordatorio_dias"><?php esc_html_e( 'Días de espera', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
				<td>
					<input type="number" id="vopi_recordatorio_dias" name="recordatorio_dias" value="<?php echo esc_attr( $s['recordatorio_dias'] ); ?>" min="1" max="60" step="1" class="small-text">
					<p class="description"><?php esc_html_e( 'Contados desde que salió el primer correo.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * El estado de cumplimiento del artículo 20.4, con sus cifras.
	 *
	 * ⚠️ NO ES UN SELLO. Es el resultado de tres comprobaciones concretas, y cuando alguna
	 * falla se dice cuál y cuántas opiniones la incumplen. Un distintivo verde que saliera
	 * siempre sería exactamente lo que David no quiere: firmar algo que no se controla.
	 *
	 * @param array $s Ajustes.
	 */
	protected function render_cumplimiento( $s ) {
		if ( ! class_exists( 'VOPI_Cumplimiento' ) ) {
			return;
		}
		$e   = VOPI_Cumplimiento::revisar();
		$pro = class_exists( 'VOPI_Pro' ) && VOPI_Pro::es_pro();
		?>
		<hr>
		<h2><?php esc_html_e( 'Normativa española de opiniones', 'veltrio-verified-reviews-for-woocommerce' ); ?></h2>

		<?php if ( $e['cumple'] ) : ?>
			<div class="notice notice-success inline" style="margin:12px 0;">
				<p>
					<strong><?php esc_html_e( 'Las opiniones de esta tienda cumplen el artículo 20.4.', 'veltrio-verified-reviews-for-woocommerce' ); ?></strong>
					<?php esc_html_e( 'Comprobado ahora mismo, no es una promesa:', 'veltrio-verified-reviews-for-woocommerce' ); ?>
				</p>
			</div>
		<?php else : ?>
			<div class="notice notice-warning inline" style="margin:12px 0;">
				<p><strong><?php esc_html_e( 'Todavía no se puede afirmar que se cumpla. Falta esto:', 'veltrio-verified-reviews-for-woocommerce' ); ?></strong></p>
				<ul style="list-style:disc;margin:0 0 6px 20px;">
					<?php foreach ( $e['motivos'] as $motivo ) : ?>
						<li><?php echo esc_html( $motivo ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
		<?php endif; ?>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Opiniones de compra verificada', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
				<td>
					<strong><?php echo esc_html( $e['con_prueba'] . ' / ' . $e['total'] ); ?></strong>
					<?php if ( $e['sin_prueba'] > 0 ) : ?>
						<p class="description">
							<?php
							printf(
								/* translators: %d: número de opiniones. */
								esc_html( _n(
									'De %d no consta de qué compra viene: la recogió otro plugin, se importó o se escribió a mano. Mientras esté publicada, no se puede afirmar que todas sean de compradores reales.',
									'De %d no consta de qué compra vienen: las recogió otro plugin, se importaron o se escribieron a mano. Mientras estén publicadas, no se puede afirmar que todas sean de compradores reales.',
									$e['sin_prueba'],
									'veltrio-verified-reviews-for-woocommerce'
								) ),
								(int) $e['sin_prueba']
							);
							?>
						</p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Plazo para opinar', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
				<td>
					<?php
					printf(
						/* translators: %d: días. */
						esc_html__( '%d días desde la compra', 'veltrio-verified-reviews-for-woocommerce' ),
						(int) $e['ventana']
					);
					?>
					<p class="description"><?php esc_html_e( 'El artículo 20.4 admite como mucho 30 días naturales. Pasado el plazo, el enlace del cliente deja de funcionar solo.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Página de información', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
				<td>
					<?php if ( $e['pagina'] > 0 ) : ?>
						<a href="<?php echo esc_url( (string) get_permalink( $e['pagina'] ) ); ?>" target="_blank" rel="noopener">
							<?php esc_html_e( 'Ver la página publicada', 'veltrio-verified-reviews-for-woocommerce' ); ?>
						</a>
						<p class="description"><?php esc_html_e( 'Las cifras se recalculan solas cada vez que alguien la abre.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
					<?php else : ?>
						<form method="post" action="" style="display:inline;">
							<?php wp_nonce_field( 'vopi_crear_pagina' ); ?>
							<input type="hidden" name="vopi_action" value="crear_pagina">
							<?php submit_button( __( 'Crear la página', 'veltrio-verified-reviews-for-woocommerce' ), 'secondary', 'submit', false ); ?>
						</form>
						<p class="description"><?php esc_html_e( 'El artículo 20.4 obliga a informar de cómo se procesan las opiniones. Se crea con los datos reales de tu tienda, se actualiza sola, y es gratis: cumplir la ley no cuesta.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Los pedidos anteriores a que la red de seguridad existiera, y el botón para atenderlos.
	 *
	 * POR QUÉ ESTE BLOQUE EXISTE
	 *
	 * Al instalar o actualizar el plugin, la red de seguridad NO toca nada de antes: si lo
	 * hiciera, una tienda que actualiza recibiría de golpe los correos de dos semanas de
	 * pedidos sin que nadie pulse nada. Eso estuvo a punto de pasar en veltrio.es.
	 *
	 * Pero esos pedidos no se tiran a la basura en silencio: se enseñan aquí, con su fecha y
	 * su correo, y el comerciante decide. Ve exactamente a quién le va a escribir ANTES de
	 * escribirle, que es la diferencia entre pulsar un botón y pulsarlo a ciegas.
	 *
	 * Si no hay ninguno, este bloque no se pinta. Una caja vacía que dice «no hay nada» es
	 * ruido en una pantalla que ya tiene bastante.
	 *
	 * @param array $s Ajustes actuales.
	 */
	protected function render_pendientes_de_antes( $s ) {
		if ( ! class_exists( 'VOPI_Sender' ) ) {
			return;
		}
		$sender     = new VOPI_Sender();
		$pendientes = $sender->pendientes_de_antes( $s );
		if ( empty( $pendientes ) ) {
			return;
		}
		?>
		<hr>
		<h2><?php esc_html_e( 'Pedidos que se quedaron sin solicitud', 'veltrio-verified-reviews-for-woocommerce' ); ?></h2>
		<p>
			<?php
			printf(
				/* translators: %d: número de pedidos. */
				esc_html( _n(
					'Hay %d pedido completado que se quedó sin su solicitud de opinión, de antes de que el plugin vigilara esto.',
					'Hay %d pedidos completados que se quedaron sin su solicitud de opinión, de antes de que el plugin vigilara esto.',
					count( $pendientes ),
					'veltrio-verified-reviews-for-woocommerce'
				) ),
				count( $pendientes )
			);
			?>
			<strong><?php esc_html_e( 'No se les escribe solo:', 'veltrio-verified-reviews-for-woocommerce' ); ?></strong>
			<?php esc_html_e( 'lo decides tú. A partir de ahora, los pedidos nuevos sí se vigilan automáticamente.', 'veltrio-verified-reviews-for-woocommerce' ); ?>
		</p>
		<table class="wp-list-table widefat fixed striped" style="max-width:640px;">
			<thead>
				<tr>
					<th style="width:100px;"><?php esc_html_e( 'Pedido', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
					<th style="width:150px;"><?php esc_html_e( 'Completado', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Se escribiría a', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $pendientes as $p ) : ?>
				<tr>
					<td>
						<a href="<?php echo esc_url( admin_url( 'post.php?post=' . (int) $p['id'] . '&action=edit' ) ); ?>">
							#<?php echo esc_html( $p['id'] ); ?>
						</a>
					</td>
					<td><?php echo esc_html( $p['fecha'] ); ?></td>
					<td><?php echo esc_html( $p['correo'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<form method="post" action="" style="margin-top:12px;">
			<?php wp_nonce_field( 'vopi_rescatar' ); ?>
			<input type="hidden" name="vopi_action" value="rescatar">
			<?php submit_button( __( 'Ponerlos en cola', 'veltrio-verified-reviews-for-woocommerce' ), 'secondary', 'submit', false ); ?>
			<p class="description" style="margin-top:8px;">
				<?php esc_html_e( 'Se ponen en la cola con la misma espera que el resto. El correo sale en la siguiente vuelta del cron, y solo si las solicitudes están activadas.', 'veltrio-verified-reviews-for-woocommerce' ); ?>
			</p>
		</form>
		<?php
	}

	/**
	 * La licencia del Pro: dónde se pega la clave y qué contestó el servidor.
	 *
	 * Va en un formulario APARTE del de ajustes a propósito: comprobar la licencia sale a
	 * internet y puede tardar, y no tiene por qué arrastrar a guardar el resto.
	 *
	 * Lo que se enseña aquí sale de `VOPI_Licencia::resumen_estado()`, que dice lo que
	 * respondió el servidor la última vez y cuándo fue. Nunca «licencia correcta» a secas
	 * por el hecho de haber una clave escrita en la casilla.
	 */
	protected function render_licencia() {
		if ( ! class_exists( 'VOPI_Licencia' ) ) {
			return;
		}

		$clave  = VOPI_Licencia::clave();
		$estado = VOPI_Licencia::resumen_estado();
		$colores = array(
			'ok'     => '#1a7f37',
			'error'  => '#b32d2e',
			'aviso'  => '#bd8600',
			'neutro' => '#646970',
		);
		$color = isset( $colores[ $estado['tono'] ] ) ? $colores[ $estado['tono'] ] : $colores['neutro'];
		?>
		<hr>
		<h2><?php esc_html_e( 'Licencia', 'veltrio-verified-reviews-for-woocommerce' ); ?></h2>
		<form method="post" action="">
			<?php wp_nonce_field( 'vopi_guardar_licencia' ); ?>
			<input type="hidden" name="vopi_action" value="licencia">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="vopi_licencia"><?php esc_html_e( 'Clave de licencia', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
					<td>
						<input type="text" id="vopi_licencia" name="vopi_licencia" value="<?php echo esc_attr( $clave ); ?>" class="regular-text" autocomplete="off" spellcheck="false">
						<p class="description">
							<span style="color:<?php echo esc_attr( $color ); ?>;"><strong><?php echo esc_html( $estado['texto'] ); ?></strong></span>
						</p>
						<p class="description">
							<?php esc_html_e( 'Al guardar se comprueba contra el servidor de Veltrio. Si el servidor no responde, el Pro NO se apaga: se conserva la última respuesta.', 'veltrio-verified-reviews-for-woocommerce' ); ?>
						</p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Guardar y comprobar licencia', 'veltrio-verified-reviews-for-woocommerce' ), 'secondary' ); ?>
		</form>
		<?php
		VOPI_Pro::render_aviso();
	}

	/**
	 * Marcha del traspaso al Control Center y sus tres credenciales.
	 *
	 * EL SECRETO NUNCA SE RE-ENSEÑA (condición del Jefe, 9-sep-2026, sobre la regla ya escrita
	 * en `CLAUDE.md` de RECORTAR NO ES FILTRAR): el campo sale SIEMPRE vacío, entero o
	 * recortado -- ni los últimos caracteres para "reconocerlo". Un recorte de un secreto
	 * sigue siendo el secreto, solo que más corto; la única forma de que no viaje nada de él
	 * es no enseñar nada de él. `VOPI_Settings_Traspaso_Cc_CanarioTest`/CC4 (ver tests)
	 * mete un valor único en el secreto guardado y comprueba que NO aparece nada de él en el
	 * HTML renderizado, para que esto no dependa de que nadie se acuerde de la regla.
	 */
	protected function render_traspaso_control_center() {
		if ( ! class_exists( 'VOPI_Validacion' ) ) {
			return;
		}

		$modo_guardado        = get_option( VOPI_Validacion::OPCION_MODO, VOPI_Validacion::MODO_SOLO_VIEJO );
		$base_url             = VOPI_Validacion::base_url_efectiva();
		$license_key          = (string) get_option( VOPI_Validacion::OPCION_LICENSE_KEY, '' );
		$secreto_configurado  = '' !== trim( (string) get_option( VOPI_Validacion::OPCION_LICENSE_SECRET, '' ) );
		$estado               = VOPI_Validacion::resumen_estado();
		$colores              = array(
			'ok'     => '#1a7f37',
			'error'  => '#b32d2e',
			'aviso'  => '#bd8600',
			'neutro' => '#646970',
		);
		$color = isset( $colores[ $estado['tono'] ] ) ? $colores[ $estado['tono'] ] : $colores['neutro'];
		?>
		<?php
		// H2 (23-sep-2026): con un código VLT- la licencia vive entera en el Control Center y
		// sus credenciales las pone el canje. El formulario de abajo (y su texto sobre «el panel
		// viejo concede») era falso en esta marcha e invitaba a guardar, que degradaba la
		// licencia. Aquí solo se enseña el estado.
		if ( VOPI_Validacion::MODO_SOLO_NUEVO === $modo_guardado ) :
			?>
			<hr>
			<h2><?php esc_html_e( 'Licencia en el Control Center', 'veltrio-verified-reviews-for-woocommerce' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Tu licencia se comprueba en el Control Center de Veltrio. No hay nada que configurar aquí.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
			<p><span style="color:<?php echo esc_attr( $color ); ?>;"><strong><?php echo esc_html( $estado['texto'] ); ?></strong></span></p>
			<?php
			return;
		endif;
		?>
		<hr>
		<h2><?php esc_html_e( 'Traspaso al Control Center', 'veltrio-verified-reviews-for-woocommerce' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'El panel viejo (plugins.mine.nu) sigue siendo quien concede o revoca el Pro. El panel nuevo, aquí abajo, solo se consulta para ir poblándolo y comprobar que responde -- nunca enciende ni apaga nada por su cuenta.', 'veltrio-verified-reviews-for-woocommerce' ); ?>
		</p>
		<form method="post" action="">
			<?php wp_nonce_field( 'vopi_guardar_traspaso_cc' ); ?>
			<input type="hidden" name="vopi_action" value="traspaso_cc">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Marcha', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
					<td>
						<label style="display:block;margin-bottom:6px;">
							<input type="radio" name="vopi_cc_modo" value="<?php echo esc_attr( VOPI_Validacion::MODO_SOLO_VIEJO ); ?>" <?php checked( VOPI_Validacion::MODO_SOLO_VIEJO, $modo_guardado ); ?>>
							<?php esc_html_e( 'Solo panel viejo (por defecto) -- el panel nuevo no se consulta.', 'veltrio-verified-reviews-for-woocommerce' ); ?>
						</label>
						<label style="display:block;">
							<input type="radio" name="vopi_cc_modo" value="<?php echo esc_attr( VOPI_Validacion::MODO_TRASPASO ); ?>" <?php checked( VOPI_Validacion::MODO_TRASPASO, $modo_guardado ); ?>>
							<?php esc_html_e( 'Traspaso -- se consulta también el panel nuevo, pero el viejo sigue siendo el único que concede o revoca.', 'veltrio-verified-reviews-for-woocommerce' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Sin las tres credenciales de abajo, «traspaso» no hace nada distinto de «solo panel viejo».', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'URL del Control Center', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
					<td>
						<code><?php echo esc_html( $base_url ); ?></code>
						<p class="description"><?php esc_html_e( 'Fija -- no es un campo del formulario. Solo puede cambiarse desde una constante del propio servidor (wp-config.php), nunca desde esta pantalla, para que una cuenta con permiso de gestionar la tienda no pueda apuntar el canal de licencias a un servidor ajeno.', 'veltrio-verified-reviews-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="vopi_cc_license_key"><?php esc_html_e( 'Clave de licencia (Control Center)', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
					<td>
						<input type="text" id="vopi_cc_license_key" name="vopi_cc_license_key" value="<?php echo esc_attr( $license_key ); ?>" class="regular-text" autocomplete="off" spellcheck="false">
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="vopi_cc_license_secret"><?php esc_html_e( 'Secreto de licencia (Control Center)', 'veltrio-verified-reviews-for-woocommerce' ); ?></label></th>
					<td>
						<input
							type="password"
							id="vopi_cc_license_secret"
							name="vopi_cc_license_secret"
							value=""
							class="regular-text"
							autocomplete="off"
							spellcheck="false"
							placeholder="<?php echo esc_attr( $secreto_configurado ? __( 'Ya guardado -- deja vacío para no cambiarlo', 'veltrio-verified-reviews-for-woocommerce' ) : __( 'Sin configurar', 'veltrio-verified-reviews-for-woocommerce' ) ); ?>"
						>
						<p class="description">
							<?php
							echo esc_html(
								$secreto_configurado
									? __( 'Hay un secreto guardado. Por seguridad no se vuelve a enseñar aquí: escribe uno nuevo solo si quieres cambiarlo.', 'veltrio-verified-reviews-for-woocommerce' )
									: __( 'Sin configurar todavía.', 'veltrio-verified-reviews-for-woocommerce' )
							);
							?>
						</p>
						<?php if ( $secreto_configurado ) : ?>
							<label><input type="checkbox" name="vopi_cc_borrar_secreto" value="1"> <?php esc_html_e( 'Borrar el secreto guardado (deja el traspaso sin configurar).', 'veltrio-verified-reviews-for-woocommerce' ); ?></label>
						<?php endif; ?>
					</td>
				</tr>
			</table>
			<p class="description">
				<span style="color:<?php echo esc_attr( $color ); ?>;"><strong><?php echo esc_html( $estado['texto'] ); ?></strong></span>
			</p>
			<?php submit_button( __( 'Guardar y comprobar', 'veltrio-verified-reviews-for-woocommerce' ), 'secondary' ); ?>
		</form>
		<?php
	}

	/**
	 * Los dos botones de limpieza: cancelar lo que está en cola y vaciar el registro.
	 *
	 * POR QUE EXISTEN (16-ago-2026). Hasta hoy, un comerciante que veía tres pedidos
	 * «Programado» que no quería que salieran —uno de prueba, uno reembolsado, un cliente
	 * que ya había opinado— solo tenía una salida: apagar las solicitudes de toda la
	 * tienda. Y el registro solo se podaba solo, a los 90 días.
	 *
	 * Los dos dicen ANTES de pulsar exactamente a qué afectan y a qué no, porque el que
	 * los usa suele estar nervioso: acaba de ver que va a salir un correo que no quiere.
	 */
	protected function render_herramientas_cola() {
		$en_cola = class_exists( 'VOPI_Sender' ) ? VOPI_Sender::cuantas_en_cola() : 0;
		?>
		<div style="margin:12px 0 18px;padding:14px 16px;border:1px solid #dcdcde;border-left:4px solid #8a8a95;border-radius:6px;background:#fff;">
			<p style="margin:0 0 10px;">
				<?php
				if ( $en_cola > 0 ) {
					echo wp_kses_post(
						sprintf(
							/* translators: %d: solicitudes en cola. */
							_n(
								'Hay <strong>%d solicitud</strong> esperando a salir.',
								'Hay <strong>%d solicitudes</strong> esperando a salir.',
								$en_cola,
								'veltrio-verified-reviews-for-woocommerce'
							),
							(int) $en_cola
						)
					);
					echo ' ' . esc_html__( 'Cancelarlas no borra nada del pedido ni ninguna opinión: solo deja de escribirle a esos clientes.', 'veltrio-verified-reviews-for-woocommerce' );
				} else {
					esc_html_e( 'No hay ninguna solicitud esperando a salir.', 'veltrio-verified-reviews-for-woocommerce' );
				}
				?>
			</p>

			<form method="post" action="" style="display:inline;">
				<?php wp_nonce_field( 'vopi_vaciar_cola' ); ?>
				<input type="hidden" name="vopi_action" value="vaciar_cola">
				<button type="submit" class="button" <?php disabled( 0, $en_cola ); ?>
					onclick="return confirm('<?php echo esc_js( __( '¿Cancelar todas las solicitudes que están esperando? No se enviará ningún correo por esos pedidos. No se borra ninguna opinión.', 'veltrio-verified-reviews-for-woocommerce' ) ); ?>');">
					<?php esc_html_e( 'Vaciar la cola', 'veltrio-verified-reviews-for-woocommerce' ); ?>
				</button>
			</form>

			<form method="post" action="" style="display:inline;margin-left:8px;">
				<?php wp_nonce_field( 'vopi_borrar_registro' ); ?>
				<input type="hidden" name="vopi_action" value="borrar_registro">
				<button type="submit" class="button"
					onclick="return confirm('<?php echo esc_js( __( '¿Borrar el historial de eventos? Se pierde el rastro de lo que se envió y cuándo. No afecta a las opiniones ni a los pedidos.', 'veltrio-verified-reviews-for-woocommerce' ) ); ?>');">
					<?php esc_html_e( 'Borrar el registro', 'veltrio-verified-reviews-for-woocommerce' ); ?>
				</button>
			</form>
		</div>
		<?php
	}

	/**
	 * Tabla de logs recientes.
	 */
	protected function render_logs() {
		if ( ! VOPI_Logger::is_healthy() ) {
			echo '<div class="notice notice-error inline"><p>' . wp_kses_post(
				sprintf(
					/* translators: %s: nombre de la tabla de base de datos. */
					__( '<strong>El registro de eventos no está operativo:</strong> no se encuentra la tabla <code>%s</code>. Desactiva y vuelve a activar el plugin para recrearla. Mientras tanto, los envíos siguen funcionando pero no queda constancia de ellos.', 'veltrio-verified-reviews-for-woocommerce' ),
					esc_html( VOPI_Logger::table_name() )
				)
			) . '</p></div>';
			return;
		}

		$por_pagina = 30;
		$filtro     = isset( $_GET['vopi_estado'] ) ? sanitize_key( wp_unslash( $_GET['vopi_estado'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$pagina     = isset( $_GET['vopi_pag'] ) ? max( 1, absint( wp_unslash( $_GET['vopi_pag'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$total      = VOPI_Logger::count_all( $filtro );
		$paginas    = max( 1, (int) ceil( $total / $por_pagina ) );
		$pagina     = min( $pagina, $paginas );
		$rows       = VOPI_Logger::get_recent( $por_pagina, $filtro, ( $pagina - 1 ) * $por_pagina );

		if ( empty( $rows ) && ! $filtro ) {
			echo '<p>' . esc_html__( 'Todavía no hay eventos registrados.', 'veltrio-verified-reviews-for-woocommerce' ) . '</p>';
			return;
		}

		$labels = array(
			'scheduled' => __( 'Programado', 'veltrio-verified-reviews-for-woocommerce' ),
			'sent'      => __( 'Enviado', 'veltrio-verified-reviews-for-woocommerce' ),
			'review'    => __( 'Opinión recibida', 'veltrio-verified-reviews-for-woocommerce' ),
			'skipped'   => __( 'Omitido', 'veltrio-verified-reviews-for-woocommerce' ),
			'error'     => __( 'Error', 'veltrio-verified-reviews-for-woocommerce' ),
			'test'      => __( 'Prueba', 'veltrio-verified-reviews-for-woocommerce' ),
		);
		$colors = array(
			'scheduled' => '#2271b1',
			'sent'      => '#1a7f37',
			'review'    => '#7c5cfc',
			'skipped'   => '#8a8a95',
			'error'     => '#b32d2e',
			'test'      => '#7c5cfc',
		);
		?>
		<p style="margin:8px 0 12px;">
			<?php
			echo wp_kses_post(
				sprintf(
					/* translators: 1: días de historial, 2: número de eventos. */
					__( 'Se conservan los eventos de los últimos %1$d días. Ahora mismo hay <strong>%2$d</strong>.', 'veltrio-verified-reviews-for-woocommerce' ),
					(int) VOPI_Logger::MAX_DIAS,
					(int) $total
				)
			);
			?>
			&nbsp;
			<?php
			$estados_filtro = array( '' => __( 'Todos', 'veltrio-verified-reviews-for-woocommerce' ) ) + $labels;
			foreach ( $estados_filtro as $clave => $texto ) {
				$activo = ( (string) $clave === (string) $filtro );
				$url    = $this->page_url( $clave ? array( 'vopi_estado' => $clave ) : array() );
				printf(
					'<a href="%s" style="margin-right:10px;%s">%s</a>',
					esc_url( $url ),
					$activo ? 'font-weight:bold;text-decoration:none;color:#171450;' : '',
					esc_html( $texto )
				);
			}
			?>
		</p>

		<?php $this->render_herramientas_cola(); ?>

		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Fecha', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Pedido', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Estado', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Mensaje', 'veltrio-verified-reviews-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<?php
				$status = $row->status;
				$label  = isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
				$color  = isset( $colors[ $status ] ) ? $colors[ $status ] : '#333';
				?>
				<tr>
					<td><?php echo esc_html( $row->created_at ); ?></td>
					<td>
						<?php
						$oid = (int) $row->order_id;
						if ( $oid > 0 ) {
							$edit = self::enlace_pedido( $oid );
							if ( $edit ) {
								echo '<a href="' . esc_url( $edit ) . '">#' . esc_html( $oid ) . '</a>';
							} else {
								echo '#' . esc_html( $oid );
							}
						} else {
							echo '&mdash;';
						}
						?>
					</td>
					<td><span style="color:<?php echo esc_attr( $color ); ?>;font-weight:600;"><?php echo esc_html( $label ); ?></span></td>
					<td><?php echo esc_html( $row->message ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		if ( $paginas > 1 ) {
			echo '<p style="margin-top:10px;">';
			$base = $filtro ? array( 'vopi_estado' => $filtro ) : array();
			if ( $pagina > 1 ) {
				echo '<a class="button" href="' . esc_url( $this->page_url( $base + array( 'vopi_pag' => $pagina - 1 ) ) ) . '">&laquo; ' . esc_html__( 'Más recientes', 'veltrio-verified-reviews-for-woocommerce' ) . '</a> ';
			}
			printf(
				' %s ',
				esc_html(
					sprintf(
						/* translators: 1: página actual, 2: total de páginas. */
						__( 'Página %1$d de %2$d', 'veltrio-verified-reviews-for-woocommerce' ),
						(int) $pagina,
						(int) $paginas
					)
				)
			);
			if ( $pagina < $paginas ) {
				echo ' <a class="button" href="' . esc_url( $this->page_url( $base + array( 'vopi_pag' => $pagina + 1 ) ) ) . '">' . esc_html__( 'Más antiguos', 'veltrio-verified-reviews-for-woocommerce' ) . ' &raquo;</a>';
			}
			echo '</p>';
		}
	}

	/**
	 * El enlace de edicion del pedido de una fila del registro, o cadena vacia si no lo hay.
	 *
	 * 18-ago-2026. Aqui habia `$o ? $o->get_edit_order_url() : ''` y tumbaba la pagina entera
	 * del plugin con un E_ERROR. `wc_get_order()` tambien devuelve REEMBOLSOS —son objetos de
	 * pedido— y la clase de reembolso NO tiene `get_edit_order_url()`. La guarda preguntaba si
	 * el pedido existe, que no es lo mismo que preguntar si sabe hacer lo que le vas a pedir.
	 *
	 * Un reembolso no tiene pantalla propia de edicion, asi que se lleva al pedido del que
	 * salio, que es lo que quiere ver quien mira el registro. Si ese pedido ya no esta, no se
	 * enseña un enlace roto: se queda solo el numero.
	 *
	 * @param int $oid Identificador guardado en el registro.
	 * @return string URL de edicion, o '' si no procede.
	 */
	public static function enlace_pedido( $oid ) {
		$oid = (int) $oid;
		if ( $oid <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return '';
		}

		$o = wc_get_order( $oid );
		if ( ! $o ) {
			return '';
		}

		if ( ! method_exists( $o, 'get_edit_order_url' ) ) {
			$padre = method_exists( $o, 'get_parent_id' ) ? (int) $o->get_parent_id() : 0;
			if ( $padre <= 0 ) {
				return '';
			}
			$o = wc_get_order( $padre );
			if ( ! $o || ! method_exists( $o, 'get_edit_order_url' ) ) {
				return '';
			}
		}

		return (string) $o->get_edit_order_url();
	}
}
