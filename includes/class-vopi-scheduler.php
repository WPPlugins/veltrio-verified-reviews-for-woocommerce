<?php
/**
 * Programación: marca el pedido para solicitar opinión al completarse.
 *
 * @package Veltrio_Opiniones
 */

defined( 'ABSPATH' ) || exit;

class VOPI_Scheduler {

	public function __construct() {
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_completed' ), 10, 1 );
	}

	/**
	 * Al marcarse un pedido como completado, lo programamos (una sola vez).
	 *
	 * @param int $order_id ID del pedido.
	 */
	public function on_completed( $order_id ) {
		$settings = VOPI_Settings::get_settings();

		if ( 'yes' !== $settings['enabled'] ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		// Nunca reprogramar: si ya está programado o ya se procesó, salir.
		if ( 'yes' === $order->get_meta( '_veltrio_reviews_scheduled' ) || $order->get_meta( '_veltrio_reviews_sent' ) ) {
			return;
		}

		// Si el pedido es SOLO de productos excluidos (un plan de mantenimiento, una
		// suscripcion), no se programa: al llegar su turno se descartaria igual, y mientras
		// tanto figuraria en la cola como si fuera a salir. Una cola que anuncia lo que no
		// va a pasar no sirve para vigilar nada. 18-ago-2026, pedido #1284 de veltrio.es.
		if ( class_exists( 'VOPI_Exclusion' ) && ! VOPI_Exclusion::pedido_tiene_valorables( $order ) ) {
			VOPI_Logger::log(
				$order_id,
				'skipped',
				__( 'No se programa: todos los productos de este pedido están excluidos de pedir opinión (por ejemplo, un plan de mantenimiento).', 'veltrio-verified-reviews-for-woocommerce' )
			);
			return;
		}

		$delay_days   = max( 0, absint( $settings['delay_days'] ) );
		$scheduled_at = time() + ( $delay_days * DAY_IN_SECONDS );

		$order->update_meta_data( '_veltrio_reviews_scheduled', 'yes' );
		$order->update_meta_data( '_veltrio_reviews_scheduled_at', $scheduled_at );
		$order->save();

		VOPI_Logger::log(
			$order_id,
			'scheduled',
			sprintf( /* translators: 1: fecha y hora, 2: días de espera. */ __( 'Programado para %1$s (%2$d días).', 'veltrio-verified-reviews-for-woocommerce' ), wp_date( 'Y-m-d H:i', $scheduled_at ), $delay_days )
		);
	}
}
