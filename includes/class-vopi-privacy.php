<?php
/**
 * Datos personales: exportación, borrado y texto para la política de privacidad.
 *
 * El plugin guarda el correo del cliente en su registro de eventos y marcas en
 * el pedido. Sin esto, una solicitud de acceso o de supresión tramitada con las
 * herramientas de WordPress no tocaría nada de eso.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

class VOPI_Privacy {

	const GRUPO = 'veltrio-verified-reviews-for-woocommerce';

	public function __construct() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'registrar_exportador' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'registrar_borrador' ) );
		add_action( 'admin_init', array( __CLASS__, 'declarar_politica' ) );
	}

	/**
	 * @param array $exportadores Lista de WordPress.
	 * @return array
	 */
	public static function registrar_exportador( $exportadores ) {
		$exportadores[ self::GRUPO ] = array(
			'exporter_friendly_name' => __( 'Veltrio Verified Reviews (solicitudes de opinión)', 'veltrio-verified-reviews-for-woocommerce' ),
			'callback'               => array( __CLASS__, 'exportar' ),
		);
		return $exportadores;
	}

	/**
	 * @param array $borradores Lista de WordPress.
	 * @return array
	 */
	public static function registrar_borrador( $borradores ) {
		$borradores[ self::GRUPO ] = array(
			'eraser_friendly_name' => __( 'Veltrio Verified Reviews (solicitudes de opinión)', 'veltrio-verified-reviews-for-woocommerce' ),
			'callback'             => array( __CLASS__, 'borrar' ),
		);
		return $borradores;
	}

	/**
	 * Exportar lo que guardamos de esta persona.
	 *
	 * @param string $email  Correo del titular.
	 * @param int    $pagina Página (WordPress pagina las exportaciones).
	 * @return array
	 */
	public static function exportar( $email, $pagina = 1 ) {
		global $wpdb;

		$email      = sanitize_email( $email );
		$por_pagina = 100;
		$pagina     = max( 1, absint( $pagina ) );
		$tabla      = VOPI_Logger::table_name();
		$datos      = array();

		if ( $email ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$filas = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$tabla} WHERE email = %s ORDER BY id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Identificador interno construido exclusivamente por VOPI_Logger::table_name().
					$email,
					$por_pagina,
					( $pagina - 1 ) * $por_pagina
				)
			);

			foreach ( (array) $filas as $fila ) {
				$datos[] = array(
					'group_id'    => self::GRUPO,
					'group_label' => __( 'Solicitudes de opinión (Veltrio Verified Reviews)', 'veltrio-verified-reviews-for-woocommerce' ),
					'item_id'     => 'vopi-log-' . (int) $fila->id,
					'data'        => array(
						array(
							'name'  => __( 'Fecha', 'veltrio-verified-reviews-for-woocommerce' ),
							'value' => $fila->created_at,
						),
						array(
							'name'  => __( 'Pedido', 'veltrio-verified-reviews-for-woocommerce' ),
							'value' => $fila->order_id ? '#' . (int) $fila->order_id : '—',
						),
						array(
							'name'  => __( 'Evento', 'veltrio-verified-reviews-for-woocommerce' ),
							'value' => $fila->status,
						),
						array(
							'name'  => __( 'Detalle', 'veltrio-verified-reviews-for-woocommerce' ),
							'value' => $fila->message,
						),
						array(
							'name'  => __( 'Correo', 'veltrio-verified-reviews-for-woocommerce' ),
							'value' => $fila->email,
						),
					),
				);
			}
		}

		return array(
			'data' => $datos,
			'done' => count( (array) $datos ) < $por_pagina,
		);
	}

	/**
	 * Borrar lo que guardamos de esta persona.
	 *
	 * Se eliminan las filas del registro y el token de acceso a la página de
	 * opinión de sus pedidos (que es un dato de acceso, no un dato contable).
	 * NO se tocan las reseñas publicadas: de esas se encarga el exportador y el
	 * borrador de comentarios de WordPress, ni los pedidos, que tienen sus
	 * propias obligaciones de conservación fiscal.
	 *
	 * @param string $email  Correo del titular.
	 * @param int    $pagina Página.
	 * @return array
	 */
	public static function borrar( $email, $pagina = 1 ) {
		global $wpdb;

		$email    = sanitize_email( $email );
		$borrados = 0;
		$avisos   = array();

		if ( $email ) {
			$tabla = VOPI_Logger::table_name();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$borrados = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$tabla} WHERE email = %s", $email ) );

			// Tokens de acceso de sus pedidos.
			$pedidos = wc_get_orders(
				array(
					'type'     => 'shop_order',
					'limit'    => 100,
					'billing_email' => $email,
					'return'   => 'ids',
				)
			);
			foreach ( (array) $pedidos as $pid ) {
				$pedido = wc_get_order( $pid );
				if ( $pedido && $pedido->get_meta( VOPI_Tokens::META ) ) {
					$pedido->delete_meta_data( VOPI_Tokens::META );
					$pedido->save();
					$borrados++;
				}
			}

			if ( $borrados ) {
				$avisos[] = __( 'Veltrio Verified Reviews: se han eliminado los eventos del registro y los enlaces de opinión de esta persona. Las reseñas publicadas y los pedidos no se tocan.', 'veltrio-verified-reviews-for-woocommerce' );
			}
		}

		return array(
			'items_removed'  => $borrados > 0,
			'items_retained' => false,
			'messages'       => $avisos,
			'done'           => true,
		);
	}

	/**
	 * Texto sugerido para la política de privacidad del sitio.
	 */
	public static function declarar_politica() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$texto = '<p>' . esc_html(
			sprintf(
				/* translators: %d: días que se conserva el registro. */
				__( 'Este sitio envía a sus clientes una solicitud de opinión por correo unos días después de completar un pedido. Para ello guarda, durante %d días, un registro con la dirección de correo a la que se escribió y el resultado del envío, además de un enlace de acceso personal en cada pedido. No se comparte ningún dato con terceros ni se utilizan cookies o sistemas de seguimiento.', 'veltrio-verified-reviews-for-woocommerce' ),
				(int) VOPI_Logger::MAX_DIAS
			)
		) . '</p>';

		wp_add_privacy_policy_content( __( 'Veltrio Verified Reviews para WooCommerce', 'veltrio-verified-reviews-for-woocommerce' ), $texto );
	}
}
