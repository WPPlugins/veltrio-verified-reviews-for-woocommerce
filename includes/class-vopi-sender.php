<?php
/**
 * Envío: escáner horario self-healing que busca pedidos pendientes y envía.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

class VOPI_Sender {

	const MAX_ATTEMPTS       = 3;
	const MAX_CONFIG_RETRIES = 10;
	const BATCH              = 30;
	const LOCK_KEY           = 'vopi_scan_lock';

	/** Segundos que como mucho puede durar una pasada del cron. */
	const PRESUPUESTO_SEGUNDOS = 20;

	/**
	 * Cuántos días atrás mira la RED DE SEGURIDAD (ver `rescatar_sin_programar()`).
	 *
	 * Es un tope deliberadamente corto. La red existe para que no se pierda un pedido
	 * reciente, NO para repescar el histórico: escribirle hoy a alguien que compró hace
	 * cuatro meses es peor que no escribirle. Con 14 días entran de sobra los pedidos que
	 * se hayan caído y no entra nada que al cliente le suene a extemporáneo.
	 */
	const RESCATE_DIAS = 14;

	/**
	 * Cuándo se estrenó la red de seguridad EN ESTA TIENDA.
	 *
	 * No es la fecha de instalación del plugin: una tienda que lo tenía desde hace meses
	 * estrena la red el día que actualiza. Sin esta marca, esa actualización le saca de
	 * golpe los correos de dos semanas de pedidos, sola y sin avisar.
	 */
	const OPCION_RED_DESDE = 'vopi_red_desde';

	/**
	 * Cuánto tiempo se permite gastar en una pasada.
	 *
	 * Con un SMTP externo cada envío puede costar entre 0,3 y 2 segundos. Treinta
	 * seguidos se comen el max_execution_time de cualquier hosting compartido y
	 * el lote se queda a medias. Mejor parar a tiempo: lo que falte sale en la
	 * pasada siguiente, que es dentro de una hora.
	 *
	 * @return float
	 */
	public static function presupuesto_segundos() {
		$limite_php = (int) ini_get( 'max_execution_time' );
		$presupuesto = self::PRESUPUESTO_SEGUNDOS;

		// Si PHP tiene un límite bajo, nos quedamos por debajo con margen.
		if ( $limite_php > 0 && $limite_php < ( $presupuesto * 2 ) ) {
			$presupuesto = max( 5, (int) floor( $limite_php / 2 ) );
		}

		return (float) apply_filters( 'vopi_presupuesto_segundos', $presupuesto );
	}

	public function __construct() {
		add_action( VOPI_CRON_HOOK, array( $this, 'run_scan' ) );
	}

	/**
	 * RED DE SEGURIDAD: pedidos completados que el hook nunca llegó a marcar.
	 *
	 * POR QUÉ EXISTE (13-ago-2026, caso real medido en veltrio.es)
	 *
	 * Hasta ahora todo dependía de `woocommerce_order_status_completed`. Si ese hook no
	 * corría para un pedido, ese pedido quedaba INVISIBLE PARA SIEMPRE: el escáner busca
	 * por la meta `_veltrio_reviews_scheduled`, que la pone el hook, así que sin hook no
	 * hay meta, y sin meta no hay nada que buscar. Ni un aviso, ni una línea en el
	 * registro: silencio.
	 *
	 * Y pasó de verdad. Pedido 1247, 6-ago-2026: un producto DESCARGABLE que WooCommerce
	 * dio por completado sin registrar la transición de estado. Los otros cuatro pedidos
	 * de esos días —todos con su nota de cambio de estado— se programaron bien. Del 1247
	 * no hay ni una línea. El comerciante no tenía forma de enterarse.
	 *
	 * Que le pase justo con los productos descargables no es un detalle: es medio catálogo
	 * de las tiendas que instalan esto.
	 *
	 * LOS DOS TOPES, que son lo que hace que esta red no sea peor que el defecto:
	 *
	 *  1. `RESCATE_DIAS`: no se mira más atrás de dos semanas. Una red sin tope se
	 *     despierta un día y le escribe al histórico entero de la tienda.
	 *  2. La fecha de instalación: nunca se rescata un pedido anterior a que este plugin
	 *     existiera en la tienda. Esos pedidos no son «pendientes», son de antes.
	 *  3. La fecha en que ESTA RED se estrenó en la tienda, que no es lo mismo que la
	 *     instalación del plugin (ver abajo).
	 *
	 * 🔑 EL TERCER TOPE, Y POR QUÉ HACE FALTA (13-ago-2026)
	 *
	 * Con solo los dos primeros topes, una tienda que ya tenía el plugin desde hace meses y
	 * lo ACTUALIZA a esta versión estrena la red con catorce días de historial por delante.
	 * En la siguiente vuelta del cron —sin que nadie pulse nada— le salen de golpe los
	 * correos de todos los pedidos de esas dos semanas que se hubieran quedado sin marca.
	 *
	 * Estuvo a punto de pasar en veltrio.es: al actualizar de la 0.6.0 había un pedido en
	 * esa situación y le habría escrito solo. Lo cortó David: «no quiero que dispare correos
	 * a nadie» y «que no envíe automático si instala; que sea manual».
	 *
	 * Así que la red arranca mirando SOLO hacia adelante: nunca coge un pedido completado
	 * antes de que la red existiera en esa tienda. Lo de atrás se recupera a mano, desde el
	 * botón de los ajustes, cuando el comerciante lo decida y viendo a quién le va a escribir.
	 *
	 * Y se deja dicho en el registro que el pedido entró POR AQUÍ y no por el hook: si eso
	 * pasa a menudo en una tienda, es que el hook no le funciona, y eso hay que poder
	 * verlo en vez de taparlo.
	 *
	 * @param array $settings Ajustes ya leídos.
	 * @param bool  $manual   true cuando lo ha pedido una persona desde los ajustes. Solo
	 *                        entonces se mira hacia atrás.
	 */
	protected function rescatar_sin_programar( $settings, $manual = false ) {
		$delay_days = max( 0, absint( $settings['delay_days'] ) );

		// Desde cuándo se mira: lo más reciente de los tres topes.
		$desde = time() - ( self::RESCATE_DIAS * DAY_IN_SECONDS );
		$alta  = (int) get_option( VOPI_INSTALADO_OPTION, 0 );
		if ( $alta > 0 && $alta > $desde ) {
			$desde = $alta;
		}

		if ( ! $manual ) {
			// El automático NO mira más atrás de cuando esta red se estrenó aquí.
			$estreno = (int) get_option( self::OPCION_RED_DESDE, 0 );
			if ( $estreno > 0 && $estreno > $desde ) {
				$desde = $estreno;
			}
		}

		// Hasta cuándo: los que ya han cumplido su plazo de cortesía. Un pedido de hoy
		// con tres días de espera todavía no le toca, y lo cogerá el hook igualmente.
		$hasta = time() - ( $delay_days * DAY_IN_SECONDS );
		if ( $hasta <= $desde ) {
			return;
		}

		$ids = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'limit'        => self::BATCH,
				'status'       => array( 'completed' ),
				'date_created' => '>' . $desde,
				'return'       => 'ids',
				'orderby'      => 'date',
				'order'        => 'ASC',
				'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					'relation' => 'AND',
					array(
						'key'     => '_veltrio_reviews_scheduled',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => '_veltrio_reviews_sent',
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		if ( empty( $ids ) ) {
			return;
		}

		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! self::es_pedido( $order ) ) {
				continue;
			}

			// Se comprueba OTRA VEZ en PHP. La consulta ya filtra, pero si algún día el
			// filtro de fecha se cae —o el almacenamiento no lo respeta— esto evita que la
			// red se lleve por delante el histórico.
			$creado = $order->get_date_created();
			$ts     = $creado ? $creado->getTimestamp() : 0;
			if ( $ts < $desde || $ts > $hasta ) {
				continue;
			}
			if ( '' !== (string) $order->get_meta( '_veltrio_reviews_scheduled' )
				|| '' !== (string) $order->get_meta( '_veltrio_reviews_sent' ) ) {
				continue;
			}

			// Lo mismo que en el hook: lo que no se va a enviar, no se programa.
			if ( class_exists( 'VOPI_Exclusion' ) && ! VOPI_Exclusion::pedido_tiene_valorables( $order ) ) {
				continue;
			}

			$order->update_meta_data( '_veltrio_reviews_scheduled', 'yes' );
			$order->update_meta_data( '_veltrio_reviews_scheduled_at', $ts + ( $delay_days * DAY_IN_SECONDS ) );
			$order->save();

			VOPI_Logger::log(
				$id,
				'scheduled',
				__( 'Rescatado por la red de seguridad: el pedido estaba completado y SIN PROGRAMAR (el aviso de WooCommerce no llegó).', 'veltrio-verified-reviews-for-woocommerce' )
			);
		}
	}

	/**
	 * Los pedidos que el rescate automático NO va a coger, para poder verlos antes.
	 *
	 * Son los que se quedaron sin solicitud ANTES de que la red existiera en esta tienda:
	 * típicamente, los de los días anteriores a actualizar el plugin. El automático los
	 * deja en paz a propósito. Esto los enumera para que el comerciante vea a quién le
	 * escribiría —cuántos son y de qué fechas— ANTES de decidir.
	 *
	 * Enseñar la lista antes de enviar no es un adorno: es la diferencia entre pulsar un
	 * botón sabiendo lo que hace y pulsarlo a ciegas.
	 *
	 * @param array $settings Ajustes.
	 * @return array Lista de arrays con id, fecha y correo.
	 */
	public function pendientes_de_antes( $settings ) {
		$delay_days = max( 0, absint( $settings['delay_days'] ) );
		$desde      = time() - ( self::RESCATE_DIAS * DAY_IN_SECONDS );
		$alta       = (int) get_option( VOPI_INSTALADO_OPTION, 0 );
		if ( $alta > 0 && $alta > $desde ) {
			$desde = $alta;
		}
		$hasta = time() - ( $delay_days * DAY_IN_SECONDS );
		if ( $hasta <= $desde ) {
			return array();
		}

		$ids = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'limit'        => self::BATCH,
				'status'       => array( 'completed' ),
				'date_created' => '>' . $desde,
				'return'       => 'ids',
				'orderby'      => 'date',
				'order'        => 'ASC',
				'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					'relation' => 'AND',
					array(
						'key'     => '_veltrio_reviews_scheduled',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => '_veltrio_reviews_sent',
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		$fuera = array();
		foreach ( (array) $ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! self::es_pedido( $order ) ) {
				continue;
			}
			$creado = $order->get_date_created();
			$ts     = $creado ? $creado->getTimestamp() : 0;
			if ( $ts < $desde || $ts > $hasta ) {
				continue;
			}
			// `wc_format_datetime()` y no `$creado->date_i18n()`: el método existe en el
			// `WC_DateTime` de WooCommerce, pero `get_date_created()` no garantiza esa clase
			// —puede llegar un `DateTimeImmutable` pelado— y entonces la pantalla entera
			// revienta con un fatal por pintar una fecha.
			$fuera[] = array(
				'id'     => $id,
				'fecha'  => ( $creado && function_exists( 'wc_format_datetime' ) )
					? wc_format_datetime( $creado )
					: ( $ts ? date_i18n( get_option( 'date_format' ), $ts ) : '' ),
				'correo' => $order->get_billing_email(),
			);
		}
		return $fuera;
	}

	/**
	 * El rescate A MANO: lo que pide una persona desde los ajustes.
	 *
	 * Es el ÚNICO camino por el que se mira hacia atrás. El automático nunca lo hace.
	 *
	 * @param array $settings Ajustes.
	 * @return int Cuántos pedidos se han puesto en cola.
	 */
	public function rescatar_a_mano( $settings ) {
		$antes = count( $this->pendientes_de_antes( $settings ) );
		$this->rescatar_sin_programar( $settings, true );
		$despues = count( $this->pendientes_de_antes( $settings ) );

		$puestos = max( 0, $antes - $despues );
		if ( $puestos > 0 ) {
			VOPI_Logger::log(
				0,
				'scheduled',
				sprintf(
					/* translators: %d: número de pedidos. */
					__( 'Rescate manual pedido desde los ajustes: %d pedido(s) puestos en cola. No se envía nada hasta la siguiente vuelta del cron.', 'veltrio-verified-reviews-for-woocommerce' ),
					$puestos
				)
			);
		}
		return $puestos;
	}

	/**
	 * PRO — Segundos avisos a quien no contesto al primero.
	 *
	 * Va aparte del escaner principal a proposito: esos pedidos ya se cerraron cuando se
	 * les mando el primer correo, asi que no aparecen en su consulta. Aqui se buscan por
	 * la marca de enviado y se filtra en PHP lo demas.
	 *
	 * @param array $settings Ajustes.
	 */
	protected function recordatorios( $settings ) {
		if ( ! class_exists( 'VOPI_Recordatorio' ) || ! VOPI_Pro::es_pro() ) {
			return;
		}
		if ( empty( $settings['recordatorio_activo'] ) || 'yes' !== $settings['recordatorio_activo'] ) {
			return;
		}

		$ids = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'limit'      => self::BATCH,
				'return'     => 'ids',
				'orderby'    => 'date',
				'order'      => 'ASC',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					'relation' => 'AND',
					array(
						'key'   => '_veltrio_reviews_sent',
						'value' => 'yes',
					),
					array(
						'key'     => VOPI_Recordatorio::META,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		foreach ( (array) $ids as $id ) {
			$order = wc_get_order( $id );
			if ( self::es_pedido( $order ) ) {
				VOPI_Recordatorio::enviar( $order, $settings );
			}
		}
	}

	/**
	 * Recorrido del cron: coge pedidos due y los procesa.
	 */
	public function run_scan() {
		$settings = VOPI_Settings::get_settings();

		if ( 'yes' !== $settings['enabled'] ) {
			return;
		}

		// Candado para evitar solapes de cron. ATÓMICO desde el 23-sep-2026 (segunda revisión de
		// Codex, ALTO 4): antes era `get_transient()` y después `set_transient()`, y dos pasadas
		// simultáneas (WP-Cron por visita + el cron real) podían leer las dos «libre».
		if ( ! self::tomar_candado_scan() ) {
			return;
		}

		$now = time();

		// Antes de recoger el lote: rescatar lo que el hook no llegó a marcar.
		$this->rescatar_sin_programar( $settings );

		// Y los segundos avisos del Pro, que van por su cuenta: son pedidos YA cerrados
		// para el escaner normal (su marca de programado se borro al enviarles el primero).
		$this->recordatorios( $settings );

		// Una sola meta, y de las que se BORRAN al cerrar el pedido (ver close()).
		// Así el conjunto que cribamos son solo los pedidos realmente pendientes
		// y no crece con el histórico de la tienda. Antes se cruzaban dos metas
		// que nunca se borraban, y encima ordenando de más antiguo a más nuevo:
		// se empezaba justo por los ya procesados.
		//
		// El «¿ya toca?» se resuelve en PHP sobre este puñado de pedidos, no con
		// un CAST del meta_value en SQL, que no puede usar índice.
		//
		// NO se filtra por estado: un pedido que se cancela o se reembolsa
		// después de programarse tiene que entrar aquí para poder cerrarse. Si
		// se filtrara por «completado», se quedaría pendiente para siempre.
		$order_ids = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'limit'      => self::BATCH,
				'orderby'    => 'date',
				'order'      => 'ASC',
				'return'     => 'ids',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'key'   => '_veltrio_reviews_scheduled',
						'value' => 'yes',
					),
				),
			)
		);

		$empezamos   = microtime( true );
		$presupuesto = self::presupuesto_segundos();
		$procesados  = 0;

		if ( ! empty( $order_ids ) ) {
			foreach ( $order_ids as $order_id ) {
				// Si se acaba el tiempo, se deja para la pasada siguiente. Los
				// pedidos que no se han tocado siguen con su marca intacta.
				if ( $procesados > 0 && ( microtime( true ) - $empezamos ) >= $presupuesto ) {
					VOPI_Logger::log(
						0,
						'skipped',
						sprintf( /* translators: %d: pedidos procesados. */ __( 'Pausa por tiempo: %d pedidos enviados en esta pasada. El resto sale en la siguiente.', 'veltrio-verified-reviews-for-woocommerce' ), $procesados )
					);
					break;
				}

				$order = wc_get_order( $order_id );
				if ( ! self::es_pedido( $order ) ) {
					continue;
				}
				$procesados++;

				$this->atender( $order, $settings, $now );
			}
		}

		// Limpieza del registro: una vez por pasada del cron, no en cada escritura.
		VOPI_Logger::prune();

		self::soltar_candado_scan();
	}

	/**
	 * Toma el candado de la pasada del cron, con SQL ATÓMICO (tercera revisión, 23-sep-2026, H1).
	 *
	 * `add_option()` NO es atómico en WordPress (lee y luego hace INSERT … ON DUPLICATE KEY
	 * UPDATE): dos pasadas podían recibir las dos `true`. Aquí:
	 *  - tomar: `INSERT IGNORE` sobre el índice único de `option_name` -- solo una fila, solo un
	 *    ganador (1 fila afectada);
	 *  - recuperar uno abandonado (más de 5 minutos, pasada que murió): `UPDATE` condicionado al
	 *    valor caducado que se leyó -- si otra pasada lo recuperó antes, el valor ya no es ese y
	 *    no se toca nada (0 filas).
	 * Se escribe en `wp_options` a mano, así que se limpia la caché de opciones de esa clave.
	 *
	 * @return bool
	 */
	public static function tomar_candado_scan() {
		global $wpdb;
		$ahora = (string) time();

		$insertado = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE es el candado atómico; la caché de opciones se invalida justo después.
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::LOCK_KEY,
				$ahora
			)
		);
		self::olvidar_cache_candado();
		if ( 1 === (int) $insertado ) {
			return true;
		}

		$puesto = (string) get_option( self::LOCK_KEY, '' );
		if ( '' !== $puesto && ( time() - (int) $puesto ) <= 5 * MINUTE_IN_SECONDS ) {
			return false;
		}

		$recuperado = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- UPDATE condicional recupera atómicamente un candado caducado; la caché se invalida después.
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$ahora,
				self::LOCK_KEY,
				$puesto
			)
		);
		self::olvidar_cache_candado();
		return 1 === (int) $recuperado;
	}

	/** Suelta el candado de la pasada del cron. */
	public static function soltar_candado_scan() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_KEY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Libera el candado atómico y la línea siguiente invalida la caché de opciones.
		self::olvidar_cache_candado();
	}

	/** El candado se escribe en `wp_options` por SQL: que la caché de opciones no se quede con el valor viejo. */
	private static function olvidar_cache_candado() {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::LOCK_KEY, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
		}
	}

	/**
	 * Un pedido del lote del cron: cerrarlo, dejarlo para luego o procesarlo.
	 *
	 * 23-sep-2026 (revisión Codex, ALTO 9): la lista de IDs se recoge al principio de la
	 * pasada y los pedidos se cargan uno a uno después. Si entre medias el comerciante pulsa
	 * «Vaciar cola», el pedido queda con `sent=skipped` y SIN marca de programado -- y aquí
	 * se procesaba igual (`skipped` no era «terminado» y, sin fecha, «ya tocaba»): salía el
	 * correo que acababan de cancelar. Ahora se comprueba, con el pedido ya cargado, que
	 * sigue en la cola; si no, no se toca.
	 *
	 * @param WC_Order $order    Pedido.
	 * @param array    $settings Ajustes.
	 * @param int      $now      Marca de tiempo de la pasada.
	 */
	protected function atender( $order, $settings, $now ) {
		if ( 'yes' !== $order->get_meta( '_veltrio_reviews_scheduled' ) ) {
			return; // Ya no está en la cola (vaciada a mano, u otra pasada lo cerró).
		}

		// Ya enviado o ya procesado: cerrar y continuar.
		if ( 'yes' === $order->get_meta( '_veltrio_reviews_sent' ) ) {
			$this->close( $order );
			return;
		}

		$scheduled_at = (int) $order->get_meta( '_veltrio_reviews_scheduled_at' );
		if ( $scheduled_at > $now ) {
			return; // Todavía no toca.
		}

		$this->process( $order, $settings );
	}

	/**
	 * Procesar un pedido concreto (con todas las guardas).
	 *
	 * @param WC_Order $order    Pedido.
	 * @param array    $settings Ajustes.
	 */
	protected function process( $order, $settings ) {
		$order_id = $order->get_id();

		// Guarda de estado: no enviar a reembolsados / cancelados / fallidos.
		if ( ! $order->has_status( 'completed' ) ) {
			$this->finish_skip( $order, sprintf( /* translators: %s: estado del pedido. */ __( 'Estado del pedido no es «completado» (%s).', 'veltrio-verified-reviews-for-woocommerce' ), $order->get_status() ) );
			return;
		}

		// Guarda de reembolso. OJO: un reembolso PARCIAL no cambia el estado del
		// pedido en WooCommerce (sigue «completado»), así que la comprobación de
		// arriba no lo detecta. Y pedirle una opinión a quien le acabas de
		// devolver dinero por un artículo defectuoso es lo peor que puedes hacer.
		if ( self::tiene_reembolso( $order ) ) {
			$this->finish_skip( $order, __( 'El pedido tiene un reembolso (total o parcial): no se pide opinión.', 'veltrio-verified-reviews-for-woocommerce' ) );
			return;
		}

		// Guarda de exclusión: productos marcados «no pedir opinión» (planes de mantenimiento,
		// suscripciones…). Si el pedido es SOLO de esos —o no tiene productos valorables—, no
		// se envía nada. Ver VOPI_Exclusion.
		if ( class_exists( 'VOPI_Exclusion' ) && ! VOPI_Exclusion::pedido_tiene_valorables( $order ) ) {
			$this->finish_skip( $order, __( 'Todos los productos de este pedido están excluidos de pedir opinión (por ejemplo, un plan de mantenimiento).', 'veltrio-verified-reviews-for-woocommerce' ) );
			return;
		}

		// Guarda de email.
		$email = $order->get_billing_email();
		if ( ! $email || ! is_email( $email ) ) {
			$this->finish_skip( $order, __( 'El pedido no tiene un email de cliente válido.', 'veltrio-verified-reviews-for-woocommerce' ) );
			return;
		}

		// Guarda de destino de la opinión.
		$review_link = VOPI_Mailer::get_review_link( $order, $settings );
		if ( empty( $review_link ) ) {
			$mode = isset( $settings['review_mode'] ) ? $settings['review_mode'] : 'product';

			if ( 'custom' === $mode ) {
				// Falta el enlace fijo en los ajustes. Esto TIENE arreglo: el
				// comerciante puede pegarlo dentro de un rato. No quemamos el
				// pedido; lo dejamos en espera y se reintenta en cada pasada.
				$this->esperar_configuracion( $order, __( 'No hay enlace fijo configurado en los ajustes.', 'veltrio-verified-reviews-for-woocommerce' ) );
				return;
			}

			$this->finish_skip( $order, __( 'El pedido no tiene productos con ficha para valorar.', 'veltrio-verified-reviews-for-woocommerce' ) );
			return;
		}

		// Marcar ANTES de enviar. Si el proceso muere entre wp_mail y el guardado
		// (timeout de PHP a mitad del lote, OOM, reinicio de FPM), el pedido ya
		// está cerrado y el cliente no recibe el correo dos veces. Preferimos
		// quedarnos cortos (no enviar) antes que pasarnos (enviar dos veces).
		$order->update_meta_data( '_veltrio_reviews_sent', 'yes' );
		$order->update_meta_data( '_veltrio_reviews_sent_at', time() );
		$order->delete_meta_data( '_veltrio_reviews_error' );
		$this->close( $order );

		$sent = VOPI_Mailer::send( $order, $settings );

		if ( $sent ) {
			VOPI_Logger::log( $order_id, 'sent', __( 'Solicitud de opinión entregada al servidor de correo. wp_mail OK; no confirma la entrega al buzón del cliente.', 'veltrio-verified-reviews-for-woocommerce' ), $email );
			return;
		}

		// wp_mail ha dicho que NO ha podido: deshacemos la marca para reintentar.
		$order->update_meta_data( '_veltrio_reviews_sent', '' );
		$order->update_meta_data( '_veltrio_reviews_scheduled', 'yes' );

		// Fallo de wp_mail: reintentar hasta MAX_ATTEMPTS.
		$attempts = (int) $order->get_meta( '_veltrio_reviews_attempts' ) + 1;
		$order->update_meta_data( '_veltrio_reviews_attempts', $attempts );
		$order->update_meta_data( '_veltrio_reviews_error', sprintf( /* translators: %d: número de intento. */ __( 'wp_mail devolvió false (intento %d).', 'veltrio-verified-reviews-for-woocommerce' ), $attempts ) );

		if ( $attempts >= self::MAX_ATTEMPTS ) {
			$order->update_meta_data( '_veltrio_reviews_sent', 'error' );
			$this->close( $order );
			VOPI_Logger::log( $order_id, 'error', sprintf( /* translators: %d: número de intentos. */ __( 'wp_mail falló %d veces. Se abandona. Revisa la configuración de correo (SMTP).', 'veltrio-verified-reviews-for-woocommerce' ), $attempts ) );
		} else {
			$order->save();
			VOPI_Logger::log( $order_id, 'error', sprintf( /* translators: %d: número de intento. */ __( 'wp_mail falló (intento %d). Se reintentará en la próxima ejecución.', 'veltrio-verified-reviews-for-woocommerce' ), $attempts ) );
		}
	}

	/**
	 * ¿Se le ha devuelto dinero al cliente por este pedido?
	 *
	 * Sirve tanto para el reembolso total como para el parcial, que es el que
	 * pasa desapercibido porque no cambia el estado del pedido.
	 *
	 * @param WC_Order $order Pedido.
	 * @return bool
	 */
	public static function tiene_reembolso( $order ) {
		if ( ! is_callable( array( $order, 'get_total_refunded' ) ) ) {
			return false;
		}
		return (float) $order->get_total_refunded() > 0;
	}

	/**
	 * Dejar el pedido EN ESPERA porque falta configuración que el comerciante
	 * todavía puede corregir. Se reintenta en cada pasada del cron hasta
	 * MAX_CONFIG_RETRIES; solo entonces se da por perdido.
	 *
	 * @param WC_Order $order   Pedido.
	 * @param string   $message Motivo.
	 */
	protected function esperar_configuracion( $order, $message ) {
		$intentos = (int) $order->get_meta( '_veltrio_reviews_config_retries' ) + 1;
		$order->update_meta_data( '_veltrio_reviews_config_retries', $intentos );

		if ( $intentos >= self::MAX_CONFIG_RETRIES ) {
			$this->finish_skip( $order, $message . ' ' . sprintf( /* translators: %d: número de reintentos. */ __( 'Se han agotado los %d reintentos.', 'veltrio-verified-reviews-for-woocommerce' ), self::MAX_CONFIG_RETRIES ) );
			return;
		}

		$order->save();

		// Solo se registra el primer aviso: si no, el log se llenaría cada hora.
		if ( 1 === $intentos ) {
			VOPI_Logger::log( $order->get_id(), 'skipped', $message . ' ' . __( 'El pedido queda EN ESPERA: se enviará en cuanto lo configures.', 'veltrio-verified-reviews-for-woocommerce' ) );
		}
	}

	/**
	 * Vaciar la cola: cancelar TODAS las solicitudes que están esperando a salir.
	 *
	 * Para qué sirve: el comerciante ve en el registro tres pedidos «Programado» que no
	 * quiere que salgan (un pedido de prueba, uno reembolsado, un cliente que ya opinó) y
	 * hasta ahora la única forma de pararlos era apagar el plugin entero.
	 *
	 * 🔑 NO BASTA CON BORRAR LA MARCA DE PROGRAMADO. La red de seguridad busca justo eso
	 * —completado, sin programar y sin enviar— y los volvería a poner en cola en la
	 * siguiente vuelta del cron. Por eso quedan cerrados como `skipped`, que es la única
	 * marca que la red respeta. Ya pasó en veltrio.es: un pedido «rescatado» que el
	 * comerciante no quería volvió solo.
	 *
	 * No toca las opiniones ya recibidas, ni los pedidos ya enviados, ni el registro.
	 *
	 * @return int Cuántas solicitudes se han cancelado.
	 */
	public function vaciar_cola() {
		$ids = wc_get_orders(
			array(
				// Sin tope: si se deja el BATCH de 30, el comerciante pulsa «vaciar»,
				// se le dice «cola vacía» y al día siguiente le salen los que no
				// cupieron. Vaciar tiene que vaciar.
				'limit'      => -1,
				'return'     => 'ids',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'key'   => '_veltrio_reviews_scheduled',
						'value' => 'yes',
					),
				),
			)
		);

		$cancelados = 0;

		foreach ( (array) $ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! self::es_pedido( $order ) ) {
				continue;
			}

			$order->update_meta_data( '_veltrio_reviews_sent', 'skipped' );
			$order->update_meta_data( '_veltrio_reviews_error', __( 'Cancelado a mano: el comerciante vació la cola desde los ajustes.', 'veltrio-verified-reviews-for-woocommerce' ) );
			$this->close( $order );
			$cancelados++;
		}

		VOPI_Logger::log(
			0,
			'skipped',
			sprintf(
				/* translators: %d: solicitudes canceladas. */
				__( 'Cola vaciada a mano desde los ajustes: %d solicitud(es) canceladas. No saldrá ningún correo por esos pedidos.', 'veltrio-verified-reviews-for-woocommerce' ),
				$cancelados
			)
		);

		return $cancelados;
	}

	/**
	 * Cuántas solicitudes hay ahora mismo esperando a salir.
	 *
	 * @return int
	 */
	public static function cuantas_en_cola() {
		$ids = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'limit'      => -1,
				'return'     => 'ids',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'key'   => '_veltrio_reviews_scheduled',
						'value' => 'yes',
					),
				),
			)
		);

		return count( (array) $ids );
	}

	/**
	 * Marcar como omitido de forma terminal (no reintentar).
	 *
	 * @param WC_Order $order   Pedido.
	 * @param string   $message Motivo.
	 */
	protected function finish_skip( $order, $message ) {
		$order->update_meta_data( '_veltrio_reviews_sent', 'skipped' );
		$order->update_meta_data( '_veltrio_reviews_error', $message );
		$this->close( $order );
		VOPI_Logger::log( $order->get_id(), 'skipped', $message );
	}

	/**
	 * Cerrar el pedido para que no vuelva a entrar en el escáner.
	 *
	 * @param WC_Order $order Pedido.
	 */
	protected function close( $order ) {
		// Se BORRA la marca en vez de dejarla en 'done'. Si se queda, la consulta
		// del cron tiene que cribarla cada hora, para siempre, y el coste crece
		// con el histórico de la tienda sin que el resultado útil cambie.
		$order->delete_meta_data( '_veltrio_reviews_scheduled' );
		$order->delete_meta_data( '_veltrio_reviews_scheduled_at' );
		$order->update_meta_data( '_veltrio_reviews_closed_at', time() );
		$order->save();
	}

	/**
	 * ¿Esto es un pedido de verdad, o un reembolso disfrazado?
	 *
	 * 18-ago-2026, veltrio.es. En la cola habia una solicitud de opinion para el **reembolso**
	 * 1266 del pedido 1265. Con HPOS los reembolsos viven en la misma tabla que los pedidos y
	 * se guardan **con estado `completed`**: cumplen el estado que pedimos, no tienen nuestras
	 * marcas y su fecha entra en plazo. Todo lo que mirabamos, lo cumplian. Lo unico que los
	 * delata es su tipo, y no lo preguntabamos en ninguna de las seis consultas.
	 *
	 * Se acepta lo que NO sepa decir su tipo: en ese caso el comportamiento es el de siempre,
	 * y asi un almacenamiento raro no deja a una tienda sin solicitudes.
	 *
	 * @param mixed $o Lo que haya devuelto `wc_get_order()`.
	 * @return bool
	 */
	protected static function es_pedido( $o ) {
		if ( ! $o ) {
			return false;
		}
		if ( method_exists( $o, 'get_type' ) && 'shop_order' !== $o->get_type() ) {
			return false;
		}
		return true;
	}
}
