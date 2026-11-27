<?php
/**
 * Instalación: activación (tabla + cron + ajustes por defecto) y desactivación (limpiar cron).
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

class VOPI_Install {

	const DB_VERSION_OPTION = 'vopi_db_version';

	/**
	 * Respaldo de `limpiar_metas_duplicadas()`: {comment_id: {clave: valor que se conserva}},
	 * escrito ANTES de borrar y quitado DESPUÉS de reponer (ALTO 1 de Codex, 23-sep-2026).
	 */
	const OPCION_RESPALDO_LIMPIEZA = 'vopi_limpieza_metas_respaldo';

	/**
	 * Al activar el plugin.
	 */
	public static function activate() {
		self::create_table();
		update_option( self::DB_VERSION_OPTION, VOPI_VERSION );

		if ( ! wp_next_scheduled( VOPI_CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', VOPI_CRON_HOOK );
		}

		if ( false === get_option( VOPI_OPTION, false ) ) {
			add_option( VOPI_OPTION, self::default_settings() );
		}

		// La fecha de alta, para que la red de seguridad no repesque pedidos anteriores.
		// `add_option` y no `update_option`: si ya existe, es de una activacion previa y
		// no se pisa. Reactivar el plugin no puede borrar el historial de la tienda.
		add_option( VOPI_INSTALADO_OPTION, time(), '', false );
	}

	/**
	 * Poner el esquema al día.
	 *
	 * WordPress NO ejecuta el hook de activación cuando se ACTUALIZA un plugin,
	 * así que sin esto una versión nueva que cambiara la tabla dejaría el
	 * registro de eventos escribiendo en el vacío, y en silencio.
	 * Se llama en cada carga: si la versión coincide, no toca la base de datos.
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) === VOPI_VERSION ) {
			return;
		}

		self::create_table();
		self::limpiar_marcas_obsoletas();
		self::limpiar_metas_duplicadas();
		self::marcar_estreno_de_la_red();
		update_option( self::DB_VERSION_OPTION, VOPI_VERSION );
	}

	/**
	 * Deja anotado desde cuándo puede mirar la red de seguridad EN ESTA TIENDA.
	 *
	 * POR QUÉ AQUÍ Y NO EN LA ACTIVACIÓN
	 *
	 * WordPress no ejecuta el hook de activación al ACTUALIZAR un plugin, y actualizar es
	 * justo el caso peligroso: una tienda que ya tenía Veltrio Verified Reviews desde hace meses
	 * estrena la red de seguridad el día que se actualiza, con catorce días de pedidos por
	 * delante. Sin esta marca, en la siguiente vuelta del cron le salen todos esos correos
	 * de golpe, sin que nadie haya pulsado nada.
	 *
	 * Estuvo a punto de pasar en veltrio.es al subir de la 0.6.0. Lo cortó David: «que no
	 * envíe automático si instala; que sea manual».
	 *
	 * `add_option` y no `update_option`: se pone UNA vez y no se vuelve a mover. Si se
	 * reescribiera en cada actualización, la red se quedaría ciega para siempre — cada
	 * versión nueva borraría su propia ventana de trabajo.
	 */
	public static function marcar_estreno_de_la_red() {
		if ( ! class_exists( 'VOPI_Sender' ) ) {
			// Se llama desde `maybe_upgrade`, que corre en cada carga; si por orden de
			// ficheros la clase no estuviera, se pone igual con el nombre literal para no
			// dejar la tienda sin la marca, que es la que la protege.
			add_option( 'vopi_red_desde', time(), '', false );
			return;
		}
		add_option( VOPI_Sender::OPCION_RED_DESDE, time(), '', false );
	}

	/**
	 * Borrar las marcas que las versiones anteriores dejaban puestas para siempre.
	 *
	 * Hasta la 0.6.0, al cerrar un pedido la marca `_veltrio_reviews_scheduled`
	 * pasaba a 'done' y ahí se quedaba. Ahora se borra, pero las que ya están
	 * guardadas en la tienda hay que quitarlas: si no, el escáner las seguiría
	 * cribando cada hora y el coste crecería con el histórico.
	 */
	public static function limpiar_marcas_obsoletas() {
		global $wpdb;

		// Almacenamiento clásico.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s",
				'_veltrio_reviews_scheduled',
				'done'
			)
		);

		// HPOS.
		$tabla = $wpdb->prefix . 'wc_orders_meta';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existe = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tabla ) );
		if ( $existe === $tabla ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Limpieza excepcional sin API equivalente; el identificador procede de $wpdb->prefix, la tabla existe y no se cachea este metadato.
				$wpdb->prepare(
					"DELETE FROM {$tabla} WHERE meta_key = %s AND meta_value = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WordPress 6.0 no admite %i; $tabla se construye solo con $wpdb->prefix.
					'_veltrio_reviews_scheduled',
					'done'
				)
			);
		}
	}

	/**
	 * Quitar las metas de reseña repetidas que dejaron las versiones anteriores.
	 *
	 * DE DONDE SALE ESTO (16-ago-2026, veltrio.es). La pantalla de cumplimiento decía
	 * «Opiniones de compra verificada 3 / 2»: más verificadas que opiniones. La causa era
	 * que al guardar una reseña se añadían `rating` y `verified` que WooCommerce YA había
	 * puesto, sin marcarlas como únicas, así que quedaban dos filas de la misma clave.
	 *
	 * 🔴 Lo del contador era lo de menos: **la media de estrellas del producto la calcula
	 * WooCommerce sumando las filas `rating`**, así que una duplicada pesaba el doble. Un
	 * cliente con 1 estrella podía hundir la media más de lo que le corresponde — o al
	 * revés. Por eso esto no se arregla solo «de aquí en adelante»: hay que limpiar lo que
	 * ya está escrito.
	 *
	 * Se queda la fila más antigua de cada (comentario, clave) y se borran las demás. No se
	 * borra ninguna reseña ni ningún dato que no esté repetido.
	 *
	 * Después se recalculan las medias, o WooCommerce seguiría sirviendo la cacheada.
	 */
	public static function limpiar_metas_duplicadas() {
		// SE HACE CON LA API DE WORDPRESS Y NO CON SQL A PELO, por el mismo motivo que el
		// recuento de `VOPI_Cumplimiento`: con una consulta directa esto queda fuera del
		// alcance del banco de pruebas, y una limpieza que borra datos sin poder probarse
		// es exactamente lo que no se sube a la tienda de un cliente.
		//
		// Corre UNA vez por actualización, no en cada carga.
		$claves = array( 'rating', 'verified', VOPI_Prueba::META_PEDIDO, VOPI_Prueba::META_COMPRA, VOPI_Prueba::META_OPINION );

		// ALTO 1 de Codex (23-sep-2026): primero se repone lo que una ejecución anterior dejara
		// a medias. Borrar y volver a añadir no es atómico; si el proceso murió entre las dos
		// cosas, el respaldo sabe qué valor había que conservar. Solo se repone donde FALTA:
		// si la clave ya tiene valor, se deja el que hay.
		$respaldo = get_option( self::OPCION_RESPALDO_LIMPIEZA, array() );
		$quedan   = array();
		foreach ( is_array( $respaldo ) ? $respaldo : array() as $cid_r => $metas ) {
			foreach ( (array) $metas as $clave_r => $valor_r ) {
				if ( array() === (array) get_comment_meta( (int) $cid_r, $clave_r )
					&& false === add_comment_meta( (int) $cid_r, $clave_r, $valor_r, true ) ) {
					// No se pudo reponer: se CONSERVA en el respaldo para el siguiente intento
					// (segunda revisión de Codex, 23-sep: antes se borraba todo el respaldo igual).
					$quedan[ $cid_r ][ $clave_r ] = $valor_r;
				}
			}
		}
		if ( array() === $quedan ) {
			delete_option( self::OPCION_RESPALDO_LIMPIEZA );
		} else {
			update_option( self::OPCION_RESPALDO_LIMPIEZA, $quedan, false );
		}

		$comentarios = get_comments(
			array(
				'type'   => 'review',
				// `all` omite spam y papelera en WP_Comment_Query. Una migración de datos
				// debe reparar también esos estados recuperables, por eso aquí es `any`.
				'status' => 'any',
				'number' => 5000,
			)
		);

		$afectados = array();
		$productos = array();

		foreach ( (array) $comentarios as $c ) {
			$cid = (int) ( isset( $c->comment_ID ) ? $c->comment_ID : 0 );
			if ( ! $cid ) {
				continue;
			}

			foreach ( $claves as $clave ) {
				$valores = (array) get_comment_meta( $cid, $clave );
				if ( count( $valores ) < 2 ) {
					continue;
				}

				// Se queda la PRIMERA, que es la que ya ganaba: `get_comment_meta(single)`
				// devuelve esa. Así la limpieza no cambia ningún valor visible, solo quita
				// las copias que inflaban los recuentos y la media.
				$primera = $valores[0];

				// El valor que se conserva queda anotado ANTES de borrar (ALTO 1 de Codex).
				$respaldo                   = get_option( self::OPCION_RESPALDO_LIMPIEZA, array() );
				$respaldo                   = is_array( $respaldo ) ? $respaldo : array();
				$respaldo[ $cid ][ $clave ] = $primera;
				update_option( self::OPCION_RESPALDO_LIMPIEZA, $respaldo, false );

				// Y se comprueba que el respaldo SE HA GUARDADO antes de borrar nada (segunda
				// revisión de Codex): si la escritura falló, esta clave se deja con sus copias.
				$guardado = get_option( self::OPCION_RESPALDO_LIMPIEZA, array() );
				if ( ! is_array( $guardado ) || ! isset( $guardado[ $cid ] ) || ! array_key_exists( $clave, (array) $guardado[ $cid ] ) ) {
					continue;
				}

				delete_comment_meta( $cid, $clave );
				if ( false === add_comment_meta( $cid, $clave, $primera, true ) ) {
					// Sin la fila no se quita el respaldo: la próxima ejecución la repone.
					continue;
				}

				unset( $respaldo[ $cid ][ $clave ] );
				if ( empty( $respaldo[ $cid ] ) ) {
					unset( $respaldo[ $cid ] );
				}
				update_option( self::OPCION_RESPALDO_LIMPIEZA, $respaldo, false );

				$afectados[] = $cid;
				if ( ! empty( $c->comment_post_ID ) ) {
					$productos[ (int) $c->comment_post_ID ] = true;
				}
			}
		}

		if ( empty( $afectados ) ) {
			return 0;
		}

		foreach ( array_keys( $productos ) as $pid ) {
			if ( class_exists( 'WC_Comments' ) && is_callable( array( 'WC_Comments', 'clear_transients' ) ) ) {
				WC_Comments::clear_transients( $pid );
			}
		}

		VOPI_Logger::log(
			0,
			'skipped',
			sprintf(
				/* translators: %d: opiniones corregidas. */
				__( 'Limpieza de la actualización: %d opinión(es) tenían datos repetidos (nota o compra verificada contados dos veces). Corregido y notas recalculadas.', 'veltrio-verified-reviews-for-woocommerce' ),
				count( array_unique( $afectados ) )
			)
		);

		return count( array_unique( $afectados ) );
	}

	/**
	 * Al desactivar el plugin: quitar el cron (no borra datos).
	 */
	public static function deactivate() {
		// El gancho `vopi_cron_scan` es el mismo en las dos ediciones. Si la otra sigue activa
		// (p. ej. se desactiva la de pago y la gratuita toma el relevo), borrarlo la dejaría sin
		// enviar ni una solicitud: su activación no se ejecutó mientras estuvo inerte.
		if ( self::otra_edicion_activa() ) {
			return;
		}
		wp_clear_scheduled_hook( VOPI_CRON_HOOK );
	}

	/**
	 * ¿Hay activa otra edición de Veltrio Verified Reviews distinta de esta?
	 *
	 * @return bool
	 */
	protected static function otra_edicion_activa() {
		$activos = (array) get_option( 'active_plugins', array() );
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$activos = array_merge( $activos, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$propio = defined( 'VOPI_BASENAME' ) ? VOPI_BASENAME : '';
		foreach ( $activos as $activo ) {
			$activo = (string) $activo;
			if ( $activo === $propio ) {
				continue;
			}
			if ( in_array( basename( $activo ), array( 'veltrio-opiniones.php', 'veltrio-opina.php' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Crear la tabla de log.
	 */
	public static function create_table() {
		global $wpdb;
		$table           = $wpdb->prefix . 'vopi_log';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT '',
			message VARCHAR(500) NOT NULL DEFAULT '',
			email VARCHAR(100) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY order_id (order_id),
			KEY created_at (created_at),
			KEY status (status),
			KEY email (email)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Ajustes por defecto (todo en español formal).
	 *
	 * @return array
	 */
	public static function default_settings() {
		$body = __( 'Hola {customer_name},', 'veltrio-verified-reviews-for-woocommerce' ) . "\n\n"
			. __( 'Gracias por su compra en {shop_name}.', 'veltrio-verified-reviews-for-woocommerce' ) . "\n\n"
			// 13-ago-2026. MAS CORTO Y SIN MANDAR AL BOTON. El texto anterior tenia cinco
			// parrafos —nadie lee cinco parrafos en un correo que no ha pedido— y acababa
			// con «puede hacerlo con el boton de abajo», que desde que las estrellas van
			// primero manda al sitio equivocado.
			. __( 'Su opinión ayuda a quien está decidiendo si comprar, y a nosotros a mejorar. Sea buena o mala, la queremos honesta.', 'veltrio-verified-reviews-for-woocommerce' ) . "\n\n"
			. __( 'Un saludo,', 'veltrio-verified-reviews-for-woocommerce' ) . "\n"
			. '{shop_name}';

		return array(
			'enabled'             => 'no',
			'delay_days'          => 7,
			// PRO. Apagado de serie: un descuento no se regala sin que el comerciante
			// lo decida, y en la version base ni siquiera se llega a mirar.
			'cupon_activo'        => 'no',
			'cupon_tipo'          => 'percent',
			'cupon_importe'       => 5,
			'cupon_dias'          => 30,
			// PRO. Aviso al comerciante cuando entra una opinion baja. Apagado de serie
			// como todo lo del Pro, pero es lo primero que hay que recomendar encender.
			'alerta_activa'       => 'no',
			'alerta_umbral'       => 2,
			'alerta_email'        => '',
			// PRO. El segundo aviso, tambien apagado de serie.
			'recordatorio_activo' => 'no',
			'recordatorio_dias'   => 5,
			// Fotos en las opiniones. APAGADO de serie: aceptar ficheros de gente sin
			// registrar es una decision del comerciante, no algo que se le active solo al
			// actualizar el plugin.
			'fotos_activo'        => 'no',
			'review_mode'         => 'product',
			'review_url'          => '',
			'subject'             => __( 'Gracias por su compra en {shop_name}', 'veltrio-verified-reviews-for-woocommerce' ),
			'body'                => $body,
			'button_text'         => __( 'Dejar una opinión', 'veltrio-verified-reviews-for-woocommerce' ),
			'button_color'        => '#7c5cfc',
			'test_email'          => '',
			'delete_on_uninstall' => 'no',
		);
	}
}
