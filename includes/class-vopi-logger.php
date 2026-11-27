<?php
/**
 * Registro de eventos.
 *
 * Antes guardaba solo las últimas 100 filas y podaba en CADA escritura: en una
 * tienda con volumen, el historial de una mañana desaparecía antes de comer, y
 * era justo cuando hacía falta para averiguar por qué un cliente no recibió su
 * correo. Ahora se guarda por antigüedad (90 días) con un techo alto, y la poda
 * se hace una vez por hora desde el cron, no en cada escritura.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

class VOPI_Logger {

	/** Techo duro de filas, para que la tabla no crezca sin control. */
	const MAX_ROWS = 5000;

	/** Días de historial que se conservan. */
	const MAX_DIAS = 90;

	/**
	 * Nombre de la tabla de log.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'vopi_log';
	}

	/**
	 * ¿Se puede escribir en la tabla de registro?
	 *
	 * Sirve para que el panel distinga «no ha pasado nada todavía» de «el
	 * registro no está operativo», que son cosas muy distintas.
	 *
	 * @return bool
	 */
	public static function is_healthy() {
		global $wpdb;
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existe = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

		return $existe === $table;
	}

	/**
	 * Registrar un evento y podar a los últimos 100.
	 *
	 * @param int    $order_id ID del pedido (0 si no aplica).
	 * @param string $status   scheduled | sent | skipped | error | test | review.
	 * @param string $message  Mensaje breve.
	 * @param string $email    Correo del cliente, en su propia columna para que
	 *                         se pueda exportar y borrar a petición del titular.
	 *                         NUNCA dentro del mensaje: ahí no habría forma de
	 *                         encontrarlo ni de eliminarlo.
	 * @return bool true si se pudo escribir.
	 */
	public static function log( $order_id, $status, $message = '', $email = '' ) {
		global $wpdb;
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$escrito = $wpdb->insert(
			$table,
			array(
				'order_id'   => absint( $order_id ),
				'status'     => substr( sanitize_key( $status ), 0, 20 ),
				'message'    => substr( sanitize_text_field( $message ), 0, 500 ),
				'email'      => substr( sanitize_email( $email ), 0, 100 ),
				'created_at' => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);

		if ( false === $escrito ) {
			// No podemos registrar el evento; al menos que quede en el log de PHP
			// en vez de desaparecer sin dejar rastro.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'Veltrio Verified Reviews: no se pudo escribir en ' . $table . '. ' . $wpdb->last_error ); // phpcs:ignore
			}
			return false;
		}

		return true;
	}

	/**
	 * Limpiar el registro: primero por antigüedad, y si aun así hay demasiadas
	 * filas, recortar por el techo duro.
	 *
	 * Se llama UNA vez por ejecución del cron, no en cada escritura.
	 */
	public static function prune() {
		global $wpdb;
		$table = self::table_name();

		$corte = gmdate( 'Y-m-d H:i:s', time() - ( self::MAX_DIAS * DAY_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $corte ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		if ( $total <= self::MAX_ROWS ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE id NOT IN ( SELECT id FROM ( SELECT id FROM {$table} ORDER BY id DESC LIMIT %d ) AS keep_rows )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Identificador interno construido exclusivamente por table_name() con $wpdb->prefix.
				self::MAX_ROWS
			)
		);
	}

	/**
	 * Vaciar el registro entero, a petición del comerciante.
	 *
	 * NO borra ninguna opinión ni ninguna marca de pedido: solo el historial de eventos.
	 * Un pedido ya enviado sigue estando enviado aunque su línea desaparezca de aquí.
	 *
	 * 🔑 Después de vaciar se escribe UNA línea diciendo que se vació y cuántas se
	 * borraron. Un registro que aparece vacío sin explicación se lee como «aquí no ha
	 * pasado nada», y eso es justo lo contrario de lo que ocurrió.
	 *
	 * @return int Filas borradas, o 0 si la tabla no está.
	 */
	public static function clear() {
		global $wpdb;

		if ( ! self::is_healthy() ) {
			return 0;
		}

		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$borradas = (int) $wpdb->query( "DELETE FROM {$table}" );

		self::log(
			0,
			'skipped',
			sprintf(
				/* translators: %d: eventos borrados. */
				__( 'Registro vaciado a mano desde los ajustes: %d evento(s) borrados. No se ha tocado ninguna opinión ni ningún pedido.', 'veltrio-verified-reviews-for-woocommerce' ),
				$borradas
			)
		);

		return $borradas;
	}

	/**
	 * Cuántos eventos hay guardados.
	 *
	 * @param string $status Filtrar por estado (vacío = todos).
	 * @return int
	 */
	public static function count_all( $status = '' ) {
		global $wpdb;
		$table  = self::table_name();
		$status = sanitize_key( $status );

		if ( $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", $status ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	/**
	 * Obtener los eventos más recientes.
	 *
	 * @param int    $limit  Número máximo de filas.
	 * @param string $status Filtrar por estado (vacío = todos).
	 * @param int    $offset Desde qué fila (para paginar).
	 * @return array
	 */
	public static function get_recent( $limit = 20, $status = '', $offset = 0 ) {
		global $wpdb;
		$table  = self::table_name();
		$limit  = max( 1, absint( $limit ) );
		$offset = absint( $offset );
		$status = sanitize_key( $status );

		if ( $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d", $status, $limit, $offset ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Identificador interno construido exclusivamente por table_name() con $wpdb->prefix.
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Identificador interno construido exclusivamente por table_name() con $wpdb->prefix.
		);
	}
}
